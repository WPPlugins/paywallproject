<?php
/**
 * Saves settings with the side effects the settings screen runs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\AiShield\AiBots;
use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Integrations\NewsletterGlue\ListSetup;
use PaywallProjectAccess\Integrations\NewsletterGlue\NgEspClient;
use PaywallProjectAccess\Notifications\Zapier;
use PaywallProjectAccess\Restrictions\PaywallCategoryCopy;
use PaywallProjectAccess\Registration\RegistrationFields;
use PaywallProjectAccess\Subscriptions\AbandonedCheckouts;
use PaywallProjectAccess\Subscriptions\CouponRepository;

/**
 * Saves settings and runs each tab's side effects.
 *
 * @package PaywallProjectAccess
 */
final class SettingsService {

	public const SCREEN_ONLY = array(
		'bypass_restriction_roles',
		'comment_gate_levels',
		'content_restrictions',
		'restricted_post_types',
		'restriction_rules',
		'newsletter_glue_account_lists',
		'newsletter_glue_account_descriptions',
		'paywall_category_copy_overrides',
		'ai_shield_allowed_bots',
	);

	private const GROUPS_WITH_OWN_SCREEN = array( 'ip' );

	private const BOOLEANS = array( true, false, 1, 0, '1', '0' );

	private const LIST_SANITIZERS = array( 'int_array', 'int_array_unique', 'slug_array', 'raw_array' );

	public const REGISTRATION_FIELD_TYPES = array( 'text', 'textarea', 'select', 'checkbox', 'radio' );

	public const REGISTRATION_FIELD_LOCATIONS = array( 'registration', 'account' );

