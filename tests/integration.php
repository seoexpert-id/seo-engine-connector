<?php
/**
 * Connector integration tests against a LOCAL WordPress copy, through the real REST routes.
 *
 *   php tests/integration.php /path/to/wordpress [filter]
 *
 * The site must have the plugin in wp-content/plugins/seo-engine-connector (a link to this source is fine), with
 * Secure Custom Fields or ACF and Yoast SEO active. Two tests also read field groups named in them.
 * Refuses any site whose home URL is not a local host. Every post it creates is deleted at the end, and the
 * site token it issues for itself is revoked, so the local copy is left as it was apart from the plugin being active.
 */

declare(strict_types=1);

use SEOEngine\Connector\Auth;
use SEOEngine\Connector\Editor;
use SEOEngine\Connector\Media;
use SEOEngine\Connector\Updates;

$root = rtrim($argv[1] ?? '', '/\\');
$only = $argv[2] ?? '';
if ($root === '' || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "usage: php integration.php <path to a local WordPress> [filter]\n");
    exit(2);
}
// a local wp-config may build its URL from the request; name the site the way a .test virtual host does
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? basename($root) . '.test';
$_SERVER['REQUEST_SCHEME'] = $_SERVER['REQUEST_SCHEME'] ?? 'http';
require $root . '/wp-load.php';

$host = (string) parse_url(home_url(), PHP_URL_HOST);
if (!preg_match('/(\.test|\.localhost)$|^(localhost|127\.0\.0\.1)$/', $host)) {
    fwrite(STDERR, "Refusing to run: {$host} is not a local site.\n");
    exit(2);
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin = 'seo-engine-connector/seo-engine-connector.php';
if (!is_plugin_active($plugin)) {
    $r = activate_plugin($plugin);
    if (is_wp_error($r)) {
        fwrite(STDERR, 'Could not activate the connector: ' . $r->get_error_message() . "\n");
        exit(2);
    }
    // its routes hook in while plugins load, which has already happened in this process: start over with it active
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($only), $code);
    exit($code);
}

$admins = get_users(['role' => 'administrator', 'number' => 1]);
if (!$admins) {
    fwrite(STDERR, "No administrator on this site.\n");
    exit(2);
}
$token = Auth::generate_token((int) $admins[0]->ID);   // issued for this run only, revoked below

/** One call through the connector's REST route, authenticated like the app does it. */
function sec_call(string $method, string $path, ?array $body = null): array
{
    global $token;
    [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
    $r = new WP_REST_Request($method, '/seo-engine/v1' . $path);
    parse_str($query, $params);
    $r->set_query_params($params);
    $r->set_header('X-SEO-Engine-Token', $token);
    $secret = Auth::header_secret();
    if ($secret !== '') {
        $r->set_header('x-seo-engine', $secret);
    }
    if ($body !== null) {
        $r->set_header('content-type', 'application/json');
        $r->set_body((string) wp_json_encode($body));
    }
    $res = rest_do_request($r);
    wp_set_current_user(0);
    return [$res->get_status(), $res->get_data()];
}

$made = [];
$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : "\n         {$detail}") . "\n";
}

/** Create a post through the route the studio's Send uses; remembered for cleanup. */
function sec_create(array $payload): array
{
    global $made;
    [$status, $data] = sec_call('POST', '/posts', $payload + ['type' => 'post', 'status' => 'draft', 'content' => '<p>Integration test body.</p>']);
    if (!empty($data['id'])) {
        $made[] = (int) $data['id'];
    }
    return [$status, is_array($data) ? $data : []];
}

$tests = [];

// ---------------------------------------------------------------- gap 4: the SEO title and description reach Yoast
$tests['gap4 yoast title and description'] = static function (): void {
    $title = 'Osaka in Autumn Guide %%page%% %%sep%% %%sitename%%';
    $desc  = 'Where the leaves turn first, and when the crowds arrive.';
    [$status, $data] = sec_create(['title' => 'SEC test: Osaka in Autumn', 'seo' => ['title' => $title, 'description' => $desc]]);
    check('create answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    $id = (int) ($data['id'] ?? 0);
    check('the site runs Yoast SEO', \SEOEngine\Connector\Seo_Adapter::detect()['slug'] === 'yoast');
    check('the post is created as a draft', get_post_status($id) === 'draft', (string) get_post_status($id));
    check('_yoast_wpseo_title holds the title as sent, variables included', get_post_meta($id, '_yoast_wpseo_title', true) === $title,
          var_export(get_post_meta($id, '_yoast_wpseo_title', true), true));
    check('_yoast_wpseo_metadesc holds the description', get_post_meta($id, '_yoast_wpseo_metadesc', true) === $desc,
          var_export(get_post_meta($id, '_yoast_wpseo_metadesc', true), true));
    check('the export reads the stored title back', (string) ($data['seo']['raw']['title'] ?? '') === $title, wp_json_encode($data['seo'] ?? []));
};

$tests['gap4 no seo leaves yoast untouched'] = static function (): void {
    [$status, $data] = sec_create(['title' => 'SEC test: no SEO block']);
    $id = (int) ($data['id'] ?? 0);
    check('create without seo answers 201', $status === 201, "got {$status}");
    check('no Yoast title is stored', get_post_meta($id, '_yoast_wpseo_title', true) === '');
};

// ---------------------------------------------------------------- gap 1: SCF fields written on a brand new post
$tests['gap1 scf fields on create'] = static function (): void {
    $faq = [
        ['_faq_field_question' => 'When do the leaves turn?', '_faq_field_answer' => '<p>Late November.</p>', '_faq_field_heading_tag' => 'h3'],
        ['_faq_field_question' => 'Is Minoo crowded?', '_faq_field_answer' => '<p>On weekends.</p>', '_faq_field_heading_tag' => 'h3'],
    ];
    [$status, $data] = sec_create(['title' => 'SEC test: fields', 'fields' => [
        'faq_field'         => $faq,
        'faq_title_section' => ['_faq_title' => 'Autumn questions', '_faq_title_heading' => 'h2'],
        'post_lead'         => 'A short lead.',
    ]]);
    $id = (int) ($data['id'] ?? 0);
    check('create with fields answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    $rows = get_field('faq_field', $id, false);
    check('faq_field reads back as two rows', is_array($rows) && count($rows) === 2, wp_json_encode($rows));
    check('the repeater keeps its field reference', get_post_meta($id, '_faq_field', true) === 'field_64f6b9a2d784d',
          var_export(get_post_meta($id, '_faq_field', true), true));
    check('row 1 question is stored under the sub-field', get_post_meta($id, 'faq_field_0__faq_field_question', true) === 'When do the leaves turn?',
          var_export(get_post_meta($id, 'faq_field_0__faq_field_question', true), true));
    $group = get_field('faq_title_section', $id);
    check('faq_title_section reads back as a group', is_array($group) && ($group['_faq_title'] ?? '') === 'Autumn questions', wp_json_encode($group));
    check('post_lead is stored', get_field('post_lead', $id) === 'A short lead.', var_export(get_field('post_lead', $id), true));
    check('the export carries the rows', count((array) ($data['fields']['faq_field']['value'] ?? [])) === 2, wp_json_encode($data['fields']['faq_field'] ?? null));
};

// ---------------------------------------------------------------- gap 10: applying a change never publishes a draft
$tests['gap10 apply keeps a draft a draft and a scheduled post scheduled'] = static function (): void {
    $when = gmdate('c', time() + 30 * DAY_IN_SECONDS);
    foreach (['draft' => [], 'future' => ['publish_at' => $when]] as $expect => $extra) {
        [$status, $data] = sec_create(['title' => "SEC test: apply on {$expect}"] + $extra);
        $id = (int) ($data['id'] ?? 0);
        check("the test post starts as {$expect}", get_post_status($id) === $expect, (string) get_post_status($id));
        foreach ([
            'content'     => ['content' => '<p>Rewritten body.</p>'],
            'seo title'   => ['seo' => ['title' => 'New title %%sep%% %%sitename%%']],
            'description' => ['seo' => ['description' => 'New description.']],
            'excerpt'     => ['excerpt' => 'New excerpt.'],
            'custom field' => ['fields' => ['post_lead' => 'New lead.']],
        ] as $kind => $body) {
            [$code, $res] = sec_call('POST', "/posts/{$id}", $body);
            clean_post_cache($id);
            check("{$kind} on a {$expect} post answers 200 and leaves it {$expect}", $code === 200 && get_post_status($id) === $expect,
                  "HTTP {$code}, status " . get_post_status($id) . ': ' . wp_json_encode($res));
        }
        check("the {$expect} post kept its body change", str_contains((string) get_post_field('post_content', $id), 'Rewritten body.'));
    }
};

// ---------------------------------------------------------------- a post title as a change of its own
$tests['post title: the new title is stored as typed and the address stays'] = static function (): void {
    [, $data] = sec_create(['title' => 'SEC test: old title', 'slug' => 'sec-test-title-keeps-its-slug']);
    $id  = (int) ($data['id'] ?? 0);
    $new = "SEC test: Uji From Osaka - the Train's Timetable";
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['title' => $new]);
    clean_post_cache($id);
    check('the change answers 200 and names the title', $code === 200 && in_array('title', (array) ($res['changed'] ?? []), true), "HTTP {$code}: " . wp_json_encode($res['changed'] ?? $res));
    check('the title is stored exactly as sent', get_post_field('post_title', $id, 'raw') === $new, (string) get_post_field('post_title', $id, 'raw'));
    check('the slug and the status are untouched', get_post_field('post_name', $id) === 'sec-test-title-keeps-its-slug' && get_post_status($id) === 'draft',
          get_post_field('post_name', $id) . ', ' . get_post_status($id));
    // what the app gets back is the title as the site shows it; the app compares titles without that typography
    $shown = (string) ($res['after']['title'] ?? '');
    check('the answer carries the title as the site shows it', strtr($shown, ['’' => "'", '–' => '-']) === $new, $shown);
};

// ---------------------------------------------------------------- a description the post does not store itself
// The app reverts a description it put into an empty field by sending an empty one: the page goes back to showing
// what the SEO plugin's template gives it, here the excerpt.
$tests['meta description: without one of its own the post shows its excerpt, and an empty one clears the field'] = static function (): void {
    [, $data] = sec_create(['title' => 'SEC test: description from the excerpt', 'excerpt' => 'The excerpt of the post.']);
    $id = (int) ($data['id'] ?? 0);
    check('with no description of its own the post reports its excerpt', ($data['seo']['raw']['description'] ?? null) === '' && ($data['seo']['description'] ?? '') === 'The excerpt of the post.',
          wp_json_encode($data['seo'] ?? null));
    [, $res] = sec_call('POST', "/posts/{$id}", ['seo' => ['description' => 'A description of its own.']]);
    check('a description of its own is stored and shown', ($res['after']['seo']['raw']['description'] ?? '') === 'A description of its own.' && ($res['before']['seo']['raw']['description'] ?? null) === '',
          wp_json_encode($res['after']['seo'] ?? $res));
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['seo' => ['description' => '']]);
    check('an empty one clears the field and the excerpt shows again', $code === 200 && get_post_meta($id, '_yoast_wpseo_metadesc', true) === ''
          && ($res['after']['seo']['description'] ?? '') === 'The excerpt of the post.', "HTTP {$code}: " . wp_json_encode($res['after']['seo'] ?? $res));
};

// ---------------------------------------------------------------- 0.8.0
function sec_count(string $title): int
{
    return count(get_posts(['title' => $title, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => 5, 'fields' => 'ids']));
}

$tests['0.8 focus keyphrase'] = static function (): void {
    [$status, $data] = sec_create(['title' => 'SEC test: focus', 'seo' => ['title' => 'Autumn %%sep%% %%sitename%%', 'focus_keyphrase' => 'osaka autumn']]);
    $id = (int) ($data['id'] ?? 0);
    check('create answers 201', $status === 201, "got {$status}");
    check('_yoast_wpseo_focuskw holds the keyphrase', get_post_meta($id, '_yoast_wpseo_focuskw', true) === 'osaka autumn',
          var_export(get_post_meta($id, '_yoast_wpseo_focuskw', true), true));
    [$code] = sec_call('POST', "/posts/{$id}", ['seo' => ['focus_keyphrase' => 'koyo osaka']]);
    check('a keyphrase alone can be applied', $code === 200 && get_post_meta($id, '_yoast_wpseo_focuskw', true) === 'koyo osaka', "HTTP {$code}");
};

