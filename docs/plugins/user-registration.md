# User Registration & Membership (WPEverest), and the ThemeGrill SDK

- slug: `user-registration`
- version analysed: `5.3.5` (ThemeGrill SDK `1.0.7`), and `5.3.4` (SDK `1.0.6`)
- source: 5.3.5 from `https://downloads.wordpress.org/plugin/user-registration.5.3.5.zip`, because
  the vault stopped at 5.3.4 on the day. 5.3.4 from
  `/vault/backups/wordpress/plugins/user-registration/user-registration,5.3.4.zip`
- licensing: freemium (the Pro version is a separate plugin, `user-registration-pro`, not in the vault)
- Freemius bundled: no. The SDK reads Freemius only to look up other ThemeGrill licences

## Analysis

Analysed on 15 Dec 2026 by Claude Code (Claude Opus 5.5), from a "Christmas & New Year Sale"
notice Paul reported on a client site.

The sale notice comes from a shared vendor library, `vendor/themegrill/themegrill-sdk`, not from
the plugin itself. SDK 1.0.7 added the Christmas event on top of Black Friday. The plugin adds its
own review requests, a survey request and a paid-addon cross-sell. The rest of its notices are
operational.

**The trap:** from SDK 1.0.7, the same notice is also a licence notice. When a ThemeGrill Pro
product on the site has no active licence, the title becomes "X isn't getting updates" and the
text says security fixes are being missed. That wording stays.

The newest vault release of every plugin was searched for `themegrill-sdk/`: only
`user-registration` bundles it. The SDK's own code names Everest Forms, ColorMag, Zakra, BlockArt
and Magazine Blocks, so the rule should cover those too, but none has been tested.

### Search checklist

| Pass | Result |
|---|---|
| `admin_notices` / `network_admin_notices` / `all_admin_notices` registrations | About 30, nearly all operational. Promotional: SDK `Announcements::black_friday_notice_render`, `UR_Admin_Notices::render_custom_notices` (mixed), `UR_Admin_User_List_Manager::user_registration_non_urm_users_notices` |
| Vendor opt-out filters | **`themegrill_sdk_holiday_data`**, documented in-code as "Return an empty array to hide it". **`themegrill_sdk_blackfriday_data`**, same shape. **`user_registration_custom_notices`**, the notice list |
| Vendor opt-out constants | None |
| Dashboard widgets | 1: `user_registration_dashboard_status`, real registration counts |
| Outbound calls from widgets | None |
| Freemius | Not bundled |

## Findings

| Item | Hook / id | Verdict | Reason |
|---|---|---|---|
| "Christmas & New Year Sale" (14 Dec to 6 Jan) | `admin_notices` 10, `data-event-slug="holiday"` | **suppress** | Seasonal sale |
| "Black Friday Sale" (Monday of Black Friday week, 11 days) | same callback, `data-event-slug="black_friday"` | **suppress** | Seasonal sale |
| "X isn't getting updates" | same callback, link marked `utm_term=unlicensed` | keep | Licence notice. True and actionable |
| Review request, 20+ registrations | `ur_20_user_registered_review_notice` | **suppress** | Review begging |
| Review request, under 20 registrations | `ur_early_review_notice` | **suppress** | Review begging |
| "Plugin Survey" | `ur_survey_form` | **suppress** | Vendor feedback request |
| Usage-tracking opt-in, 3.3.0 to 4.4.9 | `ur_allow_usage` | **suppress** | Tracking opt-in. Commented out since 5.0.2 |
| "Use the Profile Connect addon" | `data-notice-id="non_urm_users_notice"` | **suppress** | Addon cross-sell. The user count in it is the pitch, not a problem to fix |

## Deliberately left alone

- **The unlicensed-product wording of the sale notice**, as above. It also ends with a sales line
  for the running sale, and stays anyway
