<?php
/**
 * Level domain entity.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

use PaywallProjectAccess\ArticleGifts\ArticleGiftScope;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\PostalCodePolicy;

/**
 * Level domain entity.
 *
 * @package PaywallProjectAccess
 */
final class Level {

	/**
	 * Constructor.
	 *
	 * @param int         $id Level ID.
	 * @param string      $slug Level slug.
	 * @param string      $name Level name.
	 * @param string      $description Level description.
	 * @param float       $price Price.
	 * @param string      $currency Currency code.
	 * @param string      $interval Billing interval.
	 * @param int         $interval_count Interval count.
	 * @param int         $trial_days Trial days.
	 * @param string      $trial_type Trial type.
	 * @param float       $trial_amount Trial amount.
	 * @param int         $trial_period_count Trial period count.
	 * @param string      $trial_period_unit Trial period unit.
	 * @param float       $trial_discount_amount Trial discount amount.
	 * @param array       $post_types Allowed post types.
	 * @param array       $taxonomies Allowed taxonomies.
	 * @param array       $access_rules Access rules.
	 * @param bool        $recurring Whether recurring.
	 * @param array       $form_fields Form fields.
	 * @param string      $checkout_form_layout Checkout form layout.
	 * @param string      $checkout_page_template Checkout page template.
	 * @param string|null $stripe_product_id Stripe product ID.
	 * @param string|null $stripe_price_id Stripe price ID.
	 * @param bool        $group_accounts Whether this is a group/team level.
	 * @param int         $group_seats Number of seats for group levels.
	 * @param bool        $article_gifts Whether subscribers on this level can gift articles.
	 * @param int         $article_gifts_quota How many article gifts they get each calendar month.
	 * @param bool        $surcharge_enabled Whether a shipping surcharge applies.
	 * @param int         $surcharge_amount_cents Surcharge amount in cents.
	 * @param array       $surcharge_postal_codes Postal codes exempt from surcharge.
	 * @param bool        $tos_enabled Whether a terms-of-service checkbox is shown.
	 * @param string      $tos_text Terms-of-service text.
	 * @param bool        $hidden_from_subscribe Whether hidden from the subscribe grid.
	 * @param bool        $disable_direct_signup Whether direct signup links are disabled.
	 * @param string      $subscribe_button_label Custom label for the subscribe button (blank = default "Subscribe").
	 * @param bool        $custom_amount_enabled Whether the buyer chooses the amount.
	 * @param float       $custom_amount_min Minimum custom amount.
	 * @param float       $custom_amount_max Maximum custom amount (0 = no maximum).
	 * @param float       $custom_amount_default Suggested custom amount.
	 * @param int         $position Position.
	 * @param string      $status Status.
	 * @param string      $created_at Created date.
	 * @param string      $updated_at Updated date.
	 * @param array       $free_email_domains Email domains this level is free to, for new accounts only.
	 * @param string      $domain_notice What the sign-up form says about who this level is for; blank uses the default wording.
	 * @param string      $article_gifts_scope Which articles can be gifted: all, only (these categories), or except (these categories).
	 * @param array       $article_gifts_terms Category term ids the gift scope names.
	 * @param bool        $meter_opt_out Whether readers on this level who reach their free-article limit can keep reading without upgrading.
	 * @param int         $meter_opt_out_days Days an opt-out lasts for every article (default 1); 0 asks again on each article.
	 * @param string      $meter_opt_out_label Text of the opt-out link; blank uses the default wording.
	 * @param bool        $free_signup_password Whether the free sign-up form lets a new reader choose their password.
	 * @param bool        $free_signup_otp Whether the free sign-up form confirms a new reader's email with an emailed code.
	 * @param string      $postal_codes_mode Who may take the level by shipping postal code: any, only (these codes) or except (these codes).
	 * @param array       $postal_codes Postal codes the mode names.
	 * @param string      $postal_codes_notice What the sign-up form says about who this level is for; blank uses the default wording.
	 * @param int         $postal_codes_alt_level Level an ineligible reader is sent to instead (0 = none).
	 * @param bool        $addon Whether readers buy this level on top of their plan, never as the plan itself.
	 * @param string      $plan_change_billing How a reader leaving this level is billed: '' follows the site setting, or prorate / full_price.
	 * @param int[]       $addon_included_in For an add-on level: plan levels that already include it, so their readers are never offered it.
	 * @param int[]       $offer_levels Other levels a reader buying this one may add at checkout, each its own subscription at its own price.
	 * @param int[]       $offer_extras Products (extras) a reader buying this one may add at checkout.
	 * @param int[]       $include_levels Other levels this one already includes: it opens what they open, its readers are never offered them, and moving to it ends them as add-ons.
	 * @param float|null  $addon_sale_price  Sale price when bought as an add-on, or null for none.
	 * @param int|null    $addon_sale_starts When that sale starts (timestamp), or null.
	 * @param int|null    $addon_sale_ends   When that sale ends (timestamp), or null.
	 * @param bool        $addons_account_only Offer this level's add-ons in My Account only, not at checkout.
	 */
	public function __construct(
		public int $id,
		public string $slug,
		public string $name,
		public string $description = '',
		public float $price = 0.0,
		public string $currency = 'USD',
		public string $interval = 'month',
		public int $interval_count = 1,
		public int $trial_days = 0,
		public string $trial_type = 'none',
		public float $trial_amount = 0.0,
		public int $trial_period_count = 0,
		public string $trial_period_unit = 'month',
		public float $trial_discount_amount = 0.0,
		public array $post_types = array( 'post' ),
		public array $taxonomies = array(),
		public array $access_rules = array(),
		public bool $recurring = true,
		public array $form_fields = array(),
		public string $checkout_form_layout = 'global',
		public string $checkout_page_template = 'global',
		public ?string $stripe_product_id = null,
		public ?string $stripe_price_id = null,
		public bool $group_accounts = false,
		public int $group_seats = 0,
		public bool $article_gifts = false,
		public int $article_gifts_quota = 0,
		public bool $surcharge_enabled = false,
		public int $surcharge_amount_cents = 0,
		public array $surcharge_postal_codes = array(),
		public bool $tos_enabled = false,
		public string $tos_text = '',
		public bool $hidden_from_subscribe = false,
		public bool $disable_direct_signup = false,
		public string $subscribe_button_label = '',
		public bool $custom_amount_enabled = false,
		public float $custom_amount_min = 0.0,
		public float $custom_amount_max = 0.0,
		public float $custom_amount_default = 0.0,
		public int $position = 0,
		public string $status = 'active',
		public string $created_at = '',
		public string $updated_at = '',
		// Appended rather than grouped with the other access flags so that any
		// positional construction of a Level keeps working.
		public array $free_email_domains = array(),
		public string $domain_notice = '',
		public string $article_gifts_scope = 'all',
		public array $article_gifts_terms = array(),
		public bool $meter_opt_out = false,
		public int $meter_opt_out_days = 1,
		public string $meter_opt_out_label = '',
		public bool $free_signup_password = false,
		public bool $free_signup_otp = false,
		public string $postal_codes_mode = 'any',
		public array $postal_codes = array(),
		public string $postal_codes_notice = '',
		public int $postal_codes_alt_level = 0,
		public bool $addon = false,
		public string $plan_change_billing = '',
		public array $addon_included_in = array(),
		public array $offer_levels = array(),
		public array $offer_extras = array(),
		public array $include_levels = array(),
		public ?float $addon_sale_price = null,
		public ?int $addon_sale_starts = null,
		public ?int $addon_sale_ends = null,
		public bool $addons_account_only = false,
	) {}

