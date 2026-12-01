# ECS - Ele Custom Skin for Elementor

- slug: `ele-custom-skin`
- version analysed: `4.3.16` (released 30 Nov 2026; newest in the vault is `4.3.15`, 26 releases from `3.1.9`)
- source: `https://downloads.wordpress.org/plugin/ele-custom-skin.4.3.16.zip`, downloaded 1 Dec 2026, because the notice first ships in 4.3.16 and the vault had not picked it up yet
- licensing: freemium (ECS Pro is a separate plugin, detected by the `ELECSP_VER` constant)
- Freemius bundled: no

## Analysis

Analysed on 1 Dec 2026 by Claude Code (Claude Opus 5).

Paul reported it from a client site: *"Talk to WordPress. Let your AI do the work. Undo anytime."*,
an advert for the vendor's other plugin AICOM, in a `<div class="notice notice-info ecs-aicom-notice">`
with **Connect Your AI** and **No thanks** buttons. It is `ECS_AICOM_Promo`, new in 4.3.16
(`admin/class-ecs-aicom-promo.php`), shown on the Dashboard, Plugins and ECS License screens to
anyone with `install_plugins` until they dismiss it or activate AICOM.

The analysis also found an older nag: *"Ele Custom Skin PRO is out. Check it out! Get it now!"*,
from the legacy 3.x code in `includes/pro-features.php`. It shows on every admin screen, to
administrators without Pro, but only where the ECS Legacy module is active. That module is on by
default for sites that upgraded from 3.x and off for new installs, and it has been in every
release in the vault.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | Four: `ECS_AICOM_Promo::render_notice` (`admin_notices` and `network_admin_notices`), `ecs_admin_notice` (legacy PRO banner), `Ecs_Notice::admin_notice` (remote notifications), and the "requires Elementor" closure in `ecs_init()` |
| Multiline `add_action(` form | Elementor control-injection hooks only. No notice hooks |
| `in_admin_header` / `admin_print_footer_scripts` | None |
| Vendor opt-out filters | None |
| Vendor opt-out constants | None. `ELECSP_VER` silences the legacy PRO banner, but it is the Pro plugin's own version constant, and defining it fakes Pro |
| Dashboard widgets | None |
| Outbound calls from widgets | No widgets. `ecs_data_get()` calls `wp_remote_get()`, but its URL is hard-coded to `''`, so it returns before any request is made (see below) |
| Freemius | Not bundled |

## Findings

| Item | Hook | Verdict | Reason |
|---|---|---|---|
| AICOM cross-sell | `admin_notices` / `network_admin_notices` 10 → `ECS_AICOM_Promo::render_notice` | **suppress** (`get_user_metadata` answering `ecs_aicom_notice_dismissed`) | Cross-selling another product from the same vendor |
| "Ele Custom Skin PRO is out" | `admin_notices` 10 → `ecs_admin_notice` | **suppress** (`remove_action`) | A generic "upgrade to Pro" banner, on every admin screen |

## Deliberately left alone

### AICOM banner on ECS → Modules

`ECS_AICOM_Promo::render_banner()` is called from the vendor's own Modules page view
(`admin/views/modules-page.php`). It reads no dismissal flag. It is on a vendor screen, so
it is out of scope by construction.

### Modules page: AICOM and Clautron cards

The Modules page lists the vendor's other plugins as cards. Again, a vendor screen.

### "ECS - Ele Custom Skin requires Elementor" notice

This is an anonymous closure in `ecs_init()`. It is operational, so it stays. Note that it is
effectively unreachable: `ecs_init` is itself hooked to `elementor/init`, which never fires
when Elementor is missing, so the closure is never registered. That is the vendor's bug.

### `Ecs_Notice` remote notifications (`includes/ecs-notices.php`)

`ecs_check_for_notification()` (on `init`, from the legacy module) builds notices from a feed
cached in the user meta `ecs_notification_data`. `ecs_load_notifications()` sets `$url=''`, and
`ecs_data_get()` returns `false` for an empty URL, so nothing is fetched. This was already the
case in 3.1.9, the oldest release in the vault. A site could only show one of these if older
user meta was left over from before that, with a date window still open. That is dead in
practice, and the mechanism is a generic message store that could carry anything, so no rule.

### "Go Pro" plugin action link and the "Video Tutorial" row meta

These are on the Plugins list rows, not in the notice area.

### License page error and Modules page success notices