- `ur_email_send_failed` ("emails … not delivered") and `ur_spam_users_detected` ("Unusual User
  Registrations Detected"). Both share the `user_registration_custom_notices` list with the review
  requests, which is why entries are removed by id
- `registration_disabled_notice`, `php_deprecation_notice`, `select_my_account`,
  `membership_group_conflict`, `install`, `continue_setup_wizard`: configuration state
- `user_registration_upgrade_to_pro_notice` (`in_admin_header`): registered only with Pro active,
  and is about licence activation and out-of-date addons
- Licence errors, addon install results, cache-plugin warnings, PayPal and subscription
  cancellation results, pending-user approvals, "free version not needed"
- The `user_registration_dashboard_status` widget
- The SDK's `Notification` module. It is hooked, but nothing reaches it: it reads
  `themeGrill_sdk_registered_notifications` while `Logger` adds to
  `themegrill_sdk_registered_notifications`, and filter names are case-sensitive. If the vendor
  fixes the case, a tracking opt-in notice will start to appear
- The Formbricks survey on the plugin's own screens, drawn in the browser

**Not a notice, recorded for reference.** The SDK's `Logger` is on by default here, with no opt-in.
`is_logger_active()` defaults to `yes` unless the plugin header says `WordPress Available: yes`,
and this one does not. A cron event, `user_registration_log_activity`, then posts the site URL,
active plugins, theme, locale and versions to `https://api.themegrill.com/tracking/log`. The event
was seen scheduled on bench1; the request itself was not observed. It is separate from the plugin's
"Allow usage tracking" setting. The vendor's switches are the `{slug}_sdk_enable_logger` filter and
the `user_registration_logger_flag` option set to `no`. Not added here: this plugin does nothing
on cron requests, and outbound calls are handled in the `headwall-hosting` mu-plugin, which blocks
`/tracking/log` from 15 Dec 2026.

**Do not block the whole `api.themegrill.com` host.** The SDK's licence checks, Pro updates and
rollback use it too (`Product::API_URL`). The tracking is `/tracking/log` only, which the plugin's
own opted-in usage report also posts to. `/tracking/uninstall` takes the deactivation feedback form.

## Mechanism

- tier: 1 for all four rules
- phase: file scope, in `register_vendor_optouts()`
- vendor registers at: the SDK loads on `init` and adds the sale notice from `admin_init`. The
  filters are read when the notice renders
- instance reachable via: N/A, nothing is unhooked

**Sale notice: `hide_themegrill_sale_notice()` on both SDK filters.** Each entry is a candidate
notice. An entry is dropped if its link contains `utm_term=free`, or if it has no `link_label`
key. The second test is for SDK 1.0.6 and earlier, which set no `utm_term` and have no licence
wording; 1.0.7 added both in the same release. Anything else is kept, so if the vendor renames the
marker the sale comes back and the licence notice is never hidden.

**Reviews and survey: `remove_user_registration_promo_notices()`.** The vendor shows one notice at
a time from the list, in priority order, and appends its operational alerts at priority 10.

**Profile Connect: `pre_transient_urm_users_not_from_urm_forms` → `__return_zero`.** The notice
needs a count of 5 or more. The only other reader is the heartbeat handler that computes the count,
and that is an AJAX request, where this plugin does nothing. `0` works because core's short-circuit
tests for exactly `false`.

Routes not used:

- **`__return_empty_array` on the SDK filters.** It would also hide the licence wording
- **The SDK's dismissal meta, `themegrill_sdk_dismissed_notice_{event}`.** Same problem: the sale
  and the licence wording share one dismissal
- **Unhooking `Announcements::black_friday_notice_render`.** Same problem again
- **Unhooking `UR_Admin_Notices::render_custom_notices`.** It also prints the email-failure and
  suspicious-registration alerts
- **The `$wp_filter` reader on `UR_Admin_User_List_Manager`.** The instance is discarded, so it
  would be needed, but the count is simpler

## Drift check

- `vendor/themegrill/themegrill-sdk/src/Modules/Announcements.php`: the `EVENTS` constant. A new
  event brings its own `themegrill_sdk_{event}_data` filter and needs a line here
- Same file, `get_notice_data()`: the `utm_term` values and the `link_label` key
- `includes/admin/notifications/class-ur-admin-notices.php`: the ids in `custom_notices()`,
  unchanged since 3.3.0
- `includes/admin/class-ur-admin-user-list-manager.php`: the transient name, first seen in 4.4.3
- SDK versions: 1.0.1 in 5.0.2, 1.0.4 in 5.3.2, 1.0.6 in 5.3.3 and 5.3.4, 1.0.7 in 5.3.5. Releases
  before 5.0.2 do not bundle it
- Debug log: `themegrill-sdk: Removed the seasonal sale notice.` A "Kept a sale notice" line on a
  site with no ThemeGrill Pro product means the marker has changed

## Verification

**Confirmed** on bench1 on 15 Dec 2026 with the WP_ADMIN harness (not an HTTP capture: quick-2fa is
active there), running `admin_init` then `admin_notices` as an administrator.

**Sale notice: also live-confirmed by Paul on 15 Dec 2026**, gone from the client site where it was
reported. The other notices were not mentioned, so they stay harness-confirmed only.

Gates opened: `user_registration_activated` backdated to 2026-11-01 (reviews need 7 days, the
survey 10); `urm_users_not_from_urm_forms` set to 12; `user_registration_review_notice_dismissed`
set for the survey capture only, because the review outranks it. Black Friday was reached through
the SDK's `themegrill_sdk_current_date` filter, and an unlicensed Pro product by defining
`UR_PRO_ACTIVE`, the constant the SDK tests. Christmas used the real date.

| Probe | Release | Before (1.62.1) | After (1.63.0) |
|---|---|---|---|
| `data-event-slug="holiday"` | 5.3.5 | 1 | 0 |
| `data-event-slug="black_friday"` | 5.3.5 | 1 | 0 |
| `data-event-slug="black_friday"` | 5.3.4 | 1 | 0 |
| `data-notice-id="review_…"` | both | 1 | 0 |
| `data-notice-id="survey_…"` | both | 1 | 0 |
| `data-notice-id="non_urm_users_notice"` (Users screen) | both | 1 | 0 |
| **Kept:** `utm_term=unlicensed`, Christmas and Black Friday | 5.3.5 | 1 | 1 |
| **Kept:** `info_ur_email_send_failed` | both | 1 | 1 |
| **Kept:** `ur-registration-disabled-notice` | both | 1 | 1 |

- No SDK dismissal meta and no plugin dismissal option was written
- `ur_20_user_registered_review_notice` is source-verified only: the bench had under 20
  registrations, so the early review request was the one that rendered. Both ids appear in the
  debug log as removed
- `ur_allow_usage` is source-verified only. No release that shows it was tested
- Harness note: the plugin includes its notice classes on `init` only for a logged-in user, so
  wp-cli needs `--user=1`. Without it every plugin notice reads a false 0

## Additions to `headwall-nag-cleanup.php` (1.63.0)

```php
// In register_vendor_optouts():
add_filter( 'themegrill_sdk_holiday_data', [ $this, 'hide_themegrill_sale_notice' ], self::LATE_PRIORITY );
add_filter( 'themegrill_sdk_blackfriday_data', [ $this, 'hide_themegrill_sale_notice' ], self::LATE_PRIORITY );
add_filter( 'user_registration_custom_notices', [ $this, 'remove_user_registration_promo_notices' ], self::LATE_PRIORITY );
add_filter( 'pre_transient_urm_users_not_from_urm_forms', '__return_zero' );
```

Plus the two callbacks, and the `USER_REGISTRATION_PROMO_NOTICE_IDS` constant.
