# Popup Maker

- slug: `popup-maker`
- version analysed: `1.25.0`, with `1.19.0`, `1.20.6`, `1.22.0` and `1.24.0` read for the remote feed
- source: `/vault/backups/wordpress/plugins/popup-maker/popup-maker,1.25.0.zip`
- licensing: freemium (Pro, Pro+ and add-ons are separate plugins)
- Freemius bundled: no

## Analysis

Analysed on 14 Dec 2026 by Claude Code (Claude Opus 5.5).

Prompted by reports that Popup Maker's remote notice feed was used in a supply-chain attack.
The feed was **not** a dashboard widget. It printed vendor-supplied HTML in the admin notice
area, on every admin page when a notice was marked global.

Five things are suppressed: the **remote notice feed** (up to 1.24.0), the **review request**,
the **usage-tracking opt-in**, the **translation request** and the **"Upgrade to Pro" bar**.

### The remote feed

`PUM_Admin_Notices::fetch_notices()` in `classes/Admin/Notices.php`:

| Versions read | URL |
|---|---|
| 1.19.0, 1.20.6 | `https://wppopupmaker.com/wp-json/wp/v2/plugin-notices` |
| 1.21.1 to 1.24.0 | `https://wppopupmaker.com/wp-content/uploads/plugin-notices.json` |
| 1.25.0 | removed |

- Cached for 12 hours in the `pum_plugin_notices` transient, so a bad notice outlives a fix to
  the feed
- Printed through `wp_kses()` with `PUM_Utils_Alerts::allowed_tags()`, which adds `script` to
  the allowed tags. That is what let a notice run JavaScript in an administrator's session.
  1.25.0 removes the feed but still allows `script` there
- Published reports give the affected range as 1.17.1 to 1.24.0. The vault starts at 1.19.0

**This rule is not a security fix.** It stops the feed being requested and printed on admin
pages, but it does not clean a site that has already been compromised. Update to 1.25.0.

