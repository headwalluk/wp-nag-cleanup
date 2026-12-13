# The Events Calendar

- slug: `the-events-calendar`
- version analysed: `6.18.6`
- source: `/vault/backups/wordpress/plugins/the-events-calendar/the-events-calendar,6.18.6.zip`
- licensing: freemium (Events Calendar Pro, Filter Bar and others are separate plugins)
- Freemius bundled: no. Bundles the shared `tribe-common` library (`common/`) and StellarWP's telemetry, uplink, harbor, admin-notices and banners libraries

## Analysis

Analysed on 13 Dec 2026 by Claude Code (Claude Opus 5.5).

Paul reported the dashboard feed from a client site. Four nags are suppressed: the **"News
from The Events Calendar"** dashboard widget, the **Event Tickets cross-sell** in its install
and activate forms, and the **usage-tracking opt-in modal**. Everything else on a notice hook
is operational and stays, including the Nexcess "Changes are coming to your plan" banner.

The widget has a cost beyond clutter. It calls `wp_widget_rss_output()` directly, so
`https://theeventscalendar.com/feed/` is fetched **synchronously while the dashboard
renders** whenever core's feed cache is cold. Core's own news widget loads by AJAX; this one
does not, so a slow or blocked feed host holds up the dashboard.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Most notices go through `tribe_notice()` → `Tribe__Admin__Notices`, hooked from `current_screen` 20. Direct: `Software_Packages_Banner::render_at_top`, PHP-version, `compatibility_notice`, `notSupportedError`, `Timezone_Updater`, custom-tables errors, uplink and harbor licence notices, Action Scheduler |
| Vendor opt-out filters | `tec_should_hide_upsell` and `tec_should_hide_upsell_{$slug}`; `tec_common_telemetry_show_optin_modal`; `tec_admin_conditional_content_*`; `tec_common_ian_render` |
| Vendor opt-out constants | `TEC_HIDE_UPSELL`, `TRIBE_HIDE_UPSELL` (and a `TEC_HIDE_UPSELL` environment variable) |
| Dashboard widgets | One: `tribe_dashboard_widget`, `normal` |
| Outbound calls from widgets | `Tribe__Main::FEED_URL`, `https://theeventscalendar.com/feed/`, on render |
| Freemius | Not bundled |

## Findings

| Item | Hook / widget ID | Verdict | Reason |
|---|---|---|---|
| "News from The Events Calendar" | widget `tribe_dashboard_widget`, `normal` | **suppress** | Vendor blog feed, fetched on render |
| "Start selling tickets to your Events" / "Install Event Tickets" | `tribe_notice` slug `event-tickets-install`, every Events screen | **suppress** | Cross-sell for another product, with a one-click install button |
| "You're almost there! Activate Event Tickets…" | `tribe_notice` slug `event-tickets-activate`, every Events screen | **suppress** | The same cross-sell when Event Tickets is installed but inactive. The Plugins screen already says so |
| "We hope you love The Events Calendar! … Opting in shares anonymous usage data" | `admin_footer` → `Telemetry::inject_modal_link()` → `tec_telemetry_modal` | **suppress** | Usage-tracking opt-in, as a modal over the screen |
| "Changes are coming to your plan at your next renewal" | `admin_notices` → `Software_Packages_Banner::render_at_top` | keep | See below |
| Stellar Sale banner | `tec_conditional_content_header_notice`, `tec_settings_sidebar_start` | out of scope | See below |

## Deliberately left alone

- **The Nexcess banner** (`nexcess-software-packages-2026-10-14`, `common/src/Common/Banners/`).
  It looks like marketing, but `Audience::should_display()` requires an active paid plan, and
  it says that plan changes at renewal. That is licence information, and true.
- **The Stellar Sale banner** (`Conditional_Content\Stellar_Sale`, 29 July to 5 August each
  year). Plainly promotional, but it only renders inside the vendor's own settings, import,
  troubleshooting, add-ons and help pages, never in the notice area. Out of scope by
  construction. If it ever moves to a notice hook, its `get_slug()` is year-suffixed, so the
  filter would be `tec_should_hide_upsell_stellar-sale-{year}`.
- **Black Friday** (`Conditional_Content\Black_Friday`). `should_display()` is hard-coded to
  `false` in 6.18.6; cannot render.
- **Upsells in the vendor's own UI**: the Pro, Filter Bar and Community settings tabs, the
  "Additional Functionality" row in the event editor (`maybeShowMetaUpsell`), import-screen
  upsells and the add-ons page. Vendor screens.
- **In-App Notifications** (the bell icon, `tec_ian_icon`). Vendor screens only, and the feed
  is fetched only after an explicit opt-in.
- **Guided Setup redirects** (`Admin\Onboarding\Controller`). One-time onboarding, only on a
  fresh install, off once visited or dismissed.
- **Uplink, Harbor and PUE notices** (`pue_key-*`, `tribe-expired-aggregator-license`).
  Licence state.
- **REST API blocked** (`events-rest-api-notice`), **UTC timezone**, **PHP and WordPress
  version**, **archive slug conflict**, **missing PHP extensions for QR codes**, **theme Site
  Editor support**, **6.0 data migration** (`event-update-6-0`), **legacy views** and
  **category-colours migration**: operational.
