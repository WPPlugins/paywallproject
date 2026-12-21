<?php
/**
 * Level writes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\ArticleGifts\ArticleGiftScope;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Groups\GroupBackfill;
use PaywallProjectAccess\Registration\EmailDomainPolicy;
use PaywallProjectAccess\Restrictions\MeterOptOut;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Domain\SalePrice;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Sanitize;
use PaywallProjectAccess\Support\Settings;

/**
 * Save and delete subscription levels and keep their Stripe product and price in step.
 *
 * @package PaywallProjectAccess
 */
final class LevelService {

	/**
	 * Subscriber statuses that block a level delete unless it is forced.
	 */
	public const BLOCKING_STATUSES = array(
		Subscriber::STATUS_ACTIVE,
		Subscriber::STATUS_TRIALING,
		Subscriber::STATUS_PENDING_CANCEL,
		Subscriber::STATUS_PAST_DUE,
	);

	private const INTERVALS = array( 'day', 'week', 'month', 'year' );

	public const NAME_MAX = 190;

	public const SLUG_MAX = 100;

	/**
	 * Fields stored as SMALLINT UNSIGNED, which MySQL would clip or refuse above this.
	 */
	public const COUNT_FIELDS = array( 'interval_count', 'trial_days', 'trial_period_count', 'group_seats', 'article_gifts_quota', 'meter_opt_out_days' );

