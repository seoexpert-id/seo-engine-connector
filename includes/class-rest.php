<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST routes under /wp-json/seo-engine/v1.
 */
final class Rest
{
    private const MAX_PER_PAGE = 100;
    private const DEFAULT_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    public static function register(): void
    {
        register_rest_route(SEC_REST_NAMESPACE, '/site', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'site'],
            'permission_callback' => [Auth::class, 'permission'],
        ]);

        register_rest_route(SEC_REST_NAMESPACE, '/site/indexnow', [
            [
                'methods'             => 'POST',
                'callback'            => [Indexnow::class, 'set'],
                'permission_callback' => [Auth::class, 'permission'],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [Indexnow::class, 'clear'],
                'permission_callback' => [Auth::class, 'permission'],
            ],
        ]);

        register_rest_route(SEC_REST_NAMESPACE, '/posts', [
            [
                'methods'             => 'GET',
                'callback'            => [self::class, 'posts'],
                'permission_callback' => [Auth::class, 'permission'],
                'args'                => [
                    'type'           => ['type' => 'string', 'default' => 'any', 'sanitize_callback' => 'sanitize_text_field'],
                    'status'         => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'modified_after' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'include'        => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'fields'         => ['type' => 'string', 'default' => 'full', 'enum' => ['ids', 'summary', 'full']],
                    'page'           => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                    'per_page'       => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'sanitize_callback' => 'absint'],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [self::class, 'create'],
                'permission_callback' => [Auth::class, 'permission'],
            ],
        ]);

        register_rest_route(SEC_REST_NAMESPACE, '/log', [
            'methods'             => 'GET',
            'callback'            => [Writelog::class, 'rest'],
            'permission_callback' => [Auth::class, 'permission'],
            'args'                => ['per_page' => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 300, 'sanitize_callback' => 'absint']],
        ]);
        register_rest_route(SEC_REST_NAMESPACE, '/terms', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'terms'],
            'permission_callback' => [Auth::class, 'permission'],
            'args'                => [
                'taxonomy' => ['type' => 'string', 'default' => 'category', 'sanitize_callback' => 'sanitize_key'],
                'search'   => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'per_page' => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200, 'sanitize_callback' => 'absint'],
            ],
        ]);
        register_rest_route(SEC_REST_NAMESPACE, '/media', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'media'],
            'permission_callback' => [Auth::class, 'permission'],
            'args'                => [
                'search'   => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'per_page' => ['type' => 'integer', 'default' => 24, 'minimum' => 1, 'maximum' => 100, 'sanitize_callback' => 'absint'],
                'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                'include'  => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
        register_rest_route(SEC_REST_NAMESPACE, '/media/sources', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'media_sources'],
            'permission_callback' => [Auth::class, 'permission'],
        ]);
        register_rest_route(SEC_REST_NAMESPACE, '/posts/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [self::class, 'post'],
                'permission_callback' => [Auth::class, 'permission'],
                'args'                => [
                    'id' => ['type' => 'integer', 'required' => true, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [self::class, 'update'],
                'permission_callback' => [Auth::class, 'permission'],
                'args'                => [
                    'id' => ['type' => 'integer', 'required' => true, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                ],
            ],
        ]);
    }

    /** The address each image now in the Media Library was brought in from, for those SEO Engine brought in. */
    public static function media_sources(): WP_REST_Response
    {
        global $wpdb;
        return new WP_REST_Response(['sources' => $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT s.meta_value FROM {$wpdb->postmeta} s JOIN {$wpdb->posts} p ON p.ID = s.post_id
             WHERE s.meta_key = %s AND p.post_type = 'attachment' AND p.post_status = 'inherit' ORDER BY s.meta_value",
            Media::SOURCE
        ))], 200);
    }

    /** Terms of one taxonomy, biggest first, for pickers. */
    public static function terms(WP_REST_Request $request)
    {
        $taxonomy = (string) $request->get_param('taxonomy');
        if (!taxonomy_exists($taxonomy)) {
            return new WP_Error('sec_bad_taxonomy', __('Unknown taxonomy.', 'seo-engine-connector'), ['status' => 400]);
        }
        $terms = get_terms([
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'search'     => (string) $request->get_param('search'),
            'number'     => (int) $request->get_param('per_page'),
            'orderby'    => 'count',
            'order'      => 'DESC',
        ]);
        if ($terms instanceof WP_Error) {
            return $terms;
        }
        $tax = get_taxonomy($taxonomy);
        return new WP_REST_Response([
            'taxonomy'     => $taxonomy,
            'label'        => $tax ? $tax->labels->name : $taxonomy,
            'hierarchical' => $tax ? (bool) $tax->hierarchical : false,
            'items'        => array_map(static fn($t) => ['id' => (int) $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'count' => (int) $t->count, 'parent' => (int) $t->parent], $terms),
        ], 200);
    }

    /**
     * Image attachments, newest first, for the featured-image picker and for agents choosing an image. Every word
     * of `search` must appear in the title, caption, description, alt text or file name (WordPress's own search
     * leaves out alt text and file names, often the only words an upload has). `include` asks for given IDs.
     */
    public static function media(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;
        $per     = (int) $request->get_param('per_page');
        $page    = max(1, (int) $request->get_param('page'));
        $include = array_values(array_filter(array_map('absint', explode(',', (string) $request->get_param('include')))));
        $where   = ["p.post_type = 'attachment'", "p.post_status = 'inherit'", "p.post_mime_type LIKE 'image/%%'"];
        $args    = [];
        if ($include) {
            $where[] = 'p.ID IN (' . implode(',', $include) . ')';   // absint above
        }
        foreach (preg_split('/\s+/', trim((string) $request->get_param('search'))) ?: [] as $term) {
            if ($term === '') {
                continue;
            }
            $like    = '%' . $wpdb->esc_like($term) . '%';
            $where[] = '(p.post_title LIKE %s OR p.post_excerpt LIKE %s OR p.post_content LIKE %s OR alt.meta_value LIKE %s OR file.meta_value LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like);
        }
        array_push($args, $per + 1, ($page - 1) * $per);
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} alt ON alt.post_id = p.ID AND alt.meta_key = '_wp_attachment_image_alt'
             LEFT JOIN {$wpdb->postmeta} file ON file.post_id = p.ID AND file.meta_key = '_wp_attached_file'
             WHERE " . implode(' AND ', $where) . ' GROUP BY p.ID ORDER BY p.post_date DESC, p.ID DESC LIMIT %d OFFSET %d',
            $args
        )));
        $items = [];
        foreach (array_slice($ids, 0, $per) as $id) {
            $att    = get_post($id);
            $meta   = wp_get_attachment_metadata($id);
            $parent = (int) $att->post_parent;
            $items[] = [
                'id'          => $id,
                'title'       => $att->post_title,
                'alt'         => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
                'caption'     => $att->post_excerpt,
                'file'        => wp_basename((string) get_attached_file($id)),
                'url'         => wp_get_attachment_url($id),
                'thumb'       => wp_get_attachment_image_url($id, 'medium') ?: wp_get_attachment_url($id),
                'width'       => isset($meta['width']) ? (int) $meta['width'] : null,
                'height'      => isset($meta['height']) ? (int) $meta['height'] : null,
                'mime'        => $att->post_mime_type,
                'date'        => $att->post_date_gmt,
                'attached_to' => $parent ? ['id' => $parent, 'title' => html_entity_decode(get_the_title($parent), ENT_QUOTES, 'UTF-8')] : null,
            ];
        }
        return new WP_REST_Response(['items' => $items, 'more' => count($ids) > $per], 200);
    }

    public static function site(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(Discovery::build(), 200);
    }

    /**
     * Paginated export. `fields=ids` is the cheap reconciliation pass (which
     * posts exist), `summary` lists without content or custom fields, `full`
     * is the complete document. `modified_after` makes syncs incremental.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function posts(WP_REST_Request $request)
    {
        $types = self::requested_types((string) $request->get_param('type'));
        if ($types instanceof WP_Error) {
            return $types;
        }

        $statuses = array_values(array_filter(array_map('sanitize_key', explode(',', (string) $request->get_param('status')))));
        if (!$statuses) {
            $statuses = self::DEFAULT_STATUSES;
        }
        if (!current_user_can('edit_posts')) {
            $statuses = ['publish'];
        }

        $per_page = min(self::MAX_PER_PAGE, max(1, (int) $request->get_param('per_page')));
        $mode     = (string) $request->get_param('fields');

        $args = [
            'post_type'           => $types,
            'post_status'         => $statuses,
            'posts_per_page'      => $per_page,
            'paged'               => max(1, (int) $request->get_param('page')),
            'orderby'             => 'modified',
            'order'               => 'DESC',
            'ignore_sticky_posts' => true,
            'no_found_rows'       => false,
        ];
        if ($mode === 'ids') {
            $args['fields'] = 'ids';
            $args['posts_per_page'] = self::MAX_PER_PAGE * 10;
        }

        $include = array_filter(array_map('absint', explode(',', (string) $request->get_param('include'))));
        if ($include) {
            $args['post__in'] = array_values($include);
            $args['orderby']  = 'post__in';
        }

        $after = trim((string) $request->get_param('modified_after'));
        if ($after !== '') {
            $ts = strtotime($after);
            if ($ts === false) {
                return new WP_Error('sec_bad_date', __('modified_after must be an ISO 8601 date.', 'seo-engine-connector'), ['status' => 400]);
            }
            $args['date_query'] = [['column' => 'post_modified_gmt', 'after' => gmdate('Y-m-d H:i:s', $ts), 'inclusive' => true]];
        }

        $query = new WP_Query($args);
        $items = [];
        foreach ($mode === 'ids' ? $query->posts : Posts::current($query->posts) as $post) {
            if ($mode === 'ids') {
                $items[] = (int) $post;
                continue;
            }
            $items[] = $mode === 'summary' ? Posts::summary($post) : Posts::export($post);
        }

        $response = new WP_REST_Response($items, 200);
        $response->header('X-WP-Total', (string) (int) $query->found_posts);
        $response->header('X-WP-TotalPages', (string) (int) $query->max_num_pages);
        return $response;
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function post(WP_REST_Request $request)
    {
        $post = self::load((int) $request->get_param('id'));
        if ($post instanceof WP_Error) {
            return $post;
        }
        if (!current_user_can('edit_post', $post->ID) && $post->post_status !== 'publish') {
            return new WP_Error('sec_forbidden', __('You cannot read this post.', 'seo-engine-connector'), ['status' => 403]);
        }
        return new WP_REST_Response(Posts::export($post), 200);
    }

    /**
     * Apply an approved change. Body: any of title, content, excerpt,
     * seo {title, description, focus_keyphrase}, fields {name: value},
     * summary {content, title, heading, default_state}. Status is untouched.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function update(WP_REST_Request $request)
    {
        $post = self::load((int) $request->get_param('id'));
        if ($post instanceof WP_Error) {
            return $post;
        }
        if (!current_user_can('edit_post', $post->ID)) {
            return new WP_Error('sec_forbidden', __('The connector user cannot edit this post.', 'seo-engine-connector'), ['status' => 403]);
        }
        $payload = $request->get_json_params();
        if (!is_array($payload) || !$payload) {
            return new WP_Error('sec_empty', __('Send a JSON body with the fields to change.', 'seo-engine-connector'), ['status' => 400]);
        }
        $result = Writer::apply($post, $payload);
        if ($result instanceof WP_Error) {
            return $result;
        }
        return new WP_REST_Response($result, 200);
    }

    /**
     * Create a draft. Body: type, title, content, excerpt, slug, seo {title,
     * description}, fields {name: value}, terms {taxonomy: [names]}, author.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function create(WP_REST_Request $request)
    {
        $payload = $request->get_json_params();
        if (!is_array($payload) || !$payload) {
            return new WP_Error('sec_empty', __('Send a JSON body describing the post.', 'seo-engine-connector'), ['status' => 400]);
        }
        $result = Writer::create($payload);
        if ($result instanceof WP_Error) {
            return $result;
        }
        return new WP_REST_Response($result, 201);
    }

    /**
     * @return \WP_Post|WP_Error
     */
    private static function load(int $id)
    {
        $post = get_post($id);
        if (!$post || in_array($post->post_status, ['trash', 'auto-draft'], true)) {
            return new WP_Error('sec_not_found', __('Post not found.', 'seo-engine-connector'), ['status' => 404]);
        }
        wp_cache_delete($id, 'post_meta');   // SEO title, custom fields: read from the database, like the post itself
        return Posts::current([$post])[0];
    }

    /**
     * Resolve the `type` parameter to registered content post types.
     *
     * @return string[]|WP_Error
     */
    private static function requested_types(string $param)
    {
        $content = Discovery::content_post_types();
        if ($param === '' || $param === 'any') {
            return $content;
        }
        $wanted = array_values(array_filter(array_map('sanitize_key', explode(',', $param))));
        $unknown = array_diff($wanted, $content);
        if ($unknown) {
            return new WP_Error(
                'sec_bad_type',
                sprintf(__('Unknown or non-content post type(s): %s', 'seo-engine-connector'), implode(', ', $unknown)),
                ['status' => 400]
            );
        }
        return $wanted;
    }
}
