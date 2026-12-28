<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Post;
use WP_Term;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Custom fields (ACF Pro, ACF free, Secure Custom Fields) as typed JSON.
 *
 * Reads through get_field_objects(), which sees every field group whether or
 * not "Show in REST API" is on, and normalises each value by its field type so
 * a consumer never has to guess whether a relationship came back as ids,
 * objects or arrays.
 */
final class Fields
{
    public static function available(): bool
    {
        return function_exists('get_field_objects') && function_exists('acf_get_field_groups');
    }

    /**
     * @return array{slug:string,name:string,version:string}
     */
    public static function plugin(): array
    {
        if (!self::available()) {
            return ['slug' => 'none', 'name' => '', 'version' => ''];
        }
        foreach (Discovery::active_plugins() as $file => $info) {
            if (str_starts_with($file, 'secure-custom-fields/')) {
                return ['slug' => 'scf', 'name' => 'Secure Custom Fields', 'version' => $info['version']];
            }
            if (str_starts_with($file, 'advanced-custom-fields-pro/')) {
                return ['slug' => 'acf-pro', 'name' => 'Advanced Custom Fields Pro', 'version' => $info['version']];
            }
            if (str_starts_with($file, 'advanced-custom-fields/')) {
                return ['slug' => 'acf', 'name' => 'Advanced Custom Fields', 'version' => $info['version']];
            }
        }
        $version = defined('ACF_VERSION') ? (string) ACF_VERSION : '';
        return ['slug' => (defined('ACF_PRO') && ACF_PRO) ? 'acf-pro' : 'acf', 'name' => 'ACF-compatible', 'version' => $version];
    }

    /**
     * Every field group on the site with its REST flag, location rules and
     * field definitions (sub-fields included).
     */
    public static function groups(): array
    {
        if (!self::available()) {
            return [];
        }
        $out = [];
        foreach ((array) acf_get_field_groups() as $group) {
            $fields = acf_get_fields($group['key']);
            // A group kept as Local JSON or registered in PHP is read from that copy, not from the
            // database the admin screen saves to. Report both so a stale file is visible.
            $source = !empty($group['local']) ? (string) $group['local'] : 'database';
            $saved  = null;
            if ($source !== 'database' && function_exists('acf_get_raw_field_group')) {
                $raw = acf_get_raw_field_group((string) $group['key']);
                if (is_array($raw) && array_key_exists('show_in_rest', $raw)) {
                    $saved = !empty($raw['show_in_rest']);
                }
            }
            $out[] = [
                'key'                 => (string) $group['key'],
                'title'               => (string) $group['title'],
                'active'              => !isset($group['active']) || (bool) $group['active'],
                'show_in_rest'        => !empty($group['show_in_rest']),
                'source'              => $source,
                'saved_show_in_rest'  => $saved,
                'location'            => self::describe_location((array) ($group['location'] ?? [])),
                'fields'              => self::describe_fields(is_array($fields) ? $fields : []),
            ];
        }
        return $out;
    }

    /**
     * Field groups whose location rules match this post.
     */
    public static function groups_for_post(int $post_id): array
    {
        if (!self::available()) {
            return [];
        }
        return array_values(array_map(
            static fn(array $g): string => (string) $g['key'],
            (array) acf_get_field_groups(['post_id' => $post_id])
        ));
    }

