# SEO Engine Connector

[SEO Expert](https://seoexpert.id/) makes SEO Engine, a dashboard that turns a site's search data into changes you approve before they go live. This is its WordPress plugin. It tells SEO Engine what the site is made of, and it writes back the changes you approved.

![SEO Engine Connector: search data in, approved changes out](.wordpress-org/banner-1544x500.png)

Requires WordPress 6.4 and PHP 8.1, or newer. Licensed under GPL-2.0-or-later.

## What It Does

- **Reads the site.** Post types, taxonomies, custom fields (Advanced Custom Fields or Secure Custom Fields), the active SEO plugin, structured data and the posts themselves.
- **Writes approved changes.** Titles, meta descriptions, body text, custom fields, images, links and redirects. A change to an existing page starts as a card in [the review queue](https://seoexpert.id/docs/reviewing-changes/the-review-queue/), and nothing is written until somebody applies it there.
- **Leaves publishing to you.** A change never publishes, unpublishes or deletes a page. A new post arrives as a draft, or scheduled for a date you picked.
- **Keeps a record on your side.** Settings → SEO Engine → Changes lists the last 300 writes, with the time and the fields each one touched.
- **Counts missing pages.** Addresses that answer 404 are counted per path, without IP addresses or query strings, so you can redirect the ones people still ask for.

## What Leaves Your Site

SEO Engine calls the plugin, not the other way around, and every call needs the token you generated. The site stores a hash of that token, never the token itself.

The plugin makes these requests of its own:

- **The box in the post editor** asks SEO Engine which changes are waiting for that post. It sends the post's ID, the site's address and a key derived from the token.
- **Images in a change or a draft** are downloaded into the Media Library, from your SEO Engine, from a host you allowed, or from an address you pasted into the draft. A host you allowed is also asked whether it answers.
- **The update check** asks this repository for the newest release and sends the plugin's version.

## Install

You need an SEO Engine workspace to use it.

1. Download `seo-engine-connector.zip` from the [latest release](https://github.com/seoexpert-id/seo-engine-connector/releases/latest).
2. In WordPress, open Plugins → Add New Plugin → Upload Plugin, then activate it.
3. Open Settings → SEO Engine and generate a site token.
4. Paste the token into SEO Engine.

The guide to [connecting a WordPress site](https://seoexpert.id/docs/connecting-sites/connect-a-wordpress-site/) shows every step with screenshots, including what to do when a firewall blocks the connection.

Ghost, Shopify, Webflow and Wix sites [connect without this plugin](https://seoexpert.id/docs/connecting-sites/). For anything else there is a [connector API](https://seoexpert.id/docs/connecting-sites/connector-api/) you can build against.

## Updates

New versions come from the releases in this repository, through WordPress's own update screen. A site installs one when you click Update, or on its own if you turned on auto-updates for this plugin.

A published release is locked: GitHub doesn't let anyone swap its files or move its tag afterward.

To check that a ZIP holds exactly the code you see here, build it yourself, with your version in place of X.Y.Z, and compare the two folders:

```
git clone https://github.com/seoexpert-id/seo-engine-connector
cd seo-engine-connector
git archive --prefix=seo-engine-connector/ -o mine.zip vX.Y.Z
```

## Tests

`tests/integration.php` runs the plugin through its real REST routes on a local copy of WordPress. It refuses any site that isn't on a local address.

```
php tests/integration.php /path/to/wordpress
```

## Security

Found a weakness? Please follow [SECURITY.md](SECURITY.md) and don't open a public issue.

## Changelog

Every version is in [readme.txt](readme.txt).
