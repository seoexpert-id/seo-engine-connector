<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One interface over whichever SEO plugin the site runs.
 *
 * Detection is by active plugin file, not by constants, so a site that swaps
 * Yoast for Rank Math tomorrow reports correctly without a connector update.
 */
final class Seo_Adapter
{
    /** plugin file => [slug, name] */
    private const KNOWN = [
        'wordpress-seo/wp-seo.php'                    => ['yoast', 'Yoast SEO'],
        'wordpress-seo-premium/wp-seo-premium.php'    => ['yoast', 'Yoast SEO Premium'],
        'slim-seo/slim-seo.php'                       => ['slim-seo', 'Slim SEO'],
        'seo-by-rank-math/rank-math.php'              => ['rank-math', 'Rank Math'],
        'all-in-one-seo-pack/all_in_one_seo_pack.php' => ['aioseo', 'All in One SEO'],
        'wp-seopress/seopress.php'                    => ['seopress', 'SEOPress'],
        'squirrly-seo/squirrly.php'                   => ['squirrly', 'Squirrly SEO'],
    ];

    /**
     * @return array{slug:string,name:string,version:string,file:string}
     */
    public static function detect(): array
    {
        foreach (Discovery::active_plugins() as $file => $info) {
            if (isset(self::KNOWN[$file])) {
                [$slug, $name] = self::KNOWN[$file];
                return ['slug' => $slug, 'name' => $name, 'version' => $info['version'], 'file' => $file];
            }
        }
        // Yoast Premium ships alongside the free plugin; the free file may be
        // the one that matched above. Constants cover an unusual layout.
        if (defined('WPSEO_VERSION')) {
            return ['slug' => 'yoast', 'name' => 'Yoast SEO', 'version' => (string) WPSEO_VERSION, 'file' => ''];
        }
        return ['slug' => 'none', 'name' => '', 'version' => '', 'file' => ''];
    }

