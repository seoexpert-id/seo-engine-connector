<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Settings → SEO Engine: issue or revoke the site token, set the Cloudflare header secret, and see what SEO Engine
 * reads and what it changed: a branded header, icon tabs in ?tab=, and a short stack of cards per tab. The styles are assets/css/sec-tokens.css and sec-admin.css.
 */
final class Settings
{
    private const PAGE     = 'seo-engine-connector';
    private const NONCE    = 'sec_settings';
    private const DOCS_URL = 'https://seoexpert.id/docs/connecting-sites/connect-a-wordpress-site/';

    /** What the brand mark may contain. Attribute names are lowercase because wp_kses lowercases them first. */
    private const MARK_TAGS = [
        'svg'      => ['xmlns' => true, 'viewbox' => true, 'class' => true, 'aria-hidden' => true, 'focusable' => true],
        'circle'   => ['cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true],
        'rect'     => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'fill' => true, 'transform' => true],
        'line'     => ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true],
        'polyline' => ['points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true],
    ];

    private static ?string $hook = null;

    public static function register(): void
    {
        self::$hook = (string) add_options_page(
            __('SEO Engine', 'seo-engine-connector'),
            __('SEO Engine', 'seo-engine-connector'),
            'manage_options',
            self::PAGE,
            [self::class, 'render']
        );
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
    }

    /** The styles and the copy button load on this screen only. */
    public static function assets(string $hook): void
    {
        if ($hook !== self::$hook) {
            return;
        }
        wp_enqueue_style('sec-tokens', plugins_url('assets/css/sec-tokens.css', SEC_FILE), [], SEC_VERSION);
        wp_enqueue_style('sec-admin', plugins_url('assets/css/sec-admin.css', SEC_FILE), ['sec-tokens', 'dashicons'], SEC_VERSION);
        wp_enqueue_script('sec-admin', plugins_url('assets/admin.js', SEC_FILE), [], SEC_VERSION, true);
    }

    /** @return array<string, array{0:string,1:string}> Tab key => [dashicon, label]. */
    private static function tabs(): array
    {
        return [
            'connection' => ['dashicons-admin-links', __('Connection', 'seo-engine-connector')],
            'security'   => ['dashicons-shield', __('Security', 'seo-engine-connector')],
            'activity'   => ['dashicons-backup', __('Changes', 'seo-engine-connector')],
            'discovery'  => ['dashicons-visibility', __('What SEO Engine sees', 'seo-engine-connector')],
        ];
    }

    private static function tab(): string
    {
        $tab = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return array_key_exists($tab, self::tabs()) ? $tab : 'connection';
    }

    private static function url(string $tab): string
    {
        return add_query_arg(['page' => self::PAGE, 'tab' => $tab], admin_url('options-general.php'));
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage this plugin.', 'seo-engine-connector'));
        }

        [$new_token, $message] = self::handle_actions();
        $tab = self::tab();
        ?>
        <div class="wrap sec-settings-wrap">
            <div class="sec-settings-header">
                <div class="sec-settings-header-content">
                    <div class="sec-settings-header-left">
                        <span class="sec-settings-icon"><?php echo wp_kses(self::brand_mark(), self::MARK_TAGS); ?></span>
                        <div>
                            <h1><?php esc_html_e('SEO Engine Connector', 'seo-engine-connector'); ?></h1>
                            <p class="sec-settings-subtitle"><?php esc_html_e('Connects this site to SEO Engine. A change is written only after a person approves it there.', 'seo-engine-connector'); ?></p>
                        </div>
                    </div>
                    <span class="sec-version-badge"><?php echo esc_html('v' . SEC_VERSION); ?></span>
                </div>
            </div>
            <hr class="wp-header-end">