$tests['0.8 fields by key: camelCase, category groups, unknown names'] = static function (): void {
    [$status, $data] = sec_create(['type' => 'stay', 'title' => 'SEC test: stay', 'fields' => ['hotelStar' => '4', 'hotelRatingScore' => 8.6]]);
    $id = (int) ($data['id'] ?? 0);
    check('a stay with camelCase fields answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    check('hotelStar keeps its case', get_post_meta($id, 'hotelStar', true) === '4' && get_post_meta($id, 'hotelstar', true) === '',
          var_export([get_post_meta($id, 'hotelStar', true), get_post_meta($id, 'hotelstar', true)], true));
    check('get_field reads it back', (string) get_field('hotelStar', $id) === '4', var_export(get_field('hotelStar', $id), true));

    $existed = term_exists('Day Trips', 'category');
    [$status, $data] = sec_create(['title' => 'SEC test: day trip', 'terms' => ['category' => ['Day Trips']], 'fields' => ['dt_travel_time' => '40 minutes']]);
    $id = (int) ($data['id'] ?? 0);
    check('a field of a category-only group resolves once the category is set', $status === 201 && get_field('dt_travel_time', $id) === '40 minutes',
          "got {$status}: " . wp_json_encode($data['message'] ?? get_field('dt_travel_time', $id)));
    if (!$existed && ($t = term_exists('Day Trips', 'category'))) {
        wp_delete_term((int) $t['term_id'], 'category');
    }

    [$status, $data] = sec_create(['title' => 'SEC test: unknown field', 'fields' => ['faq_section' => [], 'post_lead' => 'x']]);
    check('an unknown field name answers 400 naming it', $status === 400 && str_contains((string) ($data['message'] ?? ''), 'faq_section'), "got {$status}: " . wp_json_encode($data));
    check('and leaves no half-made post behind', sec_count('SEC test: unknown field') === 0);
};

$tests['0.8 key takeaways box'] = static function (): void {
    check('the wpnm box is available on this site', \SEOEngine\Connector\Summary::available());
    [$status, $data] = sec_create(['title' => 'SEC test: summary', 'content' => "<p>Intro.</p>\n<hr />\n[summary]\n<h2>Next</h2>",
                                   'summary' => ['title' => 'Key Takeaways', 'content' => '<ul><li>Leaves peak late November.</li></ul>', 'default_state' => 'show']]);
    $id = (int) ($data['id'] ?? 0);
    check('create answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    check('[summary] becomes [summary id=<id>] in the body', str_contains((string) get_post_field('post_content', $id), "[summary id='{$id}']"),
          (string) get_post_field('post_content', $id));
    check('the box content is stored', get_post_meta($id, '_summary_key_takeways_data_key', true) === '<ul><li>Leaves peak late November.</li></ul>');
    check('the export reads it back', ($data['summary']['title'] ?? '') === 'Key Takeaways' && ($data['summary']['default_state'] ?? '') === 'show',
          wp_json_encode($data['summary'] ?? null));
    [$code] = sec_call('POST', "/posts/{$id}", ['summary' => ['content' => '<ul><li>Leaves peak in early December some years.</li></ul>']]);
    check('applying a new box content answers 200 and keeps the post a draft', $code === 200 && get_post_status($id) === 'draft', "HTTP {$code}");
    check('the page shows the new content', str_contains(do_shortcode("[summary id='{$id}']"), 'early December'));
};

$tests['0.8 dated draft, schedule and past dates'] = static function (): void {
    $ts = time() + 7 * DAY_IN_SECONDS;
    $when = gmdate('c', $ts);
    [$status, $data] = sec_create(['title' => 'SEC test: dated draft', 'publish_at' => $when, 'publish_mode' => 'dated_draft']);
    $id = (int) ($data['id'] ?? 0);
    $post = get_post($id);
    check('a dated draft stays a draft', $status === 201 && $post && $post->post_status === 'draft', "got {$status}, " . ($post->post_status ?? '-'));
    check('with its date filled in', $post && $post->post_date_gmt === gmdate('Y-m-d H:i:s', $ts), $post ? $post->post_date_gmt : '-');

    [$status, $data] = sec_create(['title' => 'SEC test: scheduled', 'publish_at' => $when]);
    check('without a mode it is scheduled, as before', $status === 201 && get_post_status((int) ($data['id'] ?? 0)) === 'future');

    [$status, $data] = sec_create(['title' => 'SEC test: past', 'publish_at' => gmdate('c', time() - HOUR_IN_SECONDS)]);
    check('a past date answers 400', $status === 400 && ($data['code'] ?? '') === 'sec_past_date', "got {$status}: " . wp_json_encode($data));
    check('and nothing is published or left behind', sec_count('SEC test: past') === 0);
};

// ---------------------------------------------------------------- 0.9.0 images
// A made-up image host, answered in this process (see the 0.10.0 tests); the allowlist is widened to it.
const SEC_IMG = 'https://img.sec-test.invalid/2026/09/A-Bridge-over-the-River.jpg';
const SEC_IMG_GONE = 'https://img.sec-test.invalid/2026/09/sec-test-this-file-does-not-exist.jpg';
add_filter('sec_image_hosts', static fn(array $h): array => array_merge($h, ['img.sec-test.invalid']));

function sec_test_attachments(): array
{
    return get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'numberposts' => -1,
                      'meta_key' => \SEOEngine\Connector\Media::SOURCE, 'meta_value' => SEC_IMG]);
}

$tests['0.9 images: names, allowlist, anchors'] = static function (): void {
    foreach (sec_test_attachments() as $a) {
        wp_delete_attachment((int) $a, true);   // a clean start: an earlier run's upload would count as reused
    }
    check('a percent-encoded name is decoded', \SEOEngine\Connector\Media::filename(['url' => 'https://img.example/storage/batches/x/London%20Itinerary%20Westminster.jpg'])
          === 'London Itinerary Westminster.jpg');
    // the file-wide filters below add hosts for the other tests; take them away to see the plugin's own default
    global $wp_filter;
    $saved = isset($wp_filter['sec_image_hosts']) ? clone $wp_filter['sec_image_hosts'] : null;
    remove_all_filters('sec_image_hosts');
    check('no outside host is allowed by default', \SEOEngine\Connector\Media::hosts() === [] && !\SEOEngine\Connector\Media::allowed('https://img.example/storage/batches/x/a.jpg'));
    add_filter('sec_image_hosts', static fn(array $h): array => array_merge($h, ['img.example']));   // what a personal plugin does
    check('a host added through the filter is allowed', \SEOEngine\Connector\Media::allowed('https://img.example/storage/batches/x/a.jpg'));
    check('plain http is not', !\SEOEngine\Connector\Media::allowed('http://img.example/storage/a.jpg'));
    remove_all_filters('sec_image_hosts');
    if ($saved !== null) {
        $wp_filter['sec_image_hosts'] = $saved;
    }

    [$status, $data] = sec_create(['title' => 'SEC test: image host', 'content' => '<h2>Where</h2><p>Body.</p>',
                                   'images' => [['url' => 'https://example.com/a.jpg', 'filename' => 'a.jpg', 'place' => 'featured']]]);
    check('an image from another host answers 400', $status === 400 && ($data['code'] ?? '') === 'sec_image_host', "got {$status}: " . wp_json_encode($data));
    check('and leaves no post', sec_count('SEC test: image host') === 0);

    [$status, $data] = sec_create(['title' => 'SEC test: image anchor', 'content' => '<h2>Where the leaves turn</h2><p>Body.</p>',
                                   'images' => [['url' => SEC_IMG, 'filename' => 'x.jpg', 'place' => 'section', 'anchor' => 'Where the leaves are']]]);
    check('a section image whose H2 is not in the body answers 400 naming the H2s', $status === 400 && str_contains((string) ($data['message'] ?? ''), 'Where the leaves turn'),
          "got {$status}: " . wp_json_encode($data));
    check('and uploads nothing', sec_test_attachments() === []);
};

$tests['0.9 images: upload on send, reuse on apply'] = static function (): void {
    $content = "<p>Intro.</p>\n<h2>Where the Leaves Turn First</h2>\n<p>Minoo Park, then Osaka Castle.</p>";
    $images  = [
        ['url' => SEC_IMG, 'filename' => 'London Itinerary Westminster Bridge at Sunrise.jpg', 'alt' => 'Westminster Bridge at sunrise',
         'caption' => 'Day one of three.', 'place' => 'section', 'anchor' => 'where the leaves turn first'],
    ];
    [$status, $data] = sec_create(['title' => 'SEC test: images', 'content' => $content,
                                   'images' => array_merge($images, [array_merge($images[0], ['place' => 'featured'])])]);
    $id = (int) ($data['id'] ?? 0);
    check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    $atts = sec_test_attachments();
    check('one attachment serves both places', count($atts) === 1, (string) count($atts));
    $att = (int) ($atts[0] ?? 0);
    check('the file keeps its given name', basename((string) get_attached_file($att)) === 'London-Itinerary-Westminster-Bridge-at-Sunrise.jpg', basename((string) get_attached_file($att)));
    check('the title is the name without its extension', get_the_title($att) === 'London Itinerary Westminster Bridge at Sunrise', get_the_title($att));
    check('alt text and caption are set', get_post_meta($att, '_wp_attachment_image_alt', true) === 'Westminster Bridge at sunrise'
          && get_post_field('post_excerpt', $att) === 'Day one of three.');
    check('it is the featured image', (int) get_post_thumbnail_id($id) === $att);
    $body = (string) get_post_field('post_content', $id);
    $full = (string) wp_get_attachment_image_src($att, 'full')[0];
    check('the body carries it right after its H2, captioned, full size, linked to the media file',
          (bool) preg_match('#Where the Leaves Turn First</h2>\s*\[caption id="attachment_' . $att . '"[^\]]*\]<a href="' . preg_quote($full, '#') . '"><img class="aligncenter size-full wp-image-' . $att . '" src="' . preg_quote($full, '#') . '"[^>]*/></a> Day one of three\.\[/caption\]#', $body), $body);

    [$code, $res] = sec_call('POST', "/posts/{$id}", ['content' => $content, 'images' => $images]);
    check('applying the same image again answers 200 and reuses it', $code === 200 && count(sec_test_attachments()) === 1 && !empty($res['images'][0]['reused']),
          "HTTP {$code}: " . wp_json_encode($res['images'] ?? $res));
    check('and places it once', substr_count((string) get_post_field('post_content', $id), 'wp-image-' . $att) === 1);

    $before = (string) get_post_field('post_content', $id);
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['content' => $content . '<p>More.</p>',
                                                      'images' => [['url' => SEC_IMG_GONE, 'filename' => 'gone.jpg', 'place' => 'section', 'anchor' => 'Where the Leaves Turn First']]]);
    check('an image the host no longer has answers 409 with the reason', $code === 409 && ($res['code'] ?? '') === 'sec_image_gone', "HTTP {$code}: " . wp_json_encode($res));
    check('and the post is untouched', (string) get_post_field('post_content', $id) === $before);
    check('the error carries the neutral hint', str_contains((string) ($res['message'] ?? ''), 'The image host may have removed it or refused this server'), wp_json_encode($res));
    $hint = static fn(string $h, string $url): string => str_contains($url, 'sec-test-this-file') ? 'Hint for this host.' : $h;
    add_filter('sec_image_gone_hint', $hint, 10, 2);
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['content' => $content . '<p>More.</p>',
                                                      'images' => [['url' => SEC_IMG_GONE, 'filename' => 'gone.jpg', 'place' => 'section', 'anchor' => 'Where the Leaves Turn First']]]);
    remove_filter('sec_image_gone_hint', $hint, 10);
    check('sec_image_gone_hint replaces the hint, given the URL', $code === 409 && str_contains((string) ($res['message'] ?? ''), 'Hint for this host.'), wp_json_encode($res));

    foreach (sec_test_attachments() as $a) {
        wp_delete_attachment((int) $a, true);
    }
};

$tests['0.9 images: a block body gets a core/image block'] = static function (): void {
    $content = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Getting There</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Take the Midosuji Line.</p>\n<!-- /wp:paragraph -->";
    [$status, $data] = sec_create(['title' => 'SEC test: block image', 'content' => $content,
                                   'images' => [['url' => SEC_IMG, 'filename' => 'Getting There.jpg', 'alt' => 'The river', 'caption' => '', 'place' => 'section', 'anchor' => 'Getting There']]]);
    $id  = (int) ($data['id'] ?? 0);
    $att = (int) (sec_test_attachments()[0] ?? 0);
    $body = (string) get_post_field('post_content', $id);
    check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
    $full = (string) wp_get_attachment_image_src($att, 'full')[0];
    check('the image block is full size and links to the media file, the way the image block saves it',
          (bool) preg_match('#<!-- /wp:heading -->\s*<!-- wp:image \{"id":' . $att . ',"sizeSlug":"full","linkDestination":"media"\} -->\s*<figure class="wp-block-image size-full"><a href="'
                            . preg_quote($full, '#') . '"><img src="' . preg_quote($full, '#') . '" alt="The river" class="wp-image-' . $att . '"/></a></figure>\s*<!-- /wp:image -->#', $body), $body);
    $blocks = array_values(array_filter(parse_blocks($body), static fn($b) => $b['blockName'] === 'core/image'));
    check('WordPress parses it as a core/image block with those settings', ($blocks[0]['attrs'] ?? []) === ['id' => $att, 'sizeSlug' => 'full', 'linkDestination' => 'media'],
          wp_json_encode($blocks[0]['attrs'] ?? null));
    foreach (sec_test_attachments() as $a) {
        wp_delete_attachment((int) $a, true);
    }
};

