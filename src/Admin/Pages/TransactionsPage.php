<?php
/**
 * Transactions list page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\ListTables\TransactionsListTable;

/**
 * Transactions list admin page.
 *
 * @package PaywallProjectAccess
 */
final class TransactionsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-transactions';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Transactions';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Every Stripe charge, refund, and free claim — searchable and filterable.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		$table = new TransactionsListTable();
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->slug ) . '">';
		$table->search_box( __( 'Search transactions', 'paywallproject' ), 'ppaccess-transaction' );
		$table->display();
		echo '</form>';
	}
}
