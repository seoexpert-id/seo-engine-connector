=== SEO Engine Connector ===
Tags: seo, structured data, custom fields, search console
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.27.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects a WordPress site to SEO Engine.

== Description ==

SEO Engine Connector lets the SEO Engine platform read what a site is made of and, after approval, write changes back. It reports post types, taxonomies, custom field groups (ACF Pro, ACF or Secure Custom Fields), the active SEO plugin, structured-data emitters and llms.txt, and exports posts with every custom field as typed JSON.

Nothing leaves the site on its own: SEO Engine calls the connector, authenticated with a site token issued on the settings screen, and optionally an x-seo-engine header secret you also whitelist in Cloudflare. The one call the other way is the editor box: when someone who can edit a post opens it, the connector asks SEO Engine which changes are waiting for that post. It sends only the post's ID, the site's address and a key derived from the site token.

Updates come from the plugin's public repository, https://github.com/seoexpert-id/seo-engine-connector, not WordPress.org. WordPress's own update check asks GitHub for the newest release and sends only the version of this plugin. When you install an update, WordPress downloads the ZIP of that release from GitHub like any plugin download, which names the WordPress version and the site's address. A new version shows up on the Plugins screen like any other update, and installs only when you click Update or turn on auto-updates for this plugin.

== Installation ==

1. Upload the plugin folder to wp-content/plugins and activate it.
2. Go to Settings → SEO Engine and generate a site token.
3. Paste the token into SEO Engine when adding the site.

== Changelog ==

= 0.27.0 =
* A picture from SEO Engine can now go after the first paragraph of its section instead of right under the heading, when the draft or change asks for it. Pictures without that setting go where they always did.

= 0.26.0 =
* Updates now come straight from the plugin's public repository on GitHub, https://github.com/seoexpert-id/seo-engine-connector, where anyone can read the code and compare it with the ZIP a site installs. Before, SEO Engine's own server handed them out. The settings screen links to the code.
* The update check no longer sends the site's address.
* Images made in your SEO Engine gallery are accepted from the SEO Engine that calls this site with its token.

= 0.25.1 =
* On sites with an object cache such as Redis, WordPress could keep handing out a post as it was before a change. SEO Engine then read the old text, and a change based on it could replace newer text. The plugin now checks each post against the database whenever SEO Engine reads or changes it, and clears the old copy and that page's cache.

= 0.25.0 =
* SEO Engine can now check which of the pictures it brought in are still in your Media Library. It only reads: nothing changes on your site.

= 0.24.4 =
* A change from SEO Engine that replaces a post's featured image now also updates the picture Yoast SEO shares on social networks and in chat apps. Before, shared links kept the old picture until the post was saved again in WordPress.

= 0.24.3 =
* The Copy button for a new site token shows a straight copy icon, level with its label. On WordPress 7.1 the old icon sat below the label and was drawn on a slant.

= 0.24.2 =
* A redirect added in SEO Engine now wins over WordPress's own guess for a missing page. When another page had the same slug (for example two products' docs with a Getting Started page each), WordPress sent visitors to that page before the plugin's redirect could run. WordPress still guesses for every missing address that has no redirect.

= 0.24.1 =
* A page with a contact form in a custom field (a form shortcode the theme renders) can be changed again. The form renders with a fresh anti-spam token on every read, so the page looked edited every time and each change was refused as "changed in WordPress since it was last synced". The check now compares what is stored, not what is rendered.

= 0.24.0 =
* The Plugins and Updates screens show the SEO Engine icon beside the plugin, and "View details" opens a full pop-up with a banner, the description, installation steps and the changelog.
* WordPress now reads which version the plugin was tested with, instead of calling it untested.

= 0.23.0 =
* Images made in your SEO Engine gallery come into the Media Library when you send a draft or apply a change, with no setting on the site: the plugin trusts the same SEO Engine it takes its updates from, for its generated images only.
* Sending a new post now reports where each of its images was filed, so SEO Engine reuses an image already in this site's library instead of uploading it again.