$tests['0.9.2 ?v=<hash> URLs: same bytes reuse, new bytes bring a new attachment'] = static function (): void {
    $made = [];
    $one  = \SEOEngine\Connector\Media::sideload(['url' => SEC_IMG . '?v=a1b2c3', 'filename' => 'Versioned.jpg', 'alt' => 'v1'], 0, true, $made);
    $same = \SEOEngine\Connector\Media::sideload(['url' => SEC_IMG . '?v=a1b2c3', 'filename' => 'Versioned.jpg', 'alt' => 'v1'], 0, true, $made);
    $new  = \SEOEngine\Connector\Media::sideload(['url' => SEC_IMG . '?v=d4e5f6', 'filename' => 'Versioned.jpg', 'alt' => 'v2'], 0, true, $made);
    check('the same ?v= reuses the attachment', is_int($one) && $one === $same, wp_json_encode([$one, $same]));
    check('a new ?v= brings a new one', is_int($new) && $new !== $one, wp_json_encode([$one, $new]));
    check('two uploads in all', count($made) === 2, (string) count($made));
    foreach ($made as $a) {
        wp_delete_attachment((int) $a, true);
    }
};

$tests['0.25.0 the addresses pictures were brought in from'] = static function (): void {
    $made = [];
    $url  = SEC_IMG . '?v=a1b2c3';
    $id   = \SEOEngine\Connector\Media::sideload(['url' => $url, 'filename' => 'Sourced.jpg', 'alt' => 'x'], 0, true, $made);
    check('a picture is brought in', is_int($id), wp_json_encode($made));
    [$status, $got] = sec_call('GET', '/media/sources');
    check('its address is listed once, as it was given', $status === 200 && count(array_keys($got['sources'] ?? [], $url, true)) === 1, (string) $status);
    wp_update_post(['ID' => $id, 'post_status' => 'trash']);
    [, $got] = sec_call('GET', '/media/sources');
    check('not while the picture is in the trash', !in_array($url, $got['sources'], true));
    wp_delete_attachment((int) $id, true);
    [, $got] = sec_call('GET', '/media/sources');
    check('nor once it is deleted', !in_array($url, $got['sources'], true));
    check('and only the app may ask', rest_do_request(new WP_REST_Request('GET', '/seo-engine/v1/media/sources'))->get_status() === 401);
};

$tests['0.9.2 the reach probe gives a verdict'] = static function (): void {
    $asked = [];
    $fake  = static function ($pre, array $args, string $url) use (&$asked) {
        if (!str_ends_with((string) wp_parse_url($url, PHP_URL_HOST), 'example')) {
            return $pre;
        }
        $asked[] = $url;
        return ['headers' => [], 'body' => '', 'response' => ['code' => str_contains($url, 'blocked') ? 403 : 404, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    $hosts = static fn(array $h): array => array_merge($h, ['ok.example', 'blocked.example']);
    $path  = static fn(string $p, string $host): string => $host === 'ok.example' ? '/storage/probe.jpg' : $p;
    add_filter('pre_http_request', $fake, 10, 3);
    add_filter('sec_image_hosts', $hosts);
    add_filter('sec_image_reach_path', $path, 10, 2);
    delete_transient('sec_image_reach_v3');
    $reach = \SEOEngine\Connector\Media::reach();
    delete_transient('sec_image_reach_v3');
    remove_filter('pre_http_request', $fake, 10);
    remove_filter('sec_image_hosts', $hosts);
    remove_filter('sec_image_reach_path', $path, 10);
    check('a 404 means reachable', str_starts_with((string) ($reach['ok.example'] ?? ''), 'reachable'), wp_json_encode($reach));
    check('a 403 means blocked', str_starts_with((string) ($reach['blocked.example'] ?? ''), 'blocked'), wp_json_encode($reach));
    check('the probe path comes from sec_image_reach_path, defaulting to /seo-engine-reach.jpg',
          in_array('https://ok.example/storage/probe.jpg', $asked, true) && in_array('https://blocked.example/seo-engine-reach.jpg', $asked, true), wp_json_encode($asked));
};

// ---------------------------------------------------------------- 0.10.0 image fields from a URL
// A local field group stands in for a recipe site's Pinterest Pin group, and sec-test.invalid serves made-up JPEGs
// (a 1696x2528 one, a 600x900 one too small for the crop, and a file that is not an image).
const SEC_PIN = 'https://sec-test.invalid/storage/gen/pin.jpg?v=1';
if (function_exists('acf_add_local_field_group')) {
    acf_add_local_field_group([
        'key' => 'group_sec_test_pin', 'title' => 'SEC test Pinterest Pin',
        'fields' => [
            ['key' => 'field_sec_pin_image', 'name' => 'sec_pin_image', 'label' => 'Pin Image', 'type' => 'image', 'return_format' => 'url',
             'instructions' => 'Make it in Canva. Size 1000x1500.'],
            ['key' => 'field_sec_pin_board', 'name' => 'sec_pin_board', 'label' => 'Board', 'type' => 'select',
             'choices' => ['906279193704504295' => 'Breakfast', '906279193704504316' => 'Dinner']],
        ],
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
    ]);
}
add_filter('sec_image_hosts', static fn(array $h): array => array_merge($h, ['sec-test.invalid']));
add_filter('pre_http_request', static function ($pre, array $args, string $url) {
    if (!in_array(wp_parse_url($url, PHP_URL_HOST), ['sec-test.invalid', 'img.sec-test.invalid'], true)) {
        return $pre;
    }
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    $file = (string) ($args['filename'] ?? '');
    if ($file === '' || str_contains($path, 'does-not-exist')) {   // the reach probe, or a download of a file that is gone
        return ['headers' => [], 'body' => '', 'response' => ['code' => 404, 'message' => 'Not Found'], 'cookies' => [], 'filename' => null];
    }
    if (str_ends_with($path, 'note.jpg')) {
        file_put_contents($file, 'not an image');
    } else {
        [$w, $h] = str_ends_with($path, 'small.jpg') ? [600, 900] : [1696, 2528];
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 60));
        imagejpeg($im, $file, 85);
    }
    return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $file];
}, 10, 3);

function sec_pin_attachments(): array
{
    global $wpdb;
    return array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", \SEOEngine\Connector\Media::SOURCE, 'https://sec-test.invalid/%')));
}

function sec_pin_clean(): void
{
    foreach (sec_pin_attachments() as $a) {
        wp_delete_attachment($a, true);
    }
}

$tests['0.10 image fields: crop, name, field, reuse'] = static function (): void {
    sec_pin_clean();
    $pin = ['url' => SEC_PIN, 'filename' => 'SEC Test Pinterest Pin', 'alt' => 'Test alt', 'crop' => ['width' => 1000, 'height' => 1500]];
    [$status, $data] = sec_create(['title' => 'SEC test: pin', 'field_images' => ['sec_pin_image' => $pin]]);
    $id  = (int) ($data['id'] ?? 0);
    $rep = $data['field_images']['sec_pin_image'] ?? [];
    $att = (int) ($rep['attachment_id'] ?? 0);
    check('the send answers 201 and reports the attachment', $status === 201 && $att > 0, "got {$status}: " . wp_json_encode($data['field_images'] ?? $data));
    $meta = wp_get_attachment_metadata($att);
    check('it is cut and scaled to exactly 1000x1500', ($meta['width'] ?? 0) === 1000 && ($meta['height'] ?? 0) === 1500, wp_json_encode([$meta['width'] ?? null, $meta['height'] ?? null]));
    check('it keeps the given name with the real extension', basename((string) get_attached_file($att)) === 'SEC-Test-Pinterest-Pin.jpg', basename((string) get_attached_file($att)));
    check('its title is the name and its alt text is set', get_the_title($att) === 'SEC Test Pinterest Pin' && get_post_meta($att, '_wp_attachment_image_alt', true) === 'Test alt');
    check('it is attached to the post', (int) get_post_field('post_parent', $att) === $id);
    check('the field holds its ID, with the field reference', (int) get_post_meta($id, 'sec_pin_image', true) === $att && get_post_meta($id, '_sec_pin_image', true) === 'field_sec_pin_image',
          wp_json_encode([get_post_meta($id, 'sec_pin_image', true), get_post_meta($id, '_sec_pin_image', true)]));
    check('SCF reads it back as the image URL', get_field('sec_pin_image', $id) === wp_get_attachment_url($att), var_export(get_field('sec_pin_image', $id), true));
    check('it is not the featured image and not in the body', !get_post_thumbnail_id($id) && !str_contains((string) get_post_field('post_content', $id), 'wp-image-' . $att));
    check('no warning', !isset($rep['warning']), (string) ($rep['warning'] ?? ''));

    [$status, $again] = sec_create(['title' => 'SEC test: pin again', 'field_images' => ['sec_pin_image' => $pin]]);
    check('sending again reuses it', $status === 201 && ($again['field_images']['sec_pin_image']['attachment_id'] ?? 0) === $att
          && !empty($again['field_images']['sec_pin_image']['reused']) && count(sec_pin_attachments()) === 1, wp_json_encode($again['field_images'] ?? $again));

    [, $plain] = sec_create(['title' => 'SEC test: pin by apply']);
    $pid = (int) ($plain['id'] ?? 0);
    [$code, $res] = sec_call('POST', "/posts/{$pid}", ['field_images' => ['sec_pin_image' => $pin]]);
    check('applying it to an existing post answers 200, reuses it and fills the field', $code === 200 && ($res['field_images']['sec_pin_image']['attachment_id'] ?? 0) === $att
          && (int) get_post_meta($pid, 'sec_pin_image', true) === $att && in_array('fields', (array) ($res['changed'] ?? []), true), "HTTP {$code}: " . wp_json_encode($res));

    [$status, $other] = sec_create(['title' => 'SEC test: pin uncropped', 'field_images' => ['sec_pin_image' => array_diff_key($pin, ['crop' => 1])]]);
    check('the same URL without a crop is a different attachment', ($other['field_images']['sec_pin_image']['attachment_id'] ?? $att) !== $att && count(sec_pin_attachments()) === 2,
          wp_json_encode($other['field_images'] ?? $other));
    sec_pin_clean();
};

$tests['0.10 image fields: too small, not an image, off the allowlist'] = static function (): void {
    sec_pin_clean();
    $crop = ['width' => 1000, 'height' => 1500];
    [$status, $data] = sec_create(['title' => 'SEC test: pin small', 'field_images' => ['sec_pin_image' => ['url' => 'https://sec-test.invalid/small.jpg', 'filename' => 'Small Pin', 'crop' => $crop]]]);
    $rep  = $data['field_images']['sec_pin_image'] ?? [];
    $meta = wp_get_attachment_metadata((int) ($rep['attachment_id'] ?? 0));
    check('a source too small goes in uncropped, never enlarged', $status === 201 && ($meta['width'] ?? 0) === 600 && ($meta['height'] ?? 0) === 900, wp_json_encode($rep));
    check('with a warning naming both sizes', str_contains((string) ($rep['warning'] ?? ''), '600x900') && str_contains((string) ($rep['warning'] ?? ''), '1000x1500'), (string) ($rep['warning'] ?? ''));

    [$status, $data] = sec_create(['title' => 'SEC test: pin broken', 'field_images' => [
        'sec_pin_image' => ['url' => 'https://sec-test.invalid/note.jpg', 'filename' => 'Not a pin'],
    ]]);
    $id = (int) ($data['id'] ?? 0);
    check('a file that is not an image still lets the send complete', $status === 201 && $id > 0, "got {$status}");
    check('the field is left empty and the failure reported', get_post_meta($id, 'sec_pin_image', true) === '' && str_contains((string) ($data['field_images']['sec_pin_image']['error'] ?? ''), 'not an image'),
          wp_json_encode($data['field_images'] ?? null));

    [$status, $data] = sec_create(['title' => 'SEC test: pin host', 'field_images' => ['sec_pin_image' => ['url' => 'https://example.com/pin.jpg']]]);
    check('a host off the allowlist is reported, not fetched', $status === 201 && str_contains((string) ($data['field_images']['sec_pin_image']['error'] ?? ''), 'only fetched from'),
          wp_json_encode($data['field_images'] ?? $data));
    sec_pin_clean();
};

$tests['0.10 the site report: image field size, choices as text'] = static function (): void {
    $fields = [];
    foreach (\SEOEngine\Connector\Fields::groups() as $g) {
        if ($g['key'] === 'group_sec_test_pin') {
            $fields = array_column($g['fields'], null, 'name');
        }
    }
    check('the image field carries its instructions', ($fields['sec_pin_image']['instructions'] ?? '') === 'Make it in Canva. Size 1000x1500.', wp_json_encode($fields['sec_pin_image'] ?? null));
    check('long numeric choices come as text, every digit kept', ($fields['sec_pin_board']['choices'] ?? []) === ['906279193704504295', '906279193704504316'],
          wp_json_encode($fields['sec_pin_board']['choices'] ?? null));
};

// ---------------------------------------------------------------- 0.11.0 images already in the Media Library
/** An upload whose title says nothing ("IMG 4021"): only its alt text and file name describe it. */
function sec_library_image(string $file, string $alt, string $caption = ''): int
{
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $tmp = wp_tempnam($file);
    $im  = imagecreatetruecolor(1200, 800);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 160));
    imagejpeg($im, $tmp, 85);
    $id = media_handle_sideload(['name' => $file, 'tmp_name' => $tmp], 0, null, ['post_title' => 'IMG 4021', 'post_excerpt' => $caption]);
    update_post_meta((int) $id, '_wp_attachment_image_alt', $alt);
    return (int) $id;
}