            <nav class="sec-tabs" aria-label="<?php esc_attr_e('Connector settings', 'seo-engine-connector'); ?>">
                <?php foreach (self::tabs() as $key => [$icon, $label]) : ?>
                    <a href="<?php echo esc_url(self::url($key)); ?>" class="sec-tabs__tab<?php echo $key === $tab ? ' sec-tabs__tab--active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>>
                        <span class="dashicons <?php echo esc_attr($icon); ?>" aria-hidden="true"></span>
                        <?php echo esc_html($label); ?>
                        <?php if ($key === 'activity' && ($n = count(Writelog::all())) > 0) : ?>
                            <span class="sec-tabs__count"><?php echo esc_html(number_format_i18n(min($n, 50))); ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="sec-settings-content">
                <?php
                if ($new_token !== null) {
                    self::new_token_notice($new_token);
                }
                if ($message !== '') {
                    printf('<div class="sec-notice-success" role="status"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><div><p>%s</p></div></div>', esc_html($message));
                }
                switch ($tab) {
                    case 'security':
                        self::security_tab();
                        break;
                    case 'activity':
                        Writelog::render();
                        break;
                    case 'discovery':
                        self::discovery_tab();
                        break;
                    default:
                        self::connection_tab();
                }
                ?>
            </div>

