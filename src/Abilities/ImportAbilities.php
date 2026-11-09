<?php
/**
 * Subscriber import abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Migration\DirectImport;
use PaywallProjectAccess\Migration\Sources\ImportSources;
use PaywallProjectAccess\Migration\SubscriberImporter;
use PaywallProjectAccess\Migration\SubscriberImportService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;

/**
 * Move subscribers in from another system: preview a batch, then import it.
 *
 * @package PaywallProjectAccess
 */
final class ImportAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$text = array( 'type' => array( 'string', 'null' ) );
		$row  = array(
			'ref'             => $text + array( 'description' => __( 'Your own label for the row, such as the old system\'s ID. Echoed back.', 'paywallproject' ) ),
			'email'           => array(
				'type'        => 'string',
				'description' => __( 'Account email. An existing account with this email is updated; otherwise one is created.', 'paywallproject' ),
			),
			'first_name'      => $text,
			'last_name'       => $text,
			'level'           => array(
				'type'        => array( 'string', 'integer', 'null' ),
				'description' => __( 'Level slug or ID from list-levels.', 'paywallproject' ),
			),
			'level_id'        => array(
				'type'        => array( 'string', 'integer', 'null' ),
				'description' => __( 'Same as level, as the CSV import names it. Used when level is empty.', 'paywallproject' ),
			),
			'status'          => $text + array(
				/* translators: %s: allowed statuses. */
				'description' => sprintf( __( 'One of: %s. Map the old system\'s statuses to these.', 'paywallproject' ), implode( ', ', SubscriberImportService::STATUSES ) ),
			),
			'expires'         => array(
				'type'        => array( 'string', 'integer', 'null' ),
				'description' => __( 'When access ends: YYYY-MM-DD (end of that day, site time), an ISO 8601 date and time, or a Unix timestamp. Leave it out to keep the current value.', 'paywallproject' ),
			),
			'customer_id'     => $text + array( 'description' => __( 'Existing Stripe customer, cus_… With no subscription_id, the customer\'s running subscription is looked up and linked.', 'paywallproject' ) ),
			'subscription_id' => $text + array( 'description' => __( 'Existing Stripe subscription, sub_… With gateway woocommerce, the WooCommerce subscription number instead; it is not checked in Stripe.', 'paywallproject' ) ),
			'gateway'         => $text + array( 'description' => __( 'Payment gateway, such as stripe or manual. Defaults to stripe when the row links Stripe IDs.', 'paywallproject' ) ),
			'phone'           => $text,
			'resubscribe'     => array(
				'type'        => array( 'boolean', 'string', 'null' ),
				'description' => __( 'True when the old system keeps billing this reader (Memberful, or PayPal through a WordPress plugin). They keep access until expires and are reminded to subscribe again here.', 'paywallproject' ),
			),
			'note'            => $text + array( 'description' => __( 'Something to show next to this row in the preview and results, such as where the reader came from.', 'paywallproject' ) ),
		);
		foreach ( SubscriberImporter::SHIPPING_LINES as $line ) {
			$row[ 'shipping_' . $line ] = $text;
		}
		$warnings = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'code'    => array( 'type' => 'string' ),
					'message' => array( 'type' => 'string' ),
				),
			),
		);
		$totals   = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'integer' ),
		);
		$nullable = static fn( string $type ): array => array( 'type' => array( $type, 'null' ) );
		$actor    = static fn( string $name ): ActorContext => ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . $name );

		return array(
			new AbilityDefinition(
				name: 'preview-import-subscribers',
				label: __( 'Preview subscriber import', 'paywallproject' ),
				description: sprintf(
					/* translators: 1: most rows, 2: most rows with Stripe IDs, 3: minutes the token lasts, 4: source IDs, 5: most readers per page from a source. */
					__( 'Plan an import of subscribers from another system and return an import_token for import-subscribers. Two ways in. (1) rows: map an export\'s columns to these fields yourself; call list-levels to map plans to levels. Send up to %1$d rows, and at most %2$d with Stripe IDs, per call. (2) source: read the old system directly, one of %4$s. memberpress, pmpro, rcp, and woocommerce read that plugin\'s tables on this site, even when it is deactivated; stripe lists the subscriptions in the connected Stripe account; ghost and memberful use the API key the person pasted in Tools → Import subscribers in the last hour (never ask for the key in chat). A source is read up to %5$d readers per call: pass source.next_cursor as cursor for the next page, after importing this one. Plans map to levels by plan_map (old plan key or label → level slug or ID, or "skip"), else to the suggested level; statuses by status_map (old status key or label → status, or "skip"), else to the suggested status. source.plans and source.statuses show the mapping used and source.left_out who was left out and why. Each row comes back as create, update, or skip, with the reason for a skip and warnings to show the person. Stripe IDs are checked in Stripe, read only: a missing ID, or one already linked to another account, skips the row; a customer_id alone links its running subscription; a subscription whose metadata user_id or level_id came from the old system is flagged, because Stripe renewals follow that metadata. Changes nothing here, in Stripe, or in the source. The token lasts %3$d minutes and only you can use it.', 'paywallproject' ),
					SubscriberImportService::MAX_ROWS,
					SubscriberImportService::MAX_STRIPE_ROWS,
					(int) ( SubscriberImportService::TOKEN_TTL / MINUTE_IN_SECONDS ),
					'csv, ' . implode( ', ', ImportSources::ids() ),
					DirectImport::MAX_LIMIT
				),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'rows'       => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => SubscriberImportService::MAX_ROWS,
							'items'    => array(
								'type'                 => 'object',
								'properties'           => $row,
								'required'             => array( 'email' ),
								'additionalProperties' => false,
							),
						),
						'source'     => array(
							'type'        => 'string',
							'enum'        => array_merge( array( 'csv' ), ImportSources::ids() ),
							'description' => __( 'csv (the default) previews the rows you send. Any other value reads that system directly instead; send no rows then.', 'paywallproject' ),
						),
						'cursor'     => array(
							'type'        => array( 'string', 'null' ),
							'description' => __( 'source.next_cursor from the previous call, to read the next page of a source. Leave out for the first page.', 'paywallproject' ),
						),
						'limit'      => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => DirectImport::MAX_LIMIT,
							'description' => __( 'Most readers to read from a source in this call.', 'paywallproject' ),
						),
						'plan_map'   => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => array( 'string', 'integer' ) ),
							'description'          => __( 'Old plan key or label → level slug or ID, or "skip" to leave its readers out. "*" covers every plan not listed, such as {"price_123": "digital", "*": "skip"}. Without "*", plans not listed use the suggested level, when there is one.', 'paywallproject' ),
						),
						'status_map' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'string' ),
							/* translators: %s: allowed statuses. */
							'description'          => sprintf( __( 'Old status key or label → one of %s, or "skip". "*" covers every status not listed. Without it, statuses not listed use the suggested status.', 'paywallproject' ), implode( ', ', SubscriberImportService::STATUSES ) ),
						),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'source'       => $nullable( 'object' ) + array( 'description' => __( 'With a source: id, label, read, total, next_cursor, done, warning, plans and statuses (the mapping used, with reader counts), and left_out (readers left out before the preview, with the reason).', 'paywallproject' ) ),
						'import_token' => $nullable( 'string' ) + array( 'description' => __( 'Pass to import-subscribers. Null when every row is skipped.', 'paywallproject' ) ),
						'expires_at'   => $nullable( 'string' ),
						'stripe_mode'  => array( 'type' => 'string' ),
						'totals'       => $totals,
						'rows'         => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'index'           => array( 'type' => 'integer' ),
									'ref'             => array( 'type' => 'string' ),
									'email'           => array( 'type' => 'string' ),
									'action'          => array(
										'type' => 'string',
										'enum' => array( 'create', 'update', 'skip' ),
									),
									'user_id'         => $nullable( 'integer' ),
									'skip_reason'     => $nullable( 'string' ),
									'message'         => array( 'type' => 'string' ),
									'warnings'        => $warnings,
									'changes'         => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'details'         => array(
										'type'        => 'array',
										'items'       => array( 'type' => 'string' ),
										'description' => __( 'For an update, each change with its old and new value, such as "Changes shipping postal code: 95521 → 95520".', 'paywallproject' ),
									),
									'level_id'        => $nullable( 'integer' ),
									'level_slug'      => $nullable( 'string' ),
									'status'          => $nullable( 'string' ),
									'expires_at'      => $nullable( 'string' ),
									'customer_id'     => $nullable( 'string' ),
									'subscription_id' => $nullable( 'string' ),
									'gateway'         => $nullable( 'string' ),
									'stripe'          => $nullable( 'object' ),
								),
							),
						),
						'message'      => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::run(
					static fn(): array => self::preview( $container, $input, $actor( 'import-subscribers' ) )
				),
				read_only: true
			),
			new AbilityDefinition(
				name: 'import-subscribers',
				label: __( 'Import subscribers', 'paywallproject' ),
				description: __( 'Apply a preview from preview-import-subscribers: create and update exactly the rows it planned, and link their existing Stripe IDs. Nothing is charged or created in Stripe, and no welcome or password email is sent. Each written row is in the audit log. Show the preview, including its warnings, to the person and get their go-ahead before you call this. A repeat call with the same import_token returns the first call\'s results and writes nothing again. A row whose account changed after the preview is skipped; preview it again.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'import_token' => array(
							'type'        => 'string',
							'description' => __( 'import_token from preview-import-subscribers.', 'paywallproject' ),
						),
					),
					'required'             => array( 'import_token' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'replayed'    => array( 'type' => 'boolean' ),
						'stripe_mode' => array( 'type' => 'string' ),
						'totals'      => $totals,
						'rows'        => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'index'                => array( 'type' => 'integer' ),
									'ref'                  => array( 'type' => 'string' ),
									'email'                => array( 'type' => 'string' ),
									'action'               => array(
										'type' => 'string',
										'enum' => array( 'created', 'updated', 'skipped' ),
									),
									'user_id'              => $nullable( 'integer' ),
									'skip_reason'          => $nullable( 'string' ),
									'message'              => array( 'type' => 'string' ),
									'warnings'             => $warnings,
									'customer_id'          => $nullable( 'string' ),
									'subscription_id'      => $nullable( 'string' ),
									'stripe_action_needed' => array(
										'type'        => 'string',
										'description' => __( 'A metadata change to make in Stripe for this row, when the preview flagged one.', 'paywallproject' ),
									),
								),
							),
						),
						'message'     => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::run(
					static fn(): array => $container->get( SubscriberImportService::class )->import( (string) ( $input['import_token'] ?? '' ), $actor( 'import-subscribers' ) )
				),
				destructive: true,
				idempotent: true
			),
		);
	}

	/**
	 * Preview the rows sent, or one page read straight from a source.
	 *
	 * @param Container           $container DI container.
	 * @param array<string,mixed> $input     Tool input.
	 * @param ActorContext        $actor     Caller.
	 * @return array<string,mixed>
	 * @throws OperationException When rows and a source are both missing or both sent.
	 */
	private static function preview( Container $container, array $input, ActorContext $actor ): array {
		$source = (string) ( $input['source'] ?? 'csv' );
		$rows   = (array) ( $input['rows'] ?? array() );
		if ( 'csv' === $source ) {
			if ( array() === $rows ) {
				throw new OperationException( 'ppaccess_import_empty', __( 'Send rows, or set source to read readers straight from the old system.', 'paywallproject' ), 400 );
			}
			return $container->get( SubscriberImportService::class )->preview( $rows, $actor ) + array( 'source' => null );
		}
		if ( array() !== $rows ) {
			throw new OperationException( 'ppaccess_import_rows_and_source', __( 'Send rows or a source, not both.', 'paywallproject' ), 400 );
		}
		return $container->get( DirectImport::class )->preview(
			$source,
			(string) ( $input['cursor'] ?? '' ),
			(int) ( $input['limit'] ?? DirectImport::MAX_LIMIT ),
			(array) ( $input['plan_map'] ?? array() ),
			(array) ( $input['status_map'] ?? array() ),
			$actor
		);
	}

	/**
	 * Run a service call and shape its failure.
	 *
	 * @param Closure $call `fn(): array`, may throw OperationException.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function run( Closure $call ): array|WP_Error {
		try {
			return $call();
		} catch ( AuditUnavailableException $e ) {
			$e = AuditUnavailableException::for_staff();
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		}
	}
}
