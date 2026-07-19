# Security policy

## Supported versions

Only the latest release is supported. This is a small project maintained by one
studio, so there are no long-term support branches and no backported fixes. If
you are running an older copy, update before reporting.

| Version | Supported |
|---|---|
| latest release | yes |
| anything older | no, please update first |

## Reporting a vulnerability

**Please do not open a public issue for a security problem.**

Use GitHub's private vulnerability reporting, which is enabled on this
repository: go to the **Security** tab and choose **Report a vulnerability**.
That keeps the report private between you and the maintainer until a fix ships.

If you would rather use email, write to **info@erf.studio** with "Colophon
security" in the subject.

Useful things to include, as far as you have them: the plugin version, the
WordPress and PHP versions, which part is involved (head output, schema,
sitemap, redirects, bulk editor, IndexNow, OG image), and the smallest set of
steps that reproduces the behaviour.

Colophon writes to the page `<head>`, generates a sitemap, and stores redirects,
so the things most worth looking at are output escaping, the redirect manager,
and anything reachable by an unauthenticated visitor.

## What to expect

- An acknowledgement within a few days. This is not a 24/7 operation, and it is
  better to say that plainly than to promise a response time nobody is on call
  to meet.
- Credit in the release notes if you want it, or none if you prefer.

## Things that are working as intended, not vulnerabilities

- **The plugin makes an outbound request.** By default it checks
  `updates.erf.studio` for updates and can auto-apply them. This is documented
  in the README, and there are three ways to turn it off or repoint it.
- **IndexNow pings a search engine endpoint** when enabled. That is the entire
  point of the feature, and it is off unless you turn it on.
- **Colophon stands down when another SEO system owns the head.** If a theme or
  plugin already emits titles and meta, Colophon defers rather than emitting a
  second set. Missing output in that situation is the designed behaviour, not a
  bug.
- **The internal slug is `erf-seo`.** The product name is Colophon; the folder
  and function prefix were left alone deliberately. Cosmetic, not a flaw.