$tests['0.11 media search: alt text, file names, include, pages'] = static function (): void {
    $a = sec_library_image('sec-test-gion-lanterns.jpg', 'Paper lanterns in Gion at dusk');
    $b = sec_library_image('sec-test-dotonbori.jpg', 'Dotonbori canal neon signs');
    try {
        [$code, $res] = sec_call('GET', '/media?search=' . rawurlencode('lanterns dusk'));
        $ids = array_column((array) ($res['items'] ?? []), 'id');
        check('every word found in the alt text matches', $code === 200 && in_array($a, $ids, true) && !in_array($b, $ids, true), wp_json_encode($ids));
        [, $res] = sec_call('GET', '/media?search=sec-test-dotonbori');
        check('the file name matches', array_column((array) ($res['items'] ?? []), 'id') === [$b], wp_json_encode($res['items'] ?? $res));
        [, $res] = sec_call('GET', '/media?search=' . rawurlencode('lanterns neon'));
        check('a word in neither image matches neither', !array_intersect([$a, $b], array_column((array) ($res['items'] ?? []), 'id')));
        [, $res] = sec_call('GET', "/media?include={$a},{$b}");
        $item = array_column((array) ($res['items'] ?? []), null, 'id')[$a] ?? [];
        check('include returns those IDs with size, file and alt', count((array) ($res['items'] ?? [])) === 2 && ($item['width'] ?? 0) === 1200
              && ($item['file'] ?? '') === 'sec-test-gion-lanterns.jpg' && ($item['alt'] ?? '') === 'Paper lanterns in Gion at dusk', wp_json_encode($item));
        [, $p1] = sec_call('GET', "/media?include={$a},{$b}&per_page=1");
        [, $p2] = sec_call('GET', "/media?include={$a},{$b}&per_page=1&page=2");
        check('pages walk through, with more on the first', !empty($p1['more']) && empty($p2['more']) && ($p1['items'][0]['id'] ?? 0) !== ($p2['items'][0]['id'] ?? 0),
              wp_json_encode([$p1, $p2]));
    } finally {
        wp_delete_attachment($a, true);
        wp_delete_attachment($b, true);
    }
};

$tests['0.11 library images: featured and after an H2, never downloaded or changed'] = static function (): void {
    $a = sec_library_image('sec-test-osaka-castle.jpg', 'Osaka Castle in autumn', 'Library caption');
    $b = sec_library_image('sec-test-minoo-falls.jpg', 'Minoo Falls');
    try {
        $content = "<p>Intro.</p>\n<h2>Where the Leaves Turn First</h2>\n<p>Minoo Park, then Osaka Castle.</p>";
        [$status, $data] = sec_create(['title' => 'SEC test: library images', 'content' => $content, 'images' => [
            ['id' => $a, 'alt' => 'The castle keep above red maples', 'caption' => 'Late November.', 'place' => 'section', 'anchor' => 'Where the Leaves Turn First'],
            ['id' => $b, 'alt' => '', 'place' => 'featured'],
        ]]);
        $id   = (int) ($data['id'] ?? 0);
        $body = (string) get_post_field('post_content', $id);
        $full = (string) wp_get_attachment_image_src($a, 'full')[0];
        check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data));
        check('the library image goes after its H2, full size, linked, with the alt and caption given for this post',
              (bool) preg_match('#Where the Leaves Turn First</h2>\s*\[caption id="attachment_' . $a . '"[^\]]*\]<a href="' . preg_quote($full, '#') . '"><img class="aligncenter size-full wp-image-' . $a
                                . '" src="[^"]+" alt="The castle keep above red maples"[^>]*/></a> Late November\.\[/caption\]#', $body), $body);
        check('the other is the featured image', (int) get_post_thumbnail_id($id) === $b);
        check('the attachments keep their own alt text and caption', get_post_meta($a, '_wp_attachment_image_alt', true) === 'Osaka Castle in autumn'
              && get_post_field('post_excerpt', $a) === 'Library caption');
        check('nothing new is uploaded and they stay unattached', !get_children(['post_parent' => $id, 'post_type' => 'attachment']) && !(int) get_post_field('post_parent', $a));

        [$code, $res] = sec_call('POST', "/posts/{$id}", ['content' => $content, 'images' => [['id' => $b, 'alt' => '', 'place' => 'section', 'anchor' => 'Where the Leaves Turn First']]]);
        check('applying a library image with no alt uses its own alt text', $code === 200 && str_contains((string) get_post_field('post_content', $id), 'alt="Minoo Falls"'),
              "HTTP {$code}: " . wp_json_encode($res['images'] ?? $res));

        [$status, $data] = sec_create(['title' => 'SEC test: not an image', 'content' => $content,
                                       'images' => [['id' => $id, 'place' => 'section', 'anchor' => 'Where the Leaves Turn First']]]);
        check('an ID that is not an image is refused and leaves no post', $status === 400 && ($data['code'] ?? '') === 'sec_bad_image' && sec_count('SEC test: not an image') === 0,
              "got {$status}: " . wp_json_encode($data));
        check('and a failed send never deletes a library image', get_post($a) !== null && get_post($b) !== null);
    } finally {
        wp_delete_attachment($a, true);
        wp_delete_attachment($b, true);
    }
};

// ---------------------------------------------------------------- 0.14.0: fields of a group the post does not match yet
// Two live sites, 11 October 2026: the Roundup group shows only on a post whose template is
// single-post-roundup.php, and the theme gives a post that template when rd_items is first saved. The connector
// looked a field up in the groups that match the post already, so it could never write the field that makes the match.
$tests['0.14 conditional groups: a field of a group for this post type is written before the post matches the group'] = static function (): void {
    $has = false;
    foreach ((array) acf_get_field_groups() as $g) {
        $has = $has || in_array('rd_items', array_column((array) acf_get_fields($g['key']), 'name'), true);
    }
    if (!$has) {
        check('this site has the Roundup field group (skipped: its theme has none)', true);
        return;
    }
    [, $linked] = sec_create(['title' => 'SEC test: a page a roundup links to']);
    $linked_id  = (int) ($linked['id'] ?? 0);
    $rows = [
        ['rd_item_post' => $linked_id, 'rd_item_name' => 'Osaka Castle', 'rd_item_badge' => 'Best first stop', 'rd_item_cost' => '¥600', 'rd_item_gps' => '34.68730, 135.52580'],
        ['rd_item_name' => 'Dotonbori', 'rd_item_best_for' => 'An evening walk', 'rd_item_official_url' => 'https://example.com/'],
        ['rd_item_name' => 'Shitennoji'],
    ];
    [$status, $data] = sec_create(['title' => 'SEC test: roundup', 'content' => "<h2>1. Osaka Castle</h2><p>A.</p>\n<h2>2. Dotonbori</h2><p>B.</p>\n<h2>3. Shitennoji</h2><p>C.</p>",
                                   'fields' => ['rd_ranked' => true, 'rd_method' => '<p>We walked all three.</p>', 'rd_items' => $rows]]);
    $id = (int) ($data['id'] ?? 0);
    check('a new post, on no template yet, takes the three Roundup fields', $status === 201, "got {$status}: " . wp_json_encode($data['message'] ?? null));
    check('the rows are stored through the field, sub-fields by name', (int) get_post_meta($id, 'rd_items', true) === 3 && get_post_meta($id, '_rd_items', true) !== ''
          && get_post_meta($id, 'rd_items_0_rd_item_name', true) === 'Osaka Castle' && (int) get_post_meta($id, 'rd_items_0_rd_item_post', true) === $linked_id
          && get_post_meta($id, 'rd_items_1_rd_item_official_url', true) === 'https://example.com/', wp_json_encode(get_post_meta($id, 'rd_items', true)));
    check('so are the switch and the note', (bool) get_field('rd_ranked', $id) === true && str_contains((string) get_field('rd_method', $id), 'We walked all three.'));
    check('and the theme has put the post on the Roundup template', get_page_template_slug($id) === 'single-post-roundup.php', var_export(get_page_template_slug($id), true));
    check('the export shows the fields and the template', ($data['template'] ?? '') === 'single-post-roundup.php' && count((array) ($data['fields']['rd_items']['value'] ?? [])) === 3,
          wp_json_encode([$data['template'] ?? null, array_keys((array) ($data['fields'] ?? []))]));

    // an update replaces every row: three become one, and nothing of rows two and three is left behind
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['fields' => ['rd_items' => [['rd_item_name' => 'Only one now']]]]);
    check('an update replaces the rows, it does not merge them', $code === 200 && (int) get_post_meta($id, 'rd_items', true) === 1
          && get_post_meta($id, 'rd_items_0_rd_item_name', true) === 'Only one now' && get_post_meta($id, 'rd_items_0_rd_item_badge', true) === ''
          && get_post_meta($id, 'rd_items_1_rd_item_name', true) === '' && get_post_meta($id, 'rd_items_2_rd_item_name', true) === '',
          "HTTP {$code}: " . wp_json_encode([get_post_meta($id, 'rd_items', true), get_post_meta($id, 'rd_items_1_rd_item_name', true)]));

    // an existing post that is not a roundup yet
    [, $plain] = sec_create(['title' => 'SEC test: not a roundup yet', 'content' => '<h2>1. One</h2><p>A.</p>']);
    $pid = (int) ($plain['id'] ?? 0);
    [$code, $res] = sec_call('POST', "/posts/{$pid}", ['fields' => ['rd_items' => [['rd_item_name' => 'One']]]]);
    check('an existing post takes the rows and becomes a roundup', $code === 200 && get_post_meta($pid, 'rd_items_0_rd_item_name', true) === 'One'
          && get_page_template_slug($pid) === 'single-post-roundup.php', "HTTP {$code}: " . wp_json_encode($res['message'] ?? get_page_template_slug($pid)));

    // what is still refused: a field of another post type's group, and a name no group has
    [$code, $res] = sec_call('POST', "/posts/{$pid}", ['fields' => ['hotelStar' => '4']]);
    check('a field that belongs to another post type is still refused', $code === 400 && str_contains((string) ($res['message'] ?? ''), 'hotelStar'), "HTTP {$code}: " . wp_json_encode($res));
    [$code, $res] = sec_call('POST', "/posts/{$pid}", ['fields' => ['rd_itmes' => []]]);
    check('and so is a name no group has', $code === 400 && str_contains((string) ($res['message'] ?? ''), 'rd_itmes'), "HTTP {$code}: " . wp_json_encode($res));
};

// ---------------------------------------------------------------- 0.13.1: backslashes survive every write
// A live site, 10 October 2026: a Key Takeaways box sent as ^\s*\n was stored as ^s*n. WordPress takes one
// level of slashes off whatever is handed to update_post_meta() and update_field(), so each value goes in slashed.
$tests['0.13.1 backslashes: kept in the box, the SEO fields, custom fields and image details, on create and on update'] = static function (): void {
    sec_pin_clean();
    $re  = 'Match ^\s*\n and C:\Users\someone';
    $faq = [['_faq_field_question' => 'What does \d+ match?', '_faq_field_heading_tag' => 'h3', '_faq_field_answer' => '<p>One or more digits: <code>\d+</code>, not <code>\\\\d</code>.</p>']];
    $box = \SEOEngine\Connector\Summary::available();
    $all = static function (int $id) use ($re, $faq, $box): array {
        $att = (int) get_post_thumbnail_id($id);
        return [
            'the body'            => str_contains((string) get_post_field('post_content', $id), $re),
            'the title'           => get_post_field('post_title', $id, 'raw') === "SEC test: {$re}",
            'the SEO title'       => get_post_meta($id, '_yoast_wpseo_title', true) === $re,
            'the description'     => get_post_meta($id, '_yoast_wpseo_metadesc', true) === $re,
            'the focus keyphrase' => get_post_meta($id, '_yoast_wpseo_focuskw', true) === 'regex \d+',
            'a text field'        => get_field('post_lead', $id) === $re,
            'a repeater row'      => get_post_meta($id, 'faq_field_0__faq_field_question', true) === $faq[0]['_faq_field_question']
                                     && get_post_meta($id, 'faq_field_0__faq_field_answer', true) === $faq[0]['_faq_field_answer'],
            'the box'             => !$box || (get_post_meta($id, '_summary_key_takeways_data_key', true) === "<ul><li>{$re}</li></ul>" && get_post_meta($id, '_summary_key_takeways_title_key', true) === 'Use \d+'),
            'the alt text'        => get_post_meta($att, '_wp_attachment_image_alt', true) === 'A path: C:\Users',
            'the caption'         => get_post_field('post_excerpt', $att, 'raw') === 'Typed as \n in the pattern.',
        ];
    };
    $payload = ['title' => "SEC test: {$re}", 'content' => "<p>{$re}</p>", 'seo' => ['title' => $re, 'description' => $re, 'focus_keyphrase' => 'regex \d+'],
                'fields' => ['post_lead' => $re, 'faq_field' => $faq],
                'images' => [['url' => 'https://sec-test.invalid/slashes.jpg', 'filename' => 'Slashes.jpg', 'alt' => 'A path: C:\Users', 'caption' => 'Typed as \n in the pattern.', 'place' => 'featured']]]
             + ($box ? ['summary' => ['content' => "<ul><li>{$re}</li></ul>", 'title' => 'Use \d+']] : []);

    [$status, $data] = sec_create($payload);
    $id = (int) ($data['id'] ?? 0);
    check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data['message'] ?? null));
    foreach ($all($id) as $what => $kept) {
        check("on create, {$what} keeps its backslashes", $kept);
    }
    check('and the export gives them back as they were sent', ($data['seo']['raw']['description'] ?? '') === $re && ($data['fields']['post_lead']['value'] ?? '') === $re,
          wp_json_encode([$data['seo']['raw']['description'] ?? null, $data['fields']['post_lead']['value'] ?? null]));

    // the same values again, as an update of a post that holds something else
    [, $other] = sec_create(['title' => 'SEC test: plain', 'content' => '<p>Plain.</p>']);
    $id2 = (int) ($other['id'] ?? 0);
    [$code, $res] = sec_call('POST', "/posts/{$id2}", $payload);
    clean_post_cache($id2);
    check('the update answers 200', $code === 200, "HTTP {$code}: " . wp_json_encode($res['message'] ?? null));
    foreach ($all($id2) as $what => $kept) {
        check("on update, {$what} keeps its backslashes", $kept);
    }
    // a second write of the same values changes nothing: nothing is slashed twice either
    sec_call('POST', "/posts/{$id2}", $payload);
    clean_post_cache($id2);
    check('writing them again leaves them as they are', !in_array(false, $all($id2), true), wp_json_encode(array_keys(array_filter($all($id2), static fn($k) => !$k))));
    sec_pin_clean();
};

