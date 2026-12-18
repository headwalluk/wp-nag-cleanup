# wp-nag-cleanup

A single-file WordPress mu-plugin that clears upsell banners, review-begging and
promotional clutter out of the admin notice area and the dashboard — so the
notices that actually matter become visible again.

Drop it in and forget about it. No settings page, no build step, no dependencies,
no configuration required.

> **Status: stable.** Version 1.24.1. The machinery is complete, all four mechanisms
> work end to end, and every rule has a source audit behind it. The rule set is
> deliberately small and grows one audited vendor at a time.
> See [`CHANGELOG.md`](CHANGELOG.md).

## The problem

On a WordPress site running a normal complement of plugins, the admin notice area
fills up with things that are not notices:

- "Enjoying our plugin? Leave us a 5-star review!"
- "Black Friday — 50% off, this week only"
- "Check out our other plugins"
- "Help us improve by allowing usage tracking"
- "You've been using X for 30 days"

Site owners learn to scroll past the whole region without reading it. That is
banner blindness, and it is actively dangerous, because the same region carries
messages the site owner genuinely needs to act on: a plugin requiring a database
schema update, an expiring licence that will stop security updates, a PHP version
warning, a fatal plugin conflict.

The nags train people to ignore the warnings.

The dashboard has the same problem with an extra edge to it. Promotional and RSS
dashboard widgets are not merely noise — they make outbound HTTP requests when the
dashboard renders, to fetch a vendor's blog feed, deals feed or "news". Those
requests can carry the site URL, the installed plugin list, licence state and
whatever else the vendor decided to attach. A widget nobody reads should not be
phoning a third party every time an administrator loads the dashboard.

## What it does

`wp-nag-cleanup` suppresses **named** promotional notices from **named** plugins,
using each vendor's own documented hooks wherever they exist, and removes **named**
promotional and RSS dashboard widgets.

It is a curated list, not a filter. Every suppression is a deliberate, documented
decision about one specific piece of vendor output, verified against that vendor's
actual source.

## What it does *not* do

**This is not a tool for defeating, bypassing or nullifying premium software.**
If that is what you are looking for, this is the wrong project, and pull requests
in that direction will be rejected.

The distinction the project draws is between promotion and information:

**A licence notice is operational information, not a nag.**

A premium plugin that has stopped receiving security updates because its licence
lapsed is a hosting problem, and that is precisely the notice a site owner most
needs to see. Hiding it would make this tool actively dangerous on the sites it
was built to protect.

So `wp-nag-cleanup` will never suppress:

- Licence expiry, licence invalid, or "activate your licence to receive updates"
- Database schema update required
- PHP or WordPress version warnings
- Security advisories and vulnerability notices
- Plugin conflict, dependency and fatal error notices
- Site Health critical issues
- Anything emitted by WordPress core

It also stays entirely out of the vendor's own interface. Greyed-out Pro features
on a settings screen, "upgrade" tabs, locked panels — those are the vendor's
business and are out of scope by construction. This project only ever touches the
admin notice area and the dashboard.

### WooCommerce is out of scope

`wp-nag-cleanup` does not touch WooCommerce, and will not.

Not because there is nothing to remove, but because WooCommerce cannot be cleaned up
by the means this project allows itself. Some of its tracking carries on regardless of
the setting that claims to disable it, and there is no hook to filter — so removing it
means editing WooCommerce's own files, version by version. That is a fundamentally
different tool: it needs a multi-file patch set, it has to track upstream releases, and
it cannot be a single drop-in file that keeps working when the vendor updates.

That work lives in a separate project:

