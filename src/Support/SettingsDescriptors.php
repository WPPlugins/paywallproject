<?php
/**
 * Canonical settings descriptors grouped by product domain.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Canonical settings descriptors grouped by product domain.
 *
 * Each descriptor defines a default value, a sanitize type, and optional
 * constraint parameters (min, max, allowed, allow_empty). `secret` marks a
 * credential that reads never return, and `secret_fields` names the
 * credential fields in each row of a list setting.
 *
 * @package PaywallProjectAccess\Support
 */
final class SettingsDescriptors {

	/**
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	public static function domains(): array {
		return array(
			'general'            => array(
				'site_name'                => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'from_name'                => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'from_email'               => array(
					'default'  => '',
					'sanitize' => 'email',
				),
				'admin_notification_email' => array(
					'default'  => '',
					'sanitize' => 'email_list',
				),
				'admin_level_recipients'   => array(
					'default'  => array(),
					'sanitize' => 'level_recipients',
				),
				'currency'                 => array(
					'default'  => 'USD',
					'sanitize' => 'currency',
				),
				'currency_position'        => array(
					'default'  => 'left',
					'sanitize' => 'currency_position',
				),
				'thousand_separator'       => array(
					'default'     => ',',
					'sanitize'    => 'separator',
					'allow_empty' => true,
				),
				'decimal_separator'        => array(
					'default'     => '.',
					'sanitize'    => 'separator',
					'allow_empty' => false,
				),
				'number_decimals'          => array(
					'default'  => 2,
					'sanitize' => 'int',
					'min'      => 0,
					'max'      => 6,
				),
			),
			'pages'              => array(
				'page_for_subscribe'          => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'page_for_login'              => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'page_for_account'            => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'page_for_terms'              => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'login_redirect'              => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'registration_redirect'       => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'page_for_gift_subscriptions' => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'page_for_gift_redemptions'   => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
			),
			'restrictions'       => array(
				// One, not a handful. A single free read is enough to show a
				// reader what the writing is like, and every article past it is
				// one they had no reason to subscribe for.
				'meter_count'                => array(
					'default'  => 1,
					'sanitize' => 'int',
					'min'      => 0,
				),
				'meter_post_types'           => array(
					'default'  => array( 'post' ),
					'sanitize' => 'slug_array',
				),
				'restricted_post_types'      => array(
					'default'  => array( 'post' ),
					'sanitize' => 'slug_array',
				),
				'restricted_categories'      => array(
					'default'  => array(),
					'sanitize' => 'int_array',
				),
				'restricted_tags'            => array(
					'default'  => array(),
					'sanitize' => 'int_array',
				),
				'restriction_rules'          => array(
					'default'  => array(),
					'sanitize' => 'raw_array',
				),
				'content_restrictions'       => array(
					'default'  => array(),
					'sanitize' => 'raw_array',
				),
				'block_level_marker'         => array(
					'default'  => '<!--ppaccess-restrict-->',
					'sanitize' => 'text',
				),
				'lead_in_words'              => array(
					'default'  => 75,
					'sanitize' => 'int',
					'min'      => 0,
				),
				'free_window_days'           => array(
					'default'  => 0,
					'sanitize' => 'int',
					'min'      => 0,
				),
				'js_post_container'          => array(
					'default'  => ContentSelector::DEFAULT,
					'sanitize' => 'text',
				),
				'js_page_container'          => array(
					'default'  => ContentSelector::DEFAULT,
					'sanitize' => 'text',
				),
				'meter_period_value'         => array(
					'default'  => 30,
					'sanitize' => 'int',
					'min'      => 1,
				),
				'meter_period_unit'          => array(
					'default'  => 'days',
					'sanitize' => 'key',
					'allowed'  => array( 'hours', 'days', 'weeks', 'months' ),
				),
				'combined_restrictions'      => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'lapsed_free_access_enabled' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'lapsed_free_access_level'   => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'bypass_restriction_roles'   => array(
					'default'  => array( 'administrator' ),
					'sanitize' => 'slug_array',
				),
				'comment_gate_enabled'       => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'comment_gate_levels'        => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
			),
			'paywall'            => array(
				'paywall_message'                   => array(
					'default'  => 'Subscribe to keep reading.',
					'sanitize' => 'textarea',
				),
				'paywall_message_upgrade'           => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				// Which default words readers see: "Subscribe" or "Donate".
				// 'auto' follows the brand (see Brand::get( 'reader_wording' )).
				'reader_wording'                    => array(
					'default'  => 'auto',
					'sanitize' => 'key',
					'allowed'  => array( 'auto', 'subscription', 'donation' ),
				),
				'paywall_preset'                    => array(
					'default'  => 'default',
					'sanitize' => 'key',
					'allowed'  => array( 'default', 'economist', 'wsj', 'minimal', 'ft-classic' ),
				),
				'paywall_layout'                    => array(
					'default'  => 'inline',
					'sanitize' => 'key',
					'allowed'  => array( 'inline', 'modal' ),
				),
				'paywall_fade_color'                => array(
					'default'  => '#ffffff',
					'sanitize' => 'hex',
				),
				'paywall_show_plans'                => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'paywall_plan_ids'                  => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
				'paywall_modal_trigger'             => array(
					'default'  => 'load',
					'sanitize' => 'key',
					'allowed'  => array( 'load', 'scroll', 'exit' ),
				),
				'paywall_modal_delay'               => array(
					'default'  => 6,
					'sanitize' => 'int',
					'min'      => 0,
				),
				'paywall_modal_inline_checkout'     => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'paywall_free_registration_enabled' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'paywall_free_registration_level'   => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'free_reg_blocked_domains'          => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'paywall_free_heading'              => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_free_subhead'              => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'paywall_free_cta_label'            => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_free_footer_text'          => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_free_footer_link_label'    => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_free_cta_url'              => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'paywall_free_show_login'           => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'paywall_subscribe_heading'         => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_subscribe_subhead'         => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'paywall_subscribe_cta_label'       => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_subscribe_cta_url'         => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'paywall_subscribe_show_login'      => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				// Sparse list of per-category free/subscribe heading+subhead overrides.
				// Sanitized in SaveSettingsHandler (nested structure).
				'paywall_category_copy_overrides'   => array(
					'default'  => array(),
					'sanitize' => 'raw_array',
				),
				'paywall_past_due_heading'          => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_past_due_subhead'          => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_past_due_cta_label'        => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_upgrade_heading'           => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_upgrade_subhead'           => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'paywall_upgrade_cta_label'         => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'paywall_upgrade_cta_url'           => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'comment_gate_guest_heading'        => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'comment_gate_guest_subhead'        => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'comment_gate_guest_cta_label'      => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'comment_gate_guest_cta_url'        => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'comment_gate_guest_show_login'     => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'comment_gate_upgrade_heading'      => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'comment_gate_upgrade_subhead'      => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				'comment_gate_upgrade_cta_label'    => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'comment_gate_upgrade_cta_url'      => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'paywall_box_bg'                    => array(
					'default'  => '',
					'sanitize' => 'hex_or_empty',
				),
				'paywall_box_text'                  => array(
					'default'  => '',
					'sanitize' => 'hex_or_empty',
				),
				'paywall_box_button_bg'             => array(
					'default'  => '',
					'sanitize' => 'hex_or_empty',
				),
				'paywall_box_button_text'           => array(
					'default'  => '',
					'sanitize' => 'hex_or_empty',
				),
				'paywall_box_terms_text'            => array(
					'default'  => '',
					'sanitize' => 'hex_or_empty',
				),
				// Off by default: a Print button is a visible change to every
				// article, so a site switches it on rather than finding it there.
				'print_button_enabled'              => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Extra selectors to hide when printing, for theme parts the
				// built-in list cannot know about. Unsafe selectors are dropped
				// when the stylesheet is built (ArticlePrint::selectors()).
				'print_hide_selectors'              => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
			),
			'checkout'           => array(
				'stripe_checkout_mode'   => array(
					'default'  => 'redirect',
					'sanitize' => 'key',
					'allowed'  => array( 'redirect', 'inline' ),
				),
				'stripe_element_type'    => array(
					'default'  => 'card',
					'sanitize' => 'key',
					'allowed'  => array( 'card', 'payment' ),
				),
				'checkout_form_layout'   => array(
					'default'  => 'default',
					'sanitize' => 'key',
					'allowed'  => array( 'default', 'stepped' ),
				),
				'checkout_page_template' => array(
					'default'  => 'default',
					'sanitize' => 'key',
					'allowed'  => array( 'default', 'full_page', 'standalone', 'standalone_full' ),
				),
			),
			// Reminders to readers who start checkout and leave. Off by default:
			// they are marketing email, and a site turns them on knowing that.
			'abandoned_checkout' => array(
				'abandoned_checkout_enabled'            => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Two: the usual best practice is a quick nudge, then one more a
				// day later. More than two starts to feel like pressure.
				'abandoned_checkout_reminders'          => array(
					'default'  => 2,
					'sanitize' => 'int',
					'min'      => 1,
					'max'      => 2,
				),
				// An hour: soon enough that the article and the decision are
				// still fresh, late enough that the reader has really left.
				'abandoned_checkout_first_delay_hours'  => array(
					'default'  => 1,
					'sanitize' => 'int',
					'min'      => 1,
					'max'      => 72,
				),
				// A day after they left: the same time of day they were reading.
				'abandoned_checkout_second_delay_hours' => array(
					'default'  => 24,
					'sanitize' => 'int',
					'min'      => 2,
					'max'      => 168,
				),
				// Coupon each reminder offers; 0 offers none. None by default:
				// a discount is the publisher's call, and one in the later
				// reminder is the usual choice.
				'abandoned_checkout_first_coupon_id'    => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'abandoned_checkout_second_coupon_id'   => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				// Required in every reminder by anti-spam law (CAN-SPAM, CASL).
				'abandoned_checkout_postal_address'     => array(
					'default'  => '',
					'sanitize' => 'textarea',
				),
				// The checkout notice about reminders. Off by default: most
				// sites describe the reminders in their privacy policy instead.
				'abandoned_checkout_show_notice'        => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Reminders to readers with no account go only to those who
				// ticked the checkbox at checkout.
				'abandoned_checkout_require_consent'    => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
			),
			'stripe'             => array(
				'stripe_mode'                  => array(
					'default'  => 'test',
					'sanitize' => 'key',
					'allowed'  => array( 'test', 'live' ),
				),
				'stripe_test_publishable'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_test_secret'           => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_test_webhook_secret'   => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_live_publishable'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_live_secret'           => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_live_webhook_secret'   => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'stripe_tax_enabled'           => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'stripe_tax_code_physical'     => array(
					'default'  => 'txcd_99999999',
					'sanitize' => 'text',
				),
				'stripe_tax_code_contribution' => array(
					'default'  => 'txcd_00000000',
					'sanitize' => 'text',
				),
				'stripe_tax_code'              => array(
					'default'  => 'txcd_10501000',
					'sanitize' => 'text',
				),
				'plan_change_billing'          => array(
					'default'  => 'prorate',
					'sanitize' => 'key',
					'allowed'  => array( 'prorate', 'full_price' ),
				),
				'stripe_customer_portal'       => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'past_due_banner'              => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'reader_edit_shipping'         => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'shipping_note_enabled'        => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'shipping_note_message'        => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'shipping_note_email'          => array(
					'default'  => '',
					'sanitize' => 'email',
				),
			),
			'authorizenet'       => array(
				'payment_gateway'                      => array(
					'default'  => 'stripe',
					'sanitize' => 'key',
					'allowed'  => array( 'stripe', 'authorizenet' ),
				),
				'authorizenet_mode'                    => array(
					'default'  => 'sandbox',
					'sanitize' => 'key',
					'allowed'  => array( 'sandbox', 'live' ),
				),
				'authorizenet_sandbox_login_id'        => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_sandbox_transaction_key' => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_sandbox_client_key'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_sandbox_signature_key'   => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_live_login_id'           => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_live_transaction_key'    => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_live_client_key'         => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'authorizenet_live_signature_key'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
			),
			'captcha'            => array(
				'captcha_provider'        => array(
					'default'  => 'none',
					'sanitize' => 'key',
					'allowed'  => array( 'none', 'recaptcha_v2', 'recaptcha_v3', 'turnstile' ),
				),
				'captcha_site_key'        => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'captcha_secret_key'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'captcha_score_threshold' => array(
					'default'  => 0.4,
					'sanitize' => 'float',
					'min'      => 0,
					'max'      => 1,
				),
			),
			'gifts'              => array(
				'gift_allow_message'          => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'gift_reminder_enabled'       => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'gift_reminder_days'          => array(
					'default'  => 7,
					'sanitize' => 'int',
					'min'      => 1,
					'max'      => 90,
				),
				'gift_checkout_page_template' => array(
					'default'  => 'full_page',
					'sanitize' => 'key',
					'allowed'  => array( 'default', 'full_page' ),
				),
				'page_for_gift_subscriptions' => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
				'page_for_gift_redemptions'   => array(
					'default'  => 0,
					'sanitize' => 'absint',
				),
			),
			'slack'              => array(
				'slack_enabled'     => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'slack_webhook_url' => array(
					'default'  => '',
					'sanitize' => 'url',
					'secret'   => true,
				),
				'slack_events'      => array(
					'default'  => array( 'subscriber_created', 'subscription_canceled', 'payment_failed' ),
					'sanitize' => 'slug_array',
				),
			),
			'woocommerce'        => array(
				'woocommerce_enabled' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
			),
			'newsletter'         => array(
				'newsletter_glue_enabled'              => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'newsletter_glue_list_id'              => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				// List IDs offered on My Account, and an optional line of copy
				// for each. Cleaned field by field in SaveSettingsHandler.
				'newsletter_glue_account_lists'        => array(
					'default'  => array(),
					'sanitize' => 'raw_array',
				),
				'newsletter_glue_account_descriptions' => array(
					'default'  => array(),
					'sanitize' => 'raw_array',
				),
			),
			'minilytics'         => array(
				'minilytics_enabled'    => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'minilytics_url'        => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'minilytics_site_id'    => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'minilytics_api_key'    => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'minilytics_add_script' => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
			),
			'mailchimp'          => array(
				// Off by default. Nothing is sent to Mailchimp until an
				// administrator switches it on.
				'mailchimp_enabled'      => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'mailchimp_api_key'      => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				'mailchimp_list_id'      => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				// Levels whose subscribers are added. Empty means every level.
				'mailchimp_levels'       => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
				'mailchimp_double_optin' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'mailchimp_tags'         => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
			),
			'givebutter'         => array(
				// Off by default. Nothing is sent to Givebutter until an
				// administrator switches it on.
				'givebutter_enabled'       => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'givebutter_api_key'       => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				// Levels whose subscribers are added. Empty means every level.
				'givebutter_levels'        => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
				'givebutter_tags'          => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'givebutter_payments'      => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'givebutter_campaign_code' => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'givebutter_fund_code'     => array(
					'default'  => '',
					'sanitize' => 'text',
				),
			),
			'lgl'                => array(
				// Off by default. Nothing is sent to Little Green Light until
				// an administrator switches it on.
				'lgl_enabled'       => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'lgl_api_key'       => array(
					'default'  => '',
					'sanitize' => 'text',
					'secret'   => true,
				),
				// Levels whose subscribers are added. Empty means every level.
				'lgl_levels'        => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
				'lgl_tags'          => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'lgl_payments'      => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				// Names from the LGL account's own lists. An empty gift type sends "Gift".
				'lgl_gift_type'     => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'lgl_gift_category' => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'lgl_payment_type'  => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'lgl_campaign'      => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'lgl_fund'          => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'lgl_appeal'        => array(
					'default'  => '',
					'sanitize' => 'text',
				),
			),
			'e_edition'          => array(
				// Off by default: it moves files, so a site switches it on.
				'e_edition_protect'                => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Empty means every paid level, including ones added later.
				'e_edition_levels'                 => array(
					'default'  => array(),
					'sanitize' => 'int_array_unique',
				),
				'e_edition_allow_free'             => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Which new PDFs go straight to private storage.
				'e_edition_scope'                  => array(
					'default'  => 'dflip',
					'sanitize' => 'key',
					'allowed'  => array( 'dflip', 'all' ),
				),
				// The page a refused reader sees. Empty text means the
				// translated default; empty URLs keep the paywall's links.
				'e_edition_access_401_heading'     => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_401_message'     => array(
					'default'  => '',
					'sanitize' => 'inline_html',
				),
				'e_edition_access_403_heading'     => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_403_message'     => array(
					'default'  => '',
					'sanitize' => 'inline_html',
				),
				'e_edition_access_subscribe_label' => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_login_label'     => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_upgrade_label'   => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_back_label'      => array(
					'default'  => '',
					'sanitize' => 'text',
				),
				'e_edition_access_show_cover'      => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'e_edition_access_subscribe_url'   => array(
					'default'  => '',
					'sanitize' => 'url',
				),
				'e_edition_access_upgrade_url'     => array(
					'default'  => '',
					'sanitize' => 'url',
				),
			),
			'webhooks'           => array(
				'webhooks' => array(
					'default'       => array(),
					'sanitize'      => 'raw_array',
					'secret_fields' => array( 'url', 'secret' ),
				),
			),
			'ip'                 => array(
				'ip_blocker_enabled' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
			),
			'ai_shield'          => array(
				// Off by default: it rewrites robots.txt, which a site should
				// choose to change rather than find changed after an update.
				'ai_shield_enabled'      => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// The bots a site chose to let through, not the ones it blocks,
				// so a bot added to AiBots is blocked without a re-save. Built
				// from the ticked boxes in SaveSettingsHandler.
				'ai_shield_allowed_bots' => array(
					'default'  => array(),
					'sanitize' => 'slug_array',
				),
			),
			'advanced'           => array(
				'debug_logging'            => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'event_log_retention_days' => array(
					'default'  => 90,
					'sanitize' => 'int',
					'min'      => 1,
				),
				'bot_bypass_enabled'       => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				'bot_bypass_reverse_dns'   => array(
					'default'  => 1,
					'sanitize' => 'bool',
				),
				// Off by default: the link it hands out carries full paywalled
				// content, so a site opts into distributing that rather than
				// finding it already running after an update.
				'rss_feed_enabled'         => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'rss_feed_audience'        => array(
					'default'  => 'subscribers',
					'sanitize' => 'key',
					'allowed'  => array( 'subscribers', 'selected' ),
				),
				// Off by default. A staff link opens a paywalled article for
				// anyone who has it, so a site chooses to let editors hand
				// those out. Links already sent keep working when it is off.
				'staff_share_enabled'      => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Off by default. The report reads every live subscription from
				// Stripe, and the repair alongside it writes expiry dates, so a
				// site turns it on to do a job rather than finding it sitting on
				// the Tools page waiting to be clicked.
				'stripe_reconcile_enabled' => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				// Off by default. This one records what named people read, which
				// is a different kind of data from the rest of the plugin's
				// counters, so it is switched on deliberately rather than
				// arriving with an update.
				'reading_history_enabled'  => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
				'authorizenet_enabled'     => array(
					'default'  => 0,
					'sanitize' => 'bool',
				),
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		$defaults = array();
		foreach ( self::domains() as $settings ) {
			foreach ( $settings as $key => $descriptor ) {
				$defaults[ $key ] = $descriptor['default'] ?? null;
			}
		}
		return $defaults;
	}

	/**
	 * Sanitize all settings values for a given settings tab.
	 *
	 * @param string              $tab  Settings tab slug (e.g. 'general', 'stripe').
	 * @param array<string,mixed> $post Raw POST data for the tab.
	 * @return array<string,mixed>|null Sanitized key/value pairs, or null if the tab is unknown.
	 */
	public static function sanitize_tab( string $tab, array $post ): ?array {
		$domain = self::tab_domain( $tab );
		if ( null === $domain ) {
			return null;
		}

		$out = array();
		foreach ( self::domains()[ $domain ] as $key => $descriptor ) {
			if ( ! array_key_exists( $key, $post ) && ! in_array( $descriptor['sanitize'], array( 'bool', 'int_array_unique', 'slug_array', 'int_array', 'raw_array' ), true ) ) {
				continue;
			}
			$fallback    = 'bool' === (string) $descriptor['sanitize'] ? 0 : ( $descriptor['default'] ?? null );
			$out[ $key ] = self::sanitize_value( $post[ $key ] ?? $fallback, $descriptor );
		}
		return $out;
	}

