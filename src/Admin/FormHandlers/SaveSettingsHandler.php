<?php
/**
 * SaveSettingsHandler — handles ppaccess_save_settings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\AiShield\AiBots;
use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Integrations\NewsletterGlue\ListSetup;
use PaywallProjectAccess\Integrations\NewsletterGlue\NgEspClient;
use PaywallProjectAccess\Notifications\Zapier;
use PaywallProjectAccess\Restrictions\PaywallCategoryCopy;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\SettingsDescriptors;

/**
 * Save settings handler.
 */
final class SaveSettingsHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_settings';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_settings' );

		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['tab'] ) ) : 'general';

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		// Each field is sanitized by its descriptor in SettingsDescriptors::sanitize_tab().
		$post = wp_unslash( $_POST );

		$values = SettingsDescriptors::sanitize_tab( $tab, $post ) ?? array();

		if ( 'pages' === $tab ) {
			$this->ensure_page_shortcodes(
				array(
					'page_for_subscribe' => 'ppaccess_subscribe',
					'page_for_login'     => 'ppaccess_login',
					'page_for_account'   => 'ppaccess_account',
				),
				$values,
				$settings
			);
		}

		if ( 'gifts' === $tab ) {
			$this->ensure_page_shortcodes(
				array(
					'page_for_gift_subscriptions' => 'ppaccess_gift_subscriptions',
					'page_for_gift_redemptions'   => 'ppaccess_gift_redemptions',
				),
				$values,
				$settings
			);
		}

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

		$settings->update( $values );

		// A cached robots.txt would keep serving the old AI Shield rules.
		if ( 'restrictions' === $tab || 'ai-shield' === $tab ) {
			$this->purge_page_cache();
		}

		$message = __( 'Settings saved.', 'paywallproject' );
		if ( 'webhooks' === $tab && isset( $post['send_test_webhook'] ) && '' !== (string) $post['send_test_webhook'] ) {
			$message = $this->send_webhook_test(
				(int) $post['send_test_webhook'],
				(array) ( $post['webhooks'] ?? array() ),
				$values['webhooks'] ?? array()
			);
		}
		if ( 'newsletter' === $tab ) {
			$message = $this->set_up_newsletter_glue_list( $values );
		}

		$redirect_to = isset( $post['redirect_to'] ) ? sanitize_key( (string) $post['redirect_to'] ) : '';
		if ( '' === $redirect_to ) {
			$redirect_to = 'paywall' === $tab ? 'ppaccess-paywall' : 'ppaccess-settings';
		}
		if ( ! str_starts_with( $redirect_to, 'ppaccess' ) ) {
			$redirect_to = 'ppaccess-settings';
		}
		$args = 'ppaccess-settings' === $redirect_to ? array( 'tab' => $tab ) : array();
		$this->redirect_with_notice( $redirect_to, $message, 'success', $args );
	}

	/**
	 * Send a sample payload to one webhook, chosen by its row on the form.
	 *
	 * Matched by URL rather than by index: sanitize_webhooks() drops rows with
	 * no URL, so a saved row's position is not the position it was submitted
	 * from, and a test aimed at index 2 could land on someone else's endpoint.
	 *
	 * The event subscription is deliberately ignored — the admin asked for this
	 * payload to go to this endpoint, and refusing because it is not subscribed
	 * would make the button useless for checking a webhook before deciding what
	 * it should listen to.
	 *
	 * @param int                            $index      Submitted row index.
	 * @param array<int,array<string,mixed>> $submitted  Rows as posted.
	 * @param array<int,array<string,mixed>> $saved      Rows as stored.
	 * @return string Notice message.
	 */
	private function send_webhook_test( int $index, array $submitted, array $saved ): string {
		$url = isset( $submitted[ $index ]['url'] ) ? esc_url_raw( (string) $submitted[ $index ]['url'] ) : '';
		if ( '' === $url ) {
			return __( 'Settings saved. Add a URL before sending a test.', 'paywallproject' );
		}

		$target = null;
		foreach ( $saved as $hook ) {
			if ( (string) ( $hook['url'] ?? '' ) === $url ) {
				$target = $hook;
				break;
			}
		}
		if ( null === $target ) {
			return __( 'Settings saved, but the webhook could not be found to test.', 'paywallproject' );
		}

		$event = isset( $submitted[ $index ]['test_event'] ) ? sanitize_text_field( (string) $submitted[ $index ]['test_event'] ) : '';
		if ( ! in_array( $event, AnalyticsEventTypes::webhook_test_events(), true ) ) {
			$event = AnalyticsEventTypes::SUBSCRIBER_CREATED;
		}

		/** @var Zapier $zapier */
		$zapier = $this->container->get( Zapier::class );
		$zapier->send_to( $target, $event, $this->sample_webhook_payload( $event ) );

		return sprintf(
			/* translators: 1: event name, 2: webhook URL. */
			__( 'Settings saved. Sent a %1$s test to %2$s.', 'paywallproject' ),
			$event,
			$url
		);
	}

	/**
	 * Create the fields and segments the Newsletter Glue sync needs on the
	 * chosen list, and say what happened.
	 *
	 * Runs on every save of the tab rather than only when the list changes,
	 * so a field or segment deleted in Newsletter Glue is put back by saving
	 * again. Only missing ones are created.
	 *
	 * @param array<string,mixed> $values Saved values for the tab.
	 * @return string Notice message.
	 */
	private function set_up_newsletter_glue_list( array $values ): string {
		$list_id = (string) ( $values['newsletter_glue_list_id'] ?? '' );
		if ( 1 !== (int) ( $values['newsletter_glue_enabled'] ?? 0 ) || '' === $list_id ) {
			return __( 'Settings saved.', 'paywallproject' );
		}

		$setup  = new ListSetup( $this->container->get( NgEspClient::class ) );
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
	private function purge_page_cache(): void {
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
	 * @param array<string,string> $map      page_for_* setting => shortcode tag.
	 * @param array<string,mixed>  $values   Incoming values being saved.
	 * @param Settings             $settings The settings instance.
	 */
	private function ensure_page_shortcodes( array $map, array $values, Settings $settings ): void {
		foreach ( $map as $key => $tag ) {
			$new_id = (int) ( $values[ $key ] ?? 0 );
			if ( $new_id <= 0 ) {
				continue;
			}
			$old_id = (int) $settings->get( $key, 0 );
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
