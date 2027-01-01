<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Images that arrive with an approved change, brought into the media library only then.
 *
 * Each image is { url, filename, alt, caption, place, anchor }, or { id, alt, caption, place, anchor } for one
 * already in the Media Library (0.11.0), which is used as it is: never downloaded, and its own alt text and
 * caption left alone, the given ones going only into this post's markup. Place "featured" becomes the post thumbnail,
 * place "section" goes straight after the heading whose text is anchor (an H2; an H3 or H4 too since 0.12.0), or with
 * position "paragraph" (0.27.0) after the paragraph that opens that section, and
 * place "library" (0.12.0) is uploaded and placed nowhere. Only hosts on the allowlist are fetched
 * (filter sec_image_hosts, empty by default since 0.20.0: with no host, no outside image is downloaded). Since 0.23.0
 * the SEO Engine this site belongs to is trusted for its own generated images (/media/gen/ on Editor::app()) with no
 * setup. The file keeps the human name it was given (download_url, then
 * media_handle_sideload with that name, not media_sideload_image, which reads a percent-encoded name off
 * the URL), and the source URL is recorded so a retried or repeated change reuses the attachment.
 */
final class Media
{
    public const SOURCE = '_seo_engine_source_url';

    /** @return string[] */
    public static function hosts(): array
    {
        $hosts = (array) apply_filters('sec_image_hosts', []);
        return array_values(array_filter(array_map(static fn($h): string => strtolower(trim((string) $h)), $hosts)));
    }

    public static function allowed(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        // images generated in SEO Engine's gallery, served by the SEO Engine that holds this site's token
        if ($host === strtolower((string) wp_parse_url(Editor::app(), PHP_URL_HOST)) && str_starts_with((string) ($parts['path'] ?? ''), '/media/gen/')) {
            return true;
        }
        return in_array($host, self::hosts(), true);
    }

    /** The file name to store: the one given, else the last path segment of the URL, decoded. */
    public static function filename(array $img): string
    {
        $name = trim((string) ($img['filename'] ?? ''));
        if ($name === '') {
            $path = (string) wp_parse_url((string) ($img['url'] ?? ''), PHP_URL_PATH);
            $name = rawurldecode(basename($path));
        }
        return $name;
    }