	/**
	 * Create from database row.
	 *
	 * @param array $row Database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$addon_sale = SalePrice::from_columns( (float) ( $row['price'] ?? 0 ), $row['addon_sale_price'] ?? null, $row['addon_sale_starts'] ?? null, $row['addon_sale_ends'] ?? null );
		return new self(
			id: (int) $row['id'],
			slug: (string) $row['slug'],
			name: (string) $row['name'],
			description: (string) ( $row['description'] ?? '' ),
			price: (float) $row['price'],
			currency: (string) ( $row['currency'] ?? 'USD' ),
			interval: (string) ( $row['interval'] ?? 'month' ),
			interval_count: (int) ( $row['interval_count'] ?? 1 ),
			trial_days: (int) ( $row['trial_days'] ?? 0 ),
			trial_type: (string) ( $row['trial_type'] ?? 'none' ),
			trial_amount: (float) ( $row['trial_amount'] ?? 0 ),
			trial_period_count: (int) ( $row['trial_period_count'] ?? 0 ),
			trial_period_unit: (string) ( $row['trial_period_unit'] ?? 'month' ),
			trial_discount_amount: (float) ( $row['trial_discount_amount'] ?? 0 ),
			post_types: self::decode_array( $row['post_types'] ?? null, array( 'post' ) ),
			taxonomies: self::decode_array( $row['taxonomies'] ?? null, array() ),
			access_rules: self::decode_array( $row['access_rules'] ?? null, array() ),
			recurring: ! empty( $row['recurring'] ),
			form_fields: FormFields::sanitize( self::decode_array( $row['form_fields'] ?? null, array() ) ),
			checkout_form_layout: self::sanitize_checkout_form_layout( $row['checkout_form_layout'] ?? 'global' ),
			checkout_page_template: self::sanitize_checkout_page_template( $row['checkout_page_template'] ?? 'global' ),
			stripe_product_id: $row['stripe_product_id'] ?? null,
			stripe_price_id: $row['stripe_price_id'] ?? null,
			group_accounts: ! empty( $row['group_accounts'] ),
			group_seats: (int) ( $row['group_seats'] ?? 0 ),
			article_gifts: ! empty( $row['article_gifts'] ),
			article_gifts_quota: (int) ( $row['article_gifts_quota'] ?? 0 ),
			surcharge_enabled: ! empty( $row['surcharge_enabled'] ),
			surcharge_amount_cents: (int) ( $row['surcharge_amount_cents'] ?? 0 ),
			surcharge_postal_codes: self::decode_array( $row['surcharge_postal_codes'] ?? null, array() ),
			tos_enabled: ! empty( $row['tos_enabled'] ),
			tos_text: (string) ( $row['tos_text'] ?? '' ),
			hidden_from_subscribe: ! empty( $row['hidden_from_subscribe'] ),
			disable_direct_signup: ! empty( $row['disable_direct_signup'] ),
			subscribe_button_label: (string) ( $row['subscribe_button_label'] ?? '' ),
			custom_amount_enabled: ! empty( $row['custom_amount_enabled'] ),
			custom_amount_min: (float) ( $row['custom_amount_min'] ?? 0 ),
			custom_amount_max: (float) ( $row['custom_amount_max'] ?? 0 ),
			custom_amount_default: (float) ( $row['custom_amount_default'] ?? 0 ),
			position: (int) ( $row['position'] ?? 0 ),
			status: (string) ( $row['status'] ?? 'active' ),
			created_at: (string) ( $row['created_at'] ?? '' ),
			updated_at: (string) ( $row['updated_at'] ?? '' ),
			free_email_domains: self::decode_array( $row['free_email_domains'] ?? null, array() ),
			domain_notice: (string) ( $row['domain_notice'] ?? '' ),
			article_gifts_scope: ArticleGiftScope::sanitize_scope( $row['article_gifts_scope'] ?? ArticleGiftScope::ALL ),
			article_gifts_terms: array_values( array_filter( array_map( 'intval', self::decode_array( $row['article_gifts_terms'] ?? null, array() ) ) ) ),
			meter_opt_out: ! empty( $row['meter_opt_out'] ),
			meter_opt_out_days: max( 0, (int) ( $row['meter_opt_out_days'] ?? 1 ) ),
			meter_opt_out_label: (string) ( $row['meter_opt_out_label'] ?? '' ),
			free_signup_password: ! empty( $row['free_signup_password'] ),
			free_signup_otp: ! empty( $row['free_signup_otp'] ),
			postal_codes_mode: PostalCodePolicy::sanitize_mode( $row['postal_codes_mode'] ?? PostalCodePolicy::ANY ),
			postal_codes: PostalCodePolicy::parse_list( self::decode_array( $row['postal_codes'] ?? null, array() ) ),
			postal_codes_notice: (string) ( $row['postal_codes_notice'] ?? '' ),
			postal_codes_alt_level: max( 0, (int) ( $row['postal_codes_alt_level'] ?? 0 ) ),
			addon: ! empty( $row['addon'] ),
			plan_change_billing: \PaywallProjectAccess\Subscriptions\PlanChangeBilling::sanitize_level_mode( $row['plan_change_billing'] ?? '' ),
			addon_included_in: array_values( array_filter( array_map( 'absint', self::decode_array( $row['addon_included_in'] ?? null, array() ) ) ) ),
			offer_levels: array_values( array_filter( array_map( 'absint', self::decode_array( $row['offer_levels'] ?? null, array() ) ) ) ),
			offer_extras: array_values( array_filter( array_map( 'absint', self::decode_array( $row['offer_extras'] ?? null, array() ) ) ) ),
			include_levels: array_values( array_filter( array_map( 'absint', self::decode_array( $row['include_levels'] ?? null, array() ) ) ) ),
			addon_sale_price: $addon_sale->sale,
			addon_sale_starts: $addon_sale->starts,
			addon_sale_ends: $addon_sale->ends,
			addons_account_only: ! empty( $row['addons_account_only'] ),
		);
	}

	/**
	 * Decode array from JSON.
	 *
	 * @param mixed $value         Value to decode.
	 * @param array $default_value Default value.
	 * @return array
	 */
	private static function decode_array( mixed $value, array $default_value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return $default_value;
	}

