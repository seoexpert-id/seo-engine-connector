<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One post, complete: core columns, raw and rendered content, terms,
 * featured image, resolved SEO fields, and every custom field as typed JSON.
 */
final class Posts
{
    /**
     * The same posts, read again where WordPress's cached copy is not what the database holds. A persistent object
     * cache (Redis) can keep handing out a post as it was before a save. SEO Engine then read the old text, compared
     * its changes with it, and visitors got pages built from it (seen on a live site, 27 December 2026).
     *
     * @param WP_Post[] $posts
     * @return WP_Post[]
     */
    public static function current(array $posts): array
    {
        global $wpdb;
        $held = [];
        foreach ($posts as $i => $post) {
            $copy = wp_cache_get($post->ID, 'posts');   // the cached row itself: $post may carry another plugin's changes
            if (is_object($copy)) {
                $held[(int) $post->ID] = [$i, $copy];
            }
        }
        if (!$held) {
            return $posts;
        }
        $rows = $wpdb->get_results("SELECT ID, post_modified_gmt, post_content FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_keys($held)) . ')');
        foreach ((array) $rows as $row) {
            [$i, $copy] = $held[(int) $row->ID];
            if ($row->post_modified_gmt === $copy->post_modified_gmt && $row->post_content === $copy->post_content) {
                continue;
            }
            clean_post_cache((int) $row->ID);
            Writer::purge((int) $row->ID);   // the page was built from the old copy too
            $posts[$i] = get_post((int) $row->ID) ?: $posts[$i];
        }
        return $posts;
    }

    public static function export(WP_Post $post): array
    {
        $id  = (int) $post->ID;
        $raw = (string) $post->post_content;

        $fields = Fields::for_post($id);
        $seo    = Seo_Adapter::meta_for($id);

        $rendered = apply_filters('the_content', $raw);
        $text     = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(strip_shortcodes($raw))));

        return [
            'id'             => $id,
            'type'           => (string) $post->post_type,
            'status'         => (string) $post->post_status,
            'slug'           => (string) $post->post_name,
            'url'            => (string) get_permalink($post),
            'title'          => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'date_gmt'       => self::gmt($post, 'date'),
            'modified_gmt'   => self::gmt($post, 'modified'),
            'author'         => self::author($post),
            'template'       => (string) get_page_template_slug($post),
            'parent'         => (int) $post->post_parent,
            'excerpt'        => wp_strip_all_tags((string) $post->post_excerpt),
            'content'        => [
                'raw'        => $raw,
                'rendered'   => (string) $rendered,
                'word_count' => $text === '' ? 0 : count(preg_split('/\s+/', $text)),
                'has_blocks' => has_blocks($raw),
            ],
            'featured_image' => self::featured_image($id),
            'terms'          => self::terms($post),
            'seo'            => $seo,
            'fields'         => $fields,
            'field_groups'   => Fields::groups_for_post($id),
            'summary'        => Summary::read($id),
            'content_hash'   => self::hash($post, $raw, $seo),
            'legacy_hash'    => self::legacy_hash($post, $raw, $fields, $seo),
        ];
    }

    /**
     * What a write compares against: the post as it is stored, never as it is rendered. Rendered values changed on
     * every read when a field held a form shortcode (a fresh anti-spam token each time, on a contact page,
     * 2026-11-16), so every write to that post was refused as stale.
     */
    public static function hash(WP_Post $post, string $raw, array $seo): string
    {
        return hash('sha256', 'v2|' . $post->post_modified_gmt . '|' . $raw . '|' . wp_json_encode(Fields::stored_for_post((int) $post->ID))
            . '|' . wp_json_encode($seo['raw'] ?? []));
    }

    /**
     * The hash before 0.24.1, from rendered values: what SEO Engine still holds for a post it has not read since.
     * Exported beside the new one, so SEO Engine can tell the same post under the new recipe from an edit.
     */
    public static function legacy_hash(WP_Post $post, string $raw, array $fields, array $seo): string
    {
        return hash('sha256', $post->post_modified_gmt . '|' . $raw . '|' . wp_json_encode($fields) . '|' . wp_json_encode($seo));
    }

    /**
     * Cheap listing row: no content, no custom fields. Enough to decide
     * whether the full document needs fetching.
     */
    public static function summary(WP_Post $post): array
    {
        return [
            'id'           => (int) $post->ID,
            'type'         => (string) $post->post_type,
            'status'       => (string) $post->post_status,
            'slug'         => (string) $post->post_name,
            'url'          => (string) get_permalink($post),
            'title'        => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'date_gmt'     => self::gmt($post, 'date'),
            'modified_gmt' => self::gmt($post, 'modified'),
            'parent'       => (int) $post->post_parent,
        ];
    }

    /**
     * ISO 8601 UTC timestamp. Drafts store 0000-00-00 in the *_gmt columns,
     * so convert the site-local value instead of trusting the GMT column.
     */
    private static function gmt(WP_Post $post, string $which): string
    {
        // The *_gmt column when it is real, else the site-local column converted.
        $dt = get_post_datetime($post, $which, 'gmt') ?: get_post_datetime($post, $which, 'local');
        if (!$dt instanceof \DateTimeInterface) {
            return '';
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') . 'Z';
    }

    private static function author(WP_Post $post): array
    {
        $user = get_userdata((int) $post->post_author);
        return [
            'id'    => (int) $post->post_author,
            'login' => $user ? (string) $user->user_login : '',
            'name'  => $user ? (string) $user->display_name : '',
        ];
    }

    private static function featured_image(int $post_id): ?array
    {
        $thumb = (int) get_post_thumbnail_id($post_id);
        if ($thumb <= 0) {
            return null;
        }
        $meta = wp_get_attachment_metadata($thumb);
        return [
            'id'     => $thumb,
            'url'    => (string) wp_get_attachment_url($thumb),
            'alt'    => (string) get_post_meta($thumb, '_wp_attachment_image_alt', true),
            'width'  => isset($meta['width']) ? (int) $meta['width'] : null,
            'height' => isset($meta['height']) ? (int) $meta['height'] : null,
        ];
    }

    private static function terms(WP_Post $post): array
    {
        $out = [];
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $terms = get_the_terms($post, $taxonomy);
            if (!is_array($terms)) {
                continue;
            }
            $out[$taxonomy] = array_map(static fn($t) => [
                'id'   => (int) $t->term_id,
                'slug' => (string) $t->slug,
                'name' => (string) $t->name,
            ], $terms);
        }
        return $out;
    }
}
