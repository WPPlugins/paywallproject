<?php
/**
 * Preview an import straight from another membership system.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

use PaywallProjectAccess\Migration\Sources\ImportSources;
use PaywallProjectAccess\Migration\Sources\LeakyPaywallSource;
use PaywallProjectAccess\Migration\Sources\SourceRecord;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\OperationException;

/**
 * Reads one page from a source, matches its plans to levels and its
 * statuses to PaywallProject's, and previews the rows with the same
 * SubscriberImportService preview as an uploaded file. The token it returns
 * imports through the same import-subscribers call, so there is no second
 * way to write a reader.
 *
 * The wizard does this matching in the browser, with the same rules: a plan
 * maps to the level the admin chose, else the suggested level; a status
 * maps to the admin's choice, else the suggested status; "skip" leaves a
 * reader out; and when an email appears twice, the record with the better
 * status, then the later end date, is kept.
 *
 * @package PaywallProjectAccess
 */
final class DirectImport {

	public const MAX_LIMIT = SubscriberImportService::MAX_STRIPE_ROWS;

	/**
	 * @param ImportSources           $sources Sources.
	 * @param SubscriberImportService $service Preview and import.
	 */
	public function __construct(
		private readonly ImportSources $sources,
		private readonly SubscriberImportService $service
	) {}

	/**
	 * Preview one page of a source.
	 *
	 * @param string                   $source_id  Source ID.
	 * @param string                   $cursor     next_cursor from the last page, or ''.
	 * @param int                      $limit      Most readers to read.
	 * @param array<string,int|string> $plan_map   Old plan key or label → level slug or ID, or "skip".
	 * @param array<string,string>     $status_map Old status key or label → status, or "skip".
	 * @param ActorContext             $actor      Who previews.
	 * @return array<string,mixed> The preview, plus `source`.
	 * @throws OperationException When the source can't be read or the preview fails.
	 */
	public function preview( string $source_id, string $cursor, int $limit, array $plan_map, array $status_map, ActorContext $actor ): array {
		$source = $this->sources->source( $source_id, $actor->user_id );
		$page   = $source->read( $cursor, max( 1, min( self::MAX_LIMIT, $limit ) ) );
		$built  = self::rows( $page['records'], $plan_map, $status_map );

		$preview = array() === $built['rows']
			? array(
				'import_token' => null,
				'expires_at'   => null,
				'stripe_mode'  => '',
				'totals'       => array(
					'rows'     => 0,
					'create'   => 0,
					'update'   => 0,
					'skip'     => 0,
					'warnings' => 0,
				),
				'rows'         => array(),
				'message'      => __( 'Nothing to preview on this page: every reader on it was left out. source.left_out says why.', 'paywallproject' ),
			)
			: $this->service->preview( $built['rows'], $actor );

		$next               = $page['next_cursor'];
		$preview['source']  = array(
			'id'          => $source->id(),
			'label'       => $source->label(),
			'read'        => count( $page['records'] ),
			'total'       => $page['total'],
			'next_cursor' => $next,
			'done'        => null === $next,
			'warning'     => $this->sources->warning( $source->id() ),
			'plans'       => $built['plans'],
			'statuses'    => $built['statuses'],
			'left_out'    => $built['left_out'],
		);
		$preview['message'] = (string) $preview['message'] . ' ' . ( null === $next
			? __( 'This was the last page of the source.', 'paywallproject' )
			: __( 'More readers remain: call again with cursor set to source.next_cursor after importing this page.', 'paywallproject' ) );
		if ( LeakyPaywallSource::ID === $source->id() ) {
			$preview['message'] .= ' ' . __( 'This tool imports Leaky Paywall\'s readers only. Its group accounts, past payments, and paywall settings come over when the person runs the import in PaywallProject → Tools → Import subscribers.', 'paywallproject' );
		}
		return $preview;
	}

