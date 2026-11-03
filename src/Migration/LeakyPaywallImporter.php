<?php
/**
 * Leaky Paywall importer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Post;
use WP_User;

/**
 * Imports subscription levels, users, and transactions from Leaky Paywall into PaywallProject.
 *
 * @package PaywallProjectAccess\Migration
 */
final class LeakyPaywallImporter {

	private const OPTION_KEYS = array(
		'issuem-leaky-paywall',
		'leaky_paywall_settings',
	);

	/**
	 * Constructor.
	 *
	 * @param LevelRepository       $levels       Level repository.
	 * @param TransactionRepository $transactions Transaction repository.
	 * @param Settings              $settings     Plugin settings.
	 * @param GroupService          $groups       Group service.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly TransactionRepository $transactions,
		private readonly Settings $settings,
		private readonly GroupService $groups
	) {}

	/**
	 * Run the import (or dry-run) and return a summary of affected records.
	 *
	 * @param bool                  $commit               Whether to write changes to the database.
	 * @param array<string|int,int> $manual_level_map     Optional admin-supplied LP-level-ID → PP-level-ID map.
	 * @param int                   $offset               First record of this batch.
	 * @param int                   $limit                Batch size; 0 means no limit.
	 * @param bool                  $lookup_subscriptions Whether to look up missing subscription IDs in Stripe.
	 * @param string                $phase                Import phase: 'users' or 'transactions'.
	 * @return array{users: int, levels: int, transactions: int, details: list<array<string,mixed>>, total_users: int, offset: int} Import summary.
	 */
	public function import( bool $commit, array $manual_level_map = array(), int $offset = 0, int $limit = 0, bool $lookup_subscriptions = false, string $phase = 'users' ): array {
		$lp_settings = $this->leaky_settings();
		$level_map   = array();

		// Levels are tiny and needed for the level_map in every phase.
		$levels = $this->import_levels( $lp_settings, $commit, $level_map, $manual_level_map );

		// Transactions are their own batched phase. Loading every lp_transaction
		// post in one request (the old behaviour) exhausted memory / timed out on
		// the first batch of a large site.
		if ( 'transactions' === $phase ) {
			$total_transactions = 0;
			$transactions       = $this->import_transactions( $lp_settings, $commit, $level_map, $offset, $limit, $total_transactions );
			return array(
				'users'              => 0,
				'levels'             => $levels,
				'transactions'       => $transactions,
				'groups'             => 0,
				'details'            => array(),
				'total_users'        => 0,
				'offset'             => $offset,
				'total_transactions' => $total_transactions,
			);
		}

		// Groups run after users so owners/members already exist with their levels.
		// Groups are few, so they're processed in a single pass.
		if ( 'groups' === $phase ) {
			$groups = $this->import_groups( $lp_settings, $commit, $level_map );
			return array(
				'users'              => 0,
				'levels'             => $levels,
				'transactions'       => 0,
				'groups'             => $groups,
				'details'            => array(),
				'total_users'        => 0,
				'offset'             => $offset,
				'total_transactions' => 0,
			);
		}

		if ( $commit && ! empty( $lp_settings ) && 0 === $offset ) {
			$this->import_settings( $lp_settings );
		}

		$details     = array();
		$total_users = 0;
		$users       = $this->import_users( $lp_settings, $commit, $level_map, $details, $offset, $limit, $lookup_subscriptions, $total_users );

		return array(
			'users'              => $users,
			'levels'             => $levels,
			'transactions'       => 0,
			'groups'             => 0,
			'details'            => $details,
			'total_users'        => $total_users,
			'offset'             => $offset,
			'total_transactions' => 0,
		);
	}

	/**
	 * Read and return Leaky Paywall settings from one of the known option keys.
	 *
	 * Uses LP's own get_leaky_paywall_settings() when available so that defaults
	 * (including the default levels array) are merged in via wp_parse_args.
	 *
	 * @return array<string,mixed> Leaky Paywall settings, or empty array if not found.
	 */
	private function leaky_settings(): array {
		if ( function_exists( 'get_leaky_paywall_settings' ) ) {
			$value = get_leaky_paywall_settings();
			if ( is_array( $value ) && ! empty( $value ) ) {
				return $value;
			}
		}

		foreach ( self::OPTION_KEYS as $key ) {
			$value = get_option( $key, array() );
			if ( is_array( $value ) && ! empty( $value ) ) {
				return $value;
			}
		}

		return array();
	}