	/**
	 * Sanitize checkout form layout.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	private static function sanitize_checkout_form_layout( mixed $value ): string {
		$value = is_string( $value ) ? sanitize_key( $value ) : 'global';
		return in_array( $value, array( 'global', 'default', 'stepped' ), true ) ? $value : 'global';
	}

	/**
	 * Sanitize checkout page template.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	private static function sanitize_checkout_page_template( mixed $value ): string {
		$value = is_string( $value ) ? sanitize_key( $value ) : 'global';
		return in_array( $value, array( 'global', 'default', 'full_page', 'standalone', 'standalone_full' ), true ) ? $value : 'global';
	}

	/**
	 * Convert to array.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'id'                     => $this->id,
			'slug'                   => $this->slug,
			'name'                   => $this->name,
			'description'            => $this->description,
			'price'                  => $this->price,
			'currency'               => $this->currency,
			'interval'               => $this->interval,
			'interval_count'         => $this->interval_count,
			'trial_days'             => $this->trial_days,
			'trial_type'             => $this->trial_type,
			'trial_amount'           => $this->trial_amount,
			'trial_period_count'     => $this->trial_period_count,
			'trial_period_unit'      => $this->trial_period_unit,
			'trial_discount_amount'  => $this->trial_discount_amount,
			'post_types'             => $this->post_types,
			'taxonomies'             => $this->taxonomies,
			'access_rules'           => $this->access_rules,
			'recurring'              => $this->recurring,
			'form_fields'            => $this->form_fields,
			'checkout_form_layout'   => $this->checkout_form_layout,
			'checkout_page_template' => $this->checkout_page_template,
			'stripe_product_id'      => $this->stripe_product_id,
			'stripe_price_id'        => $this->stripe_price_id,
			'group_accounts'         => $this->group_accounts,
			'group_seats'            => $this->group_seats,
			'article_gifts'          => $this->article_gifts,
			'article_gifts_quota'    => $this->article_gifts_quota,
			'article_gifts_scope'    => $this->article_gifts_scope,
			'article_gifts_terms'    => $this->article_gifts_terms,
			'meter_opt_out'          => $this->meter_opt_out,
			'meter_opt_out_days'     => $this->meter_opt_out_days,
			'meter_opt_out_label'    => $this->meter_opt_out_label,
			'free_signup_password'   => $this->free_signup_password,
			'free_signup_otp'        => $this->free_signup_otp,
			'surcharge_enabled'      => $this->surcharge_enabled,
			'surcharge_amount_cents' => $this->surcharge_amount_cents,
			'surcharge_postal_codes' => $this->surcharge_postal_codes,
			'postal_codes_mode'      => $this->postal_codes_mode,
			'postal_codes'           => $this->postal_codes,
			'postal_codes_notice'    => $this->postal_codes_notice,
			'postal_codes_alt_level' => $this->postal_codes_alt_level,
			'tos_enabled'            => $this->tos_enabled,
			'tos_text'               => $this->tos_text,
			'hidden_from_subscribe'  => $this->hidden_from_subscribe,
			'disable_direct_signup'  => $this->disable_direct_signup,
			'subscribe_button_label' => $this->subscribe_button_label,
			'custom_amount_enabled'  => $this->custom_amount_enabled,
			'custom_amount_min'      => $this->custom_amount_min,
			'custom_amount_max'      => $this->custom_amount_max,
			'custom_amount_default'  => $this->custom_amount_default,
			'position'               => $this->position,
			'status'                 => $this->status,
			'addon'                  => $this->addon,
			'plan_change_billing'    => $this->plan_change_billing,
			'addon_included_in'      => $this->addon_included_in,
			'offer_levels'           => $this->offer_levels,
			'offer_extras'           => $this->offer_extras,
			'include_levels'         => $this->include_levels,
			'addon_sale_price'       => $this->addon_sale_price,
			'addon_sale_starts'      => $this->addon_sale_starts,
			'addon_sale_ends'        => $this->addon_sale_ends,
			'addons_account_only'    => $this->addons_account_only,
		);
	}

	/**
	 * The sale price for buying this level as an add-on, set or not.
	 *
	 * @return SalePrice
	 */
	public function addon_sale(): SalePrice {
		return new SalePrice( (float) $this->price, $this->addon_sale_price, $this->addon_sale_starts, $this->addon_sale_ends );
	}