**[headwalluk/woocommerce-debloat](https://github.com/headwalluk/woocommerce-debloat)** —
performance and privacy patches to debloat WooCommerce.

It applies the same boundary rule as this project: telemetry, marketplace upsells and
remote-install endpoints go; subscription validation, licence state and plugin updates
stay.

## How it works

One file, one class. Four mechanisms, in order of preference.

### 1. Vendor opt-out hooks

Where a vendor provides a documented switch, use it. This is nearly always a
one-line `add_filter()` against a core return helper, registered at file scope:

```php
add_filter( 'eael/disable_promotions', '__return_true', 100 );
add_filter( 'yith_plugin_fw_show_dashboard_widgets', '__return_false' );
```

Sanctioned, stable, and cannot break anything the vendor did not intend to be
switchable. Always prefer this where it exists.

Two rules use a **core** filter in the same shape, where the vendor offers no switch and
its notice cannot be unhooked at all. Premium Addons prints its seasonal sale pointer from
an anonymous closure, which `remove_action()` cannot name; the closure bails when its own
dismissal transient is set, and core's `pre_transient_{$transient}` answers that gate from
memory:

```php
add_filter( 'pre_transient_pa_sumr26_pointer_dismiss', '__return_true' );
```

Nothing is written. The vendor's own option write sits after the gate and is skipped with
it, so no dismissal is recorded and removing this plugin restores the pointer — which is
the whole difference between this and setting the vendor's dismissal flag in the database.
See [`docs/plugins/premium-addons-for-elementor.md`](docs/plugins/premium-addons-for-elementor.md).

UpdraftPlus's "Automatically back up before updates" advert gets the same treatment on
its dismissal option, `pre_option_updraftplus_dismissedautobackup`. Every way of unhooking
it would also remove the operational "back up before updating" checkbox that Premium
prints in the same place. The answer is a future timestamp rather than `true`, because the
vendor compares it with `time()`. See
[`docs/plugins/updraftplus.md`](docs/plugins/updraftplus.md).

Dynamic Visibility for Elementor queues its Novamira and Dynamic Content promos from an
anonymous `init` closure. Its renderer skips any notice whose per-user dismissal meta,
`dve_dismissed_<key>`, is set. `get_user_metadata` answers that for the two named keys
only, so the renderer itself and any other notice it carries are left alone. See
[`docs/plugins/dynamic-visibility-for-elementor.md`](docs/plugins/dynamic-visibility-for-elementor.md).

### 2. Targeted unhooking

Where a vendor provides no switch, remove the specific callback that prints the
nag with `remove_action()`, naming the exact hook, callback and priority.

This has to run *late*. An mu-plugin loads before regular plugins, so a
`remove_action()` at file scope silently does nothing — the target hook does not
exist yet. Unhooking happens on `init` or `admin_init` at a high priority number,
whichever the vendor's own registration requires.

Only ever a named callback on a named hook. Never a blanket `remove_all_actions()`
on a notice hook, and never a walk over `$wp_filter` removing whatever looks
promotional — that is how a database migration prompt gets destroyed.

#### The one `$wp_filter` exception

Some vendors register a notice from an object they then throw away:

```php
new WPB_WPS_Review_Notice();   // return value discarded
```

`remove_action()` matches an object callback by `spl_object_hash()`, so there is
nothing to name — an instance you construct yourself will not match. The only way to
reach it is to read `$wp_filter`.

**One** private method reads `$wp_filter` — `remove_discarded_instance_callback()`,
which takes a hook, a class and a method. It is bounded:

- It matches **one class and one method** by `instanceof`, and inspects no content.
  That is categorically different from the banned pattern, which removes callbacks
  because they *look* promotional
- It guards on `instanceof \WP_Hook` and no-ops with a debug log if `$wp_filter` is
  not the shape WordPress has used since 4.7
- It scans every priority, so a vendor changing priority does not silently kill it
- If nothing matches it logs and does nothing

Twenty rules use it as of 1.36.0: WPB Product Slider, Elementor's promotions module,
ElementsKit's Wpmet libs, QuadLayers, Converter for Media, WPCode, WP Mail Bank,
BdThemes, MonsterInsights' and ExactMetrics' review requests, Rank Math's dashboard blog feed,
Brainstorm Force's `bsf-analytics` opt-in notice, WPForms Lite's review request,
ShapedPlugin, Code Snippets' competitor promotion, WP Mail SMTP's review request and
Check & Log Email's newsletter pointer and review request, 404 to 301's review request,
Inisev's review and Backup Migration cross-sell banners, Simple Custom Post Order's
review request, Skyboot Custom Icons' PRO waitlist notice and review request, and
Challan's translation request, ZATCA and GST Pro banners and WebAppick Insights opt-in,
and PDF Embedder's review request.
Each has
its own write-up, and each had to establish that the other mechanisms were all
unavailable first — a bar that has failed more often than it has passed, and twice a
route was found on a second look that the first pass had called impossible. See
[`docs/plugins/wpb-woocommerce-product-slider.md`](docs/plugins/wpb-woocommerce-product-slider.md)
and [`docs/plugins/elementor.md`](docs/plugins/elementor.md) for the worked examples.

### 3. Dashboard widget removal

`remove_meta_box()` on `wp_dashboard_setup`, naming the widget by ID.

This also stops the outbound request, which is most of the point: a widget that
never renders never fetches, and the dashboard JavaScript that would have gone
back to `admin-ajax.php` for a feed is never emitted either. It does not seal the
AJAX endpoint itself — `wp_ajax_dashboard_widgets()` dispatches without consulting
`wp_dashboard_setup` — but nothing triggers it once the widget is gone.

Core's own "WordPress Events and News" widget also makes an outbound call, but it
is core output and so is left alone by default. There is a constant to remove it
if you want that (see Configuration).

Three vendors use this mechanism as of 1.8.0: Premium Addons for Elementor, CSS
Hero and WooCommerce Lottery, none of which offers a switch. YITH used it until 1.0.0,
when the vendor's own opt-out filter was found and the rule moved up to mechanism 1 —
which is the order of preference working as intended.

### 4. Stored-notification removal

Some vendors do not print a nag when it is due — they **bank** it in an option and
render it later from a shared notification store. Unhooking the producer on such a
plugin governs only sites that have never been nagged; a site already carrying the
notice keeps it, because nothing runs the producer again.

For those, the rule runs before the store's own renderer and asks the vendor to drop
the entry, naming the notification ID.

This is the last resort, and the only mechanism here that **writes to another plugin's
data**. On Rank Math the vendor's removal call is its own dismiss path, so the entry
leaves the option permanently — uninstalling this plugin does not bring it back. So it
is used only for IDs read from source and confirmed to carry nothing operational, every
ID is named in a constant, and no store is ever swept by pattern or message text.

One vendor uses it as of 1.24.0: Rank Math, for its PRO upsell and its review request.
The same store carries that plugin's redirection conflicts, 404 monitor, WPML data
migration prompt, plugin-conflict warnings and its "reconnect Google" notice, all of
which are left alone — which is why the two IDs are named rather than the renderer
removed.

Enable Media Replace joined it in 1.39.0, for its "New Beta Feature!" announcement. Its
producer re-queues the notice whenever the Replace media screen is opened. So here the
rule uses the vendor's *dismiss* call, the same thing its close button does, rather than
removal: a dismissed entry stays in the store, and that stops it being added again.

## What it suppresses today

Version 1.24.1. Every vendor rule below was verified against that vendor's real source
and has a written analysis in [`docs/plugins/`](docs/plugins/).

| Vendor | Verified against | Mechanism | What goes |
|---|---|---|---|
| Essential Addons for Elementor | 6.8.3 | 1 | Promo banner, two dashboard widgets, seasonal pointer |
| YITH — all plugins, via `plugin-fw` | 4.7.8 | 1 | Two `yithemes.com` RSS dashboard widgets, and their script and style enqueue |
| WP Desk — all plugins, via `ltv-dashboard-widget` | Flexible Invoices 6.2.27 | 1 | "Grow your business with WP Desk" dashboard widget, and its `wpdesk.net` catalogue fetch |
| WP Desk — all plugins, via `wp-wpdesk-tracker` | Flexible Invoices 6.2.27 | 1 | Usage-tracking opt-in notice, deactivation survey, activation redirect, weekly payload |
| Brainstorm Force — Astra, Spectra et al, via `bsf-analytics` | Astra Pro 4.13.8, Spectra 2.20.3 | 1 | Usage-tracking payload. Licence and database-migration notices deliberately preserved |
| ThemeIsle — all plugins, via `themeisle-sdk` | Menu Icons 0.13.24 | 1 | "WordPress Guides/Tutorials" dashboard widget, and its two RSS feed fetches |
| CookieYes | 3.5.5 | 1 | Review request, web-app connect banner, and the WebToffee AccessiYes cross-promotion banner |
| Elementor | 4.2.4 | 2, 3 | Nine promotional notices, the "Elementor Overview" dashboard widget, and the promotions module (Go Pro banner, Black Friday, Birthday) |
| WPB Product Slider for WooCommerce | 2.4 | 2 | Five-star review notice (the one `$wp_filter` exception) |
| Forminator | 1.57.2 | 2 | "Pro Form Templates" dashboard promo, review request |
| Premium Addons for Elementor | 4.11.129 | 1, 2, 3 | Seasonal sale pointer, review nag, Angie, Connect-AI and AI Widget Builder promos, "Premium Addons News" widget and its `premiumaddons.com` fetch |
| CSS Hero | 5.1.0 | 3 | "From the CSS Hero world" RSS widget |
| WooCommerce Lottery (wpgenie) | 1.1.21 | 3 | "wpgenie.org - Our latest themes and plugins" RSS widget |
| WP Swings — Gift Cards Lite, Subscriptions | 3.2.10, 2.0.2 | 2 | Remotely-driven seasonal offer banners (`wps-offer-notice`) |
| ElementsKit Lite (Wpmet) | 4.0.2 | 2, 3 | "Wpmet Stories" widget, rating nag, Go Pro notice, remote banner, EmailKit cross-sell |
| QuadLayers — all plugins, via their Composer packages | Insta Gallery 5.0.8 | 2, 3 | "QuadLayers News" widget, review nag and cross-install promos |
| Essential Blocks (WPDeveloper) | 6.4.3 | 2 | Seasonal campaign notices, review request and tracking opt-in |
| HT Mega for Elementor (HasThemes) | 3.2.5 | 3 | "HasThemes Stories" dashboard widget |
| Happy Elementor Addons | 3.23.1 | 2, 3 | "HappyAddons News & Updates" widget, review nag, Appsero tracking opt-in |
| Easy FancyBox (FirelightWP) | 2.3.22 | 2 | Review request |
| WPCode (Insert Headers and Footers) | 2.3.9 | 2 | Review request and footer link, "Pro Tip" upsell, library connect promo |
| Converter for Media (WebP & AVIF) | 6.7.5 | 2 | Review request, PRO upsell and Black Friday sale. Subscription, Cloudflare and welcome notices preserved |
| All in One SEO (AIOSEO) | Lite 5.0.1.1, Pro 4.3.4.1 | 1 | "What's New in AIOSEO" feed widget. Overview, Checklist and Setup widgets preserved |
| Avada Core (fusion-core) | 5.16.1 | 3 | "Avada News" widget — `avada.com` feed and a Buy Now button. WP/PHP version warning preserved |
| WP Mail Bank (Tech Banker) | 4.0.14 | 2 | "Leave a 5 Star Review" notice. Database upgrade prompt, SMTP conflict warning and statistics widget preserved |
| Element Pack Pro (BdThemes) | 7.11.2 | 2 | Review request, and the `analytics.bdthemes.com` usage-tracking opt-in. Licence, template-library deprecation and mini-cart conflict notices preserved |
| Ultimate Post Kit (BdThemes) | 4.5.3 | 2, 3 | "BdThemes News & Updates" widget, review request. Elementor-dependency and Pro-version notices preserved |
| Featured Images in RSS (5 Star Plugins), via Freemius | 1.7.3, SDK 2.13.4 | 1, 2 | Freemius trial promotion, affiliate-program and usage-tracking opt-in notices, and the trial menu counter bubble. Licence and update notices preserved |
| Role Based Pricing for WooCommerce (Meow Crew), via Freemius | 2.0.0, SDK 2.13.2 | 1, 2 | Freemius trial promotion, its menu counter bubble and the usage-tracking opt-in, on the same rule as Featured Images in RSS. Pricing-rule validation warnings and action results preserved |
| Independent Analytics, via Freemius | 2.15.5, SDK 2.13.4 | 1 | Freemius usage-tracking opt-in ("We made a few tweaks…"). The site's own analytics dashboard widget preserved |
| Delete Comments & Disable Comments (royalnavneet), via Freemius | 7.1, SDK 2.11.0 | 1 | Freemius usage-tracking opt-in ("We made a few tweaks…"). Licence activation step and action-result notices preserved |
| Menu Image (Freshlight Lab), via Freemius | 3.13, SDK 2.12.1 | 1, 2 | Freemius trial promotion, affiliate-program and usage-tracking opt-in notices, and the trial menu counter bubble, on the same rule as Featured Images in RSS. Font Awesome setup notice preserved |
| Goal Tracker (pinewise), via Freemius | 1.1.6, SDK 2.11.0 | 1, 2 | Freemius trial promotion, affiliate-program and usage-tracking opt-in notices, and the trial menu counter bubble, on the same rule as Featured Images in RSS. The plugin's own review request, through its dismissal option, with nothing written. Licence and trial-state notices preserved |
| Modula (WPChill) | 2.14.39 | 1 | Telemetry consent prompt, and the telemetry itself — weekly and hourly cron to `telemetry.wpchill.com` carrying the site URL and a full plugin inventory. Elementor and PHP-version warnings, Action Scheduler notices and the bulk-action result preserved |
| MonsterInsights (Google Analytics for WordPress) | 11.2.0 | 2 | PRO upsell tooltip on the Insights menu, review request, WPConsent cross-sell. UA-sunset alert, licence, PHP-version, measurement-protocol and addon-deprecation notices preserved, as is the analytics dashboard widget |
| ExactMetrics (Google Analytics Dashboard for WP) | 10.3.0 | 2 | Same codebase as MonsterInsights, same three rules: PRO upsell tooltip on the admin menu, review request, WPConsent cross-sell. The same operational notices and dashboard widget preserved |
| UserFeedback Lite | 1.12.0 | 1, 2 | Review request, and the Duplicator "Recommended Plugin" line in the dashboard widget. The widget's survey entry counts, Pro-conflict, PHP- and WordPress-version and Action Scheduler notices preserved, as is the notifications inbox |
| Rank Math SEO | 1.0.278, Pro 3.0.95 | 2, 4 | Stored PRO upsell and review notifications, and the `rankmath.com` blog feed inside the Overview widget. The widget's own 404, redirection and analytics figures preserved, as is the whole notification store — redirection conflicts, WPML data migration, plugin conflicts, "reconnect Google" |
| CartFlows | 3.2.0 | 1, 2 | 5-star review request, and the `bsf-analytics` usage-tracking opt-in ("Help shape the future of CartFlows"). Legacy UI deprecation notice, custom-script migration prompt, WooCommerce dependency and Pro version-mismatch warnings preserved, as is the Funnel Performance widget |
| Brainstorm Force — `bsf-analytics` | library 1.1.29 | 2 | The usage-tracking opt-in notice, for **every** BSF plugin *and the Astra theme* on the site. One library instance serves them all |
| Complianz GDPR | 7.5.5 | 2 | "Leave a review" notice. **All compliance warnings preserved** — cookie-banner and privacy-statement problems are the reason the plugin exists. The premium build already suppresses this nag itself, so it needs no rule |
| Code Snippets | 3.10.2 | 2 | The competitor-conversion promotion injected into *other plugins'* admin screens. PHP-version notice preserved |
| Disable Comments | 2.9.0 | 1 | Review prompt, via the vendor's own documented filter. Discussion-settings-override notice preserved |
| Custom Post Type UI | 1.19.3 | 2 | Pro upsell — including the branch that renders on the post-list screen of **any** public custom post type, not just CPT UI's own screens |
| Yoast Duplicate Post | 4.7 | 2 | "You've successfully installed Yoast Duplicate Post!" welcome notice, which is a Yoast newsletter sign-up form, on the Dashboard and Plugins screens. All clone and Rewrite & Republish notices preserved |
| Novamira | 1.12.7 | 2 | "Novamira Pro is here." upsell notice on the Dashboard, the Plugins screen and Novamira's own screens. MCP-dependency, WordPress-version, domain-change, sandbox safe-mode, Ghost Mode and connection-regression notices preserved |
| Skyboot Custom Icons for Elementor | 1.2.0 | 2, 3 | "Skyboot Pro is Coming Soon!" waitlist notice, the review request, and the dashboard widget (News & Updates and a Pro waitlist box; takes the icon-set count with it). Elementor-missing, Elementor-version and PHP-version notices preserved |
| Challan – PDF Invoice & Packing Slip for WooCommerce (WebAppick) | 3.7.90 | 2, 3 | WebAppick Insights usage-tracking opt-in, the translation-volunteer request, the ZATCA and GST Pro banners, and the "Latest News from WebAppick Blog" dashboard widget (an uncached webappick.com fetch on every dashboard load; the same widget ID in WebAppick Product Feed goes too). WooCommerce-missing, directory-not-writable and font-download notices preserved |
| PDF Embedder | 5.0.2 | 2 | Review request, and the rating text that replaces core's admin footer on its own screens. PHP-version notice preserved |
| WebToffee Import Export — users, order and product basic plugins | Users 2.7.8, Order 2.8.1, Product 2.7.0 | 1 | "Did You Know?" cross-sells on WooCommerce Orders, Products, Users and Reports, the 5-star review request, the Black Friday banner and the Import Export Suite cross-sell. Also, across WebToffee's range, the WooCommerce Analytics upsells, the PDF Invoices / Smart Coupons / Product Import Export edit-screen meta boxes and the Coupons-list pitch. Server-security (public upload folder) and WooCommerce-version notices preserved |
| Dynamic Visibility for Elementor | 6.0.6 | 1 | Novamira cross-sell and Dynamic Content upsell, on every admin screen. Elementor-missing and Elementor-version notices preserved |
| ECS - Ele Custom Skin for Elementor | 4.3.16 | 1, 2 | AICOM cross-sell ("Talk to WordPress. Let your AI do the work.") on the Dashboard and Plugins screens, through the vendor's own per-user dismissal flag, with nothing written; and the legacy "Ele Custom Skin PRO is out" banner on sites upgraded from 3.x. The AICOM banner on the vendor's own Modules screen is left alone |
| Relevanssi | 4.28.10, Premium 2.31.12 | 2 | Seasonal campaign notice (Black Friday Week 2026, "Save 30% on Annual") on the Dashboard and Plugins screens. The no-index and mbstring warnings preserved, as are the campaign panels on the vendor's own settings screen |
| Autobute (DominoPress) | 1.3.0 | 1 | DominoPress's rotating cross-sell ("Resetify – The \"Panic Button\" for WordPress" and others) and Autobute's usage-tracking opt-in, through each notice's own dismissal transient, with nothing written. Tracking consent is left unanswered, so no events are sent. The backup warning on the Bulk Updater screen and the buttons on the vendor's own screens are left alone |
| Enable Media Replace (ShortPixel) | 4.2.2 | 4 | Stored "New Beta Feature!" Remove Background announcement on the Media Library and attachment screens, dismissed through the vendor's own close-button path. S3-Offload conflict warning, replace errors, success notices and ShortPixel's remote notices preserved |
| WP Mail SMTP | 4.9.0 | 2 | Review request. Every mailer-setup, connection, domain and deliverability notice preserved, as is the email-deliverability dashboard widget |
| Check & Log Email | 2.0.16 | 2 | Newsletter sign-up pointer that fills in the admin's email address, and the review request. SMTP-credentials and log-threshold warnings preserved, as are both dashboard widgets |
| 404 to 301 (All in One SEO) | 4.0.4 | 2 | Review request. Redundant-addons migration notice, PHP/WordPress version warnings and the Recent 404s dashboard widget preserved |
| Simple Custom Post Order (Colorlib) | 2.8.8, 2.8.12 | 2 | Review request ("Stoked to see you're using Simple Custom Post Order") and its dismiss script. The "select which post types to order" setup notice preserved |
| UpdraftPlus | 1.26.7 | 1, 2 | "Automatically back up before updates" Premium advert on `update-core.php` and the plugin and theme update screens, and the "Thank you for installing UpdraftPlus!" cross-sell panel on the dashboard. Every storage, disk, log, restore and migration warning preserved, as is Premium's own "back up before updating" checkbox |
| Copy & Delete Posts (Inisev) | 1.5.6 | 2 | "You've been using … for FREE :)" review banner, and the Backup Migration cross-sell banner, plus their scripts. The plugin's own duplicate UI, the `analyst` opt-in flow and the plugin-install-screen feature notice preserved |
| SureRank (Brainstorm Force) | 1.10.1 | 1, 2 | "Changed a permalink? SureRank Pro automatically redirects old URLs" upsell and its React bundle, and the 5-star review request. Bulk-action results and the Search Console dashboard widget preserved |
| SureForms (Brainstorm Force) | 2.12.7 | 1 | 5-star review request. Form-check warnings, database repair, Stripe webhook, "Finish setting up *form*" and all three dashboard widgets preserved |
| Magical Addons for Elementor | 1.5.0 | 2 | Pro bundle sales notice (priced, returns 25 days after dismissal), and the 1.4.6 review request. Elementor-missing, Elementor/PHP version and theme-builder dependency notices preserved |
| Product Slider for WooCommerce (ShapedPlugin) | 2.8.13 | 2 | Seasonal offer banner (a full-width advert on **every** admin page), 5-star review request and the admin-footer rating text. WooCommerce-dependency notice, the two vendor-screen cross-sells and the footer version string preserved. Not the same plugin as WPB WooCommerce Product Slider |
| WPForms Lite | 2.0.1.1 | 2 | 5-star review request and the admin-footer rating text. The "Made with ♥" footer block, the entry-reports dashboard widget, and every operational notice preserved — Stripe/PayPal/Square webhook, domain and card-testing-fraud warnings, requirement failures, Lite Connect backup errors and the Lite/Pro conflict notice |
| Astra (the free **theme**, not `astra-addon`) | 4.13.11 | 2 | "Running a WooCommerce store? You need more than just a theme" Business Toolkit upsell, shown on the WooCommerce admin screens. PHP memory-limit warning, both Astra Pro version-mismatch notices and the deprecated-hook warnings preserved |
| Digital Goods for WooCommerce Checkout (theDotstore), via Freemius | 3.8.6, SDK 2.13.5 | 1, 2 | Freemius trial promotion, affiliate-program and usage-tracking opt-in notices, and the trial menu counter bubble, on the same rule as Featured Images in RSS. WooCommerce-missing notice preserved |
| Custom Thank You for WooCommerce (Artios Media) | 1.1.6 | 2 | "How do you like…? Leave Feedback" review request, on every admin screen. WooCommerce-missing notice preserved |
| Kit (formerly ConvertKit) | 3.5.4 | 1 | "Give it a 5 star rating" review request, through the vendor's own dismissal option, with nothing written. Authorization-failed, cache-plugin cookie and legacy-resource migration notices preserved |
| Flexible Checkout Fields (WP Desk) | 4.1.48 | 1 | "New free plugin by WP Desk: Flexible Wishlist" cross-sell and the review request on the dashboard, through the vendor's own dismissal options, with nothing written. The block-checkout compatibility warning is preserved |
| Fonts Plugin (olympus-google-fonts) | 4.2.3 | 1, 3 | "Typography News from Fonts Plugin" dashboard widget, and the "Are you enjoying using Google Fonts?" review request through the vendor's own "No thanks" flag, with nothing written. The welcome notice is preserved |
| The Events Calendar | 6.18.6 | 1, 3 | "News from The Events Calendar" dashboard widget (its feed is fetched while the dashboard renders), the Event Tickets install and activate cross-sells, and the usage-tracking opt-in modal. Licence, plan-change, REST API, timezone and data-migration notices preserved, as are the upsells on the vendor's own settings screens |
| Popup Maker | 1.25.0, 1.24.0 | 2 | The remote notice feed in versions up to 1.24.0 (the one used in the December 2026 supply-chain attack; **update to 1.25.0 regardless**), the review request, the usage-tracking opt-in, the translation request and the "Upgrade to Pro" bar. Licence, data-upgrade, asset-cache and PHP/WordPress version alerts preserved, as is the Popup Analytics dashboard widget |
| Acowebs: Checkout Field Editor, Dynamic Pricing With Discount Rules, Product Addons | 3.0.11, 5.1.3, 3.1.13 | 1 | The newsletter sign-up form ("Get new Acowebs plugins and features first") in all three, through the vendor's own shared dismissal flag, and Checkout Field Editor's review request. Nothing is written. Coupon, permalink, version and missing-WooCommerce warnings preserved |
| User Registration & Membership, via the ThemeGrill SDK | 5.3.5, SDK 1.0.7 | 1 | "Christmas & New Year Sale" and "Black Friday Sale" notices, the review and survey requests, and the Profile Connect addon cross-sell. The "isn't getting updates" licence version of the sale notice is preserved, as are the email-failure, suspicious-registration and registration-disabled notices |
| WordPress core | 7.1 | 3 | "WordPress Events and News" widget — **opt-in only**, off by default |
| WordPress core | 7.1 | 2 | Dashboard "Welcome" panel — **opt-in only**, off by default |

Every rule above is also in [`docs/plugins/INDEX.md`](docs/plugins/INDEX.md) as a
lookup table — hook or widget ID, the phase the rule runs on, the version it was verified
against, and a link to its document.

The two core entries are the ones that are not vendor nags. Both are off unless you
turn them on, and both are documented under [Configuration](#configuration) rather
than in `docs/plugins/`, which covers third-party plugins.

The YITH and WP Desk rules are worth singling out. `plugin-fw` is a framework bundled
inside every YITH plugin, free and premium, and `ltv-dashboard-widget` and
`wp-wpdesk-tracker` are Composer packages bundled inside every WP Desk plugin. In
both cases a single filter covers the whole vendor — including plugins from that
vendor you install in future.

The list is short on purpose. A rule that has not been read out of the vendor's own
source does not go in — and one that has been read out and found wanting comes back
out again. EmbedPress shipped two rules in 0.1.0 and both were **removed** in 0.1.1:
the hooks they targeted do not exist in any of the 57 releases we hold. See
[`docs/plugins/embedpress.md`](docs/plugins/embedpress.md).

## The audit trail

Every plugin examined gets a committed document in [`docs/plugins/`](docs/plugins/),
whether or not it produced a rule — a plugin with no nags is a useful, permanent
result. Each document records what was found, which mechanism was chosen, **what was
deliberately left alone and why**, and a drift check naming the file and symbol to
re-read when the vendor ships a new version.

That last section is the important one. It is the evidence that the
promotion-versus-information test was actually applied rather than merely asserted,
and it is how the question "why did I never see that prompt?" gets an answer.

## Installation

Download `headwall-nag-cleanup.php` and pick one:

**As an mu-plugin** (recommended — loads first, cannot be deactivated by accident):

```
wp-content/mu-plugins/headwall-nag-cleanup.php
```

**From a child theme's `functions.php`:**

```php
require_once get_stylesheet_directory() . '/headwall-nag-cleanup.php';
```

**From within an existing plugin:**

```php
require_once __DIR__ . '/headwall-nag-cleanup.php';
```

The file guards against being loaded twice, so a site that has it in more than one
place will not fatal.

## Configuration

There is no settings page, deliberately: a tool that exists to reduce admin
clutter should not add an admin menu entry of its own. Defaults are safe and the
plugin is intended to work with no configuration at all.

Everything below is optional, and goes in `wp-config.php`:

```php
// Log every suppression to the PHP error log. Off by default.
define( 'HEADWALL_NAG_CLEANUP_DEBUG', true );

// Also remove core's "WordPress Events and News" dashboard widget, which fetches
// from api.wordpress.org on every dashboard load. Off by default, because it is
// core output rather than a vendor nag.
define( 'HEADWALL_NAG_CLEANUP_REMOVE_CORE_DASHBOARD_WIDGETS', true );

// Also remove core's dashboard "Welcome" panel. Off by default, because it is core
// output rather than a vendor nag. Worth setting on client sites: it takes the full
// width at the top of the dashboard, and site operators reliably do not realise the
// Dismiss link is there.
define( 'HEADWALL_NAG_CLEANUP_REMOVE_WELCOME_PANEL', true );
```

Both core constants are off by default on purpose. The boundary rule says core output
is never suppressed, and a fire-and-forget drop-in has to honour that without being
told. Turning one on is the site owner overriding that for their own site, which is a
different thing from the plugin deciding to.

The Welcome panel is removed with `remove_action( 'welcome_panel', 'wp_welcome_panel' )`
— the removal core itself documents at `wp-admin/index.php:194`. Because that leaves
no callback on the hook, core's `has_action()` guard also drops the panel wrapper and
the **"Welcome" checkbox in Screen Options**. Nobody can toggle it back from the UI
while the constant is set; unset the constant and the checkbox returns. A plugin that
hooks `welcome_panel` itself is unaffected — only core's callback is removed.

## Adding a rule

Rules live in named methods on the plugin class, grouped by vendor. Adding one
means adding a hook line to the right method, and every rule must:

1. Pass the promotion-versus-information test above.
2. Be verified against the vendor's actual source, not from memory or a blog post.
3. Name the vendor plugin version it was verified against, in a comment.
4. Prefer the earliest mechanism in the list above that works.
5. Be a no-op when the target plugin is not installed or not active — which a
   filter on a hook nobody fires already is.
6. Have a document in [`docs/plugins/`](docs/plugins/) recording the analysis,
   including what was found and left alone.

Working in Claude Code, `/analyse-plugin <slug>` runs the whole process: it extracts
the release, works a fixed search checklist over it, classifies each finding against
the boundary rule, and writes the document from
[`docs/plugins/_TEMPLATE.md`](docs/plugins/_TEMPLATE.md).

When a rule is ambiguous, it does not go in. Precision over coverage: this is a
scalpel, not a filter, and one wrongly suppressed schema-update prompt does more
damage than fifty surviving nags.

## Licence

GPL-2.0-or-later, matching WordPress.