    /**
     * Write field values by name. Each name is resolved to its field key through the groups whose location rules
     * match this post and, since 0.14.0, through the other active groups made for its post type: a group that waits
     * on a page template or a category the post does not have yet. Saving such a field can be the very thing that
     * makes the post match (a theme that gives a post its template when the field is first filled), so it has to be
     * writable first. A field of another post type's group, or a name no group has, is refused as before.
     * Resolving to the key means a repeater gets its rows and sub-field references, a camelCase name is not lowercased,
     * and a brand new post needs no stored reference first. Every name is checked before anything is written.
     *
     * Since 0.13.0 an image can be given as { url, filename, alt, caption, title, crop } wherever an image belongs:
     * an image field, an item of a gallery, an image sub-field of a repeater row or a group. Each is brought into the
     * media library (Media::for_field) and its ID written in its place. A field with an image that cannot be brought
     * in is left as it was and reported in $brought; what this call uploaded for it is deleted again.
     *
     * @param array<string,mixed> $values name => value (a list of rows for a repeater, an object for a group)
     * @param array<string,array>|null $brought name => {attachment_ids} or {error}, for fields that carried images
     * @return string[]|\WP_Error the names written
     */
    public static function write(int $post_id, array $values, ?array &$brought = null)
    {
        if (!self::available() || !function_exists('update_field')) {
            return new \WP_Error('sec_no_fields', __('No custom-fields plugin is active on this site.', 'seo-engine-connector'), ['status' => 409]);
        }
        $keys = [];
        $defs = [];
        $take = static function (array $groups) use (&$keys, &$defs): void {
            foreach ($groups as $group) {
                foreach ((array) acf_get_fields($group['key']) as $field) {
                    if (!empty($field['name']) && !isset($keys[(string) $field['name']])) {
                        $keys[(string) $field['name']] = (string) $field['key'];
                        $defs[(string) $field['name']] = $field;
                    }
                }
            }
        };
        $take((array) acf_get_field_groups(['post_id' => $post_id]));   // the groups the post matches now come first
        $type = (string) get_post_type($post_id);
        $take(array_filter((array) acf_get_field_groups(), static function ($group) use ($type): bool {
            if (!is_array($group) || (isset($group['active']) && !$group['active'])) {
                return false;
            }
            foreach ((array) ($group['location'] ?? []) as $rules) {
                foreach ((array) $rules as $rule) {
                    if (($rule['param'] ?? '') === 'post_type' && ($rule['operator'] ?? '==') === '==' && ($rule['value'] ?? '') === $type) {
                        return true;
                    }
                }
            }
            return false;
        }));
        $unknown = array_diff(array_map('strval', array_keys($values)), array_keys($keys));
        if ($unknown) {
            return new \WP_Error(
                'sec_bad_field',
                sprintf(
                    /* translators: 1: unknown field names, 2: the fields this post has */
                    __('No field named %1$s on this post. Its fields are: %2$s.', 'seo-engine-connector'),
                    implode(', ', $unknown),
                    implode(', ', array_keys($keys)) ?: __('none', 'seo-engine-connector')
                ),
                ['status' => 400]
            );
        }
        $written = [];
        $brought = [];
        foreach ($values as $name => $value) {
            $name = (string) $name;
            $made = [];
            $ids  = [];
            $value = self::bring($value, $defs[$name], $post_id, $made, $ids);
            if ($value instanceof \WP_Error) {
                foreach ($made as $id) {
                    wp_delete_attachment($id, true);
                }
                $brought[$name] = ['error' => $value->get_error_message()];
                continue;
            }
            if ($ids) {
                $brought[$name] = ['attachment_ids' => $ids];
            }
            // SCF hands the value to update_metadata(), which takes one level of slashes off: slash it first
            update_field($keys[$name], wp_slash($value), $post_id);
            $written[] = $name;
        }
        return $written;
    }