// ---------------------------------------------------------------- a rewrite of a published post, sent from the studio
// The studio sends a whole rewrite as one update. A published post must stay published, at its address, with its
// date; and the answer's `before` must hold what an undo puts back.
$tests['rewrite of a live post: updated in place, still published at the same address, and put back'] = static function (): void {
    [, $data] = sec_create(['title' => 'SEC test: live guide', 'slug' => 'sec-test-live-guide', 'content' => '<p>Old body.</p>', 'excerpt' => 'Old excerpt.',
                            'seo' => ['title' => 'Old SEO title %%sep%% %%sitename%%'], 'fields' => ['post_lead' => 'Old lead.']]);
    $id = (int) ($data['id'] ?? 0);
    wp_update_post(['ID' => $id, 'post_status' => 'publish', 'post_date' => '2026-03-14 09:30:00', 'post_date_gmt' => get_gmt_from_date('2026-03-14 09:30:00'), 'edit_date' => true]);   // published months ago
    clean_post_cache($id);
    $was = get_post($id);
    $rewrite = ['title' => 'SEC test: live guide, rewritten', 'content' => "<p>New body.</p>\n[summary id='{$id}']\n<h2>Getting There</h2>\n<p>By train.</p>",
                'seo' => ['title' => 'New SEO title', 'description' => 'A description of its own.'], 'fields' => ['post_lead' => 'New lead.']];
    if (\SEOEngine\Connector\Summary::available()) {
        $rewrite['summary'] = ['content' => '<ul><li>New point.</li></ul>', 'title' => 'Quick Answer', 'default_state' => 'show'];
    }
    [$code, $res] = sec_call('POST', "/posts/{$id}", $rewrite);
    clean_post_cache($id);
    $now = get_post($id);
    check('the update answers 200 and the post is still published', $code === 200 && $now->post_status === 'publish', "HTTP {$code}, status {$now->post_status}: " . wp_json_encode($res['code'] ?? null));
    check('at the same address, with the same publish date', $now->post_name === 'sec-test-live-guide' && $now->post_date === '2026-03-14 09:30:00' && $now->post_date_gmt === $was->post_date_gmt && get_permalink($id) === get_permalink($was),
          "{$now->post_name}, {$now->post_date} / {$now->post_date_gmt} vs {$was->post_date_gmt}");
    check('its title, body, SEO title and field are the new ones', $now->post_title === 'SEC test: live guide, rewritten' && str_contains($now->post_content, 'New body.')
          && get_post_meta($id, '_yoast_wpseo_title', true) === 'New SEO title' && get_field('post_lead', $id) === 'New lead.');
    check('the excerpt it was not given is left alone', $now->post_excerpt === 'Old excerpt.', $now->post_excerpt);
    $before = (array) ($res['before'] ?? []);
    check('the answer holds what was replaced', ($before['content']['raw'] ?? '') === '<p>Old body.</p>' && ($before['seo']['raw']['title'] ?? '') === 'Old SEO title %%sep%% %%sitename%%'
          && ($before['seo']['raw']['description'] ?? null) === '' && ($before['fields']['post_lead']['value'] ?? '') === 'Old lead.', wp_json_encode([$before['seo']['raw'] ?? null, $before['fields']['post_lead'] ?? null]));

    // the undo: what was replaced, sent back the way the app builds it; an empty description hands it back to the template
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: live guide', 'content' => '<p>Old body.</p>',
                                                      'seo' => ['title' => 'Old SEO title %%sep%% %%sitename%%', 'description' => ''], 'fields' => ['post_lead' => 'Old lead.']]);
    clean_post_cache($id);
    $back = get_post($id);
    check('the undo puts the old post back, still published', $code === 200 && $back->post_status === 'publish' && $back->post_title === 'SEC test: live guide' && $back->post_content === '<p>Old body.</p>'
          && get_post_meta($id, '_yoast_wpseo_title', true) === 'Old SEO title %%sep%% %%sitename%%' && get_post_meta($id, '_yoast_wpseo_metadesc', true) === '' && get_field('post_lead', $id) === 'Old lead.',
          "HTTP {$code}: " . wp_json_encode([$back->post_status, $back->post_title, get_post_meta($id, '_yoast_wpseo_metadesc', true)]));
};

$tests['rewrite of a scheduled post: updated in place, still scheduled for the same date'] = static function (): void {
    $when = gmdate('c', time() + 22 * DAY_IN_SECONDS);
    [, $data] = sec_create(['title' => 'SEC test: scheduled guide', 'slug' => 'sec-test-scheduled-guide', 'content' => '<p>Old body.</p>', 'publish_at' => $when]);
    $id  = (int) ($data['id'] ?? 0);
    $was = get_post($id);
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: scheduled guide, rewritten', 'content' => "<p>New body.</p>\n<h2>Where to Stand</h2>\n<p>By the river.</p>",
                                                      'seo' => ['title' => 'New SEO title', 'description' => 'A description of its own.'], 'fields' => ['post_lead' => 'New lead.']]);
    clean_post_cache($id);
    $now = get_post($id);
    check('the post started scheduled', $was->post_status === 'future', $was->post_status);
    check('the rewrite answers 200 and leaves it scheduled', $code === 200 && $now->post_status === 'future', "HTTP {$code}, status {$now->post_status}");
    check('for the same date, at the same address', $now->post_date_gmt === $was->post_date_gmt && $now->post_date === $was->post_date && $now->post_name === 'sec-test-scheduled-guide',
          "{$now->post_date_gmt} vs {$was->post_date_gmt}, {$now->post_name}");
    check('with the new title, body and SEO title', $now->post_title === 'SEC test: scheduled guide, rewritten' && str_contains($now->post_content, 'New body.')
          && get_post_meta($id, '_yoast_wpseo_title', true) === 'New SEO title');
    check('and WordPress still has it queued to publish', (int) wp_next_scheduled('publish_future_post', [$id]) === (int) strtotime($was->post_date_gmt . ' GMT'),
          var_export(wp_next_scheduled('publish_future_post', [$id]), true));
};

// ---------------------------------------------------------------- 0.13.0: images in a gallery and in a repeater row
// A live site, 9 October 2026: thirteen image objects in dt_gallery were stored as thirteen zeros.
$tests['0.13 field images: a gallery and a repeater row take image objects and attachment IDs'] = static function (): void {
    sec_pin_clean();
    $existed = term_exists('Day Trips', 'category');
    $img = static fn(string $file, string $alt): array => ['url' => "https://sec-test.invalid/{$file}", 'filename' => pathinfo($file, PATHINFO_FILENAME), 'alt' => $alt];
    [$status, $data] = sec_create(['title' => 'SEC test: day trip gallery', 'terms' => ['category' => ['Day Trips']], 'fields' => [
        'dt_gallery'   => [$img('ise-bridge.jpg', 'The Uji Bridge'), $img('ise-torii.jpg', 'A plain torii')],
        'dt_itinerary' => [['dt_itin_name' => 'Naiku', 'dt_itin_image' => $img('ise-naiku.jpg', 'The inner shrine')]],
    ]]);
    $id = (int) ($data['id'] ?? 0);
    $raw = array_map('intval', (array) get_field('dt_gallery', $id, false));
    check('the send answers 201 and reports both fields', $status === 201 && count((array) ($data['field_images']['dt_gallery']['attachment_ids'] ?? [])) === 2
          && count((array) ($data['field_images']['dt_itinerary']['attachment_ids'] ?? [])) === 1, "got {$status}: " . wp_json_encode($data['field_images'] ?? $data));
    check('the gallery holds two attachments, in the order given', count($raw) === 2 && min($raw) > 0
          && get_post_meta($raw[0], '_wp_attachment_image_alt', true) === 'The Uji Bridge' && get_post_meta($raw[1], '_wp_attachment_image_alt', true) === 'A plain torii', wp_json_encode($raw));
    $row = (int) get_post_meta($id, 'dt_itinerary_0_dt_itin_image', true);
    check('the row holds its image and keeps its text', $row > 0 && wp_attachment_is_image($row) && get_post_meta($id, 'dt_itinerary_0_dt_itin_name', true) === 'Naiku',
          var_export([$row, get_post_meta($id, 'dt_itinerary_0_dt_itin_name', true)], true));
    check('the export gives every gallery image its ID', array_column((array) ($data['fields']['dt_gallery']['value'] ?? []), 'id') === $raw,
          wp_json_encode($data['fields']['dt_gallery']['value'] ?? null));

    // attachment IDs, alone or mixed with new images, in a gallery and in a row
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['fields' => [
        'dt_gallery'   => [$raw[1], $img('ise-okage.jpg', 'Okage Yokocho'), $raw[0]],
        'dt_itinerary' => [['dt_itin_name' => 'Geku', 'dt_itin_image' => $raw[0]]],
    ]]);
    $mixed = array_map('intval', (array) get_field('dt_gallery', $id, false));
    check('IDs and a new image mix in a gallery, in order', $code === 200 && count($mixed) === 3 && $mixed[0] === $raw[1] && $mixed[2] === $raw[0] && $mixed[1] > 0 && !in_array($mixed[1], $raw, true),
          "HTTP {$code}: " . wp_json_encode($mixed));
    check('an ID works in a row', (int) get_post_meta($id, 'dt_itinerary_0_dt_itin_image', true) === $raw[0]);

    // sending the same images again uploads nothing new
    $before = count(sec_pin_attachments());
    sec_call('POST', "/posts/{$id}", ['fields' => ['dt_gallery' => [$img('ise-bridge.jpg', 'The Uji Bridge'), $img('ise-torii.jpg', 'A plain torii')]]]);
    check('the same images sent again are reused', count(sec_pin_attachments()) === $before && array_map('intval', (array) get_field('dt_gallery', $id, false)) === $raw);

    // one image that cannot be brought in: the field stays as it was, what was uploaded for it is taken back out
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['fields' => [
        'dt_gallery'     => [$img('ise-new.jpg', 'New'), $img('note.jpg', 'Not an image')],
        'dt_travel_time' => '95 minutes',
    ]]);
    check('a gallery with a bad image is reported and left as it was', $code === 200 && str_contains((string) ($res['field_images']['dt_gallery']['error'] ?? ''), 'note')
          && array_map('intval', (array) get_field('dt_gallery', $id, false)) === $raw, "HTTP {$code}: " . wp_json_encode($res['field_images'] ?? $res));
    check('the image uploaded before the bad one is deleted again, and the other field is written', count(sec_pin_attachments()) === $before && get_field('dt_travel_time', $id) === '95 minutes',
          count(sec_pin_attachments()) . ' attachments, ' . var_export(get_field('dt_travel_time', $id), true));

    // a gallery handed back the way a URL-returning field reports it: the site's own image URLs
    $urls = array_map('wp_get_attachment_url', array_reverse($raw));
    sec_call('POST', "/posts/{$id}", ['fields' => ['dt_gallery' => array_map(static fn($u) => ['id' => 0, 'url' => $u], $urls)]]);
    check('images given by their URL on this site resolve to their attachments', array_map('intval', (array) get_field('dt_gallery', $id, false)) === array_reverse($raw),
          wp_json_encode(get_field('dt_gallery', $id, false)));

    sec_pin_clean();
    if (!$existed && ($t = term_exists('Day Trips', 'category'))) {
        wp_delete_term((int) $t['term_id'], 'category');
    }
};