Reports: [Wordfence](https://www.wordfence.com/blog/2026/12/popup-maker-supply-chain-compromise/)
(the primary source; it did not load during this analysis),
[Daily CyberSecurity](https://securityonline.info/popup-maker-supply-chain-attack/).

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | `PUM_Utils_Alerts::admin_notices` renders everything on the `pum_alert_list` filter. Others are prerequisites, upgrade, missing-core and settings/tools result notices |
| `in_admin_header` / `admin_print_footer_scripts` | `PUM_Upsell::notice_bar_display`; plugins-page footer script |
| Vendor opt-out filters | None per notice. `popup_maker/reviews/max_attempts` cannot disable the review request: `0` means unlimited |
| Vendor opt-out constants | `POPUP_MAKER_DISABLE_UPSELLS` (from 1.22.0), not used, see below |
| Dashboard widgets | One: `pum_analytics_basic` |
| Outbound calls from widgets | None. The only vendor feed is the one above. Telemetry posts to `api.wppopupmaker.com` only after opt-in |
| Freemius | Not bundled |

## Findings

| Item | Hook / widget ID | Verdict | Reason |
|---|---|---|---|
| Remote notice feed | `pum_alert_list` → `PUM_Admin_Notices::tips_alert` | **suppress** | Vendor announcements from a remote feed, printed with scripts allowed |
| "Is Popup Maker helping you grow?" | `pum_alert_list` → `PUM_Modules_Reviews::review_alert` | **suppress** | Review request. Returns at every new view-count milestone |
| "The countdown to 50 billion popup views is on" | `pum_alert_list` → `PUM_Telemetry::optin_alert` | **suppress** | Usage-tracking opt-in |
| "Help translate Popup Maker" | `pum_alert_list` → `PUM_Utils_Alerts::translation_request` | **suppress** | Request for volunteers. Returns at every minor release |
| "Upgrade to Pro" bar | `in_admin_header` → `PUM_Upsell::notice_bar_display` | **suppress** | Every message in it is an upsell, chosen at random per page load |
| Popup Analytics | widget `pum_analytics_basic` | keep | Mixed output, see below |
| Licence, upgrade, asset-cache, PHP/WordPress version alerts | `pum_alert_list` | keep | Operational |

## Deliberately left alone

- **The add-on licence alerts** (`classes/Extension/License.php`, `alerts()`), **`PUM_Utils_Upgrades::upgrade_alert`** (data migration),
  **`PUM_AssetCache::cache_alert`** (unwritable cache folder) and
  **`PUM_Admin_Notices::upcoming_min_req_changes`** (PHP and WordPress version). All share the
  `pum_alert_list` filter with the nags, which is why callbacks are named one by one.
- **The Popup Analytics dashboard widget.** It shows the site's own views, conversions and top
  popup, from the local database. The "Upgrade to Pro" box is in the same callback and cannot
  be removed separately. It makes no outbound request.
- **`PUM_Admin_Onboarding::tips_alert`.** Usage tips for features the site already has. Only on
  the vendor's own screens, with its own "turn off" link. Ambiguous, so it stays.
- **`WhatsNew`, `PageBuilderAnnouncements`, `FeatureAnnouncements`** (1.23.0 onwards). Release
  notes and feature tips mixed with Pro upsells. They render only in the vendor's own
  slide-in panel, never in the notice area.
- **The slide-in panel itself.** It loads its list over REST, where these rules do not run, so
  the review, tracking and translation entries can still be listed there. Vendor UI.
- **Upgrade tabs, locked Pro triggers and conditions, the analytics teaser.** Vendor screens.
- **`bfcm_sale_notice`** (1.20.6, 1.22.0). Hard-coded to past dates, and gone by 1.24.0.

Not used: **`POPUP_MAKER_DISABLE_UPSELLS`**. It also removes the upgrade tabs and locked Pro
previews from the vendor's own editors, which is out of scope.

Not used: **the vendor's `disable_notices` setting**, which turned the feed off before 1.25.0.
It is a write to the vendor's stored options, and the callback can be unhooked by name.

## Mechanism

- tier: 2 (targeted unhook)
- phase: `init` @ 999 for the four alerts; `admin_init` @ 999 for the upgrade bar
- vendor registers at: `plugins_loaded` (9 or 11 by version) for the alerts. The bar is
  registered there up to 1.24.0, and from `admin_menu` in 1.25.0
- instance reachable via: N/A, all callbacks are static

**The phase is the trap.** `PUM_Utils_Alerts::append_alert_count()` runs on `admin_menu` @ 999
and calls `get_alerts()`, which caches the filtered list in a function static. `admin_menu`
fires before `admin_init`, so unhooking on `admin_init` succeeds and changes nothing.

## Drift check

`command grep -rn "pum_alert_list" classes includes`: look for new producers, and for any of
the four changing from a static to an instance callback. Check `classes/Admin/Notices.php` for
a remote request coming back.

## Verification

**Confirmed, harness**, on bench1 on 14 Dec 2026 (WordPress 7.2, PHP 8.5), with `WP_ADMIN` set
under WP-CLI. Not a browser capture. Popup Maker was active only inside the CLI process, and
the feed was answered by a harmless stand-in: the real one was never contacted.

| Version | Before | After |
|---|---|---|
| 1.20.6 | Feed requested and printed on both screens; review, translation, tracking alerts and upgrade bar on the popup list | All gone, no feed request |
| 1.24.0 | Feed requested and printed on both screens; upgrade bar on the popup list | All gone, no feed request |
| 1.25.0 | Review request and upgrade bar on the popup list; translation and tracking in the alert list | All gone |

- A notice already cached in `pum_plugin_notices` was printed before and not after (1.24.0)
- Negative check: `upgrades_required` rendered before and after on 1.24.0 and 1.25.0. The
  upgrade, asset-cache and version callbacks were still on `pum_alert_list` in all three
- Not tested: a paid add-on's licence alert, and multisite

## Additions to `headwall-nag-cleanup.php`: 5 callbacks

`POPUP_MAKER_PROMO_ALERT_CALLBACKS`, `unhook_pre_menu_vendor_notices()`,
`unhook_popup_maker_promo_alerts()` and `unhook_popup_maker_upsell_bar()`.

```php
add_action( 'init', [ $this, 'unhook_pre_menu_vendor_notices' ], self::LATE_PRIORITY );

remove_filter( 'pum_alert_list', [ 'PUM_Admin_Notices', 'tips_alert' ], $priority );
remove_filter( 'pum_alert_list', [ 'PUM_Modules_Reviews', 'review_alert' ], $priority );
remove_filter( 'pum_alert_list', [ 'PUM_Telemetry', 'optin_alert' ], $priority );
remove_filter( 'pum_alert_list', [ 'PUM_Utils_Alerts', 'translation_request' ], $priority );
remove_action( 'in_admin_header', [ 'PUM_Upsell', 'notice_bar_display' ] );
```
