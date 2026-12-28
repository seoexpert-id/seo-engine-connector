<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;
use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies an approved change to one post. The post's status is never
 * touched: a published post stays published, a draft stays a draft.
 * Content changes go through wp_update_post so WordPress keeps a revision.
 */
final class Writer
{
    private const ALLOWED = ['title', 'content', 'excerpt', 'seo', 'fields', 'field_images', 'summary', 'images', 'terms', 'featured_image', 'publish_at', 'publish_mode', 'media_alt'];

    /**
     * @param array<string,mixed> $payload
     * @return array{changed:string[],revision_id:?int,before:array,after:array}|WP_Error
     */
    public static function apply(WP_Post $post, array $payload)
    {
        // The caller names the version it read; an edit made in WordPress since then must not be overwritten.
        $expected = isset($payload['expected_hash']) ? (string) $payload['expected_hash'] : '';
        unset($payload['expected_hash']);
        $unknown = array_diff(array_keys($payload), self::ALLOWED);
        if ($unknown) {
            return new WP_Error('sec_bad_field', sprintf(__('Unknown field(s): %s', 'seo-engine-connector'), implode(', ', $unknown)), ['status' => 400]);
        }

        $before  = Posts::export($post);
        // ponytail: the legacy hash is accepted until SEO Engine has re-synced every post; it costs one sha256
        if ($expected !== '' && $expected !== $before['content_hash'] && $expected !== $before['legacy_hash']) {
            return new WP_Error('sec_stale', __('This post changed in WordPress since it was last synced. Sync the site and propose again.', 'seo-engine-connector'), ['status' => 409]);
        }
        $changed = [];
        $postarr = ['ID' => $post->ID];

        // what can be refused is refused before anything is written: every field name is checked before the first
        // field is, and a box the site does not have is named before the body changes
        if (!empty($payload['summary']) && !Summary::available()) {
            return new WP_Error('sec_no_summary', __('The Key Takeaways box (wpnm) is not active on this site.', 'seo-engine-connector'), ['status' => 409]);
        }
        // images before anything is written: an image the host no longer has fails the whole change cleanly
        $media = null;
        if (!empty($payload['images']) && is_array($payload['images'])) {
            $body  = array_key_exists('content', $payload) ? (string) $payload['content'] : (string) $post->post_content;
            $media = Media::prepare($body, $payload['images'], $post->ID);
            if ($media instanceof WP_Error) {
                return $media;
            }
            $payload['content'] = $media['content'];
        }
        $brought = [];
        if (!empty($payload['fields']) && is_array($payload['fields'])) {
            $written = Fields::write($post->ID, $payload['fields'], $brought);
            if ($written instanceof WP_Error) {
                foreach (($media['report'] ?? []) as $r) {
                    if (!$r['reused']) {
                        wp_delete_attachment((int) $r['attachment_id'], true);
                    }
                }
                return $written;
            }
            $changed[] = 'fields';
        }
        $field_images = self::field_images($post->ID, (array) ($payload['field_images'] ?? []));
        if (array_filter($field_images, static fn($r) => isset($r['attachment_id'])) && !in_array('fields', $changed, true)) {
            $changed[] = 'fields';
        }

        if (array_key_exists('title', $payload)) {
            $postarr['post_title'] = wp_strip_all_tags((string) $payload['title']);
            $changed[] = 'title';
        }
        if (array_key_exists('content', $payload)) {
            $postarr['post_content'] = (string) $payload['content'];
            $changed[] = 'content';
        }
        if (array_key_exists('excerpt', $payload)) {
            $postarr['post_excerpt'] = wp_strip_all_tags((string) $payload['excerpt']);
            $changed[] = 'excerpt';
        }

        if (count($postarr) > 1) {
            // wp_update_post expects slashed data; it keeps post_status as is.
            $result = wp_update_post(wp_slash($postarr), true);
            if ($result instanceof WP_Error) {
                $result->add_data(['status' => 500]);
                return $result;
            }
        }

        if (!empty($payload['seo']) && is_array($payload['seo'])) {
            $written = Seo_Adapter::write($post->ID, $payload['seo']);
            if ($written instanceof WP_Error) {
                return $written;
            }
            $changed[] = 'seo';
        }
        if (!empty($payload['summary']) && is_array($payload['summary'])) {
            $written = Summary::write($post->ID, $payload['summary']);
            if ($written instanceof WP_Error) {
                return $written;
            }
            $changed[] = 'summary';
        }
        $extra = self::extras($post->ID, $payload);
        if ($extra instanceof WP_Error) {
            return $extra;
        }
        $changed = array_merge($changed, $extra);
        $media_alt = self::media_alt((array) ($payload['media_alt'] ?? []));
        if (array_filter($media_alt, static fn($r) => $r['written'])) {
            $changed[] = 'media_alt';
        }
        if ($media) {
            if ($media['featured']) {
                set_post_thumbnail($post->ID, $media['featured']);
                $changed[] = 'featured_image';
            }
            $changed[] = 'images';
        }
        if (in_array('featured_image', $changed, true)) {
            Seo_Adapter::refresh($post->ID);   // the post was saved before its picture changed
        }
        Writelog::add($post->ID, 'update', $changed, self::latest_revision($post->ID));

        clean_post_cache($post->ID);
        self::purge($post->ID);

        $fresh = Posts::current(array_filter([get_post($post->ID)]))[0] ?? null;
        return [
            'changed'     => $changed,
            'revision_id' => self::latest_revision($post->ID),
            'before'      => $before,
            'after'       => $fresh ? Posts::export($fresh) : [],
            'images'      => $media['report'] ?? [],
            'field_images' => $field_images + $brought,
            'media_alt'   => $media_alt,
        ];
    }

