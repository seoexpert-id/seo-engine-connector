<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What this site is made of, reported so SEO Engine configures itself
 * instead of being told: post types, taxonomies, field groups, the SEO and
 * custom-fields plugins, structured-data emitters, llms.txt, and the other
 * plugins whose presence changes what SEO Engine should do.
 */
final class Discovery
{
    /** Built-in post types that are never content. */
    private const SKIP_TYPES = [
        'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset',
        'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part',
        'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face',
        'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page',
    ];

    /** Plugin directory => what its presence means for SEO Engine. */
    private const KNOWN_PLUGINS = [
        'wpnm'                        => 'wpnm',
        'markdown-for-agents'         => 'markdown_for_agents',
        'link-whisper'                => 'link_whisper',
        'link-whisper-premium'        => 'link_whisper',
        'indexnow'                    => 'indexnow',
        'google-site-kit'             => 'site_kit',
        'classic-editor'              => 'classic_editor',
        'elementor'                   => 'elementor',
        'elementor-pro'               => 'elementor',
        'js_composer'                 => 'wpbakery',
        'beaver-builder-lite-version' => 'beaver_builder',
        'divi-builder'                => 'divi',
        'litespeed-cache'             => 'litespeed_cache',
        'wp-rocket'                   => 'wp_rocket',
        'w3-total-cache'              => 'w3_total_cache',
        'wp-super-cache'              => 'wp_super_cache',
        'redirection'                 => 'redirection',
        'polylang'                    => 'polylang',
        'sitepress-multilingual-cms'  => 'wpml',
        'woocommerce'                 => 'woocommerce',
    ];

    public static function build(): array
    {
        global $wp_version;

        $seo    = Seo_Adapter::detect();
        $fields = Fields::plugin();
        $theme  = wp_get_theme();

        return [
            'connector' => [
                'version'         => SEC_VERSION,
                'namespace'       => SEC_REST_NAMESPACE,
                'service_user'    => self::user_summary(Auth::service_user_id()),
                'header_required' => Auth::header_secret() !== '',
                'generated_at'    => gmdate('c'),
            ],
            'site' => [
                'name'                => (string) get_bloginfo('name'),
                'description'         => (string) get_bloginfo('description'),
                'home_url'            => home_url('/'),
                'site_url'            => site_url('/'),
                'wp_version'          => (string) $wp_version,
                'php_version'         => PHP_VERSION,
                'locale'              => get_locale(),
                'timezone'            => (string) (get_option('timezone_string') ?: ('UTC' . (float) get_option('gmt_offset'))),
                'permalink_structure' => (string) get_option('permalink_structure'),
                'is_multisite'        => is_multisite(),
                'https'               => str_starts_with(home_url('/'), 'https://'),
                'posts_page'          => (int) get_option('page_for_posts'),
                'front_page'          => (int) get_option('page_on_front'),
            ],
            'theme' => [
                'slug'    => (string) $theme->get_stylesheet(),
                'name'    => (string) $theme->get('Name'),
                'version' => (string) $theme->get('Version'),
                'parent'  => $theme->parent() ? (string) $theme->parent()->get_stylesheet() : '',
            ],
            'seo_plugin'       => $seo,
            'custom_fields'    => $fields,
            'known_plugins'    => self::known_plugins(),
            'active_plugins'   => array_values(self::active_plugins()),
            'post_types'       => self::post_types(),
            'taxonomies'       => self::taxonomies(),
            'field_groups'     => Fields::groups(),
            'summary_box'      => Summary::available(),
            'media'            => ['hosts' => Media::hosts(), 'reach' => Media::reach()],
            'schema_emitters'  => self::schema_emitters($seo['slug']),
            'llms_txt'         => self::llms_txt(),
            'indexnow_key'     => Indexnow::key(),
            'rest_namespaces'  => rest_get_server()->get_namespaces(),
        ];
    }

    /**
     * Active plugins keyed by plugin file: [name, version, slug].
     *
     * @return array<string, array{file:string,slug:string,name:string,version:string,text_domain:string}>
     */
    public static function active_plugins(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all    = get_plugins();
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        $cache = [];
        foreach ($active as $file) {
            $data = $all[$file] ?? null;
            $cache[$file] = [
                'file'        => (string) $file,
                'slug'        => (string) (str_contains($file, '/') ? dirname($file) : basename($file, '.php')),
                'name'        => (string) ($data['Name'] ?? $file),
                'version'     => (string) ($data['Version'] ?? ''),
                'text_domain' => (string) ($data['TextDomain'] ?? ''),
            ];
        }
        return $cache;
    }

    private static function known_plugins(): array
    {
        $out = [];
        foreach (self::active_plugins() as $info) {
            $key = self::KNOWN_PLUGINS[$info['slug']] ?? null;
            if ($key === null) {
                continue;
            }
            $entry = ['slug' => $info['slug'], 'name' => $info['name'], 'version' => $info['version']];
            if ($key === 'markdown_for_agents' && class_exists('MDAgents_Settings')) {
                $entry['access_mode']  = (string) \MDAgents_Settings::get('access_mode', 'public');
                $entry['rest_enabled'] = (bool) \MDAgents_Settings::get('enable_rest', 1);
                $entry['post_types']   = method_exists('MDAgents_Settings', 'get_allowed_post_types')
                    ? (array) \MDAgents_Settings::get_allowed_post_types() : [];
            }
            $out[$key] = $entry;
        }
        return $out;
    }

