# Autobute: Auto Image Attribute & Bulk Updater

- slug: `autobute-auto-image-attribute-bulk-updater`
- version analysed: `1.3.0`
- source: `/vault/backups/wordpress/plugins/autobute-auto-image-attribute-bulk-updater/autobute-auto-image-attribute-bulk-updater,1.3.0.zip`
- licensing: free (vendor DominoPress)
- Freemius bundled: no

## Analysis

Analysed on 6 Dec 2026 by Claude Code (Claude Opus 5).

Paul reported this from a client site: a large `#dominopress-promoter-notice` banner reading *"Resetify – The "Panic Button" for WordPress"*. Two notices are printed in the notice area of every admin screen, both through `admin_notices` from objects that are constructed and discarded at plugin load (`new Autobute_Promoter();`, `new Autobute_Insights();`). The first is DominoPress's rotating cross-sell (`includes/class-autobute-promoter.php`). The second is Autobute's usage-tracking opt-in ("Help us improve Autobute"). Both bail on a transient that their own dismiss button sets. This rule answers those transients through core's `pre_transient_` short-circuit, so nothing is written.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Two, both `admin_notices`: `Autobute_Promoter::display_promotion`, `Autobute_Insights::show_tracking_notice`. Multiline pass: none |
| Vendor opt-out filters | None. The plugin has no `apply_filters` calls at all |
| Vendor opt-out constants | `DOMINOPRESS_NOTICE_SHOWN`. This is the promoter's cross-plugin "one banner per page load" lock, not an opt-out, and it is not used (see below) |
| Dashboard widgets | None |
| Outbound calls from widgets | No widgets. `Autobute_Insights::send_event()` posts to `https://dominopress.com/api/woocommerce/events`. It sends only after an explicit "yes", and the payload includes `admin_email` |
| Freemius | Not bundled |

## Findings

| Item | Hook / widget ID | Verdict | Reason |
|---|---|---|---|
| DominoPress rotating cross-sell (`#dominopress-promoter-notice`) | `admin_notices` → `Autobute_Promoter::display_promotion` | suppress | Cross-sells other DominoPress plugins. It has no information about this site |
| Usage-tracking opt-in (`#autobute-insights-notice`) | `admin_notices` → `Autobute_Insights::show_tracking_notice` | suppress | Usage-tracking opt-in prompt |

## Deliberately left alone

- **"Important: … back up your website"** `notice-warning` on Settings → Autobute Bulk Updater. This is operational: the bulk updater rewrites Media Library attributes. It is also on the vendor's own screen.
- **"Other Life-Savers" button and the "Developed with ❤️ by Dominopress" footer** on the plugin's own Settings and Bulk Updater screens. These are the vendor's own screens, so they are out of scope by construction.
- **Tracking consent itself.** `autobute_insights_consent` is not answered. Answering `'no'` would overwrite a site owner who had chosen `'yes'`. Hiding the prompt is enough: with consent unset, every `send_event()` caller (`check_for_activation`, `track_update`, `autobute_deactivate`) bails. The one call with `$ignore_consent = true` is inside the "yes" branch of `handle_consent_ajax()`.

## Mechanism

- tier: 1 (vendor's own dismissal gate, answered through core's `pre_transient_{name}`)
- phase: file scope (`register_vendor_optouts()`, admin page requests only)
- vendor registers at: plugin file load. The constructors add `admin_notices` at the default priority
- instance reachable via: N/A. Both instances are discarded

Rejected routes:

- **`remove_discarded_instance_callback()`** (the `$wp_filter` reader). It would work, but each notice has its own dismissal gate, read nowhere else. Answering that gate reaches the same result without the reader and leaves the vendor's hooks untouched.
- **Defining `DOMINOPRESS_NOTICE_SHOWN`.** It would silence the promoter, and presumably every sibling's promoter too. But nobody debugging a site can undo a constant, so it breaks the "our hooks stay removable" rule. A sibling plugin that defines it without a `defined()` guard would also raise a warning. Autobute does guard it, but none of the siblings is in the vault, so the others cannot be checked.

Coverage beyond Autobute: the promoter's transient and its AJAX action (`dominopress_promoter_dismissed`, `dominopress_dismiss_promoter`) are named for the vendor, not the plugin, and the constant is a lock shared between plugins. So the promoter is evidently shared by every DominoPress plugin, and the one filter should reach all of them. That is **unverified**: none of ShopCentral, InsightPress, PricePress, ClaimPress, BundlePress, ShippingGuard, Redirect Master, DominoPost, Resetify, MaxLimits or DominoPilot is in the vault. Each sibling's own insights opt-in is presumably under its own transient name and is not covered.

## Drift check

In a new release, re-check `includes/class-autobute-promoter.php` `display_promotion()` for the `get_transient( 'dominopress_promoter_dismissed' )` gate. Re-check `Autobute_Insights::show_tracking_notice()` for `get_transient( 'autobute_insights_notice_dismissed' )`. If either gate becomes a `get_option()`, or moves to user meta, the filter stops matching without any error. When a sibling DominoPress plugin turns up in the vault, confirm it uses the same transient name.

## Verification

Both rules were **harness-confirmed on bench1** on 6 Dec 2026. These were not HTTP captures, because bench1 runs quick-2fa. The harness ran `wp --exec='define( "WP_ADMIN", true );' eval-file`, set user 1, and captured the output of `do_action( 'admin_notices' )`. Autobute 1.3.0 was installed from the vault, with `autobute_first_activated` backdated 4 days to open the promoter's 3-day delay.

| Run | `id="dominopress-promoter-notice"` | `id="autobute-insights-notice"` |
|---|---|---|
| before, bundled 1.55.0 | 1 | 1 |
| after, 1.57.0 | 0 | 0 |
| bundled 1.55.0 restored | 1 | 1 |

Afterwards, `autobute_insights_consent`, `dominopress_promoter_dismissed` and `autobute_insights_notice_dismissed` were all still unset. Nothing was written.

Paul **live-confirmed** the rules on 6 Dec 2026, on the client site where the banner was reported.

Time gates: the promoter waits 3 days from `autobute_first_activated`, and it needs at least one promoted plugin to be inactive. The insights prompt renders while `autobute_insights_consent` is absent, which is the state right after install.

- Negative check: the backup warning on `options-general.php?page=autobute-bulk-updater` must still render.

## Additions to `headwall-nag-cleanup.php`: two `pre_transient_` filters in `register_vendor_optouts()`

```php
add_filter( 'pre_transient_dominopress_promoter_dismissed', '__return_true' );
add_filter( 'pre_transient_autobute_insights_notice_dismissed', '__return_true' );
```
