<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * New versions come from the plugin's public GitHub repository through WordPress's own update check. The Update URI
 * header names the repository, so WordPress calls check() for this plugin instead of offering one from WordPress.org.
 * Each release there carries the ZIP WordPress installs and update.json, which describes it. Nothing installs on its
 * own: the site admin clicks Update on the Plugins screen, or turns on auto-updates for this plugin there.
 */
final class Updates
{
    /** The repository, exactly as in the Update URI header of seo-engine-connector.php. */
    public const REPO = 'https://github.com/seoexpert-id/seo-engine-connector';

    /** The host in that header, which WordPress names its filter after. Other plugins on GitHub share the filter. */
    public const HOST = 'github.com';

    /** Named in every update since 0.24.0, so WordPress asks info() for the "View details" pop-up. */
    public const SLUG = 'seo-engine-connector';

    /**
     * @param array|false $update
     * @return array|false
     */
    public static function check($update, array $data, string $file)
    {
        if ($file !== plugin_basename(SEC_FILE)) {
            return $update;
        }
        $info = self::latest();
        if ($info === null || empty($info['package'])) {
            return $update;
        }
        $offer = [
            'slug'         => self::SLUG,
            'version'      => (string) $info['version'],
            'package'      => (string) $info['package'],
            'url'          => (string) ($info['url'] ?? ''),
            'requires'     => (string) ($info['requires'] ?? ''),
            'requires_php' => (string) ($info['requires_php'] ?? ''),
            'tested'       => self::tested($info),
        ];
        // the icon beside the plugin on the Plugins and Updates screens, and the banner of its details pop-up
        foreach (['icons', 'banners'] as $field) {
            if (!empty($info[$field]) && is_array($info[$field])) {
                $offer[$field] = array_map('esc_url_raw', array_filter($info[$field], 'is_string'));
            }
        }
        return $offer;
    }

    /**
     * The "View details" pop-up (plugins_api, plugin_information). WordPress.org knows nothing about this plugin, so
     * its newest release describes it: version, compatibility, banner, description, installation and changelog. A
     * failure is an error rather than a pass, or WordPress would ask WordPress.org about a plugin of the same slug.
     *
     * @param false|object|array $res
     * @return false|object|array|\WP_Error
     */
    public static function info($res, $action, $args)
    {
        if ($action !== 'plugin_information' || !isset($args->slug) || $args->slug !== self::SLUG) {
            return $res;
        }
        $info = self::latest();
        if ($info === null) {
            return new \WP_Error('sec_info', __('GitHub could not be reached for this plugin\'s details. Try again in a moment.', 'seo-engine-connector'));
        }
        $author = esc_html((string) ($info['author'] ?? 'SEO Engine'));
        return (object) [
            'name'         => (string) ($info['name'] ?? 'SEO Engine Connector'),
            'slug'         => self::SLUG,
            'version'      => (string) $info['version'],
            // WordPress shows author as HTML; an anchor is the shape it expects
            'author'       => !empty($info['author_url']) ? sprintf('<a href="%s">%s</a>', esc_url((string) $info['author_url']), $author) : $author,
            'homepage'     => esc_url_raw((string) ($info['homepage'] ?? '')),
            'requires'     => (string) ($info['requires'] ?? ''),
            'tested'       => self::tested($info),
            'requires_php' => (string) ($info['requires_php'] ?? ''),
            'banners'      => array_map('esc_url_raw', array_filter((array) ($info['banners'] ?? []), 'is_string')),
            'sections'     => array_map('wp_kses_post', array_filter((array) ($info['sections'] ?? []), 'is_string')),
        ];
    }

    /** The newest release's update.json, or null when it cannot be read. */
    private static function latest(): ?array
    {
        // A constant, never an option: only someone who can edit wp-config.php may point updates somewhere else.
        $url = defined('SEC_UPDATE_URL') ? (string) SEC_UPDATE_URL : self::REPO . '/releases/latest/download/update.json';
        // WordPress's own user agent names the site; GitHub has no need to know which sites run the plugin
        $res = wp_remote_get($url, ['timeout' => 10, 'user-agent' => 'SEO-Engine-Connector/' . SEC_VERSION]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return null;
        }
        $info = json_decode((string) wp_remote_retrieve_body($res), true);
        return is_array($info) && !empty($info['version']) ? $info : null;
    }

    /** "7.1" covers 7.1.4, as WordPress.org reads it; WordPress compares full versions and would call that untested. */
    private static function tested(array $info): string
    {
        $tested = (string) ($info['tested'] ?? '');
        $wp     = get_bloginfo('version');
        return str_starts_with($wp, $tested . '.') ? $wp : $tested;
    }
}
