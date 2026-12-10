# Flexible Checkout Fields for WooCommerce

- slug: `flexible-checkout-fields`
- version analysed: `4.1.48`
- source: `/vault/backups/wordpress/plugins/flexible-checkout-fields/flexible-checkout-fields,4.1.48.zip`
- licensing: freemium (free on wordpress.org, PRO sold by WP Desk as `flexible-checkout-fields-pro`)
- Freemius bundled: no

## Analysis

Analysed on 10 Dec 2026 by Claude Code (Claude Opus 5).

Reported by Paul from a client site: *"New free plugin by WP Desk: Flexible Wishlist for
WooCommerce"*, a large `notice-success` banner on the dashboard with an image and a
"Try for free" one-click install button. It comes from the plugin's own `src/Notice/`
classes, not from a shared WP Desk package. There are three of them, each wrapped in its
own `NoticeIntegration`: the Flexible Wishlist cross-sell, a review request, and a
block-checkout compatibility warning. The first two are suppressed. The third is kept.

The WP Desk dashboard widget and usage tracker are also bundled here. The existing
`wpdesk/ltvdashboard/disable` and `wpdesk_tracker_enabled` rules already cover them
(`docs/plugins/flexible-invoices.md`), so they need nothing new.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` / `in_admin_header` / `admin_print_footer_scripts` registrations | Plugin's own: 1, `NoticeIntegration::init_admin_notice()` adding `load_admin_notice_template` to `admin_notices`, once per notice (3 instances). Vendor packages: `wp-notice` `Notice::showNotice` (generic library), php52 bootstrap, tracker `OptOut::handle_opt_out` and `WPDesk_Tracker::admin_notices`, deactivation modal footer scripts on `plugins.php`. Multiline pass: nothing on a notice hook |
| Vendor opt-out filters | `wpdesk/ltvdashboard/disable`, `wpdesk_tracker_*` (already ruled on). None on the plugin's own notices |
| Vendor opt-out constants | None |
| Dashboard widgets | 1, the WP Desk `ltv-dashboard-widget` (already covered) |
| Outbound calls from widgets | `ltv-dashboard-widget` fetch of `wpdesk.net`, already covered. `wp-wpdesk-marketing` calls `marketing.wpdesk.org` from the vendor's Support page only |
| Freemius | Not bundled |

## Findings

| Item | Hook / widget ID | Verdict | Reason |
|---|---|---|---|
| Flexible Wishlist cross-sell ("New free plugin by WP Desk") | `admin_notices` → `NoticeIntegration::load_admin_notice_template` wrapping `FlexibleWishlistReview`; AJAX `fcf_close_notice_flexible_wishlist` | suppress | Cross-selling another product, with a one-click install button. No site state in it |
| Review request ("Thanks for using the free version…") | same callback, wrapping `ReviewNotice`; AJAX `fcf_close_notice_review` | suppress | Review begging |
| Block-checkout compatibility warning | same callback, wrapping `BlockCompatibility` | keep | Tells the owner the plugin does not work with their checkout. Operational, and shown only on the vendor's own settings page |
| WP Desk dashboard widget, tracker opt-in, deactivation survey | `ltv-dashboard-widget`, `wp-wpdesk-tracker` | suppress (existing rules) | `docs/plugins/flexible-invoices.md` |
| PRO compatibility error and warning | `flexible-checkout-fields-pro` 4.0.19, `Compatibility::show_error_about_compatibility` / `show_warning_about_compatibility` | keep | Version-compatibility notices between free and PRO |

## Deliberately left alone

**`BlockCompatibility`, even though it advertises a plugin.** Its text is *"The plugin does
not work with the default WooCommerce checkout"*, then a pitch for WP Desk's Checkout
Fields For Blocks. The first sentence is true and actionable. A merchant whose custom fields
are silently missing at checkout needs to see it. The pitch is the vendor's answer to that
problem, so it is not separable. It is also gated to `page=wpdesk_checkout_fields_settings`,
the vendor's own screen, which is out of scope anyway. This is also why the
NoticeIntegration instances cannot be removed by class: all three share it.

**The PRO plugin's two compatibility notices.** These are free/PRO version mismatch
notices. They are operational.

**The tracker opt-out confirmation, php52 warning and `wp-notice` library.** Already ruled
on in `flexible-invoices.md`. `wp-notice` is a generic notice class used for operational
messages.

## Mechanism

- tier: 1, through **core's** `pre_option_{option}` short-circuit on the vendor's own
  dismissal options. No vendor filter exists
- phase: file scope
- vendor registers at: `Plugin::init()` adds `new Notice\NoticeIntegration( new
  Notice\FlexibleWishlistReview( $this ) )` (and `ReviewNotice`) to the hookable collection.
  `NoticeIntegration::hooks()` adds `init_admin_notice` on `admin_init`, which adds the
  `admin_notices` renderer only when `is_active()` is true
- instance reachable via: N/A

The gates are in `is_active()`. Both return false on anything but `index.php`, then read
`notice_flexible_wishlist_%s` / `notice_review_%s`, with `%s` set to the plugin basename
(`plugin_basename( __FILE__ )` via `PluginBootstrap`). They bail when
`strtotime( get_option( … ) ) > strtotime( now )`. The vendor's own dismiss button writes a
date one month ahead, or 10 years ahead for "Do not show again". The rule answers
`'2099-12-31 23:59:59'` from a method, `answer_flexible_checkout_fields_notice_dismissed()`.

Not used:

- **`__return_true`.** `strtotime( true )` is `false`, which the gate reads as "never
  dismissed", so the notice would show
- **`get_hookable_instance_by_class_name()` on the plugin object.** All three
  `NoticeIntegration`s share the class. It returns the first one, and the wrapped notice is
  a private property, so it cannot pick out the wishlist notice and would risk the
  compatibility warning. The `$wp_filter` reader has the same problem, because it matches by
  class
- **Writing the options.** That would work, but a read-time answer leaves nothing behind
  and is undone by removing this plugin

`FlexibleWishlistReview::is_active()` also checks
`notice_flexible_wishlist_flexible-product-fields/flexible-product-fields.php`, so sibling
plugins share the dismissal. Flexible Product Fields is not in the vault, so whether its own
copy reads FCF's option is not verified. The rule only claims FCF.

**Renamed plugin directory.** The option name includes the basename. A site that installed
FCF into a different directory reads a different option, and the rule does nothing there.
Accepted: that is rare, and the failure is "nag still visible", never a broken site.

## Drift check

- `src/Notice/FlexibleWishlistReview.php`, `src/Notice/ReviewNotice.php`: the
  `NOTICE_OPTION_NAME` constants and the `$notice_date > $min_date` comparison. Unchanged
  from 4.1.8 (oldest in the vault) to 4.1.48
- `src/Plugin.php::init()`: a new `NoticeIntegration( new Notice\… )` line means a new
  notice to classify
- Debug log: on a dashboard load where a gate is read, it prints `flexible-checkout-fields:
  Answered notice_…_flexible-checkout-fields/flexible-checkout-fields.php as dismissed.`
  If the nag returns and that line is missing, the option name has changed

## Verification

Both notices were **confirmed suppressed on bench1 on 10 Dec 2026** with the WP_ADMIN harness (not an HTTP
capture). Setup was WooCommerce 11.3.1 and FCF 4.1.48 from the vault, with
`plugin_activation_flexible-checkout-fields/flexible-checkout-fields.php` backdated to
`2026-11-01`. Both gates need it: 1 day for the wishlist, 7 days for the review. The
harness set `PHP_SELF` to `/wp-admin/index.php`, ran `admin_init`, captured `admin_notices`,
and counted `data-notice-action` values:

| | `fcf_close_notice_flexible_wishlist` | `fcf_close_notice_review` |
|---|---|---|
| Before (bundled 1.57.0) | 1 | 1 |
| After (1.58.0) | 0 | 0 |

Both dismissal options were still absent from `wp_options` afterwards, so nothing was
written. The block-compatibility notice was not exercised on the bench: it needs the
settings page and a block checkout. The rule does not touch its gate, which reads no option.

The surface is the dashboard notice area only (`index.php`).

Also **live-confirmed by Paul on 10 Dec 2026** on the client site where the banner was
reported: deployed 1.58.0, and the Flexible Wishlist banner was gone.

## Additions to `headwall-nag-cleanup.php`: 1 rule, mechanism 1 (core's `pre_option_`)

```php
const FLEXIBLE_CHECKOUT_FIELDS_DISMISSAL_OPTIONS = [
	'notice_flexible_wishlist_flexible-checkout-fields/flexible-checkout-fields.php',
	'notice_review_flexible-checkout-fields/flexible-checkout-fields.php',
];
const FAR_FUTURE_DATE = '2099-12-31 23:59:59';

// In register_vendor_optouts():
foreach ( self::FLEXIBLE_CHECKOUT_FIELDS_DISMISSAL_OPTIONS as $dismissal_option ) {
	add_filter( 'pre_option_' . $dismissal_option, [ $this, 'answer_flexible_checkout_fields_notice_dismissed' ], 10, 2 );
}

public function answer_flexible_checkout_fields_notice_dismissed( $pre_option, string $option_name ) : string {
	$this->log( 'flexible-checkout-fields', 'Answered ' . $option_name . ' as dismissed.' );

	return self::FAR_FUTURE_DATE;
}
```