These are results of actions the site owner just took, on the vendor's own screens. Keep.

### Unhooking `ECS_AICOM_Promo::render_notice`: not used

`ECS_Core::__construct()` calls `new ECS_AICOM_Promo();` and keeps no reference, so
`remove_action()` cannot name it. The `$wp_filter` reader would work, but it is the last
resort, and the vendor's own dismissal gate can be reached through core's filter.

## Mechanism

- **AICOM cross-sell**
  - tier: core filter over the vendor's own gate (the `‡` group in `INDEX.md`, alongside Dynamic Visibility)
  - phase: file scope, in `register_vendor_optouts()`; `get_user_metadata` at 10, 3 args
  - vendor registers at: `ECS_Core::instance()` on `elementor/init`, when `is_admin()`
  - gate: `render_notice()` and `enqueue_assets()` both test `self::notice_dismissed()`, which is
    `(bool) get_user_meta( get_current_user_id(), 'ecs_aicom_notice_dismissed', true )`. The
    answer is `[ true ]`, which core unwraps for a single read. Because `enqueue_assets()` reads the
    same gate, the `ecs-aicom-promo` stylesheet and the thickbox enqueue go too
  - the meta is written only by `handle_dismiss()`. Nothing is written by this rule
  - instance reachable via: N/A, it is discarded
- **Legacy PRO banner**
  - tier: 2
  - phase: `admin_init` @ `LATE_PRIORITY`, in `unhook_vendor_notices()`
  - vendor registers at: file scope of `includes/pro-features.php`, which
    `ECS_Legacy_Module::boot()` requires. That runs synchronously from `ECS_Modules_Manager::__construct()`
    inside `elementor/init`
  - instance reachable via: N/A, it is a named function

## Drift check

- `admin/class-ecs-aicom-promo.php`: confirm `DISMISS_META` is still `'ecs_aicom_notice_dismissed'`
  and `notice_dismissed()` is still a single truthiness read. A renamed key fails silently: the
  filter answers a key nobody reads, and the debug log shows nothing for it
- `includes/pro-features.php`: confirm `add_action('admin_notices', 'ecs_admin_notice');` is unchanged.
  If the legacy module is removed (the vendor says it will be, in a future major version), that
  rule goes quiet. That is harmless
- If the vendor promotes another product in the same way, it will be a new class with its own meta key

## Verification

Both rules were checked by **harness** on bench1, 1 Dec 2026: `wp --exec='define("WP_ADMIN", true);'
eval-file`, as user 4, with `set_current_screen( 'dashboard' )`, `do_action( 'admin_init' )` and the
output of `admin_notices` captured. This is not an HTTP capture. Elementor 4.4.2 and ECS 4.3.16 were
installed, and `legacy` was added to `ecs_active_modules`, as on a site upgraded from 3.x.
The 1.55.0 build was copied over the bundled `mu-plugins/headwall-hosting/` copy and restored afterwards.

| Probe | 1.54.0 | 1.55.0 |
|---|---|---|
| `ecs-aicom-notice"` in output | 1 | 0 |
| `dudaster.com/ecs-pro` in output (two links in one notice) | 2 | 0 |
| `has_action( 'admin_notices', 'ecs_admin_notice' )` | 10 | false |
| `ecs-aicom-promo` stylesheet enqueued | true | false |
| `ecs_aicom_notice_dismissed` rows in `wp_usermeta` | 0 | 0 |

- **AICOM cross-sell**: **confirmed** live by Paul on the client site where it was reported, 1 Dec 2026,
  with the 1.55.0 build. Also harness-confirmed on bench1
- **Legacy PRO banner**: harness-confirmed. Not yet seen gone on a live HTTP request
- No negative check was possible: the plugin's only notice-area operational notice cannot render (see above)
- Elementor's own uninstaller fatalled on bench1 (`core/logger/manager.php:41`). Its residue
  (`wp_e_events`, 14 options, the Default Kit post, `uploads/elementor/`) was removed by hand, and
  the table, option and cron snapshots diffed clean

## Additions to `headwall-nag-cleanup.php` (1.55.0)

```php
// register_vendor_optouts()
add_filter( 'get_user_metadata', [ $this, 'answer_ele_custom_skin_aicom_dismissed' ], 10, 3 );

// unhook_vendor_notices() → unhook_ele_custom_skin_pro_notice()
remove_action( 'admin_notices', 'ecs_admin_notice' );
```