    /**
     * The value as it is handed to the field: every image in it as an attachment ID, and (0.14.0) every repeater row
     * whole. SCF skips a sub-field a row does not name, which leaves the value of the row that sat at that position
     * before: the third item of a new list would keep the old third item's badge and map pin. A sub-field a row
     * leaves out is therefore sent as the field's default, or empty, so a repeater is replaced, not merged.
     * $made collects what this call uploaded, so a field that fails can take it back out; $ids collects every image
     * object's attachment, in the order they appear.
     *
     * @param mixed $value
     * @return mixed|\WP_Error
     */
    private static function bring($value, array $field, int $post_id, array &$made, array &$ids, int $depth = 0)
    {
        $type = (string) ($field['type'] ?? '');
        if (!is_array($value) || $depth > 6) {
            return $value;
        }
        if ($type === 'image') {
            return self::bring_one($value, $post_id, $made, $ids);
        }
        if ($type === 'gallery') {
            $out = [];
            foreach ($value as $item) {
                $item = is_array($item) ? self::bring_one($item, $post_id, $made, $ids) : $item;
                if ($item instanceof \WP_Error) {
                    return $item;
                }
                $out[] = $item;
            }
            return $out;
        }
        if ($type === 'repeater' || $type === 'group' || $type === 'flexible_content') {
            $subs = static function (array $fields): array {
                $by = [];
                foreach ($fields as $sub) {
                    if (is_array($sub) && !empty($sub['name'])) {
                        $by[(string) $sub['name']] = $sub;
                    }
                }
                return $by;
            };
            $layouts = [];
            foreach ((array) ($field['layouts'] ?? []) as $layout) {
                $layouts[(string) ($layout['name'] ?? '')] = $subs((array) ($layout['sub_fields'] ?? []));
            }
            $own  = $subs((array) ($field['sub_fields'] ?? []));
            $rows = $type === 'group' ? [$value] : $value;
            foreach ($rows as $i => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $by = $type === 'flexible_content' ? ($layouts[(string) ($row['acf_fc_layout'] ?? '')] ?? []) : $own;
                if ($type === 'repeater') {
                    foreach ($by as $sub_name => $sub) {
                        if (!array_key_exists($sub_name, $row) && !array_key_exists((string) ($sub['key'] ?? ''), $row)) {
                            $rows[$i][$sub_name] = ($sub['type'] ?? '') === 'repeater' ? [] : ($sub['default_value'] ?? '');
                        }
                    }
                }
                foreach ($row as $key => $cell) {
                    if (isset($by[(string) $key])) {
                        $cell = self::bring($cell, $by[(string) $key], $post_id, $made, $ids, $depth + 1);
                        if ($cell instanceof \WP_Error) {
                            return $cell;
                        }
                        $rows[$i][$key] = $cell;
                    }
                }
            }
            return $type === 'group' ? $rows[0] : $rows;
        }
        return $value;
    }

    /**
     * One image given as an object: the attachment it names by ID, one this site already has at that URL, or a new
     * one brought in from an allowed host.
     *
     * @return int|\WP_Error
     */
    private static function bring_one(array $img, int $post_id, array &$made, array &$ids)
    {
        $id = (int) ($img['id'] ?? $img['ID'] ?? 0);
        if ($id > 0) {
            return $id;
        }
        $url = trim((string) ($img['url'] ?? ''));
        if ($url !== '' && !Media::allowed($url)) {
            $id = (int) attachment_url_to_postid($url);   // an image of this site, as a field that returns URLs reports it
            if ($id > 0) {
                return $id;
            }
        }
        $att = Media::for_field($img, $post_id);
        if ($att instanceof \WP_Error) {
            $name = trim((string) ($img['filename'] ?? '')) ?: basename((string) wp_parse_url($url, PHP_URL_PATH));
            return new \WP_Error($att->get_error_code(), ($name !== '' ? $name . ': ' : '') . $att->get_error_message());
        }
        if (!$att['reused']) {
            $made[] = (int) $att['id'];
        }
        $ids[] = (int) $att['id'];
        return (int) $att['id'];
    }

