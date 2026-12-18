<?php
/**
 * Plugin Name: Headwall Nag Cleanup
 * Plugin URI:  https://github.com/headwalluk/wp-nag-cleanup
 * Description: Removes promotional clutter from the WordPress admin notice area and dashboard, leaving operational notices intact.
 * Version:     1.63.1
 * Author:      Paul Faulkner
 * Author URI:  https://headwall-hosting.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Single-file mu-plugin. Safe to include more than once.
 *
 * Optional constants, set in wp-config.php:
 *   HEADWALL_NAG_CLEANUP_DEBUG                          Log suppressions to error_log().
 *   HEADWALL_NAG_CLEANUP_REMOVE_CORE_DASHBOARD_WIDGETS  Also remove core's Events and News widget.
 *   HEADWALL_NAG_CLEANUP_REMOVE_WELCOME_PANEL           Also remove core's dashboard Welcome panel.
 *
 * Per-rule provenance is in docs/plugins/. Design and boundary rule: README.md.
 *
 * @package Headwall_Nag_Cleanup
 */

namespace Headwall_Nag_Cleanup;

defined( 'ABSPATH' ) || die();

// Declarations sit inside the guard, not after an early return: PHP early-binds an
// unconditional top-level class, so class_exists() above it is true on first include.
if ( ! class_exists( __NAMESPACE__ . '\\Plugin' ) ) {

	/**
	 * Suppresses named promotional notices and dashboard widgets from named plugins.
	 */
	class Plugin {

		const VERSION = '1.63.1';

		/**
		 * Priority for our own unhooking and for overriding vendor filter values.
		 *
		 * Not PHP_INT_MAX: WooCommerce already occupies it on admin_notices and
		 * in_admin_header, and a tie resolves in registration order — an mu-plugin
		 * registers first, so we would run before the vendor we tied with. 999 only
		 * has to beat the vendor's own registration, which it does for every audited
		 * rule; see docs/plugins/ for the per-vendor priorities.
		 */
		const LATE_PRIORITY = 999;

		/**
		 * Priority for removing a producer that itself runs on admin_init.
		 *
		 * Vendors that build a notice from an admin_init callback at the default
		 * priority have already run by LATE_PRIORITY, so those are unhooked before
		 * them instead. Only used where the target is on admin_init itself.
		 */
		const EARLY_PRIORITY = 1;

		/**
		 * Upper bound when a vendor registers the same callback more than once.
		 *
		 * Code Snippets constructs Promotion_Manager twice in Plugin.php, so its promotion
		 * lands on admin_notices twice and one remove_action() leaves a copy rendering.
		 */
		const MAX_DUPLICATE_CALLBACKS = 16;

		/**
		 * Widgets removed by mechanism 3, as widget ID, meta box context, vendor and reason.
		 */
		/**
		 * Featured Images in RSS's Freemius module. The id keys Freemius's instance
		 * registry; the slug forms its per-module filter tags.
		 * docs/plugins/featured-images-for-rss-feeds.md
		 */
		const FIRSS_FREEMIUS_MODULE_ID = 195;
		const FIRSS_FREEMIUS_SLUG      = 'featured-images-for-rss-feeds';

		/**
		 * Role Based Pricing for WooCommerce's Freemius module, keyed the same way.
		 * docs/plugins/role-and-customer-based-pricing-for-woocommerce.md
		 */
		const RACBPFW_FREEMIUS_MODULE_ID = 9596;
		const RACBPFW_FREEMIUS_SLUG      = 'role-and-customer-based-pricing-for-woocommerce';

		/**
		 * Menu Image's Freemius module, keyed the same way.
		 * docs/plugins/menu-image.md
		 */
		const MENU_IMAGE_FREEMIUS_MODULE_ID = 4123;
		const MENU_IMAGE_FREEMIUS_SLUG      = 'menu-image';

		/**
		 * Goal Tracker's Freemius module, keyed the same way.
		 * docs/plugins/goal-tracker-ga.md
		 */
		const GOAL_TRACKER_FREEMIUS_MODULE_ID = 11325;
		const GOAL_TRACKER_FREEMIUS_SLUG      = 'goal-tracker-ga';

		/**
		 * Digital Goods for WooCommerce Checkout's Freemius module, keyed the same way.
		 * docs/plugins/woo-checkout-for-digital-goods.md
		 */
		const WCDG_FREEMIUS_MODULE_ID = 4703;
		const WCDG_FREEMIUS_SLUG      = 'woo-checkout-for-digital-goods';

		/**
		 * Freemius modules claimed only for the render filter. Neither declares a trial or
		 * affiliate programme, so neither needs a module id for unhook_freemius_promos().
		 * docs/plugins/independent-analytics.md, docs/plugins/delete-all-comments-of-website.md
		 */
		const IAWP_FREEMIUS_SLUG = 'independent-analytics';
		const DACW_FREEMIUS_SLUG = 'delete-all-comments-of-website';

		/**
		 * Freemius sticky ids that carry promotion only. Licence, trial-state, activation
		 * and ownership stickies are not listed.
		 *
		 * connect_account has exactly one producer, add_sticky_optin_admin_notice(), and is
		 * the usage-tracking opt-in. It is not the premium licence-activation prompt: that
		 * one ("Complete activation now") is added with no id, so it never matches here.
		 */
		const FREEMIUS_PROMO_NOTICE_IDS = [
			'trial_promotion',
			'affiliate_program',
			'connect_account',
		];

		/**
		 * Rank Math notification-centre IDs that hold nothing operational.
		 *
		 * The two gate each other — each producer checks for the other's notification
		 * before adding its own — so they are removed together or not at all.
		 * docs/plugins/seo-by-rank-math.md
		 */
		const RANK_MATH_PROMO_NOTIFICATION_IDS = [
			'rank_math_pro_notice',
			'rank_math_review_plugin_notice',
		];

		/**
		 * Enable Media Replace notice-store IDs that hold nothing operational.
		 *
		 * EMR001 is the "New Beta Feature!" Remove Background announcement.
		 * docs/plugins/enable-media-replace.md
		 */
		const ENABLE_MEDIA_REPLACE_PROMO_NOTICE_IDS = [
			'EMR001',
		];

		/**
		 * Dynamic Visibility for Elementor's promo notices, named by the user meta key its
		 * dismissal check reads: 'dve_dismissed_' plus the notice's dismiss key.
		 *
		 * novamira_intro is the Novamira cross-sell, upgrade_10 the Dynamic Content upsell
		 * shown instead when Novamira is installed. The black_friday_2025 keys of 6.0.0 to
		 * 6.0.4 are not listed: they were date-gated to Nov 2025 and can no longer render.
		 * docs/plugins/dynamic-visibility-for-elementor.md
		 */
		const DYNAMIC_VISIBILITY_PROMO_DISMISS_KEYS = [
			'dve_dismissed_novamira_intro', // 6.0.5 onwards; current at 6.0.6.
			'dve_dismissed_upgrade_10',     // 5.0.13 onwards; current at 6.0.6.
		];

		/**
		 * The user meta key Ele Custom Skin's AICOM cross-sell reads as its dismissal flag.
		 * docs/plugins/ele-custom-skin.md
		 */
		const ELE_CUSTOM_SKIN_AICOM_DISMISS_META = 'ecs_aicom_notice_dismissed';

		/**
		 * The user meta key every Acowebs plugin reads as "dismissed or already subscribed"
		 * for its newsletter sign-up form.
		 * docs/plugins/checkout-field-editor-and-manager-for-woocommerce.md
		 */
		const ACOWEBS_NEWSLETTER_DISMISS_META = 'acowebs_optin_done';

		/**
		 * Flexible Checkout Fields' own dismissal options for its Flexible Wishlist cross-sell
		 * and its review request. The suffix is the plugin basename, so a site that has renamed
		 * the plugin directory reads a different option and the rule does nothing there.
		 * docs/plugins/flexible-checkout-fields.md
		 */
		const FLEXIBLE_CHECKOUT_FIELDS_DISMISSAL_OPTIONS = [
			'notice_flexible_wishlist_flexible-checkout-fields/flexible-checkout-fields.php',
			'notice_review_flexible-checkout-fields/flexible-checkout-fields.php',
		];

		/**
		 * User Registration's custom-notice ids that hold nothing operational.
		 *
		 * Named by id because the same list carries ur_email_send_failed and
		 * ur_spam_users_detected, which stay. ur_allow_usage is the usage-tracking opt-in of
		 * 3.3.0 to 4.4.9; later versions have it commented out.
		 * docs/plugins/user-registration.md
		 */
		const USER_REGISTRATION_PROMO_NOTICE_IDS = [
			'ur_20_user_registered_review_notice',
			'ur_early_review_notice',
			'ur_survey_form',
			'ur_allow_usage',
		];

		/**
		 * A dismissal date that every strtotime() comparison against now reads as future.
		 */
		const FAR_FUTURE_DATE = '2099-12-31 23:59:59';

		/**
		 * Popup Maker's promotional producers on its pum_alert_list filter, all static.
		 *
		 * PUM_Admin_Notices::tips_alert is the remote notice feed, in 1.17.1 to 1.24.0. It was
		 * used in the December 2026 supply-chain attack: do not drop it because 1.25.0 lacks it.
		 * Every other callback on that filter is left alone, because the same filter carries the
		 * licence, upgrade, asset-cache and PHP/WordPress version alerts.
		 * Case matters: static callbacks are keyed by literal class-name string.
		 * docs/plugins/popup-maker.md
		 */
		const POPUP_MAKER_PROMO_ALERT_CALLBACKS = [
			[ 'PUM_Admin_Notices', 'tips_alert' ],
			[ 'PUM_Modules_Reviews', 'review_alert' ],
			[ 'PUM_Telemetry', 'optin_alert' ],
			[ 'PUM_Utils_Alerts', 'translation_request' ],
		];

		/**
		 * Premium Addons' seasonal pointer campaigns, named by the transient each one
		 * writes when the site owner dismisses it.
		 *
		 * The name is campaign-scoped, so a new campaign needs a new entry here rather
		 * than a pattern: nine names appeared between 4.11.62 and 4.11.129. pa_summer26
		 * and pa_sumr26 are two different campaigns, not a typo — 4.11.84 renamed the
		 * transient, which re-showed the pointer to everyone who had dismissed it.
		 *
		 * answer_premium_addons_pointer_priority() covers campaigns not listed here.
		 * docs/plugins/premium-addons-for-elementor.md
		 */
		const PREMIUM_ADDONS_POINTER_TRANSIENTS = [
			'pa_xmas25_pointer_dismiss',   // 4.11.62 to 4.11.67.
			'pa_val26_pointer_dismiss',    // 4.11.68 to 4.11.72.
			'pa_spring26_pointer_dismiss', // 4.11.73 to 4.11.76.
			'pa_summer26_pointer_dismiss', // 4.11.77 to 4.11.83.
			'pa_sumr26_pointer_dismiss',   // 4.11.84 to 4.11.111.
			'pa_aut26_pointer_dismiss',    // 4.11.112 to 4.11.117.
			'pa_hall26_pointer_dismiss',   // 4.11.118 to 4.11.119.
			'pa_bf26_pointer_dismiss',     // 4.11.120 to 4.11.126.
			'pa_cm26_pointer_dismiss',     // 4.11.127 onwards; current at 4.11.129.
		];

		/**
		 * Mechanism 3: promotional dashboard widgets, removed by id on wp_dashboard_setup.
		 *
		 * Write-ups in docs/plugins/: premium-addons-for-elementor, css-hero,
		 * woocommerce-lottery, ht-mega-and-happy-addons, quadlayers, elementskit-lite,
		 * elementor, fusion-core, ultimate-post-kit, skyboot-custom-icons-for-elementor,
		 * webappick-pdf-invoice-for-woocommerce, olympus-google-fonts, the-events-calendar.
		 */
		const PROMOTIONAL_DASHBOARD_WIDGETS = [
			[
				'widget_id' => 'pa-stories',
				'context'   => 'column3',
				'vendor'    => 'Premium Addons for Elementor 4.11.129',
				'reason'    => 'Premium Addons News, a vendor story feed',
			],
			[
				'widget_id' => 'widget_cssheronews',
				'context'   => 'normal',
				'vendor'    => 'CSS Hero 5.1.0',
				'reason'    => 'From the CSS Hero world; RSS feed fetched on render',
			],
			[
				'widget_id' => 'wpgenie_dashboard_products_news',
				'context'   => 'normal',
				'vendor'    => 'WooCommerce Lottery 1.1.21',
				'reason'    => 'wpgenie.org latest themes and plugins; RSS feed fetched on render',
			],
			[
				'widget_id' => 'hasthemes-dashboard-stories',
				'context'   => 'normal',
				'vendor'    => 'HT Mega for Elementor 3.2.5',
				'reason'    => 'HasThemes Stories; vendor feed',
			],
			[
				'widget_id' => 'happy_addons_news_update',
				'context'   => 'normal',
				'vendor'    => 'Happy Elementor Addons 3.23.1',
				'reason'    => 'HappyAddons News & Updates; vendor feed',
			],
			[
				'widget_id' => 'wp-dashboard-widget-news',
				'context'   => 'normal',
				'vendor'    => 'QuadLayers wp-dashboard-widget-news, Insta Gallery 5.0.8',
				'reason'    => 'QuadLayers News; vendor feed and shop links',
			],
			[
				'widget_id' => 'wpmet-stories',
				'context'   => 'normal',
				'vendor'    => 'ElementsKit Lite 4.0.2',
				'reason'    => 'Wpmet Stories; fetches wpmet.com on render',
			],
			[
				'widget_id' => 'e-dashboard-overview',
				'context'   => 'normal',
				'vendor'    => 'Elementor 4.2.4',
				'reason'    => 'Elementor Overview; News & Updates feed, and takes Recently Edited with it',
			],
			[
				'widget_id' => 'themefusion-news',
				'context'   => 'normal',
				'vendor'    => 'Avada Core (fusion-core) 5.16.1',
				'reason'    => 'Avada News; avada.com feed and a Buy Now licence button',
			],
			[
				'widget_id' => 'bdt-dashboard-overview',
				'context'   => 'column4',
				'vendor'    => 'BdThemes admin-feeds, Ultimate Post Kit 4.5.3',
				'reason'    => 'BdThemes News & Updates; fetches bdthemes.com/feed on render',
			],
			[
				'widget_id' => 'skb_cife_dashboard_widget',
				'context'   => 'normal',
				'vendor'    => 'Skyboot Custom Icons for Elementor 1.2.0',
				'reason'    => 'News & Updates and Pro waitlist box; takes the icon-set count with it',
			],
			[
				// Same id in WebAppick Product Feed 6.5.84 (V5/Common/Widget.php, includes/widget.php).
				'widget_id' => 'aaaa_webappick_latest_news_dashboard_widget',
				'context'   => 'side',
				'vendor'    => 'Challan (webappick-pdf-invoice-for-woocommerce) 3.7.90',
				'reason'    => 'WebAppick blog and Challan Pro banner; uncached webappick.com fetch on render',
			],
			[
				// The vendor's ogf_show_news filter is dead: show_widget() is never called. Not used.
				'widget_id' => 'ogf-rss-feed',
				'context'   => 'normal',
				'vendor'    => 'Fonts Plugin (olympus-google-fonts) 4.2.3',
				'reason'    => 'Typography News from Fonts Plugin; four hard-coded fontsplugin.com blog links',
			],
			[
				// Not the vendor's tec_should_hide_upsell: see register_vendor_optouts().
				'widget_id' => 'tribe_dashboard_widget',
				'context'   => 'normal',
				'vendor'    => 'The Events Calendar 6.18.6',
				'reason'    => 'News from The Events Calendar; theeventscalendar.com feed fetched on render',
			],
		];

		/**
		 * Core widgets, removed only when HEADWALL_NAG_CLEANUP_REMOVE_CORE_DASHBOARD_WIDGETS is set.
		 */
		const CORE_DASHBOARD_WIDGETS = [
			[
				'widget_id' => 'dashboard_primary',
				// Core forces this widget into the side column.
				'context'   => 'side',
				'vendor'    => 'WordPress core 7.1',
				'reason'    => 'WordPress Events and News; fetches api.wordpress.org on render',
			],
		];

		/**
		 * Register everything this plugin does.
		 */
		public function run() : void {
			// rest_api_init fires only on a REST request, so it needs no gate of its own.
			// Testing the request shape here does not work: the one vendor that needs this
			// is fetched with Accept: */*. docs/plugins/seo-by-rank-math.md
			add_action( 'rest_api_init', [ $this, 'unhook_rest_rendered_promos' ], self::LATE_PRIORITY );

			if ( $this->is_admin_page_request() ) {
				$this->register_vendor_optouts();

				add_action( 'init', [ $this, 'unhook_pre_menu_vendor_notices' ], self::LATE_PRIORITY );
				add_action( 'admin_init', [ $this, 'unhook_early_vendor_notices' ], self::EARLY_PRIORITY );
				add_action( 'admin_init', [ $this, 'unhook_vendor_notices' ], self::LATE_PRIORITY );
				add_action( 'admin_init', [ $this, 'remove_core_welcome_panel' ], self::LATE_PRIORITY );
				add_action( 'current_screen', [ $this, 'unhook_late_vendor_notices' ], self::LATE_PRIORITY );
				add_action( 'wp_dashboard_setup', [ $this, 'remove_promotional_dashboard_widgets' ], self::LATE_PRIORITY );
				add_action( 'wp_network_dashboard_setup', [ $this, 'remove_promotional_dashboard_widgets' ], self::LATE_PRIORITY );
				add_action( 'wp_user_dashboard_setup', [ $this, 'remove_promotional_dashboard_widgets' ], self::LATE_PRIORITY );
				add_action( 'all_admin_notices', [ $this, 'remove_stored_vendor_notifications' ], self::EARLY_PRIORITY );
				add_action( 'admin_notices', [ $this, 'dismiss_enable_media_replace_stored_promos' ], self::EARLY_PRIORITY );
			} else {
				// No notice area and no dashboard on this request type.
			}
		}

		/**
		 * Can this request render an admin notice or a dashboard?
		 */
		private function is_admin_page_request() : bool {
			$is_admin_page_request = true;

			if ( ! is_admin() ) {
				$is_admin_page_request = false;
			} elseif ( wp_doing_ajax() ) {
				// is_admin() is also true during admin-ajax.php.
				$is_admin_page_request = false;
			} elseif ( wp_doing_cron() ) {
				$is_admin_page_request = false;
			} elseif ( wp_is_json_request() ) {
				// REST_REQUEST is not defined this early, so test the request shape.
				$is_admin_page_request = false;
			} else {
				// Normal admin page request.
			}

			return $is_admin_page_request;
		}

		/**
		 * Mechanism 1: vendor opt-out hooks, registered at file scope.
		 */
		private function register_vendor_optouts() : void {
			// Essential Addons for Elementor 6.8.3. docs/plugins/essential-addons-for-elementor-lite.md
			add_filter( 'eael/disable_promotions', '__return_true', 100 );

			// YITH plugin-fw 4.7.8. docs/plugins/yith-plugin-fw.md
			add_filter( 'yith_plugin_fw_show_dashboard_widgets', '__return_false' );

			// WP Desk ltv-dashboard-widget 1.x. docs/plugins/flexible-invoices.md
			add_filter( 'wpdesk/ltvdashboard/disable', '__return_true' );

			// WP Desk wp-wpdesk-tracker, Flexible Invoices 6.2.27. docs/plugins/flexible-invoices.md
			// Late priority: UsageDataTracker adds its own callback returning true at 10.
			add_filter( 'wpdesk_tracker_enabled', '__return_false', self::LATE_PRIORITY );

			// Brainstorm Force bsf-analytics, Astra Pro 4.13.8. docs/plugins/brainstorm-force.md
			add_filter( 'bsf_usage_tracking_enabled', '__return_false' );

			// Disable Comments 2.9.0 review prompt. The vendor documents this filter in-code
			// as "whether the review prompt may be shown at all".
			// docs/plugins/disable-comments.md
			add_filter( 'disable_comments_show_review_prompt', '__return_false' );

			// CartFlows 5-star review request. The vendor added this filter in 2.2.5 and
			// documents it in-code as an override for site owners and white-label
			// distributors. CartFlows 3.2.0. docs/plugins/cartflows.md
			add_filter( 'cartflows_show_review_notice', '__return_false' );

			// SureRank 5-star review request. Its eligibility also holds back the NPS survey,
			// which then becomes eligible, but only on SureRank's own top-level screen.
			// Present from 1.7.4. SureRank 1.10.1. docs/plugins/surerank.md
			add_filter( 'surerank_show_rating_notice', '__return_false' );

			// SureForms 5-star review request. The Getting Started notice gates on the
			// underlying milestone, not this filter, so it is not released by it.
			// Present from 2.10.1. SureForms 2.12.7. docs/plugins/sureforms.md
			add_filter( 'srfm_show_rating_notice', '__return_false' );

			// SureForms Getting Started feature tour, repeating weekly. Read before the notice
			// is queued, and no other SureForms notice gates on it. The vendor's broader
			// srfm_hide_promotions switch is not used: it also hides the email-delivery
			// failure and quota action items. SureForms 2.12.9. docs/plugins/sureforms.md
			add_filter( 'srfm_show_getting_started_notice', '__return_false' );

			// ThemeIsle SDK, bundled in Menu Icons, WPCF7 Redirect and others.
			// Menu Icons 0.13.24. docs/plugins/themeisle-sdk.md
			add_filter( 'themeisle_sdk_hide_dashboard_widget', '__return_true' );

			// CookieYes 3.5.5 review request and web-app connect banner.
			// docs/plugins/cookie-law-info.md
			add_filter( 'cky_is_module_active_review_feedback', '__return_false' );
			add_filter( 'cky_is_module_active_connect_banner', '__return_false' );

			// All in One SEO "What's New in AIOSEO" dashboard widget. Same filter in Lite
			// and Pro. AIOSEO 5.0.1.1, AIOSEO Pro 4.3.4.1.
			// docs/plugins/all-in-one-seo-pack.md
			add_filter( 'aioseo_show_seo_news', '__return_false' );

			// SkyVerge plugin-framework milestone notices. The framework builds every milestone
			// notice as a review request and skips it when this filter returns a falsy value.
			// Read at render, so it also covers milestones already stored in
			// wc_{id}_milestone_messages. The filter is per plugin ID, wc_{id}_, and not
			// namespaced by framework version. Only plugins that actually trigger a milestone
			// are listed; the other six SkyVerge plugins in the vault never do.
			// docs/plugins/skyverge.md
			// WooCommerce Memberships: first plan, first user membership. 1.24.0 to 1.30.1.
			// docs/plugins/woocommerce-memberships.md
			add_filter( 'wc_memberships_milestone_message', '__return_empty_string' );
			// Global Payments HPP (woocommerce-gateway-realex-redirect): first payment and
			// first refund, from the framework's payment gateway base class. 3.0.1.
			add_filter( 'wc_realex_redirect_milestone_message', '__return_empty_string' );

			// WebToffee cross-promotion banner, shared across their range. The vendor
			// uses this constant as a first-loader mutex, so defining it here skips the
			// banner everywhere. CookieYes 3.5.5. docs/plugins/cookie-law-info.md
			defined( 'CYA11Y_ACCESSYES_BANNER_DISPLAYED' ) || define( 'CYA11Y_ACCESSYES_BANNER_DISPLAYED', true );

			// WebToffee Import Export basic plugins (users, order, product). Their review request
			// and their "Did You Know?" cross-sells on WooCommerce Orders, Products, Users and
			// Reports all skip rendering when one of two request globals is already true. The
			// vendor sets them itself, as a cross-plugin mutex, once one banner has rendered.
			// Both are only ever read by those banners and only ever set to true, in all three
			// plugins. Users Import Export 2.7.8, Order 2.8.1, Product 2.7.0.
			// docs/plugins/users-customers-import-export-for-wp-woocommerce.md
			// Do not drop either one: on 2.7.8 the first gates everything, but the second is the
			// "Did You Know?" banner's own gate and the only one covering it in 2.7.0 to 2.7.2.
			// Not used: pre_option_ answers on {prefix}_review_request. The review banner reads
			// all three siblings' states and rotates between them, so one answer is not enough.
			$GLOBALS['wt_iew_review_banner_shown']   = true;
			$GLOBALS['wt_iew_wc_pages_banner_shown'] = true;

			// WebToffee Import Export Black Friday banner. Its screen list is built entirely on
			// this filter, which the vendor fills at the default priority, so an empty list
			// shows it nowhere. Shared by the users, order and product basic plugins. The PDF
			// invoice plugin filters wtpdf_bfcm_banner_screens instead and is not covered.
			// Users Import Export 2.7.8. docs/plugins/users-customers-import-export-for-wp-woocommerce.md
			add_filter( 'wt_bfcm_banner_screens', '__return_empty_array', self::LATE_PRIORITY );

			// WebToffee Import Export Suite cross-sell on the History screen. The vendor only
			// loads the banner class while this constant is undefined, as a first-loader mutex
			// between the three basic plugins. Users Import Export 2.7.8 (banner since 2.7.4).
			// docs/plugins/users-customers-import-export-for-wp-woocommerce.md
			defined( 'WT_IEW_HISTORY_BANNER_LOADED' ) || define( 'WT_IEW_HISTORY_BANNER_LOADED', true );

			// WebToffee cross-sells on WooCommerce screens outside the notice area. Each one is a
			// first-loader mutex: the vendor checks it is undefined before rendering, then defines
			// it, so defining it first skips that banner in every WebToffee plugin that ships a copy.
			// Every check is guarded, so defining it here never triggers a redefinition warning.
			// Users Import Export 2.7.8; uses also read in Order 2.8.1, Product 2.7.0, Smart Coupons
			// 2.3.4, PDF Invoices 5.0.4 and Related Products 1.8.0.
			// docs/plugins/users-customers-import-export-for-wp-woocommerce.md
			// Analytics → Products and Analytics → Orders: Import Export Suite / Premium upsells,
			// injected from admin_footer because the Analytics screens are a React app.
			defined( 'WT_IEW_ANALYTICS_PRODUCTS_BANNER_LOADED' ) || define( 'WT_IEW_ANALYTICS_PRODUCTS_BANNER_LOADED', true );
			defined( 'WT_IEW_ANALYTICS_ORDERS_BANNER_LOADED' ) || define( 'WT_IEW_ANALYTICS_ORDERS_BANNER_LOADED', true );
			// Analytics → Revenue: Smart Coupons cross-sell, also from admin_footer.
			defined( 'WBTE_SMART_COUPONS_ANALYTICS_BANNER' ) || define( 'WBTE_SMART_COUPONS_ANALYTICS_BANNER', true );
			// Side meta boxes selling PDF Invoices (order edit), Smart Coupons (coupon edit) and
			// Product Import Export (product edit, once a store has 50 products).
			defined( 'WT_PDF_INVOICE_PLUGIN_DISPLAY_BANNER' ) || define( 'WT_PDF_INVOICE_PLUGIN_DISPLAY_BANNER', true );
			defined( 'WT_SMART_COUPON_DISPLAY_BANNER' ) || define( 'WT_SMART_COUPON_DISPLAY_BANNER', true );
			defined( 'WT_PRODUCT_IMPORT_EXPORT_DISPLAY_BANNER' ) || define( 'WT_PRODUCT_IMPORT_EXPORT_DISPLAY_BANNER', true );
			// Coupons list: the "Did you know?" Smart Coupons pitch beside the page-title button.
			// Smart Coupons reads it too, for its own Pro pitch (sc_pro_coupons_page_banner). That is
			// the last banner in its chain, so its coupon-activity tips are not affected.
			defined( 'WBTE_BFCM_SC_COUPONS_PAGE' ) || define( 'WBTE_BFCM_SC_COUPONS_PAGE', true );

			// Freemius promotional stickies, bundled in Featured Images in RSS 1.7.3
			// (SDK 2.13.4). Filters are namespaced per module as fs_{tag}_{slug}, so this
			// is necessarily per slug. Read at render, which is what reaches a sticky the
			// vendor stored before this plugin arrived.
			// docs/plugins/featured-images-for-rss-feeds.md
			add_filter(
				'fs_show_admin_notice_' . self::FIRSS_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Role Based Pricing for WooCommerce 2.0.0 (SDK 2.13.2).
			// docs/plugins/role-and-customer-based-pricing-for-woocommerce.md
			add_filter(
				'fs_show_admin_notice_' . self::RACBPFW_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Menu Image 3.13 (SDK 2.12.1).
			// docs/plugins/menu-image.md
			add_filter(
				'fs_show_admin_notice_' . self::MENU_IMAGE_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Goal Tracker 1.1.6 (SDK 2.11.0).
			// docs/plugins/goal-tracker-ga.md
			add_filter(
				'fs_show_admin_notice_' . self::GOAL_TRACKER_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Digital Goods for WooCommerce Checkout 3.8.6 (SDK 2.13.5).
			// docs/plugins/woo-checkout-for-digital-goods.md
			add_filter(
				'fs_show_admin_notice_' . self::WCDG_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Independent Analytics 2.15.5 (SDK 2.13.4). Only the
			// connect_account opt-in is ever produced here.
			// docs/plugins/independent-analytics.md
			add_filter(
				'fs_show_admin_notice_' . self::IAWP_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// Same Freemius stickies, Delete Comments & Disable Comments 7.1 (SDK 2.11.0).
			// Only the connect_account opt-in is ever produced here.
			// docs/plugins/delete-all-comments-of-website.md
			add_filter(
				'fs_show_admin_notice_' . self::DACW_FREEMIUS_SLUG,
				[ $this, 'hide_freemius_promo_notice' ],
				self::LATE_PRIORITY,
				2
			);

			// WPChill telemetry, in Modula only across the whole vault today. Setting
			// enabled to false reaches the consent prompt, the cron schedule and every send
			// path at once. Modula 2.14.39, unchanged since 2.14.1.
			// docs/plugins/modula-best-grid-gallery.md
			add_filter( 'wpchill_telemetry_config', [ $this, 'disable_wpchill_telemetry' ] );

			// UserFeedback's Duplicator "Recommended Plugin" line in its dashboard widget.
			// The widget is drawn in the browser, and these two keys of the script data are
			// what it tests. UserFeedback Lite 1.12.0. docs/plugins/userfeedback-lite.md
			add_filter( 'userfeedback_admin_script_localization', [ $this, 'hide_userfeedback_recommended_plugin' ], self::LATE_PRIORITY );

			// Premium Addons for Elementor's seasonal sale pointer, a wp-pointer popup
			// anchored to its admin menu item on the dashboard and on its own page. It is
			// printed from an anonymous closure on in_admin_header (admin/includes/promotion-pointer.php),
			// so remove_action() has nothing to name and the $wp_filter reader cannot help
			// either — it matches instances of a class, and a closure is neither.
			//
			// The last of the closure's four bail-out conditions is its own dismissal
			// transient, and pre_transient_* is core's short-circuit over it — the four are
			// OR'd, so answering any one of them ends the closure. get_transient() returns
			// this value without a lookup, the closure returns, and the pointer is never
			// printed. Nothing is written — the vendor's own _pa_plugin_pointer_priority
			// option write sits after the gate and is skipped with it, so this leaves no
			// residue and records no dismissal the site owner did not make.
			//
			// The hook is core's rather than the vendor's; only the transient name comes
			// from the vendor, and that is what drifts. Premium Addons 4.11.129.
			// docs/plugins/premium-addons-for-elementor.md
			foreach ( self::PREMIUM_ADDONS_POINTER_TRANSIENTS as $pointer_transient ) {
				add_filter( 'pre_transient_' . $pointer_transient, '__return_true' );
			}

			// The same pointer's second gate, whose option name has not changed since
			// 4.11.62. This is what hides a campaign whose transient is not listed above.
			add_filter( 'pre_option__pa_plugin_pointer_priority', [ $this, 'answer_premium_addons_pointer_priority' ] );

			// UpdraftPlus's "Automatically back up before updates" Premium advert. Every
			// surface that prints it gates on the vendor's own dismissal timestamp, so core's
			// pre_option_ short-circuit reaches all of them with nothing written.
			// UpdraftPlus 1.26.7. docs/plugins/updraftplus.md
			add_filter( 'pre_option_updraftplus_dismissedautobackup', [ $this, 'answer_updraftplus_autobackup_dismissed' ] );

			// Goal Tracker's "Give it a ★★★★★ Rating" review request, on every admin screen.
			// Its only gate is `! get_option( 'gtga_review_notice_dismissed' )`, read nowhere
			// else and shown on no settings screen, so answering true skips it with nothing
			// written. The callback's Wp_Goal_Tracker_Ga_Admin instance is discarded by
			// run_wp_goal_tracker_ga(). Goal Tracker 1.1.6. docs/plugins/goal-tracker-ga.md
			add_filter( 'pre_option_gtga_review_notice_dismissed', '__return_true' );

			// Kit (formerly ConvertKit)'s "give it a 5 star rating" review request. Its
			// ConvertKit_Review_Request::maybe_display_review_request() bails on a truthy
			// get_option( 'convertkit-review-dismissed' ), the vendor's own dismiss flag, read
			// nowhere else, so answering true skips it with nothing written.
			//
			// Not used: unhooking through WP_ConvertKit()->get_class( 'review_request' ).
			// get_class() calls wp_die() on admin screens when the key is missing, so a
			// renamed key would break every admin page. $classes is private.
			// Kit 3.5.4, option name unchanged since 2.4.9.1. docs/plugins/convertkit.md
			add_filter( 'pre_option_convertkit-review-dismissed', '__return_true' );

			// DominoPress's rotating cross-sell ("Resetify – The "Panic Button" for WordPress"
			// and ten others) and Autobute's usage-tracking opt-in. Autobute_Promoter and
			// Autobute_Insights are both constructed and discarded, so each notice's own
			// dismissal transient is answered instead, with nothing written. Consent stays
			// unanswered, and send_event() only runs on an explicit 'yes'.
			//
			// The promoter transient is named for the vendor, not the plugin: the promoter
			// is written to be shared by every DominoPress plugin.
			//
			// Not used: defining DOMINOPRESS_NOTICE_SHOWN, the promoter's cross-plugin
			// coordination constant. A constant cannot be removed by anyone debugging a site,
			// and a sibling that defines it without a guard would warn.
			// Autobute 1.3.0. docs/plugins/autobute-auto-image-attribute-bulk-updater.md
			add_filter( 'pre_transient_dominopress_promoter_dismissed', '__return_true' );
			add_filter( 'pre_transient_autobute_insights_notice_dismissed', '__return_true' );

			// Dynamic Visibility for Elementor's Novamira cross-sell and Dynamic Content upsell.
			// Both are queued from an anonymous init closure, so the renderer skips them by
			// answering the vendor's own per-notice dismissal check from core's
			// get_user_metadata short-circuit. Dynamic Visibility 6.0.6.
			// docs/plugins/dynamic-visibility-for-elementor.md
			add_filter( 'get_user_metadata', [ $this, 'answer_dynamic_visibility_promo_dismissed' ], 10, 3 );

			// Ele Custom Skin's AICOM cross-sell. ECS_AICOM_Promo is constructed and discarded,
			// so its per-user dismissal meta is answered from core's get_user_metadata
			// short-circuit instead. Ele Custom Skin 4.3.16. docs/plugins/ele-custom-skin.md
			add_filter( 'get_user_metadata', [ $this, 'answer_ele_custom_skin_aicom_dismissed' ], 10, 3 );

			// Sequential Order Numbers Pro's SkyVerge newsletter sign-up, shown once onboarding
			// is complete. It shares a callback on a discarded object with the setup prompt,
			// so the stored onboarding status is answered at read instead.
			// Sequential Order Numbers Pro 1.21.8. docs/plugins/woocommerce-sequential-order-numbers-pro.md
			add_filter( 'option_wc_sequential_order_numbers_pro_onboarding_status', [ $this, 'answer_sequential_order_numbers_onboarding_status' ] );

			// Flexible Checkout Fields' Flexible Wishlist cross-sell ("New free plugin by WP Desk")
			// and its review request, both on the dashboard. Each NoticeIntegration is added to
			// the plugin's hookable collection and never stored, so the vendor's own per-notice
			// dismissal date is answered instead, with nothing written.
			// Flexible Checkout Fields 4.1.48. docs/plugins/flexible-checkout-fields.md
			foreach ( self::FLEXIBLE_CHECKOUT_FIELDS_DISMISSAL_OPTIONS as $dismissal_option ) {
				add_filter( 'pre_option_' . $dismissal_option, [ $this, 'answer_flexible_checkout_fields_notice_dismissed' ], 10, 2 );
			}

			// Fonts Plugin's "Are you enjoying using Google Fonts?" review request, a week after
			// install. OGF_Notifications is constructed and discarded, and its only gate is
			// get_site_option( 'ogf_no_bug' ), the vendor's own "No thanks" flag, read nowhere
			// else. Answering true skips the notice and the activation-date write with it.
			// get_site_option() runs pre_site_option_ on single site too, so this is not
			// multisite-only. pre_option_ogf_no_bug would never be consulted.
			// Fonts Plugin 4.2.3. docs/plugins/olympus-google-fonts.md
			add_filter( 'pre_site_option_ogf_no_bug', '__return_true' );

			// The Events Calendar's "Start selling tickets to your Events" Event Tickets
			// cross-sell, in its install form and its installed-but-inactive form. The vendor
			// appends the notice's own slug to its upsell filter, so each names one notice.
			//
			// Not used: the unsuffixed tec_should_hide_upsell filter, or the TEC_HIDE_UPSELL
			// and TRIBE_HIDE_UPSELL constants. They also strip the upgrade tabs and upsells
			// from the vendor's own settings screens, which are out of scope.
			// The Events Calendar 6.18.6. docs/plugins/the-events-calendar.md
			add_filter( 'tec_should_hide_upsell_event-tickets-install-notice', '__return_true' );
			add_filter( 'tec_should_hide_upsell_event-tickets-activate-notice', '__return_true' );

			// The Events Calendar's usage-tracking opt-in modal, over its settings and category
			// screens. Consent stays unanswered, so nothing is sent, and the "Data share
			// consent" setting still works. The filter is in the shared tribe-common library,
			// so Event Tickets' copy of the modal goes too.
			// The Events Calendar 6.18.6. docs/plugins/the-events-calendar.md
			add_filter( 'tec_common_telemetry_show_optin_modal', '__return_false' );

			// Acowebs' newsletter sign-up form, on the dashboard and the vendor's own screens.
			// One dismissal flag is shared by all Acowebs plugins, so this covers Checkout Field
			// Editor, Dynamic Pricing With Discount Rules and Product Addons together.
			// Checkout Field Editor 3.0.11. docs/plugins/checkout-field-editor-and-manager-for-woocommerce.md
			add_filter( 'get_user_metadata', [ $this, 'answer_acowebs_newsletter_dismissed' ], 10, 3 );

			// Checkout Field Editor's "please do rate us on WordPress" request, from the day
			// after install. awcfe_rate_us is its "I already did" flag, with no other reader.
			// The gate is `=== false || == ''`, and true passes neither, so the notice is skipped.
			// Checkout Field Editor 3.0.11. docs/plugins/checkout-field-editor-and-manager-for-woocommerce.md
			add_filter( 'pre_option_awcfe_rate_us', '__return_true' );

			// ThemeGrill SDK seasonal sale notice, Christmas / New Year and Black Friday, bundled in
			// User Registration. The vendor documents "return an empty array to hide it".
			//
			// Do not simplify to __return_empty_array: from SDK 1.0.7 the same notice and the same
			// filters carry "X isn't getting updates", a licence notice, which stays.
			// SDK 1.0.7, User Registration 5.3.5. docs/plugins/user-registration.md
			add_filter( 'themegrill_sdk_holiday_data', [ $this, 'hide_themegrill_sale_notice' ], self::LATE_PRIORITY );
			add_filter( 'themegrill_sdk_blackfriday_data', [ $this, 'hide_themegrill_sale_notice' ], self::LATE_PRIORITY );

			// User Registration's two review requests and its survey request.
			// User Registration 5.3.5. docs/plugins/user-registration.md
			add_filter( 'user_registration_custom_notices', [ $this, 'remove_user_registration_promo_notices' ], self::LATE_PRIORITY );

			// User Registration's "Profile Connect addon" cross-sell, shown from 5 users that
			// predate the plugin. The notice is the only admin-page reader of this count, and
			// its UR_Admin_User_List_Manager instance is discarded, so the count is answered as 0.
			// User Registration 5.3.5. docs/plugins/user-registration.md
			add_filter( 'pre_transient_urm_users_not_from_urm_forms', '__return_zero' );

			// EmbedPress needs no rule. docs/plugins/embedpress.md

			$this->log( 'vendor-optouts', 'Registered vendor opt-out filters.' );
		}

		/**
		 * Mechanism 2: targeted unhooking, late enough that vendor hooks exist.
		 */
		public function unhook_vendor_notices() : void {
			$this->unhook_elementor_notices();
			$this->unhook_wpb_product_slider_review_notice();
			$this->unhook_forminator_dashboard_promo();
			$this->unhook_premium_addons_promos();
			$this->unhook_wp_swings_offer_banners();
			$this->unhook_quadlayers_promote_notice();
			$this->unhook_essential_blocks_campaigns();
			$this->unhook_happy_addons_promos();
			$this->unhook_easy_fancybox_review_request();
			$this->unhook_webp_converter_promos();
			$this->unhook_mail_bank_review_notice();
			$this->unhook_bdthemes_promos();
			$this->unhook_monsterinsights_promos();
			$this->unhook_exactmetrics_promos();
			$this->unhook_userfeedback_review_request();
			$this->unhook_pdf_embedder_review_promos();
			$this->unhook_shapedplugin_promos();
			$this->unhook_complianz_review_notice();
			$this->unhook_cptui_pro_upsell();
			$this->unhook_novamira_pro_welcome_notice();
			$this->unhook_duplicate_post_newsletter_notice();
			$this->unhook_check_email_promos();
			$this->unhook_simple_custom_post_order_review_notice();
			$this->unhook_404_to_301_review_notice();
			$this->unhook_inisev_promos();
			$this->unhook_magical_addons_promos();
			$this->unhook_skyboot_icons_promos();
			$this->unhook_challan_promos();
			$this->unhook_surerank_permalink_upsell();
			$this->unhook_updraftplus_dashboard_panel();
			$this->unhook_wp_product_feed_manager_sale_banner();
			$this->unhook_ctyw_review_notice();
			$this->unhook_ele_custom_skin_pro_notice();
			$this->unhook_relevanssi_campaign_notice();
			$this->unhook_popup_maker_upsell_bar();
		}

		/**
		 * Mechanism 2, for vendors that build their notice list while the admin menu is built.
		 *
		 * admin_menu fires before admin_init, so both admin_init passes are too late for these.
		 */
		public function unhook_pre_menu_vendor_notices() : void {
			$this->unhook_popup_maker_promo_alerts();
		}

		/**
		 * Remove Popup Maker's remote notice feed, review request, tracking opt-in and translation request.
		 *
		 * Must stay on init. PUM_Utils_Alerts::append_alert_count() reads pum_alert_list on
		 * admin_menu and get_alerts() caches the result in a static, so from admin_init the
		 * removal succeeds, changes nothing, and looks like success.
		 *
		 * Removing the feed's callback also stops its request, and stops a copy already cached in
		 * the pum_plugin_notices transient from being printed.
		 *
		 * Not used: unhooking PUM_Utils_Alerts::admin_notices, which prints the licence, upgrade
		 * and version alerts too.
		 * Popup Maker 1.25.0, feed 1.24.0. docs/plugins/popup-maker.md
		 */
		private function unhook_popup_maker_promo_alerts() : void {
			if ( ! class_exists( 'PUM_Utils_Alerts' ) ) {
				// Not installed.
			} else {
				$removed_count = 0;

				foreach ( self::POPUP_MAKER_PROMO_ALERT_CALLBACKS as $alert_callback ) {
					$priority = has_filter( 'pum_alert_list', $alert_callback );

					if ( false === $priority ) {
						// Not in this version, or not offered to this user.
					} else {
						remove_filter( 'pum_alert_list', $alert_callback, $priority );
						++$removed_count;
						$this->log( 'popup-maker', sprintf( 'Removed %s from pum_alert_list priority %d.', implode( '::', $alert_callback ), $priority ) );
					}
				}

				if ( 0 === $removed_count ) {
					$this->log( 'popup-maker', 'No known promotional callbacks on pum_alert_list; no action taken.' );
				}
			}
		}

		/**
		 * Remove the "Upgrade to Pro" bar from the top of Popup Maker's admin screens.
		 *
		 * Not used: the vendor's POPUP_MAKER_DISABLE_UPSELLS constant. It also strips the upgrade
		 * tabs and locked Pro previews from the vendor's own editors, which are out of scope.
		 * Popup Maker 1.25.0. docs/plugins/popup-maker.md
		 */
		private function unhook_popup_maker_upsell_bar() : void {
			if ( false !== has_action( 'in_admin_header', [ 'PUM_Upsell', 'notice_bar_display' ] ) ) {
				remove_action( 'in_admin_header', [ 'PUM_Upsell', 'notice_bar_display' ] );
				$this->log( 'popup-maker', 'Removed PUM_Upsell::notice_bar_display from in_admin_header.' );
			}
		}

		/**
		 * Remove Custom Thank You for WooCommerce's "How do you like…? Leave Feedback" review request.
		 *
		 * CTYW_Settings' constructor adds it to admin_notices at the default priority when the
		 * plugin file loads, and the vendor keeps the instance in the global $ctyw_settings.
		 *
		 * Not used: answering pre_option_ctyw_notice_dismiss with '1'. It would work, but the
		 * instance is reachable, so the unhook is the lower mechanism. The WooCommerce-missing
		 * notice is CTYW_Init's, and stays.
		 * Custom Thank You for WooCommerce 1.1.6. docs/plugins/custom-thank-you-for-woocommerce.md
		 */
		public function unhook_ctyw_review_notice() : void {
			global $ctyw_settings;

			if ( ! is_a( $ctyw_settings, 'CTYW_Settings' ) ) {
				// Not installed.
			} else {
				$review_callback = [ $ctyw_settings, 'ctyw_admin_notice' ];
				$priority        = has_action( 'admin_notices', $review_callback );

				if ( false === $priority ) {
					$this->log( 'custom-thank-you-for-woocommerce', 'CTYW_Settings is loaded but ctyw_admin_notice is not on admin_notices.' );
				} else {
					remove_action( 'admin_notices', $review_callback, $priority );
					$this->log( 'custom-thank-you-for-woocommerce', sprintf( 'Removed CTYW_Settings::ctyw_admin_notice from admin_notices priority %d.', $priority ) );
				}
			}
		}

		/**
		 * Remove UpdraftPlus's "Thank you for installing UpdraftPlus!" cross-sell panel.
		 *
		 * UpdraftPlus_Admin's constructor adds it to all_admin_notices, only on index.php and
		 * only once the backup directory is 28 days old. The constructor runs from
		 * UpdraftPlus::admin_menu, before admin_init, and the vendor keeps the instance in
		 * the global $updraftplus_admin.
		 * UpdraftPlus 1.26.7. docs/plugins/updraftplus.md
		 */
		public function unhook_updraftplus_dashboard_panel() : void {
			global $updraftplus_admin;

			if ( ! is_a( $updraftplus_admin, 'UpdraftPlus_Admin' ) ) {
				// Not installed.
			} else {
				$panel_callback = [ $updraftplus_admin, 'show_admin_notice_ad' ];
				$priority       = has_action( 'all_admin_notices', $panel_callback );

				if ( false === $priority ) {
					// Not the dashboard, not yet 28 days old, or dismissed by the site owner.
				} else {
					remove_action( 'all_admin_notices', $panel_callback, $priority );
					$this->log( 'updraftplus', sprintf( 'Removed UpdraftPlus_Admin::show_admin_notice_ad from all_admin_notices priority %d.', $priority ) );
				}
			}
		}

		/**
		 * Remove SureRank's "Changed a permalink? SureRank Pro automatically redirects old
		 * URLs" upsell, and the enqueue of the React bundle that draws it.
		 *
		 * render_notice prints an empty #surerank-admin-notice mount; the bundle fills it.
		 * The loader builds Admin_Notice on plugins_loaded for every request, so
		 * get_instance() here returns that object rather than constructing one. With Pro
		 * active the constructor adds neither hook and has_action() finds nothing.
		 * The post and term hooks that arm the nudge are left: they only write
		 * surerank_nudges, which nothing renders once the notice is gone.
		 * SureRank 1.10.1. docs/plugins/surerank.md
		 */
		public function unhook_surerank_permalink_upsell() : void {
			$notice_class = 'SureRank\\Inc\\Admin\\Admin_Notice';

			if ( ! class_exists( $notice_class ) ) {
				// Not installed.
			} else {
				$notice = $notice_class::get_instance();

				$upsell_callbacks = [
					'admin_notices'         => [ $notice, 'render_notice' ],
					'admin_enqueue_scripts' => [ $notice, 'admin_enqueue_scripts' ],
				];

				foreach ( $upsell_callbacks as $hook_name => $upsell_callback ) {
					$priority = has_action( $hook_name, $upsell_callback );

					if ( false === $priority ) {
						// Pro is active, or the site has no pretty permalinks.
					} else {
						remove_action( $hook_name, $upsell_callback, $priority );
						$this->log( 'surerank', sprintf( 'Removed Admin_Notice::%s from %s priority %d.', $upsell_callback[1], $hook_name, $priority ) );
					}
				}
			}
		}

		/**
		 * Remove Inisev's review request and its Backup Migration cross-sell banner.
		 *
		 * Both are shared Inisev\Subs modules that Copy & Delete Posts constructs in a closure
		 * on its own cdp_loaded action and discards. Each constructor hooks wp_loaded, which
		 * adds the notice and a banner-only asset enqueue, so both are there by admin_init.
		 * Whichever Inisev plugin loads a class first owns it, so matching by class covers
		 * every sibling that ships these modules.
		 *
		 * Not used: defining IRB_H_CHECK_LOADED or NEW_BB_BANNER_H_HTML_LOADED ahead of the
		 * vendor. They are once-per-request flags between Inisev plugins, not opt-outs.
		 * Copy & Delete Posts 1.5.6. docs/plugins/copy-delete-posts.md
		 */
		public function unhook_inisev_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'Inisev\\Subs\\Inisev_Review', 'display_review', 'inisev' );
			$this->remove_discarded_instance_callback( 'admin_enqueue_scripts', 'Inisev\\Subs\\Inisev_Review', 'add_assets', 'inisev' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Inisev\\Subs\\New_BB_Banner', 'display_banner', 'inisev' );
			$this->remove_discarded_instance_callback( 'admin_enqueue_scripts', 'Inisev\\Subs\\New_BB_Banner', 'add_assets', 'inisev' );
		}

		/**
		 * Remove Magical Addons for Elementor's Pro bundle sales notice and its review request.
		 *
		 * Both are static callbacks, so they are named directly. display_review_notice exists
		 * only up to 1.4.6; on 1.5.0 has_action() finds nothing and no line is logged. The
		 * Elementor-missing, version and theme-builder dependency notices are separate callbacks.
		 * mgaddons_admin_scripts is left hooked: its stylesheet also carries rules for other
		 * admin markup.
		 * Magical Addons for Elementor 1.5.0, review request 1.4.6.
		 * docs/plugins/magical-addons-for-elementor.md
		 */
		public function unhook_magical_addons_promos() : void {
			// Case matters: the class is declared madAdminInfo, and a static callback is keyed
			// by literal string, so a mismatch removes nothing and looks like success.
			$promo_callbacks = [
				[ 'madAdminInfo', 'display_sales_notice' ],
				[ 'madAdminInfo', 'display_review_notice' ],
			];

			foreach ( $promo_callbacks as $promo_callback ) {
				if ( false === has_action( 'admin_notices', $promo_callback ) ) {
					// Not installed, or this version does not register it.
				} else {
					remove_action( 'admin_notices', $promo_callback );
					$this->log( 'magical-addons-for-elementor', sprintf( 'Removed %s::%s from admin_notices.', $promo_callback[0], $promo_callback[1] ) );
				}
			}
		}

		/**
		 * Remove Skyboot Custom Icons' "Skyboot Pro is Coming Soon!" waitlist notice and its
		 * "Enjoying Skyboot Custom Icons?" review request.
		 *
		 * The main plugin file runs `new Skb_Cife_Admin();` inside an anonymous plugins_loaded
		 * closure and keeps nothing, so no singleton or global reaches the instance. The
		 * Elementor-missing, Elementor-version and PHP-version notices belong to
		 * Skb_Cife_Base and are untouched. Neither notice exists before 1.2.0.
		 *
		 * Not used: the skb_cife_is_pro filter and SKB_CIFE_PRO_VERSION constant, which hide
		 * the waitlist notice only by unlocking the PRO add-on's locked features.
		 * Skyboot Custom Icons for Elementor 1.2.0.
		 * docs/plugins/skyboot-custom-icons-for-elementor.md
		 */
		public function unhook_skyboot_icons_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'Skb_Cife_Admin', 'upgrade_notice', 'skyboot-custom-icons-for-elementor' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Skb_Cife_Admin', 'review_notice', 'skyboot-custom-icons-for-elementor' );
		}

		/**
		 * Remove Challan's translation-volunteer request, its ZATCA and GST Pro banners, and
		 * the WebAppick Insights usage-tracking opt-in.
		 *
		 * includes/notices/admin-notice-for-review.php ends `new Challan_Notifications();` and
		 * keeps nothing. Each callback adds its own dismiss script, so removing it takes the
		 * script too. The ZATCA banner registers only on an ar/ary locale and the GST banner
		 * only for an IN store country or hi_IN; elsewhere nothing is found and a line is logged.
		 *
		 * Insights is a protected property of Woo_Invoice_WebAppickAPI::get_instance(); the
		 * public $promotion on that singleton is a different object. Insights adds its notice
		 * from an init closure, before admin_init. Its namespace is renamed per product
		 * (CTXFeed\AppServices in Product Feed), so this class name covers Challan only.
		 *
		 * Not used: pre_option_ answers to the vendor's dismissal options. The three gates take
		 * different shapes, ZATCA's sentinel is the misspelled 'showen_zatca_banner', and the
		 * Insights option is keyed on the plugin's folder name. Not used either:
		 * challan_promotions_source_url, already empty by default, so Promotions renders nothing.
		 * The not-writable, WooCommerce-missing and font-download notices are named functions
		 * and stay. Challan 3.7.90. docs/plugins/webappick-pdf-invoice-for-woocommerce.md
		 */
		public function unhook_challan_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'Challan_Notifications', 'woo_invoice_translation_request', 'webappick-pdf-invoice-for-woocommerce' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Challan_Notifications', 'woo_invoice_free_saudi_zatca_notice', 'webappick-pdf-invoice-for-woocommerce' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Challan_Notifications', 'woo_invoice_free_gst_notice', 'webappick-pdf-invoice-for-woocommerce' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Challan\\AppServices\\Insights', 'admin_notice', 'webappick-pdf-invoice-for-woocommerce' );
		}

		/**
		 * Remove 404 to 301's "give it a 5-star rating" review request.
		 *
		 * Admin\Admin's constructor runs `new Notices\Review();` and keeps nothing, so the
		 * aioseo404To301()->admin singleton does not reach it. maybeShowNotice adds the dismiss
		 * script itself, so removing it takes the script too. Only 4.0.4 registers it; 4.0.3
		 * ships the class with nothing calling it.
		 * 404 to 301 4.0.4. docs/plugins/404-to-301.md
		 */
		public function unhook_404_to_301_review_notice() : void {
			// Not All in One SEO's own AIOSEO\Plugin\Common\Admin\Notices\Review; the namespace
			// differs by vendor product, and that notice is not claimed here.
			$this->remove_discarded_instance_callback( 'admin_notices', 'AIOSEO\\FourNotFour\\Admin\\Notices\\Review', 'maybeShowNotice', '404-to-301' );
		}

		/**
		 * Remove Check & Log Email's newsletter sign-up pointer and its review request.
		 *
		 * The pointer is a wp-pointer drawn by ck_mail-newsletter-script, which does nothing
		 * else; removing its enqueue callback leaves the pointer nothing to open. It is
		 * enqueued by `new Check_Email_Newsletter();`, which discards the instance.
		 *
		 * The review notice and its dismiss script come from Check_Email_Review, added on
		 * init. wpchill_check_email() does not reach it: add_loadie() rejects it for not
		 * implementing Loadie, so the instance is never stored.
		 *
		 * Not used: pre_option_check-email-rate-time with __return_true. The gate is
		 * `time() > $value`, and true compares as 1, so that shows the nag. Not used either:
		 * ck_mail_localize_filter, a general script-data filter shared with the deactivation
		 * feedback form, not an opt-out.
		 * Check & Log Email 2.0.16. docs/plugins/check-email.md
		 */
		public function unhook_check_email_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_enqueue_scripts', 'Check_Email_Newsletter', 'ck_mail_enqueue_newsletter_js', 'check-email' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'CheckEmail\\Core\\Check_Email_Review', 'five_star_wp_rate_notice', 'check-email' );
			$this->remove_discarded_instance_callback( 'admin_print_footer_scripts', 'CheckEmail\\Core\\Check_Email_Review', 'ajax_script', 'check-email' );
		}

		/**
		 * Remove Simple Custom Post Order's "please consider rating it" review request.
		 *
		 * class-simple-review.php ends `new SCPO_Review_Notice();` (`new Simple_Review();`
		 * before 2.8.9), so nothing holds the instance. Its init() adds the notice and its
		 * dismiss script from inside the vendor's own init callback, before admin_init.
		 * 2.5.10 to 2.8.6 register them on an init/10 callback added during init/10, which
		 * never runs; nothing is found there and a line is logged.
		 *
		 * Both class names are kept: 2.8.9 renamed the class with nothing else changed, and
		 * sites still on 2.8.7/2.8.8 carry the old one. The absent class is skipped silently.
		 *
		 * Not used: pre_option_simple-rate-time with __return_true. The gate is
		 * `time() > $value`, and true compares as 1, so that shows the nag.
		 * The "select which post types to order" setup notice is SCPO_Engine's, and stays.
		 * Simple Custom Post Order 2.8.8 and 2.8.12. docs/plugins/simple-custom-post-order.md
		 */
		public function unhook_simple_custom_post_order_review_notice() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'SCPO_Review_Notice', 'five_star_wp_rate_notice', 'simple-custom-post-order' );
			$this->remove_discarded_instance_callback( 'admin_print_footer_scripts', 'SCPO_Review_Notice', 'ajax_script', 'simple-custom-post-order' );
			$this->remove_discarded_instance_callback( 'admin_notices', 'Simple_Review', 'five_star_wp_rate_notice', 'simple-custom-post-order' );
			$this->remove_discarded_instance_callback( 'admin_print_footer_scripts', 'Simple_Review', 'ajax_script', 'simple-custom-post-order' );
		}

		/**
		 * Remove WP Mail Bank's "Leave a 5 Star Review" notice.
		 *
		 * Mail_Bank_Admin_Notices is declared and instantiated inside a function hooked to
		 * init, so the instance is a local with nothing holding it. The vendor's database
		 * upgrade prompt and its plugin-conflict notice are separate callbacks and are
		 * untouched. WP Mail Bank 4.0.14. docs/plugins/wp-mail-bank.md
		 */
		public function unhook_mail_bank_review_notice() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'Mail_Bank_Admin_Notices', 'mb_display_admin_notices', 'wp-mail-bank' );
		}

		/**
		 * Remove Converter for Media's review request, PRO upsell and seasonal sale notices.
		 *
		 * All six of the vendor's notices are rendered by NoticeIntegrator::load_notice, one
		 * throwaway integrator per notice, so admin_notices cannot tell them apart. Each
		 * integrator also registers its dismiss handler on wp_ajax_<option>, one hook name per
		 * notice, which is what identifies the instance holding the notice we want.
		 *
		 * The handler was renamed in 6.7.5. Keep both names: a miss leaves every notice in
		 * place, and older versions are still in use.
		 * Converter for Media 6.7.5 and 6.7.4. docs/plugins/webp-converter-for-media.md
		 */
		public function unhook_webp_converter_promos() : void {
			$integrator_class = 'WebpConverter\\Notice\\NoticeIntegrator';

			if ( ! class_exists( $integrator_class ) ) {
				return;
			}

			$promotional_notice_options = [
				'webpc_notice_thanks',      // Review request.
				'webpc_notice_pro_version', // PRO upsell carrying a discount coupon.
				'webpc_notice_bf2026',      // Black Friday sale.
			];

			$dismiss_handlers = [
				'handle_ajax_disable', // 6.7.5 onwards.
				'set_disable_value',   // Up to 6.7.4.
			];

			foreach ( $promotional_notice_options as $notice_option ) {
				$found = null;

				foreach ( $dismiss_handlers as $dismiss_handler ) {
					$found = $this->find_instance_callback( 'wp_ajax_' . $notice_option, $integrator_class, $dismiss_handler, 'webp-converter' );

					if ( null !== $found ) {
						break;
					}
				}

				if ( null === $found ) {
					// The vendor registers these on every request, so a miss means a rename.
					$this->log( 'webp-converter', sprintf( 'No known dismiss handler on wp_ajax_%s; no action taken.', $notice_option ) );
					continue;
				}

				$notice_callback = [ $found['function'][0], 'load_notice' ];

				foreach ( [ 'admin_notices', 'network_admin_notices' ] as $notice_hook ) {
					$notice_priority = has_action( $notice_hook, $notice_callback );

					if ( false === $notice_priority ) {
						// is_available()/is_active() said no; nothing was hooked.
						continue;
					}

					remove_action( $notice_hook, $notice_callback, $notice_priority );
					$this->log( 'webp-converter', sprintf( 'Removed %s from %s priority %d.', $notice_option, $notice_hook, $notice_priority ) );
				}
			}
		}

		/**
		 * Remove Easy FancyBox's review request.
		 *
		 * A static callback, so it is named directly. The sibling admin_notice callback
		 * is a Pro version-compatibility warning and is left alone.
		 * Easy FancyBox 2.3.22. docs/plugins/easy-fancybox.md
		 */
		public function unhook_easy_fancybox_review_request() : void {
			$review_callback = [ 'easyFancyBox_Admin', 'show_review_request' ];

			if ( false !== has_action( 'admin_notices', $review_callback ) ) {
				remove_action( 'admin_notices', $review_callback );
				$this->log( 'easy-fancybox', 'Removed easyFancyBox_Admin::show_review_request from admin_notices.' );
			}
		}

		/**
		 * Remove Happy Elementor Addons' review notices and tracking opt-in.
		 *
		 * The two review callbacks are static, so they are named directly. The Appsero
		 * opt-in is reached through the plugin's own singleton.
		 * Happy Elementor Addons 3.23.1. docs/plugins/ht-mega-and-happy-addons.md
		 */
		public function unhook_happy_addons_promos() : void {
			// The sibling Classes\Notice carries a campaign window that closed in March
			// 2025, so it is not targeted. See the doc before adding it back.
			$review_callback = [ '\\Happy_Addons\\Elementor\\Classes\\Review', 'ha_void_grid_display_admin_notice' ];

			if ( false !== has_action( 'admin_notices', $review_callback ) ) {
				remove_action( 'admin_notices', $review_callback );
				$this->log( 'happy-addons', 'Removed Review::ha_void_grid_display_admin_notice from admin_notices.' );
			}

			$this->unhook_happy_addons_appsero_optin();
		}

		/**
		 * Remove the Appsero tracking opt-in notice Happy Addons bundles.
		 */
		private function unhook_happy_addons_appsero_optin() : void {
			$base_class = '\\Happy_Addons\\Elementor\\Base';

			if ( ! class_exists( $base_class ) || ! method_exists( $base_class, 'instance' ) ) {
				return;
			}

			$base = $base_class::instance();

			if ( ! is_object( $base ) || ! isset( $base->appsero ) || ! is_object( $base->appsero )
				|| ! isset( $base->appsero->insights ) || ! is_object( $base->appsero->insights ) ) {
				// Appsero not initialised on this request.
			} else {
				remove_action( 'admin_notices', [ $base->appsero->insights, 'admin_notice' ] );
				$this->log( 'happy-addons', 'Removed Appsero Insights::admin_notice from admin_notices.' );
			}
		}

		/**
		 * Remove Essential Blocks' campaign notices.
		 *
		 * Its bundled PriyoMukul\WPNotice bank holds only promotional notices — two
		 * seasonal upsells, a review request and a tracking opt-in — so removing the
		 * renderer takes nothing operational. The Facebook token expiry notice is a
		 * separate callback and survives.
		 * Essential Blocks 6.4.3. docs/plugins/essential-blocks.md
		 */
		public function unhook_essential_blocks_campaigns() : void {
			$cache_bank_class = '\\PriyoMukul\\WPNotice\\Utils\\CacheBank';

			if ( ! class_exists( $cache_bank_class ) || ! method_exists( $cache_bank_class, 'get_instance' ) ) {
				return;
			}

			$cache_bank = $cache_bank_class::get_instance();

			if ( ! is_object( $cache_bank ) ) {
				$this->log( 'essential-blocks', 'CacheBank not reachable; no action taken.' );
			} else {
				remove_action( 'admin_notices', [ $cache_bank, 'notices' ] );
				remove_action( 'admin_footer', [ $cache_bank, 'scripts' ] );
				$this->log( 'essential-blocks', 'Removed CacheBank::notices from admin_notices.' );
			}
		}

		/**
		 * Remove QuadLayers' cross-sell and review notice.
		 *
		 * Their wp-notice-plugin-promote package is bundled in every QuadLayers plugin
		 * and guarded with class_exists, so one removal covers the range. The separate
		 * wp-notice-plugin-required package, which prints dependency notices, is
		 * untouched. Insta Gallery 5.0.8. docs/plugins/quadlayers.md
		 */
		public function unhook_quadlayers_promote_notice() : void {
			$this->remove_discarded_instance_callback(
				'admin_notices',
				'\\QuadLayers\\WP_Notice_Plugin_Promote\\Load',
				'admin_notices',
				'quadlayers'
			);
		}

		/**
		 * Remove BdThemes' review requests, usage-tracking opt-in and deals banner.
		 *
		 * Both plugins bundle the same feedback-hub SDK, forked per plugin so the class
		 * name differs; Element Pack also bundles the DCI insights SDK. All three objects
		 * are constructed and discarded — each class declares a get_instance() its own
		 * bootstrap never calls, so the static holder stays null and remove_action() has
		 * nothing to name. Licence, Elementor-dependency and mini-cart-conflict notices
		 * are separate callbacks and survive.
		 *
		 * The deals banner is a static callback, named directly. Every BdThemes free
		 * plugin ships its own copy behind a class_exists() guard, so one removal covers
		 * them all. Its "Up To 86% Off" admin menu entry is the vendor's own menu and is
		 * left alone.
		 * Element Pack Pro 7.11.2, Ultimate Post Kit 4.6.0.
		 * docs/plugins/bdthemes-element-pack.md, docs/plugins/ultimate-post-kit.md
		 */
		public function unhook_bdthemes_promos() : void {
			$this->remove_discarded_instance_callback(
				'admin_notices',
				'RC_Reviews_Collector',
				'display_global_notice',
				'bdthemes-element-pack'
			);
			$this->remove_discarded_instance_callback(
				'admin_notices',
				'Insights_SDK',
				'display_global_notice',
				'bdthemes-element-pack'
			);
			$this->remove_discarded_instance_callback(
				'admin_notices',
				'Ultimate_Post_Kit_Reviews_Collector',
				'display_global_notice',
				'ultimate-post-kit'
			);

			// Case matters: _wp_filter_build_unique_id() keys a static callback by literal
			// string, so a mismatch here removes nothing and looks like success.
			$deals_callback = [ 'BdThemes_Deals_Biggopti', 'render' ];

			if ( false !== has_action( 'admin_notices', $deals_callback ) ) {
				remove_action( 'admin_notices', $deals_callback );
				$this->log( 'bdthemes', 'Removed BdThemes_Deals_Biggopti::render from admin_notices.' );
			}
		}

		/**
		 * Remove MonsterInsights' menu tooltip, review request and WPConsent cross-sell.
		 *
		 * The tooltip is a floating upsell bubble anchored to the Insights menu item rather
		 * than a notice, so it hangs off adminmenu. It and the cross-sell are plain named
		 * functions. MonsterInsights_Review is constructed and discarded at the foot of its
		 * own file, so remove_action() has nothing to name.
		 *
		 * The vendor's own hide_am_notices switch is not used: its settings screen describes
		 * it as also hiding deprecation and required-configuration notices.
		 * MonsterInsights 11.2.0. docs/plugins/google-analytics-for-wordpress.md
		 */
		public function unhook_monsterinsights_promos() : void {
			if ( ! defined( 'MONSTERINSIGHTS_VERSION' ) ) {
				// Not installed.
			} else {
				if ( false === has_action( 'adminmenu', 'monsterinsights_get_admin_menu_tooltip' ) ) {
					$this->log( 'monsterinsights', 'monsterinsights_get_admin_menu_tooltip not registered on adminmenu; no action taken.' );
				} else {
					remove_action( 'adminmenu', 'monsterinsights_get_admin_menu_tooltip' );
					$this->log( 'monsterinsights', 'Removed monsterinsights_get_admin_menu_tooltip from adminmenu.' );
				}

				if ( false === has_action( 'admin_notices', 'monsterinsights_wpconsent_install_notice' ) ) {
					$this->log( 'monsterinsights', 'monsterinsights_wpconsent_install_notice not registered on admin_notices; no action taken.' );
				} else {
					remove_action( 'admin_notices', 'monsterinsights_wpconsent_install_notice' );
					$this->log( 'monsterinsights', 'Removed monsterinsights_wpconsent_install_notice from admin_notices.' );
				}

				$this->remove_discarded_instance_callback( 'admin_notices', 'MonsterInsights_Review', 'review_request', 'monsterinsights' );
			}
		}

		/**
		 * Remove ExactMetrics' menu tooltip, review request and WPConsent cross-sell.
		 *
		 * ExactMetrics is MonsterInsights' codebase renamed, and every rule mirrors
		 * unhook_monsterinsights_promos(). The tooltip hangs off adminmenu, not a notice
		 * hook. ExactMetrics_Review is constructed and discarded at the foot of its own file.
		 *
		 * The vendor's own hide_am_notices switch is not used: its settings screen describes
		 * it as also hiding deprecation and required-configuration notices.
		 * The tooltip exists in Lite only, so on ExactMetrics Pro its line logs as not registered.
		 * ExactMetrics 10.3.0. docs/plugins/google-analytics-dashboard-for-wp.md
		 */
		public function unhook_exactmetrics_promos() : void {
			if ( ! defined( 'EXACTMETRICS_VERSION' ) ) {
				// Not installed.
			} else {
				if ( false === has_action( 'adminmenu', 'exactmetrics_get_admin_menu_tooltip' ) ) {
					$this->log( 'exactmetrics', 'exactmetrics_get_admin_menu_tooltip not registered on adminmenu; no action taken.' );
				} else {
					remove_action( 'adminmenu', 'exactmetrics_get_admin_menu_tooltip' );
					$this->log( 'exactmetrics', 'Removed exactmetrics_get_admin_menu_tooltip from adminmenu.' );
				}

				if ( false === has_action( 'admin_notices', 'exactmetrics_wpconsent_install_notice' ) ) {
					$this->log( 'exactmetrics', 'exactmetrics_wpconsent_install_notice not registered on admin_notices; no action taken.' );
				} else {
					remove_action( 'admin_notices', 'exactmetrics_wpconsent_install_notice' );
					$this->log( 'exactmetrics', 'Removed exactmetrics_wpconsent_install_notice from admin_notices.' );
				}

				$this->remove_discarded_instance_callback( 'admin_notices', 'ExactMetrics_Review', 'review_request', 'exactmetrics' );
			}
		}

		/**
		 * Remove UserFeedback's "give it a 5-star review" request.
		 *
		 * The same Awesome Motive review class as MonsterInsights_Review, renamed:
		 * class-userfeedback-review.php ends `new UserFeedback_Review();` and keeps nothing.
		 *
		 * Not used: hide_am_notices. It is read only by this notice in UserFeedback, but it is
		 * a key of the userfeedback_settings array, so answering it means filtering the whole
		 * option, and userfeedback_save_options() and userfeedback_update_option() both write
		 * back whatever get_option() returns, which would store the forced value. Not used either:
		 * pre_option_userfeedback_review, which would be a bespoke method for a gate the
		 * MonsterInsights family already handles with this reader.
		 * UserFeedback Lite 1.12.0. docs/plugins/userfeedback-lite.md
		 */
		public function unhook_userfeedback_review_request() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'UserFeedback_Review', 'review_request', 'userfeedback-lite' );
		}

		/**
		 * Remove PDF Embedder's "give it a 5-star rating" review request and its footer rating text.
		 *
		 * Admin::init() runs `( new WPorgReview() )->hooks();` on admin_init/10 and keeps nothing,
		 * so the notice goes through the $wp_filter reader. Not used: pre_option_wppdf_review
		 * answering `dismissed`, which would be a bespoke method for a gate the reader already
		 * handles. The footer text is Admin::render_page_footer, on the admin_footer_text filter
		 * at priority 1; that Admin instance is reachable through pdf_embedder()->admin(), so it is
		 * named directly. The PHP-version notice in requirements.php is a separate closure and stays.
		 * PDF Embedder 5.0.2. docs/plugins/pdf-embedder.md
		 */
		public function unhook_pdf_embedder_review_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_notices', 'PDFEmbedder\\Admin\\WPorgReview', 'display_review', 'pdf-embedder' );

			if ( ! function_exists( 'pdf_embedder' ) || ! class_exists( 'PDFEmbedder\\Admin\\Admin' ) ) {
				// Not installed.
			} else {
				$pdf_embedder_admin = pdf_embedder()->admin();

				if ( ! $pdf_embedder_admin instanceof \PDFEmbedder\Admin\Admin || false === has_filter( 'admin_footer_text', [ $pdf_embedder_admin, 'render_page_footer' ] ) ) {
					$this->log( 'pdf-embedder', 'Installed, but Admin::render_page_footer is not on admin_footer_text; no action taken.' );
				} else {
					remove_filter( 'admin_footer_text', [ $pdf_embedder_admin, 'render_page_footer' ], 1 );
					$this->log( 'pdf-embedder', 'Removed Admin::render_page_footer from admin_footer_text priority 1.' );
				}
			}
		}

		/**
		 * Mechanism 4: drop a stored notification the vendor has already banked.
		 *
		 * For vendors that write notices into an option and render them from a shared
		 * store, unhooking the producer only ever governs sites that have not been nagged
		 * yet. This runs before the store's own renderer and asks the vendor to drop the
		 * entry, which is a durable change to the vendor's own data — so it is reserved for
		 * IDs that carry nothing operational, and each one is named.
		 */
		public function remove_stored_vendor_notifications() : void {
			$this->remove_rank_math_stored_promos();
		}

		/**
		 * Remove Rank Math's stored PRO upsell and review request.
		 *
		 * Notification_Center::display() also renders redirection, 404-monitor,
		 * plugin-conflict and database-migration notices, so the renderer cannot be
		 * unhooked. remove_by_id() is the vendor's own dismiss path: it blanks the entry's
		 * id, and update_storage() then drops it on shutdown.
		 * Rank Math SEO 1.0.278. docs/plugins/seo-by-rank-math.md
		 */
		private function remove_rank_math_stored_promos() : void {
			if ( ! function_exists( 'rank_math' ) ) {
				// Not installed.
			} else {
				$notification_centre = rank_math()->notification;

				if ( ! is_object( $notification_centre ) || ! method_exists( $notification_centre, 'remove_by_id' )
					|| ! method_exists( $notification_centre, 'has_notification' ) ) {
					$this->log( 'seo-by-rank-math', 'Notification centre not reachable; no action taken.' );
				} else {
					foreach ( self::RANK_MATH_PROMO_NOTIFICATION_IDS as $notification_id ) {
						if ( ! $notification_centre->has_notification( $notification_id ) ) {
							// Never banked on this site, or already removed by an earlier request.
							continue;
						}

						$notification_centre->remove_by_id( $notification_id );
						$this->log( 'seo-by-rank-math', sprintf( 'Removed stored notification %s.', $notification_id ) );
					}
				}
			}
		}

		/**
		 * Dismiss Enable Media Replace's stored "New Beta Feature" announcement.
		 *
		 * Registered on admin_notices, not through remove_stored_vendor_notifications():
		 * all_admin_notices fires after admin_notices, which is where this store renders.
		 *
		 * NoticeController::admin_notices() also renders the S3-Offload compatibility
		 * warning, the "File successfully replaced" result and remote notices, so the
		 * renderer stays. The vendor's emr/feature/remote_notice filter is not used: it
		 * gates that same renderer, not only the remote fetch. The producer,
		 * UIHelper::featureNotice(), is called inline from the Replace media page callback,
		 * so there is no hook to remove either.
		 *
		 * dismiss() is the vendor's own close-button path. Do not swap in
		 * removeNoticeByID(): the next visit to the Replace screen re-queues a removed
		 * notice, whereas a dismissed one stays stored and makePersistent() skips it.
		 * Enable Media Replace 4.2.2. docs/plugins/enable-media-replace.md
		 */
		public function dismiss_enable_media_replace_stored_promos() : void {
			$controller_class = 'EnableMediaReplace\\Notices\\NoticeController';

			if ( ! class_exists( $controller_class ) ) {
				// Not installed.
			} elseif ( ! method_exists( $controller_class, 'getInstance' ) || ! method_exists( $controller_class, 'getNoticeByID' ) ) {
				$this->log( 'enable-media-replace', 'Notice store not reachable; no action taken.' );
			} else {
				$notice_store = $controller_class::getInstance();
				$is_dismissed = false;

				foreach ( self::ENABLE_MEDIA_REPLACE_PROMO_NOTICE_IDS as $notice_id ) {
					$notice = $notice_store->getNoticeByID( $notice_id );

					if ( ! is_object( $notice ) || $notice->isDismissed() ) {
						// Never banked on this site, or already dismissed.
						continue;
					}

					$notice->dismiss();
					$is_dismissed = true;
					$this->log( 'enable-media-replace', sprintf( 'Dismissed stored notice %s.', $notice_id ) );
				}

				if ( $is_dismissed ) {
					$notice_store->update();
				} else {
					// Nothing changed, so the store is not rewritten.
				}
			}
		}

		/**
		 * Mechanism 2, for producers that only run inside a REST request.
		 */
		public function unhook_rest_rendered_promos() : void {
			$this->unhook_rank_math_dashboard_feed();
		}

		/**
		 * Remove the rankmath.com blog feed from Rank Math's dashboard widget.
		 *
		 * The widget mixes the site's own 404, redirection and analytics figures with a
		 * vendor news feed, but the feed is a separate callback on the vendor's own
		 * rank_math/dashboard/widget action, so the figures survive. This also drops the
		 * wp_remote_get to rankmath.com made on render.
		 *
		 * Dashboard_Widget is constructed and discarded in Common::__construct(), which
		 * RankMath::setup() reaches on every request. It declares namespace RankMath despite
		 * living in includes/admin/, so the class is RankMath\Dashboard_Widget, not
		 * RankMath\Admin\Dashboard_Widget.
		 * Rank Math SEO 1.0.278. docs/plugins/seo-by-rank-math.md
		 */
		private function unhook_rank_math_dashboard_feed() : void {
			$this->remove_discarded_instance_callback(
				'rank_math/dashboard/widget',
				'RankMath\\Dashboard_Widget',
				'dashboard_widget_feed',
				'seo-by-rank-math'
			);
		}

		/**
		 * Mechanism 2, for producers that themselves run on admin_init.
		 */
		public function unhook_early_vendor_notices() : void {
			$this->unhook_wpcode_promos();
			$this->unhook_freemius_promos();
			$this->unhook_bsf_analytics_optin_notice();
			$this->unhook_astra_theme_wc_upsell();
			$this->unhook_wpforms_review_promos();
			$this->unhook_wp_mail_smtp_review_request();
		}

		/**
		 * Remove WP Mail SMTP's review request before it registers its notice.
		 *
		 * Review::admin_notices() is the producer: it runs on admin_init at the default
		 * priority and does nothing but add review_request to admin_notices (or to
		 * network_admin_notices on multisite), so removing it covers both. The instance is
		 * discarded by `( new Review() )->hooks();` in Admin\Area.
		 * WP Mail SMTP 4.9.0. docs/plugins/wp-mail-smtp.md
		 */
		public function unhook_wp_mail_smtp_review_request() : void {
			$this->remove_discarded_instance_callback( 'admin_init', 'WPMailSMTP\\Admin\\Review', 'admin_notices', 'wp-mail-smtp' );
		}

		/**
		 * Remove WPForms Lite's review request and its admin-footer rating text.
		 *
		 * Both belong to a discarded WPForms_Review instance; review_request builds its
		 * notice from admin_init at the default priority, so it is removed before that runs.
		 * WPForms Lite 2.0.1.1. docs/plugins/wpforms-lite.md
		 */
		public function unhook_wpforms_review_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_init', 'WPForms_Review', 'review_request', 'wpforms-lite' );
			$this->remove_discarded_instance_callback( 'admin_footer_text', 'WPForms_Review', 'admin_footer', 'wpforms-lite' );
		}

		/**
		 * Remove the Astra theme's "Upgrade to Business Toolkit" notice on WooCommerce screens.
		 *
		 * Registered from after_setup_theme priority 99 onto admin_init at the default
		 * priority, so it is removed before that runs. The callback is static, so it is
		 * named directly rather than through the $wp_filter reader.
		 * Astra theme 4.13.11. docs/plugins/astra-theme.md
		 */
		public function unhook_astra_theme_wc_upsell() : void {
			// Case matters: _wp_filter_build_unique_id() keys a static callback by literal
			// string, so a mismatch here removes nothing and looks like success.
			$astra_wc_upsell_callback = 'Astra_Admin_Settings::upgrade_to_pro_wc_notice';

			if ( ! class_exists( 'Astra_Admin_Settings' ) ) {
				// Astra theme not active.
			} elseif ( false === has_action( 'admin_init', $astra_wc_upsell_callback ) ) {
				$this->log( 'astra-theme', 'Astra_Admin_Settings::upgrade_to_pro_wc_notice not registered on admin_init; no action taken.' );
			} else {
				remove_action( 'admin_init', $astra_wc_upsell_callback );
				$this->log( 'astra-theme', 'Removed Astra_Admin_Settings::upgrade_to_pro_wc_notice from admin_init.' );
			}
		}

		/**
		 * Remove the bsf-analytics usage-tracking opt-in notice.
		 *
		 * The library constructs BSF_Analytics on init and discards the instance, so the
		 * callback is matched by class rather than named. It queues the notice from an
		 * admin_init callback at the default priority, so it is removed before that runs.
		 * The loader builds one instance for every Brainstorm Force plugin on the site,
		 * so this covers all of them at once.
		 * CartFlows 3.2.0, bsf-analytics 1.1.29.
		 * docs/plugins/cartflows.md, docs/plugins/brainstorm-force.md
		 */
		public function unhook_bsf_analytics_optin_notice() : void {
			$this->remove_discarded_instance_callback( 'admin_init', 'BSF_Analytics', 'option_notice', 'bsf-analytics' );
		}

		/**
		 * Remove WPCode's review request, Pro Tip upsell and library promo.
		 *
		 * These build their notices from admin_init callbacks at the default priority,
		 * so they are removed before those run rather than after. The plugin's notice
		 * framework and its Pro/Lite conflict notice are left alone.
		 * WPCode 2.3.9. docs/plugins/insert-headers-and-footers.md
		 */
		public function unhook_wpcode_promos() : void {
			$this->remove_discarded_instance_callback( 'admin_init', 'WPCode_Review', 'review_request', 'wpcode' );
			$this->remove_discarded_instance_callback( 'admin_footer_text', 'WPCode_Review', 'admin_footer', 'wpcode' );
			$this->remove_discarded_instance_callback( 'admin_init', 'WPCode_Features_Notices', 'maybe_show_notices', 'wpcode' );

			if ( false !== has_action( 'admin_init', 'wpcode_maybe_add_library_connect_notice' ) ) {
				remove_action( 'admin_init', 'wpcode_maybe_add_library_connect_notice' );
				$this->log( 'wpcode', 'Removed wpcode_maybe_add_library_connect_notice from admin_init.' );
			}
		}

		/**
		 * Remove Freemius's trial and affiliate notice producers for each claimed module.
		 *
		 * Both run from admin_init at the default priority, so they are removed before
		 * those run. Unhooking rather than using the SDK's own show_trial filter is
		 * deliberate: _add_trial_notice() tests for an already-stored sticky and adds a
		 * menu counter bubble *before* it consults that filter, so the filter alone would
		 * leave a badge the site owner could never clear.
		 * Featured Images in RSS 1.7.3, Freemius SDK 2.13.4.
		 * Role Based Pricing for WooCommerce 2.0.0, Freemius SDK 2.13.2.
		 * Menu Image 3.13, Freemius SDK 2.12.1.
		 * Goal Tracker 1.1.6, Freemius SDK 2.11.0.
		 * Digital Goods for WooCommerce Checkout 3.8.6, Freemius SDK 2.13.5.
		 * docs/plugins/featured-images-for-rss-feeds.md,
		 * docs/plugins/role-and-customer-based-pricing-for-woocommerce.md,
		 * docs/plugins/menu-image.md, docs/plugins/goal-tracker-ga.md,
		 * docs/plugins/woo-checkout-for-digital-goods.md
		 */
		public function unhook_freemius_promos() : void {
			$this->unhook_freemius_module_promos( self::FIRSS_FREEMIUS_MODULE_ID );
			$this->unhook_freemius_module_promos( self::RACBPFW_FREEMIUS_MODULE_ID );
			$this->unhook_freemius_module_promos( self::MENU_IMAGE_FREEMIUS_MODULE_ID );
			$this->unhook_freemius_module_promos( self::GOAL_TRACKER_FREEMIUS_MODULE_ID );
			$this->unhook_freemius_module_promos( self::WCDG_FREEMIUS_MODULE_ID );
		}

		/**
		 * Remove one Freemius module's trial and affiliate notice producers from admin_init.
		 *
		 * Each module registers its own pair on its own instance, so a module left out of
		 * unhook_freemius_promos() keeps its menu badge even though its stored sticky is hidden.
		 */
		private function unhook_freemius_module_promos( int $module_id ) : void {
			$freemius_module = $this->get_freemius_module( $module_id );

			if ( null === $freemius_module ) {
				// Freemius has not booted, or this module is not installed.
			} else {
				remove_action( 'admin_init', [ $freemius_module, '_add_trial_notice' ] );
				remove_action( 'admin_init', [ $freemius_module, '_add_affiliate_program_notice' ] );
				$this->log( 'freemius', sprintf( 'Removed trial and affiliate notice producers for module %d from admin_init.', $module_id ) );
			}
		}

		/**
		 * Hide Freemius's promotional stickies at render, leaving its other notices alone.
		 *
		 * Freemius suppresses a notice on any value that is not exactly true, so the
		 * incoming value is passed straight back for ids we do not claim.
		 *
		 * @param mixed $show_notice Whether Freemius intends to render this notice.
		 * @param array $notice      Freemius message, keyed id, type, manager_id, plugin.
		 * @return mixed
		 */
		public function hide_freemius_promo_notice( $show_notice, $notice ) {
			$notice_id = ( is_array( $notice ) && isset( $notice['id'] ) ) ? $notice['id'] : '';

			if ( in_array( $notice_id, self::FREEMIUS_PROMO_NOTICE_IDS, true ) ) {
				$manager_id = ( is_array( $notice ) && isset( $notice['manager_id'] ) ) ? $notice['manager_id'] : '';
				$this->log( 'freemius', sprintf( 'Hid sticky notice "%s" for %s.', $notice_id, $manager_id ) );
				$show_notice = false;
			} else {
				// Every other Freemius notice renders on the vendor's own terms.
			}

			return $show_notice;
		}

		/**
		 * Report UserFeedback's recommended plugin as installed and active, so its widget skips the pitch.
		 *
		 * Only dashboard-widget.js reads recommended_plugin_is_installed and _is_activated, and
		 * only to choose between the Install and Activate variants of the Duplicator line. The
		 * onboarding wizard's "recommended_plugins" group is a different key and is not touched.
		 * The survey entry figures in the same widget are site data and stay, which is why the
		 * widget is not removed with remove_meta_box().
		 */
		public function hide_userfeedback_recommended_plugin( $script_data ) {
			if ( is_array( $script_data ) && array_key_exists( 'recommended_plugin_is_installed', $script_data ) ) {
				$script_data['recommended_plugin_is_installed'] = true;
				$script_data['recommended_plugin_is_activated'] = true;
			} else {
				// Vendor changed the data shape; pass it through rather than guess.
			}

			return $script_data;
		}

		/**
		 * Turn WPChill's telemetry off before its core reads the config.
		 *
		 * enabled is tested twice: setup_hooks() returns before scheduling cron or adding
		 * the consent script, and is_enabled() returns before it registers the consent
		 * notice on admin_notices. One key reaches both.
		 */
		public function disable_wpchill_telemetry( $telemetry_config ) {
			if ( is_array( $telemetry_config ) ) {
				$telemetry_config['enabled'] = false;
			} else {
				// Vendor changed the config shape; pass it through rather than guess.
			}

			return $telemetry_config;
		}

		/**
		 * Answer Premium Addons' pointer priority with a value its sale pointer rejects.
		 *
		 * The pointer prints only when absint( priority ) is 1. Do not simplify -2 to 0,
		 * false, or a larger positive number: the vendor resets an empty value, or one
		 * above 1, to 1, writes that to the database and prints the pointer. -1 also
		 * prints it, through absint(). The sale pointer is the option's only reader.
		 *
		 * Premium Addons for Elementor 4.11.129. docs/plugins/premium-addons-for-elementor.md
		 */
		public function answer_premium_addons_pointer_priority() : int {
			return -2;
		}

		/**
		 * Report UpdraftPlus's autobackup advert as dismissed, without writing the option.
		 *
		 * It is printed on update-core.php by core_upgrade_preamble, and on the single plugin
		 * and theme update screens by admin_action_upgrade_pluginortheme. Both gate on
		 * updraftplus_dismissedautobackup, as does the notices library's own dismissal check.
		 *
		 * A future timestamp, not __return_true: the gates are `$value > time()` and
		 * `time() < $value`, and true compares as 1, so that shows the advert.
		 *
		 * Not used: removing core_upgrade_preamble, or __return_empty_string on
		 * updraftplus_autobackup_blurb. With Premium, that same callback and filter print the
		 * autobackup addon's "back up before updating" checkbox. Not used either: the
		 * UPDRAFTPLUS_NOADS_B constant. It also changes UpdraftPlus's own settings screen and
		 * its backup report emails.
		 * UpdraftPlus 1.26.7. docs/plugins/updraftplus.md
		 */
		public function answer_updraftplus_autobackup_dismissed() : int {
			$this->log( 'updraftplus', 'Answered updraftplus_dismissedautobackup as dismissed.' );

			return PHP_INT_MAX;
		}

		/**
		 * Report Dynamic Visibility's promo notices as dismissed, without writing user meta.
		 *
		 * Notices::action_admin_notices() skips a queued notice when
		 * get_user_meta( $user, 'dve_dismissed_' . $dismiss_key, true ) is truthy. A
		 * non-null return here short-circuits that read; [ true ] because core unwraps
		 * index 0 for a single read. Every other key gets the incoming value back, which is
		 * null unless another filter has already answered it.
		 *
		 * Not used: removing action_admin_notices from Plugin::instance()->notices. That
		 * renders the whole queue, so any operational notice a later version queues there
		 * would go too, and instance() constructs the plugin if the autoloader reaches the
		 * class before the vendor's own Plugin::instance() call. The init closure that
		 * queues the promos also loads the textdomain and the plugin-row links, so it is not
		 * a target either.
		 * Dynamic Visibility for Elementor 6.0.6. docs/plugins/dynamic-visibility-for-elementor.md
		 */
		public function answer_dynamic_visibility_promo_dismissed( $meta_value, $user_id, $meta_key ) {
			if ( null === $meta_value && in_array( $meta_key, self::DYNAMIC_VISIBILITY_PROMO_DISMISS_KEYS, true ) ) {
				$meta_value = [ true ];
				$this->log( 'dynamic-visibility-for-elementor', 'Answered ' . $meta_key . ' as dismissed.' );
			}

			return $meta_value;
		}

		/**
		 * Report Ele Custom Skin's AICOM cross-sell notice as dismissed, without writing user meta.
		 *
		 * ECS_AICOM_Promo::render_notice() and enqueue_assets() both skip on
		 * (bool) get_user_meta( $user, 'ecs_aicom_notice_dismissed', true ). [ true ] because
		 * core unwraps index 0 for a single read; every other key gets the incoming value back.
		 *
		 * Not used: the $wp_filter reader on ECS_AICOM_Promo::render_notice. It would work, but
		 * the vendor's own gate is reachable, and the reader is the last resort.
		 * The banner on the vendor's own ECS → Modules screen reads no dismissal meta and is
		 * left alone: it is a vendor screen, out of scope by construction.
		 * Ele Custom Skin 4.3.16. docs/plugins/ele-custom-skin.md
		 */
		public function answer_ele_custom_skin_aicom_dismissed( $meta_value, $user_id, $meta_key ) {
			if ( null === $meta_value && self::ELE_CUSTOM_SKIN_AICOM_DISMISS_META === $meta_key ) {
				$meta_value = [ true ];
				$this->log( 'ele-custom-skin', 'Answered ' . $meta_key . ' as dismissed.' );
			}

			return $meta_value;
		}

		/**
		 * Report Acowebs' newsletter sign-up form as dismissed, without writing user meta.
		 *
		 * The form and its stylesheet are both skipped when
		 * get_user_meta( $user, 'acowebs_optin_done', true ) is truthy. [ true ] because core
		 * unwraps index 0 for a single read; every other key gets the incoming value back.
		 *
		 * Not used: remove_action() on Acowebs_Feedback_Optin::render_notice. It is static and
		 * would work, but Product Addons renders the same form from its own class
		 * (Acowebs\WCPA\Free\Feedback), so that needs a rule per plugin.
		 * Not used: the acowebs_feedback_api_url filter. It is where the form posts to, shared
		 * with the deactivation feedback, and does not hide anything.
		 * Checkout Field Editor 3.0.11, Dynamic Pricing With Discount Rules 5.1.3, Product
		 * Addons 3.1.13. docs/plugins/checkout-field-editor-and-manager-for-woocommerce.md
		 */
		public function answer_acowebs_newsletter_dismissed( $meta_value, $user_id, $meta_key ) {
			if ( null === $meta_value && self::ACOWEBS_NEWSLETTER_DISMISS_META === $meta_key ) {
				$meta_value = [ true ];
				$this->log( 'acowebs', 'Answered ' . $meta_key . ' as dismissed.' );
			}

			return $meta_value;
		}

		/**
		 * Drop ThemeGrill's seasonal sale notice, and keep its unlicensed-product notice.
		 *
		 * Each entry is one candidate notice, keyed by product. From SDK 1.0.7 the vendor swaps
		 * in "X isn't getting updates" when a Pro product has no active licence, and marks the
		 * link utm_term=unlicensed instead of utm_term=free. Only a known sale is dropped, so a
		 * renamed marker brings the sale back rather than hiding the licence notice.
		 *
		 * SDK 1.0.6 and earlier set no utm_term and have no licence wording. They are recognised
		 * by the missing link_label key, which 1.0.7 added in the same change.
		 * SDK 1.0.5 to 1.0.7, User Registration 5.3.5. docs/plugins/user-registration.md
		 */
		public function hide_themegrill_sale_notice( $sale_notices ) {
			if ( is_array( $sale_notices ) ) {
				foreach ( $sale_notices as $product_key => $sale_notice ) {
					if ( ! is_array( $sale_notice ) || empty( $sale_notice['sale_url'] ) ) {
						// Not a shape we know; the vendor's renderer decides.
						continue;
					}

					$is_before_licence_wording = ! isset( $sale_notice['link_label'] );
					$is_marked_as_sale         = false !== strpos( $sale_notice['sale_url'], 'utm_term=free' );

					if ( $is_before_licence_wording || $is_marked_as_sale ) {
						unset( $sale_notices[ $product_key ] );
						$this->log( 'themegrill-sdk', 'Removed the seasonal sale notice.' );
					} else {
						$this->log( 'themegrill-sdk', 'Kept a sale notice not marked utm_term=free; expected for an unlicensed product.' );
					}
				}
			} else {
				// Vendor changed the shape; pass it through rather than guess.
			}

			return $sale_notices;
		}

		/**
		 * Remove User Registration's review and survey requests from its custom-notice list.
		 *
		 * The vendor renders one notice at a time from this list, so the email-failure and
		 * suspicious-registration alerts that share it are left in place.
		 *
		 * Not used: removing UR_Admin_Notices::render_custom_notices, which prints those alerts too.
		 * User Registration 5.3.5. docs/plugins/user-registration.md
		 */
		public function remove_user_registration_promo_notices( $custom_notices ) {
			if ( is_array( $custom_notices ) ) {
				foreach ( $custom_notices as $notice_key => $custom_notice ) {
					if ( isset( $custom_notice['id'] ) && in_array( $custom_notice['id'], self::USER_REGISTRATION_PROMO_NOTICE_IDS, true ) ) {
						unset( $custom_notices[ $notice_key ] );
						$this->log( 'user-registration', 'Removed ' . $custom_notice['id'] . ' from the notice list.' );
					}
				}
			} else {
				// Vendor changed the shape; pass it through rather than guess.
			}

			return $custom_notices;
		}

		/**
		 * Report Sequential Order Numbers Pro's onboarding status 'complete' as 'updated', without writing the option.
		 *
		 * Onboarding_Tips::add_onboarding_notices() shows the setup prompt on 'onboard' and the
		 * newsletter sign-up on 'complete', and nothing on any other value. should_onboard()
		 * tests only for 'onboard', so 'complete' has no other reader. 'updated' is the vendor's
		 * own "complete without the merchant's sign-up" status, set by its Lifecycle on upgrade.
		 *
		 * Not used: removing add_onboarding_notices. It is the same callback as the setup
		 * prompt, and the Onboarding_Tips instance is discarded when it is constructed.
		 * Not used: the admin notice handler. SV_WC_Admin_Notice_Handler has no filter, and its
		 * dismissed list is one array in user meta, so a read-time answer would mean merging.
		 * Sequential Order Numbers Pro 1.21.8. docs/plugins/woocommerce-sequential-order-numbers-pro.md
		 */
		public function answer_sequential_order_numbers_onboarding_status( $onboarding_status ) {
			if ( 'complete' === $onboarding_status ) {
				$onboarding_status = 'updated';
				$this->log( 'woocommerce-sequential-order-numbers-pro', 'Answered onboarding status complete as updated.' );
			}

			return $onboarding_status;
		}

		/**
		 * Report a Flexible Checkout Fields promo notice as dismissed until 2099, without writing the option.
		 *
		 * FlexibleWishlistReview::is_active() and ReviewNotice::is_active() bail when
		 * strtotime( get_option( ... ) ) is later than now. A date string, not __return_true:
		 * strtotime( true ) is false, which the gate reads as "never dismissed".
		 *
		 * Not used: get_hookable_instance_by_class_name() on the plugin. All three
		 * NoticeIntegration objects share the class, it returns the first, and which notice
		 * each wraps is in a private property. The third is BlockCompatibility, the warning that
		 * the plugin does not work with the block checkout, and it stays.
		 * Flexible Checkout Fields 4.1.48. docs/plugins/flexible-checkout-fields.md
		 */
		public function answer_flexible_checkout_fields_notice_dismissed( $pre_option, string $option_name ) : string {
			$this->log( 'flexible-checkout-fields', 'Answered ' . $option_name . ' as dismissed.' );

			return self::FAR_FUTURE_DATE;
		}

		/**
		 * Freemius module instance by id, or null when it has not booted.
		 *
		 * get_instance_by_id() reads the SDK's existing registry and returns false when
		 * the module is absent. Freemius::instance() would construct one, so it is not
		 * used here.
		 */
		private function get_freemius_module( int $module_id ) : ?object {
			$freemius_module = null;

			if ( class_exists( 'Freemius' ) && method_exists( 'Freemius', 'get_instance_by_id' ) ) {
				$found_module = \Freemius::get_instance_by_id( $module_id );

				if ( is_object( $found_module ) ) {
					$freemius_module = $found_module;
				} else {
					// Freemius is loaded by another plugin, but not for this module.
				}
			} else {
				// No Freemius on this site.
			}

			return $freemius_module;
		}

		/**
		 * Mechanism 2, for vendors that only register once the screen is known.
		 */
		public function unhook_late_vendor_notices() : void {
			$this->unhook_elementor_promotion_banners();
			$this->unhook_elementskit_promos();
			$this->unhook_code_snippets_promotions();
		}

		/**
		 * Remove Wpmet's promotional notices from ElementsKit's shared libs.
		 *
		 * Each lib builds its notice from a separate admin_head callback, so removing
		 * those leaves the version and dependency notices — which the plugin creates
		 * directly — untouched. ElementsKit Lite 4.0.2. docs/plugins/elementskit-lite.md
		 */
		public function unhook_elementskit_promos() : void {
			$promo_callbacks = [
				[ '\\Wpmet\\Libs\\Rating', 'fire' ],
				[ '\\Wpmet\\Libs\\Banner', 'display_content' ],
				[ '\\Wpmet\\Libs\\Emailkit', 'emailkit_admin_head' ],
				[ '\\ElementsKit_Lite\\Libs\\Pro_Label\\Init', 'show_go_pro_notice' ],
			];

			foreach ( $promo_callbacks as $promo_callback ) {
				$this->remove_discarded_instance_callback(
					'admin_head',
					$promo_callback[0],
					$promo_callback[1],
					'elementskit'
				);
			}
		}

		/**
		 * Remove WP Swings' remotely-configured seasonal offer banners.
		 *
		 * Plain named functions, so no instance is needed. The first name is shared by
		 * every WP Swings plugin and guarded with function_exists, so whichever loads
		 * first owns it. Gift Cards Lite 3.2.10, Subscriptions 2.0.2.
		 * docs/plugins/wp-swings.md
		 */
		public function unhook_wp_swings_offer_banners() : void {
			$offer_banner_callbacks = [
				'wps_banner_notification_plugin_html',
				'wps_giftcard_notification_plugin_html',
				'wps_sfw_banner_notification_html',
			];

			foreach ( $offer_banner_callbacks as $offer_banner_callback ) {
				if ( false === has_action( 'admin_notices', $offer_banner_callback ) ) {
					// Not registered on this site.
					continue;
				}

				remove_action( 'admin_notices', $offer_banner_callback );
				$this->log( 'wp-swings', sprintf( 'Removed %s from admin_notices.', $offer_banner_callback ) );
			}
		}

		/**
		 * Replace Premium Addons' notice dispatcher with its dependency check alone.
		 *
		 * One callback prints the Elementor dependency notice and three promos. Both
		 * methods are public, so the dispatcher is swapped for the operational half
		 * rather than the promos being dismissed on the site owner's behalf.
		 * Premium Addons for Elementor 4.11.129. docs/plugins/premium-addons-for-elementor.md
		 */
		public function unhook_premium_addons_promos() : void {
			$notices_class = '\\PremiumAddons\\Admin\\Includes\\Admin_Notices';

			if ( ! class_exists( $notices_class ) || ! method_exists( $notices_class, 'get_instance' ) ) {
				return;
			}

			$notices = $notices_class::get_instance();

			if ( ! is_object( $notices ) || ! method_exists( $notices, 'required_plugins_check' ) ) {
				// Without the dependency check to put back, removing the dispatcher would
				// lose an operational notice. Leave the promos rather than risk that.
				$this->log( 'premium-addons', 'required_plugins_check not reachable; no action taken.' );
			} else {
				remove_action( 'admin_notices', [ $notices, 'admin_notices' ] );
				add_action( 'admin_notices', [ $notices, 'required_plugins_check' ] );
				$this->log( 'premium-addons', 'Swapped admin_notices dispatcher for required_plugins_check.' );
			}
		}

		/**
		 * Remove Forminator's dashboard promo and its review request.
		 *
		 * Forminator 1.57.2. docs/plugins/forminator.md
		 */
		public function unhook_forminator_dashboard_promo() : void {
			if ( ! class_exists( 'Forminator_Core' ) || ! method_exists( '\\Forminator_Core', 'get_instance' ) ) {
				return;
			}

			$forminator_core = \Forminator_Core::get_instance();

			if ( ! is_object( $forminator_core ) || ! isset( $forminator_core->admin ) || ! is_object( $forminator_core->admin ) ) {
				$this->log( 'forminator', 'Installed, but the admin object is not reachable; no action taken.' );
			} else {
				remove_action( 'admin_notices', [ $forminator_core->admin, 'promote_free_plan' ] );
				remove_action( 'admin_enqueue_scripts', [ $forminator_core->admin, 'promote_free_plan_scripts' ] );
				remove_action( 'admin_notices', [ $forminator_core->admin, 'show_rating_notice' ] );
				$this->log( 'forminator', 'Removed promote_free_plan and show_rating_notice from admin_notices.' );
			}
		}

		/**
		 * Remove ShapedPlugin's review request, footer rating text and seasonal offer banner.
		 *
		 * All three go through the $wp_filter reader. Dashboard_Notice is constructed and
		 * discarded in Admin::__construct(), so it has nothing to name.
		 *
		 * ShapedPlugin_Offer_Banner does have an instance() singleton, and it is deliberately
		 * not used: main.php only calls it behind the SHAPEDPLIUGIN_OFFER_BANNER_LOADED mutex
		 * (the vendor's typo, not ours), so on a site where a sibling ShapedPlugin product won
		 * that mutex this plugin's copy was never constructed — and calling instance() would
		 * construct it and *add* the banner hooks. The reader only ever matches what is
		 * already registered.
		 *
		 * That mutex also bounds the rule: the live banner may belong to a sibling plugin's
		 * namespace, which this does not match. WooCommerce-missing and cross-install notices
		 * are separate callbacks and survive.
		 * Product Slider for WooCommerce 2.8.13. docs/plugins/woo-product-slider.md
		 */
		public function unhook_shapedplugin_promos() : void {
			$notice_class = 'ShapedPlugin\\WooProductSlider\\Admin\\Notices\\Dashboard_Notice';
			$banner_class = 'ShapedPlugin\\WooProductSlider\\Admin\\Notices\\ShapedPlugin_Offer_Banner';

			$this->remove_discarded_instance_callback( 'admin_notices', $notice_class, 'display_admin_notice', 'woo-product-slider' );
			$this->remove_discarded_instance_callback( 'admin_footer_text', $notice_class, 'admin_footer', 'woo-product-slider' );
			$this->remove_discarded_instance_callback( 'admin_notices', $banner_class, 'render_offer_banner', 'woo-product-slider' );
		}

		/**
		 * Remove Complianz's "leave a review" notice.
		 *
		 * cmplz_review::this() returns the stored instance and never constructs one, so it is
		 * safe to call — unlike ShapedPlugin's accessor. The vendor registers the notice only
		 * when its own gate passes (free build, not multisite, activated over a month ago and
		 * not yet dismissed), so "not registered" is the normal steady state here and is left
		 * silent rather than logged as drift.
		 * Complianz's compliance warnings come from a different object and survive.
		 * Complianz GDPR 7.5.5. docs/plugins/complianz-gdpr.md
		 */
		public function unhook_complianz_review_notice() : void {
			if ( ! class_exists( 'cmplz_review' ) ) {
				// Not installed.
			} else {
				$complianz_review = \cmplz_review::this();

				if ( ! is_object( $complianz_review ) ) {
					// Class loaded but never constructed.
				} elseif ( false === has_action( 'admin_notices', [ $complianz_review, 'show_leave_review_notice' ] ) ) {
					// Vendor gate not met; nothing queued. Expected, so not logged.
				} else {
					remove_action( 'admin_notices', [ $complianz_review, 'show_leave_review_notice' ] );
					$this->log( 'complianz-gdpr', 'Removed cmplz_review::show_leave_review_notice from admin_notices.' );
				}
			}
		}

		/**
		 * Remove Custom Post Type UI's Pro upsell notice.
		 *
		 * A plain named function at an explicit priority, so it is named directly.
		 * Custom Post Type UI 1.19.3. docs/plugins/custom-post-type-ui.md
		 */
		public function unhook_cptui_pro_upsell() : void {
			if ( false !== has_action( 'admin_notices', 'cptui_pro_upsell_notification' ) ) {
				remove_action( 'admin_notices', 'cptui_pro_upsell_notification', 11 );
				$this->log( 'custom-post-type-ui', 'Removed cptui_pro_upsell_notification from admin_notices priority 11.' );
			}
		}

		/**
		 * Remove Novamira's "Novamira Pro is here." welcome notice.
		 *
		 * A plain named function at the default priority, registered when the plugin file loads.
		 * The "Get Pro" submenu entry, plugin-row link and Connect-page card are left alone:
		 * they are the vendor's own menu and screen. The vendor's NOVAMIRA_PRO_VERSION check is
		 * not an opt-out: it is the Pro plugin's own constant, and defining it fakes Pro.
		 * Novamira 1.12.7. docs/plugins/novamira.md
		 */
		public function unhook_novamira_pro_welcome_notice() : void {
			if ( false !== has_action( 'admin_notices', 'novamira_render_pro_welcome_notice' ) ) {
				remove_action( 'admin_notices', 'novamira_render_pro_welcome_notice' );
				$this->log( 'novamira', 'Removed novamira_render_pro_welcome_notice from admin_notices.' );
			}
		}

		/**
		 * Remove Ele Custom Skin's legacy "Ele Custom Skin PRO is out … Get it now!" banner.
		 *
		 * A plain named function at the default priority, in includes/pro-features.php, which
		 * only the ECS Legacy module loads (on by default for sites upgraded from 3.x). Its
		 * boot runs from elementor/init, so the hook exists by LATE_PRIORITY.
		 * The "Requires Elementor" notice is a closure in ecs_init() and stays.
		 * Ele Custom Skin 4.3.16. docs/plugins/ele-custom-skin.md
		 */
		public function unhook_ele_custom_skin_pro_notice() : void {
			if ( false !== has_action( 'admin_notices', 'ecs_admin_notice' ) ) {
				remove_action( 'admin_notices', 'ecs_admin_notice' );
				$this->log( 'ele-custom-skin', 'Removed ecs_admin_notice from admin_notices.' );
			}
		}

		/**
		 * Remove Relevanssi's seasonal campaign notice (Black Friday Week 2026: 30% off Premium Annual).
		 *
		 * A plain named function at the default priority, added at file scope of lib/campaign-notice.php,
		 * which the plugin file requires on load. The function name and file are campaign-neutral;
		 * the dismissal meta key (relevanssi_black_friday_2026_notice_dismissed) is year-stamped, so it
		 * is not answered through get_user_metadata: that would stop matching at the next campaign.
		 * Premium ships the same file and the vendor already hides it there, so no licence state is
		 * touched. The "no index" and mbstring warnings are separate callbacks and stay.
		 * Relevanssi 4.28.10, Relevanssi Premium 2.31.12. docs/plugins/relevanssi.md
		 */
		public function unhook_relevanssi_campaign_notice() : void {
			if ( false !== has_action( 'admin_notices', 'relevanssi_render_campaign_notice' ) ) {
				remove_action( 'admin_notices', 'relevanssi_render_campaign_notice' );
				$this->log( 'relevanssi', 'Removed relevanssi_render_campaign_notice from admin_notices.' );
			}
		}

		/**
		 * Remove Product Feed Manager's seasonal sale banner (Black Friday 2026: 35% off Premium).
		 *
		 * A plain named function at the default priority, added when the plugin file loads.
		 * The function name has carried every campaign since at least 2.23.6 (Black Friday
		 * 2024); the gate and dismiss option are renamed per campaign, so they are not used.
		 * Not used: pre_option_wppfm_black_friday_promotion_2026_dismissed. It is year-stamped
		 * and would stop matching at the next campaign. The function also enqueues the
		 * banner's own stylesheet, so removing it takes that too.
		 * The old-logger conflict and cron memory-limit warnings are separate callbacks and stay.
		 * Product Feed Manager for WooCommerce 2.24.1. docs/plugins/wp-product-feed-manager.md
		 */
		public function unhook_wp_product_feed_manager_sale_banner() : void {
			if ( false !== has_action( 'admin_notices', 'wppfm_sales_promotion_notice' ) ) {
				remove_action( 'admin_notices', 'wppfm_sales_promotion_notice' );
				$this->log( 'wp-product-feed-manager', 'Removed wppfm_sales_promotion_notice from admin_notices.' );
			}
		}

		/**
		 * Remove Yoast Duplicate Post's "You've successfully installed" newsletter sign-up notice.
		 *
		 * A plain named function, added at the default priority from the vendor's own admin_init
		 * callback (also at 10), so it exists by LATE_PRIORITY. Multisite registers it on
		 * network_admin_notices instead, so both hooks are named.
		 * The vendor's duplicate_post_show_notice option is not answered through
		 * pre_site_option_: its settings screen renders that option as a checkbox, so a forced
		 * value would show there and be saved back.
		 * Yoast Duplicate Post 4.7. docs/plugins/duplicate-post.md
		 */
		public function unhook_duplicate_post_newsletter_notice() : void {
			foreach ( [ 'admin_notices', 'network_admin_notices' ] as $notice_hook ) {
				if ( false === has_action( $notice_hook, 'duplicate_post_show_update_notice' ) ) {
					continue;
				}

				remove_action( $notice_hook, 'duplicate_post_show_update_notice' );
				$this->log( 'duplicate-post', 'Removed duplicate_post_show_update_notice from ' . $notice_hook . '.' );
			}
		}

		/**
		 * Remove Code Snippets' competitor-plugin promotion notice.
		 *
		 * Seven Promotion_Base subclasses each target a different competitor's admin screens,
		 * and the screen lists are disjoint, so at most one is ever registered on a request —
		 * which is why matching the abstract parent once is complete. Runs on current_screen
		 * because the vendor only adds the notice from its own current_screen handler.
		 * Code Snippets 3.10.2. docs/plugins/code-snippets.md
		 */
		public function unhook_code_snippets_promotions() : void {
			$promotion_class = 'Code_Snippets\\Integration\\Promotions\\Notices\\Promotion_Base';
			$removed_count   = 0;

			// Plugin.php constructs Promotion_Manager twice, so the matching promotion is on
			// admin_notices twice and a single remove_action() leaves one still rendering.
			// The finder returns one entry per call, so loop until it stops matching.
			for ( $attempt = 0; $attempt < self::MAX_DUPLICATE_CALLBACKS; $attempt++ ) {
				$found = $this->find_instance_callback( 'admin_notices', $promotion_class, 'display_promotion', 'code-snippets' );

				if ( null === $found ) {
					break;
				}

				remove_action( 'admin_notices', $found['function'], $found['priority'] );
				$removed_count++;
			}

			if ( 0 === $removed_count ) {
				// No competitor screen matched, so the vendor queued nothing. Expected.
			} else {
				$this->log( 'code-snippets', sprintf( 'Removed %d Promotion_Base::display_promotion callback(s) from admin_notices.', $removed_count ) );
			}
		}

		/**
		 * Remove the single callback that prints Elementor's $plain_notices.
		 *
		 * Collateral and withdrawal conditions are in the doc.
		 * Elementor 4.2.4. docs/plugins/elementor.md
		 */
		public function unhook_elementor_notices() : void {
			if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
				return;
			}

			$admin_notices_component = $this->get_elementor_admin_notices_component();

			if ( null === $admin_notices_component ) {
				$this->log( 'elementor', 'Installed, but Admin_Notices component not reachable; no action taken.' );
			} else {
				remove_action( 'admin_notices', [ $admin_notices_component, 'admin_notices' ], 20 );
				$this->log( 'elementor', 'Removed Admin_Notices::admin_notices from admin_notices priority 20.' );
			}
		}

		/**
		 * Remove WPB Product Slider's five-star review notice.
		 *
		 * WPB WooCommerce Product Slider 2.4. docs/plugins/wpb-woocommerce-product-slider.md
		 */
		public function unhook_wpb_product_slider_review_notice() : void {
			$this->remove_discarded_instance_callback(
				'admin_notices',
				'WPB_WPS_Review_Notice',
				'maybe_show_notice',
				'wpb-product-slider'
			);
		}

		/**
		 * Remove Elementor's promotional banners from the promotions module.
		 *
		 * Runs on current_screen, not admin_init: wp-admin/admin.php calls
		 * set_current_screen() after admin_init, and Conversion_Banner only adds its
		 * in_admin_header callback once the screen is known.
		 * Elementor 4.2.4. docs/plugins/elementor.md
		 */
		public function unhook_elementor_promotion_banners() : void {
			$this->remove_discarded_instance_callback(
				'in_admin_header',
				'\\Elementor\\Modules\\Promotions\\Conversion_Banner',
				'render_banner_container',
				'elementor-promotions'
			);

			foreach ( [ 'Black_Friday', 'Birthday' ] as $pointer_class ) {
				$this->remove_discarded_instance_callback(
					'admin_print_footer_scripts-index.php',
					'\\Elementor\\Modules\\Promotions\\Pointers\\' . $pointer_class,
					'enqueue_notice',
					'elementor-promotions'
				);
			}

			add_action( 'admin_enqueue_scripts', [ $this, 'dequeue_elementor_promotion_assets' ], self::LATE_PRIORITY );
		}

		/**
		 * Drop the conversion banner's stylesheet and script.
		 *
		 * An anonymous callback enqueues them, so there is nothing to unhook by name;
		 * dequeuing by handle is the supported route. Harmless when nothing is enqueued.
		 */
		public function dequeue_elementor_promotion_assets() : void {
			wp_dequeue_style( 'e-conversion-banner' );
			wp_dequeue_script( 'e-conversion-banner' );
		}

		/**
		 * Remove one hooked callback belonging to a vendor object we cannot otherwise reach.
		 *
		 * Reads $wp_filter through find_instance_callback() below, which is the only place
		 * in this file permitted to touch it. It matches one class and one method and never
		 * inspects content, which is what separates it from the banned pattern. Every use
		 * needs its own write-up in docs/plugins/, and the first question is always whether
		 * mechanisms 1 to 3 really are all unavailable.
		 */
		private function remove_discarded_instance_callback( string $hook_name, string $class_name, string $method_name, string $rule_id ) : void {
			if ( ! class_exists( $class_name ) ) {
				// Not installed.
			} else {
				$found = $this->find_instance_callback( $hook_name, $class_name, $method_name, $rule_id );

				if ( null === $found ) {
					$this->log( $rule_id, sprintf( '%s::%s not registered on %s; no action taken.', $class_name, $method_name, $hook_name ) );
				} else {
					remove_action( $hook_name, $found['function'], $found['priority'] );
					$this->log( $rule_id, sprintf( 'Removed %s::%s from %s priority %d.', $class_name, $method_name, $hook_name, $found['priority'] ) );
				}
			}
		}

		/**
		 * Find the named method of an instance of the named class on a hook.
		 *
		 * The only place in this file permitted to read $wp_filter, and the reason
		 * remove_discarded_instance_callback() is split: a rule may need the instance
		 * itself to reach a sibling callback, not just the entry to remove.
		 *
		 * Returns the callback array and its priority, or null.
		 */
		private function find_instance_callback( string $hook_name, string $class_name, string $method_name, string $rule_id ) : ?array {
			global $wp_filter;

			$found = null;

			if ( ! isset( $wp_filter[ $hook_name ] ) || ! $wp_filter[ $hook_name ] instanceof \WP_Hook ) {
				// Not the WP_Hook shape used since 4.7.
				$this->log( $rule_id, sprintf( '%s is not a WP_Hook; no action taken.', $hook_name ) );
			} else {
				foreach ( $wp_filter[ $hook_name ]->callbacks as $priority => $callbacks_at_priority ) {
					foreach ( $callbacks_at_priority as $callback ) {
						if ( $this->is_instance_callback( $callback, $class_name, $method_name ) ) {
							$found = [
								'function' => $callback['function'],
								'priority' => $priority,
							];
							break 2;
						}
					}
				}
			}

			return $found;
		}

		/**
		 * Is this hook entry the named method on an instance of the named class?
		 */
		private function is_instance_callback( array $callback, string $class_name, string $method_name ) : bool {
			$is_match = false;

			if ( ! isset( $callback['function'] ) || ! is_array( $callback['function'] ) ) {
				// Named function, closure or static call; never a target.
			} elseif ( 2 !== count( $callback['function'] ) || ! is_object( $callback['function'][0] ) ) {
				// Class-name-and-method array rather than an instance method.
			} else {
				$is_match = $callback['function'][0] instanceof $class_name
					&& $method_name === $callback['function'][1];
			}

			return $is_match;
		}

		/**
		 * Remove core's Welcome panel from the dashboard, when the site owner opts in.
		 *
		 * Runs on admin_init: admin.php registers wp_welcome_panel after it loads
		 * mu-plugins, so at file scope there is nothing to remove.
		 */
		public function remove_core_welcome_panel() : void {
			if ( $this->is_constant_enabled( 'HEADWALL_NAG_CLEANUP_REMOVE_WELCOME_PANEL' ) ) {
				// Leaving the hook empty also drops the Screen Options checkbox, which
				// core gates on has_action().
				remove_action( 'welcome_panel', 'wp_welcome_panel' );
				$this->log( 'wordpress-core', 'Removed wp_welcome_panel from welcome_panel.' );
			} else {
				// Core output stays unless the site owner opts in.
			}
		}

		/**
		 * Elementor's Admin_Notices component, or null if it cannot be reached.
		 */
		private function get_elementor_admin_notices_component() : ?object {
			$component = null;

			if ( ! isset( \Elementor\Plugin::$instance ) || ! is_object( \Elementor\Plugin::$instance ) ) {
				// Elementor has not bootstrapped.
			} elseif ( ! isset( \Elementor\Plugin::$instance->admin ) || ! is_object( \Elementor\Plugin::$instance->admin ) ) {
				// Admin module absent; Elementor only builds it for admin requests.
			} elseif ( ! method_exists( \Elementor\Plugin::$instance->admin, 'get_component' ) ) {
				// Component API gone.
			} else {
				$candidate = \Elementor\Plugin::$instance->admin->get_component( 'admin-notices' );

				if ( is_object( $candidate ) && method_exists( $candidate, 'admin_notices' ) ) {
					$component = $candidate;
				} else {
					// Component renamed or removed.
				}
			}

			return $component;
		}

		/**
		 * Mechanism 3: remove promotional dashboard widgets before they render.
		 */
		public function remove_promotional_dashboard_widgets() : void {
			$widgets_to_remove = self::PROMOTIONAL_DASHBOARD_WIDGETS;

			if ( $this->is_constant_enabled( 'HEADWALL_NAG_CLEANUP_REMOVE_CORE_DASHBOARD_WIDGETS' ) ) {
				$widgets_to_remove = array_merge( $widgets_to_remove, self::CORE_DASHBOARD_WIDGETS );
			} else {
				// Core widgets stay unless the site owner opts in.
			}

			foreach ( $widgets_to_remove as $widget ) {
				// Read before removing: remove_meta_box() leaves a false entry behind either way.
				$registered_context = $this->find_dashboard_widget_context( $widget['widget_id'] );

				// Called whether or not the widget is registered yet: the false entry also stops
				// a later wp_add_dashboard_widget(), because add_meta_box() at 'core' priority
				// will not re-add a removed id. Do not move this inside the branch below.
				// A null screen resolves to the current one, covering all three dashboards.
				remove_meta_box( $widget['widget_id'], null, $widget['context'] );

				if ( null === $registered_context ) {
					// Not on this dashboard: vendor absent, or it registers later and is blocked.
				} elseif ( $registered_context === $widget['context'] ) {
					$this->log(
						$widget['vendor'],
						sprintf( 'Removed dashboard widget "%s" (%s).', $widget['widget_id'], $widget['reason'] )
					);
				} else {
					$this->log(
						$widget['vendor'],
						sprintf( 'Dashboard widget "%s" is registered in "%s", not "%s"; not removed.', $widget['widget_id'], $registered_context, $widget['context'] )
					);
				}
			}
		}

		/**
		 * The context a dashboard widget is live in on the current screen, or null.
		 *
		 * Reads $wp_meta_boxes by exact widget id only. A false entry is one already removed.
		 */
		private function find_dashboard_widget_context( string $widget_id ) : ?string {
			global $wp_meta_boxes;

			$registered_context = null;
			$screen             = get_current_screen();

			if ( null === $screen || ! isset( $wp_meta_boxes[ $screen->id ] ) || ! is_array( $wp_meta_boxes[ $screen->id ] ) ) {
				// No screen yet, or nothing registered on this dashboard.
			} else {
				foreach ( $wp_meta_boxes[ $screen->id ] as $context => $boxes_by_priority ) {
					foreach ( [ 'high', 'core', 'default', 'low' ] as $priority ) {
						if ( isset( $boxes_by_priority[ $priority ][ $widget_id ] ) && is_array( $boxes_by_priority[ $priority ][ $widget_id ] ) ) {
							$registered_context = (string) $context;
							break 2;
						}
					}
				}
			}

			return $registered_context;
		}

		/**
		 * Is a constant defined and truthy?
		 */
		private function is_constant_enabled( string $constant_name ) : bool {
			return defined( $constant_name ) && constant( $constant_name );
		}

		/**
		 * Log a suppression when HEADWALL_NAG_CLEANUP_DEBUG is set.
		 */
		private function log( string $rule_id, string $message ) : void {
			if ( $this->is_constant_enabled( 'HEADWALL_NAG_CLEANUP_DEBUG' ) ) {
				error_log( sprintf( '[headwall-nag-cleanup %s] %s: %s', self::VERSION, $rule_id, $message ) );
			} else {
				// Logging is off by default.
			}
		}
	}

	// Declared global so an include from inside a function still leaves the instance
	// reachable to remove_filter().
	global $headwall_nag_cleanup;

	$headwall_nag_cleanup = new Plugin();
	$headwall_nag_cleanup->run();
}
