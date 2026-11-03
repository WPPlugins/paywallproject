<?php
/**
 * Protects or unprotects existing PDFs in batches.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin batch tool; lists IDs once per batch.

use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use Throwable;

/**
 * Walks candidate attachments in ID order with a cursor, so a batch that
 * fails part-way can be run again: protected files are skipped, and the
 * cursor never revisits a file it moved past.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class Migrator {

	public const OP_PROTECT   = 'protect';
	public const OP_UNPROTECT = 'unprotect';

	/**
	 * Constructor.
	 *
	 * @param ProtectedFiles $files Protected attachments.
	 * @param AuditLog       $audit Audit log.
	 */
	public function __construct(
		private readonly ProtectedFiles $files,
		private readonly AuditLog $audit
	) {}

	/**
	 * Attachment IDs an operation would touch, ascending.
	 *
	 * @param string $op    OP_PROTECT or OP_UNPROTECT.
	 * @param string $scope `dflip` or `all`, for protecting.
	 * @return list<int>
	 */
	public function candidates( string $op, string $scope ): array {
		global $wpdb;
		if ( self::OP_UNPROTECT === $op ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", ProtectedFiles::META_PRIVATE ) );
		} elseif ( 'all' === $scope ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type = %s", 'application/pdf' ) );
		} else {
			$ids = DflipBooks::all_pdf_attachments( $this->files );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Run one batch.
	 *
	 * @param string $op       OP_PROTECT or OP_UNPROTECT.
	 * @param string $scope    `dflip` or `all`.
	 * @param int    $after_id Cursor: handle IDs above this.
	 * @param int    $limit    Batch size.
	 * @return array{total:int, done:bool, next:int, changed:int, skipped:int, errors:list<string>}
	 */
	public function batch( string $op, string $scope, int $after_id, int $limit ): array {
		$all   = $this->candidates( $op, $scope );
		$batch = array_slice( array_values( array_filter( $all, static fn( int $id ): bool => $id > $after_id ) ), 0, max( 1, $limit ) );
		$out   = array(
			'total'   => count( $all ),
			'done'    => false,
			'next'    => $after_id,
			'changed' => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		foreach ( $batch as $id ) {
			$out['next'] = $id;
			try {
				$result = $this->one( $op, $id );
				if ( ProtectedFiles::SKIPPED === $result ) {
					++$out['skipped'];
				} else {
					++$out['changed'];
				}
			} catch ( Throwable $e ) {
				$out['errors'][] = sprintf( '#%d %s: %s', $id, get_the_title( $id ), $e->getMessage() );
			}
		}
		$out['done'] = array() === $batch || end( $all ) === $out['next'];
		return $out;
	}

	/**
	 * Protect or unprotect one file, recorded in the audit log.
	 *
	 * Skips are not recorded: running the tool twice should not double the log.
	 *
	 * @param string $op OP_PROTECT or OP_UNPROTECT.
	 * @param int    $id Attachment.
	 * @return string The ProtectedFiles result.
	 */
	public function one( string $op, int $id ): string {
		$already = $this->files->is_protected( $id );
		if ( ( self::OP_PROTECT === $op ) === $already ) {
			return ProtectedFiles::SKIPPED;
		}
		$actor = 0 < get_current_user_id()
			? ActorContext::admin( get_current_user_id(), 'e_edition_' . $op )
			: ActorContext::cli( 'e_edition_' . $op );
		return (string) $this->audit->record(
			$actor,
			'attachment',
			(string) $id,
			array(
				'op'   => $op,
				'file' => (string) get_post_meta( $id, '_wp_attached_file', true ),
			),
			fn() => self::OP_PROTECT === $op ? $this->files->protect( $id ) : $this->files->unprotect( $id )
		);
	}
}