= 0.22.0 =
* A new look for Settings, SEO Engine, with a branded header and four tabs. Connection shows the site token, when SEO Engine last called and the REST endpoint. Security holds the Cloudflare header secret. Changes lists what SEO Engine wrote. What SEO Engine sees sums up the discovery report above its JSON. A new token has a Copy button.
* The box in the post editor shows how many changes are waiting, each in its own row.
* The plugin's author and links are now SEO Engine and seoexpert.id.
* Uninstalling also removes the token lifetime, the change log, the IndexNow key and the time of SEO Engine's last call.

= 0.21.0 =
* Super Page Cache (WP Cloudflare Page Cache) is cleared for a post as soon as SEO Engine changes it, so visitors and Cloudflare see the new title, text or fields at once instead of the cached page. Only that post's own address is cleared, and only for a published post.

= 0.20.0 =
* Outside image hosts are opt-in. The sec_image_hosts filter now starts empty, so with no host added the plugin downloads no outside images and SEO Engine uses Media Library images only. Two new filters let a site tune the rest: sec_image_reach_path (the path the image host check probes, default /seo-engine-reach.jpg) and sec_image_gone_hint (the hint added to the "could not download" error).

= 0.19.0 =
* The 404 log writes less. Requests for other software's endpoints (/graphql, /actuator, /phpmyadmin and the like) and requests that name themselves as their referrer, a scanner's habit, are left out before anything is written. The log now runs after WordPress sends /admin, /dashboard and /login on to the login screen, so those no longer count as 404s. The table holds 5,000 rows at most; rows only bots asked for go first.

= 0.18.0 =
* Updates come from SEO Engine: new versions appear on the Plugins screen with a one-click Update, and auto-updates can be turned on there. This is the last version to install by hand.

= 0.17.0 =
* Addresses that answer 404 are counted: per path, visits by people and by bots apart, when it was first and last asked for, and the last page that linked to it. No IP addresses and no query strings are kept, probes for files the site never had (wp-login.php, .env, images, scripts) are left out, and a row not seen for 90 days is dropped. SEO Engine reads the log on each sync. Turn it off with add_filter('sec_log_404', '__return_false').
* SEO Engine can add and take away redirects for those addresses. A redirect is served only to a request that would otherwise answer 404, after WordPress's own old-slug and canonical redirects, so it never hides a live page; one to another site, to itself or to an address that is itself redirected is refused. Uninstalling the plugin removes the log and the redirects.

= 0.16.0 =
* A change can fill an image's alt text in the Media Library as well as in the post: media_alt names each attachment with the alt to write and the alt the library must still hold for it to be written. SEO Engine asks for an empty one when its alt text card is applied, and for its own when the card is reverted, so an alt somebody wrote in WordPress is never overwritten. Each answer says which were written.

= 0.15.0 =
* A box in the post editor lists the changes waiting in SEO Engine for that post, each linking to its card, and the block editor says so at the top as well. Editing a field here while a change to it is waiting outdates that change, and before, nobody editing the page could see it was there.
* Nothing to set up: SEO Engine's next call after the update teaches the connector its address and a read-only key derived from the site token. The token itself is still never stored, revoking it removes the key, and the box writes nothing to the post.

= 0.14.0 =
* A custom field can be written when its group is made for the post's type but does not match the post yet, because the group also asks for a page template or a category the post does not have. Before, such a field was refused as unknown, so a field whose saving gives the post its template could never be written. A field of another post type's group, or a name no group has, is still refused.
* A repeater is replaced whole. A sub-field a row leaves out is written as the field's default, or empty; before, it kept the value of the row that sat at that position, so a new list could inherit the old list's values.

= 0.13.1 =
* Backslashes are kept wherever a value is stored outside the post body: the SEO title, meta description and focus keyphrase, custom fields, the Key Takeaways box, and an image's alt text, caption and title. Before, WordPress took them off on the way in, so \d+ was stored as d+ and C:\Users as C:Users. The body and the post title were never affected.

= 0.13.0 =
* An image can be given as { url, filename, alt, caption, title, crop } wherever a custom field holds one: an item of a gallery, an image sub-field of a repeater row or a group, as well as an image field. Each is fetched from an allowed host and its ID written in its place, in order; attachment IDs and image objects can be mixed. A field with an image that cannot be brought in is left as it was and reported, and the rest of the write goes on.
* An image or gallery field set to return URLs reports each image with its attachment ID.

