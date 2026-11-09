<?php
/**
 * Reading history in WordPress's personal-data export and erase tools.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

/**
 * Exposes reading history through the core privacy tools.
 *
 * This is the one table in the plugin that records what a named person read,
 * so a publisher running it will be asked to produce or delete it. WordPress
 * already has the machinery under Tools → Export/Erase Personal Data; without
 * registering here the rows are simply invisible to it, and a site owner
 * answering a subject-access request would hand over an incomplete file
 * without knowing.
 *
 * Registered whether or not the recording is currently switched on: turning it
 * off stops new rows, it does not remove the ones already collected, and those
 * are exactly the ones a request would be about.
 *
 * @package PaywallProjectAccess\Insights
 */
final class ReadingHistoryPrivacy {

	/** Rows handled per batch; core calls back until done. */
	private const PAGE_SIZE = 250;

	/**
	 * Constructor.
	 *
	 * @param ReadingHistoryRepository $history Reading history repository.
	 */
	public function __construct( private readonly ReadingHistoryRepository $history ) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Add the reading-history exporter.
	 *
	 * @param mixed $exporters Registered exporters (core passes an array).
	 * @return array<string,mixed>
	 */
	public function register_exporter( mixed $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();

		$exporters['ppaccess-reading-history'] = array(
			'exporter_friendly_name' => __( 'Paywall reading history', 'paywallproject' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the reading-history eraser.
	 *
	 * @param mixed $erasers Registered erasers (core passes an array).
	 * @return array<string,mixed>
	 */
	public function register_eraser( mixed $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		$erasers['ppaccess-reading-history'] = array(
			'eraser_friendly_name' => __( 'Paywall reading history', 'paywallproject' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export one page of a person's reading history.
	 *
	 * @param string $email_address Person the request is about.
	 * @param int    $page          1-indexed page number.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		$rows   = $this->history->page_for_user( (int) $user->ID, self::PAGE_SIZE, $offset );

		$export = array();
		foreach ( $rows as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			$export[] = array(
				'group_id'    => 'ppaccess-reading-history',
				'group_label' => __( 'Paywall reading history', 'paywallproject' ),
				'item_id'     => 'ppaccess-view-' . $post_id . '-' . (string) ( $row['view_date'] ?? '' ),
				'data'        => array(
					array(
						'name'  => __( 'Article', 'paywallproject' ),
						'value' => (string) get_the_title( $post_id ),
					),
					array(
						'name'  => __( 'URL', 'paywallproject' ),
						'value' => (string) get_permalink( $post_id ),
					),
					array(
						'name'  => __( 'Opened (UTC)', 'paywallproject' ),
						'value' => (string) ( $row['viewed_at'] ?? '' ),
					),
				),
			);
		}

		return array(
			'data' => $export,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Erase one page of a person's reading history.
	 *
	 * Deleted outright rather than anonymised: a row whose user_id is stripped
	 * is not evidence of anything, so there is nothing to keep.
	 *
	 * @param string $email_address Person the request is about.
	 * @param int    $page          1-indexed page number.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$removed = $this->history->delete_for_user( (int) $user->ID, self::PAGE_SIZE );

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $removed < self::PAGE_SIZE,
		);
	}
}