	private const PAGE_SHORTCODES = array(
		'page_for_subscribe'          => 'ppaccess_subscribe',
		'page_for_login'              => 'ppaccess_login',
		'page_for_account'            => 'ppaccess_account',
		'page_for_gift_subscriptions' => 'ppaccess_gift_subscriptions',
		'page_for_gift_redemptions'   => 'ppaccess_gift_redemptions',
	);

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Settings store.
	 * @param Zapier           $zapier   Webhook sender.
	 * @param NgEspClient      $ng       Newsletter Glue client.
	 * @param CouponRepository $coupons  Coupons, to check the reminder coupons exist.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Zapier $zapier,
		private readonly NgEspClient $ng,
		private readonly CouponRepository $coupons = new CouponRepository()
	) {}

	/**
	 * Save one settings-screen tab from its submitted form.
	 *
	 * @param string              $tab  Settings tab slug.
	 * @param array<string,mixed> $post Unslashed form fields.
	 * @return array{values: array<string,mixed>, message: string}
	 */
	public function update_tab( string $tab, array $post ): array {
		$values = SettingsDescriptors::sanitize_tab( $tab, $post ) ?? array();
		$values = array_replace( $values, $this->form_shaped_values( $tab, $post ) );
		if ( 'authorizenet' === $tab ) {
			foreach ( array( 'authorizenet_sandbox_transaction_key', 'authorizenet_sandbox_signature_key', 'authorizenet_live_transaction_key', 'authorizenet_live_signature_key' ) as $secret_key ) {
				if ( isset( $values[ $secret_key ] ) && '••••••••' === $values[ $secret_key ] ) {
					$values[ $secret_key ] = (string) $this->settings->get( $secret_key, '' );
				}
			}
		}
		$corrected = array();
		if ( 'abandoned-checkout' === $tab ) {
			list( $values, $corrected ) = $this->settle_reminders( $values, array_replace( $this->settings->all(), $values ), false );
		}
		$message = $this->commit( $tab, $values, $values );
		return array(
			'values'  => $values,
			'message' => array() === $corrected ? $message : $message . ' ' . implode( ' ', $corrected ),
		);
	}

	/**
	 * Change some settings in one settings group, leaving the rest as stored.
	 *
	 * @param string              $domain Settings group, a SettingsDescriptors::domains() key.
	 * @param array<string,mixed> $fields Setting key => new value.
	 * @return array{values: array<string,mixed>, message: string} The values as stored.
	 * @throws OperationException When the group has no settings tab, or a field is unknown, secret, screen-only, a list where one value belongs, or not a boolean for an on/off setting.
	 */
	public function update_fields( string $domain, array $fields ): array {
		$tab = self::tab_for( $domain );
		if ( null === $tab ) {
			throw new OperationException( 'ppaccess_settings_tab_unknown', __( 'These settings can’t be changed here.', 'paywallproject' ), 400 );
		}
		if ( array() === $fields ) {
			throw new OperationException( 'ppaccess_settings_empty', __( 'Name at least one setting to change.', 'paywallproject' ), 400 );
		}
		$descriptors = SettingsDescriptors::domains()[ $domain ];
		$unknown     = array();
		$secret      = array();
		$screen_only = array();
		$not_scalar  = array();
		$not_boolean = array();
		foreach ( $fields as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $descriptors[ $key ] ) ) {
				$unknown[] = $key;
			} elseif ( ! empty( $descriptors[ $key ]['secret'] ) || ! empty( $descriptors[ $key ]['secret_fields'] ) ) {
				$secret[] = $key;
			} elseif ( in_array( $key, self::SCREEN_ONLY, true ) ) {
				$screen_only[] = $key;
			} elseif ( ! is_scalar( $value ) && null !== $value && ! in_array( $descriptors[ $key ]['sanitize'], self::LIST_SANITIZERS, true ) ) {
				$not_scalar[] = $key;
			} elseif ( 'bool' === $descriptors[ $key ]['sanitize'] && ! in_array( $value, self::BOOLEANS, true ) ) {
				$not_boolean[] = $key;
			}
		}
		if ( array() !== $secret ) {
			/* translators: %s: comma-separated setting keys. */
			throw new OperationException( 'ppaccess_settings_secret', sprintf( __( 'Credentials can’t be changed over MCP: %s. Set them on the settings screen.', 'paywallproject' ), implode( ', ', $secret ) ), 403 );
		}
		if ( array() !== $unknown ) {
			/* translators: 1: comma-separated setting keys, 2: settings group. */
			throw new OperationException( 'ppaccess_settings_unknown', sprintf( __( 'Unknown settings in %2$s: %1$s. Read the group with get-settings to see its keys.', 'paywallproject' ), implode( ', ', $unknown ), $domain ), 400 );
		}
		if ( array() !== $screen_only ) {
			/* translators: %s: comma-separated setting keys. */
			throw new OperationException( 'ppaccess_settings_screen_only', sprintf( __( 'These settings can be changed only on the settings screen: %s.', 'paywallproject' ), implode( ', ', $screen_only ) ), 400 );
		}

		if ( array() !== $not_scalar ) {
			/* translators: %s: comma-separated setting keys. */
			throw new OperationException( 'ppaccess_settings_not_scalar', sprintf( __( 'These settings take one value, not a list or object: %s.', 'paywallproject' ), implode( ', ', $not_scalar ) ), 400 );
		}

		if ( array() !== $not_boolean ) {
			/* translators: %s: comma-separated setting keys. */
			throw new OperationException( 'ppaccess_settings_not_boolean', sprintf( __( 'These settings are on or off; pass true or false: %s.', 'paywallproject' ), implode( ', ', $not_boolean ) ), 400 );
		}

		$values = array_intersect_key( (array) SettingsDescriptors::sanitize_tab( $tab, $fields ), $fields );
		if ( 'abandoned_checkout' === $domain ) {
			$values = $this->settle_reminders( $values, array_replace( $this->settings->all(), $values ), true )[0];
		}
		return array(
			'values'  => $values,
			'message' => $this->commit( $tab, $values, array_replace( $this->settings->all(), $values ) ),
		);
	}

	/**
	 * The settings-screen tab that saves a settings group, or null when none does.
	 *
	 * @param string $domain Settings group.
	 */
	public static function tab_for( string $domain ): ?string {
		if ( in_array( $domain, self::GROUPS_WITH_OWN_SCREEN, true ) || ! isset( SettingsDescriptors::domains()[ $domain ] ) ) {
			return null;
		}
		return str_replace( '_', '-', $domain );
	}

	/**
	 * Add a field to the registration and account forms.
	 *
	 * @param array<string,mixed> $field Unslashed label, meta_key, type, required, locations.
	 * @return array<string,mixed> The field as stored.
	 */
	public function add_registration_field( array $field ): array {
		$stored   = array(
			'label'     => sanitize_text_field( (string) ( $field['label'] ?? '' ) ),
			'meta_key'  => sanitize_key( (string) ( $field['meta_key'] ?? '' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A registration-field setting, not a query.
			'type'      => sanitize_key( (string) ( $field['type'] ?? 'text' ) ),
			'required'  => ! empty( $field['required'] ),
			'locations' => array_values( array_filter( array_map( 'sanitize_key', (array) ( $field['locations'] ?? array() ) ) ) ),
		);
		$fields   = (array) get_option( RegistrationFields::OPTION, array() );
		$fields[] = $stored;
		update_option( RegistrationFields::OPTION, $fields, false );
		return $stored;
	}

	/**
	 * Send a sample payload to one webhook, whatever events it subscribes to.
	 *
	 * @param array<string,mixed> $webhook Stored webhook row.
	 * @param string              $event   A webhook test event.
	 */
	public function send_test_webhook( array $webhook, string $event ): void {
		$this->zapier->send_to( $webhook, $event, $this->sample_webhook_payload( $event ) );
	}

	/**
	 * Store values and run the tab's side effects.
	 *
	 * @param string              $tab       Settings tab slug.
	 * @param array<string,mixed> $values    Sanitized values to store.
	 * @param array<string,mixed> $effective Settings the newsletter setup reads.
	 * @return string Notice message.
	 */
	private function commit( string $tab, array $values, array $effective ): string {
		$this->ensure_page_shortcodes( self::PAGE_SHORTCODES, $values );

		$this->settings->update( $values );

		// A cached robots.txt would keep serving the old AI Shield rules.
		if ( 'restrictions' === $tab || 'ai-shield' === $tab ) {
			self::purge_page_cache();
		}

		if ( 'newsletter' === $tab ) {
			return $this->set_up_newsletter_glue_list( $effective );
		}
		return __( 'Settings saved.', 'paywallproject' );
	}

	/**
	 * Keep the reminder settings consistent with each other: a coupon must
	 * exist, the second reminder carries none while only one is sent, and it
	 * comes after the first.
	 *
	 * The settings screen gets the values corrected and told why; MCP gets
	 * them refused, since a caller that named a value meant it.
	 *
	 * @param array<string,mixed> $values    Sanitized values about to be stored.
	 * @param array<string,mixed> $effective Every setting as it will stand.
	 * @param bool                $strict    Refuse instead of correcting.
	 * @return array{0: array<string,mixed>, 1: list<string>} The values, and a sentence for each correction.
	 * @throws OperationException When strict and a value can't stand.
	 */
	private function settle_reminders( array $values, array $effective, bool $strict ): array {
		$count     = 1 === (int) ( $effective['abandoned_checkout_reminders'] ?? 2 ) ? 1 : 2;
		$corrected = array();
		foreach ( AbandonedCheckouts::COUPON_SETTINGS as $step => $key ) {
			$coupon_id = (int) ( $effective[ $key ] ?? 0 );
			if ( $coupon_id <= 0 ) {
				continue;
			}
			if ( $step > $count ) {
				if ( $strict && array_key_exists( $key, $values ) ) {
					/* translators: %s: setting key. */
					throw new OperationException( 'ppaccess_settings_coupon_unused', sprintf( __( 'Only one reminder is sent, so %s must be 0. Set abandoned_checkout_reminders to 2 to give the second reminder a coupon.', 'paywallproject' ), $key ), 400 );
				}
				// Dropping to one reminder drops its coupon too.
				$values[ $key ] = 0;
				continue;
			}
			if ( ! array_key_exists( $key, $values ) || null !== $this->coupons->find( $coupon_id ) ) {
				continue;
			}
			if ( $strict ) {
				/* translators: 1: coupon ID, 2: setting key. */
				throw new OperationException( 'ppaccess_settings_coupon_unknown', sprintf( __( 'There is no coupon %1$d for %2$s. Use the ID of an existing coupon, or 0 for none.', 'paywallproject' ), $coupon_id, $key ), 400 );
			}
			$values[ $key ] = 0;
			/* translators: %d: reminder number. */
			$corrected[] = sprintf( __( 'The coupon chosen for reminder %d no longer exists, so that reminder carries none.', 'paywallproject' ), $step );
		}

		$first  = (int) ( $effective['abandoned_checkout_first_delay_hours'] ?? 1 );
		$second = (int) ( $effective['abandoned_checkout_second_delay_hours'] ?? 24 );
		if ( 2 === $count && $second <= $first && ( array_key_exists( 'abandoned_checkout_first_delay_hours', $values ) || array_key_exists( 'abandoned_checkout_second_delay_hours', $values ) ) ) {
			if ( $strict ) {
				throw new OperationException( 'ppaccess_settings_reminder_order', __( 'The second reminder must come after the first: make abandoned_checkout_second_delay_hours larger than abandoned_checkout_first_delay_hours.', 'paywallproject' ), 400 );
			}
			$values['abandoned_checkout_second_delay_hours'] = $first + 1;
			/* translators: %d: hours. */
			$corrected[] = sprintf( _n( 'Reminder 2 has to come after reminder 1, so it now goes %d hour after checkout.', 'Reminder 2 has to come after reminder 1, so it now goes %d hours after checkout.', $first + 1, 'paywallproject' ), $first + 1 );
		}
		return array( $values, $corrected );
	}

	/**
	 * Values the settings screen builds from its own form fields.
	 *
	 * @param string              $tab  Settings tab slug.
	 * @param array<string,mixed> $post Unslashed form fields.
	 * @return array<string,mixed>
	 */
	private function form_shaped_values( string $tab, array $post ): array {
		$values = array();

		if ( 'restrictions' === $tab ) {
			$values['bypass_restriction_roles'] = $this->sanitize_role_list( (array) ( $post['bypass_restriction_roles'] ?? array() ) );
			$values['bypass_categories']        = array_values( array_filter( array_map( 'absint', (array) ( $post['bypass_categories'] ?? array() ) ) ) );
			$values['bypass_tags']              = array_values( array_filter( array_map( 'absint', (array) ( $post['bypass_tags'] ?? array() ) ) ) );
			$values['content_restrictions']     = $this->sanitize_content_restrictions( (array) ( $post['content_restrictions'] ?? array() ) );

			// Comment gate: parse the comma-separated level IDs into a clean int list.
			$comment_levels                = (string) ( $post['comment_gate_levels'] ?? '' );
			$values['comment_gate_levels'] = array_values( array_unique( array_filter( array_map( 'absint', (array) preg_split( '/[\s,]+/', $comment_levels ) ) ) ) );

			$post_types_in_rules = array();
			foreach ( $values['content_restrictions'] as $rule ) {
				if ( ! empty( $rule['post_type'] ) ) {
					$post_types_in_rules[] = $rule['post_type'];
				}
			}
			$values['restricted_post_types'] = array_values( array_unique( $post_types_in_rules ) );
		}

		if ( 'webhooks' === $tab ) {
			$values['webhooks'] = $this->sanitize_webhooks( (array) ( $post['webhooks'] ?? array() ) );
		}

		if ( 'newsletter' === $tab ) {
			$values['newsletter_glue_account_lists'] = array_values(
				array_unique( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $post['newsletter_glue_account_lists'] ?? array() ) ) ) ) )
			);

			$descriptions = array();
			foreach ( (array) ( $post['newsletter_glue_account_descriptions'] ?? array() ) as $list_id => $text ) {
				$text = sanitize_text_field( (string) $text );
				if ( '' !== $text ) {
					$descriptions[ sanitize_text_field( (string) $list_id ) ] = $text;
				}
			}
			$values['newsletter_glue_account_descriptions'] = $descriptions;
		}

		if ( 'paywall' === $tab ) {
			// Free registration + Subscribe each post their own flat rows; merge into one store.
			$values['paywall_category_copy_overrides'] = PaywallCategoryCopy::merge_from_sections(
				(array) ( $post['paywall_category_copy_free'] ?? array() ),
				(array) ( $post['paywall_category_copy_subscribe'] ?? array() )
			);
		}

		if ( 'ai-shield' === $tab ) {
			$values['ai_shield_allowed_bots'] = AiBots::allowed_from_blocked( (array) ( $post['ai_shield_blocked_bots'] ?? array() ) );
		}

		return $values;
	}

	/**
	 * Create the fields and segments the Newsletter Glue sync needs on the
	 * chosen list, and say what happened.
	 *
	 * Runs on every save of the tab rather than only when the list changes,
	 * so a field or segment deleted in Newsletter Glue is put back by saving
	 * again. Only missing ones are created.
	 *
	 * @param array<string,mixed> $values Settings the newsletter setup reads.
	 * @return string Notice message.
	 */
	private function set_up_newsletter_glue_list( array $values ): string {
		$list_id = (string) ( $values['newsletter_glue_list_id'] ?? '' );
		if ( 1 !== (int) ( $values['newsletter_glue_enabled'] ?? 0 ) || '' === $list_id ) {
			return __( 'Settings saved.', 'paywallproject' );
		}

		$setup  = new ListSetup( $this->ng );
		$result = $setup->ensure( $list_id );
		if ( $result instanceof \WP_Error ) {
			return sprintf(
				/* translators: %s: error message from Newsletter Glue. */
				__( 'Settings saved, but the Newsletter Glue list could not be set up: %s', 'paywallproject' ),
				$result->get_error_message()
			);
		}

		$created = array_merge( $result['fields'], $result['segments'] );
		if ( array() === $created ) {
			return __( 'Settings saved. The Newsletter Glue list is ready.', 'paywallproject' );
		}
		return sprintf(
			/* translators: %s: comma-separated field and segment names. */
			__( 'Settings saved. Added to the Newsletter Glue list: %s.', 'paywallproject' ),
			implode( ', ', $created )
		);
	}

	/**
	 * Purge the full-page cache so lead-in / restriction changes take effect immediately.
	 * Calls the standard APIs used by the most common caching plugins.
	 */
	public static function purge_page_cache(): void {
		// WP Rocket.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		// W3 Total Cache.
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		// WP Super Cache.
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		// LiteSpeed Cache.
		if ( class_exists( '\LiteSpeed\Purge' ) ) {
			\LiteSpeed\Purge::purge_all();
		}
		// Cache Enabler.
		if ( class_exists( 'Cache_Enabler' ) && method_exists( 'Cache_Enabler', 'clear_site_cache' ) ) {
			\Cache_Enabler::clear_site_cache();
		}
		// BigScoots Cache.
		if ( class_exists( 'BigScoots_Cache' ) && method_exists( 'BigScoots_Cache', 'clear_cache' ) ) {
			\BigScoots_Cache::clear_cache( 'purge_everything' );
		}
		// WP Engine / Kinsta / generic object cache.
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		// Nginx Helper.
		if ( function_exists( 'rt_nginx_helper_purge_all' ) ) {
			rt_nginx_helper_purge_all();
		}
		// Breeze (Cloudways).
		do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze's own purge hook.
		// Broad hook for any other plugin that listens.
		do_action( 'ppaccess_purge_page_cache' );
	}

	/**
	 * Returns a sample webhook payload.
	 *
	 * @param string $event The event type.
	 * @return array The payload.
	 */
	private function sample_webhook_payload( string $event ): array {
		if ( AnalyticsEventTypes::TRANSACTION_RECORDED === $event ) {
			return array(
				'user_id'     => 123,
				'email'       => 'test@example.com',
				'first_name'  => 'Jane',
				'last_name'   => 'Doe',
				'transaction' => array(
					'id'             => 456,
					'user_id'        => 123,
					'level_id'       => 789,
					'gateway'        => 'stripe',
					'gateway_txn_id' => 'pi_test_webhook',
					'amount'         => 19.99,
					'currency'       => 'USD',
					'status'         => 'succeeded',
				),
			);
		}
		if ( AnalyticsEventTypes::SUBSCRIBER_STATUS_CHANGED === $event ) {
			return array(
				'user_id'    => 123,
				'email'      => 'test@example.com',
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'new'        => 'active',
				'old'        => 'pending',
				'source'     => 'test_webhook',
			) + $this->sample_subscription_fields();
		}
		if ( AnalyticsEventTypes::SUBSCRIBER_PLAN_CHANGED === $event ) {
			return array(
				'user_id'    => 123,
				'email'      => 'test@example.com',
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'new_level'  => array(
					'id'             => 790,
					'name'           => 'Premium',
					'slug'           => 'premium',
					'price'          => 19.99,
					'currency'       => 'USD',
					'interval'       => 'month',
					'interval_count' => 1,
					'recurring'      => true,
				),
				'old_level'  => array(
					'id'             => 789,
					'name'           => 'Basic',
					'slug'           => 'basic',
					'price'          => 9.99,
					'currency'       => 'USD',
					'interval'       => 'month',
					'interval_count' => 1,
					'recurring'      => true,
				),
				'direction'  => 'upgrade',
				'source'     => 'test_webhook',
			) + $this->sample_subscription_fields();
		}
		if ( AnalyticsEventTypes::GROUP_MEMBER_ACCESS_CHANGED === $event ) {
			return array(
				'user_id'               => 124,
				'email'                 => 'member@example.com',
				'first_name'            => 'Alex',
				'last_name'             => 'Member',
				'level_id'              => 789,
				'group'                 => array(
					'id'          => 42,
					'name'        => 'Example Group',
					'owner_id'    => 123,
					'owner_email' => 'owner@example.com',
				),
				'member_has_access'     => false,
				'reason'                => 'owner_status_changed',
				'owner_status'          => 'past_due',
				'previous_owner_status' => 'active',
				'owner_is_active'       => false,
				'source'                => 'test_webhook',
			);
		}
		return array(
			'user_id'    => 123,
			'email'      => 'test@example.com',
			'first_name' => 'Jane',
			'last_name'  => 'Doe',
			'level_id'   => 789,
			'context'    => array(
				'source'   => 'test_webhook',
				'level_id' => 789,
			),
		) + $this->sample_subscription_fields();
	}

	/**
	 * The subscription detail shared by the subscriber.created,
	 * subscriber.status_changed and subscriber.plan_changed samples.
	 *
	 * The test payload is what an integration captures to build its field
	 * mapping, so it has to carry every key a real event carries — a sample
	 * missing these would have people mapping fields that were not offered.
	 *
	 * @return array<string,mixed>
	 */
	private function sample_subscription_fields(): array {
		return array(
			'status'       => 'active',
			'expires'      => 1819274209,
			'expires_date' => '2027-08-26',
			'shipping'     => array(
				'name'        => 'Jane Doe',
				'line1'       => '1 Example Street',
				'line2'       => '',
				'city'        => 'Springfield',
				'state'       => 'IL',
				'postal_code' => '62704',
				'country'     => 'US',
			),
			'phone'        => '+1 555 0100',
		);
	}

	/**
	 * Sanitizes webhooks.
	 *
	 * @param array $webhooks The webhooks to sanitize.
	 * @return array The sanitized webhooks.
	 */
	private function sanitize_webhooks( array $webhooks ): array {
		$out = array();
		foreach ( $webhooks as $hook ) {
			$url = isset( $hook['url'] ) ? esc_url_raw( (string) $hook['url'] ) : '';
			if ( '' === $url ) {
				continue;
			}
			// Checkboxes post an array; the old free-text field posted one
			// comma-separated string. Accept both — a saved site, a filter, or
			// anything else still submitting the string form keeps working.
			$raw_events = $hook['events'] ?? array();
			$events     = is_array( $raw_events )
				? array_map( 'strval', $raw_events )
				: explode( ',', (string) $raw_events );
			$events     = array_filter( array_map( 'trim', $events ) );
			// "*" already means every event; keeping siblings alongside it is
			// just a confusing way to write the same subscription.
			if ( in_array( '*', $events, true ) ) {
				$events = array( '*' );
			}
			$out[] = array(
				'url'    => $url,
				'events' => array_values( array_unique( $events ) ),
				'secret' => isset( $hook['secret'] ) ? sanitize_text_field( (string) $hook['secret'] ) : '',
			);
		}
		return $out;
	}

	/**
	 * Auto-insert the matching shortcode into a freshly assigned page that
	 * doesn't already render it. Compares against the previously stored page
	 * id so re-saving the same selection is a no-op.
	 *
	 * @param array<string,string> $map    page_for_* setting => shortcode tag.
	 * @param array<string,mixed>  $values Incoming values being saved.
	 */
	private function ensure_page_shortcodes( array $map, array $values ): void {
		foreach ( $map as $key => $tag ) {
			$new_id = (int) ( $values[ $key ] ?? 0 );
			if ( $new_id <= 0 ) {
				continue;
			}
			$old_id = (int) $this->settings->get( $key, 0 );
			if ( $new_id === $old_id ) {
				continue;
			}
			$page = get_post( $new_id );
			if ( ! $page || 'page' !== $page->post_type ) {
				continue;
			}
			if ( has_shortcode( (string) $page->post_content, $tag ) ) {
				continue;
			}
			$shortcode = '[' . $tag . ']';
			$content   = trim( (string) $page->post_content );
			$content   = '' === $content ? $shortcode : $content . "\n\n" . $shortcode;
			wp_update_post(
				array(
					'ID'           => $new_id,
					'post_content' => $content,
				)
			);
		}
	}

	/**
	 * Sanitizes role list.
	 *
	 * @param array $roles The roles to sanitize.
	 * @return array The sanitized roles.
	 */
	private function sanitize_role_list( array $roles ): array {
		$out = array();
		foreach ( $roles as $r ) {
			$slug = sanitize_key( (string) $r );
			if ( '' !== $slug ) {
				$out[] = $slug;
			}
		}
		if ( ! in_array( 'administrator', $out, true ) ) {
			$out[] = 'administrator';
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Sanitizes content restrictions.
	 *
	 * @param array $rules The rules to sanitize.
	 * @return array The sanitized rules.
	 */
	private function sanitize_content_restrictions( array $rules ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$post_type = isset( $rule['post_type'] ) ? sanitize_key( (string) $rule['post_type'] ) : '';
			if ( '' === $post_type ) {
				continue;
			}
			$allowed  = array_key_exists( 'allowed', $rule ) ? (int) $rule['allowed'] : 1;
			$term_id  = isset( $rule['term'] ) ? (int) $rule['term'] : 0;
			$taxonomy = isset( $rule['taxonomy'] ) ? sanitize_key( (string) $rule['taxonomy'] ) : '';
			if ( $term_id > 0 && '' === $taxonomy ) {
				$term = get_term( $term_id );
				if ( $term instanceof \WP_Term ) {
					$taxonomy = $term->taxonomy;
				}
			}
			if ( $term_id <= 0 ) {
				$taxonomy = '';
				$term_id  = 0;
			}
			$out[] = array(
				'post_type' => $post_type,
				'taxonomy'  => $taxonomy,
				'term'      => $term_id,
				'allowed'   => max( 0, $allowed ),
			);
		}
		return $out;
	}
}
