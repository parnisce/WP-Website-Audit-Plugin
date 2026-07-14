=== Site Audit Report ===
Contributors: yourcompany
Tags: seo, audit, report, automatic
Requires at least: 5.8
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 5.0.0
License: GPLv2 or later

== Description ==

Fully automatic SEO & Site Audit Report for WordPress. Activate the plugin
and visit:

    https://yoursite.com/report-audit

A dark-header dashboard with a sticky section nav renders automatically,
built entirely from live scan data of every published WordPress Page and
Post. Max width 1260px, responsive down to mobile.

== Sections (in order, with anchor nav) ==

1. Summary — stat cards + color-coded highlight lines (good/warning/critical)
2. Launch Status — HTTPS, robots.txt, sitemap, indexing, broken links,
   duplicate titles/descriptions, compression — each Pass/Fail/Warning
3. All Pages — every scanned Page and Post, grouped (Core, Services,
   Location, Blog Posts, Legal, Other), with pass/warn icons on Title and
   Description length
4. Trackers — every known tracking/chat tool checked, Active or Not Installed
5. SEO Audit — meta titles & descriptions, plus detected link/mobile-UX and
   performance issues with recommended fixes
6. Schema — high-level structured-data coverage summary
7. Schema.org Structured Data Map — full per-page schema type breakdown
8. Gaps & Recommendations — grouped, prioritized issues with a mini stat
   summary, including duplicate-content checks across the whole site
9. Infrastructure — WordPress/theme version, HTTPS, robots.txt, sitemap,
   favicon

== How it stays automatic ==

Visiting /report-audit/ re-scans the site whenever the cached data is older
than 2 minutes, so it's always current just by being viewed. A short cache
window protects the server from being hammered via the public URL. A daily
background scan (WP-Cron) also keeps it fresh without visits.

Only Pages and Posts are scanned — no custom post types, no manual settings,
no scan button.

== Honest limitations ==

- Launch Status, SEO Audit's issue tables, and Gaps & Recommendations reflect
  what's true on the live site right now — not a historical changelog of past
  fixes, since a scanner can't know what a page used to look like.
- Recommendations are rule-based (pattern detection, grouping, duplicate
  detection) — not a live AI/LLM call. That would require the site owner's
  own Anthropic API key and incur per-scan cost.

== Changelog ==

= 5.6.0 =
* Key URLs rebuilt as a fixed, guaranteed 2-column layout: Production,
  Robots, GSC, Instagram (left) / Sitemap, GTM Container, Facebook, YouTube
  (right) — all 8 rows always shown, with "Not detected"/"Not found"/
  "Not installed" shown honestly instead of hiding the row when something
  isn't present.
* Improved spacing: aligned label column, more padding between rows, and
  clearer separation between label and value.

= 5.5.0 =
* "Launch Status" renamed to "Launch Checklist" and rebuilt as a simple
  one-line checklist (✓/⚠/✗ icon + sentence) instead of a 3-column table,
  matching the reference layout — now includes ~20 checks.
* New "Site Identity" section: automatically extracts Brand, Phone, Email,
  Address, Contact Person, and social links (Facebook/Instagram/YouTube/
  LinkedIn/Twitter/TikTok) from your site's own LocalBusiness/Organization
  and Person schema.org JSON-LD — only appears if that schema exists.
* Infrastructure rebuilt as a two-card "Stack" + "Configuration Notes"
  layout plus a dark "Key URLs" bar at the bottom (Production, Robots,
  Sitemap, Audit Report, Search Console, GTM container if detected, and any
  social links found via Site Identity).
* Added detection for caching plugin (WP Rocket, LiteSpeed Cache, W3 Total
  Cache, etc.), CDN (Cloudflare/Fastly via response headers), and form
  plugin (Contact Form 7, WPForms, Gravity Forms, GoHighLevel embeds, etc.)
  — all now shown in the Infrastructure Stack card.

= 5.4.0 =
* Schema.org Structured Data Map: global entity cards now use a fixed
  3-column grid (2 columns on tablet, 1 on mobile) matching the reference
  layout, with a colored "GLOBAL — SITE-WIDE (EVERY PAGE)" label bar with
  icon, card subtitles derived from secondary @type values or name/url, and
  refined card styling (rounded corners, subtle shadow, bold title + italic
  subtitle + bullet list).

= 5.3.0 =
* Schema.org Structured Data Map: per-page card grid now shows Pages only —
  Posts are excluded (global entity cards still apply site-wide).
* Infrastructure redesigned as a card grid (was a plain key-value table):
  Production URL, Audit Report URL, Platform, Active Theme, Web Server
  (detected from response headers), Fonts (detected Google Fonts usage),
  Favicon, XML Sitemap (with URL count), robots.txt, OG/Canonical coverage,
  Schema coverage, Compression, and active Tracking & Analytics tools —
  each with a status badge.

= 5.2.0 =
* Meta Tags — Global Status table now covers all 10 requested tags in order:
  <title>, <meta description>, metadataBase, openGraph (og:title/description/
  image/url), twitter:card, alternates.canonical, viewport (mobile),
  schema.org (JSON-LD), robots meta, hreflang.
* Added live detection for twitter:card and hreflang tags (new per-page
  checks); metadataBase is reported from WordPress's own site URL since
  WordPress always has this configured.
* hreflang correctly shows "N/A — single-language site, not required" when
  no hreflang tags are found anywhere, rather than flagging it as an error.

= 5.1.0 =
* SEO Audit: added a "Meta Tags — Global Status" table (Tag / Configured /
  Pages Covered / Action Required) summarizing title, meta description, OG,
  canonical, viewport, schema, and robots-meta coverage across the whole
  site — matching the reference layout's structure.
* Schema: rebuilt as a simple Page/Route -> Schema Types Injected -> Status
  table (was previously a keyvalue+table combo).
* Schema.org Structured Data Map: rebuilt as a visual card grid — global
  entities (LocalBusiness/Person/WebSite/etc.) each get their own colored
  card with their JSON-LD properties listed, followed by a per-page card
  grid with color-coded schema-type pills, and a legend at the bottom.
* Launch Status: expanded from 8 to 21 rows — production domain, HTTPS,
  robots.txt, sitemap (with URL count), indexing, favicon, title/meta/OG/
  canonical/schema/viewport coverage ratios, H1 compliance, alt-text
  coverage, broken links, duplicate titles/descriptions, compression,
  average page weight, and average response time.

= 5.0.0 =
* Major visual redesign: dark gradient header, sticky section nav bar,
  1260px max-width responsive layout, color-coded Summary highlight lines.
* New Launch Status section (SSL, robots.txt, sitemap, indexing, broken
  links, duplicate content, compression — each Pass/Fail/Warning).
* Merged SEO Audit by Page / by Post / Legal Pages into one "All Pages"
  section with grouped sub-tables, matching the reference design.
* New dedicated "Schema" section (coverage summary) alongside the existing
  full per-page "Schema.org Structured Data Map".
* Renamed sections: Tracking & Analytics Codes -> Trackers, Technical
  Infrastructure -> Infrastructure, Remaining Gaps & Phase 2 Recommendations
  -> Gaps & Recommendations (now with a mini stat-count row).
* Folded the old standalone Pre-Launch Link & UX Fixes / Website Optimization
  & Performance tables into the SEO Audit section to avoid duplicating the
  same data across two places in the new nav structure.

= 4.0.0 =
* Removed the manual CPT-based report builder entirely — automatic-scan only.