            <p class="sec-settings-foot">
                <a href="<?php echo esc_url(self::DOCS_URL); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-book" aria-hidden="true"></span><?php esc_html_e('Setup guide', 'seo-engine-connector'); ?></a>
                <a href="<?php echo esc_url(Editor::app()); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-external" aria-hidden="true"></span><?php esc_html_e('Open SEO Engine', 'seo-engine-connector'); ?></a>
                <a href="<?php echo esc_url(Updates::REPO); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><?php esc_html_e('Source code', 'seo-engine-connector'); ?></a>
                <span><?php esc_html_e('Updates come from the plugin\'s public GitHub repository, not WordPress.org.', 'seo-engine-connector'); ?></span>
            </p>
        </div>
        <?php
    }

    private static function new_token_notice(string $token): void
    {
        ?>
        <div class="sec-notice-success" role="status">
            <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
            <div>
                <p><strong><?php esc_html_e('New site token. Copy it now; it will not be shown again.', 'seo-engine-connector'); ?></strong></p>
                <p><?php esc_html_e('Paste it into SEO Engine as the site token for this site.', 'seo-engine-connector'); ?></p>
                <div class="sec-copy">
                    <label class="screen-reader-text" for="sec-new-token"><?php esc_html_e('New site token', 'seo-engine-connector'); ?></label>
                    <input class="sec-field__input sec-field__input--key" id="sec-new-token" type="text" readonly value="<?php echo esc_attr($token); ?>" onfocus="this.select()">
                    <button type="button" class="button sec-button-secondary" data-sec-copy="sec-new-token"><svg class="sec-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill-rule="evenodd" clip-rule="evenodd" d="M5 4.5h11a.5.5 0 0 1 .5.5v11a.5.5 0 0 1-.5.5H5a.5.5 0 0 1-.5-.5V5a.5.5 0 0 1 .5-.5ZM3 5a2 2 0 0 1 2-2h11a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5Zm17 3v10.75c0 .69-.56 1.25-1.25 1.25H6v1.5h12.75a2.75 2.75 0 0 0 2.75-2.75V8H20Z"/></svg><?php esc_html_e('Copy', 'seo-engine-connector'); ?></button>
                    <span class="sec-copy__done" role="status" hidden><?php esc_html_e('Copied', 'seo-engine-connector'); ?></span>
                </div>
            </div>
        </div>
        <?php
    }

    private static function connection_tab(): void
    {
        $has_token = Auth::has_token();
        $hint      = (string) get_option(Auth::OPT_TOKEN_HINT, '');
        $created   = (int) get_option(Auth::OPT_TOKEN_CREATED, 0);
        $expires   = (int) get_option(Auth::OPT_TOKEN_EXPIRES, 0);
        $service   = get_userdata(Auth::service_user_id());
        $lifetime  = (int) get_option('sec_token_lifetime_days', 0);
        $seen      = (int) get_option(Auth::OPT_LAST_SEEN, 0);
        $app       = (string) get_option(Editor::OPT_APP, '');
        $format    = get_option('date_format') . ' ' . get_option('time_format');

        if (!$has_token) {
            [$pill, $pill_class] = [__('Not set', 'seo-engine-connector'), 'sec-pill--off'];
        } elseif ($expires > 0 && $expires < time()) {
            [$pill, $pill_class] = [__('Expired', 'seo-engine-connector'), 'sec-pill--off'];
        } elseif ($expires > 0 && $expires < time() + 14 * DAY_IN_SECONDS) {
            [$pill, $pill_class] = [__('Expires soon', 'seo-engine-connector'), 'sec-pill--warn'];
        } else {
            [$pill, $pill_class] = [__('Active', 'seo-engine-connector'), 'sec-pill--on'];
        }
        ?>
        <div class="sec-settings-grid sec-settings-grid--2col">
            <div class="sec-settings-card">
                <div class="sec-card-header">
                    <span class="dashicons dashicons-lock" aria-hidden="true"></span>
                    <h2><?php esc_html_e('Site token', 'seo-engine-connector'); ?></h2>
                    <span class="sec-pill <?php echo esc_attr($pill_class); ?>"><?php echo esc_html($pill); ?></span>
                </div>
                <div class="sec-card-body">
                    <?php if ($has_token) : ?>
                        <dl class="sec-kv">
                            <div class="sec-kv__row"><dt><?php esc_html_e('Ends in', 'seo-engine-connector'); ?></dt><dd><code><?php echo esc_html($hint); ?></code></dd></div>
                            <div class="sec-kv__row"><dt><?php esc_html_e('Issued', 'seo-engine-connector'); ?></dt><dd><?php echo esc_html($created ? wp_date($format, $created) : '?'); ?></dd></div>
                            <div class="sec-kv__row"><dt><?php esc_html_e('Runs as', 'seo-engine-connector'); ?></dt><dd><?php echo esc_html($service ? $service->display_name : __('a deleted user', 'seo-engine-connector')); ?></dd></div>
                            <div class="sec-kv__row"><dt><?php esc_html_e('Expires', 'seo-engine-connector'); ?></dt><dd><?php echo esc_html($expires > 0 ? wp_date(get_option('date_format'), $expires) : __('Never', 'seo-engine-connector')); ?></dd></div>
                        </dl>
                    <?php else : ?>
                        <p class="sec-card-description"><?php esc_html_e('No token yet. Generate one, then paste it into SEO Engine when you add this site.', 'seo-engine-connector'); ?></p>
                        <ul class="sec-check">
                            <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('WordPress keeps only a hash of the token.', 'seo-engine-connector'); ?></li>
                            <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('Requests with it run as the administrator who generated it.', 'seo-engine-connector'); ?></li>
                        </ul>
                    <?php endif; ?>
                    <div class="sec-card-actions">
                        <form method="post" action="<?php echo esc_url(self::url('connection')); ?>">
                            <?php wp_nonce_field(self::NONCE); ?>
                            <input type="hidden" name="sec_action" value="generate">
                            <button type="submit" class="button sec-button-primary"><?php echo esc_html($has_token ? __('Rotate token', 'seo-engine-connector') : __('Generate token', 'seo-engine-connector')); ?></button>
                        </form>
                        <?php if ($has_token) : ?>
                            <form method="post" action="<?php echo esc_url(self::url('connection')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Revoke the token? SEO Engine will lose access until a new one is pasted in.', 'seo-engine-connector')); ?>');">
                                <?php wp_nonce_field(self::NONCE); ?>
                                <input type="hidden" name="sec_action" value="revoke">
                                <button type="submit" class="button sec-button-secondary sec-button-danger"><?php esc_html_e('Revoke', 'seo-engine-connector'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="sec-settings-card">
                <div class="sec-card-header">
                    <span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
                    <h2><?php esc_html_e('SEO Engine', 'seo-engine-connector'); ?></h2>
                    <?php if ($seen > 0) : ?>
                        <span class="sec-pill sec-pill--on"><?php esc_html_e('Connected', 'seo-engine-connector'); ?></span>
                    <?php else : ?>
                        <span class="sec-pill"><?php esc_html_e('Waiting', 'seo-engine-connector'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="sec-card-body">
                    <dl class="sec-kv">
                        <div class="sec-kv__row"><dt><?php esc_html_e('Last call', 'seo-engine-connector'); ?></dt><dd><?php
                            echo esc_html($seen > 0
                                /* translators: %s: a time span, such as "5 mins" */
                                ? sprintf(__('%s ago', 'seo-engine-connector'), human_time_diff($seen))
                                : __('Not yet. SEO Engine calls once the site is added with the token.', 'seo-engine-connector'));
                        ?></dd></div>
                        <?php if ($app !== '') : ?>
                            <div class="sec-kv__row"><dt><?php esc_html_e('Called from', 'seo-engine-connector'); ?></dt><dd><a href="<?php echo esc_url($app); ?>" target="_blank" rel="noopener"><?php echo esc_html((string) wp_parse_url($app, PHP_URL_HOST)); ?></a></dd></div>
                        <?php endif; ?>
                        <div class="sec-kv__row"><dt><?php esc_html_e('REST endpoint', 'seo-engine-connector'); ?></dt><dd><code><?php echo esc_html(rest_url(SEC_REST_NAMESPACE . '/site')); ?></code></dd></div>
                        <div class="sec-kv__row"><dt><?php esc_html_e('Header check', 'seo-engine-connector'); ?></dt><dd><?php
                            echo Auth::header_secret() !== ''
                                ? esc_html__('On: requests must carry the x-seo-engine header.', 'seo-engine-connector')
                                : wp_kses(sprintf(
                                    /* translators: %s: link to the Security tab */
                                    __('Off. Set it under %s if a firewall sits in front of the site.', 'seo-engine-connector'),
                                    '<a href="' . esc_url(self::url('security')) . '">' . esc_html__('Security', 'seo-engine-connector') . '</a>'
                                ), ['a' => ['href' => true]]);
                        ?></dd></div>
                    </dl>
                </div>
            </div>

            <div class="sec-settings-card sec-card--wide">
                <div class="sec-card-header">
                    <span class="dashicons dashicons-clock" aria-hidden="true"></span>
                    <h2><?php esc_html_e('Token lifetime', 'seo-engine-connector'); ?></h2>
                </div>
                <div class="sec-card-body">
                    <form method="post" action="<?php echo esc_url(self::url('connection')); ?>">
                        <?php wp_nonce_field(self::NONCE); ?>
                        <input type="hidden" name="sec_action" value="lifetime">
                        <div class="sec-field">
                            <label class="sec-field__label" for="sec_lifetime"><?php esc_html_e('Tokens expire after', 'seo-engine-connector'); ?></label>
                            <select id="sec_lifetime" name="sec_lifetime">
                                <?php foreach ([0 => __('Never', 'seo-engine-connector'), 90 => __('90 days', 'seo-engine-connector'), 180 => __('180 days', 'seo-engine-connector'), 365 => __('A year', 'seo-engine-connector')] as $d => $label) : ?>
                                    <option value="<?php echo (int) $d; ?>" <?php selected($lifetime, $d); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="sec-field__help"><?php
                                echo esc_html($expires > 0
                                    /* translators: %s: date */
                                    ? sprintf(__('The current token expires %s. Rotating it applies the lifetime chosen here.', 'seo-engine-connector'), wp_date(get_option('date_format'), $expires))
                                    : __('The current token does not expire. Rotating it applies the lifetime chosen here.', 'seo-engine-connector'));
                            ?></p>
                        </div>
                        <div class="sec-card-actions">
                            <button type="submit" class="button sec-button-primary"><?php esc_html_e('Save lifetime', 'seo-engine-connector'); ?></button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php
    }

    private static function security_tab(): void
    {
        $secret = Auth::header_secret();
        ?>
        <div class="sec-settings-grid sec-settings-grid--2col">
            <div class="sec-settings-card">
                <div class="sec-card-header">
                    <span class="dashicons dashicons-shield" aria-hidden="true"></span>
                    <h2><?php esc_html_e('Cloudflare header secret', 'seo-engine-connector'); ?></h2>
                    <?php if ($secret !== '') : ?>
                        <span class="sec-pill sec-pill--on"><?php esc_html_e('On', 'seo-engine-connector'); ?></span>
                    <?php else : ?>
                        <span class="sec-pill"><?php esc_html_e('Off', 'seo-engine-connector'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="sec-card-body">
                    <p class="sec-card-description"><?php esc_html_e('SEO Engine sends an x-seo-engine header with every request. Paste the same value here so the connector rejects requests without it, and let it through your Cloudflare WAF so SEO Engine is never challenged. Leave empty to skip the check.', 'seo-engine-connector'); ?></p>
                    <form method="post" action="<?php echo esc_url(self::url('security')); ?>">
                        <?php wp_nonce_field(self::NONCE); ?>
                        <input type="hidden" name="sec_action" value="header">
                        <div class="sec-field">
                            <label class="sec-field__label" for="sec_header_secret">x-seo-engine</label>
                            <input type="text" id="sec_header_secret" name="sec_header_secret" class="sec-field__input sec-field__input--key" autocomplete="off" spellcheck="false" value="<?php echo esc_attr($secret); ?>">
                            <p class="sec-field__help"><?php esc_html_e('64 random hex characters is a good value. Requests must send it exactly, and SEO Engine needs the same value in the site\'s settings.', 'seo-engine-connector'); ?></p>
                        </div>
                        <div class="sec-card-actions">
                            <button type="submit" class="button sec-button-primary"><?php esc_html_e('Save header secret', 'seo-engine-connector'); ?></button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="sec-settings-card">
                <div class="sec-card-header">
                    <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
                    <h2><?php esc_html_e('What the connector does on its own', 'seo-engine-connector'); ?></h2>
                </div>
                <div class="sec-card-body">
                    <ul class="sec-check">
                        <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('Nothing leaves the site unless SEO Engine asks with the token.', 'seo-engine-connector'); ?></li>
                        <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('A change is written only after a person approves it in SEO Engine, and it can be reverted there.', 'seo-engine-connector'); ?></li>
                        <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('A post\'s status never changes: a draft stays a draft. WordPress keeps a revision of every body change.', 'seo-engine-connector'); ?></li>
                        <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('The box in the post editor sends SEO Engine only the post\'s ID, the site\'s address and a key derived from the token.', 'seo-engine-connector'); ?></li>
                    </ul>
                </div>
            </div>
        </div>
        <?php
    }

    private static function discovery_tab(): void
    {
        $d      = Discovery::build();
        $seo    = (string) (($d['seo_plugin']['name'] ?? '') ?: __('None', 'seo-engine-connector'));
        $fields = (string) (($d['custom_fields']['name'] ?? '') ?: __('None', 'seo-engine-connector'));
        $llms   = ($d['llms_txt']['provider'] ?? 'none') !== 'none';
        $stats  = [
            [count((array) ($d['post_types'] ?? [])), __('post types', 'seo-engine-connector'), false],
            [count((array) ($d['taxonomies'] ?? [])), __('taxonomies', 'seo-engine-connector'), false],
            [count((array) ($d['field_groups'] ?? [])), __('field groups', 'seo-engine-connector'), false],
            [$seo, __('SEO plugin', 'seo-engine-connector'), true],
            [$fields, __('custom fields', 'seo-engine-connector'), true],
            [$llms ? __('Found', 'seo-engine-connector') : __('Not found', 'seo-engine-connector'), 'llms.txt', true],
        ];
        ?>
        <div class="sec-settings-card">
            <div class="sec-card-header">
                <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                <h2><?php esc_html_e('What SEO Engine sees', 'seo-engine-connector'); ?></h2>
            </div>
            <div class="sec-card-body">
                <p class="sec-card-description"><?php esc_html_e('The discovery report the connector returns for this site. Field groups without "Show in REST API" are still read by the connector; the flag is reported for information.', 'seo-engine-connector'); ?></p>
                <div class="sec-stats">
                    <?php foreach ($stats as [$value, $label, $is_text]) : ?>
                        <div class="sec-stat">
                            <span class="sec-stat__value<?php echo $is_text ? ' sec-stat__value--text' : ''; ?>"><?php echo esc_html(is_int($value) ? number_format_i18n($value) : (string) $value); ?></span>
                            <span class="sec-stat__label"><?php echo esc_html($label); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <details class="sec-json">
                    <summary><?php esc_html_e('Show discovery JSON', 'seo-engine-connector'); ?></summary>
                    <pre><?php echo esc_html((string) wp_json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
                </details>
            </div>
        </div>
        <?php
    }

    /**
     * SEO Engine's mark for the ink plate: the gear-lens of the brand icon in the brand yellow, with the icon's yellow
     * tile removed (the CSS plate is the background) and the view cropped to the mark. The gear's teeth keep their
     * rotate() transforms: a rotated rounded rectangle has no plainer form. To go back to a generic icon, swap the
     * plate's contents for '<span class="dashicons dashicons-chart-line"></span>'.
     */
    private static function brand_mark(): string
    {
        $y     = '#FFD957';
        $teeth = '';
        foreach ([27, 63, 99, 171, 207, 243, 279, 315, 351] as $deg) {
            $teeth .= '<rect x="514" y="158" width="92" height="96" rx="22" fill="' . $y . '" transform="rotate(' . $deg . ' 560 560)"/>';
        }
        return '<svg class="sec-brand-mark" xmlns="http://www.w3.org/2000/svg" viewBox="130 130 1000 1000" aria-hidden="true" focusable="false">'
            // the lens ring and the gear's teeth around it
            . '<circle cx="560" cy="560" r="287" fill="none" stroke="' . $y . '" stroke-width="74"/>'
            . $teeth
            // the handle
            . '<line x1="808" y1="808" x2="1036" y2="1036" stroke="' . $y . '" stroke-width="128" stroke-linecap="round"/>'
            // the rising line inside the lens, and its arrowhead
            . '<polyline points="410,650 510,550 590,610 712,470" fill="none" stroke="' . $y . '" stroke-width="58" stroke-linecap="round" stroke-linejoin="round"/>'
            . '<polyline points="628,462 716,466 712,552" fill="none" stroke="' . $y . '" stroke-width="58" stroke-linecap="round" stroke-linejoin="round"/>'
            . '</svg>';
    }

    /**
     * @return array{0: ?string, 1: string} The newly generated token, when one was generated, and a confirmation to show.
     */
    private static function handle_actions(): array
    {
        if (empty($_POST['sec_action'])) {
            return [null, ''];
        }
        check_admin_referer(self::NONCE);
        $action = sanitize_key((string) wp_unslash($_POST['sec_action']));

        switch ($action) {
            case 'generate':
                return [Auth::generate_token(get_current_user_id()), ''];

            case 'revoke':
                Auth::revoke_token();
                return [null, __('Token revoked.', 'seo-engine-connector')];

            case 'lifetime':
                update_option('sec_token_lifetime_days', max(0, (int) ($_POST['sec_lifetime'] ?? 0)), false);
                return [null, __('Token lifetime saved; it applies when the token is next rotated.', 'seo-engine-connector')];

            case 'header':
                $value = trim(sanitize_text_field((string) wp_unslash($_POST['sec_header_secret'] ?? '')));
                update_option(Auth::OPT_HEADER_SECRET, $value, false);
                return [null, $value === '' ? __('Header check disabled.', 'seo-engine-connector') : __('Header secret saved.', 'seo-engine-connector')];
        }
        return [null, ''];
    }
}