    /**
     * Slugs of the post types that hold content: public or REST-visible,
     * minus WordPress internals.
     *
     * @return string[]
     */
    public static function content_post_types(): array
    {
        $out = [];
        foreach (get_post_types(['public' => true], 'objects') as $slug => $type) {
            // Public types only: REST-visible internals (block patterns,
            // media-like helper types) are not content anyone can rank.
            if (in_array($slug, self::SKIP_TYPES, true)) {
                continue;
            }
            $out[] = (string) $slug;
        }
        return $out;
    }

    private static function post_types(): array
    {
        $out = [];
        foreach (self::content_post_types() as $slug) {
            $type   = get_post_type_object($slug);
            $counts = (array) wp_count_posts($slug);
            $out[] = [
                'slug'         => (string) $slug,
                'label'        => (string) $type->label,
                'singular'     => (string) ($type->labels->singular_name ?? $type->label),
                'public'       => (bool) $type->public,
                'show_in_rest' => (bool) $type->show_in_rest,
                'rest_base'    => (string) ($type->rest_base ?: $slug),
                'hierarchical' => (bool) $type->hierarchical,
                'has_archive'  => (bool) $type->has_archive,
                'builtin'      => (bool) $type->_builtin,
                'supports'     => array_keys(array_filter((array) get_all_post_type_supports($slug))),
                'taxonomies'   => array_values(get_object_taxonomies($slug)),
                'counts'       => [
                    'publish' => (int) ($counts['publish'] ?? 0),
                    'draft'   => (int) ($counts['draft'] ?? 0),
                    'pending' => (int) ($counts['pending'] ?? 0),
                    'private' => (int) ($counts['private'] ?? 0),
                    'future'  => (int) ($counts['future'] ?? 0),
                ],
            ];
        }
        return $out;
    }

    private static function taxonomies(): array
    {
        $out = [];
        foreach (get_taxonomies([], 'objects') as $slug => $tax) {
            if (!$tax->public && empty($tax->show_in_rest)) {
                continue;
            }
            $types = array_values(array_diff((array) $tax->object_type, self::SKIP_TYPES));
            if (!$types) {
                continue;
            }
            $count = wp_count_terms(['taxonomy' => $slug, 'hide_empty' => false]);
            $out[] = [
                'slug'         => (string) $slug,
                'label'        => (string) $tax->label,
                'public'       => (bool) $tax->public,
                'show_in_rest' => (bool) $tax->show_in_rest,
                'rest_base'    => (string) ($tax->rest_base ?: $slug),
                'hierarchical' => (bool) $tax->hierarchical,
                'object_types' => $types,
                'term_count'   => is_wp_error($count) ? 0 : (int) $count,
            ];
        }
        return $out;
    }

    /**
     * Callbacks on wp_head whose name suggests they print structured data.
     * A heuristic, but it tells SEO Engine which theme or plugin owns the
     * JSON-LD without fetching the page.
     */
    private static function schema_emitters(string $seo_slug): array
    {
        $out = [];
        if (in_array($seo_slug, ['yoast', 'rank-math', 'aioseo', 'seopress', 'slim-seo'], true)) {
            $out[] = ['source' => 'seo_plugin', 'name' => $seo_slug, 'priority' => null];
        }
        $hooks = $GLOBALS['wp_filter']['wp_head'] ?? null;
        if (!$hooks || empty($hooks->callbacks)) {
            return $out;
        }
        foreach ($hooks->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $cb) {
                $name = self::callback_name($cb['function'] ?? null);
                if ($name !== '' && preg_match('/schema|jsonld|json_ld|structured|ld_json|ldjson/i', $name)) {
                    $out[] = ['source' => 'wp_head', 'name' => $name, 'priority' => (int) $priority];
                }
            }
        }
        return $out;
    }

    /**
     * @param mixed $fn
     */
    private static function callback_name($fn): string
    {
        if (is_string($fn)) {
            return $fn;
        }
        if (is_array($fn) && count($fn) === 2) {
            $cls = is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0];
            return $cls . '::' . (string) $fn[1];
        }
        return '';
    }

    private static function llms_txt(): array
    {
        $url = home_url('/llms.txt');
        foreach (self::active_plugins() as $info) {
            if ($info['slug'] === 'wpnm') {
                return ['url' => $url, 'provider' => 'wpnm'];
            }
        }
        if (class_exists('MDAgents_Settings') && \MDAgents_Settings::get('enable_llms_txt', 1)) {
            return ['url' => $url, 'provider' => 'markdown_for_agents'];
        }
        if (is_file(ABSPATH . 'llms.txt')) {
            return ['url' => $url, 'provider' => 'static_file'];
        }
        return ['url' => $url, 'provider' => 'none'];
    }

    private static function user_summary(int $id): ?array
    {
        $user = $id > 0 ? get_userdata($id) : null;
        if (!$user) {
            return null;
        }
        return ['id' => (int) $user->ID, 'login' => (string) $user->user_login, 'name' => (string) $user->display_name];
    }
}
