# Kit (formerly ConvertKit)

- slug: `convertkit`
- version analysed: `3.5.4` (newest of 87 releases in the vault, oldest `2.4.9.1`)
- source: `/vault/backups/wordpress/plugins/convertkit/convertkit,3.5.4.zip`
- licensing: free (connects to a Kit account; paid Kit plans gate some features inside the plugin's own settings)
- Freemius bundled: no

## Analysis

Analysed on 29 Nov 2026 by Claude Code (Claude Opus 5).

Paul reported it from a client site: *"We'd be super grateful if you could spread the word
about Kit and give it a 5 star rating on WordPress?"*, with **Yes, leave review** and
**No, I'm having issues with Kit** buttons, in a
`<div class="notice notice-info is-dismissible review-convertkit">`. An inline script posts
`action: convertkit_dismiss_review` on any click.

That notice is the vendor's shared library class `ConvertKit_Review_Request`, bundled at
`vendor/convertkit/convertkit-wordpress-libraries/src/class-convertkit-review-request.php`.
It is the only promotional surface the plugin has. Every other notice the plugin prints
is operational.

### Search checklist

The vendor's own `vendor/convertkit/` library was searched as well as the plugin's code,
since that is where the nag lives. Composer's third-party packages were excluded.

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Four: `ConvertKit_Review_Request::maybe_display_review_request` (library), `ConvertKit_Admin_Notices::output`, `ConvertKit_Admin_Legacy_Resource_Notice::output_classic_editor_notice`, `ConvertKit_Broadcasts_Exporter::output_success_notice` |
| Multiline `add_action(` form | Only `wp_footer` and `convertkit_initialize_global` integration hooks. No notice hooks |
| `in_admin_header` / `admin_print_footer_scripts` | `ConvertKit_Admin_TinyMCE::output_quicktags_modal`, a functional editor modal template |
| Vendor opt-out filters | None for the review request. `convertkit_admin_notices_output_{notice}` builds the text of operational persistent notices and is not an opt-out |
| Vendor opt-out constants | None |
| Dashboard widgets | None |
| Outbound calls from widgets | No widgets. `wp_remote_post` only in `uninstall.php` (token revocation), reCAPTCHA and Cloudflare Turnstile verification |
| Freemius | Not bundled |

## Findings

| Item | Hook | Verdict | Reason |
|---|---|---|---|
| Review request | `admin_notices` 10 → `ConvertKit_Review_Request::maybe_display_review_request` | **suppress** (`pre_option_convertkit-review-dismissed`) | Review begging. Queued by `request_review()` when the site owner first saves settings, a post's Kit settings or a block, then shown 3 days later on every admin screen |

## Deliberately left alone

### `ConvertKit_Admin_Notices::output`: persistent operational notices

Renders the `convertkit-admin-notices` option store as `notice-error`. Known entries:
`authorization_failed` (*"Kit: Authorization failed. Please connect your Kit account."*),
and the `litespeed_cache`, `w3_total_cache` and `wp_super_cache` notices from
`ConvertKit_Admin_Cache_Plugins` (*"Kit: Member Content: Please add … Failing to do so
will result in errors."*). All are true and actionable. Keep.

### `ConvertKit_Admin_Legacy_Resource_Notice`: migration warning

On a classic-editor post screen, *"The Kit settings for this post reference legacy
resources. They still work, but should be migrated"*. A data migration prompt. Keep.

### `ConvertKit_Broadcasts_Exporter::output_success_notice`

The result of an action the site owner just took. Keep.

### Setup wizard redirect

`ConvertKit_Admin_Setup_Wizard_Plugin::maybe_redirect_to_setup_screen` redirects once after
activation, gated on a 30-second transient. It is onboarding, not a notice. Left alone.

### MCP section "upgrade required" message

`ConvertKit_Admin_Section_MCP::output_upgrade_required_message` is on the vendor's own
settings screen. Out of scope by construction.

### Unhooking the review request: not used

The instance is held in `WP_ConvertKit::$classes['review_request']`, which is **private**.
The only accessor is `WP_ConvertKit()->get_class( 'review_request' )`, and `get_class()`
calls `wp_die()` on any `is_admin()` request when the key is missing. If a future release
renames or drops the key, a rule calling it would put a "Kit Error" die screen on every
admin page. That is the one outcome this project must never cause, so the accessor is not
used, not even behind an `isset` (there is no public way to test for the key first).

The `$wp_filter` reader would work, matching `ConvertKit_Review_Request`, but it is the
last resort, and core's `pre_option_` short-circuit over the vendor's own dismissal gate
gets the same result without it.

### The `convertkit-review-request` option and the dismiss AJAX handler

`request_review()` still writes the future timestamp to `convertkit-review-request`, and
`wp_ajax_convertkit_dismiss_review` stays registered. Neither shows anything, and with the
notice suppressed nothing calls the handler.

## Mechanism

- tier: core filter over the vendor's own gate (the `‡` group in `INDEX.md`, alongside Goal Tracker)
- phase: file scope, in `register_vendor_optouts()`
- vendor registers at: `WP_ConvertKit::initialize_global()`, on `init` @ 1, constructs
  `new ConvertKit_Review_Request( 'Kit', 'convertkit', CONVERTKIT_PLUGIN_PATH )`, whose
  constructor adds `maybe_display_review_request` to `admin_notices` at the default priority
- gate: `maybe_display_review_request()` (library line 95) returns early on
  `$this->dismissed_review()` (line 113), which is
  `return get_option( $this->plugin_slug . '-review-dismissed' );` (line 252). A plain
  truthiness test, so `__return_true` skips the include of `views/review-request.php`
- the option is written only by `dismiss_review()` (line 234) and read only by
  `dismissed_review()`. It appears on no settings screen, so a forced answer cannot be
  written back through a form
- nothing is written. Removing this plugin restores the vendor's own state exactly
- instance reachable via: N/A, see above

The option name is built from the slug passed to the constructor. Other Kit plugins that
bundle the same library (none are in the vault) would pass their own slug and are not
covered by this rule.

## Drift check

- `includes/class-wp-convertkit.php`, `initialize_global()`: confirm the slug argument to
  `new ConvertKit_Review_Request(` is still `'convertkit'`. Checked in every sixth release
  from 2.4.9.1 to 3.5.4; unchanged (the name argument changed from `'ConvertKit'` to `'Kit'`
  at 2.6.x, which does not affect the option)
- `vendor/convertkit/convertkit-wordpress-libraries/src/class-convertkit-review-request.php`:
  confirm `dismissed_review()` is still a truthiness read of `{slug}-review-dismissed`, and
  still the first gate in front of the include after the capability and multisite checks
- If the nag returns, diff those two lines first. A renamed option fails silently: the
  filter answers an option nobody reads

## Verification

- **Review request**: **confirmed** by Paul on bench1, 29 Nov 2026. It was rendering before
  1.54.0 was deployed and was gone after reloading the admin. To reproduce it, it needs `convertkit-review-request` set to
  a timestamp in the past (backdate it on a bench; it is set by saving the plugin's
  settings), `convertkit-review-dismissed` unset, a user with `activate_plugins`, and a
  single-site install (the class bails on multisite). Probe: `class="notice notice-info
  is-dismissible review-convertkit"`, count of `review-convertkit` before and after
- Negative check: `notice notice-error` from `ConvertKit_Admin_Notices` must still render
  when `convertkit-admin-notices` holds `authorization_failed`

## Additions to `headwall-nag-cleanup.php` (1.54.0)

```php
// register_vendor_optouts()
add_filter( 'pre_option_convertkit-review-dismissed', '__return_true' );
```