	public const COUNT_MAX = 65535;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository          $levels    Level repository.
	 * @param StripeGateway            $stripe    Stripe gateway.
	 * @param ShippingSurchargeService $surcharge Surcharge prices.
	 * @param GroupBackfill            $backfill  Group backfill.
	 * @param EmailService             $emails    Email service.
	 * @param Settings                 $settings  Settings.
	 * @param AuditLog                 $audit     Audit log.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly StripeGateway $stripe,
		private readonly ShippingSurchargeService $surcharge,
		private readonly GroupBackfill $backfill,
		private readonly EmailService $emails,
		private readonly Settings $settings,
		private readonly AuditLog $audit
	) {}

	/**
	 * Turn a Levels form submission into level data for save().
	 *
	 * @param array<string,mixed> $post Unslashed form fields.
	 * @return array<string,mixed>
	 */
	public function sanitize_form( array $post ): array {
		// The level form sends one choice per other level (not offered, sell
		// as add-on, include free), so a level is never both.
		if ( ! empty( $post['level_links_sent'] ) ) {
			$post['offer_levels']   = array();
			$post['include_levels'] = array();
			foreach ( (array) ( $post['level_links'] ?? array() ) as $id => $link ) {
				if ( 'offer' === $link ) {
					$post['offer_levels'][] = absint( $id );
				} elseif ( 'include' === $link ) {
					$post['include_levels'][] = absint( $id );
				}
			}
		}
		$payment_type = isset( $post['payment_type'] ) ? sanitize_key( (string) $post['payment_type'] ) : 'recurring';
		if ( ! in_array( $payment_type, array( 'recurring', 'one_time', 'free', 'custom_amount' ), true ) ) {
			$payment_type = 'recurring';
		}
		$is_free        = 'free' === $payment_type;
		$is_custom      = 'custom_amount' === $payment_type;
		$custom_billing = $is_custom && 'recurring' === ( $post['custom_billing'] ?? 'one_time' ) ? 'recurring' : 'one_time';
		$pure_recurring = 'recurring' === $payment_type;
		$recurring      = $pure_recurring || ( $is_custom && 'recurring' === $custom_billing );

		if ( $is_free ) {
			$free_mode      = sanitize_key( (string) ( $post['free_access_duration_mode'] ?? 'unlimited' ) );
			$interval       = sanitize_key( (string) ( $post['free_access_duration_unit'] ?? 'month' ) );
			$interval_count = 'limited' === $free_mode ? max( 1, (int) ( $post['free_access_duration_count'] ?? 1 ) ) : 0;
			$price          = 0.0;
		} elseif ( $recurring ) {
			$interval       = sanitize_key( (string) ( $post['interval'] ?? 'month' ) );
			$interval_count = max( 1, (int) ( $post['interval_count'] ?? 1 ) );
			$price          = $is_custom ? 0.0 : (float) ( $post['price'] ?? 0 );
		} elseif ( $is_custom ) {
			$interval       = 'month';
			$interval_count = 0;
			$price          = 0.0;
		} else {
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
		if ( ! in_array( $interval, self::INTERVALS, true ) ) {
			$interval = 'month';
		}

		$trial_type        = 'none';
		$trial_amount      = 0.0;
		$trial_period_cnt  = 0;
		$trial_period_unit = 'month';
		if ( $pure_recurring && ! empty( $post['trial_enabled'] ) ) {
			$trial_type = sanitize_key( (string) ( $post['trial_type'] ?? 'free' ) );
			if ( ! in_array( $trial_type, array( 'free', 'paid_delay' ), true ) ) {
				$trial_type = 'free';
			}
			if ( 'free' === $trial_type ) {
				$trial_days = max( 0, (int) ( $post['trial_days'] ?? 0 ) );
			} elseif ( 'paid_delay' === $trial_type ) {
				$trial_amount      = max( 0.0, (float) ( $post['trial_amount'] ?? 0 ) );
				$trial_period_cnt  = max( 1, (int) ( $post['trial_period_count'] ?? 1 ) );
				$trial_period_unit = sanitize_key( (string) ( $post['trial_period_unit'] ?? 'month' ) );
				if ( ! in_array( $trial_period_unit, self::INTERVALS, true ) ) {
					$trial_period_unit = 'month';
				}
			}
		}

		$custom_amount_min     = $is_custom ? max( 0.0, (float) ( $post['custom_amount_min'] ?? 0 ) ) : 0.0;
		$custom_amount_max     = $is_custom ? max( 0.0, (float) ( $post['custom_amount_max'] ?? 0 ) ) : 0.0;
		$custom_amount_default = $is_custom ? max( 0.0, (float) ( $post['custom_amount_default'] ?? 0 ) ) : 0.0;
		if ( $custom_amount_max > 0 && $custom_amount_max < $custom_amount_min ) {
			$custom_amount_max = 0.0;
		}

		return array(
			'id'                     => (int) ( $post['id'] ?? 0 ),
			'name'                   => sanitize_text_field( (string) ( $post['name'] ?? '' ) ),
			'description'            => wp_kses_post( (string) ( $post['description'] ?? '' ) ),
			'price'                  => $price,
			'currency'               => $is_custom
				? strtoupper( (string) $this->settings->get( 'currency', 'USD' ) )
				: strtoupper( sanitize_text_field( (string) ( $post['currency'] ?? 'USD' ) ) ),
			'interval'               => $interval,
			'interval_count'         => $interval_count,
			'trial_days'             => $trial_days,
			'trial_type'             => $trial_type,
			'trial_amount'           => $trial_amount,
			'trial_period_count'     => $trial_period_cnt,
			'trial_period_unit'      => $trial_period_unit,
			'trial_discount_amount'  => 0.0,
			'recurring'              => $recurring ? 1 : 0,
			'form_fields'            => ( static function ( array $raw ) use ( $post ): array {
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
			'addon'                  => ! empty( $post['addon'] ) ? 1 : 0,
			'plan_change_billing'    => PlanChangeBilling::sanitize_level_mode( $post['plan_change_billing'] ?? '' ),
			'addon_included_in'      => ! empty( $post['addon'] ) ? array_values( array_filter( array_map( 'absint', (array) ( $post['addon_included_in'] ?? array() ) ) ) ) : array(),
			'offer_levels'           => array_values( array_unique( array_filter( array_map( 'absint', (array) ( $post['offer_levels'] ?? array() ) ) ) ) ),
			'offer_extras'           => array_values( array_unique( array_filter( array_map( 'absint', (array) ( $post['offer_extras'] ?? array() ) ) ) ) ),
			'include_levels'         => array_values( array_unique( array_filter( array_map( 'absint', (array) ( $post['include_levels'] ?? array() ) ) ) ) ),
			'addons_account_only'    => 'account' === ( $post['addons_offer_at'] ?? '' ) ? 1 : 0,
			'addon_sale_price'       => '' === trim( (string) ( $post['addon_sale_price'] ?? '' ) ) ? null : round( (float) $post['addon_sale_price'], 2 ),
			'addon_sale_starts'      => '' === trim( (string) ( $post['addon_sale_price'] ?? '' ) ) ? null : SalePrice::local_time( sanitize_text_field( (string) ( $post['addon_sale_starts'] ?? '' ) ) ),
			'addon_sale_ends'        => '' === trim( (string) ( $post['addon_sale_price'] ?? '' ) ) ? null : SalePrice::local_time( sanitize_text_field( (string) ( $post['addon_sale_ends'] ?? '' ) ) ),
			'free_email_domains'     => EmailDomainPolicy::parse_list( sanitize_textarea_field( (string) ( $post['free_email_domains'] ?? '' ) ) ),
			'domain_notice'          => sanitize_textarea_field( (string) ( $post['domain_notice'] ?? '' ) ),
			'subscribe_button_label' => sanitize_text_field( (string) ( $post['subscribe_button_label'] ?? '' ) ),
			'custom_amount_enabled'  => $is_custom ? 1 : 0,
			'custom_amount_min'      => $custom_amount_min,
			'custom_amount_max'      => $custom_amount_max,
			'custom_amount_default'  => $custom_amount_default,
			'group_accounts'         => ! empty( $post['group_accounts'] ) ? 1 : 0,
			'group_seats'            => max( 0, (int) ( $post['group_seats'] ?? 0 ) ),
			'article_gifts'          => ! empty( $post['article_gifts'] ) ? 1 : 0,
			'article_gifts_quota'    => max( 0, (int) ( $post['article_gifts_quota'] ?? 0 ) ),
			'article_gifts_scope'    => ArticleGiftScope::sanitize_scope( $post['article_gifts_scope'] ?? ArticleGiftScope::ALL ),
			'article_gifts_terms'    => (array) ( $post['article_gifts_terms'] ?? array() ),
			'meter_opt_out'          => ! empty( $post['meter_opt_out'] ) ? 1 : 0,
			'meter_opt_out_days'     => ! empty( $post['meter_opt_out_remember'] ) ? min( MeterOptOut::MAX_DAYS, max( 1, (int) ( $post['meter_opt_out_days'] ?? 0 ) ) ) : 0,
			'meter_opt_out_label'    => sanitize_text_field( (string) ( $post['meter_opt_out_label'] ?? '' ) ),
			'free_signup_password'   => ! empty( $post['free_signup_password'] ) ? 1 : 0,
			'free_signup_otp'        => ! empty( $post['free_signup_otp'] ) ? 1 : 0,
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
			'postal_codes_mode'      => PostalCodePolicy::sanitize_mode( $post['postal_codes_mode'] ?? PostalCodePolicy::ANY ),
			'postal_codes'           => PostalCodePolicy::parse_list( sanitize_textarea_field( (string) ( $post['postal_codes'] ?? '' ) ) ),
			'postal_codes_notice'    => sanitize_textarea_field( (string) ( $post['postal_codes_notice'] ?? '' ) ),
			'postal_codes_alt_level' => max( 0, (int) ( $post['postal_codes_alt_level'] ?? 0 ) ),
			'tos_enabled'            => ! empty( $post['tos_enabled'] ) ? 1 : 0,
			'tos_text'               => wp_kses_post( (string) ( $post['tos_text'] ?? '' ) ),
			'status'                 => 'active',
			'position'               => (int) ( $post['position'] ?? 0 ),
		);
	}

	/**
	 * Level data for save() from a partial change, keeping every field the change leaves out.
	 *
	 * @param Level|null          $existing The stored level, or null to create one.
	 * @param array<string,mixed> $changes  Fields to set: name, slug, description, price, currency,
	 *                                      payment_type (recurring, one_time, free), interval,
	 *                                      interval_count, trial_days, hidden_from_subscribe,
	 *                                      group_accounts, group_seats, article_gifts, article_gifts_quota,
	 *                                      article_gifts_scope, article_gifts_terms, addon, addons_account_only.
	 * @return array<string,mixed>
	 * @throws OperationException When the change contradicts itself or the level.
	 */
	public function apply_changes( ?Level $existing, array $changes ): array {
		$data = $existing
			? $existing->to_array()
			: ( new Level( id: 0, slug: '', name: '', currency: (string) $this->settings->get( 'currency', 'USD' ) ) )->to_array();
		unset( $data['stripe_product_id'], $data['stripe_price_id'] );

		foreach ( array( 'name', 'slug', 'description', 'currency', 'interval' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = (string) $changes[ $key ];
			}
		}
		$data['name']        = sanitize_text_field( $data['name'] );
		$data['description'] = wp_kses_post( $data['description'] );
		$data['currency']    = strtoupper( sanitize_text_field( $data['currency'] ) );
		if ( array_key_exists( 'price', $changes ) ) {
			$data['price'] = (float) $changes['price'];
		}
		foreach ( array( 'interval_count', 'group_seats', 'article_gifts_quota' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = max( 0, (int) $changes[ $key ] );
			}
		}
		foreach ( array( 'hidden_from_subscribe', 'group_accounts', 'article_gifts', 'addon', 'addons_account_only' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = $changes[ $key ];
			}
		}
		if ( array_key_exists( 'post_types', $changes ) ) {
			$data['post_types'] = array_values( array_filter( array_map( 'sanitize_key', (array) $changes['post_types'] ) ) );
		}
		if ( array_key_exists( 'access_rules', $changes ) ) {
			$data['access_rules'] = $this->sanitize_access_rules( (array) $changes['access_rules'] );
		}
		if ( array_key_exists( 'addon_included_in', $changes ) ) {
			$data['addon_included_in'] = array_values( array_filter( array_map( 'absint', (array) $changes['addon_included_in'] ) ) );
		}
		foreach ( array( 'offer_levels', 'offer_extras', 'include_levels' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = array_values( array_unique( array_filter( array_map( 'absint', (array) $changes[ $key ] ) ) ) );
			}
		}
		if ( array_key_exists( 'plan_change_billing', $changes ) ) {
			$data['plan_change_billing'] = PlanChangeBilling::sanitize_level_mode( $changes['plan_change_billing'] );
		}
		if ( array_key_exists( 'article_gifts_scope', $changes ) ) {
			$data['article_gifts_scope'] = ArticleGiftScope::sanitize_scope( $changes['article_gifts_scope'] );
		}
		if ( array_key_exists( 'article_gifts_terms', $changes ) ) {
			$data['article_gifts_terms'] = (array) $changes['article_gifts_terms'];
		}
		$type = isset( $changes['payment_type'] ) ? (string) $changes['payment_type'] : null;
		if ( null !== $type ) {
			if ( ! in_array( $type, array( 'recurring', 'one_time', 'free' ), true ) ) {
				throw new OperationException( 'ppaccess_invalid_payment_type', __( 'payment_type must be recurring, one_time, or free.', 'paywallproject' ), 400 );
			}
			$data['recurring']             = 'recurring' === $type;
			$data['custom_amount_enabled'] = false;
			if ( 'free' === $type ) {
				if ( isset( $changes['price'] ) && (float) $changes['price'] > 0 ) {
					throw new OperationException( 'ppaccess_free_level_price', __( 'A free level has no price. Leave price out or set payment_type to one_time.', 'paywallproject' ), 400 );
				}
				$data['price'] = 0.0;
				if ( ! array_key_exists( 'interval_count', $changes ) ) {
					$data['interval_count'] = 0;
				}
			}
		} elseif ( ! $existing ) {
			$data['recurring'] = true;
		}
		if ( ! empty( $data['custom_amount_enabled'] ) && isset( $changes['price'] ) ) {
			throw new OperationException( 'ppaccess_custom_amount_price', __( 'This level lets the buyer choose the amount, so it has no fixed price. Change it on the Levels screen.', 'paywallproject' ), 400 );
		}
		if ( $data['recurring'] ) {
			$data['interval_count'] = max( 1, (int) $data['interval_count'] );
		}

		$pure_recurring = $data['recurring'] && empty( $data['custom_amount_enabled'] );
		$trial_days     = array_key_exists( 'trial_days', $changes ) ? max( 0, (int) $changes['trial_days'] ) : null;
		if ( $trial_days > 0 && ! $pure_recurring ) {
			throw new OperationException( 'ppaccess_trial_needs_recurring', __( 'Only a recurring level can have a free trial.', 'paywallproject' ), 400 );
		}
		if ( null !== $trial_days || ! $pure_recurring ) {
			$data['trial_type']         = $trial_days > 0 ? 'free' : 'none';
			$data['trial_days']         = (int) $trial_days;
			$data['trial_amount']       = 0.0;
			$data['trial_period_count'] = 0;
		}

		foreach ( array( 'recurring', 'hidden_from_subscribe', 'group_accounts', 'article_gifts', 'meter_opt_out', 'free_signup_password', 'free_signup_otp', 'custom_amount_enabled', 'disable_direct_signup', 'surcharge_enabled', 'tos_enabled', 'addon' ) as $key ) {
			$data[ $key ] = ! empty( $data[ $key ] ) ? 1 : 0;
		}
		return $data;
	}

	/**
	 * Save a level. An edit that needs a new Stripe price creates it before the level row
	 * changes; a new level is stored first, because its Stripe product records the level ID.
	 *
	 * @param array<string,mixed> $data  Level data from sanitize_form() or apply_changes(). `id` 0 creates. On create,
	 *                                   `slug` must be free; on edit, it must be empty or the stored slug.
	 * @param ActorContext        $actor Who is saving.
	 * @return array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int}
	 * @throws OperationException When the data is invalid, Stripe refuses an edit, or the row cannot be written; AuditUnavailableException when the audit log cannot record it.
	 */
	public function save( array $data, ActorContext $actor ): array {
		return $this->save_over( $this->stored( (int) ( $data['id'] ?? 0 ) ), $data, $actor );
	}

	/**
	 * Apply a partial change to a level, or create one when `$id` is 0, and save it.
	 *
	 * @param int                 $id      Level ID, or 0.
	 * @param array<string,mixed> $changes Fields apply_changes() accepts.
	 * @param ActorContext        $actor   Who is saving.
	 * @return array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int}
	 * @throws OperationException When the level is missing or the change is invalid; AuditUnavailableException when the audit log cannot record it.
	 */
	public function save_changes( int $id, array $changes, ActorContext $actor ): array {
		$existing = $this->stored( $id );
		return $this->save_over( $existing, $this->apply_changes( $existing, $changes ), $actor );
	}

	/**
	 * @param int $id Level ID, or 0 for none.
	 * @return Level|null
	 * @throws OperationException When a non-zero ID names no live level.
	 */
	private function stored( int $id ): ?Level {
		if ( $id <= 0 ) {
			return null;
		}
		$level = $this->levels->find( $id );
		if ( ! $level || 'deleted' === $level->status ) {
			throw new OperationException( 'ppaccess_level_not_found', __( 'Level not found.', 'paywallproject' ), 404 );
		}
		return $level;
	}

	/**
	 * @param Level|null          $existing Stored level, or null to create.
	 * @param array<string,mixed> $data     Level data.
	 * @param ActorContext        $actor    Who is saving.
	 * @return array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int}
	 * @throws OperationException When the data is invalid, Stripe refuses an edit, or the row cannot be written; AuditUnavailableException when the audit log cannot record it.
	 */
	private function save_over( ?Level $existing, array $data, ActorContext $actor ): array {
		$data['id']   = $existing ? $existing->id : 0;
		$data['name'] = (string) ( $data['name'] ?? '' );
		$data['slug'] = $this->slug_for( $existing, $data );
		if ( mb_strlen( $data['name'] ) > self::NAME_MAX ) {
			/* translators: %d: maximum length. */
			throw new OperationException( 'ppaccess_level_name_too_long', sprintf( __( 'The name can be at most %d characters.', 'paywallproject' ), self::NAME_MAX ), 400 );
		}
		if ( strlen( $data['slug'] ) > self::SLUG_MAX ) {
			/* translators: %d: maximum length. */
			throw new OperationException( 'ppaccess_level_slug_too_long', sprintf( __( 'The slug can be at most %d characters. Choose a shorter name or slug.', 'paywallproject' ), self::SLUG_MAX ), 400 );
		}
		foreach ( self::COUNT_FIELDS as $field ) {
			if ( (int) ( $data[ $field ] ?? 0 ) > self::COUNT_MAX ) {
				/* translators: 1: field name, 2: maximum value. */
				throw new OperationException( 'ppaccess_level_count_too_large', sprintf( __( '%1$s can be at most %2$d.', 'paywallproject' ), $field, self::COUNT_MAX ), 400 );
			}
		}
		if ( (float) ( $data['price'] ?? 0 ) < 0 ) {
			throw new OperationException( 'ppaccess_negative_price', __( 'The price cannot be negative.', 'paywallproject' ), 400 );
		}
		$sale_error = SalePrice::error(
			(float) ( $data['price'] ?? 0 ),
			isset( $data['addon_sale_price'] ) && '' !== (string) $data['addon_sale_price'] ? (float) $data['addon_sale_price'] : null,
			isset( $data['addon_sale_starts'] ) && is_numeric( $data['addon_sale_starts'] ) ? (int) $data['addon_sale_starts'] : null,
			isset( $data['addon_sale_ends'] ) && is_numeric( $data['addon_sale_ends'] ) ? (int) $data['addon_sale_ends'] : null
		);
		if ( '' !== $sale_error ) {
			throw new OperationException( 'ppaccess_addon_sale_invalid', $sale_error, 400 );
		}
		if ( ! in_array( (string) ( $data['interval'] ?? '' ), self::INTERVALS, true ) ) {
			throw new OperationException( 'ppaccess_invalid_interval', __( 'The interval must be day, week, month, or year.', 'paywallproject' ), 400 );
		}
		$data = $this->with_gift_scope( $data );
		$data = $this->with_postal_codes( $data );
		$this->assert_addon_rules( $existing, $data );

		$key = $this->begin( $actor, $existing ? (string) $existing->id : 'new', $data );
		return $existing ? $this->update( $existing, $data, $key ) : $this->create( $data, $key );
	}

	/**
	 * The rules an add-on level follows, and the lock on the flag itself.
	 *
	 * @param Level|null          $existing Stored level, or null to create.
	 * @param array<string,mixed> $data     Level data.
	 * @return void
	 * @throws OperationException When a rule is broken.
	 */
	private function assert_addon_rules( ?Level $existing, array $data ): void {
		$addon = ! empty( $data['addon'] );
		if ( $existing && array_key_exists( 'addon', $data ) && $addon !== $existing->addon && ( $this->levels->count_level_holders( $existing->id ) > 0 || AddOns::count_for_level( $existing->id ) > 0 ) ) {
			throw new OperationException( 'ppaccess_addon_flag_locked', __( 'Readers already hold this level, so it cannot switch between a plan and an add-on. Create a new level instead.', 'paywallproject' ), 409 );
		}
		if ( ! $addon ) {
			return;
		}
		if ( (float) ( $data['price'] ?? 0 ) <= 0 ) {
			throw new OperationException( 'ppaccess_addon_needs_price', __( 'An add-on level must have a price above 0.', 'paywallproject' ), 400 );
		}
		$refused = array(
			'group_accounts'        => __( 'An add-on level cannot offer group accounts.', 'paywallproject' ),
			'custom_amount_enabled' => __( 'An add-on level cannot let the buyer choose the amount.', 'paywallproject' ),
			'surcharge_enabled'     => __( 'An add-on level cannot add a shipping surcharge.', 'paywallproject' ),
		);
		foreach ( $refused as $field => $message ) {
			if ( ! empty( $data[ $field ] ) ) {
				throw new OperationException( 'ppaccess_addon_' . $field, $message, 400 );
			}
		}
		if ( 'paid_delay' === (string) ( $data['trial_type'] ?? 'none' ) ) {
			throw new OperationException( 'ppaccess_addon_trial_type', __( 'An add-on level cannot have a paid-delay trial.', 'paywallproject' ), 400 );
		}
	}

	/**
	 * Settle a level's postal-code eligibility before it is stored.
	 *
	 * Eligibility is decided by the shipping postal code, so a restricted level
	 * always asks for the shipping address. That also keeps the address on the
	 * subscriber's account, which is the reason a print plan restricts at all.
	 * A level never sends readers to itself.
	 *
	 * @param array<string,mixed> $data Level data.
	 * @return array<string,mixed>
	 */
	private function with_postal_codes( array $data ): array {
		$data['postal_codes_mode'] = PostalCodePolicy::sanitize_mode( $data['postal_codes_mode'] ?? PostalCodePolicy::ANY );
		$data['postal_codes']      = PostalCodePolicy::parse_list( (array) ( $data['postal_codes'] ?? array() ) );
		if ( (int) ( $data['postal_codes_alt_level'] ?? 0 ) === (int) ( $data['id'] ?? 0 ) ) {
			$data['postal_codes_alt_level'] = 0;
		}
		if ( PostalCodePolicy::ANY !== $data['postal_codes_mode'] && ! empty( $data['postal_codes'] ) ) {
			$fields              = (array) ( $data['form_fields'] ?? array() );
			$fields['shipping']  = FormFields::REQUIRED;
			$data['form_fields'] = FormFields::sanitize( $fields );
		}
		return $data;
	}

	/**
	 * Settle a level's gift scope before it is stored.
	 *
	 * Category ids that no longer exist are dropped. "All except" with nothing
	 * left to exclude is stored as "all": both gift every post, with or
	 * without a category, so storing one shape keeps the form honest. "Only" with
	 * nothing left is refused while gifting is on, because it would let the
	 * level's subscribers gift nothing.
	 *
	 * @param array<string,mixed> $data Level data.
	 * @return array<string,mixed>
	 * @throws OperationException When gifting is on and "only" names no category that exists.
	 */
	private function with_gift_scope( array $data ): array {
		if ( ! array_key_exists( 'article_gifts_scope', $data ) && ! array_key_exists( 'article_gifts_terms', $data ) ) {
			return $data;
		}
		$scope      = ArticleGiftScope::sanitize_scope( $data['article_gifts_scope'] ?? ArticleGiftScope::ALL );
		$categories = ArticleGiftScope::sanitize_categories( $data['article_gifts_terms'] ?? array() );
		if ( array() === $categories && ArticleGiftScope::EXCEPT === $scope ) {
			$scope = ArticleGiftScope::ALL;
		}
		if ( array() === $categories && ArticleGiftScope::ONLY === $scope && ! empty( $data['article_gifts'] ) ) {
			throw new OperationException( 'ppaccess_gift_scope_empty', __( 'Choose at least one category for gift articles, or let subscribers gift all articles.', 'paywallproject' ), 400 );
		}
		$data['article_gifts_scope'] = $scope;
		$data['article_gifts_terms'] = $categories;
		return $data;
	}

	/**
	 * Delete a level and its email overrides. Stripe keeps the product and price,
	 * because existing subscriptions may still bill on them.
	 *
	 * @param int          $id    Level ID.
	 * @param bool         $force Delete even while subscribers are still on the level.
	 * @param ActorContext $actor Who is deleting.
	 * @return array{deleted:bool,subscribers:int}
	 * @throws OperationException When the level is missing or still has subscribers and force is false; AuditUnavailableException when the audit log cannot record it.
	 * @throws \Throwable Whatever the delete threw, after the audit row is closed as partial.
	 */
	public function delete( int $id, bool $force, ActorContext $actor ): array {
		$level = $this->levels->find( $id );
		if ( ! $level ) {
			throw new OperationException( 'ppaccess_level_not_found', __( 'Level not found.', 'paywallproject' ), 404 );
		}
		if ( 'deleted' === $level->status ) {
			return array(
				'deleted'     => false,
				'subscribers' => 0,
			);
		}
		$subscribers = $this->levels->count_subscribers( $id, self::BLOCKING_STATUSES );
		if ( $subscribers > 0 && ! $force ) {
			throw new OperationException(
				'ppaccess_level_has_subscribers',
				/* translators: %d: number of subscribers. */
				sprintf( _n( '%d subscriber is still active on this level. Move them to another level first, or delete with force to leave them on a deleted level.', '%d subscribers are still active on this level. Move them to another level first, or delete with force to leave them on a deleted level.', $subscribers, 'paywallproject' ), $subscribers ),
				409,
				array( 'subscribers' => $subscribers )
			);
		}

		$key = $this->begin(
			$actor,
			(string) $id,
			array(
				'force'       => $force,
				'subscribers' => $subscribers,
			)
		);
		try {
			$this->levels->delete( $id );
			$this->emails->delete_level_overrides( $id );
			do_action( 'ppaccess_level_deleted', $id );
		} catch ( \Throwable $e ) {
			$this->audit->partial( $key, array(), $e->getMessage() );
			throw $e;
		}
		$this->audit->succeed( $key );
		return array(
			'deleted'     => true,
			'subscribers' => $subscribers,
		);
	}

	/**
	 * @param array<string,mixed> $data Level data with a free slug.
	 * @param string              $key  Audit key.
	 * @return array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int}
	 * @throws OperationException When the row cannot be written.
	 */
	private function create( array $data, string $key ): array {
		$data['id'] = 0;
		$saved_id   = $this->levels->save( $data );
		$level      = $saved_id > 0 ? $this->levels->find( $saved_id ) : null;
		if ( ! $level ) {
			$this->fail_write( $key );
		}

		$note = '';
		$ids  = array(
			'product' => null,
			'price'   => null,
		);
		if ( $this->syncs_stripe( $level ) ) {
			$ids = $this->stripe->ensure_product_and_price( $level, $key );
			if ( $ids['product'] || $ids['price'] ) {
				$this->levels->set_stripe_ids( $saved_id, $ids['product'], $ids['price'] );
				$level = $this->levels->find( $saved_id ) ?? $level;
			}
			if ( '' === $ids['price'] ) {
				$note = __( 'The level was saved, but Stripe did not create its price. The first checkout tries again.', 'paywallproject' );
			}
		}
		$this->ensure_surcharge_price( $level, $key );
		$this->audit->succeed( $key, $this->created_ids( $ids ), $note );

		return array(
			'level'                  => $level,
			'created'                => true,
			'previous_price_id'      => '',
			'new_price_id'           => (string) $ids['price'],
			'stripe_note'            => $note,
			'group_backfill_waiting' => $this->backfill_waiting( null, $level ),
		);
	}

	/**
	 * @param Level               $existing Stored level.
	 * @param array<string,mixed> $data     Level data.
	 * @param string              $key      Audit key.
	 * @return array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int}
	 * @throws OperationException When Stripe refuses or the row cannot be written.
	 * @throws \Throwable Whatever the local write threw, after the audit row is closed as partial.
	 */
	private function update( Level $existing, array $data, string $key ): array {
		$ids       = array(
			'product' => null,
			'price'   => null,
		);
		$candidate = Level::from_row( array_merge( $existing->to_array(), $data ) );
		if ( $this->syncs_stripe( $candidate ) ) {
			$ids = $this->stripe->ensure_product_and_price( $candidate, $key );
			if ( '' === $ids['price'] ) {
				$message = __( 'Stripe did not create the new price, so nothing was changed. Check the Stripe connection and try again.', 'paywallproject' );
				$this->audit->fail( $key, $message . ( $ids['product'] ? ' Product ' . $ids['product'] . ' was created.' : '' ) );
				throw new OperationException( 'ppaccess_stripe_price_failed', $message, 502 );
			}
			if ( $ids['product'] || $ids['price'] ) {
				$data['stripe_product_id'] = $ids['product'];
				$data['stripe_price_id']   = $ids['price'];
			}
		}

		try {
			$saved = $this->levels->save( $data );
			$level = $saved > 0 ? $this->levels->find( $existing->id ) : null;
		} catch ( \Throwable $e ) {
			$this->audit->partial( $key, $this->created_ids( $ids ), $e->getMessage() );
			throw $e;
		}
		if ( ! $level ) {
			global $wpdb;
			$message = __( 'Could not save level.', 'paywallproject' ) . ( ! empty( $wpdb->last_error ) ? ' (' . $wpdb->last_error . ')' : '' );
			if ( $this->syncs_stripe( $candidate ) ) {
				$message .= ' ' . ( '' !== (string) $ids['price']
					/* translators: %s: Stripe price ID. */
					? sprintf( __( 'Stripe already has the new price %s, but this level still uses its old price. Save again to retry.', 'paywallproject' ), $ids['price'] )
					: __( 'Stripe already has the new level name, but this site still has the old level. Save again to retry.', 'paywallproject' ) );
				$this->audit->partial( $key, $this->created_ids( $ids ), $message );
			} else {
				$this->audit->fail( $key, $message );
			}
			throw new OperationException( 'ppaccess_level_save_failed', $message, 500 );
		}
		$this->ensure_surcharge_price( $level, $key );
		$this->audit->succeed( $key, $this->created_ids( $ids ) );

		return array(
			'level'                  => $level,
			'created'                => false,
			'previous_price_id'      => (string) $existing->stripe_price_id,
			'new_price_id'           => (string) $ids['price'],
			'stripe_note'            => '',
			'group_backfill_waiting' => $this->backfill_waiting( $existing, $level ),
		);
	}

	/**
	 * The level's slug: the stored one on edit; on create, the requested one or one made from the name.
	 *
	 * @param Level|null          $existing Stored level.
	 * @param array<string,mixed> $data     Level data.
	 * @return string
	 * @throws OperationException When the name is empty or a requested slug is taken or changed.
	 */
	private function slug_for( ?Level $existing, array $data ): string {
		$requested = sanitize_title( (string) ( $data['slug'] ?? '' ) );
		if ( $existing ) {
			if ( '' !== $requested && $requested !== $existing->slug ) {
				throw new OperationException( 'ppaccess_slug_immutable', __( 'A level slug cannot change, because checkout links use it.', 'paywallproject' ), 400 );
			}
			$slug = $existing->slug;
		} elseif ( '' !== $requested ) {
			if ( $this->levels->find_by_slug( $requested ) ) {
				/* translators: %s: level slug. */
				throw new OperationException( 'ppaccess_slug_taken', sprintf( __( 'A level with the slug "%s" already exists. Edit that level, or choose another slug.', 'paywallproject' ), $requested ), 409 );
			}
			$slug = $requested;
		} else {
			$slug = $this->unique_slug( sanitize_title( $data['name'] ) );
		}
		if ( '' === $data['name'] || '' === $slug ) {
			throw new OperationException( 'ppaccess_level_name_required', __( 'Name is required.', 'paywallproject' ), 400 );
		}
		return $slug;
	}

	/**
	 * Append a numeric suffix until the slug is free.
	 *
	 * @param string $base The base slug.
	 * @return string
	 */
	private function unique_slug( string $base ): string {
		if ( '' === $base ) {
			return '';
		}
		$slug = $base;
		$i    = 2;
		while ( $this->levels->find_by_slug( $slug ) ) {
			$slug = $base . '-' . $i;
			++$i;
		}
		return $slug;
	}

	/**
	 * Paid levels sync with Stripe when it is configured.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	private function syncs_stripe( Level $level ): bool {
		return ! $level->is_free() && $this->stripe->is_configured();
	}

	/**
	 * Create the surcharge price now, so it shows under the Stripe product before the first checkout.
	 *
	 * @param Level  $level Saved level.
	 * @param string $key   Audit key.
	 * @return void
	 */
	private function ensure_surcharge_price( Level $level, string $key ): void {
		if ( ! $this->syncs_stripe( $level ) || ! $level->surcharge_enabled || $level->surcharge_amount_cents <= 0 || empty( $level->stripe_product_id ) ) {
			return;
		}
		try {
			$this->surcharge->surcharge_stripe_price_id( $level, $key . '-surcharge' );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Checkout creates it later.
		}
	}

	/**
	 * Count the subscribers who have no group until they renew, when this save turns group accounts on.
	 *
	 * @param Level|null $existing Level before the save.
	 * @param Level      $level    Saved level.
	 * @return int Subscribers waiting for a group.
	 */
	private function backfill_waiting( ?Level $existing, Level $level ): int {
		$newly_enabled = $level->group_accounts && $level->group_seats > 0 && ( null === $existing || ! $existing->group_accounts );
		return $newly_enabled ? count( $this->backfill->candidates( $level->id ) ) : 0;
	}

	/**
	 * @param array{product:?string,price:?string} $ids IDs from ensure_product_and_price().
	 * @return string[]
	 */
	private function created_ids( array $ids ): array {
		return array_values( array_filter( array( (string) $ids['product'], (string) $ids['price'] ) ) );
	}

	/**
	 * @param ActorContext        $actor     Who is acting.
	 * @param string              $target_id Level ID, or `new`.
	 * @param array<string,mixed> $input     What is being written.
	 * @return string Audit key.
	 * @throws AuditUnavailableException When the row cannot be written.
	 */
	private function begin( ActorContext $actor, string $target_id, array $input ): string {
		try {
			return $this->audit->begin( $actor, 'level', $target_id, $input, $this->stripe->mode() );
		} catch ( AuditUnavailableException $e ) {
			throw AuditUnavailableException::for_staff();
		}
	}

	/**
	 * @param string $key Audit key.
	 * @return never
	 * @throws OperationException Always.
	 */
	private function fail_write( string $key ): never {
		global $wpdb;
		$detail = ! empty( $wpdb->last_error ) ? ' (' . $wpdb->last_error . ')' : '';
		$this->audit->fail( $key, 'Could not save level.' . $detail );
		throw new OperationException( 'ppaccess_level_save_failed', __( 'Could not save level.', 'paywallproject' ) . $detail, 500 );
	}

	/**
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
}