    /**
     * Resolved SEO fields for a post, as the search engine sees them.
     *
     * @return array{plugin:string,title:string,description:string,focus_keyword:string,canonical:string,noindex:bool,raw:array}
     */
    public static function meta_for(int $post_id): array
    {
        $plugin = self::detect()['slug'];
        $out = [
            'plugin'        => $plugin,
            'title'         => '',
            'description'   => '',
            'focus_keyword' => '',
            'canonical'     => '',
            'noindex'       => false,
            'raw'           => [],
        ];

        switch ($plugin) {
            case 'yoast':
                $out['raw'] = [
                    'title'       => (string) get_post_meta($post_id, '_yoast_wpseo_title', true),
                    'description' => (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true),
                    'focus_kw'    => (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true),
                    'canonical'   => (string) get_post_meta($post_id, '_yoast_wpseo_canonical', true),
                    'noindex'     => (string) get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true),
                ];
                $out['focus_keyword'] = $out['raw']['focus_kw'];
                $out['canonical']     = $out['raw']['canonical'];
                $out['noindex']       = $out['raw']['noindex'] === '1';
                if (function_exists('YoastSEO')) {
                    try {
                        $meta = \YoastSEO()->meta->for_post($post_id);
                        if ($meta) {
                            $out['title']       = (string) ($meta->title ?? '');
                            $out['description'] = (string) ($meta->description ?? '');
                            if ($out['canonical'] === '') {
                                $out['canonical'] = (string) ($meta->canonical ?? '');
                            }
                            $robots = (array) ($meta->robots ?? []);
                            if (($robots['index'] ?? '') === 'noindex') {
                                $out['noindex'] = true;
                            }
                        }
                    } catch (\Throwable $e) {
                        // fall through to raw values
                    }
                }
                break;

            case 'slim-seo':
                $data = get_post_meta($post_id, 'slim_seo', true);
                $data = is_array($data) ? $data : [];
                $out['raw']         = $data;
                $out['title']       = (string) ($data['title'] ?? '');
                $out['description'] = (string) ($data['description'] ?? '');
                $out['canonical']   = (string) ($data['canonical'] ?? '');
                $out['noindex']     = !empty($data['noindex']);
                break;

            case 'rank-math':
                $out['raw'] = [
                    'title'       => (string) get_post_meta($post_id, 'rank_math_title', true),
                    'description' => (string) get_post_meta($post_id, 'rank_math_description', true),
                    'focus_kw'    => (string) get_post_meta($post_id, 'rank_math_focus_keyword', true),
                    'canonical'   => (string) get_post_meta($post_id, 'rank_math_canonical_url', true),
                    'robots'      => (array) get_post_meta($post_id, 'rank_math_robots', true),
                ];
                $out['title']         = $out['raw']['title'];
                $out['description']   = $out['raw']['description'];
                $out['focus_keyword'] = $out['raw']['focus_kw'];
                $out['canonical']     = $out['raw']['canonical'];
                $out['noindex']       = in_array('noindex', $out['raw']['robots'], true);
                break;

            case 'seopress':
                $out['raw'] = [
                    'title'       => (string) get_post_meta($post_id, '_seopress_titles_title', true),
                    'description' => (string) get_post_meta($post_id, '_seopress_titles_desc', true),
                    'focus_kw'    => (string) get_post_meta($post_id, '_seopress_analysis_target_kw', true),
                    'canonical'   => (string) get_post_meta($post_id, '_seopress_robots_canonical', true),
                    'noindex'     => (string) get_post_meta($post_id, '_seopress_robots_index', true),
                ];
                $out['title']         = $out['raw']['title'];
                $out['description']   = $out['raw']['description'];
                $out['focus_keyword'] = $out['raw']['focus_kw'];
                $out['canonical']     = $out['raw']['canonical'];
                $out['noindex']       = $out['raw']['noindex'] === 'yes';
                break;

            case 'aioseo':
                // AIOSEO 4 keeps its data in its own table; the model class reads it.
                if (class_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post')) {
                    try {
                        $row = \AIOSEO\Plugin\Common\Models\Post::getPost($post_id);
                        $out['raw'] = [
                            'title'       => (string) ($row->title ?? ''),
                            'description' => (string) ($row->description ?? ''),
                            'canonical'   => (string) ($row->canonical_url ?? ''),
                            'noindex'     => !empty($row->robots_noindex),
                        ];
                        $out['title']       = $out['raw']['title'];
                        $out['description'] = $out['raw']['description'];
                        $out['canonical']   = $out['raw']['canonical'];
                        $out['noindex']     = (bool) $out['raw']['noindex'];
                    } catch (\Throwable $e) {
                        // leave empty
                    }
                }
                break;
        }

        // Plugin surfaces can come back empty in REST context (Yoast's meta
        // surface does), so the stored value wins before any fallback.
        if ($out['description'] === '' && !empty($out['raw']['description'])) {
            $out['description'] = self::render_vars((string) $out['raw']['description'], $post_id);
        }
        if ($out['title'] === '' && !empty($out['raw']['title'])) {
            $out['title'] = self::render_vars((string) $out['raw']['title'], $post_id);
        }

