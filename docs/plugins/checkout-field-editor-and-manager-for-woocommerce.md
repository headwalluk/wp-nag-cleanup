# Checkout Field Editor and Manager for WooCommerce (and the shared Acowebs newsletter form)

- slug: `checkout-field-editor-and-manager-for-woocommerce`
- version analysed: `3.0.11` (vault holds 2.2.22 to 3.0.11)
- source: `/vault/backups/wordpress/plugins/<slug>/<slug>,<version>.zip`
- licensing: freemium (Acowebs sells a separate PRO plugin, not in the vault)
- Freemius bundled: no

Two sibling Acowebs plugins carry the same newsletter form and are covered by the same rule.
Their notice callbacks were read too, so this document also covers:

- `aco-woo-dynamic-pricing` `5.1.3` (Dynamic Pricing With Discount Rules)
- `woo-custom-product-addons` `3.1.13` (Product Addons for WooCommerce)

## Analysis

Analysed on 14 Dec 2026 by Claude Code (Claude Opus 5.5).

Paul reported a large newsletter sign-up form in the dashboard notice area of a client site:
"Get new Acowebs plugins and features first", with name, phone and email fields. It is
`Acowebs_Feedback_Optin::render_notice()` in `includes/class-acowebs-feedback-optin.php`, new
in 3.0.9. Nothing delays it: it shows to every `manage_options` user on the dashboard from the
first load after the update, until that user dismisses it.

The plugin also has an older review request, "please do rate us on WordPress", on the
dashboard and on its own screen from the day after install. It is in every vault version.

Both have a vendor-owned dismissal flag with no other use. The rule answers each flag at read.
Nothing is written.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Two: `Acowebs_Feedback_Optin::render_notice` (static) and `AWCFE_Backend::awcfe_admin_notices` |
| Multiline `add_action(` form | None |
| `in_admin_header` / `admin_print_footer_scripts` | None. `admin_footer` prints the deactivation feedback popup, on `plugins.php` only |
| Vendor opt-out filters | None. `acowebs_feedback_api_url` and `acowebs_feedback_optin_meta` change where and what the form sends, not whether it shows |
| Vendor opt-out constants | None. `ACOWEBS_FEEDBACK_API` is the API address |
| Dashboard widgets | None |
| Outbound calls from widgets | No widgets. `wp_remote_post()` goes to `https://audience.acowebs.com/v1/subscribe` and `/v1/deactivation`, only after the user clicks Subscribe or Send |
| Freemius | Not bundled |

## Findings

| Item | Hook / callback | Verdict | Reason |
|---|---|---|---|
| Newsletter sign-up form (`data-acofb="newsletter"`) | `admin_notices` 10 → `Acowebs_Feedback_Optin::render_notice` | **suppress** | Newsletter sign-up, no operational content |
| Review request (`id="awcfe_notice"`) | `admin_notices` 10 → `AWCFE_Backend::awcfe_admin_notices` | **suppress** | Review begging. The callback prints nothing else |
| Dynamic Pricing and Product Addons: the same newsletter form | `Acowebs_Feedback_Optin::render_notice`; `Acowebs\WCPA\Free\Feedback::render_notice` | **suppress** (same rule) | Same form, same dismissal flag |
| Deactivation feedback popup | `admin_footer` → `awcfe_deactivation_form` | keep | Opens only when the user deactivates the plugin. Not in the notice area |

## Deliberately left alone

In Checkout Field Editor itself, only the deactivation popup.

In **Dynamic Pricing 5.1.3**, all operational:

- `wdpAdminNotice`: "please enable coupons" (the plugin applies discounts through virtual
  coupons) and the plain-permalinks warning
- `coupon_code_conflict_notice`: a real coupon has the same code as the plugin's virtual one
- The "Pro is active, so the free version is paused" notice (a closure)

In **Product Addons 3.1.13**, all operational:

- `wcpa_fail_php_version`, `wcpa_fail_wp_version`, and the `Requirements::admin_notice` PHP/WordPress/WooCommerce
  version warning, which has its own separate dismissal meta
- `notice_need_woocommerce`

The rule answers one user meta key, which none of these reads.

`woo-custom-product-addons-pro` 5.1.0 does not carry the newsletter form. Its notices are
version, missing-WooCommerce and "free version also running" warnings, so it needs no rule.

## Mechanism

- tier: 1, answering the vendor's own dismissal flags through core's short-circuit filters
- phase: file scope, in `register_vendor_optouts()`
- vendor registers at: file scope of `start.php` (both callbacks)
- instance reachable via: N/A, nothing is unhooked

