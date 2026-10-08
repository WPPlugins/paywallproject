<?php
/**
 * Save level form handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Groups\GroupBackfill;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\ShippingSurchargeService;
use PaywallProjectAccess\Support\Sanitize;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Save level handler.
 */
final class SaveLevelHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_level';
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
		check_admin_referer( 'ppaccess_save_level' );
		$post = wp_unslash( $_POST );

		/** @var LevelRepository $repo */
		$repo = $this->container->get( LevelRepository::class );

		$id       = (int) ( $post['id'] ?? 0 );
		$name     = sanitize_text_field( (string) ( $post['name'] ?? '' ) );
		$existing = $id > 0 ? $repo->find( $id ) : null;
		// Slugs stay internal: create from the name once, then preserve on edit
		// so existing checkout links and shortcode references do not change.
		$slug = $existing ? $existing->slug : sanitize_title( $name );
		if ( '' === $name || '' === $slug ) {
			$this->redirect_with_notice( 'ppaccess-levels', __( 'Name is required.', 'paywallproject' ), 'error' );
		}

		// On create, ensure the auto-generated slug is unique by appending a numeric suffix.
		if ( 0 === $id ) {
			$slug = $this->ensure_unique_slug( $slug );
		}

		$payment_type = isset( $post['payment_type'] ) ? sanitize_key( (string) $post['payment_type'] ) : 'recurring';
		if ( ! in_array( $payment_type, array( 'recurring', 'one_time', 'free', 'custom_amount' ), true ) ) {
			$payment_type = 'recurring';
		}
		$is_free   = 'free' === $payment_type;
		$is_custom = 'custom_amount' === $payment_type;
		// Custom levels let the admin choose one-time vs recurring billing.
		$custom_billing = $is_custom && 'recurring' === ( $post['custom_billing'] ?? 'one_time' ) ? 'recurring' : 'one_time';
		$pure_recurring = 'recurring' === $payment_type;
		$recurring      = $pure_recurring || ( $is_custom && 'recurring' === $custom_billing );

		if ( $is_free ) {
			$free_mode      = sanitize_key( (string) ( $post['free_access_duration_mode'] ?? 'unlimited' ) );
			$interval       = sanitize_key( (string) ( $post['free_access_duration_unit'] ?? 'month' ) );
			$interval_count = 'limited' === $free_mode ? max( 1, (int) ( $post['free_access_duration_count'] ?? 1 ) ) : 0;
			$price          = 0.0;
		} elseif ( $recurring ) {
			// Pure recurring OR custom recurring — billing interval.
			$interval       = sanitize_key( (string) ( $post['interval'] ?? 'month' ) );
			$interval_count = max( 1, (int) ( $post['interval_count'] ?? 1 ) );
			$price          = $is_custom ? 0.0 : (float) ( $post['price'] ?? 0 );
		} elseif ( $is_custom ) {
			// Custom one-time donation — no access-length field is shown, so it
			// grants lifetime access (interval_count 0 = never expires).
			$interval       = 'month';
			$interval_count = 0;
			$price          = 0.0;
		} else {
			// Fixed one-time — access duration after a single charge.
			$interval = sanitize_key( (string) ( $post['access_duration_unit'] ?? 'month' ) );
			$mode     = sanitize_key( (string) ( $post['access_duration_mode'] ?? 'limited' ) );
			if ( 'unlimited' === $mode ) {
				$interval_count = 0;
			} else {
				$interval_count = max( 1, (int) ( $post['access_duration_count'] ?? 1 ) );
			}
			$price = (float) ( $post['price'] ?? 0 );
		}
		$trial_days = 0;
		if ( ! in_array( $interval, array( 'day', 'week', 'month', 'year' ), true ) ) {
			$interval = 'month';
		}

		// Trial — only meaningful for pure recurring levels. Free, one-time and
		// custom levels strip it.
		$trial_type        = 'none';
		$trial_amount      = 0.0;
		$trial_period_cnt  = 0;
		$trial_period_unit = 'month';
		$trial_discount    = 0.0;
		if ( $pure_recurring && ! empty( $post['trial_enabled'] ) ) {
			$trial_type = sanitize_key( (string) ( $post['trial_type'] ?? 'free' ) );
			if ( ! in_array( $trial_type, array( 'free', 'paid_delay' ), true ) ) {
				$trial_type = 'free';
			}
			if ( 'free' === $trial_type ) {
				$trial_days = max( 0, (int) ( $post['trial_days'] ?? 0 ) );
			} elseif ( 'paid_delay' === $trial_type ) {
				$trial_days        = 0;
				$trial_amount      = max( 0.0, (float) ( $post['trial_amount'] ?? 0 ) );
				$trial_period_cnt  = max( 1, (int) ( $post['trial_period_count'] ?? 1 ) );
				$trial_period_unit = sanitize_key( (string) ( $post['trial_period_unit'] ?? 'month' ) );
				if ( ! in_array( $trial_period_unit, array( 'day', 'week', 'month', 'year' ), true ) ) {
					$trial_period_unit = 'month';
				}
			}
		}

		// Custom amount — a "donation / pay what you want" level where the buyer
		// types the amount at checkout. The fixed price is ignored (kept at 0);
		// the resolved amount is clamped to [min, max] at checkout time.
		$custom_amount_enabled = $is_custom;
		$custom_amount_min     = $is_custom ? max( 0.0, (float) ( $post['custom_amount_min'] ?? 0 ) ) : 0.0;
		$custom_amount_max     = $is_custom ? max( 0.0, (float) ( $post['custom_amount_max'] ?? 0 ) ) : 0.0;
		$custom_amount_default = $is_custom ? max( 0.0, (float) ( $post['custom_amount_default'] ?? 0 ) ) : 0.0;
		// A maximum below the minimum is nonsensical — treat it as "no maximum".
		if ( $custom_amount_max > 0 && $custom_amount_max < $custom_amount_min ) {
			$custom_amount_max = 0.0;
		}

		$data     = array(
			'id'                     => $id,
			'name'                   => $name,
			'slug'                   => $slug,
			'description'            => wp_kses_post( (string) ( $post['description'] ?? '' ) ),
			'price'                  => $price,
			// Custom (pay-what-you-want) levels have no currency picker — they bill
			// in the store currency. Other levels use the per-level selector.
			'currency'               => $is_custom
				? strtoupper( (string) $this->container->get( Settings::class )->get( 'currency', 'USD' ) )
				: strtoupper( sanitize_text_field( (string) ( $post['currency'] ?? 'USD' ) ) ),
			'interval'               => $interval,
			'interval_count'         => $interval_count,
			'trial_days'             => $trial_days,
			'trial_type'             => $trial_type,
			'trial_amount'           => $trial_amount,
			'trial_period_count'     => $trial_period_cnt,
			'trial_period_unit'      => $trial_period_unit,
			'trial_discount_amount'  => $trial_discount,
			'recurring'              => $recurring ? 1 : 0,
			'form_fields'            => ( static function ( array $raw ) use ( $post ): array {
				// If a custom state was typed, it overrides the dropdown value.
				$custom_state = sanitize_text_field( (string) ( $post['form_fields']['shipping_default_state_custom'] ?? '' ) );
				if ( '' !== $custom_state ) {
					$raw['shipping_default_state'] = $custom_state;
				}
				unset( $raw['shipping_default_state_custom'] );
				return FormFields::sanitize( $raw );
			} )( (array) ( $post['form_fields'] ?? array() ) ),
			'checkout_form_layout'   => Sanitize::key_or_default( $post['checkout_form_layout'] ?? '', array( 'global', 'default', 'stepped' ), 'global' ),
			'checkout_page_template' => Sanitize::key_or_default( $post['checkout_page_template'] ?? '', array( 'global', 'default', 'full_page', 'standalone', 'standalone_full' ), 'global' ),
			'post_types'             => array_values( array_filter( array_map( 'sanitize_key', (array) ( $post['post_types'] ?? array( 'post' ) ) ) ) ),
			'taxonomies'             => array(),
			'access_rules'           => $this->sanitize_access_rules( (array) ( $post['access_rules'] ?? array() ) ),
			'hidden_from_subscribe'  => ! empty( $post['hidden_from_subscribe'] ) ? 1 : 0,
			'disable_direct_signup'  => ! empty( $post['disable_direct_signup'] ) ? 1 : 0,
			'free_email_domains'     => \PaywallProjectAccess\Registration\EmailDomainPolicy::parse_list(
				sanitize_textarea_field( (string) ( $post['free_email_domains'] ?? '' ) )
			),
			'domain_notice'          => sanitize_textarea_field( (string) ( $post['domain_notice'] ?? '' ) ),
			'subscribe_button_label' => sanitize_text_field( (string) ( $post['subscribe_button_label'] ?? '' ) ),
			'custom_amount_enabled'  => $custom_amount_enabled ? 1 : 0,
			'custom_amount_min'      => $custom_amount_min,
			'custom_amount_max'      => $custom_amount_max,
			'custom_amount_default'  => $custom_amount_default,
			'group_accounts'         => ! empty( $post['group_accounts'] ) ? 1 : 0,
			'group_seats'            => max( 0, (int) ( $post['group_seats'] ?? 0 ) ),
			'article_gifts'          => ! empty( $post['article_gifts'] ) ? 1 : 0,
			'article_gifts_quota'    => max( 0, (int) ( $post['article_gifts_quota'] ?? 0 ) ),
			'surcharge_enabled'      => ! empty( $post['surcharge_enabled'] ) ? 1 : 0,
			'surcharge_amount_cents' => max( 0, (int) round( (float) ( $post['surcharge_amount'] ?? 0 ) * 100 ) ),
			'surcharge_postal_codes' => array_values(
				array_filter(
					array_map(
						static fn( string $z ) => strtoupper( preg_replace( '/\s+/', '', $z ) ),
						explode( "\n", sanitize_textarea_field( (string) ( $post['surcharge_postal_codes'] ?? '' ) ) )
					)
				)
			),
			'tos_enabled'            => ! empty( $post['tos_enabled'] ) ? 1 : 0,
			'tos_text'               => wp_kses_post( (string) ( $post['tos_text'] ?? '' ) ),
			'status'                 => 'active',
			'position'               => (int) ( $post['position'] ?? 0 ),
		);
		$saved_id = $repo->save( $data );
		if ( $saved_id <= 0 ) {
			global $wpdb;
			$detail = $wpdb->last_error ? ' (' . $wpdb->last_error . ')' : '';
			$this->redirect_with_notice( 'ppaccess-levels', __( 'Could not save level.', 'paywallproject' ) . $detail, 'error' );
		}
		// Neutral extension seam. Optional integrations persist their own mapping
		// after the core level exists, without adding gateway fields to the entity.
		do_action( 'ppaccess_level_saved', $saved_id, $post );

		// Sync with Stripe only for paid levels.
		if ( ! $is_free ) {
			/** @var StripeGateway $stripe */
			$stripe = $this->container->get( StripeGateway::class );
			if ( $stripe->is_configured() ) {
				$level = $repo->find( $saved_id );
				if ( $level ) {
					$ids = $stripe->ensure_product_and_price( $level );
					if ( $ids['product'] || $ids['price'] ) {
						$repo->set_stripe_ids( $saved_id, $ids['product'], $ids['price'] );
						// Reload so surcharge service sees the updated product ID.
						$level = $repo->find( $saved_id ) ?? $level;
					}

					// Eagerly create the surcharge price in Stripe so it appears
					// under the product immediately (not deferred until first checkout).
					if ( $level->surcharge_enabled && $level->surcharge_amount_cents > 0 && ! empty( $level->stripe_product_id ) ) {
						try {
							/** @var ShippingSurchargeService $surcharge */
							$surcharge = $this->container->get( ShippingSurchargeService::class );
							$surcharge->surcharge_stripe_price_id( $level );
						} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Surcharge price failure must not block the level save.
						}
					}
				}
			}
		}

		// Turning group accounts on does nothing for the people already on this
		// level — provisioning only fires on activation, signup, or a plan
		// change, so they stay group-less until their next renewal. Say so, and
		// point at the tool, rather than letting it be discovered weeks later.
		$newly_enabled = ! empty( $data['group_accounts'] )
			&& (int) $data['group_seats'] > 0
			&& ( null === $existing || empty( $existing->group_accounts ) );

		if ( $newly_enabled ) {
			/** @var GroupBackfill $backfill */
			$backfill = $this->container->get( GroupBackfill::class );
			$waiting  = count( $backfill->candidates( $saved_id ) );
			if ( $waiting > 0 ) {
				// The count itself is rendered by the backfill panel below, which
				// recomputes it — this only has to get the admin there.
				$this->redirect_with_notice(
					'ppaccess-groups',
					__( 'Level saved. Subscribers already on this level have no group yet — new signups get one automatically, but existing ones will not until they renew.', 'paywallproject' ),
					'success',
					array(
						'backfill_level'  => $saved_id,
						'backfill_active' => 1,
					)
				);
			}
		}

		$this->redirect_with_notice(
			'ppaccess-levels',
			__( 'Level saved.', 'paywallproject' ),
			'success',
			array(
				'action' => 'edit',
				'id'     => $saved_id,
			)
		);
	}

	/**
	 * Sanitizes access rules.
	 *
	 * @param array $raw The raw rules.
	 * @return array The sanitized rules.
	 */
	private function sanitize_access_rules( array $raw ): array {
		$out = array();
		foreach ( $raw as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$post_type = isset( $rule['post_type'] ) ? sanitize_key( (string) $rule['post_type'] ) : '';
			if ( '' === $post_type ) {
				continue;
			}
			$allowed  = array_key_exists( 'allowed', $rule ) ? (int) $rule['allowed'] : -1;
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
				'allowed'   => max( -1, $allowed ),
				'post_type' => $post_type,
				'taxonomy'  => $taxonomy,
				'term'      => $term_id,
			);
		}
		return $out;
	}

	/**
	 * Append a numeric suffix until the slug is unique in ppaccess_levels.
	 *
	 * @param string $base The base slug.
	 * @return string The unique slug.
	 */
	private function ensure_unique_slug( string $base ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'ppaccess_levels';
		$slug  = $base;
		$i     = 2;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s LIMIT 1', $table, $slug ) );
			if ( ! $exists ) {
				return $slug;
			}
			$slug = $base . '-' . $i;
			++$i;
		}
	}
}