	/**
	 * Copy general settings from Leaky Paywall into PaywallProject settings.
	 *
	 * @param array<string,mixed> $lp_settings Leaky Paywall settings array.
	 */
	private function import_settings( array $lp_settings ): void {
		$currency = $this->currency( $lp_settings );
		$mode     = $this->mode( $lp_settings );
		$rules    = $this->restriction_rules_from_settings( $lp_settings );

		$values = array(
			'site_name'                  => sanitize_text_field( (string) ( $lp_settings['site_name'] ?? $this->settings->get( 'site_name', '' ) ) ),
			'currency'                   => $currency,
			'currency_position'          => sanitize_key( (string) ( $lp_settings['leaky_paywall_currency_position'] ?? $this->settings->get( 'currency_position', 'left' ) ) ),
			'thousand_separator'         => sanitize_text_field( (string) ( $lp_settings['leaky_paywall_thousand_separator'] ?? $this->settings->get( 'thousand_separator', ',' ) ) ),
			'decimal_separator'          => sanitize_text_field( (string) ( $lp_settings['leaky_paywall_decimal_separator'] ?? $this->settings->get( 'decimal_separator', '.' ) ) ),
			'number_decimals'            => max( 0, (int) ( $lp_settings['leaky_paywall_decimal_number'] ?? $this->settings->get( 'number_decimals', 2 ) ) ),
			'page_for_subscribe'         => $this->prefer_current( (int) $this->settings->get( 'page_for_subscribe', 0 ), (int) ( $lp_settings['page_for_subscription'] ?? 0 ) ),
			'page_for_login'             => $this->prefer_current( (int) $this->settings->get( 'page_for_login', 0 ), (int) ( $lp_settings['page_for_login'] ?? 0 ) ),
			'page_for_account'           => $this->prefer_current( (int) $this->settings->get( 'page_for_account', 0 ), (int) ( $lp_settings['page_for_profile'] ?? 0 ) ),
			'page_for_terms'             => $this->prefer_current( (int) $this->settings->get( 'page_for_terms', 0 ), (int) ( $lp_settings['page_for_terms'] ?? 0 ) ),
			'meter_count'                => $this->meter_count( $lp_settings, $rules ),
			'meter_post_types'           => $this->post_types_from_rules( $rules, (array) ( $lp_settings['post_types'] ?? array( 'post' ) ) ),
			'restricted_post_types'      => $this->post_types_from_rules( $rules, (array) ( $lp_settings['post_types'] ?? array( 'post' ) ) ),
			'content_restrictions'       => $rules,
			'bypass_restriction_roles'   => $this->role_list( (array) ( $lp_settings['bypass_paywall_restrictions'] ?? array( 'administrator' ) ) ),
			'js_post_container'          => sanitize_text_field( (string) ( $lp_settings['js_restrictions_post_container'] ?? $this->settings->get( 'js_post_container', 'article .entry-content' ) ) ),
			'js_page_container'          => sanitize_text_field( (string) ( $lp_settings['js_restrictions_page_container'] ?? $this->settings->get( 'js_page_container', 'article .entry-content' ) ) ),
			// Leaky Paywall's lead-in is an element/paragraph count; our lead-in is a
			// word count, so we don't carry it over — the site uses our word default.
			'meter_period_value'         => max( 1, (int) ( $lp_settings['cookie_expiration'] ?? $this->settings->get( 'meter_period_value', 30 ) ) ),
			'meter_period_unit'          => $this->period_unit( (string) ( $lp_settings['cookie_expiration_interval'] ?? 'day' ) ),
			'stripe_mode'                => $this->prefer_current( $this->settings->get( 'stripe_mode', '' ), $mode ),
			'stripe_checkout_mode'       => $this->prefer_current( $this->settings->get( 'stripe_checkout_mode', '' ), ( $this->truthy( $lp_settings['enable_stripe_elements'] ?? 'no' ) ? 'inline' : 'redirect' ) ),
			'stripe_test_publishable'    => $this->prefer_current( $this->settings->get( 'stripe_test_publishable', '' ), sanitize_text_field( (string) ( $lp_settings['test_publishable_key'] ?? '' ) ) ),
			'stripe_test_secret'         => $this->prefer_current( $this->settings->get( 'stripe_test_secret', '' ), sanitize_text_field( (string) ( $lp_settings['test_secret_key'] ?? '' ) ) ),
			'stripe_test_webhook_secret' => $this->prefer_current( $this->settings->get( 'stripe_test_webhook_secret', '' ), sanitize_text_field( (string) ( $lp_settings['test_signing_secret'] ?? '' ) ) ),
			'stripe_live_publishable'    => $this->prefer_current( $this->settings->get( 'stripe_live_publishable', '' ), sanitize_text_field( (string) ( $lp_settings['live_publishable_key'] ?? '' ) ) ),
			'stripe_live_secret'         => $this->prefer_current( $this->settings->get( 'stripe_live_secret', '' ), sanitize_text_field( (string) ( $lp_settings['live_secret_key'] ?? '' ) ) ),
			'stripe_live_webhook_secret' => $this->prefer_current( $this->settings->get( 'stripe_live_webhook_secret', '' ), sanitize_text_field( (string) ( $lp_settings['live_signing_secret'] ?? '' ) ) ),
			'stripe_tax_enabled'         => '' !== $this->settings->get( 'stripe_tax_enabled', '' ) ? (int) $this->settings->get( 'stripe_tax_enabled' ) : ( $this->truthy( $lp_settings['stripe_automatic_tax'] ?? 'no' ) ? 1 : 0 ),
			'stripe_customer_portal'     => '' !== $this->settings->get( 'stripe_customer_portal', '' ) ? (int) $this->settings->get( 'stripe_customer_portal' ) : ( $this->truthy( $lp_settings['stripe_customer_portal'] ?? 'no' ) ? 1 : 0 ),
			'bot_bypass_enabled'         => $this->truthy( $lp_settings['search_engine_bot_bypass'] ?? 'off' ) ? 1 : (int) $this->settings->get( 'bot_bypass_enabled', 1 ),
			'from_name'                  => $this->prefer_current( $this->settings->get( 'from_name', '' ), sanitize_text_field( (string) ( $lp_settings['from_name'] ?? '' ) ) ),
			'from_email'                 => $this->prefer_current( $this->settings->get( 'from_email', '' ), sanitize_email( (string) ( $lp_settings['from_email'] ?? '' ) ) ),
			'admin_notification_email'   => $this->prefer_current( $this->settings->get( 'admin_notification_email', '' ), sanitize_email( (string) ( $lp_settings['admin_new_subscriber_email_recipients'] ?? '' ) ) ),
		);

		$this->settings->update( $values );
	}

	/**
	 * Import subscription levels from Leaky Paywall.
	 *
	 * @param array<string,mixed>   $lp_settings      Leaky Paywall settings.
	 * @param bool                  $commit           Whether to write levels to the database.
	 * @param array<string|int,int> &$level_map       Reference map populated with old_id => new_id.
	 * @param array<string|int,int> $manual_level_map Admin-supplied LP-level-ID → PP-level-ID overrides.
	 * @return int Number of levels found (not necessarily committed).
	 */
	private function import_levels( array $lp_settings, bool $commit, array &$level_map, array $manual_level_map = array() ): int {
		$source_levels = isset( $lp_settings['levels'] ) && is_array( $lp_settings['levels'] ) ? $lp_settings['levels'] : array();
		$slug_counts   = $this->level_slug_counts( $source_levels );
		$count         = 0;

		foreach ( $source_levels as $old_id => $level ) {
			if ( ! is_array( $level ) || $this->level_deleted( $level ) ) {
				continue;
			}

			++$count;

			// Only map levels that have been explicitly matched — never auto-create.
			$mapped_id = $manual_level_map[ (string) $old_id ] ?? $manual_level_map[ (int) $old_id ] ?? 0;
			if ( $mapped_id > 0 ) {
				$level_map[ (string) $old_id ] = $mapped_id;
				$level_map[ (int) $old_id ]    = $mapped_id;
			}
		}

		return $count;
	}