    public static function existing(string $url): int
    {
        $ids = get_posts([
            'post_type'   => 'attachment',
            'post_status' => 'inherit',
            'meta_key'    => self::SOURCE,
            'meta_value'  => esc_url_raw($url),   // stored the same way; a ?v=<hash> on the URL makes new bytes a new URL
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);
        return $ids ? (int) $ids[0] : 0;
    }

    /**
     * The attachment for one image: the one brought in before from the same URL, or a new one.
     *
     * @param int[] $created ids made by this call are appended, so a failed change can take them back out
     * @return int|WP_Error
     */
    public static function sideload(array $img, int $post_id, bool $allowlist, array &$created)
    {
        $url = trim((string) ($img['url'] ?? ''));
        if ($allowlist && !self::allowed($url)) {
            return self::host_error($url);
        }
        $id = self::existing($url);
        if ($id) {
            self::describe($id, $img);
            return $id;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $name = self::filename($img);
        $tmp  = download_url($url, 60);
        if ($tmp instanceof WP_Error) {
            return self::download_error($name, $tmp, $url);
        }
        $id = media_handle_sideload(['name' => sanitize_file_name($name), 'tmp_name' => $tmp], $post_id, null, wp_slash([
            'post_title'   => sanitize_text_field(pathinfo($name, PATHINFO_FILENAME)),
            'post_excerpt' => sanitize_text_field((string) ($img['caption'] ?? '')),
        ]));
        if ($id instanceof WP_Error) {
            @unlink($tmp);
            $id->add_data(['status' => 500]);
            return $id;
        }
        $id = (int) $id;
        $created[] = $id;
        update_post_meta($id, self::SOURCE, wp_slash(esc_url_raw($url)));
        self::describe($id, $img);
        return $id;
    }

    private static function host_error(string $url): WP_Error
    {
        return new WP_Error('sec_image_host', sprintf(
            /* translators: 1: host of the image URL, 2: allowed hosts */
            __('Images are only fetched from %2$s; %1$s is not one of them.', 'seo-engine-connector'),
            (string) wp_parse_url($url, PHP_URL_HOST),
            implode(', ', self::hosts())
        ), ['status' => 400]);
    }

    private static function download_error(string $name, WP_Error $e, string $url): WP_Error
    {
        return new WP_Error('sec_image_gone', sprintf(
            /* translators: 1: file name, 2: the download error, 3: a hint on what to do */
            __('Could not download %1$s (%2$s). %3$s', 'seo-engine-connector'),
            $name,
            $e->get_error_message(),
            (string) apply_filters('sec_image_gone_hint', __('The image host may have removed it or refused this server; ask for the images again.', 'seo-engine-connector'), $url)
        ), ['status' => 409]);
    }

    /**
     * The attachment for an image-type custom field, given as { url, filename, alt, caption, title, crop: {width,
     * height} }. With a crop the image is centre-cut to the crop's shape and scaled to exactly that size, never up:
     * a source too small for it goes in uncropped, with a warning. It is stored under the given name with the real
     * extension, attached to the post, and recorded by its URL and crop together, so a resend or a retry reuses it.
     *
     * @return array{id:int,url:string,reused:bool,warning?:string}|WP_Error
     */
    public static function for_field(array $img, int $post_id)
    {
        $url = trim((string) ($img['url'] ?? ''));
        if (!self::allowed($url)) {
            return self::host_error($url);
        }
        $w   = (int) ($img['crop']['width'] ?? 0);
        $h   = (int) ($img['crop']['height'] ?? 0);
        $key = esc_url_raw($url) . ($w > 0 && $h > 0 ? "#{$w}x{$h}" : '');
        $id  = self::existing($key);
        if ($id) {
            self::describe($id, $img);
            if (!(int) get_post_field('post_parent', $id)) {
                wp_update_post(['ID' => $id, 'post_parent' => $post_id]);   // its first post is gone: it belongs to this one now
            }
            return ['id' => $id, 'url' => (string) wp_get_attachment_url($id), 'reused' => true];
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $name = trim((string) ($img['filename'] ?? '')) ?: pathinfo(self::filename($img), PATHINFO_FILENAME);
        $name = (string) preg_replace('/\.(jpe?g|png|webp|avif|gif)$/i', '', $name);
        $tmp  = download_url($url, 60);
        if ($tmp instanceof WP_Error) {
            return self::download_error($name, $tmp, $url);
        }
        $mime = (string) wp_get_image_mime($tmp);
        if (!str_starts_with($mime, 'image/')) {
            @unlink($tmp);
            /* translators: %s: the image URL */
            return new WP_Error('sec_image_type', sprintf(__('%s is not an image.', 'seo-engine-connector'), $url), ['status' => 400]);
        }
        $warning = '';
        $file    = $tmp;
        if ($w > 0 && $h > 0) {
            $cut = self::crop($tmp, $w, $h, $mime);
            if ($cut instanceof WP_Error) {
                $warning = $cut->get_error_message();
            } else {
                [$file, $mime] = $cut;
                @unlink($tmp);
            }
        }
        $ext = wp_get_default_extension_for_mime_type($mime) ?: 'jpg';
        $id  = media_handle_sideload(['name' => sanitize_file_name($name . '.' . $ext), 'tmp_name' => $file], $post_id, null, wp_slash([
            'post_title'   => sanitize_text_field((string) ($img['title'] ?? '')) ?: sanitize_text_field($name),
            'post_excerpt' => sanitize_text_field((string) ($img['caption'] ?? '')),
        ]));
        if ($id instanceof WP_Error) {
            @unlink($file);
            return $id;
        }
        $id = (int) $id;
        update_post_meta($id, self::SOURCE, wp_slash($key));
        self::describe($id, $img);
        return ['id' => $id, 'url' => (string) wp_get_attachment_url($id), 'reused' => false] + ($warning !== '' ? ['warning' => $warning] : []);
    }

    /**
     * Centre-cut to the shape of $w x $h, then scale to exactly that size.
     *
     * @return array{0:string,1:string}|WP_Error the new file and its type, or why it was not cut
     */
    private static function crop(string $path, int $w, int $h, string $mime)
    {
        $editor = wp_get_image_editor($path);
        if ($editor instanceof WP_Error) {
            return $editor;
        }
        ['width' => $sw, 'height' => $sh] = $editor->get_size();
        $cw = (int) min($sw, round($sh * $w / $h));   // the largest centred area with the crop's shape
        $ch = (int) min($sh, round($sw * $h / $w));
        if ($cw < $w || $ch < $h) {
            return new WP_Error('sec_image_small', sprintf(
                /* translators: 1-2: source size, 3-4: crop size */
                __('The image is %1$dx%2$d, too small for %3$dx%4$d without enlarging it, so it went in uncropped.', 'seo-engine-connector'),
                $sw, $sh, $w, $h
            ));
        }
        $done = $editor->crop((int) floor(($sw - $cw) / 2), (int) floor(($sh - $ch) / 2), $cw, $ch, $w, $h);
        if ($done instanceof WP_Error) {
            return $done;
        }
        $saved = $editor->save($path . '-' . $w . 'x' . $h . '.' . (wp_get_default_extension_for_mime_type($mime) ?: 'jpg'), $mime);
        return $saved instanceof WP_Error ? $saved : [(string) $saved['path'], (string) $saved['mime-type']];
    }

    /** @return int|WP_Error an image already in the Media Library */
    private static function library(int $id)
    {
        $att = get_post($id);
        if (!$att || $att->post_type !== 'attachment' || !wp_attachment_is_image($att)) {
            /* translators: %d: attachment ID */
            return new WP_Error('sec_bad_image', sprintf(__('Attachment %d is not an image in this site\'s Media Library.', 'seo-engine-connector'), $id), ['status' => 400]);
        }
        return $id;
    }

    /** Alt text and caption follow the latest change that used the image. Both go in slashed, as WordPress expects. */
    private static function describe(int $id, array $img): void
    {
        if (isset($img['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field((string) $img['alt'])));
        }
        if (isset($img['caption']) && (string) get_post_field('post_excerpt', $id, 'raw') !== (string) $img['caption']) {
            wp_update_post(wp_slash(['ID' => $id, 'post_excerpt' => sanitize_text_field((string) $img['caption'])]));
        }
    }

    private static function norm(string $text): string
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }

    /** @return string[] the H2, H3 and H4 texts of a body, as written */
    public static function headings(string $content): array
    {
        preg_match_all('#<(h[2-4])\b[^>]*>(.*?)</\1>#is', $content, $m);
        return array_map(static fn(string $h): string => trim(html_entity_decode(wp_strip_all_tags($h), ENT_QUOTES, 'UTF-8')), $m[2]);
    }

    /** @return string[] anchors of section images that match no H2, H3 or H4 in the body */
    public static function missing(string $content, array $images): array
    {
        $have = array_map([self::class, 'norm'], self::headings($content));
        $out  = [];
        foreach ($images as $img) {
            if (($img['place'] ?? '') === 'section' && !in_array(self::norm((string) ($img['anchor'] ?? '')), $have, true)) {
                $out[] = (string) ($img['anchor'] ?? '');
            }
        }
        return $out;
    }

    /** What ends a paragraph the classic editor stored without tags: a block's tag or a comment. */
    private const BLOCK = '/?(?:h[1-6]|p|ul|ol|li|dl|table|blockquote|pre|figure|div|hr|section|article|aside|details|iframe|form|script|style)\b|!--';

    /**
     * Put each section image straight after its heading, the first H2, H3 or H4 that reads as its anchor, in the
     * order given; one with position "paragraph" goes after the paragraph the section opens with, or after the
     * heading when it opens with anything else. A body in blocks gets a core/image block; a classic body gets the
     * markup the classic editor writes, [caption] when there is one.
     *
     * @param array<int,array{0:int,1:array}> $placed attachment id and the image it came from
     */
    public static function place(string $content, array $placed): string
    {
        $blocks = has_blocks($content);
        $by     = [];
        foreach ($placed as [$id, $img]) {
            $by[self::norm((string) ($img['anchor'] ?? ''))][($img['position'] ?? '') === 'paragraph'][] = self::markup($id, $img, $blocks);
        }
        $done = [];
        // the paragraph right under a heading, in <p> with its block comments, or bare up to a blank line or a block;
        // possessive, so a very long one cannot run into PCRE's limits
        $tagged = '\s*+(?:<!-- wp:paragraph\b[^>]*-->\s*+)?<p\b[^>]*+>(?:[^<]++|<(?!' . self::BLOCK . '))*+</p>(?:\s*+<!-- /wp:paragraph -->)?';
        $bare   = '\s*+(?!\[|<(?:' . self::BLOCK . '))(?:[^<\n]++|<(?!' . self::BLOCK . ')|\n(?!\s*?\n))++';
        return preg_replace_callback(
            '#(<(h[2-4])\b[^>]*>(.*?)</\2>)(\s*<!-- /wp:heading -->)?(' . $tagged . '|' . $bare . ')?#is',
            static function (array $m) use ($by, &$done): string {
                $key = self::norm($m[3]);
                if (!isset($by[$key]) || isset($done[$key])) {
                    return $m[0];
                }
                $done[$key] = true;   // a heading repeated further down keeps its place
                $open = $m[5] ?? '';
                return substr($m[0], 0, strlen($m[0]) - strlen($open)) . implode('', $by[$key][false] ?? []) . $open . implode('', $by[$key][true] ?? []);
            },
            $content
        ) ?? $content;
    }

    /**
     * Full size, linked to the media file: what the editor writes for Size "Full Size" and Link To "Media File".
     * The block form is exactly what the image block's save() produces for those settings (sizeSlug "full",
     * linkDestination "media", the <a href> inside the <figure> before any <figcaption>), so the block editor
     * reads it as valid; the href is taken from the markup, not stored in the comment.
     */
    private static function markup(int $id, array $img, bool $blocks): string
    {
        $src = wp_get_attachment_image_src($id, 'full');
        $url = esc_url($src ? (string) $src[0] : (string) wp_get_attachment_url($id));
        $w   = $src ? (int) $src[1] : 0;
        $h   = $src ? (int) $src[2] : 0;
        $alt = esc_attr(sanitize_text_field((string) ($img['alt'] ?? '')));
        $cap = sanitize_text_field((string) ($img['caption'] ?? ''));
        if ($blocks) {
            $attrs = wp_json_encode(['id' => $id, 'sizeSlug' => 'full', 'linkDestination' => 'media'], JSON_UNESCAPED_SLASHES);
            $fig   = '<figure class="wp-block-image size-full"><a href="' . $url . '"><img src="' . $url . '" alt="' . $alt . '" class="wp-image-' . $id . '"/></a>'
                . ($cap !== '' ? '<figcaption class="wp-element-caption">' . esc_html($cap) . '</figcaption>' : '') . '</figure>';
            return "\n\n<!-- wp:image {$attrs} -->\n{$fig}\n<!-- /wp:image -->\n";
        }
        $tag = '<a href="' . $url . '"><img class="aligncenter size-full wp-image-' . $id . '" src="' . $url . '" alt="' . $alt . '" width="' . $w . '" height="' . $h . '" /></a>';
        if ($cap !== '') {
            return "\n\n[caption id=\"attachment_{$id}\" align=\"aligncenter\" width=\"{$w}\"]{$tag} " . esc_html($cap) . "[/caption]\n";
        }
        return "\n\n{$tag}\n";
    }

    /**
     * Bring in every image of a change and fold the section ones into the body. Nothing is written to the post
     * here; the caller writes the returned content and sets the thumbnail. On failure the attachments this call
     * made are deleted again, so a failed or retried change leaves nothing behind.
     *
     * @return array{content:string,featured:?int,report:array}|WP_Error
     */
    public static function prepare(string $content, array $images, int $post_id)
    {
        $images = array_values(array_filter($images, 'is_array'));
        if (count(array_filter($images, static fn($i) => ($i['place'] ?? '') === 'featured')) > 1) {
            return new WP_Error('sec_image_featured', __('Only one image can be the featured image.', 'seo-engine-connector'), ['status' => 400]);
        }
        $missing = self::missing($content, $images);
        if ($missing) {
            return new WP_Error('sec_image_anchor', sprintf(
                /* translators: 1: headings not found, 2: the body's headings */
                __('No heading in the body reads %1$s. Its H2, H3 and H4 headings are: %2$s.', 'seo-engine-connector'),
                implode('; ', array_map(static fn($a) => '"' . $a . '"', $missing)),
                implode('; ', self::headings($content)) ?: __('none', 'seo-engine-connector')
            ), ['status' => 400]);
        }
        $created  = [];
        $placed   = [];
        $featured = null;
        $report   = [];
        foreach ($images as $img) {
            $id = !empty($img['id']) ? self::library((int) $img['id']) : self::sideload($img, $post_id, true, $created);
            if (!empty($img['id']) && is_int($id) && (string) ($img['alt'] ?? '') === '') {
                $img['alt'] = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
            }
            if ($id instanceof WP_Error) {
                foreach ($created as $made) {
                    wp_delete_attachment($made, true);
                }
                return $id;
            }
            if (($img['place'] ?? '') === 'featured') {
                $featured = $id;
            } elseif (($img['place'] ?? '') !== 'library') {
                $placed[] = [$id, $img];   // a library-only image is uploaded with its details and placed nowhere
            }
            $report[] = ['url' => (string) ($img['url'] ?? '') ?: (string) wp_get_attachment_url($id), 'attachment_id' => $id, 'reused' => !in_array($id, $created, true),
                         'place' => (string) ($img['place'] ?? ''), 'anchor' => (string) ($img['anchor'] ?? '')];
        }
        return ['content' => self::place($content, $placed), 'featured' => $featured, 'report' => $report];
    }

    /**
     * Whether this server can fetch images from each allowed host. A host may admit only GET requests for image
     * files, so the probe is a small GET for an image that does not exist, at the path the filter
     * sec_image_reach_path gives (default /seo-engine-reach.jpg): a 404 means the request reached the host, a 403 or
     * a cf-mitigated header means the host refused this server, anything else is reported as it is. Cached for an hour; the site report carries it.
     *
     * @return array<string,string>
     */
    public static function reach(): array
    {
        $cached = get_transient('sec_image_reach_v3');
        if (is_array($cached)) {
            return $cached;
        }
        $out = [];
        foreach (self::hosts() as $host) {
            $path = (string) apply_filters('sec_image_reach_path', '/seo-engine-reach.jpg', $host);
            $res = wp_safe_remote_get("https://{$host}{$path}", ['timeout' => 8, 'redirection' => 0, 'limit_response_size' => 2048]);
            if ($res instanceof WP_Error) {
                $out[$host] = 'unreachable: ' . $res->get_error_message();
                continue;
            }
            $code    = (int) wp_remote_retrieve_response_code($res);
            $blocked = wp_remote_retrieve_header($res, 'cf-mitigated');
            $out[$host] = $blocked ? "blocked by Cloudflare ({$blocked})"
                : (in_array($code, [200, 404], true) ? "reachable (HTTP {$code})" : ($code === 403 ? 'blocked by Cloudflare (HTTP 403)' : "HTTP {$code}"));
        }
        set_transient('sec_image_reach_v3', $out, HOUR_IN_SECONDS);
        return $out;
    }
}