        // Every plugin falls back to the post's own title/excerpt when a field
        // is unset, so SEO Engine always gets what the page will actually show.
        if ($out['title'] === '') {
            $out['title'] = html_entity_decode(get_the_title($post_id), ENT_QUOTES, 'UTF-8');
        }
        if ($out['description'] === '') {
            $out['description'] = wp_strip_all_tags((string) get_the_excerpt($post_id));
        }
        return $out;
    }

    /**
     * Write the SEO title and/or meta description through whichever plugin
     * is active. An empty string clears the field back to the plugin's
     * template. Returns the keys written, or WP_Error when nothing can
     * store them. Values go to update_post_meta() slashed: it takes one
     * level of slashes off, and a bare value would lose its backslashes.
     *
     * @param array{title?:string,description?:string} $seo
     * @return string[]|\WP_Error
     */
    public static function write(int $post_id, array $seo)
    {
        $plugin = self::detect()['slug'];
        $title  = array_key_exists('title', $seo) ? wp_strip_all_tags((string) $seo['title']) : null;
        $desc   = array_key_exists('description', $seo) ? wp_strip_all_tags((string) $seo['description']) : null;
        $focus  = array_key_exists('focus_keyphrase', $seo) ? sanitize_text_field((string) $seo['focus_keyphrase']) : null;
        if ($title === null && $desc === null && $focus === null) {
            return new \WP_Error('sec_seo_empty', __('seo needs a title and/or a description.', 'seo-engine-connector'), ['status' => 400]);
        }

        $meta_keys = [
            'yoast'     => ['_yoast_wpseo_title', '_yoast_wpseo_metadesc'],
            'rank-math' => ['rank_math_title', 'rank_math_description'],
            'seopress'  => ['_seopress_titles_title', '_seopress_titles_desc'],
        ];
        $written = [];

        if (isset($meta_keys[$plugin])) {
            [$title_key, $desc_key] = $meta_keys[$plugin];
            if ($title !== null) {
                $title === '' ? delete_post_meta($post_id, $title_key) : update_post_meta($post_id, $title_key, wp_slash($title));
                $written[] = 'title';
            }
            if ($desc !== null) {
                $desc === '' ? delete_post_meta($post_id, $desc_key) : update_post_meta($post_id, $desc_key, wp_slash($desc));
                $written[] = 'description';
            }
            if ($plugin === 'yoast' && $focus !== null) {
                $focus === '' ? delete_post_meta($post_id, '_yoast_wpseo_focuskw') : update_post_meta($post_id, '_yoast_wpseo_focuskw', wp_slash($focus));
                $written[] = 'focus_keyphrase';
            }
            if ($plugin === 'yoast') {
                self::refresh($post_id);
            }
            return $written;
        }

        if ($plugin === 'slim-seo') {
            $data = get_post_meta($post_id, 'slim_seo', true);
            $data = is_array($data) ? $data : [];
            if ($title !== null) {
                $title === '' ? $data = array_diff_key($data, ['title' => 1]) : $data['title'] = $title;
                $written[] = 'title';
            }
            if ($desc !== null) {
                $desc === '' ? $data = array_diff_key($data, ['description' => 1]) : $data['description'] = $desc;
                $written[] = 'description';
            }
            update_post_meta($post_id, 'slim_seo', wp_slash($data));   // the whole array: what it already held must not lose its backslashes either
            return $written;
        }

        if ($plugin === 'aioseo' && class_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post')) {
            try {
                $row = \AIOSEO\Plugin\Common\Models\Post::getPost($post_id);
                if ($title !== null) {
                    $row->title = $title;
                    $written[] = 'title';
                }
                if ($desc !== null) {
                    $row->description = $desc;
                    $written[] = 'description';
                }
                $row->post_id = $post_id;
                $row->save();
                return $written;
            } catch (\Throwable $e) {
                return new \WP_Error('sec_seo_write', $e->getMessage(), ['status' => 500]);
            }
        }

        return new \WP_Error(
            'sec_no_seo_plugin',
            __('No supported SEO plugin is active, so there is nowhere to store the title and description.', 'seo-engine-connector'),
            ['status' => 409]
        );
    }

    /** Expand template variables such as %%sitename%% / %sitename% where the plugin can, strip them otherwise. */
    private static function render_vars(string $value, int $post_id): string
    {
        if (function_exists('wpseo_replace_vars')) {
            $post = get_post($post_id);
            if ($post) {
                $value = (string) wpseo_replace_vars($value, $post);
            }
        }
        $value = preg_replace('/%%?[a-z_]+%%?/i', '', $value) ?? $value;
        return trim(html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Yoast serves titles, descriptions and the sharing picture from its
     * indexable table, which it only refreshes lazily after a meta write, and
     * not at all when only the featured image changes. Rebuild it now so the
     * page, and our own read-back, reflect the change immediately.
     */
    public static function refresh(int $post_id): void
    {
        if (!function_exists('YoastSEO')) {
            return;
        }
        try {
            $classes    = \YoastSEO()->classes;
            $repository = $classes->get(\Yoast\WP\SEO\Repositories\Indexable_Repository::class);
            $builder    = $classes->get(\Yoast\WP\SEO\Builders\Indexable_Builder::class);
            $indexable  = $repository->find_by_id_and_type($post_id, 'post', false);
            if ($indexable) {
                $builder->build($indexable);
            } else {
                $repository->find_by_id_and_type($post_id, 'post');
            }
        } catch (\Throwable $e) {
            // Yoast will catch up on its own schedule; the meta itself is saved.
        }
    }
}