    /**
     * Media Library alt text, each written only while the library still holds what the caller says is there ("if"):
     * an empty alt when a card is applied, the card's own when it is reverted. An alt somebody wrote in WordPress is
     * left alone and reported as not written.
     *
     * @param array<string,array{alt?:string,if?:string}> $wanted attachment ID => {alt, if}
     * @return array<int,array{id:int,written:bool,was:string}>
     */
    private static function media_alt(array $wanted): array
    {
        $out = [];
        foreach ($wanted as $id => $want) {
            $id = (int) $id;
            if ($id <= 0 || !is_array($want) || get_post_type($id) !== 'attachment' || !current_user_can('edit_post', $id)) {
                continue;
            }
            $was = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
            $ok  = !array_key_exists('if', $want) || trim($was) === trim((string) $want['if']);
            if ($ok) {
                update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field((string) ($want['alt'] ?? ''))));
            }
            $out[] = ['id' => $id, 'written' => $ok, 'was' => $was];
        }
        return $out;
    }

    /**
     * Create a new post. Always saved as a draft: publishing stays a human
     * action inside WordPress.
     *
     * @param array<string,mixed> $payload
     * @return array|WP_Error the created post's export
     */
    public static function create(array $payload)
    {
        $type = sanitize_key((string) ($payload['type'] ?? 'post'));
        if (!in_array($type, Discovery::content_post_types(), true)) {
            return new WP_Error('sec_bad_type', sprintf(__('Unknown or non-content post type: %s', 'seo-engine-connector'), $type), ['status' => 400]);
        }
        $title = wp_strip_all_tags((string) ($payload['title'] ?? ''));
        if ($title === '') {
            return new WP_Error('sec_no_title', __('A title is required.', 'seo-engine-connector'), ['status' => 400]);
        }
        $type_object = get_post_type_object($type);
        if (!$type_object || !current_user_can($type_object->cap->create_posts)) {
            return new WP_Error('sec_forbidden', __('The connector user cannot create this post type.', 'seo-engine-connector'), ['status' => 403]);
        }

        $author_id = get_current_user_id();
        if (!empty($payload['author'])) {
            $user = get_user_by('login', (string) $payload['author']) ?: get_user_by('email', (string) $payload['author']);
            if ($user && user_can($user, $type_object->cap->edit_posts)) {
                $author_id = (int) $user->ID;
            }
        }

        $postarr = [
            'post_type'    => $type,
            'post_status'  => 'draft',
            'post_title'   => $title,
            'post_content' => (string) ($payload['content'] ?? ''),
            'post_excerpt' => wp_strip_all_tags((string) ($payload['excerpt'] ?? '')),
            'post_author'  => $author_id,
        ];
        if (!empty($payload['slug'])) {
            $postarr['post_name'] = sanitize_title((string) $payload['slug']);
        }
        $id = wp_insert_post(wp_slash($postarr), true);
        if ($id instanceof WP_Error) {
            $id->add_data(['status' => 500]);
            return $id;
        }

        $id = (int) $id;
        $field_images = [];
        $brought      = [];
        $placed       = [];   // where each image was filed, reported back so SEO Engine can reuse it by ID (0.23.0)
        // Terms and image first, because a field group can hang on a category; the schedule last, so the post is not
        // scheduled before the rest is in place. A step that fails takes the half-made post with it; a field image
        // that fails does not, it is reported and its field left empty.
        $steps = [
            static fn() => self::extras($id, array_diff_key($payload, ['publish_at' => 1, 'publish_mode' => 1])),
            static function () use ($id, $payload, &$brought) {
                return empty($payload['fields']) || !is_array($payload['fields']) ? [] : Fields::write($id, $payload['fields'], $brought);
            },
            static function () use ($id, $payload, &$field_images): array {
                $field_images = self::field_images($id, (array) ($payload['field_images'] ?? []));
                return array_filter($field_images, static fn($r) => isset($r['attachment_id'])) ? ['fields'] : [];
            },
            static fn() => empty($payload['summary']) || !is_array($payload['summary']) ? [] : self::summary_on_create($id, $payload['summary']),
            static function () use ($id, $payload, &$placed) {   // a closure, not fn(): fn() copies $placed and the report would be lost
                return empty($payload['images']) || !is_array($payload['images']) ? [] : self::images_on_create($id, $payload['images'], $placed);
            },
            static fn() => empty($payload['seo']) || !is_array($payload['seo']) ? [] : self::seo_on_create($id, $payload['seo']),
            static fn() => array_key_exists('publish_at', $payload) ? self::extras($id, array_intersect_key($payload, ['publish_at' => 1, 'publish_mode' => 1])) : [],
        ];
        $extra = [];
        foreach ($steps as $step) {
            $done = $step();
            if ($done instanceof WP_Error) {
                // what this send uploaded hangs off the new post; take it out with the post
                foreach (get_posts(['post_type' => 'attachment', 'post_parent' => $id, 'post_status' => 'inherit', 'fields' => 'ids', 'numberposts' => -1]) as $made) {
                    wp_delete_attachment((int) $made, true);
                }
                wp_delete_post($id, true);
                return $done;
            }
            $extra = array_merge($extra, $done);
        }

        clean_post_cache((int) $id);
        Writelog::add((int) $id, 'create', array_merge(['title', 'content'], is_array($extra) ? $extra : []), null);
        $post = get_post((int) $id);
        return $post ? Posts::export($post) + ['field_images' => $field_images + $brought, 'images' => $placed]
            : new WP_Error('sec_create_failed', __('The post was not created.', 'seo-engine-connector'), ['status' => 500]);
    }

    /**
     * Image-type custom fields given as { url, ... }: each image is brought in (Media::for_field) and its attachment
     * ID written to the field like any field value, which sets the field reference too. One that fails is left
     * empty and reported; the rest of the write goes on.
     *
     * @return array<string,array> name => {attachment_id, url, reused, warning?} or {error}
     */
    private static function field_images(int $post_id, array $images): array
    {
        $out = [];
        foreach ($images as $name => $img) {
            $name = (string) $name;
            $att  = is_array($img) ? Media::for_field($img, $post_id) : new WP_Error('sec_bad_image', __('Not an image object.', 'seo-engine-connector'));
            if ($att instanceof WP_Error) {
                $out[$name] = ['error' => $att->get_error_message()];
                continue;
            }
            $written = Fields::write($post_id, [$name => $att['id']]);
            if ($written instanceof WP_Error) {
                if (!$att['reused']) {
                    wp_delete_attachment($att['id'], true);
                }
                $out[$name] = ['error' => $written->get_error_message()];
                continue;
            }
            $out[$name] = ['attachment_id' => $att['id'], 'url' => $att['url'], 'reused' => $att['reused']] + array_intersect_key($att, ['warning' => 1]);
        }
        return $out;
    }

    /** @return string[]|WP_Error */
    private static function summary_on_create(int $post_id, array $summary)
    {
        $written = Summary::write($post_id, $summary);
        if ($written instanceof WP_Error) {
            return $written;
        }
        $body  = (string) get_post_field('post_content', $post_id);
        $named = Summary::name_in_body($post_id, $body);
        if ($named !== $body) {
            wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $named]));
        }
        return $written;
    }

    /** @return string[]|WP_Error */
    private static function images_on_create(int $post_id, array $images, array &$report = [])
    {
        $body  = (string) get_post_field('post_content', $post_id);
        $media = Media::prepare($body, $images, $post_id);
        if ($media instanceof WP_Error) {
            return $media;
        }
        if ($media['content'] !== $body) {
            wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $media['content']]));
        }
        if ($media['featured']) {
            set_post_thumbnail($post_id, $media['featured']);
        }
        $report = $media['report'] ?? [];
        return ['images'];
    }

    /** @return string[]|WP_Error */
    private static function seo_on_create(int $post_id, array $seo)
    {
        $written = Seo_Adapter::write($post_id, $seo);
        if ($written instanceof WP_Error) {
            return $written->get_error_code() === 'sec_seo_empty' ? [] : $written;
        }
        return ['seo'];
    }

    /**
     * Terms, featured image and schedule: the parts of a post the editor screen has and the body does not.
     * `terms`: {taxonomy: [names]} replaces the post's terms in that taxonomy (created when missing).
     * `featured_image`: {id} for an existing attachment, or {url, alt} to sideload one; null removes it.
     * `publish_at`: ISO 8601 in the future schedules a draft (status future), or, with publish_mode dated_draft,
     * keeps it a draft with that date filled in; null returns it to an undated draft. A past date is refused: it
     * would publish the post the moment it is sent.
     *
     * @return string[]|WP_Error the fields changed
     */
    private static function extras(int $post_id, array $payload)
    {
        $changed = [];
        if (array_key_exists('terms', $payload) && is_array($payload['terms'])) {
            foreach ($payload['terms'] as $taxonomy => $names) {
                $taxonomy = sanitize_key((string) $taxonomy);
                if (!taxonomy_exists($taxonomy) || !is_array($names)) {
                    continue;
                }
                $set = wp_set_object_terms($post_id, array_values(array_map('sanitize_text_field', $names)), $taxonomy, false);
                if ($set instanceof WP_Error) {
                    $set->add_data(['status' => 400]);
                    return $set;
                }
            }
            $changed[] = 'terms';
        }
        if (array_key_exists('featured_image', $payload)) {
            $img = $payload['featured_image'];
            if ($img === null || $img === '') {
                delete_post_thumbnail($post_id);
            } elseif (is_array($img) && !empty($img['id'])) {
                $att = get_post((int) $img['id']);
                if (!$att || $att->post_type !== 'attachment' || !wp_attachment_is_image($att)) {
                    return new WP_Error('sec_bad_image', __('featured_image.id is not an image attachment.', 'seo-engine-connector'), ['status' => 400]);
                }
                set_post_thumbnail($post_id, (int) $img['id']);
            } elseif (is_array($img) && !empty($img['url'])) {
                // a URL the owner pasted on the draft page: any host, but named from the decoded file name
                $made   = [];
                $att_id = Media::sideload($img, $post_id, false, $made);
                if ($att_id instanceof WP_Error) {
                    $att_id->add_data(['status' => 400]);
                    return $att_id;
                }
                set_post_thumbnail($post_id, (int) $att_id);
            }
            $changed[] = 'featured_image';
        }
        if (array_key_exists('publish_at', $payload)) {
            $post = get_post($post_id);
            if ($post && in_array($post->post_status, ['draft', 'future', 'pending'], true)) {
                $when = $payload['publish_at'];
                if ($when === null || $when === '') {
                    wp_update_post(['ID' => $post_id, 'post_status' => 'draft', 'post_date' => '', 'post_date_gmt' => '0000-00-00 00:00:00', 'edit_date' => true]);
                } else {
                    $ts = strtotime((string) $when);
                    if (!$ts) {
                        return new WP_Error('sec_bad_date', __('publish_at is not a date.', 'seo-engine-connector'), ['status' => 400]);
                    }
                    if ($ts <= time()) {
                        return new WP_Error('sec_past_date', __('publish_at has passed, and a past date would publish the post at once. Send a future date, or none for an unpublished draft.', 'seo-engine-connector'), ['status' => 400]);
                    }
                    $local  = wp_date('Y-m-d H:i:s', $ts);
                    $gmt    = gmdate('Y-m-d H:i:s', $ts);
                    $status = ($payload['publish_mode'] ?? 'schedule') === 'dated_draft' ? 'draft' : 'future';
                    wp_update_post(['ID' => $post_id, 'post_status' => $status, 'post_date' => $local, 'post_date_gmt' => $gmt, 'edit_date' => true]);
                }
                $changed[] = 'publish_at';
            }
        }
        clean_post_cache($post_id);
        return $changed;
    }

    private static function latest_revision(int $post_id): ?int
    {
        $revisions = wp_get_post_revisions($post_id, ['posts_per_page' => 1, 'fields' => 'ids']);
        if (!$revisions) {
            return null;
        }
        return (int) reset($revisions);
    }

    /** Ask the usual page caches to drop the post. Harmless when none is active. */
    public static function purge(int $post_id): void
    {
        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($post_id);
        }
        if (function_exists('w3tc_flush_post')) {
            w3tc_flush_post($post_id);
        }
        do_action('litespeed_purge_post', $post_id);
        // Super Page Cache (WP Cloudflare Page Cache): purge this post's own address only. Its action purges the
        // whole site when handed an empty list, and a draft or scheduled post is not cached, so neither is sent.
        if (get_post_status($post_id) === 'publish' && ($url = get_permalink($post_id))) {
            do_action('swcfpc_purge_cache', [$url]);
        }
        do_action('seo_engine_connector_post_updated', $post_id);
    }
}
