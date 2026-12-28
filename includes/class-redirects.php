<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Addresses that answer 404, and the redirects SEO Engine adds for them.
 *
 * The log keeps, per path, how many visits came from people and how many from bots, when it was first and last asked
 * for, and the last page that linked to it: no IP addresses and no query strings. Probes for files the site never had
 * (wp-login.php, .env, images, scripts), for other software's endpoints (/graphql, /actuator, /phpmyadmin) and requests
 * that name themselves as their referrer (a scanner's habit) are left out before anything is written. Rows not seen for
 * 90 days are dropped and the table never holds more than 5,000. Only a 404 does any of this; other requests pay
 * nothing. Turn the log off with add_filter('sec_log_404', '__return_false').
 *
 * A redirect is served only to a request that would otherwise answer 404, after WordPress's own old-slug and canonical
 * redirects had their turn, so one can never hide a live page. WordPress's guess for a 404 (a page elsewhere with the
 * same slug) stands aside for an address SEO Engine holds a redirect for: the guess is not a live page at that address,
 * and on a site where two products' docs share slugs it sent visitors to the wrong product (0.24.2).
 */
final class Redirects
{
    public const OPT = 'sec_redirects';   // [from path => ['to' => url, 'code' => 301, 'added' => unix time]]
    public const OPT_DB = 'sec_404_db';
    private const DB_VERSION = '1';
    private const KEEP_DAYS = 90;
    private const MAX_ROWS = 5000;
    private const PROBE = '~\.(php\d?|aspx?|jsp|cgi|env|git|sql|bak|old|zip|tar|gz|rar|7z|ini|log|ya?ml|conf|cfg|swp|js|mjs|css|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|eot|otf|mp4|mp3|webm|pdf|txt|xml|json)$'
        . '|^/(wp-admin|wp-includes|wp-content|wp-json|cgi-bin|vendor|node_modules|\.well-known|\.git|\.env|xmlrpc|wp-login)'
        . '|/(feed|trackback|embed)/?$'
        // ponytail: endpoints no WordPress page is called; ambiguous words (/account, /login, /api) stay logged and SEO Engine sorts them
        . '|^/(graphql|graphiql|actuator|phpmyadmin|pma|server-status|administrator|swagger|openapi|_next|_ignition|cdn-cgi|cpanel|webmail|owa|ecp|boaform|solr|nacos|druid)(/|$)~i';
    private const BOT = '~bot|crawl|spider|slurp|fetch|curl|wget|python|httpclient|go-http|java/|headless|preview|scan|monitor|lighthouse~i';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sec_404';
    }

    public static function install(): void
    {
        if (get_option(self::OPT_DB) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . self::table() . " (
  hash char(32) NOT NULL,
  path varchar(500) NOT NULL,
  human int unsigned NOT NULL DEFAULT 0,
  bots int unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  referrer varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY  (hash),
  KEY last_seen (last_seen)
) " . $wpdb->get_charset_collate() . ';');
        update_option(self::OPT_DB, self::DB_VERSION, false);
    }

    /** "/old-guide" for "https://example.com/old-guide/?x=1", "/old-guide" itself, and "old-guide/". */
    public static function key(string $path): string
    {
        $path = '/' . ltrim(rawurldecode((string) (wp_parse_url($path, PHP_URL_PATH) ?? '')), '/');
        return $path === '/' ? '/' : untrailingslashit(substr($path, 0, 500));
    }

    /** do_redirect_guess_404_permalink: no guess for an address that has a redirect here, so serve() below sends it on. */
    public static function let_guess($guess): bool
    {
        if (!$guess) {
            return false;
        }
        $path = self::key((string) ($_SERVER['REQUEST_URI'] ?? ''));
        return $path === '/' || empty(((array) get_option(self::OPT, []))[$path]['to']);
    }

    /** template_redirect, after WordPress's own redirects: send a 404 on if SEO Engine redirected it, else count it. */
    public static function serve(): void
    {
        if (!is_404()) {
            return;
        }
        $path = self::key((string) ($_SERVER['REQUEST_URI'] ?? ''));
        if ($path === '/') {
            return;
        }
        $hit = ((array) get_option(self::OPT, []))[$path] ?? null;
        if (is_array($hit) && !empty($hit['to'])) {
            wp_safe_redirect((string) $hit['to'], (int) ($hit['code'] ?? 301), 'SEO Engine');
            exit;
        }
        self::log($path);
    }

    private static function log(string $path): void
    {
        $home = untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));   // a site in a folder: match from inside it
        $rel  = $home !== '' && str_starts_with($path, $home . '/') ? substr($path, strlen($home)) : $path;
        $ref  = substr((string) preg_replace('~[?#].*$~', '', (string) ($_SERVER['HTTP_REFERER'] ?? '')), 0, 500);
        if (!apply_filters('sec_log_404', true) || preg_match(self::PROBE, $rel) || self::self_referred($path, $ref)) {
            return;
        }
        self::install();
        global $wpdb;
        $ua  = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $bot = $ua === '' || preg_match(self::BOT, $ua);
        $now = current_time('mysql', true);
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . self::table() . ' (hash, path, human, bots, first_seen, last_seen, referrer) VALUES (%s, %s, %d, %d, %s, %s, %s)
             ON DUPLICATE KEY UPDATE human = human + VALUES(human), bots = bots + VALUES(bots), last_seen = VALUES(last_seen),
             referrer = IF(VALUES(referrer) = \'\', referrer, VALUES(referrer))',
            md5($path), $path, $bot ? 0 : 1, $bot ? 1 : 0, $now, $now, $ref
        ));
        if (mt_rand(1, 200) === 1) {
            self::prune();
        }
    }

    public static function prune(): void
    {
        global $wpdb;
        $t = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE last_seen < %s", gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS)));
        $over = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}") - self::MAX_ROWS;
        if ($over > 0) {   // a hard cap: bots-only rows go first, then one-off visits, oldest first
            $wpdb->query("DELETE FROM {$t} ORDER BY human > 0, human + bots > 1, last_seen ASC LIMIT " . (int) $over);
        }
    }

    /** A 404 that names itself as the page that linked to it: people never arrive that way, scanners do. */
    private static function self_referred(string $path, string $ref): bool
    {
        if ($ref === '') {
            return false;
        }
        $ref  = str_contains($ref, '://') ? $ref : 'http://' . $ref;
        $host = static fn(string $u): string => (string) preg_replace('~^www\.~', '', strtolower((string) wp_parse_url($u, PHP_URL_HOST)));
        return $host($ref) === $host(home_url()) && self::key($ref) === $path;
    }

    public static function routes(): void
    {
        register_rest_route(SEC_REST_NAMESPACE, '/not-found', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'not_found'],
            'permission_callback' => [Auth::class, 'permission'],
            'args'                => ['per_page' => ['type' => 'integer', 'default' => 500, 'minimum' => 1, 'maximum' => 2000, 'sanitize_callback' => 'absint']],
        ]);
        register_rest_route(SEC_REST_NAMESPACE, '/redirects', [
            ['methods' => 'GET', 'callback' => [self::class, 'all'], 'permission_callback' => [Auth::class, 'permission']],
            ['methods' => 'POST', 'callback' => [self::class, 'add'], 'permission_callback' => [Auth::class, 'permission']],
            ['methods' => 'DELETE', 'callback' => [self::class, 'remove'], 'permission_callback' => [Auth::class, 'permission']],
        ]);
    }

    /** The log, most asked for by people first, each row with the redirect it has now, if any. */
    public static function not_found(WP_REST_Request $request): array
    {
        self::install();
        self::prune();
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT path, human, bots, first_seen, last_seen, referrer FROM ' . self::table() . ' ORDER BY human DESC, bots DESC, last_seen DESC LIMIT %d',
            (int) $request['per_page']
        ), ARRAY_A);
        $redirects = (array) get_option(self::OPT, []);
        $iso = static fn(string $d): string => str_replace(' ', 'T', $d) . 'Z';
        return [
            'logging'   => (bool) apply_filters('sec_log_404', true),
            'keep_days' => self::KEEP_DAYS,
            'rows'      => array_map(static fn(array $r): array => [
                'path' => $r['path'], 'human' => (int) $r['human'], 'bots' => (int) $r['bots'], 'first_seen' => $iso($r['first_seen']),
                'last_seen' => $iso($r['last_seen']), 'referrer' => $r['referrer'], 'redirect' => (string) ($redirects[$r['path']]['to'] ?? ''),
            ], $rows),
        ];
    }

    public static function all(): array
    {
        return (array) get_option(self::OPT, []);
    }

    /** @return array|WP_Error */
    public static function add(WP_REST_Request $request)
    {
        if (!current_user_can('manage_options')) {
            return new WP_Error('sec_forbidden', __('Only an administrator can add redirects.', 'seo-engine-connector'), ['status' => 403]);
        }
        $from = self::key((string) $request->get_param('from'));
        $to   = trim((string) $request->get_param('to'));
        $code = in_array((int) $request->get_param('code'), [301, 302, 307, 308], true) ? (int) $request->get_param('code') : 301;
        if ($from === '/' || $to === '') {
            return new WP_Error('sec_redirect_incomplete', __('A redirect needs the address it comes from and the page it goes to.', 'seo-engine-connector'), ['status' => 400]);
        }
        if (!wp_parse_url($to, PHP_URL_HOST)) {
            $to = home_url('/' . ltrim($to, '/'));
        }
        $to = esc_url_raw($to);
        if (strcasecmp((string) wp_parse_url($to, PHP_URL_HOST), (string) wp_parse_url(home_url(), PHP_URL_HOST)) !== 0) {
            return new WP_Error('sec_redirect_offsite', __('A redirect can only go to a page on this site.', 'seo-engine-connector'), ['status' => 400]);
        }
        $target = self::key($to);
        $all    = (array) get_option(self::OPT, []);
        if ($target === $from) {
            return new WP_Error('sec_redirect_loop', __('That redirect would send the address to itself.', 'seo-engine-connector'), ['status' => 400]);
        }
        if (isset($all[$target])) {
            /* translators: 1: target path, 2: where it goes */
            return new WP_Error('sec_redirect_chain', sprintf(__('%1$s is itself redirected to %2$s. Send it straight to the final page.', 'seo-engine-connector'), $target, $all[$target]['to']), ['status' => 409]);
        }
        $live = url_to_postid(home_url($from));
        if ($live && get_post_status($live) === 'publish') {
            /* translators: %s: path */
            return new WP_Error('sec_redirect_live', sprintf(__('%s is a live page on this site; it is not redirected.', 'seo-engine-connector'), $from), ['status' => 409]);
        }
        $was = $all[$from] ?? null;
        $all[$from] = ['to' => $to, 'code' => $code, 'added' => time()];
        update_option(self::OPT, $all, false);
        return ['from' => $from, 'to' => $to, 'code' => $code, 'replaced' => $was];
    }

    /** @return array|WP_Error */
    public static function remove(WP_REST_Request $request)
    {
        if (!current_user_can('manage_options')) {
            return new WP_Error('sec_forbidden', __('Only an administrator can remove redirects.', 'seo-engine-connector'), ['status' => 403]);
        }
        $from = self::key((string) $request->get_param('from'));
        $all  = (array) get_option(self::OPT, []);
        $was  = $all[$from] ?? null;
        unset($all[$from]);
        update_option(self::OPT, $all, false);
        return ['from' => $from, 'removed' => $was !== null, 'was' => $was];
    }
}
