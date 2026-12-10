# Fonts Plugin | Use Google Fonts, Adobe Fonts or Upload Fonts

- slug: `olympus-google-fonts`
- version analysed: `4.2.3`
- source: **not in the vault** (10 Dec 2026). `https://downloads.wordpress.org/plugin/olympus-google-fonts.latest-stable.zip`, downloaded 10 Dec 2026, which unpacked as 4.2.3
- licensing: freemium (Fonts Plugin Pro is a separate plugin, `google-fonts-pro`, not in the vault)
- Freemius bundled: no

## Analysis

Analysed on 10 Dec 2026 by Claude Code (Claude Opus 5.5).

Paul reported the **"Typography News from Fonts Plugin"** dashboard widget from a client site.
The plugin has two promotional surfaces outside its own screens: that widget, and a
**"Are you enjoying using Google Fonts?"** review request on every admin screen from a week
after install. Both are suppressed. The one other notice, a dismissible "Thank you for
installing… Configure your fonts here" welcome, is kept.

The widget is **static**. Its four items are hard-coded in
`OGF_Dashboard_Widget::display_rss_dashboard_widget()`, dated 2019 and 2020, so despite the
`rss` naming there is no feed fetch and no outbound request. The rule removes clutter only.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Two: `OGF_Notifications::display_admin_notice` (review request, added from `admin_init` once the time gate passes) and `OGF_Welcome::display_admin_notice` (welcome). Multiline pass: no notice hooks |
| Vendor opt-out filters | `ogf_show_news`, in `OGF_Dashboard_Widget::show_widget()`. **Dead**: `show_widget()` is never called, so the filter does nothing |
| Vendor opt-out constants | None |
| Dashboard widgets | One: `ogf-rss-feed`, `normal` context, default priority, from `wp_dashboard_setup` 10 |
| Outbound calls from widgets | None. Items are hard-coded. Other outbound calls are operational: Google Fonts CSS (`OGF_Fonts::get_remote_url_contents()`), Adobe Fonts kit API with the site owner's own token (`OGF_Typekit`) |
| Freemius | Not bundled |

## Findings

| Item | Hook / widget ID | Verdict | Reason |
|---|---|---|---|
| "Typography News from Fonts Plugin" | widget `ogf-rss-feed`, `normal` | **suppress** | Four vendor blog links. Nothing about the site |
| "Are you enjoying using Google Fonts?" review request | `admin_notices` 10 → `OGF_Notifications::display_admin_notice`, on every admin screen | **suppress** | Pure review begging, "You have been using … for N weeks". Loads its icon from `ps.w.org` in the browser |
| "Thank you for installing… Configure your fonts here" | `admin_notices` 10 → `OGF_Welcome::display_admin_notice` | keep | See below |

## Deliberately left alone

- **The welcome notice** (`data-notice="ogf-welcome"`). It names no paid product, links only
  to the Customizer panel where the plugin is configured, and is dismissible. The same call as
  Autoptimize's install notice (`docs/plugins/autoptimize.md`). Ambiguous at worst, so kept.
- **The "Upgrade to Pro" plugin-row action link** (`plugin_action_links_…`). Plugin list row,
  out of scope, as for Novamira.
- **The Fonts Plugin admin page** (`toplevel_page_fonts-plugin`): the "Upgrade to Fonts Plugin
  Pro" box, PRO badges and upgrade modal, and the "Send My Guide!" newsletter form that posts
  to `fontsplugin.email/subscribe`. The vendor's own screen, out of scope by construction. The
  page also runs `remove_all_actions( 'admin_notices' )` on itself; that is the vendor's
  choice on its own screen and affects nothing elsewhere.
- **Customizer upsell controls** (`OGF_Customize_Upsell_Control`). Vendor's own settings UI.
- **The activation redirect** to `admin.php?page=fonts-plugin` (`ogf_redirect()`). One-time,
  onboarding.
- **Licence and Pro checks** (`ogf_is_pro_active()`, `ogf_block_unlicensed_pro()`, the
  "Please add your Fonts Plugin Pro license key" message). Operational licence state.
- **Disabling the core Font Library UI** (`OGF_Font_Library`). A behaviour of the plugin, not
  a nag.

## Mechanism

### Widget — mechanism 3

- tier: 3 (dashboard widget), an entry in `PROMOTIONAL_DASHBOARD_WIDGETS`
- phase: `wp_dashboard_setup` at `LATE_PRIORITY`
- vendor registers at: `wp_dashboard_setup` 10, from `new OGF_Dashboard_Widget()` at the
  bottom of `includes/class-ogf-dashboard-widget.php`, required from `init` (`ogf_initiate()`)