	/**
	 * Check if free level.
	 *
	 * @return bool
	 */
	public function is_free(): bool {
		return ! $this->recurring && ! $this->custom_amount_enabled && $this->price <= 0;
	}

	/**
	 * Whether this level lets the buyer choose their own amount (donation /
	 * pay what you want). Works for both one-time and recurring billing.
	 *
	 * @return bool
	 */
	public function custom_amount_active(): bool {
		return $this->custom_amount_enabled;
	}

	/**
	 * Resolve the charge (in cents) for this level given an optional
	 * buyer-entered amount.
	 *
	 * For custom-amount levels the requested value is clamped to the configured
	 * [min, max] range (a max of 0 means "no maximum"), falling back to the
	 * suggested default when nothing usable was supplied. For ordinary levels
	 * the fixed price is always used. The same resolved amount is used whether
	 * the level bills once or recurring.
	 *
	 * @param float|null $requested Buyer-entered amount in major units, or null.
	 * @return int Amount in the smallest currency unit (cents).
	 */
	public function resolve_amount_cents( ?float $requested ): int {
		if ( ! $this->custom_amount_active() ) {
			return (int) round( $this->price * 100 );
		}

		$min_cents     = (int) round( $this->custom_amount_min * 100 );
		$max_cents     = (int) round( $this->custom_amount_max * 100 );
		$default_cents = (int) round( $this->custom_amount_default * 100 );

		$cents = ( null !== $requested && $requested > 0 ) ? (int) round( $requested * 100 ) : 0;
		if ( $cents <= 0 ) {
			$cents = $default_cents > 0 ? $default_cents : $min_cents;
		}
		if ( $min_cents > 0 && $cents < $min_cents ) {
			$cents = $min_cents;
		}
		if ( $max_cents > 0 && $cents > $max_cents ) {
			$cents = $max_cents;
		}

		return max( 0, $cents );
	}
}
