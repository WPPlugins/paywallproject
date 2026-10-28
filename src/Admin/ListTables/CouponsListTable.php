<?php
/**
 * Coupons list table.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\ListTables;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

defined( 'ABSPATH' ) || exit;

use PaywallProjectAccess\Subscriptions\CouponDuration;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for displaying coupons.
 *
 * @package PaywallProjectAccess
 */
final class CouponsListTable extends \WP_List_Table {

	/**
	 * Currency formatter instance.
	 *
	 * @var CurrencyFormatter
	 */
	private CurrencyFormatter $currency_formatter;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'coupon',
				'plural'   => 'coupons',
				'ajax'     => false,
			)
		);
		$this->currency_formatter = new CurrencyFormatter( new Settings() );
	}

	/**
	 * Returns the list of columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'code'           => __( 'Code', 'paywallproject' ),
			'type'           => __( 'Type', 'paywallproject' ),
			'value'          => __( 'Value', 'paywallproject' ),
			'duration'       => __( 'Duration', 'paywallproject' ),
			'redemptions'    => __( 'Redeemed', 'paywallproject' ),
			'expires_at'     => __( 'Expires', 'paywallproject' ),
			'status'         => __( 'Status', 'paywallproject' ),
			'subscribe_link' => __( 'Subscribe link', 'paywallproject' ),
			'actions'        => __( 'Actions', 'paywallproject' ),
		);
	}

	/**
	 * Prepares items for display.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$rows                  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY id DESC', $wpdb->prefix . 'ppaccess_coupons', 'deleted' ), ARRAY_A );
		$this->items           = $rows;
		$this->set_pagination_args(
			array(
				'total_items' => count( $rows ),
				'per_page'    => 50,
				'total_pages' => 1,
			)
		);
	}

	/**
	 * Default column renderer.
	 *
	 * @param array<string,mixed> $item        Row data.
	 * @param string              $column_name Column key.
	 * @return mixed
	 */
	public function column_default( $item, $column_name ) {
		return $item[ $column_name ] ?? '';
	}

	/**
	 * Renders the value column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_value( $item ): string {
		if ( 'percent' === $item['type'] ) {
			return esc_html( $item['value'] . '%' );
		}
		$currency = (string) ( $item['currency'] ?? 'USD' );

		return esc_html( $this->currency_formatter->format( (float) $item['value'], $currency ) . ' ' . $currency );
	}

	/**
	 * Renders the duration column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_duration( $item ): string {
		return esc_html( CouponDuration::label( $item ) );
	}

	/**
	 * Renders the redemptions column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_redemptions( $item ): string {
		$max = $item['max_redemptions'] ? '/' . (int) $item['max_redemptions'] : '';
		return esc_html( $item['redemptions'] . $max );
	}

	/**
	 * Renders the subscribe link column with a pre-applied coupon URL.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_subscribe_link( $item ): string {
		global $wpdb;
		$settings     = new Settings();
		$subscribe_id = (int) $settings->get( 'page_for_subscribe', 0 );
		$base_url     = $subscribe_id ? (string) get_permalink( $subscribe_id ) : home_url( '/' );

		// Resolve the level slug: if the coupon is tied to exactly one level, use it.
		$level_slug = '';
		$level_ids  = ! empty( $item['level_ids'] ) ? json_decode( (string) $item['level_ids'], true ) : array();
		if ( is_array( $level_ids ) && 1 === count( $level_ids ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT slug FROM %i WHERE id = %d', $wpdb->prefix . 'ppaccess_levels', (int) $level_ids[0] ), ARRAY_A );
			if ( $row ) {
				$level_slug = (string) $row['slug'];
			}
		}

		if ( '' === $level_slug ) {
			return '<span class="description">' . esc_html__( 'Applies to multiple levels', 'paywallproject' ) . '</span>';
		}

		$url = add_query_arg(
			array(
				'ppaccess_level'  => $level_slug,
				'ppaccess_coupon' => (string) $item['code'],
			),
			$base_url
		);

		return sprintf(
			'<div class="ppaccess-direct-link-cell"><textarea readonly rows="3" class="large-text code" onfocus="this.select()" data-ppaccess-direct-link>%1$s</textarea><button type="button" class="button button-small ppaccess-copy-link" data-ppaccess-copy-link data-copy-label="%2$s" data-copied-label="%3$s" aria-label="%4$s">%2$s</button></div>',
			esc_textarea( $url ),
			esc_attr__( 'Copy link', 'paywallproject' ),
			esc_attr__( 'Copied', 'paywallproject' ),
			esc_attr__( 'Copy subscribe link', 'paywallproject' )
		);
	}

	/**
	 * Renders the actions column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_actions( $item ): string {
		$edit_url = add_query_arg(
			array(
				'page'   => 'ppaccess-coupons',
				'action' => 'edit',
				'id'     => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);
		$delete   = sprintf(
			'<form method="post" action="%1$s" style="display:inline">%2$s<input type="hidden" name="action" value="ppaccess_delete_coupon"><input type="hidden" name="id" value="%3$d"><button class="button button-small button-link-delete" type="submit" onclick="return confirm(\'%4$s\')">%5$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'ppaccess_delete_coupon', '_wpnonce', true, false ),
			(int) $item['id'],
			esc_attr__( 'Delete this coupon?', 'paywallproject' ),
			esc_html__( 'Delete', 'paywallproject' )
		);
		return sprintf( '<a class="button button-small" href="%1$s">%2$s</a> %3$s', esc_url( $edit_url ), esc_html__( 'Edit', 'paywallproject' ), $delete );
	}
}