**Newsletter: `get_user_metadata` → `acowebs_optin_done`.** The vendor documents this key as
shared by every Acowebs plugin ("Do NOT rename the class, the AJAX actions, the nonce or the
user-meta key"). `plugin_to_show()` bails on a truthy value, and both the notice and its
stylesheet go through it. Product Addons' `notice_due()` tests the same key before it writes
its `wcpa_feedback_since` option, so that write does not happen either.

**Review: `pre_option_awcfe_rate_us` → `__return_true`.** The gate is
`get_option(...) === false || get_option(...) == ''`. `true` passes neither test. Nothing else
reads the option. The vendor's small click handler for the notice still prints in
`admin_head`, and has nothing to bind to.

Routes not used:

- **`remove_action()` on `Acowebs_Feedback_Optin::render_notice`.** It is a static callback and
  would work. Product Addons renders the form from a different, namespaced class, so it would
  need one rule per plugin, and it leaves the stylesheet loading
- **`remove_action()` on `AWCFE_Backend::instance()`.** The instance is reachable, but
  `instance()` constructs the object if it does not exist, and the flag is simpler
- **`acowebs_feedback_api_url`.** Shared with the deactivation feedback, and hides nothing

**Effect on the vendor's own screens.** Dynamic Pricing and Product Addons also print the form
in the notice area of their own screens, and it goes from there too. No settings, locked panel
or upgrade tab reads the flag.

## Drift check

- `includes/class-acowebs-feedback-optin.php`: `META_KEY` is still `acowebs_optin_done`, and
  `plugin_to_show()` still tests it (class version 1.3.0)
- `woo-custom-product-addons/includes/backend/feedback.php`: `OPTIN_META` and `notice_due()`
- `includes/class-awcfe-backend.php::awcfe_admin_notices()`: the `awcfe_rate_us` comparison. A
  change to a timestamp or a strict `'yes'` test would stop `true` from working
- First vault versions with the newsletter key: Checkout Field Editor 3.0.9, Dynamic Pricing
  5.1.2, Product Addons 3.1.10
- Debug log: `acowebs: Answered acowebs_optin_done as dismissed.` on a dashboard load. If the
  form returns and that line is missing, the key has changed. The review rule logs nothing,
  because the callback is core's

## Verification

All rules below were **confirmed** on bench1 on 14 Dec 2026 with the WP_ADMIN harness (not an
HTTP capture: quick-2fa is active there). WooCommerce 11.3.2 and the three plugins came from
the vault. The harness ran `admin_init`, `admin_enqueue_scripts` and `admin_notices` as an
administrator. Gates opened on the bench: `awcfe_install_date` set to `01-11-2026` (needs 1
day) and `wcpa_feedback_since` backdated 30 days (needs 14).

| Screen | Probe | Before (1.60.0) | After (1.62.0) |
|---|---|---|---|
| `dashboard` | `data-acofb="newsletter"` | 1 | 0 |
| `dashboard` | `id="awcfe_notice"` | 1 | 0 |
| `toplevel_page_awdp_admin_ui` (Dynamic Pricing) | `data-acofb="newsletter"` | 1 | 0 |
| `toplevel_page_wcpa-admin-ui` (Product Addons) | `data-acofb="newsletter"` | 1 | 0 |
| all three | `acowebs-feedback-ui` stylesheet enqueued | yes | no |
| all three | "please enable coupons" warning (negative check) | 1 | 1 |

- The form and the review request both came back when the old build was restored
- `acowebs_optin_done` and `awcfe_rate_us` were both absent from the database afterwards
- The review request on the plugin's own screen (`woocommerce_page_awcfe_admin_ui`) was not
  captured. It is the same callback behind the same gate
- **Newsletter form: also live-confirmed by Paul on 14 Dec 2026**, gone from the client site
  where it was reported. The review request was not mentioned, so it stays harness-confirmed only

## Additions to `headwall-nag-cleanup.php` (1.62.0)

```php
const ACOWEBS_NEWSLETTER_DISMISS_META = 'acowebs_optin_done';

// In register_vendor_optouts():
add_filter( 'get_user_metadata', [ $this, 'answer_acowebs_newsletter_dismissed' ], 10, 3 );
add_filter( 'pre_option_awcfe_rate_us', '__return_true' );

public function answer_acowebs_newsletter_dismissed( $meta_value, $user_id, $meta_key ) {
	if ( null === $meta_value && self::ACOWEBS_NEWSLETTER_DISMISS_META === $meta_key ) {
		$meta_value = [ true ];
		$this->log( 'acowebs', 'Answered ' . $meta_key . ' as dismissed.' );
	}

	return $meta_value;
}
```