	/**
	 * Map a settings tab slug to its domain key.
	 *
	 * @param string $tab Settings tab slug.
	 * @return string|null Domain key, or null if the tab is unknown.
	 */
	private static function tab_domain( string $tab ): ?string {
		return array(
			'general'            => 'general',
			'pages'              => 'pages',
			'restrictions'       => 'restrictions',
			'paywall'            => 'paywall',
			'checkout'           => 'checkout',
			'abandoned-checkout' => 'abandoned_checkout',
			'stripe'             => 'stripe',
			'authorizenet'       => 'authorizenet',
			'captcha'            => 'captcha',
			'gifts'              => 'gifts',
			'slack'              => 'slack',
			'woocommerce'        => 'woocommerce',
			'newsletter'         => 'newsletter',
			'e-edition'          => 'e_edition',
			'minilytics'         => 'minilytics',
			'mailchimp'          => 'mailchimp',
			'givebutter'         => 'givebutter',
			'lgl'                => 'lgl',
			'webhooks'           => 'webhooks',
			'ai-shield'          => 'ai_shield',
			'advanced'           => 'advanced',
			'emails'             => 'general',
		)[ $tab ] ?? null;
	}

	/**
	 * Sanitize a single setting value according to its descriptor.
	 *
	 * @param mixed               $value      Raw value to sanitize.
	 * @param array<string,mixed> $descriptor Setting descriptor array (sanitize type, default, constraints).
	 * @return mixed Sanitized value.
	 */
	private static function sanitize_value( mixed $value, array $descriptor ): mixed {
		return match ( (string) $descriptor['sanitize'] ) {
			'absint'           => absint( $value ),
			'bool'             => Sanitize::bool( $value ),
			'currency'         => CurrencyFormatter::supported_currency_or_default( $value ?? 'USD' ),
			'currency_position' => CurrencyFormatter::normalize_position( $value ?? 'left' ),
			'email'            => sanitize_email( (string) $value ),
			'email_list'       => implode( ', ', array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) $value ) ) ) ) ),
			'float'            => self::clamp_float( (float) $value, $descriptor ),
			'hex'              => sanitize_hex_color( (string) $value ) ? sanitize_hex_color( (string) $value ) : (string) ( $descriptor['default'] ?? '#ffffff' ),
			'hex_or_empty'     => sanitize_hex_color( (string) $value ) ? sanitize_hex_color( (string) $value ) : '',
			'html'             => wp_kses_post( (string) $value ),
			'inline_html'      => trim( wp_kses( (string) $value, Sanitize::INLINE_HTML ) ),
			'int'              => self::clamp_int( (int) $value, $descriptor ),
			'int_array'        => array_values( array_filter( array_map( 'absint', (array) $value ) ) ),
			'int_array_unique' => array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) ),
			'level_recipients' => \PaywallProjectAccess\Emails\EmailService::sanitize_level_recipients( $value ),
			'key'              => Sanitize::key_or_default( $value ?? '', (array) ( $descriptor['allowed'] ?? array() ), (string) ( $descriptor['default'] ?? '' ) ),
			'raw_array'        => (array) $value,
			'separator'        => self::sanitize_separator( $value, (string) ( $descriptor['default'] ?? '' ), (bool) ( $descriptor['allow_empty'] ?? true ) ),
			'slug_array'       => Sanitize::slug_array( $value ),
			'textarea'         => sanitize_textarea_field( (string) $value ),
			'url'              => esc_url_raw( (string) $value ),
			default            => sanitize_text_field( (string) $value ),
		};
	}

	/**
	 * Clamp an integer value to the min/max constraints in its descriptor.
	 *
	 * @param int                 $value      Integer value to clamp.
	 * @param array<string,mixed> $descriptor Setting descriptor containing optional 'min' and 'max' keys.
	 * @return int Clamped integer value.
	 */
	private static function clamp_int( int $value, array $descriptor ): int {
		if ( array_key_exists( 'min', $descriptor ) ) {
			$value = max( (int) $descriptor['min'], $value );
		}
		if ( array_key_exists( 'max', $descriptor ) ) {
			$value = min( (int) $descriptor['max'], $value );
		}
		return $value;
	}

	/**
	 * Clamp a float value to the min/max constraints in its descriptor.
	 *
	 * @param float               $value      Float value to clamp.
	 * @param array<string,mixed> $descriptor Setting descriptor containing optional 'min' and 'max' keys.
	 * @return float Clamped float value.
	 */
	private static function clamp_float( float $value, array $descriptor ): float {
		if ( array_key_exists( 'min', $descriptor ) ) {
			$value = max( (float) $descriptor['min'], $value );
		}
		if ( array_key_exists( 'max', $descriptor ) ) {
			$value = min( (float) $descriptor['max'], $value );
		}
		return $value;
	}

	/**
	 * Sanitize a number-format separator character (thousand or decimal).
	 *
	 * @param mixed  $value         Raw value from settings form.
	 * @param string $default_value Default separator to fall back to when empty is not allowed.
	 * @param bool   $allow_empty   Whether an empty string is a valid separator value.
	 * @return string Sanitized separator (at most one character).
	 */
	private static function sanitize_separator( mixed $value, string $default_value, bool $allow_empty ): string {
		$value = str_replace( array( "\r", "\n", "\t", '<', '>' ), '', (string) $value );
		if ( '' === $value ) {
			return $allow_empty ? '' : $default_value;
		}

		return substr( $value, 0, 1 );
	}
}
