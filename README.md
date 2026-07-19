# Colophon

Lightweight, no-nonsense SEO for WordPress. Per-page meta, clean head output,
an XML sitemap, and real schema.org markup - built to replace Yoast/Rank Math
without the bloat, the upsells, or the telemetry.

Built and maintained by [Erf Studio](https://erf.studio). Internal plugin
slug is `erf-seo`; the product name is Colophon.

## Why this exists

Essential SEO only. No readability scoring, no keyword-density analysis, no
"upgrade to Pro" nags. Plain WordPress APIs throughout, so it stays fast and
stays maintainable. The one exception to "no external calls" is the optional
self-hosted update checker - see below.

## What it does

- **Per-page meta** - title, description, social image, noindex/nofollow,
  canonical override - one clean meta box, no clutter.
- **Head output** - title, meta description, canonical, Open Graph, and
  Twitter Card tags, deduplicated against WordPress core's own defaults.
- **XML sitemap**, generated natively.
- **JSON-LD schema.org markup** - Organization, WebSite, and Article/WebPage
  graphs, cross-linked by `@id` the way search engines actually want it, plus
  breadcrumb, local business, video, and person nodes where relevant.
- **Redirect manager** with a 404 log.
- **Bulk SEO editor** - see and edit every page's title/description without
  opening each one.
- **Auto-generated Open Graph card images.**
- **IndexNow support** for instant search-engine notification.
- **One-time Yoast importer**, so migrating off Yoast doesn't lose your
  existing meta.
- **Privacy-friendly view counter** - no cookies, no IP storage, excludes
  logged-in editors from the count.
- **Internal link suggestions** - deterministic string matching against your
  own published pages, not an AI call.

## Install

Copy the `erf-seo` folder into `wp-content/plugins/`, activate.

## Deferring to a richer, site-specific SEO system

If your own theme or plugin already generates better, more specific SEO
output (real curated descriptions, content-aware schema, etc.), tell
Colophon to stand down entirely rather than fight it:

```php
add_filter( 'erf_seo_theme_defer', '__return_true' );
```

## Self-hosted updates

As shipped, this copy checks `updates.erf.studio` (the author's own manifest)
roughly every 6 hours and **auto-updates itself in the background** when a
new version is published there. Be aware of what that means before you
deploy this: your site will pull and apply whatever the author publishes to
that URL, unattended.

Three ways to change that:
- **Opt out of auto-update only**: add
  `define( 'ERF_UPDATER_NO_AUTO', true );` to `wp-config.php`.
- **Point it at your own manifest instead**: edit the `manifest` URL at the
  bottom of `includes/updater.php` (same shape - see that file's docblock).
- **Remove it entirely**: delete `includes/updater.php` and its `require`
  line in `erf-seo.php`. Everything else is unaffected.

## Philosophy

No scores, no verdicts, no bloat. If a feature request starts to feel like
Yoast Premium, it doesn't belong here.

## License

MIT - see `LICENSE`. The only real condition: keep the copyright notice
(credit to [Erf Studio](https://erf.studio)) in any copy or fork.