	/**
	 * Build the level data array for a single imported Leaky Paywall level.
	 *
	 * @param string              $old_id      Original Leaky Paywall level ID.
	 * @param array<string,mixed> $level       Leaky Paywall level row.
	 * @param array<string,mixed> $lp_settings Full Leaky Paywall settings.
	 * @param array<string,int>   $slug_counts Slug frequency map for deduplication.
	 * @return array<string,mixed> Level data ready to pass to LevelRepository::save().
	 */
	private function map_level( string $old_id, array $level, array $lp_settings, array $slug_counts ): array {
		$name      = sanitize_text_field( (string) ( $level['label'] ?? 'Imported level ' . $old_id ) );
		$name      = '' !== $name ? $name : 'Imported level ' . $old_id;
		$base_slug = sanitize_title( $name );
		if ( '' === $base_slug ) {
			$base_slug = 'imported-level-' . $old_id;
		}
		$slug  = ( $slug_counts[ $base_slug ] ?? 0 ) > 1 ? sanitize_title( $base_slug . '-' . $old_id ) : $base_slug;
		$rules = $this->access_rules_from_level( $level, (array) ( $lp_settings['post_types'] ?? array( 'post' ) ) );

		return array(
			'name'           => $name,
			'slug'           => $slug,
			'description'    => wp_kses_post( (string) ( $level['description'] ?? '' ) ),
			'price'          => (float) ( $level['price'] ?? 0 ),
			'currency'       => $this->currency( $lp_settings ),
			'interval'       => $this->interval( (string) ( $level['interval'] ?? 'month' ) ),
			'interval_count' => max( 1, (int) ( $level['interval_count'] ?? 1 ) ),
			'trial_days'     => $this->trial_days( $level ),
			'trial_type'     => $this->trial_days( $level ) > 0 ? 'free' : 'none',
			'post_types'     => $this->post_types_from_rules( $rules, array( 'post' ) ),
			'taxonomies'     => array(),
			'access_rules'   => $rules,
			'recurring'      => $this->truthy( $level['recurring'] ?? 'off' ) ? 1 : 0,
			'position'       => is_numeric( $old_id ) ? (int) $old_id : 0,
			'status'         => 'active',
		);
	}

