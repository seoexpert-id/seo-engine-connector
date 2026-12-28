<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Authentication for the connector's REST routes.
 *
 * Two ways in, checked in this order:
 *  1. A site token issued on the settings screen, sent as
 *     `X-SEO-Engine-Token: sec_...` (or `Authorization: Bearer sec_...`).
 *     The request then runs as the administrator who issued the token, so
 *     every capability check downstream is a real WordPress check.
 *  2. A logged-in user with `edit_posts` (cookie or Application Password).
 *
 * Independently of both, when a header secret is configured every request
 * must carry `x-seo-engine: <secret>`. That is the same value the site owner
 * whitelists in Cloudflare, so a request that reached PHP without it is
 * either misconfigured or not from SEO Engine.
 */
final class Auth
{
    public const OPT_TOKEN_HASH    = 'sec_token_hash';
    public const OPT_TOKEN_HINT    = 'sec_token_hint';
    public const OPT_TOKEN_CREATED = 'sec_token_created';
    public const OPT_TOKEN_EXPIRES = 'sec_token_expires';   // unix time, 0 = never
    public const OPT_SERVICE_USER  = 'sec_service_user';
    public const OPT_HEADER_SECRET = 'sec_header_secret';
    public const OPT_LAST_SEEN     = 'sec_last_seen';       // unix time of SEO Engine's last accepted call, for the settings screen

    public const HEADER_TOKEN  = 'X-SEO-Engine-Token';
    public const HEADER_SECRET = 'x-seo-engine';

    /**
     * Issue a new token for $user_id, replacing any previous one.
     * The plain token is returned once and never stored.
     */
    public static function generate_token(int $user_id): string
    {
        $token = 'sec_' . wp_generate_password(40, false, false);
        update_option(self::OPT_TOKEN_HASH, self::hash($token), false);
        update_option(self::OPT_TOKEN_HINT, substr($token, -4), false);
        update_option(self::OPT_TOKEN_CREATED, time(), false);
        $days = (int) get_option('sec_token_lifetime_days', 0);
        update_option(self::OPT_TOKEN_EXPIRES, $days > 0 ? time() + $days * DAY_IN_SECONDS : 0, false);
        update_option(self::OPT_SERVICE_USER, $user_id, false);
        delete_option(self::OPT_LAST_SEEN);   // SEO Engine has not called with this token yet
        return $token;
    }

    public static function revoke_token(): void
    {
        delete_option(self::OPT_TOKEN_HASH);
        delete_option(self::OPT_TOKEN_HINT);
        delete_option(self::OPT_TOKEN_CREATED);
        delete_option(self::OPT_SERVICE_USER);
        Editor::forget();   // the editor box's key comes from the token and goes with it
        delete_option(self::OPT_LAST_SEEN);
    }

    public static function has_token(): bool
    {
        return (string) get_option(self::OPT_TOKEN_HASH, '') !== '';
    }

    public static function header_secret(): string
    {
        return (string) get_option(self::OPT_HEADER_SECRET, '');
    }

    public static function service_user_id(): int
    {
        return (int) get_option(self::OPT_SERVICE_USER, 0);
    }

    /**
     * REST permission callback shared by every connector route.
     *
     * @return true|WP_Error
     */
    public static function permission(WP_REST_Request $request)
    {
        if (!self::header_ok($request)) {
            return new WP_Error(
                'sec_header_required',
                __('Missing or invalid x-seo-engine header.', 'seo-engine-connector'),
                ['status' => 403]
            );
        }

        $token = self::request_token($request);
        if ($token !== '') {
            $stored = (string) get_option(self::OPT_TOKEN_HASH, '');
            if ($stored === '' || !hash_equals($stored, self::hash($token))) {
                return new WP_Error('sec_invalid_token', __('Invalid site token.', 'seo-engine-connector'), ['status' => 401]);
            }
            $expires = (int) get_option(self::OPT_TOKEN_EXPIRES, 0);
            if ($expires > 0 && time() > $expires) {
                return new WP_Error('sec_token_expired', __('The site token has expired. Rotate it under Settings, SEO Engine.', 'seo-engine-connector'), ['status' => 401]);
            }
            $uid = self::service_user_id();
            if ($uid <= 0 || !get_userdata($uid)) {
                return new WP_Error(
                    'sec_service_user_missing',
                    __('The user who issued this token no longer exists. Generate a new token.', 'seo-engine-connector'),
                    ['status' => 403]
                );
            }
            wp_set_current_user($uid);
            Editor::remember($token, (string) $request->get_header('x_seo_engine_app'));
            return true;
        }

        if (is_user_logged_in() && current_user_can('edit_posts')) {
            return true;
        }

        return new WP_Error(
            'sec_auth_required',
            __('Authentication required: send X-SEO-Engine-Token or authenticate with an Application Password.', 'seo-engine-connector'),
            ['status' => 401]
        );
    }

    /**
     * True when no header secret is configured, or the request carries it.
     */
    public static function header_ok(WP_REST_Request $request): bool
    {
        $secret = self::header_secret();
        if ($secret === '') {
            return true;
        }
        $sent = (string) $request->get_header(str_replace('-', '_', self::HEADER_SECRET));
        return $sent !== '' && hash_equals($secret, $sent);
    }

    private static function request_token(WP_REST_Request $request): string
    {
        $token = (string) $request->get_header(strtolower(str_replace('-', '_', self::HEADER_TOKEN)));
        if ($token === '') {
            $auth = (string) $request->get_header('authorization');
            if ($auth !== '' && stripos($auth, 'Bearer ') === 0) {
                $token = trim(substr($auth, 7));
            }
        }
        return trim($token);
    }

    private static function hash(string $token): string
    {
        return hash_hmac('sha256', $token, wp_salt('auth'));
    }
}