- instance reachable via: N/A
- **not used: `ogf_show_news`**. It looks like the vendor's opt-out and is the first thing the
  checklist finds, but it is read only in `show_widget()`, which nothing calls.
  `add_filter( 'ogf_show_news', '__return_false' )` would register and remove nothing.

### Review request — core's `pre_site_option_` over the vendor's own flag

- tier: 1-style, core's short-circuit over the vendor's dismissal flag, as for Goal Tracker and Kit
- phase: file scope, in `register_vendor_optouts()`
- vendor registers at: `OGF_Notifications::__construct()` adds `check_installation_date` to
  `admin_init` 10; that adds `display_admin_notice` to `admin_notices` when
  `time() - ogf_activation_date > WEEK_IN_SECONDS`. The object is constructed and discarded at
  the bottom of `includes/class-ogf-notifications.php`
- instance reachable via: not reachable, and not needed
- the gate: `if ( ! get_site_option( 'ogf_no_bug' ) || false === get_site_option( 'ogf_no_bug' ) )`.
  `ogf_no_bug` is the "No thanks / I already have" flag written by `set_no_bug()`, read nowhere
  else and shown on no settings screen. Answering `true` skips the whole branch, including the
  `add_site_option( 'ogf_activation_date' )` write
- **`pre_site_option_`, not `pre_option_`**: the vendor reads it through `get_site_option()`,
  which on single site still goes through `get_network_option()` and its
  `pre_site_option_{$option}` filter. `pre_option_ogf_no_bug` is never consulted
- not used: the `$wp_filter` reader on `admin_init` for `OGF_Notifications::check_installation_date`.
  It would work, but the flag is simpler and needs no new reader use
- not used: the `is_plugin_active( 'google-fonts-pro/google-fonts-pro.php' )` bail in the
  renderer. Faking another plugin as active would mislead every other check on the site

## Drift check

- `includes/class-ogf-dashboard-widget.php`: the widget id `ogf-rss-feed` and its context. If
  `show_widget()` is ever wired up, `ogf_show_news` becomes usable; the widget rule still works
- `includes/class-ogf-notifications.php`: `nobug_option = $this->slug . '_no_bug'` with slug
  `ogf`, and that `check_installation_date()` still reads it through `get_site_option()`. A
  switch to `get_option()` would silently drop the rule
- A new class in `includes/` hooked to `admin_notices`

## Verification

Harness on bench1, 10 Dec 2026, `wp --exec='define( "WP_ADMIN", true );' eval-file`, as user 1,
current screen `dashboard`. bench1's bundled copy (`mu-plugins/headwall-hosting/`, 1.57.0)
served as the "before", and 1.59.0 was copied over it for the "after", then restored
byte-for-byte (sha256 `a14c4532…`). `ogf_activation_date` was backdated 30 days to open the
week gate. The harness calls the discarded `OGF_Notifications::check_installation_date` from
`$wp_filter['admin_init']`, then captures `do_action( 'admin_notices' )`.

| Probe | Before (1.57.0) | After (1.59.0) |
|---|---|---|
| `$wp_meta_boxes['dashboard']['normal']['core']['ogf-rss-feed']` | registered | `false` |
| `class="notice updated ogf-notice"` | 1 | 0 |
| `data-notice="ogf-welcome"` (negative check) | 1 | 1 |
| `ogf_no_bug` row in `wp_options` | absent | absent |

- **Widget: Confirmed (harness).** Debug log: *Removed dashboard widget "ogf-rss-feed"*.
- **Review request: Confirmed (harness).** Nothing written.
- **Widget: Confirmed live**, 10 Dec 2026. Paul deployed 1.59.0 to the client site where it
  was reported, and the widget was gone.
- The review request has not been observed live; it is harness-confirmed only.

bench1 left clean: plugin deleted, `ogf_activation_date` and `ogf_font_counts_fixed` removed,
snapshot diff of tables, options and cron empty.

## Additions to `headwall-nag-cleanup.php`: widget `ogf-rss-feed`, review request via `pre_site_option_ogf_no_bug`

```php
// In PROMOTIONAL_DASHBOARD_WIDGETS:
[
	// The vendor's ogf_show_news filter is dead: show_widget() is never called. Not used.
	'widget_id' => 'ogf-rss-feed',
	'context'   => 'normal',
	'vendor'    => 'Fonts Plugin (olympus-google-fonts) 4.2.3',
	'reason'    => 'Typography News from Fonts Plugin; four hard-coded fontsplugin.com blog links',
],

// In register_vendor_optouts():
add_filter( 'pre_site_option_ogf_no_bug', '__return_true' );
```
