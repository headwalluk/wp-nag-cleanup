# Relevanssi

- slug: `relevanssi`
- version analysed: `4.28.10` (vault holds 4.22.2 to 4.28.10; the campaign files first appear in 4.28.9)
- source: `/vault/backups/wordpress/plugins/relevanssi/relevanssi,4.28.10.zip`, plus
  `/vault/backups/wordpress/plugins/relevanssi-premium/relevanssi-premium,2.31.12.zip` for the Premium check
- licensing: freemium (Relevanssi Premium is a separate plugin that bundles the whole free codebase)
- Freemius bundled: no

## Analysis

Analysed on 1 Dec 2026 by Claude Code (Claude Opus 5).

Paul reported it from a client site: *"Black Friday Week: Save 30% on Annual"*, with the coupon
`BLACKFRIDAY30` and a "Get Relevanssi Premium" link, in
`<div id="relevanssi-campaign-notice" class="notice notice-info">`. It is
`relevanssi_render_campaign_notice()`, which `lib/campaign-notice.php` adds to `admin_notices`
at file scope. That file is new in 4.28.9 and is required unconditionally from `relevanssi.php`.

The notice is gated by `relevanssi_campaign_notice_is_visible()`. It shows only when all of
these are true: the free edition is running (`! relevanssi_is_premium()`), the request is in
single-site admin and is not AJAX, the user has `manage_options`, the screen is `dashboard` or
`plugins`, the campaign window is open, and the user has not dismissed it. The window and the
dismissal key come from `relevanssi_black_friday_campaign()` in `lib/black-friday.php`: from
2026-11-23 00:00 to 2026-12-02 00:00, Europe/Vienna. The dismissal is the per-user meta
`relevanssi_black_friday_2026_notice_dismissed`.

The function and file names are campaign-neutral (`campaign-notice.php`,
`relevanssi_render_campaign_notice`). Only the configuration array is year-stamped. So the
rule names the function, which is the vendor's reusable "campaign" slot, and not this year's key.

Relevanssi's other notice-area output is operational, and it appears only on its own settings screen.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Three: `relevanssi_render_campaign_notice` (`lib/campaign-notice.php:8`), `relevanssi_mb_warning` (`lib/init.php:132`), and the "You do not have an index!" closure (`lib/init.php:112`, a multiline form). Premium adds a "site is not public" closure (`premium/common.php:558`) |
| Multiline `add_action(` form | The index-warning closure above, and `multilingualpress.save_metabox`. Nothing else |
| `in_admin_header` / `admin_print_footer_scripts` | None |
| Vendor opt-out filters | None. The only matches are `relevanssi_show_matches` and `relevanssi_show_password_protected`, which are search-result filters |
| Vendor opt-out constants | None |
| Dashboard widgets | None |
| Outbound calls from widgets | No widgets. `relevanssi_remote_post()` in `lib/utils.php` is the indexing and admin-search AJAX helper. Premium's `premium/campaign-license.php` checks the licence on a schedule, which is not part of this rule |
| Freemius | Not bundled |

## Findings

| Item | Hook / callback | Verdict | Reason |
|---|---|---|---|
| Black Friday Week campaign notice ("Save 30% on Annual", coupon `BLACKFRIDAY30`) | `admin_notices` 10 → `relevanssi_render_campaign_notice` | **suppress** (`remove_action`) | A seasonal sale with no operational content. The callback does nothing else except enqueue its own `campaign-notice.js` and `.css` |
| "Multibyte string functions are not available" | `admin_notices` 10 → `relevanssi_mb_warning` | keep | A missing PHP extension that breaks the plugin. Shown only on the Relevanssi settings screen |
| "You do not have an index!" | `admin_notices` → closure in `relevanssi_init()` | keep | Search does not work until the index is built. Shown only on the Relevanssi settings screen |
| Premium: "Your site is not public" | `admin_notices` → closure in Premium's init | keep | Multisite search-status warning, operational |

## Deliberately left alone

### The Overview-tab campaign sidebar and panels

`relevanssi_render_upgrade_sidebar()`, `relevanssi_render_upgrade_offer_panel()` and the
`relevanssi-settings-campaign` wrapper class in `lib/interface.php` are drawn on the vendor's
own settings screen. Out of scope by construction.

### Premium's campaign for lapsed licences