    /**
     * Typed values for a post: name => {key, label, type, value}.
     */
    public static function for_post(int $post_id): array
    {
        if (!self::available()) {
            return [];
        }
        $objects = get_field_objects($post_id, true);
        if (!is_array($objects)) {
            return [];
        }
        $out = [];
        foreach ($objects as $name => $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? '');
            if ($type === 'password') {
                continue;
            }
            $out[(string) $name] = [
                'key'   => (string) ($field['key'] ?? ''),
                'label' => (string) ($field['label'] ?? $name),
                'type'  => $type,
                'value' => self::normalize($field['value'] ?? null, $field),
            ];
        }
        return $out;
    }

    /**
     * Values as stored, unformatted (name => value), for the content hash: a formatted value can differ on every read.
     */
    public static function stored_for_post(int $post_id): array
    {
        if (!self::available()) {
            return [];
        }
        $out = [];
        foreach ((array) get_field_objects($post_id, false) as $name => $field) {
            if (is_array($field) && ($field['type'] ?? '') !== 'password') {
                $out[(string) $name] = $field['value'] ?? null;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Definitions
    // ------------------------------------------------------------------

    private static function describe_location(array $location): array
    {
        $out = [];
        foreach ($location as $group) {
            $rules = [];
            foreach ((array) $group as $rule) {
                $rules[] = [
                    'param'    => (string) ($rule['param'] ?? ''),
                    'operator' => (string) ($rule['operator'] ?? '=='),
                    'value'    => (string) ($rule['value'] ?? ''),
                ];
            }
            $out[] = $rules;
        }
        return $out;
    }

    private static function describe_fields(array $fields, int $depth = 0): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (!is_array($field) || empty($field['name'])) {
                continue;
            }
            $row = [
                'key'      => (string) ($field['key'] ?? ''),
                'name'     => (string) $field['name'],
                'label'    => (string) ($field['label'] ?? ''),
                'type'     => (string) ($field['type'] ?? ''),
                'required' => !empty($field['required']),
            ];
            if (!empty($field['return_format'])) {
                $row['return_format'] = (string) $field['return_format'];
            }
            if (!empty($field['choices']) && is_array($field['choices'])) {
                // PHP turns a numeric key into an integer; an 18-digit Pinterest board ID loses digits as a JSON number
                $row['choices'] = array_map('strval', array_keys($field['choices']));
            }
            if ($row['type'] === 'image') {
                // the size the site asks for, so an agent can be told the crop
                foreach (['instructions', 'min_width', 'min_height'] as $k) {
                    if (!empty($field[$k])) {
                        $row[$k] = $k === 'instructions' ? wp_strip_all_tags((string) $field[$k]) : (int) $field[$k];
                    }
                }
            }
            if ($depth < 4) {
                if (!empty($field['sub_fields']) && is_array($field['sub_fields'])) {
                    $row['sub_fields'] = self::describe_fields($field['sub_fields'], $depth + 1);
                }
                if (!empty($field['layouts']) && is_array($field['layouts'])) {
                    $row['layouts'] = [];
                    foreach ($field['layouts'] as $layout) {
                        $row['layouts'][] = [
                            'name'       => (string) ($layout['name'] ?? ''),
                            'label'      => (string) ($layout['label'] ?? ''),
                            'sub_fields' => self::describe_fields((array) ($layout['sub_fields'] ?? []), $depth + 1),
                        ];
                    }
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Values
    // ------------------------------------------------------------------

    /**
     * @param mixed $value
     * @return mixed JSON-safe value
     */
    private static function normalize($value, array $field, int $depth = 0)
    {
        $type = (string) ($field['type'] ?? '');
        if ($depth > 6) {
            return null;
        }

        switch ($type) {
            case 'image':
            case 'file':
                return self::attachment($value);

            case 'gallery':
                return array_values(array_filter(array_map([self::class, 'attachment'], is_array($value) ? $value : [])));

            case 'relationship':
            case 'post_object':
                if (is_array($value) && !isset($value['ID'])) {
                    return array_values(array_filter(array_map([self::class, 'post_ref'], $value)));
                }
                return self::post_ref($value);

            case 'page_link':
                return $value;

            case 'taxonomy':
                $items = is_array($value) ? $value : [$value];
                return array_values(array_filter(array_map([self::class, 'term_ref'], $items)));

            case 'user':
                $items = (is_array($value) && !isset($value['ID'])) ? $value : [$value];
                return array_values(array_filter(array_map([self::class, 'user_ref'], $items)));

            case 'repeater':
                $rows = [];
                foreach (is_array($value) ? $value : [] as $row) {
                    $rows[] = self::normalize_row(is_array($row) ? $row : [], (array) ($field['sub_fields'] ?? []), $depth + 1);
                }
                return $rows;

            case 'group':
                return self::normalize_row(is_array($value) ? $value : [], (array) ($field['sub_fields'] ?? []), $depth + 1);

            case 'flexible_content':
                $layouts = [];
                foreach ((array) ($field['layouts'] ?? []) as $layout) {
                    $layouts[(string) ($layout['name'] ?? '')] = (array) ($layout['sub_fields'] ?? []);
                }
                $out = [];
                foreach (is_array($value) ? $value : [] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = (string) ($row['acf_fc_layout'] ?? '');
                    unset($row['acf_fc_layout']);
                    $out[] = ['layout' => $name] + self::normalize_row($row, $layouts[$name] ?? [], $depth + 1);
                }
                return $out;

            case 'true_false':
                return (bool) $value;

            case 'number':
            case 'range':
                return is_numeric($value) ? $value + 0 : null;

            case 'google_map':
                return is_array($value) ? [
                    'address' => (string) ($value['address'] ?? ''),
                    'lat'     => isset($value['lat']) ? (float) $value['lat'] : null,
                    'lng'     => isset($value['lng']) ? (float) $value['lng'] : null,
                ] : null;

            case 'link':
                return is_array($value) ? [
                    'url'    => (string) ($value['url'] ?? ''),
                    'title'  => (string) ($value['title'] ?? ''),
                    'target' => (string) ($value['target'] ?? ''),
                ] : (is_string($value) ? ['url' => $value, 'title' => '', 'target' => ''] : null);

            case 'wysiwyg':
                return (string) $value;

            case 'select':
            case 'checkbox':
            case 'radio':
            case 'button_group':
                if (is_array($value)) {
                    return array_values(array_map(static fn($v) => is_array($v) ? ($v['value'] ?? $v['label'] ?? '') : $v, $value));
                }
                return is_array($value) ? null : $value;

            default:
                return self::scalar_or_json($value, $depth);
        }
    }

    private static function normalize_row(array $row, array $sub_fields, int $depth): array
    {
        $by_name = [];
        foreach ($sub_fields as $sub) {
            if (is_array($sub) && !empty($sub['name'])) {
                $by_name[(string) $sub['name']] = $sub;
            }
        }
        $out = [];
        foreach ($row as $name => $value) {
            $sub = $by_name[(string) $name] ?? ['type' => ''];
            if (($sub['type'] ?? '') === 'password') {
                continue;
            }
            $out[(string) $name] = self::normalize($value, $sub, $depth);
        }
        return $out;
    }

    /**
     * @param mixed $value
     */
    private static function attachment($value): ?array
    {
        $id = 0;
        if (is_array($value) && isset($value['ID'])) {
            $id = (int) $value['ID'];
        } elseif (is_numeric($value)) {
            $id = (int) $value;
        } elseif (is_string($value) && $value !== '') {
            // a field set to return URLs: find the attachment behind it, so its ID can be reused or put back
            $id = (int) attachment_url_to_postid($value);
            if ($id <= 0) {
                return ['id' => 0, 'url' => $value, 'alt' => '', 'title' => '', 'mime' => ''];
            }
        }
        if ($id <= 0) {
            return null;
        }
        $url = wp_get_attachment_url($id);
        if (!$url) {
            return null;
        }
        $meta = wp_get_attachment_metadata($id);
        return [
            'id'     => $id,
            'url'    => $url,
            'alt'    => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            'title'  => (string) get_the_title($id),
            'mime'   => (string) get_post_mime_type($id),
            'width'  => isset($meta['width']) ? (int) $meta['width'] : null,
            'height' => isset($meta['height']) ? (int) $meta['height'] : null,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function post_ref($value): ?array
    {
        $post = $value instanceof WP_Post ? $value : (is_numeric($value) ? get_post((int) $value) : null);
        if (!$post instanceof WP_Post) {
            return null;
        }
        return [
            'id'     => (int) $post->ID,
            'type'   => (string) $post->post_type,
            'status' => (string) $post->post_status,
            'title'  => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'url'    => (string) get_permalink($post),
        ];
    }

    /**
     * @param mixed $value
     */
    private static function term_ref($value): ?array
    {
        $term = $value instanceof WP_Term ? $value : (is_numeric($value) ? get_term((int) $value) : null);
        if (!$term instanceof WP_Term) {
            return null;
        }
        return ['id' => (int) $term->term_id, 'taxonomy' => (string) $term->taxonomy, 'slug' => (string) $term->slug, 'name' => (string) $term->name];
    }

    /**
     * @param mixed $value
     */
    private static function user_ref($value): ?array
    {
        if (is_array($value) && isset($value['ID'])) {
            return ['id' => (int) $value['ID'], 'name' => (string) ($value['display_name'] ?? '')];
        }
        if (is_numeric($value)) {
            $user = get_userdata((int) $value);
            return $user ? ['id' => (int) $user->ID, 'name' => (string) $user->display_name] : null;
        }
        return null;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function scalar_or_json($value, int $depth)
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof WP_Post) {
            return self::post_ref($value);
        }
        if ($value instanceof WP_Term) {
            return self::term_ref($value);
        }
        if (is_array($value)) {
            if (isset($value['ID'], $value['url']) || isset($value['mime_type'])) {
                return self::attachment($value);
            }
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::scalar_or_json($v, $depth + 1);
            }
            return $out;
        }
        return null;
    }
}