// ---------------------------------------------------------------- 0.12.0: an image under an H3 or an H4
$tests['0.12 images: under the H3 or H4 its anchor names, in a classic body and in blocks'] = static function (): void {
    sec_pin_clean();
    $content = "<p>Intro.</p>\n<h2>Where to Buy</h2>\n<p>Three places.</p>\n<h3>At Narita Airport</h3>\n<p>Arrivals hall.</p>\n<h4>Terminal 2</h4>\n<p>Counter 14.</p>";
    [$status, $data] = sec_create(['title' => 'SEC test: image under an H3', 'content' => $content, 'images' => [
        ['url' => 'https://sec-test.invalid/narita.jpg', 'filename' => 'Narita Arrivals.jpg', 'alt' => 'The arrivals hall', 'place' => 'section', 'anchor' => 'At Narita Airport'],
        ['url' => 'https://sec-test.invalid/terminal.jpg', 'filename' => 'Terminal 2.jpg', 'alt' => 'Counter 14', 'place' => 'section', 'anchor' => 'terminal 2'],
    ]]);
    $body = (string) get_post_field('post_content', (int) ($data['id'] ?? 0));
    check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data['message'] ?? null));
    check('the first image sits right after its H3', (bool) preg_match('#At Narita Airport</h3>\s*<a href="[^"]+"><img [^>]*alt="The arrivals hall"[^>]*/></a>\s*<p>Arrivals hall\.#', $body), $body);
    check('the second right after its H4', (bool) preg_match('#Terminal 2</h4>\s*<a href="[^"]+"><img [^>]*alt="Counter 14"[^>]*/></a>\s*<p>Counter 14\.#', $body), $body);
    check('and nothing was put under the H2', (bool) preg_match('#Where to Buy</h2>\s*<p>Three places\.#', $body), $body);

    $blocks = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Where to Buy</h2>\n<!-- /wp:heading -->\n\n<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">At Narita Airport</h3>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Arrivals hall.</p>\n<!-- /wp:paragraph -->";
    [$status, $data] = sec_create(['title' => 'SEC test: image block under an H3', 'content' => $blocks, 'images' => [
        ['url' => 'https://sec-test.invalid/narita.jpg', 'filename' => 'Narita Arrivals.jpg', 'alt' => 'The arrivals hall', 'place' => 'section', 'anchor' => 'At Narita Airport'],
    ]]);
    $body = (string) get_post_field('post_content', (int) ($data['id'] ?? 0));
    check('in a block body the image block follows the H3 block', $status === 201
          && (bool) preg_match('#At Narita Airport</h3>\s*<!-- /wp:heading -->\s*<!-- wp:image \{[^}]*\} -->\s*<figure class="wp-block-image size-full">#', $body), $body);

    [$status, $data] = sec_create(['title' => 'SEC test: no such heading', 'content' => $content, 'images' => [
        ['url' => 'https://sec-test.invalid/narita.jpg', 'filename' => 'x.jpg', 'place' => 'section', 'anchor' => 'At Haneda Airport'],
    ]]);
    check('an anchor no heading reads answers 400 and lists the headings of every level', $status === 400
          && str_contains((string) ($data['message'] ?? ''), 'At Narita Airport') && str_contains((string) ($data['message'] ?? ''), 'Terminal 2'), "got {$status}: " . wp_json_encode($data));
    sec_pin_clean();
};

// ---------------------------------------------------------------- 0.27.0: an image after the section's first paragraph
$tests['0.27 images: after the first paragraph under the heading, when asked'] = static function (): void {
    sec_pin_clean();
    $content = "<p>Intro.</p>\n<h2>Where to Buy</h2>\n<p>Three <em>good</em> places.</p>\n<p>More.</p>\n<h3>At Narita Airport</h3>\n<ul>\n<li>Arrivals hall.</li>\n</ul>\n<p>Late.</p>";
    [$status, $data] = sec_create(['title' => 'SEC test: image after a paragraph', 'content' => $content, 'images' => [
        ['url' => 'https://sec-test.invalid/narita.jpg', 'filename' => 'Narita Arrivals.jpg', 'alt' => 'Second', 'place' => 'section', 'anchor' => 'Where to Buy', 'position' => 'paragraph'],
        ['url' => 'https://sec-test.invalid/terminal.jpg', 'filename' => 'Terminal 2.jpg', 'alt' => 'First', 'place' => 'section', 'anchor' => 'Where to Buy'],
        ['url' => 'https://sec-test.invalid/picked.jpg', 'filename' => 'Lumpia Platter.jpg', 'alt' => 'Third', 'place' => 'section', 'anchor' => 'At Narita Airport', 'position' => 'paragraph'],
    ]]);
    $body = (string) get_post_field('post_content', (int) ($data['id'] ?? 0));
    check('the send answers 201', $status === 201, "got {$status}: " . wp_json_encode($data['message'] ?? null));
    check('it sits between the first paragraph and the second', (bool) preg_match('#Three <em>good</em> places\.</p>\s*<a href="[^"]+"><img [^>]*alt="Second"[^>]*/></a>\s*<p>More\.#', $body), $body);
    check('one without a position stays right after the heading', (bool) preg_match('#Where to Buy</h2>\s*<a href="[^"]+"><img [^>]*alt="First"[^>]*/></a>\s*<p>Three #', $body), $body);
    check('a section that opens with a list gets it after the heading, never inside the list', (bool) preg_match('#At Narita Airport</h3>\s*<a href="[^"]+"><img [^>]*alt="Third"[^>]*/></a>\s*<ul>#', $body), $body);

    $att   = (int) (sec_pin_attachments()[0] ?? 0);
    $place = static fn(string $c): string => (string) preg_replace('#\s*(?:<!-- wp:image .*?<!-- /wp:image -->|<a href="[^"]*"><img [^>]*/></a>)\s*#s', '{IMG}',
                                                                  Media::place($c, [[$att, ['anchor' => 'Here', 'position' => 'paragraph']]]));
    check('text the classic editor stored without tags ends at the blank line', $place("<h2>Here</h2>\nOne <strong>line</strong>\nand [note] its second.\n\nNext.") === "<h2>Here</h2>\nOne <strong>line</strong>\nand [note] its second.{IMG}Next.",
          $place("<h2>Here</h2>\nOne <strong>line</strong>\nand [note] its second.\n\nNext."));
    check('or at the block that follows it', $place("<h2>Here</h2>\nOne line.\n<ul><li>a</li></ul>") === "<h2>Here</h2>\nOne line.{IMG}<ul><li>a</li></ul>", $place("<h2>Here</h2>\nOne line.\n<ul><li>a</li></ul>"));
    foreach (["<h2>Here</h2>\n<h3>Next</h3>\n<p>x</p>", "<h2>Here</h2>\n[table id=1 /]\n\nText.", "<h2>Here</h2>\n<p>never closed\n<h3>Next</h3>\n<p>x</p>", '<h2>Here</h2>'] as $c) {
        check('no opening paragraph: right after the heading', str_starts_with($place($c), '<h2>Here</h2>{IMG}') && str_replace('{IMG}', '', $place($c)) === str_replace("</h2>\n", '</h2>', $c), $place($c));
    }
    $blocks = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Here</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph {\"align\":\"left\"} -->\n<p class=\"has-text-align-left\">One.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Two.</p>\n<!-- /wp:paragraph -->";
    check('in a block body it follows the whole paragraph block', str_contains($place($blocks), "One.</p>\n<!-- /wp:paragraph -->{IMG}<!-- wp:paragraph -->\n<p>Two."), $place($blocks));
    $long = '<h2>Here</h2><p>' . str_repeat('word <b>and</b> word ', 40000) . '</p><p>Next.</p>';
    check('a very long paragraph is kept whole', str_replace('{IMG}', '', $place($long)) === $long && str_contains($place($long), '</p>{IMG}<p>Next.'));
    sec_pin_clean();
};

// ---------------------------------------------------------------- an unpicked featured candidate kept for the library
// The app sends it with place "library" and no anchor. Since 0.12.0 the connector uploads such an image and places it
// nowhere; before, it put any non-featured image after the H2 its anchor names, and no H2 reads as an empty anchor.
$tests['library-only images: uploaded with their details, set and placed nowhere'] = static function (): void {
    sec_pin_clean();
    $content = "<p>Intro.</p>\n<h2>Where the Leaves Turn First</h2>\n<p>Minoo Park.</p>";
    [$status, $data] = sec_create(['title' => 'SEC test: kept candidate', 'content' => $content, 'images' => [
        ['url' => 'https://sec-test.invalid/picked.jpg', 'filename' => 'Lumpia Platter.jpg', 'alt' => 'The platter', 'place' => 'featured'],
        ['url' => 'https://sec-test.invalid/unpicked.jpg', 'filename' => 'Lumina Liu Lumpia Serving.jpg', 'alt' => 'Setting down a platter',
         'caption' => 'Twenty four rolls.', 'place' => 'library', 'anchor' => ''],
    ]]);
    $id   = (int) ($data['id'] ?? 0);
    $kept = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'numberposts' => 1,
                       'meta_key' => \SEOEngine\Connector\Media::SOURCE, 'meta_value' => 'https://sec-test.invalid/unpicked.jpg']);
    $att  = (int) ($kept[0] ?? 0);
    check('the send answers 201 and both images are in the library', $status === 201 && $att > 0 && count(sec_pin_attachments()) === 2, "got {$status}: " . wp_json_encode($data['code'] ?? null));
    check('the kept one has its name, alt text and caption', basename((string) get_attached_file($att)) === 'Lumina-Liu-Lumpia-Serving.jpg'
          && get_post_meta($att, '_wp_attachment_image_alt', true) === 'Setting down a platter' && get_post_field('post_excerpt', $att) === 'Twenty four rolls.');
    check('it is not the featured image', (int) get_post_thumbnail_id($id) > 0 && (int) get_post_thumbnail_id($id) !== $att);
    check('and it is nowhere in the body', (string) get_post_field('post_content', $id) === $content, (string) get_post_field('post_content', $id));
    sec_pin_clean();
};

// ---------------------------------------------------------------- 0.17: 404 log and redirects
$tests['0.17 404s: counted for people and bots apart, probes left out; redirects served on a 404 only'] = static function (): void {
    $R = \SEOEngine\Connector\Redirects::class;
    global $wpdb;
    $kept = get_option($R::OPT, []);
    delete_option($R::OPT);
    $R::install();
    $wpdb->query('DELETE FROM ' . $R::table() . " WHERE path LIKE '/sec-test-%' OR path = '/wp-login.php'");
    $visit = static function (string $uri, string $ua, string $ref = '') use ($R): ?array {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_USER_AGENT'] = $ua;
        $_SERVER['HTTP_REFERER'] = $ref;
        $GLOBALS['wp_query']->set_404();
        $caught = null;
        $stop = static function ($location, $status) use (&$caught) { $caught = [$location, $status]; throw new RuntimeException('redirected'); };
        add_filter('wp_redirect', $stop, 10, 2);
        try { $R::serve(); } catch (RuntimeException $e) { /* the redirect, stopped before exit */ }
        remove_filter('wp_redirect', $stop, 10);
        return $caught;
    };
    $row = static fn(string $path) => $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $R::table() . ' WHERE path = %s', $path), ARRAY_A);

    $visit('/sec-test-old-guide/?utm_source=x', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'https://example.com/list?q=private#top');
    $visit('/sec-test-old-guide/', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
    $visit('/wp-login.php', 'Mozilla/5.0 (Windows NT 10.0)');
    $r = $row('/sec-test-old-guide');
    check('a person and a bot are counted apart, the referrer kept without its query', $r && (int) $r['human'] === 1 && (int) $r['bots'] === 1 && $r['referrer'] === 'https://example.com/list', wp_json_encode($r));
    check('a probe for wp-login.php is not logged', $row('/wp-login.php') === null);
    [$status, $data] = sec_call('GET', '/not-found?per_page=2000');
    $listed = array_values(array_filter($data['rows'] ?? [], static fn($x) => $x['path'] === '/sec-test-old-guide'));
    check('the log answers with it', $status === 200 && ($listed[0]['human'] ?? 0) === 1 && str_ends_with((string) ($listed[0]['last_seen'] ?? ''), 'Z'), "got {$status}");

    $live = get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1])[0];
    $to   = get_permalink($live);
    [$status, $data] = sec_call('POST', '/redirects', ['from' => '/sec-test-old-guide/', 'to' => $to]);
    check('a redirect to a live page is added', $status === 200 && ($data['from'] ?? '') === '/sec-test-old-guide', "got {$status}: " . wp_json_encode($data));
    check('and served to the old address with a 301', $visit('/sec-test-old-guide', 'Mozilla/5.0') === [$to, 301]);
    [$status] = sec_call('POST', '/redirects', ['from' => (string) wp_parse_url($to, PHP_URL_PATH), 'to' => home_url('/')]);
    check('a live page is never redirected', $status === 409, "got {$status}");
    [$status] = sec_call('POST', '/redirects', ['from' => '/sec-test-b', 'to' => home_url('/sec-test-old-guide/')]);
    check('nor sent to an address that is itself redirected', $status === 409, "got {$status}");
    [$status] = sec_call('POST', '/redirects', ['from' => '/sec-test-c', 'to' => '/sec-test-c/']);
    check('nor to itself', $status === 400, "got {$status}");
    [$status] = sec_call('POST', '/redirects', ['from' => '/sec-test-c', 'to' => 'https://example.com/elsewhere']);
    check('nor off the site', $status === 400, "got {$status}");
    // 0.24.2: WordPress guessed a same-slug page elsewhere for a 404 and redirected before serve()
    $_SERVER['REQUEST_URI'] = '/sec-test-old-guide/?utm_source=x';
    check('WordPress does not guess a page for an address with a redirect', apply_filters('do_redirect_guess_404_permalink', true) === false);
    $_SERVER['REQUEST_URI'] = '/sec-test-no-redirect/';
    check('and still guesses for every other 404', apply_filters('do_redirect_guess_404_permalink', true) === true);
    check('nor overrides a site that turned guessing off', $R::let_guess(false) === false);

    [$status, $data] = sec_call('DELETE', '/redirects', ['from' => 'sec-test-old-guide']);
    check('a redirect is taken away', $status === 200 && ($data['removed'] ?? false) === true && !isset(get_option($R::OPT, [])['/sec-test-old-guide']), "got {$status}: " . wp_json_encode($data));

    $wpdb->query('DELETE FROM ' . $R::table() . " WHERE path LIKE '/sec-test-%'");
    $kept ? update_option($R::OPT, $kept, false) : delete_option($R::OPT);
};

