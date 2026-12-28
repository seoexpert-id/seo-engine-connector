<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Key Takeaways box of the wpnm plugin: post meta on the post itself, shown wherever the body carries
 * [summary id='<post id>']. Present only on sites that run wpnm; everywhere else read() is null and a write is refused.
 */
final class Summary
{
    private const CONTENT = '_summary_key_takeways_data_key';
    private const TITLE   = '_summary_key_takeways_title_key';
    private const HEADING = 'summary_key_takeways_title_heading_field';
    private const STATE   = '_summary_key_takeways_default_state_key';

    public static function available(): bool
    {
        return shortcode_exists('summary') && function_exists('summary_key_takeways_shortcode');
    }

    /**
     * @return array{content:string,title:string,heading:string,default_state:string}|null
     */
    public static function read(int $post_id): ?array
    {
        if (!self::available()) {
            return null;
        }
        $heading = (string) get_post_meta($post_id, self::HEADING, true);
        $state   = (string) get_post_meta($post_id, self::STATE, true);
        return [
            'content'       => (string) get_post_meta($post_id, self::CONTENT, true),
            'title'         => (string) get_post_meta($post_id, self::TITLE, true),
            'heading'       => in_array($heading, ['h2', 'h3'], true) ? $heading : 'h2',
            'default_state' => $state === 'show' ? 'show' : 'hide',
        ];
    }

    /**
     * Write any of content, title, heading (h2 or h3) and default_state (show or hide), sanitised the way the
     * box's own editor screen sanitises them. update_post_meta() takes one level of slashes off what it is given,
     * as if it came from a form, so a value goes in slashed or its backslashes are lost (\d+ became d+ before 0.13.1).
     *
     * @param array<string,mixed> $summary
     * @return string[]|WP_Error
     */
    public static function write(int $post_id, array $summary)
    {
        if (!self::available()) {
            return new WP_Error('sec_no_summary', __('The Key Takeaways box (wpnm) is not active on this site.', 'seo-engine-connector'), ['status' => 409]);
        }
        if (array_key_exists('content', $summary)) {
            update_post_meta($post_id, self::CONTENT, wp_slash(wp_kses_post((string) $summary['content'])));
        }
        if (array_key_exists('title', $summary)) {
            update_post_meta($post_id, self::TITLE, wp_slash(sanitize_text_field((string) $summary['title'])));
        }
        if (isset($summary['heading']) && in_array($summary['heading'], ['h2', 'h3'], true)) {
            update_post_meta($post_id, self::HEADING, (string) $summary['heading']);
        }
        if (isset($summary['default_state']) && in_array($summary['default_state'], ['show', 'hide'], true)) {
            update_post_meta($post_id, self::STATE, (string) $summary['default_state']);
        }
        return ['summary'];
    }

    /**
     * A new post's body can only name the box by the post's own id once it exists: [summary] becomes
     * [summary id='123'], the form the site's posts use.
     */
    public static function name_in_body(int $post_id, string $content): string
    {
        return (string) preg_replace('/\[summary\s*\]/', "[summary id='{$post_id}']", $content);
    }
}