= 0.12.0 =
* A section image can go under an H3 or an H4 as well as an H2: its anchor is matched against the body's H2, H3 and H4 headings, and the image goes after the first one that reads the same.
* An image sent for the Media Library only (place library) is uploaded with its name, alt text and caption and placed nowhere in the body.

= 0.11.0 =
* Images already in the Media Library can go with a change or a new draft: { id, alt, caption, place, anchor } sets the featured image or goes after its H2, with the same full-size, linked markup as a fetched image. The attachment's own alt text and caption are left alone.
* The media search also matches alt text and file names, every word must match, and it takes page and include (IDs). Each result gives its caption, file name, size and the post it is attached to.

= 0.10.0 =
* Image-type custom fields can be filled from a URL (field_images on create and update): the image is fetched from an allowed host, centre-cut and scaled to an optional crop size (never enlarged), stored under its given name with alt text, caption and title, attached to the post, and its ID written to the field. A resend reuses it. One that fails leaves its field empty and is reported; the rest of the write goes on.
* The site report gives an image field's instructions and minimum size, and every field's choices as text, so long numeric choice IDs keep all their digits.

= 0.9.3 =
* Section images go in at Full Size and link to the media file, as the editor writes them with Size "Full Size" and Link To "Media File": sizeSlug full and linkDestination media in a block body, size-full inside an <a href> to the full-size file in a classic one.

= 0.9.2 =
* The image host check sends a small GET for a missing image, the only request the image host's firewall exception admits: a 404 means reachable, a 403 means blocked. (0.9.1 probed with HEAD, which that exception refuses from any server outside the allowlist; it was never released.)
* Reuse by source URL compares the URL in the same form it was stored in, so ?v=<hash> URLs match reliably.

= 0.9.0 =
* Images arrive with an approved change or a sent draft: each is fetched from an allowed host (filter sec_image_hosts), stored under the name it was given with its alt text and caption, and either set as the featured image or placed straight after the H2 it belongs to, as a core/image block in a block body and as classic markup otherwise.
* Every download happens before the post is touched, and a change that fails takes back the attachments it made. The source URL is kept on each attachment, so a repeated change reuses it instead of duplicating it.
* A featured image given by URL keeps its decoded file name instead of the percent-encoded one.
* The site report says whether this server can reach each image host.

= 0.8.0 =
* Custom fields are written by field key, resolved through the groups that match the post, so repeater rows, groups and camelCase names land where SCF and ACF read them, on new posts too. An unknown field name is refused before anything is written.
* A new post gets its terms before its fields, so a group shown only for a category resolves, and it is deleted again if any step of the send fails.
* The Key Takeaways box of the wpnm plugin is read into every post export and can be written, and [summary] in a new post becomes [summary id='<post id>'].
* Yoast focus keyphrase (seo.focus_keyphrase).
* publish_mode dated_draft keeps a post a draft with its date filled in. A publish date in the past is refused instead of publishing at once.

= 0.7.1 =
* Field groups report where they are read from (database, Local JSON or PHP) and what the database copy says about "Show in REST API", so a stale acf-json file is visible from SEO Engine.

= 0.7.0 =
* Write log: every change the connector applies is recorded and readable at GET log. Site tokens can be given a lifetime.

= 0.6.0 =
* Drafts carry terms, a featured image and a publish date; GET terms and GET media list what a site has.

= 0.5.0 =
* Writes send the content hash they were based on; a post edited in the meantime answers 409 instead of being overwritten.

= 0.4.0 =
* Hosts the site's IndexNow key at /<key>.txt (set and cleared through POST/DELETE site/indexnow) so SEO Engine can submit changed URLs.

= 0.3.0 =
* POST posts: create a new draft (title, content, excerpt, slug, SEO title/description, custom fields, terms, author). Always saved as a draft; publishing stays inside WordPress.

= 0.2.0 =
* POST posts/{id}: apply approved changes to title, content, excerpt, SEO title/description (Yoast, Rank Math, SEOPress, Slim SEO, AIOSEO) and custom fields. Post status is never changed; content edits keep a revision; common page caches are purged.

= 0.1.1 =
* Content export limited to public post types; drafts get proper UTC timestamps.
* Paginated collection endpoint with ids, summary and full modes and modified_after.

= 0.1.0 =
* Site discovery and single-post export with typed custom fields.
