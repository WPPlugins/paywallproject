<?php
/**
 * Subscribers list table.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\ListTables;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

defined( 'ABSPATH' ) || exit;

use PaywallProjectAccess\Admin\Queries\SubscriberQuery;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\TransactionRepository;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for displaying subscribers.
 *
 * @package PaywallProjectAccess
 */
final class SubscribersListTable extends \WP_List_Table {

	/** How long a payment keeps its New or Renewed badge. */
	public const BADGE_DAYS = 7;

	/**
	 * Latest subscription payment of each reader on this page.
	 *
	 * @var array<int,array{at:int,kind:string}>
	 */
	private array $payments = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'subscriber',
				'plural'   => 'subscribers',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Returns the list of columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'cb'           => '<input type="checkbox" />',
			'email'        => __( 'Email', 'paywallproject' ),
			'name'         => __( 'Name', 'paywallproject' ),
			'level'        => __( 'Level', 'paywallproject' ),
			'status'       => __( 'Status', 'paywallproject' ),
			'expires'      => __( 'Expires', 'paywallproject' ),
			'created'      => __( 'Joined', 'paywallproject' ),
			'last_payment' => __( 'Last paid', 'paywallproject' ),
		);
	}

	/**
	 * Returns the sortable columns. The values are SubscriberQuery::ORDERBY
	 * entries.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'name'         => array( 'display_name', false ),
			'email'        => array( 'user_email', false ),
			'created'      => array( 'user_registered', true ),
			'last_payment' => array( 'last_payment', true ),
		);
	}

	/**
	 * Returns the bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'cancel' => __( 'Cancel', 'paywallproject' ),
			'delete' => __( 'Delete', 'paywallproject' ),
		);
	}

	/**
	 * Processes bulk actions.
	 *
	 * @return void
	 */
	public function process_bulk_action(): void {
		$action = $this->current_action();
		// Note: 'delete' and 'delete_confirm' are handled by SubscribersPage which has container access.
		if ( 'cancel' !== $action ) {
			return;
		}
		if ( ! current_user_can( \PaywallProjectAccess\Support\Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'paywallproject' ) );
		}
		check_admin_referer( 'bulk-' . $this->_args['plural'] );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Bulk action nonce verified above via check_admin_referer().
		$ids = isset( $_REQUEST['user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['user_ids'] ) ) : array();
		// phpcs:enable
		$ids = array_filter( $ids );
		if ( empty( $ids ) ) {
			return;
		}

		$count = 0;
		foreach ( $ids as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			if ( ! $user ) {
				continue;
			}
			$subscriber = new Subscriber( $user );
			$subscriber->set_status( Subscriber::STATUS_PENDING_CANCEL, 'bulk' );
			++$count;
		}
		set_transient(
			'ppaccess_subscribers_bulk_notice',
			array(
				'type'    => 'success',
				'message' => sprintf( /* translators: %d: count */ _n( '%d subscriber moved to pending cancellation.', '%d subscribers moved to pending cancellation.', $count, 'paywallproject' ), $count ),
			),
			30
		);

		$redirect = remove_query_arg( array( 'action', 'action2', '_wpnonce', '_wp_http_referer', 'user_ids' ), (string) wp_get_referer() );
		if ( '' === $redirect ) {
			$redirect = add_query_arg( array( 'page' => 'ppaccess-subscribers' ), admin_url( 'admin.php' ) );
		}
		if ( ! headers_sent() ) {
			wp_safe_redirect( $redirect );
			exit;
		}
		// Headers already sent — use JS redirect instead of blank screen.
		wp_print_inline_script_tag( 'window.location.href = ' . wp_json_encode( $redirect ) . ';' );
		echo '<p><a href="' . esc_url( $redirect ) . '">' . esc_html__( 'Continue', 'paywallproject' ) . '</a></p>';
		exit;
	}

	/**
	 * Prepares items for display.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), get_hidden_columns( $this->screen ), $this->get_sortable_columns() );

		$per_page = 25;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Level IDs are sanitized via SubscriberLevelFilter::parse_ids() (absint).
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$status = isset( $_GET['ppaccess_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_status'] ) ) : '';
		// Accept both an array (multi-select) and a scalar (old bookmarked URLs).
		$level_ids = isset( $_GET['ppaccess_level'] )
			? SubscriberLevelFilter::parse_ids( wp_unslash( $_GET['ppaccess_level'] ) )
			: array();
		$orderby   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'user_registered';
		$order     = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( (string) $_GET['order'] ) ) ? 'ASC' : 'DESC';
		// phpcs:enable

		$result         = ( new SubscriberQuery() )->query(
			array(
				'status'    => $status,
				'level_ids' => $level_ids,
				'search'    => $search,
				'page'      => $paged,
				'per_page'  => $per_page,
				'orderby'   => $orderby,
				'order'     => $order,
			)
		);
		$this->items    = $result['items'];
		$this->payments = ( new TransactionRepository() )->latest_subscription_payments( array_map( static fn( $user ): int => (int) $user->ID, $this->items ) );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			)
		);
	}

	/**
	 * Default column renderer.
	 *
	 * @param mixed  $item        Row data.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Renders the checkbox column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="user_ids[]" value="%d" />', $item->ID );
	}

	/**
	 * Renders the name column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_name( $item ): string {
		$first_name = (string) get_user_meta( $item->ID, 'first_name', true );
		$last_name  = (string) get_user_meta( $item->ID, 'last_name', true );
		$name       = trim( $first_name . ' ' . $last_name );
		if ( ! $name ) {
			return '—';
		}
		$detail_url = add_query_arg(
			array(
				'page' => 'ppaccess-subscriber-detail',
				'user' => $item->ID,
			),
			admin_url( 'admin.php' )
		);
		return sprintf( '<a href="%1$s" title="%2$s">%3$s</a>', esc_url( $detail_url ), esc_attr__( 'Edit subscriber', 'paywallproject' ), esc_html( $name ) );
	}

	/**
	 * Renders the email column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_email( $item ): string {
		$detail_url = add_query_arg(
			array(
				'page' => 'ppaccess-subscriber-detail',
				'user' => $item->ID,
			),
			admin_url( 'admin.php' )
		);
		$out        = sprintf( '<a href="%1$s"><strong>%2$s</strong></a>', esc_url( $detail_url ), esc_html( $item->user_email ) );
		$actions    = array();

		// Hand off to the User Switching plugin if it's active. maybe_switch_url()
		// returns false unless the current admin can switch to this user, so we
		// inherit its capability + nonce checks for free.
		if ( class_exists( '\\user_switching' ) ) {
			$user = get_user_by( 'id', (int) $item->ID );
			if ( $user ) {
				$switch_url = \user_switching::maybe_switch_url( $user );
				if ( $switch_url ) {
					$actions['switch-to'] = sprintf(
						'<a href="%1$s">%2$s</a>',
						esc_url( $switch_url ),
						esc_html__( 'Switch to', 'paywallproject' )
					);
				}
			}
		}

		$sub_id = (string) get_user_meta( $item->ID, Subscriber::META_SUBSCRIPTION, true );
		if ( '' === $sub_id || ! str_starts_with( $sub_id, 'sub_' ) ) {
			$delete_url        = wp_nonce_url(
				add_query_arg(
					array(
						'page'     => 'ppaccess-subscribers',
						'action'   => 'delete',
						'user_ids' => $item->ID,
					),
					admin_url( 'admin.php' )
				),
				'bulk-subscribers'
			);
			$actions['delete'] = sprintf(
				'<a href="%1$s" class="submitdelete" onclick="return confirm(%2$s)">%3$s</a>',
				esc_url( $delete_url ),
				wp_json_encode( __( 'Are you sure you want to delete this subscriber? This action cannot be undone.', 'paywallproject' ) ),
				esc_html__( 'Delete', 'paywallproject' )
			);
		}

		$action_spans = array();
		foreach ( $actions as $key => $link ) {
			$action_spans[] = '<span class="' . esc_attr( $key ) . '">' . $link . '</span>';
		}
		$out .= '<div class="row-actions">' . implode( ' | ', $action_spans ) . '</div>';

		return $out;
	}

	/**
	 * Renders the level column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_level( $item ): string {
		$level_id = (int) get_user_meta( $item->ID, Subscriber::META_LEVEL_ID, true );
		if ( ! $level_id ) {
			return '—';
		}
		global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table lookup for list-table display.
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', $wpdb->prefix . 'ppaccess_levels', $level_id ) );
		return esc_html( (string) ( $name ? $name : '#' . $level_id ) );
	}

	/**
	 * Renders the status column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_status( $item ): string {
		$status = (string) get_user_meta( $item->ID, Subscriber::META_STATUS, true );
		if ( '' === $status ) {
			return '—';
		}
		return sprintf( '<span class="ppaccess-status-badge ppaccess-status-%1$s">%2$s</span>', esc_attr( $status ), esc_html( $status ) );
	}

	/**
	 * Renders the expires column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_expires( $item ): string {
		$ts = (int) get_user_meta( $item->ID, Subscriber::META_EXPIRES, true );
		return $ts ? esc_html( wp_date( get_option( 'date_format' ), $ts ) ) : esc_html__( 'Never', 'paywallproject' );
	}

	/**
	 * Renders the created column.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_created( $item ): string {
		$ts = strtotime( $item->user_registered );
		return $ts ? esc_html( wp_date( get_option( 'date_format' ), $ts ) ) : '—';
	}

	/**
	 * Renders the last payment column: the date of the latest subscription
	 * payment, with a New or Renewed badge when it is recent.
	 *
	 * @param mixed $item Row data.
	 * @return string
	 */
	public function column_last_payment( $item ): string {
		$payment = $this->payments[ (int) $item->ID ] ?? null;
		if ( null === $payment ) {
			return '—';
		}
		$out   = esc_html( (string) wp_date( (string) get_option( 'date_format' ), $payment['at'] ) );
		$badge = self::badge( $payment, time() );
		return '' !== $badge ? $out . ' ' . $badge : $out;
	}

	/**
	 * The New or Renewed badge for a payment made in the last BADGE_DAYS
	 * days. A plan change gets none.
	 *
	 * @param array{at:int,kind:string} $payment Latest payment.
	 * @param int                       $now     Current time.
	 * @return string HTML, or '' for no badge.
	 */
	public static function badge( array $payment, int $now ): string {
		if ( $payment['at'] < $now - self::BADGE_DAYS * DAY_IN_SECONDS ) {
			return '';
		}
		if ( TransactionRepository::KIND_NEW === $payment['kind'] ) {
			return '<span class="ppaccess-payment-badge ppaccess-payment-badge--new">' . esc_html__( 'New', 'paywallproject' ) . '</span>';
		}
		if ( TransactionRepository::KIND_RENEWAL === $payment['kind'] ) {
			return '<span class="ppaccess-payment-badge ppaccess-payment-badge--renewed">' . esc_html__( 'Renewed', 'paywallproject' ) . '</span>';
		}
		return '';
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
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Level IDs are sanitized via SubscriberLevelFilter::parse_ids() (absint).
		$current_status = isset( $_GET['ppaccess_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_status'] ) ) : '';
		$current_levels = isset( $_GET['ppaccess_level'] ) ? SubscriberLevelFilter::parse_ids( wp_unslash( $_GET['ppaccess_level'] ) ) : array();
		// phpcs:enable

		global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom levels table lookup for filter options.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i WHERE status = %s ORDER BY position ASC, id ASC', $wpdb->prefix . 'ppaccess_levels', 'active' ), ARRAY_A );

		$names_by_id = array();
		foreach ( $rows as $row ) {
			$names_by_id[ (int) $row['id'] ] = (string) $row['name'];
		}
		$selected_names = array();
		foreach ( $current_levels as $id ) {
			if ( isset( $names_by_id[ $id ] ) ) {
				$selected_names[] = $names_by_id[ $id ];
			}
		}
		if ( empty( $selected_names ) ) {
			$toggle_label = __( 'All levels', 'paywallproject' );
		} elseif ( 1 === count( $selected_names ) ) {
			$toggle_label = $selected_names[0];
		} else {
			/* translators: %d: number of selected levels */
			$toggle_label = sprintf( _n( '%d level', '%d levels', count( $selected_names ), 'paywallproject' ), count( $selected_names ) );
		}
		?>
		<div class="alignleft actions">
			<select name="ppaccess_status">
				<option value=""><?php esc_html_e( 'All statuses', 'paywallproject' ); ?></option>
				<?php foreach ( array( 'active', 'pending_cancel', 'past_due', 'canceled', 'expired', 'pending_confirmation' ) as $s ) : ?>
					<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $current_status, $s ); ?>><?php echo esc_html( $s ); ?></option>
				<?php endforeach; ?>
			</select>
			<details class="ppaccess-level-filter">
				<summary role="button" aria-haspopup="true" aria-expanded="false" title="<?php esc_attr_e( 'Filter by one or more levels', 'paywallproject' ); ?>">
					<span class="screen-reader-text"><?php esc_html_e( 'Filter by level:', 'paywallproject' ); ?></span>
					<span class="ppaccess-level-filter__label" data-all-label="<?php esc_attr_e( 'All levels', 'paywallproject' ); ?>" data-count-label="<?php echo esc_attr( /* translators: %d: number of selected levels */ __( '%d levels', 'paywallproject' ) ); ?>"><?php echo esc_html( $toggle_label ); ?></span>
				</summary>
				<div class="ppaccess-level-filter__panel" role="group" aria-label="<?php esc_attr_e( 'Subscription levels', 'paywallproject' ); ?>">
					<?php
					$presets = SubscriberLevelPresets::sanitize_list( get_option( SubscriberLevelPresets::OPTION, array() ) );
					// Presets are a JS enhancement (apply/save/delete go through
					// admin-ajax) — hidden until the script removes the attribute.
					?>
					<div class="ppaccess-level-filter__presets" hidden data-delete-label="<?php echo esc_attr( /* translators: %s: preset name */ __( 'Delete preset "%s"', 'paywallproject' ) ); ?>">
						<span class="ppaccess-level-filter__heading"><?php esc_html_e( 'Saved filters', 'paywallproject' ); ?></span>
						<div class="ppaccess-level-filter__preset-list">
							<?php foreach ( $presets as $preset ) : ?>
								<div class="ppaccess-level-filter__preset">
									<button type="button" class="ppaccess-level-filter__preset-apply" data-level-ids="<?php echo esc_attr( implode( ',', $preset['level_ids'] ) ); ?>"><?php echo esc_html( $preset['name'] ); ?></button>
									<button type="button" class="ppaccess-level-filter__preset-delete" data-name="<?php echo esc_attr( $preset['name'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: preset name */ __( 'Delete preset "%s"', 'paywallproject' ), $preset['name'] ) ); ?>">&times;</button>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php foreach ( $rows as $row ) : ?>
						<label class="ppaccess-level-filter__option">
							<input type="checkbox" name="ppaccess_level[]" value="<?php echo esc_attr( (string) $row['id'] ); ?>" <?php checked( in_array( (int) $row['id'], $current_levels, true ) ); ?>>
							<?php echo esc_html( (string) $row['name'] ); ?>
						</label>
					<?php endforeach; ?>
					<div class="ppaccess-level-filter__save" hidden>
						<input type="text" class="ppaccess-level-filter__save-name" maxlength="<?php echo esc_attr( (string) SubscriberLevelPresets::MAX_NAME_LENGTH ); ?>" placeholder="<?php esc_attr_e( 'Save current selection as…', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Preset name', 'paywallproject' ); ?>">
						<button type="button" class="button button-small ppaccess-level-filter__save-button" disabled><?php esc_html_e( 'Save', 'paywallproject' ); ?></button>
					</div>
				</div>
			</details>
			<button class="button" type="submit"><?php esc_html_e( 'Filter', 'paywallproject' ); ?></button>
		</div>
		<?php
	}
}