	/**
	 * Turn source records into import rows.
	 *
	 * @param list<array<string,mixed>> $records    Records.
	 * @param array<string,int|string>  $plan_map   Old plan key or label → level slug or ID, or "skip".
	 * @param array<string,string>      $status_map Old status key or label → status, or "skip".
	 * @return array{rows:list<array<string,string>>,left_out:list<array<string,string>>,plans:list<array<string,mixed>>,statuses:list<array<string,mixed>>}
	 */
	public static function rows( array $records, array $plan_map, array $status_map ): array {
		$kept     = array();
		$left_out = array();
		$plans    = array();
		$statuses = array();
		foreach ( $records as $record ) {
			$record = SourceRecord::make( $record );
			$plan   = self::lookup( $plan_map, $record['plan_key'], $record['plan_label'] );
			$level  = null !== $plan ? trim( (string) $plan ) : ( $record['level_hint'] > 0 ? (string) $record['level_hint'] : '' );
			$state  = self::lookup( $status_map, $record['status_key'], $record['status_label'] );
			$status = null !== $state ? strtolower( trim( (string) $state ) ) : $record['status'];

			$plans[ $record['plan_key'] ] ??= array(
				'key'       => $record['plan_key'],
				'label'     => $record['plan_label'],
				'readers'   => 0,
				'level'     => SourceRecord::SKIP !== strtolower( $level ) && '' !== $level ? $level : null,
				'mapped_by' => null !== $plan ? 'plan_map' : ( $record['level_hint'] > 0 ? 'suggested' : null ),
			);
			++$plans[ $record['plan_key'] ]['readers'];
			$statuses[ $record['status_key'] ] ??= array(
				'key'       => $record['status_key'],
				'label'     => $record['status_label'],
				'readers'   => 0,
				'status'    => $status,
				'mapped_by' => null !== $state ? 'status_map' : 'suggested',
			);
			++$statuses[ $record['status_key'] ]['readers'];

			if ( SourceRecord::SKIP === $status || '' === $status ) {
				$left_out[] = self::left_out( $record, 'status_left_out', __( 'Its old status is set to "skip".', 'paywallproject' ) );
				continue;
			}
			if ( SourceRecord::SKIP === strtolower( $level ) ) {
				$left_out[] = self::left_out( $record, 'plan_left_out', __( 'Its old plan is set to "skip".', 'paywallproject' ) );
				continue;
			}
			if ( '' === $level ) {
				$left_out[] = self::left_out(
					$record,
					'plan_not_mapped',
					/* translators: 1: old plan, 2: its key. */
					sprintf( __( 'No level matches the old plan "%1$s". Add it to plan_map, such as {"%2$s": "your-level-slug"}, or "skip" to leave its readers out.', 'paywallproject' ), $record['plan_label'], $record['plan_key'] )
				);
				continue;
			}
			$record['status'] = $status;
			$email            = $record['email'];
			if ( isset( $kept[ $email ] ) && '' !== $email ) {
				$worse      = SourceRecord::better( $kept[ $email ], $record ) ? $kept[ $email ] : $record;
				$left_out[] = self::left_out( $worse, 'merged', __( 'Another record has this email with a better status or a later end date, so that one is imported.', 'paywallproject' ) );
				if ( $worse === $kept[ $email ] ) {
					$kept[ $email ] = $record + array( '_level' => $level );
				}
				continue;
			}
			$kept[ '' !== $email ? $email : 'no-email-' . count( $kept ) ] = $record + array( '_level' => $level );
		}

		$rows = array();
		foreach ( $kept as $record ) {
			$row = array(
				'ref'             => $record['ref'],
				'email'           => $record['email'],
				'first_name'      => $record['first_name'],
				'last_name'       => $record['last_name'],
				'level'           => (string) $record['_level'],
				'status'          => $record['status'],
				'expires'         => $record['expires'],
				'customer_id'     => $record['customer_id'],
				'subscription_id' => $record['subscription_id'],
				'gateway'         => $record['gateway'],
				'phone'           => $record['phone'],
				'resubscribe'     => $record['resubscribe'] ? '1' : '',
				'note'            => $record['note'],
			);
			foreach ( $record['shipping'] as $line => $value ) {
				$row[ 'shipping_' . $line ] = $value;
			}
			$rows[] = $row;
		}
		return array(
			'rows'     => $rows,
			'left_out' => $left_out,
			'plans'    => array_values( $plans ),
			'statuses' => array_values( $statuses ),
		);
	}

	/**
	 * A map's value for a key or its label, else for "*" (every plan or status
	 * not listed), or null when none is there.
	 *
	 * @param array<string,mixed> $map   Map.
	 * @param string              $key   Stable key.
	 * @param string              $label Label.
	 * @return int|string|null
	 */
	private static function lookup( array $map, string $key, string $label ): int|string|null {
		foreach ( array( $key, $label, '*' ) as $name ) {
			if ( array_key_exists( $name, $map ) && is_scalar( $map[ $name ] ) ) {
				return is_int( $map[ $name ] ) ? $map[ $name ] : (string) $map[ $name ];
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $record  Record.
	 * @param string              $reason  Code.
	 * @param string              $message Why.
	 * @return array<string,string>
	 */
	private static function left_out( array $record, string $reason, string $message ): array {
		return array(
			'ref'     => (string) $record['ref'],
			'email'   => (string) $record['email'],
			'plan'    => (string) $record['plan_key'],
			'status'  => (string) $record['status_key'],
			'reason'  => $reason,
			'message' => $message,
		);
	}
}