// ---------------------------------------------------------------- 0.19: less 404 noise, a hard cap
$tests['0.19 404s: scanners and self-referred visits are not written, WordPress sends /admin on first, the table is capped'] = static function (): void {
    $R = \SEOEngine\Connector\Redirects::class;
    global $wpdb;
    $R::install();
    $t = $R::table();
    $wpdb->query("DELETE FROM {$t} WHERE path LIKE '/sec-test-%' OR path IN ('/graphql', '/actuator/env')");
    $visit = static function (string $uri, string $ref = '') use ($R): void {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)';
        $_SERVER['HTTP_REFERER'] = $ref;
        $GLOBALS['wp_query']->set_404();
        $R::serve();
    };
    $logged = static fn(string $path): bool => (bool) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE path = %s", $path));

    $visit('/graphql');
    $visit('/actuator/env');
    $visit('/sec-test-probe/', home_url('/sec-test-probe/'));
    $visit('/sec-test-bare', 'www.' . wp_parse_url(home_url(), PHP_URL_HOST) . '/sec-test-bare');
    $visit('/sec-test-real/', home_url('/'));
    check("other software's endpoints are not written", !$logged('/graphql') && !$logged('/actuator/env'));
    check('nor a visit naming itself as its referrer, with or without a scheme', !$logged('/sec-test-probe') && !$logged('/sec-test-bare'));
    check('a real 404 still is', $logged('/sec-test-real'));
    check('the log runs after WordPress sends /admin and /login on', has_action('template_redirect', [$R, 'serve']) > has_action('template_redirect', 'wp_redirect_admin_locations'));

    $have  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}");
    $human = 5000 - $have;   // with ten bots-only rows on top, the table is ten over
    $rows  = [];
    for ($i = 0; $i < $human + 10; $i++) {
        $p = "/sec-test-cap-{$i}";
        $rows[] = $i < 10 ? $wpdb->prepare('(%s, %s, 0, 2, %s, %s, %s)', md5($p), $p, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS), gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS), '')
                          : $wpdb->prepare('(%s, %s, 2, 0, %s, %s, %s)', md5($p), $p, current_time('mysql', true), current_time('mysql', true), '');
    }
    $wpdb->query("INSERT INTO {$t} (hash, path, human, bots, first_seen, last_seen, referrer) VALUES " . implode(',', $rows));
    $R::prune();
    check('the table is held at 5,000 rows, bots-only rows dropped before any a person asked for',
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}") === 5000 && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE path LIKE '/sec-test-cap-%' AND human > 0") === $human);
    $wpdb->query("DELETE FROM {$t} WHERE path LIKE '/sec-test-%'");
};