	/**
	 * Import subscriber meta for all users found with Leaky Paywall meta keys.
	 *
	 * @param array<string,mixed>       $lp_settings          Leaky Paywall settings.
	 * @param bool                      $commit               Whether to write meta to the database.
	 * @param array<string|int,int>     $level_map            Old-ID-to-new-ID level mapping.
	 * @param list<array<string,mixed>> &$details             Reference array populated with per-user dry-run rows.
	 * @param int                       $offset               Number of users to skip (for batching).
	 * @param int                       $limit                Max users to process (0 = all).
	 * @param bool                      $lookup_subscriptions Whether to call Stripe to resolve subscription IDs.
	 * @param int                       &$total_users         Total users found before pagination.
	 * @return int Number of users processed in this batch.
	 */
	private function import_users( array $lp_settings, bool $commit, array $level_map, array &$details, int $offset = 0, int $limit = 0, bool $lookup_subscriptions = false, int &$total_users = 0 ): int {
		$all_user_ids = $this->leaky_user_ids( $lp_settings );
		$total_users  = count( $all_user_ids );

		$user_ids = $offset > 0 || $limit > 0
			? array_slice( $all_user_ids, $offset, $limit > 0 ? $limit : null )
			: $all_user_ids;

		$mode      = $this->mode( $lp_settings );
		$site      = $this->site_suffix();
		$lp_levels = isset( $lp_settings['levels'] ) && is_array( $lp_settings['levels'] ) ? $lp_settings['levels'] : array();

		foreach ( $user_ids as $user_id ) {
			$user         = get_user_by( 'id', $user_id );
			$old_level_id = (string) $this->lp_user_meta( $user_id, 'level_id', $mode, $site );
			$new_level_id = $level_map[ $old_level_id ] ?? $level_map[ (int) $old_level_id ] ?? (int) $old_level_id;
			$raw_status   = (string) $this->lp_user_meta( $user_id, 'payment_status', $mode, $site );
			$status       = $this->normalize_subscriber_status( $raw_status );
			$expires      = $this->parse_expiration( $this->lp_user_meta( $user_id, 'expires', $mode, $site ) );
			$customer_id  = (string) $this->lp_user_meta( $user_id, 'subscriber_id', $mode, $site );
			$gateway      = $this->normalize_gateway( (string) $this->lp_user_meta( $user_id, 'payment_gateway', $mode, $site ), '' );
			if ( 'manual' === $gateway && str_starts_with( $customer_id, 'cus_' ) ) {
				$gateway = 'stripe';
			}
			$plan    = (string) $this->lp_user_meta( $user_id, 'plan', $mode, $site );
			$has_sub = str_starts_with( $plan, 'sub_' );

			$lp_level_name = isset( $lp_levels[ $old_level_id ]['label'] ) ? (string) $lp_levels[ $old_level_id ]['label'] : ( '' !== $old_level_id ? 'LP level ' . $old_level_id : '' );
			$pp_level      = $new_level_id > 0 ? $this->levels->find( $new_level_id ) : null;
			$pp_level_name = $pp_level ? $pp_level->name : ( $new_level_id > 0 ? 'PP level ' . $new_level_id : '— none —' );

			$lp_address   = $this->read_lp_shipping( $user_id );
			$has_shipping = ! empty( array_filter( $lp_address ) );
			$sub_note     = $has_sub ? $plan : ( ( '' !== $customer_id && $lookup_subscriptions ) ? 'would fetch from Stripe' : ( '' !== $customer_id ? 'cus ID only' : '—' ) );

			$details[] = array(
				'email'        => $user instanceof WP_User ? $user->user_email : '(user ' . $user_id . ')',
				'lp_level'     => $lp_level_name,
				'pp_level'     => $pp_level_name,
				'lp_status'    => $raw_status,
				'status'       => $status,
				'expires'      => $expires > 0 ? gmdate( 'Y-m-d', $expires ) : '—',
				'gateway'      => '' !== $gateway ? $gateway : '—',
				'customer_id'  => '' !== $customer_id ? $customer_id : '—',
				'subscription' => $sub_note,
				'shipping'     => $has_shipping ? 'yes' : '—',
			);

			if ( ! $commit ) {
				continue;
			}

			// Resolve subscription ID: prefer LP's plan meta, optionally fall back to Stripe lookup.
			if ( ! $has_sub && $lookup_subscriptions ) {
				$plan = '' !== $customer_id ? $this->fetch_subscription_from_stripe( $customer_id ) : '';
			} elseif ( ! $has_sub ) {
				$plan = '';
			}

			PaymentHistory::mark_outside_checkout( $user_id, 'leaky_paywall' );
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, (int) $new_level_id );
			update_user_meta( $user_id, Subscriber::META_STATUS, $status );
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires );
			update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
			update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, $gateway );
			if ( '' !== $plan ) {
				update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $plan );
			}

			// Map Leaky Paywall shipping data to PaywallProject shipping address meta.
			if ( $has_shipping ) {
				$shipping = $this->build_shipping( $user_id, $lp_address );
				if ( ! empty( array_filter( $shipping ) ) ) {
					update_user_meta( $user_id, '_ppaccess_shipping_address', $shipping );
				}
			}

			// Map LP phone meta (_phone) to PaywallProject phone meta.
			$lp_phone = sanitize_text_field( (string) get_user_meta( $user_id, '_phone', true ) );
			if ( '' !== $lp_phone ) {
				update_user_meta( $user_id, '_ppaccess_phone', $lp_phone );
			}
		}

		return count( $user_ids );
	}

	/**
	 * Import transactions from Leaky Paywall's lp_transaction custom posts.
	 *
	 * @param array<string,mixed>   $lp_settings Leaky Paywall settings.
	 * @param bool                  $commit      Whether to write transactions to the database.
	 * @param array<string|int,int> $level_map   Old-ID-to-new-ID level mapping.
	 * @param int                   $offset      First transaction of this batch.
	 * @param int                   $limit       Batch size; 0 means no limit.
	 * @param int                   $total       Set to the total number of transactions.
	 * @return int Number of transactions processed.
	 */
	private function import_transactions( array $lp_settings, bool $commit, array $level_map, int $offset = 0, int $limit = 0, int &$total = 0 ): int {
		if ( ! function_exists( 'get_posts' ) ) {
			return 0;
		}

		// Lightweight total — a COUNT, never loading post objects.
		$total = $this->count_lp_transactions();

		// Dry run only needs the total for the progress bar; loading every post
		// object just to count them is what exhausted memory on large sites.
		if ( ! $commit ) {
			return $offset >= $total ? 0 : max( 0, $total - $offset );
		}

		$posts     = get_posts(
			array(
				'post_type'      => 'lp_transaction',
				'post_status'    => 'any',
				'posts_per_page' => $limit > 0 ? $limit : -1,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'all',
				'no_found_rows'  => true,
			)
		);
		$posts     = is_array( $posts ) ? $posts : array();
		$processed = 0;

		foreach ( $posts as $post ) {
			++$processed;
			if ( ! $post instanceof WP_Post || $post->ID <= 0 ) {
				continue;
			}

			$post_id        = (int) $post->ID;
			$email          = sanitize_email( (string) get_post_meta( $post_id, '_email', true ) );
			$user           = '' !== $email ? get_user_by( 'email', $email ) : false;
			$old_level_id   = (string) get_post_meta( $post_id, '_level_id', true );
			$new_level_id   = $level_map[ $old_level_id ] ?? $level_map[ (int) $old_level_id ] ?? (int) $old_level_id;
			$gateway        = $this->normalize_gateway( (string) get_post_meta( $post_id, '_gateway', true ), 'manual' );
			$gateway_txn_id = sanitize_text_field( (string) get_post_meta( $post_id, '_gateway_txn_id', true ) );
			$gateway_txn_id = '' !== $gateway_txn_id ? $gateway_txn_id : 'lp_' . $post_id;

			if ( $this->transactions->find_by_gateway_txn( $gateway, $gateway_txn_id ) ) {
				continue;
			}

			$status = (string) get_post_meta( $post_id, '_transaction_status', true );
			if ( '' === $status ) {
				$status = (string) get_post_meta( $post_id, '_status', true );
			}

			$this->transactions->record(
				array(
					'user_id'        => $user instanceof WP_User ? (int) $user->ID : 0,
					'level_id'       => (int) $new_level_id,
					'gateway'        => $gateway,
					'gateway_txn_id' => $gateway_txn_id,
					'amount'         => (float) get_post_meta( $post_id, '_price', true ),
					'currency'       => $this->currency( array( 'leaky_paywall_currency' => ( '' !== (string) get_post_meta( $post_id, '_currency', true ) ? get_post_meta( $post_id, '_currency', true ) : $this->currency( $lp_settings ) ) ) ),
					'status'         => $this->normalize_transaction_status( $status ),
					'metadata'       => array(
						'leaky_paywall_transaction_id' => $post_id,
						'leaky_paywall_level_id'       => $old_level_id,
						'leaky_paywall_status'         => (string) get_post_meta( $post_id, '_status', true ),
						'leaky_paywall_gateway'        => (string) get_post_meta( $post_id, '_gateway', true ),
						'email'                        => $email,
						'subscriber_id'                => (string) get_post_meta( $post_id, '_subscriber_id', true ),
						'coupon_code'                  => (string) get_post_meta( $post_id, '_coupon_code', true ),
						'is_recurring'                 => (bool) get_post_meta( $post_id, '_is_recurring', true ),
					),
					'created_at'     => $this->post_date_gmt( $post ),
				)
			);
		}

		return $processed;
	}

	/**
	 * Count Leaky Paywall transaction posts without loading them.
	 *
	 * @return int
	 */
	private function count_lp_transactions(): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'lp_transaction' ) );
	}

	/**
	 * Migrate Leaky Paywall group accounts and their members.
	 *
	 * LP stores each group as an `lp_group_account` post (meta `_seats`); the owner
	 * carries user meta `_leaky_paywall_group_owner` = group post ID, and members
	 * `_leaky_paywall_group_member` = group post ID with a status of active/pending.
	 * We recreate the group via GroupService (idempotent) and re-attach members
	 * WITHOUT sending any email — active LP members become active, pending LP members
	 * stay pending (with an invite key so the owner can re-invite later).
	 *
	 * @param array<string,mixed> $lp_settings Leaky Paywall settings.
	 * @param bool                $commit      Whether to write changes.
	 * @param array               $level_map   LP-level-ID → PP-level-ID map.
	 * @return int Number of groups processed.
	 */
	private function import_groups( array $lp_settings, bool $commit, array $level_map ): int {
		if ( ! function_exists( 'get_posts' ) ) {
			return 0;
		}

		$group_posts = get_posts(
			array(
				'post_type'      => 'lp_group_account',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$group_posts = is_array( $group_posts ) ? $group_posts : array();

		if ( ! $commit ) {
			return count( $group_posts );
		}

		$mode      = $this->mode( $lp_settings );
		$site      = $this->site_suffix();
		$processed = 0;

		foreach ( $group_posts as $lp_group_id ) {
			$lp_group_id = (int) $lp_group_id;
			if ( $lp_group_id <= 0 ) {
				continue;
			}

			// Owner: the user whose _leaky_paywall_group_owner points at this group.
			$owner_ids = get_users(
				array(
					'meta_key'   => '_leaky_paywall_group_owner',
					'meta_value' => (string) $lp_group_id,
					'number'     => 1,
					'fields'     => 'ID',
				)
			);
			$owner_id  = ! empty( $owner_ids ) ? (int) $owner_ids[0] : 0;
			if ( $owner_id <= 0 ) {
				continue; // Orphaned group with no owner — skip.
			}

			$seats = max( 1, (int) get_post_meta( $lp_group_id, '_seats', true ) );

			// Resolve the owner's PP level for the group (the level that had group
			// accounts enabled). Fall back to the mapped LP level meta.
			$lp_owner_level = (string) $this->lp_user_meta( $owner_id, 'level_id', $mode, $site );
			$pp_level_id    = (int) ( $level_map[ $lp_owner_level ] ?? $level_map[ (int) $lp_owner_level ] ?? (int) $lp_owner_level );

			$owner_user = get_user_by( 'id', $owner_id );
			$group_name = $owner_user ? ( $owner_user->display_name ? $owner_user->display_name : $owner_user->user_email ) : ( 'Group ' . $lp_group_id );

			try {
				$group = $this->groups->create_group( $owner_id, (string) $group_name, $pp_level_id, $seats );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A single bad group must not abort the run.
				continue;
			}

			// Members: users whose _leaky_paywall_group_member points at this group.
			$member_ids = get_users(
				array(
					'meta_key'   => '_leaky_paywall_group_member',
					'meta_value' => (string) $lp_group_id,
					'number'     => -1,
					'fields'     => 'ID',
				)
			);
			foreach ( (array) $member_ids as $member_id ) {
				$member_id = (int) $member_id;
				if ( $member_id <= 0 || $member_id === $owner_id ) {
					continue;
				}
				// Skip members already attached to this group (idempotent re-runs).
				if ( (int) get_user_meta( $member_id, GroupAccount::USER_META_GROUP_ID, true ) === (int) $group->id ) {
					continue;
				}

				$lp_status = (string) get_user_meta( $member_id, '_leaky_paywall_group_member_status', true );
				$pp_status = 'pending' === $lp_status ? GroupAccount::MEMBER_STATUS_PENDING : GroupAccount::MEMBER_STATUS_ACTIVE;

				// Attach the member directly (no email, no seat-limit throw) so the
				// existing LP membership is preserved exactly. Pending members keep
				// pending status plus an invite key so the owner can re-invite later.
				update_user_meta( $member_id, GroupAccount::USER_META_GROUP_ID, (int) $group->id );
				update_user_meta( $member_id, GroupAccount::USER_META_ROLE, GroupAccount::ROLE_MEMBER );
				update_user_meta( $member_id, GroupAccount::USER_META_STATUS, $pp_status );
				update_user_meta( $member_id, GroupAccount::USER_META_ADDED, time() );
				if ( GroupAccount::MEMBER_STATUS_PENDING === $pp_status ) {
					update_user_meta( $member_id, GroupAccount::USER_META_INVITE_KEY, bin2hex( random_bytes( 16 ) ) );
				}
			}

			++$processed;
		}

		return $processed;
	}

	/**
	 * Get all WordPress user IDs that have Leaky Paywall subscriber meta.
	 *
	 * @param array<string,mixed> $lp_settings Leaky Paywall settings.
	 * @return int[] Array of user IDs.
	 */
	private function leaky_user_ids( array $lp_settings ): array {
		$mode = $this->mode( $lp_settings );
		$site = $this->site_suffix();
		$keys = $this->discovery_meta_keys( $mode, $site );

		// Cache the discovered ID list for the duration of a migration run, so the
		// full DISTINCT scan of usermeta doesn't run on every batch (hundreds of
		// times on a large site). Each batch slices this list by offset.
		$cache_key = 'ppaccess_lp_user_ids_' . md5( $mode . '|' . $site . '|' . implode( ',', $keys ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		if ( isset( $wpdb ) && method_exists( $wpdb, 'get_col' ) && ! empty( $keys ) ) {
			$table = $wpdb->usermeta ?? $wpdb->prefix . 'usermeta';
			$col   = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT user_id FROM %i WHERE meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')',
					array_merge( array( $table ), array_values( $keys ) )
				)
			);
			$ids   = array_values( array_unique( array_map( 'intval', (array) $col ) ) );
			set_transient( $cache_key, $ids, 30 * MINUTE_IN_SECONDS );
			return $ids;
		}

		if ( ! function_exists( 'get_users' ) ) {
			return array();
		}

		$meta_query = array( 'relation' => 'OR' );
		foreach ( $keys as $key ) {
			$meta_query[] = array(
				'key'     => $key,
				'compare' => 'EXISTS',
			);
		}

		$user_ids = get_users(
			array(
				'fields'     => 'ID',
				'number'     => -1,
				'meta_query' => $meta_query,
			)
		);

		$ids = array_values( array_unique( array_map( 'intval', is_array( $user_ids ) ? $user_ids : array() ) ) );
		set_transient( $cache_key, $ids, 30 * MINUTE_IN_SECONDS );
		return $ids;
	}

	/**
	 * Build the list of usermeta keys used to discover Leaky Paywall subscribers.
	 *
	 * @param string $mode Stripe mode ('live' or 'test').
	 * @param string $site Site suffix for multisite (e.g. '_2'), or empty string.
	 * @return string[] Meta key list.
	 */
	private function discovery_meta_keys( string $mode, string $site ): array {
		$keys = array();
		foreach ( array( $mode, 'live', 'test' ) as $candidate_mode ) {
			foreach ( array( 'level_id', 'payment_status', 'subscriber_id' ) as $field ) {
				$keys[] = $this->lp_meta_key( $candidate_mode, $field, $site );
				$keys[] = $this->lp_meta_key( $candidate_mode, $field, '' );
			}
		}
		foreach ( array( 'level_id', 'payment_status', 'subscriber_id', 'subscriber_level_id', 'subscriber_status' ) as $field ) {
			$keys[] = '_issuem_leaky_paywall_' . $field;
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Read a Leaky Paywall user-meta value, trying multiple key variants.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $field   Leaky Paywall field name.
	 * @param string $mode    Stripe mode ('live' or 'test').
	 * @param string $site    Site suffix for multisite.
	 * @return mixed Meta value, or empty string if not found.
	 */
	private function lp_user_meta( int $user_id, string $field, string $mode, string $site ): mixed {
		$legacy_field = match ( $field ) {
			'level_id' => 'subscriber_level_id',
			'payment_status' => 'subscriber_status',
			'expires' => 'subscriber_expires',
			'subscriber_id' => 'subscriber_id',
			default => $field,
		};

		$keys = array();
		foreach ( array( $mode, 'live', 'test' ) as $candidate_mode ) {
			$keys[] = $this->lp_meta_key( $candidate_mode, $field, $site );
			$keys[] = $this->lp_meta_key( $candidate_mode, $field, '' );
		}
		$keys[] = '_issuem_leaky_paywall_' . $legacy_field;
		$keys[] = '_issuem_leaky_paywall_' . $field;

		foreach ( array_values( array_unique( $keys ) ) as $key ) {
			$value = get_user_meta( $user_id, $key, true );
			if ( '' !== $value && array() !== $value && null !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Build a single Leaky Paywall usermeta key.
	 *
	 * @param string $mode  Stripe mode ('live' or 'test').
	 * @param string $field Field name.
	 * @param string $site  Site suffix.
	 * @return string Computed meta key.
	 */
	private function lp_meta_key( string $mode, string $field, string $site ): string {
		return '_issuem_leaky_paywall_' . $mode . '_' . $field . $site;
	}

	/**
	 * Normalize a Leaky Paywall subscriber status string to a PaywallProject status constant.
	 *
	 * @param string $status Raw Leaky Paywall status.
	 * @return string Normalized status constant.
	 */
	private function normalize_subscriber_status( string $status ): string {
		$status = sanitize_key( $status );

		return match ( $status ) {
			'active', 'trial', 'trialing' => Subscriber::STATUS_ACTIVE,
			'pending_cancel' => Subscriber::STATUS_PENDING_CANCEL,
			'past_due' => Subscriber::STATUS_PAST_DUE,
			'canceled', 'cancelled', 'inactive', 'deactivated' => Subscriber::STATUS_CANCELED,
			'expired' => Subscriber::STATUS_EXPIRED,
			'pending', 'pending_confirmation' => Subscriber::STATUS_PENDING,
			default => Subscriber::STATUS_ACTIVE,
		};
	}

	/**
	 * Normalize a Leaky Paywall transaction status string to a canonical PaywallProject status.
	 *
	 * @param string $status Raw transaction status string.
	 * @return string Normalized status ('succeeded', 'pending', 'failed', or original).
	 */
	private function normalize_transaction_status( string $status ): string {
		$status = sanitize_key( $status );

		return match ( $status ) {
			'complete', 'completed', 'active', 'paid', 'succeeded', 'success' => 'succeeded',
			'incomplete', 'pending', '' => 'pending',
			'failed', 'failure', 'canceled', 'cancelled' => 'failed',
			default => $status,
		};
	}

	/**
	 * Normalize a Leaky Paywall gateway identifier to a canonical PaywallProject gateway slug.
	 *
	 * @param string $gateway       Payment gateway string from Leaky Paywall.
	 * @param string $default_value Fallback gateway when the value is empty.
	 * @return string Normalized gateway slug.
	 */
	private function normalize_gateway( string $gateway, string $default_value ): string {
		$gateway = strtolower( trim( $gateway ) );
		$gateway = str_replace( array( ' ', '-' ), '_', $gateway );

		return match ( $gateway ) {
			'' => $default_value,
			'free_registration', 'free' => 'free_registration',
			'paypal_standard', 'paypal' => 'paypal_standard',
			default => sanitize_key( $gateway ),
		};
	}

	/**
	 * Parse a Leaky Paywall expiration value into a Unix timestamp.
	 *
	 * @param mixed $value Numeric timestamp or date string from Leaky Paywall.
	 * @return int Unix timestamp, or 0 if no expiry.
	 */
	private function parse_expiration( mixed $value ): int {
		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}

		$value = trim( (string) $value );
		if ( '' === $value || str_starts_with( $value, '0000-00-00' ) ) {
			return 0;
		}

		$ts = strtotime( $value );
		return $ts ? (int) $ts : 0;
	}

	/**
	 * Build PaywallProject access rule rows from a Leaky Paywall level's post_types config.
	 *
	 * @param array<string,mixed> $level               Leaky Paywall level row.
	 * @param string[]            $fallback_post_types Post types to use if the level has none.
	 * @return array<int,array<string,mixed>> Access rule rows.
	 */
	private function access_rules_from_level( array $level, array $fallback_post_types ): array {
		$rows = isset( $level['post_types'] ) && is_array( $level['post_types'] ) ? $level['post_types'] : array();
		if ( isset( $rows['post_type'] ) ) {
			$rows = array( $rows );
		}
		if ( empty( $rows ) ) {
			$rows = array_map(
				static fn( mixed $post_type ): array => array(
					'post_type'     => (string) $post_type,
					'taxonomy'      => 'all',
					'allowed_value' => '-1',
				),
				$fallback_post_types
			);
		}

		$rules = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$post_type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
			if ( '' === $post_type ) {
				continue;
			}
			$taxonomy = sanitize_key( (string) ( $row['taxonomy'] ?? '' ) );
			if ( 'all' === $taxonomy ) {
				$taxonomy = '';
			}
			$rules[] = array(
				'allowed'   => $this->allowed_value( $row, -1 ),
				'post_type' => $post_type,
				'taxonomy'  => $taxonomy,
				'term'      => max( 0, (int) ( $row['term'] ?? $row['term_id'] ?? 0 ) ),
			);
		}

		return $rules;
	}

	/**
	 * Build PaywallProject content restriction rules from the global Leaky Paywall settings.
	 *
	 * @param array<string,mixed> $lp_settings Leaky Paywall settings.
	 * @return array<int,array<string,mixed>> Content restriction rule rows.
	 */
	private function restriction_rules_from_settings( array $lp_settings ): array {
		$rows = $lp_settings['restrictions']['post_types'] ?? array();
		if ( isset( $rows['post_type'] ) ) {
			$rows = array( $rows );
		}
		$rows = is_array( $rows ) ? $rows : array();

		$rules = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$post_type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
			if ( '' === $post_type ) {
				continue;
			}
			$taxonomy = sanitize_key( (string) ( $row['taxonomy'] ?? '' ) );
			if ( 'all' === $taxonomy ) {
				$taxonomy = '';
			}
			$rules[] = array(
				'post_type' => $post_type,
				'taxonomy'  => $taxonomy,
				'term'      => max( 0, (int) ( $row['term'] ?? $row['term_id'] ?? 0 ) ),
				'allowed'   => max( 0, $this->allowed_value( $row, (int) ( $lp_settings['free_articles'] ?? 0 ) ) ),
			);
		}

		return $rules;
	}

	/**
	 * Extract the "allowed" count from a restriction rule row.
	 *
	 * @param array<string,mixed> $row           Rule row from Leaky Paywall.
	 * @param int                 $default_value Default allowed count.
	 * @return int Allowed count (-1 = unlimited).
	 */
	private function allowed_value( array $row, int $default_value ): int {
		$allowed = strtolower( (string) ( $row['allowed'] ?? '' ) );
		if ( 'unlimited' === $allowed ) {
			return -1;
		}

		if ( array_key_exists( 'allowed_value', $row ) && is_numeric( $row['allowed_value'] ) ) {
			return (int) $row['allowed_value'];
		}

		return $default_value;
	}

	/**
	 * Collect unique post-type slugs from restriction rules.
	 *
	 * @param array<int,array<string,mixed>> $rules    Content restriction rules.
	 * @param string[]                       $fallback Fallback list if no post types found.
	 * @return string[] Unique post-type slugs.
	 */
	private function post_types_from_rules( array $rules, array $fallback ): array {
		$post_types = array();
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && ! empty( $rule['post_type'] ) ) {
				$post_types[] = sanitize_key( (string) $rule['post_type'] );
			}
		}

		if ( empty( $post_types ) ) {
			$post_types = array_map( 'sanitize_key', array_map( 'strval', $fallback ) );
		}

		return array_values( array_unique( array_filter( $post_types ) ) );
	}

	/**
	 * Determine the meter count (free articles) from settings and rules.
	 *
	 * @param array<string,mixed>            $lp_settings Leaky Paywall settings.
	 * @param array<int,array<string,mixed>> $rules       Content restriction rules.
	 * @return int Meter count.
	 */
	private function meter_count( array $lp_settings, array $rules ): int {
		if ( $this->truthy( $lp_settings['enable_combined_restrictions'] ?? 'off' ) && is_numeric( $lp_settings['combined_restrictions_total_allowed'] ?? null ) ) {
			return max( 0, (int) $lp_settings['combined_restrictions_total_allowed'] );
		}

		if ( ! empty( $rules ) ) {
			return max( 0, (int) ( $rules[0]['allowed'] ?? 0 ) );
		}

		return max( 0, (int) ( $lp_settings['free_articles'] ?? $this->settings->get( 'meter_count', 1 ) ) );
	}

	/**
	 * Sanitize and deduplicate a list of WP role slugs, ensuring 'administrator' is always included.
	 *
	 * @param string[] $roles Raw list of role slugs.
	 * @return string[] Sanitized, deduplicated role list.
	 */
	private function role_list( array $roles ): array {
		$out = array();
		foreach ( $roles as $role ) {
			$role = sanitize_key( (string) $role );
			if ( '' !== $role ) {
				$out[] = $role;
			}
		}
		if ( ! in_array( 'administrator', $out, true ) ) {
			$out[] = 'administrator';
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Count how many Leaky Paywall levels share the same sanitized slug.
	 *
	 * @param array<string|int,mixed> $levels Leaky Paywall levels array.
	 * @return array<string,int> Map of slug to occurrence count.
	 */
	private function level_slug_counts( array $levels ): array {
		$counts = array();
		foreach ( $levels as $level ) {
			if ( ! is_array( $level ) || $this->level_deleted( $level ) ) {
				continue;
			}
			$slug = sanitize_title( (string) ( $level['label'] ?? '' ) );
			if ( '' === $slug ) {
				continue;
			}
			$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Check whether a Leaky Paywall level has been marked as deleted.
	 *
	 * @param array<string,mixed> $level Leaky Paywall level row.
	 * @return bool True if deleted.
	 */
	private function level_deleted( array $level ): bool {
		$deleted = $level['deleted'] ?? 0;
		return in_array( (string) $deleted, array( '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * Get the number of free trial days for a Leaky Paywall level.
	 *
	 * @param array<string,mixed> $level Leaky Paywall level row.
	 * @return int Number of trial days, or 0 if no trial.
	 */
	private function trial_days( array $level ): int {
		if ( ! $this->truthy( $level['enable_trial'] ?? 'off' ) ) {
			return 0;
		}
		if ( 'free' !== sanitize_key( (string) ( $level['trial_choice'] ?? 'free' ) ) ) {
			return 0;
		}

		return max( 0, (int) ( $level['trial_period_days'] ?? 0 ) );
	}

	/**
	 * Extract and sanitize the currency code from settings.
	 *
	 * @param array<string,mixed> $settings Settings array containing 'leaky_paywall_currency'.
	 * @return string Uppercase ISO currency code (defaults to 'USD').
	 */
	private function currency( array $settings ): string {
		$currency = strtoupper( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) ( $settings['leaky_paywall_currency'] ?? 'USD' ) ) ) ?? '' );
		return '' !== $currency ? $currency : 'USD';
	}

	/**
	 * Determine Stripe mode ('live' or 'test') from Leaky Paywall settings.
	 *
	 * @param array<string,mixed> $settings Leaky Paywall settings.
	 * @return string 'live' or 'test'.
	 */
	private function mode( array $settings ): string {
		return 'off' === (string) ( $settings['test_mode'] ?? 'off' ) ? 'live' : 'test';
	}

	/**
	 * Normalize a Leaky Paywall billing interval string to a singular unit.
	 *
	 * @param string $interval Raw interval string (e.g. 'months', 'days').
	 * @return string Singular interval unit ('day', 'week', 'month', or 'year').
	 */
	private function interval( string $interval ): string {
		$interval = sanitize_key( $interval );
		return match ( $interval ) {
			'days' => 'day',
			'weeks' => 'week',
			'months' => 'month',
			'years' => 'year',
			'day', 'week', 'month', 'year' => $interval,
			default => 'month',
		};
	}

	/**
	 * Convert a billing interval to the plural period unit used in PaywallProject settings.
	 *
	 * @param string $interval Raw interval string.
	 * @return string Plural unit string ('days', 'weeks', 'months').
	 */
	private function period_unit( string $interval ): string {
		return match ( $this->interval( $interval ) ) {
			'day' => 'days',
			'week' => 'weeks',
			'month' => 'months',
			'year' => 'months',
			default => 'days',
		};
	}

	/**
	 * Get the multisite blog ID suffix used in Leaky Paywall usermeta keys.
	 *
	 * @return string Site suffix (e.g. '_2') or empty string on single site / main site.
	 */
	private function site_suffix(): string {
		if ( function_exists( 'is_multisite' ) && function_exists( 'is_main_site' ) && function_exists( 'get_current_blog_id' ) && is_multisite() && ! is_main_site() ) {
			return '_' . (int) get_current_blog_id();
		}

		return '';
	}

	/**
	 * Get a reliable GMT post date, falling back to local date or current time.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return string GMT datetime string in MySQL format.
	 */
	private function post_date_gmt( WP_Post $post ): string {
		$date = (string) ( $post->post_date_gmt ?? '' );
		if ( '' === $date || str_starts_with( $date, '0000-00-00' ) ) {
			$date = (string) ( $post->post_date ?? current_time( 'mysql', true ) );
		}

		return $date;
	}

	/**
	 * Keep a setting the site already has; otherwise use the imported value.
	 *
	 * @param mixed $current  Current PaywallProject setting.
	 * @param mixed $imported Value imported from Leaky Paywall.
	 * @return mixed The current value when it is non-empty, otherwise the imported one.
	 */
	private function prefer_current( mixed $current, mixed $imported ): mixed {
		return $current ? $current : $imported;
	}

	/**
	 * Check whether a Leaky Paywall setting value represents a truthy/enabled state.
	 *
	 * @param mixed $value Setting value to check.
	 * @return bool True if the value is '1', 'on', 'yes', or 'true' (case-insensitive).
	 */
	private function truthy( mixed $value ): bool {
		return in_array( strtolower( (string) $value ), array( '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * Read shipping data from Leaky Paywall user meta, checking both the
	 * _lp_billing_address array (core LP) and the flat meta keys used by
	 * the LP Basic Shipping addon (_address, _city, _state, _zip, _country).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,string> Normalised address fields (may be all-empty).
	 */
	private function read_lp_shipping( int $user_id ): array {
		// LP Basic Shipping addon stores fields as individual meta keys.
		$flat_line1   = (string) get_user_meta( $user_id, '_address', true );
		$flat_line2   = (string) get_user_meta( $user_id, '_address2', true );
		$flat_city    = (string) get_user_meta( $user_id, '_city', true );
		$flat_state   = (string) get_user_meta( $user_id, '_state', true );
		$flat_zip     = (string) get_user_meta( $user_id, '_zip', true );
		$flat_country = (string) get_user_meta( $user_id, '_country', true );

		if ( '' !== $flat_line1 || '' !== $flat_city || '' !== $flat_zip ) {
			$wp_user = get_user_by( 'id', $user_id );
			$name    = $wp_user instanceof WP_User
				? trim( $wp_user->first_name . ' ' . $wp_user->last_name )
				: '';

			return array(
				'name'        => $name,
				'line1'       => $flat_line1,
				'line2'       => $flat_line2,
				'city'        => $flat_city,
				'state'       => $flat_state,
				'postal_code' => $flat_zip,
				'country'     => $flat_country,
			);
		}

		// Fallback: core LP stores billing address as an array.
		$lp_address = get_user_meta( $user_id, '_lp_billing_address', true );
		if ( is_array( $lp_address ) ) {
			return array(
				'name'        => (string) ( $lp_address['name'] ?? '' ),
				'line1'       => (string) ( $lp_address['line1'] ?? '' ),
				'line2'       => (string) ( $lp_address['line2'] ?? '' ),
				'city'        => (string) ( $lp_address['city'] ?? '' ),
				'state'       => (string) ( $lp_address['state'] ?? '' ),
				'postal_code' => (string) ( $lp_address['postal_code'] ?? '' ),
				'country'     => (string) ( $lp_address['country'] ?? '' ),
			);
		}

		return array(
			'name'        => '',
			'line1'       => '',
			'line2'       => '',
			'city'        => '',
			'state'       => '',
			'postal_code' => '',
			'country'     => '',
		);
	}

	/**
	 * Sanitize and return a shipping address array ready to write to user meta.
	 *
	 * @param int                  $user_id    WordPress user ID (unused, kept for symmetry).
	 * @param array<string,string> $lp_address Raw address fields from read_lp_shipping().
	 * @return array<string,string> Sanitized address.
	 */
	private function build_shipping( int $user_id, array $lp_address ): array {
		return array(
			'name'        => sanitize_text_field( $lp_address['name'] ?? '' ),
			'line1'       => sanitize_text_field( $lp_address['line1'] ?? '' ),
			'line2'       => sanitize_text_field( $lp_address['line2'] ?? '' ),
			'city'        => sanitize_text_field( $lp_address['city'] ?? '' ),
			'state'       => sanitize_text_field( $lp_address['state'] ?? '' ),
			'postal_code' => sanitize_text_field( $lp_address['postal_code'] ?? '' ),
			'country'     => strtoupper( sanitize_text_field( $lp_address['country'] ?? '' ) ),
		);
	}

	/**
	 * Fetch the most recent Stripe subscription ID for a customer ID.
	 *
	 * @param string $customer_id Stripe customer ID.
	 * @return string Subscription ID, or empty string if not found or Stripe not configured.
	 */
	private function fetch_subscription_from_stripe( string $customer_id ): string {
		if ( '' === $customer_id ) {
			return '';
		}
		$stripe = new StripeGateway( $this->settings );
		if ( ! $stripe->is_configured() ) {
			return '';
		}
		$response = $stripe->request(
			'GET',
			'subscriptions',
			array(
				'customer' => $customer_id,
				'limit'    => 1,
				'status'   => 'all',
			)
		);
		return ! empty( $response['data'][0]['id'] ) ? (string) $response['data'][0]['id'] : '';
	}
}