- **`Notice\Marketing`**, a 2018 user survey. Date-gated to before 8 June 2018; dead.

## Mechanism

### Widget: mechanism 3

- phase: `wp_dashboard_setup` at `LATE_PRIORITY`
- vendor registers at: `wp_dashboard_setup` 10, `Tribe__Events__Main::dashboardWidget`
- instance reachable via: N/A

### Event Tickets cross-sell and telemetry modal: mechanism 1

- phase: file scope, in `register_vendor_optouts()`
- vendor reads at: render. `Install_Event_Tickets::should_display_notice_install()` and
  `should_display_notice_activate()` call `tec_should_hide_upsell( $slug )`, which applies
  `tec_should_hide_upsell_{$slug}`. `Common\Telemetry\Telemetry::show_optin_modal()` applies
  `tec_common_telemetry_show_optin_modal`
- **not used: the unsuffixed `tec_should_hide_upsell` filter, `TEC_HIDE_UPSELL` or
  `TRIBE_HIDE_UPSELL`.** One line would cover the widget and both notices, and it is the
  first thing the checklist finds. Its scope is wrong: it also removes the upgrade tabs and
  upsells from the vendor's own settings, import and editor screens
- **a site-owner constant wins**. `tec_should_hide_upsell()` returns before applying any
  filter when either constant or the environment variable is set. Defining `TEC_HIDE_UPSELL`
  as `false` therefore brings the Event Tickets notice back
- Telemetry stays off. `opt-in-status` is left unset, and the library's send paths check
  `Status::is_active()`. The "Data share consent" setting still works
- **Event Tickets is covered for its modal only.** Event Tickets 5.31.3 fires the same
  `tec_telemetry_modal` action into the same shared library. The rest of that plugin has not
  been analysed

## Drift check

- `src/Tribe/Main.php`: the widget id in `dashboardWidget()`
- `src/Tribe/Admin/Notice/Install_Event_Tickets.php`: the two slugs passed to
  `tec_should_hide_upsell()`
- `common/src/functions/conditionals.php`: that the suffixed filter is still applied
- `common/src/Common/Telemetry/Telemetry.php`: `show_optin_modal()`
- `common/src/Common/Banners/`: a new banner with no paid-plan check would need a fresh look

All four targets are present in every vault version sampled, 11 of 95, from 6.5.1.5 to 6.18.4.

## Verification

Harness on bench1 (WordPress 7.2), 13 Dec 2026, `wp --exec='define( "WP_ADMIN", true );' eval-file`,
as user 1. bench1's bundled copy (1.57.0) was the "before"; 1.60.0 was copied over it for the
"after", then restored byte for byte. Outbound HTTP was blocked and recorded.

| Probe | Screen | Before | After |
|---|---|---|---|
| `id="tribe_dashboard_widget"` | dashboard | 1 | 0 |
| requests made while rendering the `normal` column | dashboard | `https://theeventscalendar.com/feed/` | none |
| notice `event-tickets-install` | Events list, Settings | rendered | absent |
| notice `event-tickets-activate` (Event Tickets 5.31.3 installed, inactive) | Events list, Settings | rendered | absent |
| `id="optin-modal-…"` | Settings | 1 | 0 |
| notice `events-rest-api-notice` (negative check) | Events list, Settings | rendered | rendered |
| `tec_should_hide_upsell()` with no slug (negative check) | n/a | n/a | `false` |

All four rules: **Confirmed (harness)**.

**Dashboard widget: confirmed live**, 13 Dec 2026. Paul reported the client site's dashboard
better with the rule in place. The Event Tickets notices and the modal have not been reported
on live, so they are harness-confirmed only.

Trap for a re-run: the modal needs the screen's `post_type`, which WordPress takes from the
request. Set `$GLOBALS['hook_suffix']` and call `set_current_screen()` with no argument;
passing the screen id gives an empty `post_type` and a false "before" of 0. On a fresh
install, also set `tec_onboarding_wizard_visited_guided_setup` or Guided Setup redirects.

bench1 left clean: plugin, tables, options, capabilities and cron events removed.

## Additions to `headwall-nag-cleanup.php`: widget `tribe_dashboard_widget`, Event Tickets cross-sell and telemetry modal via vendor filters

```php
// In PROMOTIONAL_DASHBOARD_WIDGETS:
[
	// Not the vendor's tec_should_hide_upsell: see register_vendor_optouts().
	'widget_id' => 'tribe_dashboard_widget',
	'context'   => 'normal',
	'vendor'    => 'The Events Calendar 6.18.6',
	'reason'    => 'News from The Events Calendar; theeventscalendar.com feed fetched on render',
],

// In register_vendor_optouts():
add_filter( 'tec_should_hide_upsell_event-tickets-install-notice', '__return_true' );
add_filter( 'tec_should_hide_upsell_event-tickets-activate-notice', '__return_true' );
add_filter( 'tec_common_telemetry_show_optin_modal', '__return_false' );
```