In Premium, `relevanssi_black_friday_customer_eligible()` is true when the licence is
`missing` or `invalid`, and the Overview tab then shows the offer. That is a vendor-screen
surface and is left alone. The admin notice itself never renders in Premium:
`relevanssi_campaign_notice_is_visible()` returns false whenever `relevanssi_is_premium()` is
true. So the rule removes a callback that the vendor already silences in Premium, and no
licence state is hidden anywhere.

### "Go Premium!" plugin action link

`relevanssi_action_links()` adds it to the Plugins-list row. This is not in the notice area.

### Answering `relevanssi_black_friday_2026_notice_dismissed` through `get_user_metadata`: not used

That would work for this campaign, writing nothing, but the key is year-stamped and would stop
matching at the next campaign without any sign in the debug log. The callback name is stable,
and a plain named function is the simplest mechanism 2 target there is.

## Mechanism

- tier: 2 (targeted unhook)
- phase: `admin_init` @ `LATE_PRIORITY`, in `unhook_vendor_notices()`
- vendor registers at: file scope of `lib/campaign-notice.php`, required from `relevanssi.php`
  when the plugin loads, at the default priority 10. The `10, 0` arguments in the vendor's
  `add_action()` call do not affect `remove_action()`, which matches by priority only
- instance reachable via: N/A, it is a named global function

## Drift check

- `lib/campaign-notice.php`: confirm `add_action( 'admin_notices', 'relevanssi_render_campaign_notice', 10, 0 );`
  is unchanged. If the vendor moves the next campaign to a new function name, the rule goes
  quiet (the debug log shows nothing, and `has_action()` is false), and the notice returns
- When a Relevanssi version above 4.28.10 reaches the vault, diff `lib/campaign-notice.php` and
  `lib/black-friday.php`. A new campaign should only change the `relevanssi_black_friday_campaign()`
  array
- Premium bundles a byte-identical `lib/campaign-notice.php` (2.31.12). Re-check that
  `relevanssi_campaign_notice_is_visible()` still returns false for Premium. If it starts
  showing the notice to lapsed-licence Premium sites, check what the notice says: a licence
  message would have to stay

## Verification

- **Campaign notice**: **confirmed** live by Paul on the client site where it was reported, 1 Dec 2026,
  with the 1.56.0 build. Also **harness-confirmed** on bench1 the same day, during the campaign window.
  This is not an HTTP capture. Relevanssi 4.28.10 from the vault was installed and activated.
  The harness ran `wp --exec='define("WP_ADMIN", true);' eval-file` as user 4 (administrator),
  with `set_current_screen( 'dashboard' )`, `do_action( 'admin_init' )`, and the output of
  `admin_notices` captured. The 1.56.0 build was copied over the bundled
  `mu-plugins/headwall-hosting/` copy and restored byte-for-byte afterwards (sha256 checked)

| Probe | 1.54.0 (bundled) | 1.56.0 |
|---|---|---|
| `relevanssi_black_friday_is_active()` | true | true |
| `relevanssi_campaign_notice_is_visible()` (the vendor's own gate is open) | true | true |
| `has_action( 'admin_notices', 'relevanssi_render_campaign_notice' )` | 10 | false |
| Callbacks on `admin_notices` | 64 | 63 |
| `id="relevanssi-campaign-notice"` in output | 1 | 0 |
| `relevanssi_campaign_notice` script enqueued | true | false |
| `relevanssi_black_friday_2026_notice_dismissed` for user 4 | `''` | `''` (nothing written) |

- Negative check: only one callback is removed (64 → 63). The two operational notices render
  only on the Relevanssi settings screen, and one is a closure, so the rule cannot reach them
- The campaign window closes at 2026-12-01 23:00 UTC, so after that a bench cannot reproduce the
  "before" reading without a later campaign, or without patching the vendor's dates
- Bench clean-up: the plugin was deactivated and uninstalled through its own uninstaller.
  Action Scheduler deleted `action_scheduler_migration_status` on deactivation, so it was restored
  to `complete`. Yoast queued a one-off `wpseo_start_cleanup_indexables`, which was unscheduled.
  The table, option and cron snapshots then diffed clean

## Additions to `headwall-nag-cleanup.php` (1.56.0)

```php
public function unhook_relevanssi_campaign_notice() : void {
	if ( false !== has_action( 'admin_notices', 'relevanssi_render_campaign_notice' ) ) {
		remove_action( 'admin_notices', 'relevanssi_render_campaign_notice' );
		$this->log( 'relevanssi', 'Removed relevanssi_render_campaign_notice from admin_notices.' );
	}
}
```

Called from `unhook_vendor_notices()`.
