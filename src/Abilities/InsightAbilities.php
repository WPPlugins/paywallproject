<?php
/**
 * Insight abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Insights\SubscriberActivity;
use PaywallProjectAccess\Support\Capabilities;
use WP_Error;

/**
 * Read abilities behind the Dashboard and the Analytics exports.
 *
 * @package PaywallProjectAccess
 */
final class InsightAbilities {

	private const DASHBOARD_DAYS = 30;

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$integer = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$paged   = array(
			'type'                 => 'object',
			'properties'           => self::date_range_schema() + array(
				'page'     => $integer,
				'per_page' => $integer + array( 'maximum' => 100 ),
			),
			'additionalProperties' => false,
		);
		$page    = array(
			'type'       => 'object',
			'properties' => array(
				'from'     => array( 'type' => 'string' ),
				'to'       => array( 'type' => 'string' ),
				'items'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'page'     => $integer,
				'per_page' => $integer,
				'has_more' => array( 'type' => 'boolean' ),
			),
		);
		return array(
			new AbilityDefinition(
				name: 'dashboard-stats',
				label: __( 'Dashboard stats', 'paywallproject' ),
				description: __( 'Read the numbers on the Dashboard for the last 30 days: revenue, new paid, converted, and free signups, past-due payments, quiet subscribers, active subscribers by level, and gifted articles. Revenue is in major units of the site currency.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'days'              => $integer,
						'revenue_total'     => array( 'type' => 'number' ),
						'signups'           => array( 'type' => 'object' ),
						'past_due'          => array( 'type' => 'object' ),
						'quiet_subscribers' => array( 'type' => array( 'integer', 'null' ) ),
						'active_by_level'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'article_gifts'     => array( 'type' => 'object' ),
					),
				),
				execute: static function () use ( $container ): array {
					$stats   = $container->get( DashboardStats::class );
					$days    = self::DASHBOARD_DAYS;
					$revenue = 0.0;
					foreach ( $stats->dashboard_revenue_series( $days ) as $row ) {
						$revenue += (float) ( $row['total'] ?? 0 );
					}
					$signups = array(
						'paid'      => 0,
						'converted' => 0,
						'free'      => 0,
					);
					foreach ( $stats->signup_series( $days ) as $row ) {
						$signups['paid']      += (int) ( $row['paid'] ?? 0 );
						$signups['converted'] += (int) ( $row['conversions'] ?? 0 );
						$signups['free']      += (int) ( $row['free'] ?? 0 );
					}
					$gifts = $stats->article_gifts_recent( $days );
					return array(
						'days'              => $days,
						'revenue_total'     => round( $revenue, 2 ),
						'signups'           => $signups,
						'past_due'          => $stats->missed_payments_summary(),
						'quiet_subscribers' => SubscriberActivity::days_tracked() >= $days ? $stats->quiet_subscribers_count( $days ) : null,
						'active_by_level'   => array_map(
							static fn( array $row ): array => array(
								'id'     => (int) $row['id'],
								'name'   => (string) $row['name'],
								'active' => (int) $row['active'],
							),
							$stats->active_subscriptions_by_level( 10 )
						),
						'article_gifts'     => array(
							'sent'   => (int) $gifts['sent'],
							'opened' => (int) $gifts['opened'],
						),
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'reader-activity',
				label: __( 'Reader activity', 'paywallproject' ),
				description: __( 'List recorded article views by logged-in readers in a date range, newest first, in pages of at most 100. This is the Reader activity export as JSON. Dates are Y-m-d in UTC and default to the last 30 days. Staff accounts are excluded.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: $paged,
				output_schema: $page,
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$range = self::date_range( $input );
					if ( $range instanceof WP_Error ) {
						return $range;
					}
					list( $from, $to )        = $range;
					list( $page, $per_page ) = self::paging( $input );
					$rows                    = $container->get( ReadingHistoryRepository::class )->activity_page( $from, $to, $per_page + 1, ( $page - 1 ) * $per_page, SubscriberAbilities::staff_ids() );
					$has_more                = count( $rows ) > $per_page;
					$rows                    = array_slice( $rows, 0, $per_page );
					_prime_post_caches( array_unique( array_map( 'intval', array_column( $rows, 'post_id' ) ) ), false, false );
					return array(
						'from'     => $from,
						'to'       => $to,
						'items'    => array_map(
							static fn( array $row ): array => array(
								'user_id'    => (int) $row['user_id'],
								'email'      => (string) $row['user_email'],
								'post_id'    => (int) $row['post_id'],
								'post_title' => (string) get_the_title( (int) $row['post_id'] ),
								'viewed_at'  => (string) $row['viewed_at'],
							),
							$rows
						),
						'page'     => $page,
						'per_page' => $per_page,
						'has_more' => $has_more,
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'warm-leads',
				label: __( 'Warm leads', 'paywallproject' ),
				description: __( 'List registered readers with no paid transaction who hit the paywall in a date range, strongest first, in pages of at most 100. Score weighs recent paywall hits more. This is the Warm leads export as JSON. Dates are Y-m-d in UTC and default to the last 30 days. Staff accounts are excluded.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: $paged,
				output_schema: $page,
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$range = self::date_range( $input );
					if ( $range instanceof WP_Error ) {
						return $range;
					}
					list( $from, $to )        = $range;
					list( $page, $per_page ) = self::paging( $input );
					$rows                    = $container->get( DashboardStats::class )->warm_leads( $from, $to, $per_page + 1, ( $page - 1 ) * $per_page, SubscriberAbilities::staff_ids() );
					return array(
						'from'     => $from,
						'to'       => $to,
						'items'    => array_map(
							static fn( array $row ): array => array(
								'user_id'      => (int) $row['user_id'],
								'email'        => (string) $row['user_email'],
								'paywall_hits' => (int) $row['hits'],
								'active_days'  => (int) $row['active_days'],
								'last_seen'    => (string) $row['last_seen'],
								'score'        => (float) $row['score'],
								'registered'   => (string) $row['user_registered'],
							),
							array_slice( $rows, 0, $per_page )
						),
						'page'     => $page,
						'per_page' => $per_page,
						'has_more' => count( $rows ) > $per_page,
					);
				},
				read_only: true,
				idempotent: true
			),
		);
	}

	/**
	 * Input schema for an optional `from`/`to` date range.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function date_range_schema(): array {
		$date = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		);
		return array(
			'from' => $date,
			'to'   => $date,
		);
	}

	/**
	 * The validated `from`/`to` range, defaulting to the last 30 days.
	 *
	 * @param array<string,mixed> $input Ability input.
	 * @return array{0:string,1:string}|WP_Error
	 */
	public static function date_range( array $input ): array|WP_Error {
		$from = (string) ( $input['from'] ?? gmdate( 'Y-m-d', time() - self::DASHBOARD_DAYS * DAY_IN_SECONDS ) );
		$to   = (string) ( $input['to'] ?? gmdate( 'Y-m-d' ) );
		foreach ( array( $from, $to ) as $date ) {
			$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
				return new WP_Error( 'invalid_date', __( 'Dates must be real calendar dates in Y-m-d form.', 'paywallproject' ) );
			}
		}
		if ( $from > $to ) {
			return new WP_Error( 'invalid_date_range', __( 'The from date must not be after the to date.', 'paywallproject' ) );
		}
		return array( $from, $to );
	}

	/**
	 * Page number and page size from the input.
	 *
	 * @param array<string,mixed> $input Ability input.
	 * @return array{0:int,1:int}
	 */
	public static function paging( array $input ): array {
		return array( max( 1, (int) ( $input['page'] ?? 1 ) ), min( 100, max( 1, (int) ( $input['per_page'] ?? 25 ) ) ) );
	}

	/**
	 * Input schema for `page` and `per_page`.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function paging_schema(): array {
		$integer = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		return array(
			'page'     => $integer,
			'per_page' => $integer + array( 'maximum' => 100 ),
		);
	}

	/**
	 * Output schema for one page of rows.
	 *
	 * @return array<string,mixed>
	 */
	public static function page_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'items'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			),
		);
	}

	/**
	 * One page of an in-memory list.
	 *
	 * @param array               $items Every row, in order.
	 * @param array<string,mixed> $input Ability input.
	 * @return array{items:array,page:int,per_page:int,has_more:bool}
	 */
	public static function page_of( array $items, array $input ): array {
		list( $page, $per_page ) = self::paging( $input );
		return array(
			'items'    => array_slice( array_values( $items ), ( $page - 1 ) * $per_page, $per_page ),
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => count( $items ) > $page * $per_page,
		);
	}
}
