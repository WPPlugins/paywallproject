<?php
/**
 * Transactions list table.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\ListTables;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

defined( 'ABSPATH' ) || exit;

use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for displaying transactions.
 *
 * @package PaywallProjectAccess
 */
final class TransactionsListTable extends \WP_List_Table {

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
				'singular' => 'transaction',
				'plural'   => 'transactions',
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
			'cb'      => '<input type="checkbox" />',
			'user'    => __( 'User', 'paywallproject' ),
			'level'   => __( 'Level', 'paywallproject' ),
			'amount'  => __( 'Amount', 'paywallproject' ),
			'status'  => __( 'Status', 'paywallproject' ),
			'type'    => __( 'Type', 'paywallproject' ),
			'gateway' => __( 'Gateway', 'paywallproject' ),
			'ref'     => __( 'Ref', 'paywallproject' ),
			'created' => __( 'Date', 'paywallproject' ),
		);
	}

	/**
	 * Returns the sortable columns.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'created' => array( 'created_at', true ),
			'amount'  => array( 'amount', false ),
			'status'  => array( 'status', false ),
			'gateway' => array( 'gateway', false ),
		);
	}

	/**
	 * Returns the bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'delete' => __( 'Delete', 'paywallproject' ),
		);
	}

	/**
	 * Renders the checkbox column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="transaction_ids[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Processes bulk actions.
	 *
	 * @return void
	 */
	private function process_bulk_action(): void {
		if ( 'delete' !== $this->current_action() ) {
			return;
		}
		if ( ! current_user_can( \PaywallProjectAccess\Support\Capabilities::MANAGE ) ) {
			return;
		}
		check_admin_referer( 'bulk-' . $this->_args['plural'] );

		$ids = isset( $_REQUEST['transaction_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['transaction_ids'] ) ) : array();
		$ids = array_filter( $ids );
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $wpdb->prefix . 'ppaccess_transactions' ), $ids )
			)
		);
	}

	/**
	 * Prepares items for display.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->process_bulk_action();
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		global $wpdb;
		$per_page = 25;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters, sorting and paging; no state change.
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
		$offset  = ( $paged - 1 ) * $per_page;
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'created_at';
		$order   = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( (string) $_GET['order'] ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable

		$allowed_orderby = array( 'created_at', 'amount', 'status', 'gateway' );
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			$orderby = 'created_at';
		}

		// Every filter is always bound; an empty value matches all rows. That
		// keeps the SQL a fixed string with request values only in placeholders.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters, sorting and paging; no state change.
		$status  = ! empty( $_GET['ppaccess_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_status'] ) ) : '';
		$gateway = ! empty( $_GET['ppaccess_gateway'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_gateway'] ) ) : '';
		$gifts   = ! empty( $_GET['ppaccess_kind'] ) && 'gift' === sanitize_key( wp_unslash( (string) $_GET['ppaccess_kind'] ) ) ? 1 : 0;
		$level   = ! empty( $_GET['ppaccess_level'] ) ? absint( wp_unslash( (string) $_GET['ppaccess_level'] ) ) : 0;
		$from    = ! empty( $_GET['ppaccess_from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_from'] ) ) . ' 00:00:00' : '';
		$to      = ! empty( $_GET['ppaccess_to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_to'] ) ) . ' 23:59:59' : '';
		// phpcs:enable
		$like = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		// "paid" and "free" are virtual filters over succeeded transactions,
		// split on amount so free claims can be excluded from real payments.
		$filter_args = array(
			$wpdb->prefix . 'ppaccess_transactions',
			$status,
			$status,
			$status,
			$status,
			$status,
			$gateway,
			$gateway,
			$gifts,
			'%gift_subscription%',
			$level,
			$level,
			$from,
			$from,
			$to,
			$to,
			$like,
			$like,
			$like,
			$wpdb->users,
			$like,
			$like,
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table; replacements are passed as one array.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %s = '' OR ( %s = 'paid' AND status = 'succeeded' AND amount > 0 ) OR ( %s = 'free' AND status = 'succeeded' AND amount <= 0 ) OR ( %s NOT IN ( 'paid', 'free' ) AND status = %s ) )
				AND ( %s = '' OR gateway = %s )
				AND ( %d = 0 OR metadata LIKE %s )
				AND ( %d = 0 OR level_id = %d )
				AND ( %s = '' OR created_at >= %s )
				AND ( %s = '' OR created_at <= %s )
				AND ( %s = '' OR gateway_txn_id LIKE %s OR gateway_session_id LIKE %s OR user_id IN ( SELECT ID FROM %i WHERE user_login LIKE %s OR user_email LIKE %s ) )",
				$filter_args
			)
		);

		$page_args = array_merge( $filter_args, array( $orderby, $per_page, $offset ) );
		if ( 'ASC' === $order ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE ( %s = '' OR ( %s = 'paid' AND status = 'succeeded' AND amount > 0 ) OR ( %s = 'free' AND status = 'succeeded' AND amount <= 0 ) OR ( %s NOT IN ( 'paid', 'free' ) AND status = %s ) )
					AND ( %s = '' OR gateway = %s )
					AND ( %d = 0 OR metadata LIKE %s )
					AND ( %d = 0 OR level_id = %d )
					AND ( %s = '' OR created_at >= %s )
					AND ( %s = '' OR created_at <= %s )
					AND ( %s = '' OR gateway_txn_id LIKE %s OR gateway_session_id LIKE %s OR user_id IN ( SELECT ID FROM %i WHERE user_login LIKE %s OR user_email LIKE %s ) )
					ORDER BY %i ASC LIMIT %d OFFSET %d",
					$page_args
				),
				ARRAY_A
			);
		} else {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE ( %s = '' OR ( %s = 'paid' AND status = 'succeeded' AND amount > 0 ) OR ( %s = 'free' AND status = 'succeeded' AND amount <= 0 ) OR ( %s NOT IN ( 'paid', 'free' ) AND status = %s ) )
					AND ( %s = '' OR gateway = %s )
					AND ( %d = 0 OR metadata LIKE %s )
					AND ( %d = 0 OR level_id = %d )
					AND ( %s = '' OR created_at >= %s )
					AND ( %s = '' OR created_at <= %s )
					AND ( %s = '' OR gateway_txn_id LIKE %s OR gateway_session_id LIKE %s OR user_id IN ( SELECT ID FROM %i WHERE user_login LIKE %s OR user_email LIKE %s ) )
					ORDER BY %i DESC LIMIT %d OFFSET %d",
					$page_args
				),
				ARRAY_A
			);
		}
		// phpcs:enable

		$this->items = $rows;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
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
	 * Renders the created column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_created( $item ): string {
		$ts = strtotime( (string) $item['created_at'] );
		return $ts ? esc_html( wp_date( 'Y-m-d H:i', $ts ) ) : esc_html( (string) $item['created_at'] );
	}

	/**
	 * Renders the user column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_user( $item ): string {
		$user     = get_user_by( 'id', (int) $item['user_id'] );
		$view_url = add_query_arg(
			array(
				'page' => 'ppaccess-transaction-detail',
				'id'   => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);

		// User is the primary column, so the email links to the transaction
		// detail and carries the row actions (e.g. View).
		$label = $user
			? sprintf( '<a href="%s">%s</a>', esc_url( $view_url ), esc_html( $user->user_email ) )
			: '—';

		$actions = array(
			'view' => sprintf( '<a href="%s">%s</a>', esc_url( $view_url ), esc_html__( 'View', 'paywallproject' ) ),
		);

		return $label . $this->row_actions( $actions );
	}

	/**
	 * Renders the level column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_level( $item ): string {
		global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table lookup for list-table display.
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', $wpdb->prefix . 'ppaccess_levels', (int) $item['level_id'] ) );
		return esc_html( (string) ( $name ? $name : '—' ) );
	}

	/**
	 * Renders the amount column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_amount( $item ): string {
		$currency = (string) $item['currency'];

		return esc_html( $this->currency_formatter->format( (float) $item['amount'], $currency ) . ' ' . $currency );
	}

	/**
	 * Renders the status column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_status( $item ): string {
		$status = (string) $item['status'];

		// A "succeeded" transaction is either a real payment or a free claim.
		// Surface that split as Paid/Free so free subscriptions can be told
		// apart at a glance (and filtered — see extra_tablenav()).
		if ( 'succeeded' === $status ) {
			$is_paid = (float) $item['amount'] > 0;
			$slug    = $is_paid ? 'paid' : 'free';
			$label   = $is_paid ? __( 'Paid', 'paywallproject' ) : __( 'Free', 'paywallproject' );

			return sprintf(
				'<span class="ppaccess-status-badge ppaccess-status-%s">%s</span>',
				esc_attr( $slug ),
				esc_html( $label )
			);
		}

		return sprintf( '<span class="ppaccess-status-badge ppaccess-status-%1$s">%1$s</span>', esc_attr( $status ) );
	}

	/**
	 * Renders the type column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_type( $item ): string {
		$metadata = json_decode( (string) ( $item['metadata'] ?? '' ), true );
		if ( is_array( $metadata ) && 'gift_subscription' === (string) ( $metadata['source'] ?? '' ) ) {
			return '<span class="ppaccess-status-badge ppaccess-status-delivered">' . esc_html__( 'Gift', 'paywallproject' ) . '</span>';
		}
		return esc_html__( 'Subscription', 'paywallproject' );
	}

	/**
	 * Renders the ref column.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return string
	 */
	public function column_ref( $item ): string {
		return esc_html( (string) ( $item['gateway_txn_id'] ?? $item['gateway_session_id'] ?? '' ) );
	}

	/**
	 * Renders extra table navigation controls.
	 *
	 * @param string $which Which nav area ('top' or 'bottom').
	 * @return void
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters, sorting and paging; no state change.
		$current_status  = isset( $_GET['ppaccess_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_status'] ) ) : '';
		$current_level   = isset( $_GET['ppaccess_level'] ) ? absint( wp_unslash( (string) $_GET['ppaccess_level'] ) ) : 0;
		$current_gateway = isset( $_GET['ppaccess_gateway'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_gateway'] ) ) : '';
		$current_kind    = isset( $_GET['ppaccess_kind'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_kind'] ) ) : '';
		$current_from    = isset( $_GET['ppaccess_from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_from'] ) ) : '';
		$current_to      = isset( $_GET['ppaccess_to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_to'] ) ) : '';
		// phpcs:enable
		?>
		<div class="alignleft actions">
			<select name="ppaccess_status">
				<option value=""><?php esc_html_e( 'All statuses', 'paywallproject' ); ?></option>
				<?php
				$status_options = array(
					'paid'      => __( 'Paid', 'paywallproject' ),
					'free'      => __( 'Free', 'paywallproject' ),
					'succeeded' => __( 'Succeeded (paid + free)', 'paywallproject' ),
					'pending'   => __( 'Pending', 'paywallproject' ),
					'failed'    => __( 'Failed', 'paywallproject' ),
					'refunded'  => __( 'Refunded', 'paywallproject' ),
				);
				foreach ( $status_options as $value => $label ) :
					?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current_status, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="ppaccess_level">
				<option value="0"><?php esc_html_e( 'All levels', 'paywallproject' ); ?></option>
				<?php
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table lookup for filter options.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i ORDER BY position ASC, id ASC', $wpdb->prefix . 'ppaccess_levels' ), ARRAY_A );
				foreach ( (array) $rows as $row ) :
					?>
					<option value="<?php echo esc_attr( (string) $row['id'] ); ?>" <?php selected( $current_level, (int) $row['id'] ); ?>><?php echo esc_html( (string) $row['name'] ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="ppaccess_gateway">
				<option value=""><?php esc_html_e( 'All gateways', 'paywallproject' ); ?></option>
				<?php foreach ( array( 'stripe', 'free' ) as $g ) : ?>
					<option value="<?php echo esc_attr( $g ); ?>" <?php selected( $current_gateway, $g ); ?>><?php echo esc_html( $g ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="ppaccess_kind">
				<option value=""><?php esc_html_e( 'All types', 'paywallproject' ); ?></option>
				<option value="gift" <?php selected( $current_kind, 'gift' ); ?>><?php esc_html_e( 'Gift subscriptions', 'paywallproject' ); ?></option>
			</select>
			<input type="date" name="ppaccess_from" value="<?php echo esc_attr( $current_from ); ?>" placeholder="<?php esc_attr_e( 'From', 'paywallproject' ); ?>">
			<input type="date" name="ppaccess_to" value="<?php echo esc_attr( $current_to ); ?>" placeholder="<?php esc_attr_e( 'To', 'paywallproject' ); ?>">
			<button class="button" type="submit"><?php esc_html_e( 'Filter', 'paywallproject' ); ?></button>
		</div>
		<?php
	}
}
