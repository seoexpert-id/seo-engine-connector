<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;
use WP_Post;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A box in the post editor listing the changes waiting in SEO Engine for that post, so whoever edits the page sees
 * them before an edit here outdates one.
 *
 * Read-only both ways: the box asks SEO Engine and writes nothing to the post. SEO Engine knows the site by a key
 * derived from the site token. The plugin keeps that key (never the token) and SEO Engine's address, both learned from
 * SEO Engine's own authenticated calls, so nothing is set up by hand.
 */
final class Editor
{
    public const OPT_KEY = 'sec_editor_key';
    public const OPT_APP = 'sec_app_url';

    /** The hosted SEO Engine, until a call has said which one this site belongs to. */
    public const HOSTED = 'https://engine.seoexpert.id';

    /** The address of the SEO Engine that calls this site with its token. */
    public static function app(): string
    {
        $app = (string) get_option(self::OPT_APP, '');
        return $app !== '' ? $app : self::HOSTED;
    }

    /** Called once SEO Engine's token is accepted. Writes only when something changed. */
    public static function remember(string $token, string $app): void
    {
        $key = hash_hmac('sha256', 'seo-engine-editor', $token);
        if (get_option(self::OPT_KEY) !== $key) {
            update_option(self::OPT_KEY, $key, false);
        }
        $app = untrailingslashit(esc_url_raw($app));
        if ($app !== '' && get_option(self::OPT_APP) !== $app) {
            update_option(self::OPT_APP, $app, false);
        }
        // the settings screen's "Last call"; a sync makes hundreds of calls, so it is written at most every 10 minutes
        if ((int) get_option(Auth::OPT_LAST_SEEN, 0) < time() - 10 * MINUTE_IN_SECONDS) {
            update_option(Auth::OPT_LAST_SEEN, time(), false);
        }
    }

    public static function forget(): void
    {
        delete_option(self::OPT_KEY);
    }

    /** The box shows once SEO Engine has called with this version, on posts of a public type that exist. */
    public static function add_box(string $post_type, $post): void
    {
        $type = get_post_type_object($post_type);
        if (!$post instanceof WP_Post || $post->post_status === 'auto-draft' || !$type || !$type->public || !get_option(self::OPT_KEY)) {
            return;
        }
        add_meta_box('sec-editor', __('SEO Engine', 'seo-engine-connector'), [self::class, 'render'], null, 'side', 'high');
        wp_enqueue_style('sec-tokens', plugins_url('assets/css/sec-tokens.css', SEC_FILE), [], SEC_VERSION);
        wp_enqueue_style('sec-admin', plugins_url('assets/css/sec-admin.css', SEC_FILE), ['sec-tokens'], SEC_VERSION);
        wp_enqueue_script('sec-editor', plugins_url('assets/editor.js', SEC_FILE), ['wp-api-fetch'], SEC_VERSION, true);
    }

    public static function render(WP_Post $post): void
    {
        printf('<div id="sec-waiting" class="sec-box" data-post="%d"><p>%s</p></div>', (int) $post->ID, esc_html__('Checking SEO Engine…', 'seo-engine-connector'));
    }

    public static function routes(): void
    {
        register_rest_route(SEC_REST_NAMESPACE, '/editor/waiting/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'waiting'],
            'permission_callback' => static fn(WP_REST_Request $r): bool => current_user_can('edit_post', (int) $r['id']),
        ]);
    }

    /** @return array|WP_Error What SEO Engine lists for the post, as it sent it. */
    public static function waiting(WP_REST_Request $request)
    {
        $app = (string) get_option(self::OPT_APP, '');
        $key = (string) get_option(self::OPT_KEY, '');
        if ($app === '' || $key === '') {
            return new WP_Error('sec_editor_unpaired', __('SEO Engine has not called this site since the connector was updated. The box works after its next sync.', 'seo-engine-connector'), ['status' => 409]);
        }
        $r = wp_remote_get($app . '/api/connector/waiting/' . (int) $request['id'], [
            'timeout' => 8,
            'headers' => ['X-SEO-Engine-Site' => home_url('/'), 'X-SEO-Engine-Key' => $key, 'Accept' => 'application/json'],
        ]);
        if (is_wp_error($r)) {
            /* translators: %s: the error */
            return new WP_Error('sec_editor_unreachable', sprintf(__('SEO Engine could not be reached: %s', 'seo-engine-connector'), $r->get_error_message()), ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($r);
        $data = json_decode((string) wp_remote_retrieve_body($r), true);
        if ($code === 401) {
            return new WP_Error('sec_editor_unknown', __('SEO Engine did not recognise this site. It will after its next sync with the current site token.', 'seo-engine-connector'), ['status' => 502]);
        }
        if ($code !== 200 || !is_array($data)) {
            /* translators: %d: HTTP status */
            return new WP_Error('sec_editor_failed', sprintf(__('SEO Engine answered HTTP %d.', 'seo-engine-connector'), $code), ['status' => 502]);
        }
        return $data;
    }
}
