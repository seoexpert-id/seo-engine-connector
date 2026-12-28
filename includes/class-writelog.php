<?php
/**
 * A site-side record of every change SEO Engine wrote: the owner can see, on their own site, what the
 * external service did and when, without trusting the service's own dashboard. Capped at 300 entries.
 */

namespace SEOEngine\Connector;

use WP_REST_Request;
use WP_REST_Response;

final class Writelog
{
    private const OPT = 'sec_write_log';
    private const CAP = 300;

    /**
     * @param string[] $changed
     */
    public static function add(int $post_id, string $kind, array $changed, ?int $revision_id): void
    {
        $post  = get_post($post_id);
        $log   = self::all();
        $entry = [
            'time'        => time(),
            'kind'        => $kind,
            'post_id'     => $post_id,
            'title'       => $post ? wp_strip_all_tags($post->post_title) : '',
            'status'      => $post ? $post->post_status : '',
            'changed'     => array_values(array_unique($changed)),
            'revision_id' => $revision_id,
            'user_id'     => get_current_user_id(),
            'ip'          => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field((string) wp_unslash($_SERVER['REMOTE_ADDR'])) : '',
        ];
        array_unshift($log, $entry);
        update_option(self::OPT, array_slice($log, 0, self::CAP), false);
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $log = get_option(self::OPT, []);
        return is_array($log) ? $log : [];
    }

    public static function clear(): void
    {
        delete_option(self::OPT);
    }

    public static function rest(WP_REST_Request $request): WP_REST_Response
    {
        $limit = max(1, min(300, (int) $request->get_param('per_page')));
        return new WP_REST_Response(['items' => array_slice(self::all(), 0, $limit)], 200);
    }

    /** The settings page's Changes tab: one card holding the newest 50 writes. */
    public static function render(): void
    {
        $log = array_slice(self::all(), 0, 50);
        ?>
        <div class="sec-settings-card">
            <div class="sec-card-header">
                <span class="dashicons dashicons-backup" aria-hidden="true"></span>
                <h2><?php esc_html_e('Changes made by SEO Engine', 'seo-engine-connector'); ?></h2>
                <?php if ($log) : ?>
                    <span class="sec-pill"><?php
                        /* translators: %s: number of changes shown */
                        echo esc_html(sprintf(_n('%s change', '%s changes', count($log), 'seo-engine-connector'), number_format_i18n(count($log))));
                    ?></span>
                <?php endif; ?>
            </div>
            <div class="sec-card-body">
                <p class="sec-card-description"><?php esc_html_e('Every write the connector accepted, newest first. Drafts stay drafts; a scheduled post shows as "future". Revisions are in the post editor as usual.', 'seo-engine-connector'); ?></p>
                <?php if (!$log) : ?>
                    <div class="sec-empty">
                        <span class="dashicons dashicons-backup" aria-hidden="true"></span>
                        <p><?php esc_html_e('Nothing written yet. Changes you approve in SEO Engine show up here.', 'seo-engine-connector'); ?></p>
                    </div>
                <?php else : ?>
                    <div class="sec-table-wrap">
                        <table class="sec-table">
                            <thead><tr>
                                <th scope="col"><?php esc_html_e('When', 'seo-engine-connector'); ?></th>
                                <th scope="col"><?php esc_html_e('Post', 'seo-engine-connector'); ?></th>
                                <th scope="col"><?php esc_html_e('Action', 'seo-engine-connector'); ?></th>
                                <th scope="col"><?php esc_html_e('Changed', 'seo-engine-connector'); ?></th>
                                <th scope="col"><?php esc_html_e('Revision', 'seo-engine-connector'); ?></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($log as $e) : ?>
                                <tr>
                                    <td class="sec-table__when"><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $e['time'])); ?></td>
                                    <td><?php if (!empty($e['post_id']) && get_post((int) $e['post_id'])) : ?><a href="<?php echo esc_url(get_edit_post_link((int) $e['post_id'])); ?>"><?php echo esc_html($e['title'] ?: ('#' . (int) $e['post_id'])); ?></a><?php else : ?><?php echo esc_html($e['title'] ?: ('#' . (int) ($e['post_id'] ?? 0))); ?><?php endif; ?> <span class="sec-pill"><?php echo esc_html((string) ($e['status'] ?? '')); ?></span></td>
                                    <td><?php echo esc_html((string) ($e['kind'] ?? '')); ?></td>
                                    <td><?php echo esc_html(implode(', ', (array) ($e['changed'] ?? []))); ?></td>
                                    <td class="sec-muted"><?php echo !empty($e['revision_id']) ? '#' . (int) $e['revision_id'] : '-'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