// ---------------------------------------------------------------- 0.16: alt text cards
$tests['0.16 alt text: the body and an empty library alt; one written in WordPress is left alone'] = static function (): void {
    $att = wp_insert_attachment(['post_title' => 'SEC alt test', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit', 'guid' => 'https://sec-test.invalid/alt.jpg']);
    $src = 'https://sec-test.invalid/alt.jpg';
    $id  = (int) (sec_create(['title' => 'SEC test: alt text', 'content' => "<p>Intro.</p>\n<img class=\"wp-image-{$att}\" src=\"{$src}\" alt=\"\">"])[1]['id'] ?? 0);
    $set = static fn(string $alt, string $if) => sec_call('POST', "/posts/{$id}", [
        'content' => "<p>Intro.</p>\n<img class=\"wp-image-{$att}\" src=\"{$src}\" alt=\"" . esc_attr($alt) . '">',
        'media_alt' => [(string) $att => ['alt' => $alt, 'if' => $if]]]);
    $lib = static fn(): string => (string) get_post_meta($att, '_wp_attachment_image_alt', true);

    [$status, $data] = $set('Phoenix Hall across its pond', '');
    check('the apply answers 200 and reports the library alt written', $status === 200 && ($data['media_alt'][0]['written'] ?? null) === true && in_array('media_alt', $data['changed'] ?? [], true), "got {$status}: " . wp_json_encode($data));
    check('the body and the library hold it', str_contains((string) get_post_field('post_content', $id), 'alt="Phoenix Hall across its pond"') && $lib() === 'Phoenix Hall across its pond');

    update_post_meta($att, '_wp_attachment_image_alt', 'Written by hand');
    [$status, $data] = sec_call('POST', "/posts/{$id}", ['media_alt' => [(string) $att => ['alt' => '', 'if' => 'Phoenix Hall across its pond']]]);
    check('a revert leaves an alt somebody changed since', $status === 200 && ($data['media_alt'][0]['written'] ?? null) === false && $lib() === 'Written by hand', "got {$status}: " . wp_json_encode($data));

    update_post_meta($att, '_wp_attachment_image_alt', 'Phoenix Hall across its pond');
    [$status] = sec_call('POST', "/posts/{$id}", ['media_alt' => [(string) $att => ['alt' => '', 'if' => 'Phoenix Hall across its pond']]]);
    check('and takes back its own', $status === 200 && $lib() === '');
    [$status, $data] = sec_call('POST', "/posts/{$id}", ['media_alt' => ['999999999' => ['alt' => 'x', 'if' => '']]]);
    check('an ID that is no attachment is skipped', $status === 200 && ($data['media_alt'] ?? null) === [], "got {$status}: " . wp_json_encode($data));
    wp_delete_attachment((int) $att, true);
};

// ---------------------------------------------------------------- 0.15: the editor box
$tests['0.15 editor box: key and address from SEO Engine\'s call, then asked for an editor only'] = static function (): void {
    global $token;
    $editor = \SEOEngine\Connector\Editor::class;
    delete_option($editor::OPT_KEY);
    delete_option($editor::OPT_APP);
    $r = new WP_REST_Request('GET', '/seo-engine/v1/site');
    $r->set_header('X-SEO-Engine-Token', $token);
    $r->set_header('X-SEO-Engine-App', 'http://127.0.0.1:9/');   // nothing listens there
    if (Auth::header_secret() !== '') {
        $r->set_header('x-seo-engine', Auth::header_secret());
    }
    rest_do_request($r);
    wp_set_current_user(0);
    check('the key is derived from the token', get_option($editor::OPT_KEY) === hash_hmac('sha256', 'seo-engine-editor', $token));
    check('the address is kept without its slash', get_option($editor::OPT_APP) === 'http://127.0.0.1:9');

    $id    = (int) (sec_create(['title' => 'SEC editor box test'])[1]['id'] ?? 0);
    $admin = (int) get_users(['role' => 'administrator', 'number' => 1])[0]->ID;
    $ask   = static function (int $user) use ($id): array {
        wp_set_current_user($user);
        $res = rest_do_request(new WP_REST_Request('GET', "/seo-engine/v1/editor/waiting/{$id}"));
        wp_set_current_user(0);
        return [$res->get_status(), $res->get_data()];
    };
    [$status] = $ask(0);
    check('a visitor may not ask', in_array($status, [401, 403], true), "got {$status}");
    [$status, $data] = $ask($admin);
    check('an editor is told SEO Engine could not be reached', $status === 502 && ($data['code'] ?? '') === 'sec_editor_unreachable', "got {$status}: " . wp_json_encode($data));
    $editor::forget();
    [$status] = $ask($admin);
    check('without a key it says SEO Engine has not called yet', $status === 409, "got {$status}");
    delete_option($editor::OPT_APP);
};

// ---------------------------------------------------------------- 0.21: Super Page Cache
// A change to a published post clears that post's own address in Super Page Cache, never the whole site (its action
// purges everything when handed an empty list); a draft is not cached, so nothing is sent for it.
$tests['0.21 super page cache: a published post purges its own address only'] = static function (): void {
    $sent = [];
    $catch = static function ($urls) use (&$sent): void { $sent[] = $urls; };
    add_action('swcfpc_purge_cache', $catch, 1);
    [, $data] = sec_create(['title' => 'SEC test: cache purge', 'slug' => 'sec-test-cache-purge']);
    $id = (int) ($data['id'] ?? 0);
    sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: cache purge, draft']);
    check('a draft sends nothing to Super Page Cache', $sent === [], wp_json_encode($sent));
    wp_update_post(['ID' => $id, 'post_status' => 'publish']);
    $sent = [];
    [$code] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: cache purge, published']);
    clean_post_cache($id);
    check('a published post sends exactly its own address', $code === 200 && $sent === [[get_permalink($id)]], "HTTP {$code}: " . wp_json_encode($sent));
    remove_action('swcfpc_purge_cache', $catch, 1);
};

$tests['0.22 settings screen: the last call from SEO Engine is kept, written at most every 10 minutes, and cleared with the token'] = static function (): void {
    global $token;
    delete_option(Auth::OPT_LAST_SEEN);
    sec_call('GET', '/site');
    $first = (int) get_option(Auth::OPT_LAST_SEEN, 0);
    check('a call with the token records the time', abs($first - time()) < 5, (string) $first);
    $earlier = time() - 60;
    update_option(Auth::OPT_LAST_SEEN, $earlier, false);
    sec_call('GET', '/site');
    check('a call within 10 minutes writes nothing', (int) get_option(Auth::OPT_LAST_SEEN) === $earlier, (string) get_option(Auth::OPT_LAST_SEEN));
    $token = Auth::generate_token(Auth::service_user_id());   // the rest of the run uses the new token
    check('a rotated token starts with no last call', (int) get_option(Auth::OPT_LAST_SEEN, 0) === 0);
};

$tests['0.23 gallery images: the generated images of SEO Engine come in with no setting, and a new post reports where they were filed'] = static function (): void {
    $before = get_option(Editor::OPT_APP);
    $own    = 'https://seo-engine.sec-test.invalid';
    try {
        delete_option(Editor::OPT_APP);
        check('before SEO Engine has called, a gallery image of the hosted app is allowed', Media::allowed(Editor::HOSTED . '/media/gen/AbCdEfGhIjKlMnOp/garden-bed.webp'));
        update_option(Editor::OPT_APP, $own, false);   // what SEO Engine's own calls leave behind (0.15.0)
        check('a gallery image of the SEO Engine that calls this site is allowed', Media::allowed($own . '/media/gen/AbCdEfGhIjKlMnOp/garden-bed.webp'));
        check('another path on that host is not', !Media::allowed($own . '/api/connector/download'));
        check('plain http is not', !Media::allowed('http://seo-engine.sec-test.invalid/media/gen/AbCdEfGhIjKlMnOp/a.webp'));
        check('another host with the same path is not', !Media::allowed('https://evil.example/media/gen/AbCdEfGhIjKlMnOp/a.webp'));
        check('nor is the host updates come from', !Media::allowed('https://' . Updates::HOST . '/media/gen/AbCdEfGhIjKlMnOp/a.webp'));
        $fake = static function ($pre, array $args, string $url) {
            if (wp_parse_url($url, PHP_URL_HOST) !== 'seo-engine.sec-test.invalid' || empty($args['filename'])) {
                return $pre;
            }
            $im = imagecreatetruecolor(1600, 900);
            imagefill($im, 0, 0, imagecolorallocate($im, 90, 140, 80));
            imagejpeg($im, $args['filename'], 85);
            return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename']];
        };
        add_filter('pre_http_request', $fake, 10, 3);
        $url = $own . '/media/gen/SecTest' . wp_generate_password(10, false) . '/garden-bed.jpg';
        [$status, $data] = sec_create(['title' => 'SEC test: gallery image', 'content' => '<h2>Pick the spot</h2><p>Body.</p>',
                                       'images' => [['url' => $url, 'filename' => 'garden-bed.jpg', 'alt' => 'A raised bed', 'place' => 'featured']]]);
        remove_filter('pre_http_request', $fake, 10);
        $report = $data['images'] ?? [];
        check('the post was made with the gallery image', $status === 201 || $status === 200, "HTTP {$status}: " . wp_json_encode($data));
        check('the answer names the attachment it was filed as', count($report) === 1 && ($report[0]['url'] ?? '') === $url && (int) ($report[0]['attachment_id'] ?? 0) > 0, wp_json_encode($report));
        if (!empty($report[0]['attachment_id'])) {
            check('it is the post thumbnail', (int) get_post_thumbnail_id((int) $data['id']) === (int) $report[0]['attachment_id']);
            wp_delete_attachment((int) $report[0]['attachment_id'], true);
        }
    } finally {
        $before === false ? delete_option(Editor::OPT_APP) : update_option(Editor::OPT_APP, $before, false);
    }
};

$tests['0.26 updates: they come from the public GitHub repository, and View details opens a pop-up filled from there'] = static function (): void {
    $file   = plugin_basename(SEC_FILE);
    $header = get_plugin_data(SEC_FILE, false, false);
    check('the Update URI names the repository', $header['UpdateURI'] === Updates::REPO, $header['UpdateURI']);
    check('WordPress asks on the filter named after its host', wp_parse_url(Updates::REPO, PHP_URL_HOST) === Updates::HOST && has_filter('update_plugins_' . Updates::HOST) !== false);

    [$major, $minor] = explode('.', get_bloginfo('version'));
    $release = ['name' => 'SEO Engine Connector', 'version' => '9.9.9', 'package' => Updates::REPO . '/releases/download/v9.9.9/seo-engine-connector.zip',
                'tested' => "{$major}.{$minor}", 'author' => 'SEO Engine', 'author_url' => 'https://seoexpert.id/',
                'icons' => ['1x' => 'https://example.com/icon.png', 'svg' => 'javascript:alert(1)'], 'banners' => ['low' => 'https://example.com/b.png'],
                'sections' => ['description' => '<p>Hi</p><script>x()</script>', 'changelog' => '<h4>9.9.9</h4>']];
    $asked = [];
    $fake  = static function ($pre, array $args, string $url) use (&$release, &$asked) {
        $asked[] = ['url' => $url, 'agent' => (string) ($args['user-agent'] ?? '')];
        return ['headers' => [], 'body' => wp_json_encode($release), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    };
    add_filter('pre_http_request', $fake, 10, 3);
    $offer = apply_filters('update_plugins_' . Updates::HOST, false, $header, $file, []);
    $box   = apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => Updates::SLUG]);
    $calls = count($asked);
    $other = apply_filters('update_plugins_' . Updates::HOST, false, ['UpdateURI' => 'https://github.com/someone/else'], 'else/else.php', []);
    $popup = Updates::info(false, 'plugin_information', (object) ['slug' => 'akismet']);
    check('another plugin on GitHub, and a pop-up of another plugin, are left alone and ask nothing', $other === false && $popup === false && count($asked) === $calls);
    $release['tested'] = '5.0';
    $old = Updates::check(false, $header, $file);
    unset($release['package']);
    $half = Updates::check(false, $header, $file);
    remove_filter('pre_http_request', $fake, 10);

    check('both ask the newest release for update.json', array_unique(array_column($asked, 'url')) === [Updates::REPO . '/releases/latest/download/update.json'], wp_json_encode($asked));
    check('without telling GitHub which site asks', !str_contains(implode(' ', array_column($asked, 'agent')), (string) wp_parse_url(home_url(), PHP_URL_HOST)) && str_contains($asked[0]['agent'], SEC_VERSION), wp_json_encode($asked[0]));
    check('the update names the slug, the version and the ZIP of the release', ($offer['slug'] ?? '') === Updates::SLUG && $offer['version'] === '9.9.9' && $offer['package'] === Updates::REPO . '/releases/download/v9.9.9/seo-engine-connector.zip', wp_json_encode($offer));
    check('tested with 7.1 covers 7.1.4, as WordPress.org reads it', $offer['tested'] === get_bloginfo('version'), $offer['tested']);
    check('and claims nothing for another WordPress', ($old['tested'] ?? '') === '5.0', wp_json_encode($old));
    check('icons and banners pass through, a non-http one is dropped', !empty($offer['icons']['1x']) && empty($offer['icons']['svg']) && !empty($offer['banners']['low']), wp_json_encode($offer));
    check('an answer without a ZIP offers nothing', $half === false, wp_json_encode($half));
    check('View details gets the plugin\'s own description', is_object($box) && $box->version === '9.9.9' && str_contains($box->author, 'seoexpert.id') && !empty($box->banners['low']), wp_json_encode($box));
    check('the pop-up keeps safe HTML only', is_object($box) && str_contains($box->sections['description'], '<p>Hi</p>') && !str_contains($box->sections['description'], '<script'), wp_json_encode($box->sections ?? []));

    foreach (['GitHub is down' => new WP_Error('http_request_failed', 'down'),
              'GitHub answers an error' => ['headers' => [], 'body' => 'Not Found', 'response' => ['code' => 404, 'message' => ''], 'cookies' => [], 'filename' => null],
              'the answer is not a description' => ['headers' => [], 'body' => '<html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]] as $case => $answer) {
        $down = static fn() => $answer;
        add_filter('pre_http_request', $down, 10, 3);
        $offer = Updates::check(false, $header, $file);
        $err   = Updates::info(false, 'plugin_information', (object) ['slug' => Updates::SLUG]);
        remove_filter('pre_http_request', $down, 10);
        check("{$case}: no offer, and an error in the pop-up, never a WordPress.org look-up", $offer === false && is_wp_error($err), wp_json_encode($offer));
    }
};

$tests['0.24.1 content hash: a field rendered differently on every read no longer makes every write stale'] = static function (): void {
    [, $data] = sec_create(['title' => 'SEC test: volatile field', 'fields' => ['post_lead' => '[sec_token]']]);
    $id = (int) ($data['id'] ?? 0);
    // a shortcode that renders with a fresh token, as a form plugin's anti-spam field does
    add_shortcode('sec_token', static fn() => '<input type="hidden" value="' . wp_generate_password(12, false) . '">');
    $render = static fn($v) => is_string($v) ? do_shortcode($v) : $v;
    add_filter('acf/format_value/name=post_lead', $render, 20);
    $fresh = static fn() => acf_get_store('values')->reset();   // a new request on a real site; one PHP run here
    $post = get_post($id);
    $fresh();
    $one = \SEOEngine\Connector\Posts::export($post);
    $fresh();
    $two = \SEOEngine\Connector\Posts::export($post);
    check('the export still shows the field rendered', str_contains((string) ($one['fields']['post_lead']['value'] ?? ''), '<input'), wp_json_encode($one['fields']['post_lead'] ?? null));
    check('two reads give the same hash', $one['content_hash'] === $two['content_hash']);
    $fresh();
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: volatile field, renamed', 'expected_hash' => $one['content_hash']]);
    check('a write with that hash goes through', $code === 200, "HTTP {$code}: " . wp_json_encode($res));
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: stale', 'expected_hash' => $one['content_hash']]);
    check('a post changed since the hash was read is still refused', $code === 409 && ($res['code'] ?? '') === 'sec_stale', "HTTP {$code}: " . wp_json_encode($res));
    $fresh();
    $now = \SEOEngine\Connector\Posts::export(get_post($id));
    update_post_meta($id, 'post_lead', 'Edited in WordPress');
    $fresh();
    $before = \SEOEngine\Connector\Posts::export(get_post($id));
    check('a field edited in WordPress changes the hash', $before['content_hash'] !== $now['content_hash']);
    remove_filter('acf/format_value/name=post_lead', $render, 20);
    remove_shortcode('sec_token');
    // the old hash holds rendered values, so it is only ever stable on a post without such a field
    $fresh();
    $plain = \SEOEngine\Connector\Posts::export(get_post($id));
    $fresh();
    [$code] = sec_call('POST', "/posts/{$id}", ['title' => 'SEC test: volatile field, again', 'expected_hash' => $plain['legacy_hash']]);
    check('a hash made the old way (before 0.24.1) is still accepted', $code === 200, "HTTP {$code}");
};

// ---------------------------------------------------------------- the sharing picture follows a swapped featured image
// A live site, 26 December 2026: three changes set new featured images, and Yoast's og:image stayed on the old ones. Yoast rebuilds its stored copy when a post is saved, not when only the thumbnail changes afterwards.
$tests['0.24.4 the sharing picture follows a swapped featured image'] = static function (): void {
    $a = sec_library_image('sec-test-share-old.jpg', 'Old');
    $b = sec_library_image('sec-test-share-new.jpg', 'New');
    $shared = static function (int $id): string {   // Yoast's stored copy, which its og:image comes from
        $row = YoastSEO()->classes->get(\Yoast\WP\SEO\Repositories\Indexable_Repository::class)->find_by_id_and_type($id, 'post', false);
        return wp_basename((string) ($row->open_graph_image ?? ''));
    };
    try {
        [, $data] = sec_create(['title' => 'SEC test: sharing picture', 'images' => [['id' => $a, 'alt' => '', 'place' => 'featured']]]);
        $id = (int) ($data['id'] ?? 0);
        wp_update_post(['ID' => $id, 'post_status' => 'publish']);   // the owner publishes it: Yoast stores the old picture
        check('Yoast shares the first featured image', str_contains($shared($id), 'share-old'), $shared($id));

        [$code] = sec_call('POST', "/posts/{$id}", ['content' => '<p>New body.</p>', 'images' => [['id' => $b, 'alt' => '', 'place' => 'featured']]]);
        check('after a card with a new featured image, Yoast shares that one', $code === 200 && str_contains($shared($id), 'share-new'), "HTTP {$code}: " . $shared($id));

        [$code] = sec_call('POST', "/posts/{$id}", ['featured_image' => ['id' => $a]]);
        check('putting the old one back (undo) shares the old one again', $code === 200 && str_contains($shared($id), 'share-old'), "HTTP {$code}: " . $shared($id));
    } finally {
        wp_delete_attachment($a, true);
        wp_delete_attachment($b, true);
    }
};

// ---------------------------------------------------------------- 0.25.1: a cached copy older than the database
// A live site, 27 December 2026: Redis kept handing out two posts as they were before a
// change, for minutes after WordPress had stored it. Reads reported the old text, and the write guard compared with it.
$tests['0.25.1 a stale object cache: reads and writes go by the database'] = static function (): void {
    global $wpdb;
    $purged = [];
    $catch = static function ($urls) use (&$purged): void { $purged[] = $urls; };
    add_action('swcfpc_purge_cache', $catch, 1);
    [, $data] = sec_create(['title' => 'SEC test: stale cache', 'slug' => 'sec-test-stale-cache', 'content' => '<p>Old text.</p>', 'seo' => ['title' => 'Old SEO title']]);
    $id = (int) ($data['id'] ?? 0);
    wp_update_post(['ID' => $id, 'post_status' => 'publish']);
    $url = get_permalink($id);
    // the database moves on while the cache keeps its copy, which is what a lost or outrun cache delete leaves behind
    $behind = static function (string $text) use ($id, $wpdb): void {
        get_post($id);
        $wpdb->update($wpdb->posts, ['post_content' => $text], ['ID' => $id]);
        check('  (set up: the cache holds an older copy)', get_post($id)->post_content !== $text);
    };
    $raw = static fn(array $d): string => (string) ($d['content']['raw'] ?? '');

    [, $was] = sec_call('GET', "/posts/{$id}");
    $purged = [];
    sec_call('GET', "/posts/{$id}");
    sec_call('GET', "/posts?type=post&status=publish&include={$id}");
    check('a read of a post whose cache is right clears nothing', $purged === [], wp_json_encode($purged));

    $behind('<p>Text two.</p>');
    [, $res] = sec_call('GET', "/posts/{$id}");
    check('one post: the text in the database', $raw($res) === '<p>Text two.</p>', $raw($res));
    check('and visitors get it too: the page is cleared from the page cache', $purged === [[$url]], wp_json_encode($purged));

    $behind('<p>Text three.</p>');
    [, $res] = sec_call('GET', "/posts?type=post&status=publish&include={$id}");
    check('the list a sync reads: the text in the database', $raw($res[0] ?? []) === '<p>Text three.</p>', $raw($res[0] ?? []));

    [, $was] = sec_call('GET', "/posts/{$id}");
    $behind('<p>Somebody wrote this in WordPress.</p>');
    [$code, $res] = sec_call('POST', "/posts/{$id}", ['content' => '<p>Text three, changed.</p>', 'expected_hash' => $was['content_hash']]);
    $kept = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id));
    check('a change based on the older text is refused, and the newer text stays', $code === 409 && $kept === '<p>Somebody wrote this in WordPress.</p>', "HTTP {$code}: {$kept}");

    get_post_meta($id);
    $wpdb->update($wpdb->postmeta, ['meta_value' => 'New SEO title'], ['post_id' => $id, 'meta_key' => '_yoast_wpseo_title']);
    [, $res] = sec_call('GET', "/posts/{$id}");
    check('the SEO title in the database, not the cached one', ($res['seo']['raw']['title'] ?? '') === 'New SEO title', wp_json_encode($res['seo'] ?? null));
    remove_action('swcfpc_purge_cache', $catch, 1);
};

foreach ($tests as $name => $fn) {
    if ($only !== '' && stripos($name, $only) === false) {
        continue;
    }
    echo $name . "\n";
    try {
        $fn();
    } catch (Throwable $e) {
        check('no exception', false, $e->getMessage());
    }
}

foreach ($made as $id) {
    wp_delete_post($id, true);
}
Auth::revoke_token();
echo "\n{$pass} passed, {$fail} failed, " . count($made) . " test post(s) deleted\n";
exit($fail ? 1 : 0);
