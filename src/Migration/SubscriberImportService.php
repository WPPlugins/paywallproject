<?php
/**
 * Preview and apply a batch of imported subscribers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Abilities\SubscriberAbilities;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\QuoteStore;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_User;

/**
 * Plans an import of subscriber rows, then applies exactly that plan.
 *
 * The preview checks every row here and, read-only, in Stripe, and stores the
 * rows it would write behind a token. The import takes the token once, writes
 * those rows through SubscriberImporter, and keeps the results for a day so a
 * retry with the same token gets the same answer instead of a second import.
 * Neither calls Stripe to change anything: import() makes no Stripe call at
 * all, and an import sends no email.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberImportService {

	public const MAX_ROWS = 500;

	public const MAX_STRIPE_ROWS = 100;

	public const TOKEN_TTL = 30 * MINUTE_IN_SECONDS;

	public const RECEIPT_TTL = DAY_IN_SECONDS;

	public const SOURCE = 'mcp_import';

	public const STATUSES = array(
		Subscriber::STATUS_ACTIVE,
		Subscriber::STATUS_TRIALING,
		Subscriber::STATUS_PENDING_CANCEL,
		Subscriber::STATUS_PAST_DUE,
		Subscriber::STATUS_CANCELED,
		Subscriber::STATUS_EXPIRED,
		Subscriber::STATUS_PENDING,
	);

	private const OPERATION = 'import_subscribers';

	private const RECEIPT_PREFIX = 'ppaccess_import_receipt_';

	private const RATE_LIMIT_RETRIES = 3;

	private const STRIPE_FAILURES_BEFORE_GIVING_UP = 3;

	private const RUNNING = array( 'active', 'trialing', 'past_due', 'unpaid' );

	private const ENDED = array( 'canceled', 'incomplete_expired' );

	private const GIVES_ACCESS = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL );

	/**
	 * Consecutive Stripe reads that got no answer in this preview.
	 *
	 * @var int
	 */
	private int $stripe_failures = 0;

	/**
	 * @param StripeGateway      $stripe   Stripe, read only.
	 * @param LevelRepository    $levels   Levels.
	 * @param SubscriberImporter $importer Row writer.
	 * @param QuoteStore         $quotes   Token store.
	 * @param AuditLog           $audit    Audit log.
	 * @param Closure|null       $pause    `fn( int $milliseconds ): void`. Tests pass one that does not sleep.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly LevelRepository $levels,
		private readonly SubscriberImporter $importer,
		private readonly QuoteStore $quotes,
		private readonly AuditLog $audit,
		private readonly ?Closure $pause = null
	) {}

	/**
	 * Plan an import. Changes nothing here or in Stripe.
	 *
	 * @param array<int,mixed> $rows  Rows as the tool takes them.
	 * @param ActorContext     $actor Who previews; only they can import the token.
	 * @return array<string,mixed> import_token, expires_at, stripe_mode, totals, rows, message.
	 * @throws OperationException When the batch is empty or too big, or the token cannot be stored.
	 */
	public function preview( array $rows, ActorContext $actor ): array {
		$rows = array_values( $rows );
		if ( array() === $rows ) {
			throw new OperationException( 'ppaccess_import_empty', __( 'Send at least one row.', 'paywallproject' ), 400 );
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			/* translators: %d: most rows per call. */
			throw new OperationException( 'ppaccess_import_too_many_rows', sprintf( __( 'Send at most %d rows per preview. Split the file into batches.', 'paywallproject' ), self::MAX_ROWS ), 400 );
		}

		$stripe_on = $this->stripe->is_configured();
		$seen      = array(
			'email'        => array(),
			'customer'     => array(),
			'subscription' => array(),
		);
		$plans     = array();
		foreach ( $rows as $index => $input ) {
			$plans[] = $this->plan_local( (int) $index, is_array( $input ) ? $input : array(), $seen );
		}

		$lookups = count( array_filter( $plans, static fn( array $plan ): bool => 'skip' !== $plan['action'] && self::has_stripe_ids( $plan['row'] ) ) );
		if ( $stripe_on && $lookups > self::MAX_STRIPE_ROWS ) {
			throw new OperationException(
				'ppaccess_import_too_many_stripe_rows',
				/* translators: 1: rows with Stripe IDs, 2: most per call. */
				sprintf( __( 'This batch has %1$d rows with Stripe IDs. Each one is checked in Stripe, so send at most %2$d of them per preview.', 'paywallproject' ), $lookups, self::MAX_STRIPE_ROWS ),
				400
			);
		}

		$this->stripe_failures = 0;
		foreach ( $plans as &$plan ) {
			if ( 'skip' !== $plan['action'] ) {
				$this->plan_stripe( $plan, $stripe_on, $seen );
			}
			if ( 'skip' !== $plan['action'] ) {
				$this->finish_plan( $plan );
			}
		}
		unset( $plan );

		$mode   = $this->stripe->mode();
		$totals = self::totals( $plans, array( 'create', 'update', 'skip' ) );
		$todo   = array_values( array_filter( $plans, static fn( array $plan ): bool => 'skip' !== $plan['action'] ) );
		$token  = null;
		if ( array() !== $todo ) {
			try {
				$token = $this->quotes->put(
					0,
					array(
						'operation'     => self::OPERATION,
						'actor_user_id' => $actor->user_id,
						'rows'          => array_map( static fn( array $plan ): array => array_intersect_key( $plan, array_flip( array( 'index', 'ref', 'action', 'user_id', 'row', 'warnings', 'stripe_fix', 'details' ) ) ), $todo ),
					),
					array( 'totals' => $totals ),
					$mode,
					time(),
					self::TOKEN_TTL
				);
			} catch ( \RuntimeException $e ) {
				throw new OperationException( 'ppaccess_import_token_unavailable', __( 'The preview could not be saved, so there is nothing to import. Try again.', 'paywallproject' ), 500 );
			}
		}

		return array(
			'import_token' => $token,
			'expires_at'   => null === $token ? null : gmdate( 'c', time() + self::TOKEN_TTL ),
			'stripe_mode'  => $mode,
			'totals'       => $totals,
			'rows'         => array_map( self::public_plan( ... ), $plans ),
			'message'      => null === $token
				? __( 'Nothing to import: every row is skipped. Each row says why.', 'paywallproject' )
				: sprintf(
					/* translators: 1: rows to create, 2: rows to update, 3: rows skipped, 4: minutes the token lasts. */
					__( 'Would create %1$d and update %2$d subscribers, and skip %3$d rows. Nothing is charged or changed in Stripe, and no email is sent. Show this to the person, then pass import_token to import-subscribers within %4$d minutes.', 'paywallproject' ),
					$totals['create'],
					$totals['update'],
					$totals['skip'],
					(int) ( self::TOKEN_TTL / MINUTE_IN_SECONDS )
				),
		);
	}

	/**
	 * Apply the rows a preview stored behind a token. A repeat call with the
	 * same token returns the first call's results and writes nothing.
	 *
	 * @param string       $token Token from preview().
	 * @param ActorContext $actor Who imports; must be who previewed.
	 * @return array<string,mixed> replayed, stripe_mode, totals, rows, message.
	 * @throws OperationException When the token is unknown, expired, someone else's, or stale, or the import is still running.
	 */
	public function import( string $token, ActorContext $actor ): array {
		$receipt = self::RECEIPT_PREFIX . md5( $token );
		$invalid = new OperationException( 'ppaccess_import_token_invalid', __( 'This import_token is unknown, expired, or from another person. Preview the rows again.', 'paywallproject' ), 409 );
		$quote   = $this->quotes->peek( $token );
		if ( null === $quote ) {
			return $this->replay( $receipt, $actor ) ?? throw $invalid;
		}
		$inputs = (array) ( $quote['inputs'] ?? array() );
		if ( self::OPERATION !== ( $inputs['operation'] ?? '' ) || (int) ( $inputs['actor_user_id'] ?? -1 ) !== $actor->user_id ) {
			throw $invalid;
		}
		$mode = $this->stripe->mode();
		if ( (string) ( $quote['stripe_mode'] ?? '' ) !== $mode ) {
			throw new OperationException( 'ppaccess_import_token_stale', __( 'The Stripe mode changed after the preview. Preview the rows again.', 'paywallproject' ), 409 );
		}
		if ( null === $this->quotes->take( $token ) ) {
			return $this->replay( $receipt, $actor ) ?? throw new OperationException( 'ppaccess_import_running', __( 'This import is already running. Call import-subscribers again with the same import_token in a minute to get its results.', 'paywallproject' ), 409 );
		}

		$results   = array();
		$audit_off = false;
		$import_id = substr( md5( $token ), 0, 12 );
		foreach ( (array) ( $inputs['rows'] ?? array() ) as $planned ) {
			$planned = (array) $planned;
			if ( $audit_off ) {
				$results[] = self::result( $planned, 'skipped', null, 'audit_unavailable', __( 'The audit log could not record this row, so it was not imported. Preview it again later.', 'paywallproject' ) );
				continue;
			}
			try {
				$results[] = $this->apply( $planned, $actor, $mode, $import_id );
			} catch ( AuditUnavailableException $e ) {
				$audit_off = true;
				$results[] = self::result( $planned, 'skipped', null, 'audit_unavailable', __( 'The audit log could not record this row, so it was not imported. Preview it again later.', 'paywallproject' ) );
			}
		}

		$totals = self::totals( $results, array( 'created', 'updated', 'skipped' ) );
		$result = array(
			'replayed'    => false,
			'stripe_mode' => $mode,
			'totals'      => $totals,
			'rows'        => $results,
			'message'     => sprintf(
				/* translators: 1: created, 2: updated, 3: skipped. */
				__( 'Created %1$d and updated %2$d subscribers, and skipped %3$d rows. Nothing was charged or changed in Stripe, and no email was sent.', 'paywallproject' ),
				$totals['created'],
				$totals['updated'],
				$totals['skipped']
			),
		);
		set_transient(
			$receipt,
			array(
				'actor_user_id' => $actor->user_id,
				'result'        => $result,
			),
			self::RECEIPT_TTL
		);
		return $result;
	}

	/**
	 * The stored result of an import this person already ran with this token.
	 *
	 * @param string       $receipt Transient name.
	 * @param ActorContext $actor   Caller.
	 * @return array<string,mixed>|null
	 */
	private function replay( string $receipt, ActorContext $actor ): ?array {
		$stored = get_transient( $receipt );
		if ( ! is_array( $stored ) || (int) ( $stored['actor_user_id'] ?? -1 ) !== $actor->user_id || ! is_array( $stored['result'] ?? null ) ) {
			return null;
		}
		$result             = $stored['result'];
		$result['replayed'] = true;
		$result['message']  = __( 'This import already ran. These are its results; nothing was written again.', 'paywallproject' ) . ' ' . (string) ( $result['message'] ?? '' );
		return $result;
	}

	/**
	 * Write one planned row, under its own audit row.
	 *
	 * @param array<string,mixed> $planned   Planned row from the token.
	 * @param ActorContext        $actor     Who imports.
	 * @param string              $mode      Stripe mode.
	 * @param string              $import_id Short ID shared by the batch's audit rows.
	 * @return array<string,mixed>
	 * @throws AuditUnavailableException When the audit log cannot open a row.
	 */
	private function apply( array $planned, ActorContext $actor, string $mode, string $import_id ): array {
		$row      = (array) $planned['row'];
		$existing = get_user_by( 'email', (string) $row['email'] );
		$target   = $existing instanceof WP_User ? (int) $existing->ID : null;
		$changed  = __( 'This account changed after the preview. Preview this row again.', 'paywallproject' );
		if ( 'update' === $planned['action'] && $target !== (int) $planned['user_id'] ) {
			return self::result( $planned, 'skipped', $target, 'changed_since_preview', $changed );
		}
		if ( 'create' === $planned['action'] && null !== $target ) {
			return self::result( $planned, 'skipped', $target, 'changed_since_preview', __( 'An account with this email appeared after the preview. Preview this row again.', 'paywallproject' ) );
		}
		if ( $existing instanceof WP_User && SubscriberAbilities::is_staff( $existing ) ) {
			return self::result( $planned, 'skipped', $target, 'staff_account', __( 'This email belongs to a staff account, which cannot become a subscriber here.', 'paywallproject' ) );
		}
		foreach ( array(
			'customer_id'     => Subscriber::META_CUSTOMER_ID,
			'subscription_id' => Subscriber::META_SUBSCRIPTION,
		) as $field => $meta_key ) {
			$owner = self::owner( $meta_key, (string) ( $row[ $field ] ?? '' ), $target );
			if ( null !== $owner ) {
				/* translators: 1: Stripe ID, 2: user ID. */
				return self::result( $planned, 'skipped', $target, $field . '_linked_elsewhere', sprintf( __( '%1$s was linked to user %2$d after the preview, so this row was not imported.', 'paywallproject' ), (string) $row[ $field ], $owner ) );
			}
		}

		$key = $this->audit->begin(
			$actor,
			'subscriber',
			(string) ( $target ?? 0 ),
			array( 'import_id' => $import_id ) + array_intersect_key( $row, array_flip( array( 'email', 'level_id', 'status', 'expires', 'customer_id', 'subscription_id', 'gateway', 'resubscribe' ) ) ) + array( 'action' => $planned['action'] ),
			$mode
		);
		try {
			if ( null === $target ) {
				$account = $this->importer->ensure_user( (string) $row['email'] );
				if ( is_wp_error( $account ) ) {
					$this->audit->fail( $key, $account->get_error_message() );
					return self::result( $planned, 'skipped', null, 'user_not_created', $account->get_error_message() );
				}
				$target = $account['user_id'];
				$this->retarget( $key, $target );
			}
			$this->importer->write( $target, $row, self::SOURCE );
		} catch ( AuditUnavailableException $e ) {
			throw $e;
		} catch ( Throwable $e ) {
			$this->audit->fail( $key, $e->getMessage() );
			return self::result( $planned, 'skipped', $target, 'write_failed', $e->getMessage() );
		}
		$this->audit->succeed( $key, array_values( array_filter( array( (string) ( $row['customer_id'] ?? '' ), (string) ( $row['subscription_id'] ?? '' ) ) ) ), 'Imported here only. Nothing changed in Stripe.' );

		$details = (array) ( $planned['details'] ?? array() );
		$message = match ( true ) {
			'create' === $planned['action'] => __( 'Account created. No email was sent.', 'paywallproject' ),
			array() === $details            => __( 'Account updated. No email was sent.', 'paywallproject' ),
			/* translators: %s: each change, such as "Changes status: expired → active", joined by ". ". */
			default                         => sprintf( __( 'Account updated. %s. No email was sent.', 'paywallproject' ), implode( '. ', $details ) ),
		};
		$result = self::result( $planned, 'create' === $planned['action'] ? 'created' : 'updated', $target, null, $message );
		$fix    = (array) ( $planned['stripe_fix'] ?? array() );
		if ( array() !== $fix ) {
			$result['stripe_action_needed'] = sprintf(
				/* translators: 1: subscription ID, 2: user ID, 3: level ID. */
				__( 'In Stripe, set the metadata of subscription %1$s to user_id = %2$d and level_id = %3$d. Until then, renewals and cancellations for it can update the wrong account or level here.', 'paywallproject' ),
				(string) $fix['subscription_id'],
				$target,
				(int) ( $row['level_id'] ?? $fix['level_id'] ?? 0 )
			);
		}
		return $result;
	}

	/**
	 * Point an audit row at a new account, or remove the account when the
	 * row cannot be updated, so nothing is written unrecorded.
	 *
	 * @param string $key     Audit key.
	 * @param int    $user_id New account.
	 * @return void
	 * @throws AuditUnavailableException When the audit row cannot be updated.
	 */
	private function retarget( string $key, int $user_id ): void {
		try {
			$this->audit->retarget( $key, (string) $user_id );
		} catch ( AuditUnavailableException $e ) {
			$this->audit->fail( $key, $e->getMessage() );
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			wp_delete_user( $user_id );
			throw $e;
		}
	}

	/**
	 * Read a row and check it against this site, without Stripe.
	 *
	 * @param int                             $index Row position.
	 * @param array<string,mixed>             $input Row as given.
	 * @param array<string,array<string,int>> $seen  Values earlier rows claimed, by kind.
	 * @return array<string,mixed> The plan.
	 */
	private function plan_local( int $index, array $input, array &$seen ): array {
		$email = trim( (string) ( $input['email'] ?? '' ) );
		$plan  = array(
			'index'       => $index,
			'ref'         => substr( sanitize_text_field( (string) ( $input['ref'] ?? '' ) ), 0, 100 ),
			'email'       => $email,
			'action'      => 'skip',
			'user_id'     => null,
			'skip_reason' => null,
			'message'     => '',
			'warnings'    => array(),
			'changes'     => array(),
			'details'     => array(),
			'row'         => array( 'email' => $email ),
			'stripe'      => null,
			'stripe_fix'  => array(),
		);
		$skip  = static function ( string $reason, string $message ) use ( &$plan ): array {
			$plan['skip_reason'] = $reason;
			$plan['message']     = $message;
			return $plan;
		};

		if ( '' === $email || sanitize_email( $email ) !== $email || ! is_email( $email ) ) {
			return $skip( 'bad_email', __( 'The email is missing or not valid.', 'paywallproject' ) );
		}
		$email_key = strtolower( $email );
		if ( isset( $seen['email'][ $email_key ] ) ) {
			/* translators: %d: earlier row index. */
			return $skip( 'duplicate_in_batch', sprintf( __( 'Row %d already has this email.', 'paywallproject' ), $seen['email'][ $email_key ] ) );
		}
		$seen['email'][ $email_key ] = $index;

		$row = self::read_row( $input, $email );
		if ( is_string( $row ) ) {
			list( $reason, $message ) = explode( '|', $row, 2 );
			return $skip( $reason, $message );
		}
		$level = $this->level( $input );
		if ( false === $level ) {
			/* translators: %s: level as given. */
			return $skip( 'unknown_level', sprintf( __( 'No level has the slug or ID "%s". list-levels shows the levels.', 'paywallproject' ), (string) ( $input['level'] ?? $input['level_id'] ?? '' ) ) );
		}
		$row['level_id']    = null === $level ? null : $level['id'];
		$plan['level_slug'] = null === $level ? null : $level['slug'];
		$plan['row']        = $row;

		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof WP_User ) {
			if ( SubscriberAbilities::is_staff( $existing ) ) {
				return $skip( 'staff_account', __( 'This email belongs to a staff account, which cannot become a subscriber here.', 'paywallproject' ) );
			}
			$plan['user_id'] = (int) $existing->ID;
		}

		foreach ( array(
			'customer_id'     => array( 'customer', Subscriber::META_CUSTOMER_ID ),
			'subscription_id' => array( 'subscription', Subscriber::META_SUBSCRIPTION ),
		) as $field => list( $kind, $meta_key ) ) {
			$id = (string) ( $row[ $field ] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $seen[ $kind ][ $id ] ) ) {
				/* translators: 1: Stripe ID, 2: earlier row index. */
				return $skip( 'duplicate_in_batch', sprintf( __( 'Row %2$d already links %1$s.', 'paywallproject' ), $id, $seen[ $kind ][ $id ] ) );
			}
			$owner = self::owner( $meta_key, $id, $plan['user_id'] );
			if ( null !== $owner ) {
				/* translators: 1: Stripe ID, 2: user ID. */
				return $skip( $field . '_linked_elsewhere', sprintf( __( '%1$s is already linked to user %2$d here. Unlink it there first, or leave it out of this row.', 'paywallproject' ), $id, $owner ) );
			}
			$seen[ $kind ][ $id ] = $index;
		}

		$plan['action'] = null === $plan['user_id'] ? 'create' : 'update';
		return $plan;
	}

	/**
	 * Check a row's Stripe IDs, read only, and fill in the subscription when
	 * only the customer is given.
	 *
	 * @param array<string,mixed>             $plan      The plan, changed in place.
	 * @param bool                            $stripe_on Whether Stripe is configured.
	 * @param array<string,array<string,int>> $seen      Values earlier rows claimed.
	 * @return void
	 */
	private function plan_stripe( array &$plan, bool $stripe_on, array &$seen ): void {
		$row = &$plan['row'];
		if ( ! self::has_stripe_ids( $row ) ) {
			return;
		}
		if ( ! $stripe_on ) {
			self::warn( $plan, 'stripe_not_checked', __( 'Stripe is not configured, so these Stripe IDs were not checked, and no subscription was looked up for a customer.', 'paywallproject' ) );
			return;
		}
		$skip = static function ( string $reason, string $message ) use ( &$plan ): void {
			$plan['action']      = 'skip';
			$plan['skip_reason'] = $reason;
			$plan['message']     = $message;
		};
		$mode = $this->stripe->mode();

		if ( str_starts_with( (string) ( $row['subscription_id'] ?? '' ), 'sub_' ) ) {
			$subscription = $this->stripe_get( 'subscriptions/' . rawurlencode( (string) $row['subscription_id'] ), array() );
			if ( self::missing( $subscription ) ) {
				/* translators: 1: subscription ID, 2: test or live. */
				$skip( 'stripe_subscription_not_found', sprintf( __( 'Stripe in %2$s mode has no subscription %1$s.', 'paywallproject' ), (string) $row['subscription_id'], $mode ) );
				return;
			}
			if ( self::failed( $subscription ) ) {
				$skip( 'stripe_unavailable', self::stripe_unavailable( $subscription ) );
				return;
			}
			if ( AddOns::is_addon_object( $subscription ) ) {
				/* translators: %s: subscription ID. */
				$skip( 'stripe_subscription_is_addon', sprintf( __( 'Stripe subscription %s bills an add-on, not a plan. Pass the reader\'s plan subscription instead.', 'paywallproject' ), (string) $row['subscription_id'] ) );
				return;
			}
			$owner = self::customer_of( $subscription );
			if ( isset( $row['customer_id'] ) && '' !== $owner && $owner !== $row['customer_id'] ) {
				/* translators: 1: subscription ID, 2: its customer, 3: the row's customer. */
				$skip( 'stripe_customer_mismatch', sprintf( __( 'Stripe subscription %1$s bills customer %2$s, not %3$s.', 'paywallproject' ), (string) $row['subscription_id'], $owner, (string) $row['customer_id'] ) );
				return;
			}
			if ( ! isset( $row['customer_id'] ) && '' !== $owner ) {
				$customer_owner = self::owner( Subscriber::META_CUSTOMER_ID, $owner, $plan['user_id'] );
				if ( null !== $customer_owner ) {
					/* translators: 1: Stripe ID, 2: user ID. */
					$skip( 'customer_id_linked_elsewhere', sprintf( __( '%1$s is already linked to user %2$d here. Unlink it there first, or leave it out of this row.', 'paywallproject' ), $owner, $customer_owner ) );
					return;
				}
				$row['customer_id'] = $owner;
			}
			$this->check_subscription( $plan, $subscription, 'subscription_id' );
			return;
		}

		$customer      = (string) $row['customer_id'];
		$query         = array(
			'customer' => $customer,
			'status'   => 'all',
			'limit'    => 10,
		);
		$subscriptions = array();
		do {
			$list = $this->stripe_get( 'subscriptions', $query );
			if ( self::missing( $list ) ) {
				/* translators: 1: customer ID, 2: test or live. */
				$skip( 'stripe_customer_not_found', sprintf( __( 'Stripe in %2$s mode has no customer %1$s.', 'paywallproject' ), $customer, $mode ) );
				return;
			}
			if ( self::failed( $list ) ) {
				$skip( 'stripe_unavailable', self::stripe_unavailable( $list ) );
				return;
			}
			$page          = array_values( array_filter( (array) ( $list['data'] ?? array() ), 'is_array' ) );
			$subscriptions = array_values( array_filter( $page, static fn( array $sub ): bool => ! AddOns::is_addon_object( $sub ) ) );
			// The cursor comes from the raw page: newer add-ons can fill a
			// whole page and hide the plan behind it.
			$last                    = array() !== $page ? (string) ( end( $page )['id'] ?? '' ) : '';
			$query['starting_after'] = $last;
		} while ( array() === $subscriptions && ! empty( $list['has_more'] ) && '' !== $last );
		if ( array() === $subscriptions ) {
			$record = $this->stripe_get( 'customers/' . rawurlencode( $customer ), array() );
			if ( self::missing( $record ) || ! empty( $record['deleted'] ) ) {
				/* translators: 1: customer ID, 2: test or live. */
				$skip( 'stripe_customer_not_found', sprintf( __( 'Stripe in %2$s mode has no customer %1$s.', 'paywallproject' ), $customer, $mode ) );
				return;
			}
			if ( self::failed( $record ) ) {
				$skip( 'stripe_unavailable', self::stripe_unavailable( $record ) );
				return;
			}
			self::warn( $plan, 'no_stripe_subscription', __( 'This Stripe customer has no subscription, so only the customer is linked. Renewals cannot reach this reader until a subscription is added.', 'paywallproject' ) );
			$plan['stripe'] = array(
				'checked'  => true,
				'found_by' => 'customer_id',
			);
			return;
		}
		$running = array_values( array_filter( $subscriptions, static fn( array $sub ): bool => in_array( (string) ( $sub['status'] ?? '' ), self::RUNNING, true ) ) );
		$chosen  = $running[0] ?? $subscriptions[0];
		$id      = (string) ( $chosen['id'] ?? '' );
		if ( count( $running ) > 1 ) {
			/* translators: 1: count, 2: subscription ID. */
			self::warn( $plan, 'several_subscriptions', sprintf( __( 'This customer has %1$d running subscriptions in Stripe. The newest, %2$s, is linked. Pass subscription_id to pick another.', 'paywallproject' ), count( $running ), $id ) );
		}
		if ( isset( $seen['subscription'][ $id ] ) ) {
			/* translators: 1: Stripe ID, 2: earlier row index. */
			$skip( 'duplicate_in_batch', sprintf( __( 'Row %2$d already links %1$s.', 'paywallproject' ), $id, $seen['subscription'][ $id ] ) );
			return;
		}
		$owner = self::owner( Subscriber::META_SUBSCRIPTION, $id, $plan['user_id'] );
		if ( null !== $owner ) {
			/* translators: 1: Stripe ID, 2: user ID. */
			$skip( 'subscription_id_linked_elsewhere', sprintf( __( 'This customer\'s subscription %1$s is already linked to user %2$d here.', 'paywallproject' ), $id, $owner ) );
			return;
		}
		$seen['subscription'][ $id ] = $plan['index'];
		$row['subscription_id']      = $id;
		$this->check_subscription( $plan, $chosen, 'customer_id' );
	}

	/**
	 * Warn about a subscription whose metadata or status disagrees with the row.
	 *
	 * Stripe webhooks find the reader by the subscription's metadata user_id
	 * before its customer, and move the reader to its metadata level_id at
	 * each renewal. A subscription made by another plugin may carry that
	 * plugin's IDs.
	 *
	 * @param array<string,mixed> $plan         The plan, changed in place.
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @param string              $found_by     `subscription_id` or `customer_id`.
	 * @return void
	 */
	private function check_subscription( array &$plan, array $subscription, string $found_by ): void {
		$id         = (string) ( $subscription['id'] ?? '' );
		$status     = (string) ( $subscription['status'] ?? '' );
		$metadata   = is_array( $subscription['metadata'] ?? null ) ? $subscription['metadata'] : array();
		$meta_user  = trim( (string) ( $metadata['user_id'] ?? '' ) );
		$meta_level = (int) ( $metadata['level_id'] ?? 0 );
		$row_level  = $plan['row']['level_id'] ?? null;

		$plan['stripe'] = array(
			'checked'             => true,
			'found_by'            => $found_by,
			'subscription_status' => $status,
			'metadata_user_id'    => '' !== $meta_user ? $meta_user : null,
			'metadata_level_id'   => $meta_level > 0 ? $meta_level : null,
		);

		$user_conflict = '' !== $meta_user && ( null === $plan['user_id'] || (string) $plan['user_id'] !== $meta_user );
		if ( $user_conflict ) {
			$holder = ctype_digit( $meta_user ) ? get_user_by( 'id', (int) $meta_user ) : false;
			self::warn(
				$plan,
				'stripe_metadata_user_id',
				$holder instanceof WP_User
					/* translators: 1: subscription ID, 2: user ID in its metadata, 3: that user's email. */
					? sprintf( __( 'Stripe subscription %1$s has metadata user_id %2$s, which is %3$s on this site. Stripe renewals and cancellations for it will update that account, not this reader, until you change the metadata in Stripe. The import result gives the value to set.', 'paywallproject' ), $id, $meta_user, (string) $holder->user_email )
					/* translators: 1: subscription ID, 2: user ID in its metadata. */
					: sprintf( __( 'Stripe subscription %1$s has metadata user_id %2$s, probably from the old system, and no account here has that ID. Stripe renewals and cancellations for it will not reach this reader until you change the metadata in Stripe. The import result gives the value to set.', 'paywallproject' ), $id, $meta_user )
			);
		}
		$level_conflict = false;
		if ( $meta_level > 0 ) {
			$meta_level_here = $this->levels->find( $meta_level );
			if ( null === $meta_level_here ) {
				$level_conflict = true;
				/* translators: 1: subscription ID, 2: level ID in its metadata. */
				self::warn( $plan, 'stripe_metadata_level_id', sprintf( __( 'Stripe subscription %1$s has metadata level_id %2$d, and no level here has that ID. At each renewal this site moves the reader to that level, which gives no access, until you change the metadata in Stripe.', 'paywallproject' ), $id, $meta_level ) );
			} elseif ( null !== $row_level && $meta_level !== (int) $row_level ) {
				$level_conflict = true;
				/* translators: 1: subscription ID, 2: level ID in its metadata, 3: that level's name, 4: the row's level ID. */
				self::warn( $plan, 'stripe_metadata_level_id', sprintf( __( 'Stripe subscription %1$s has metadata level_id %2$d (%3$s). At each renewal this site moves the reader to that level instead of level %4$d, until you change the metadata in Stripe.', 'paywallproject' ), $id, $meta_level, $meta_level_here->name, (int) $row_level ) );
			}
		}
		if ( $user_conflict || $level_conflict ) {
			$plan['stripe_fix'] = array(
				'subscription_id' => $id,
				'level_id'        => $row_level ?? $meta_level,
			);
		}
		if ( in_array( $status, self::ENDED, true ) && in_array( (string) ( $plan['row']['status'] ?? '' ), self::GIVES_ACCESS, true ) ) {
			/* translators: 1: subscription ID, 2: its Stripe status, 3: the row's status. */
			self::warn( $plan, 'stripe_subscription_ended', sprintf( __( 'Stripe subscription %1$s is %2$s, but the row\'s status is %3$s. Nothing will renew it.', 'paywallproject' ), $id, $status, (string) $plan['row']['status'] ) );
		}
	}

	/**
	 * Fill in the gateway, add warnings, and turn an update that changes
	 * nothing into a skip.
	 *
	 * @param array<string,mixed> $plan The plan, changed in place.
	 * @return void
	 */
	private function finish_plan( array &$plan ): void {
		$row = &$plan['row'];
		if ( ! isset( $row['gateway'] ) && self::has_stripe_ids( $row ) ) {
			$row['gateway'] = 'stripe';
		}
		if ( null !== ( $row['note'] ?? null ) ) {
			self::warn( $plan, 'source_note', (string) $row['note'] );
		}
		if ( ! empty( $row['resubscribe'] ) ) {
			self::warn( $plan, 'resubscribe_needed', __( 'The old system keeps this reader\'s billing, so it can\'t move here. They keep access until their end date and need to subscribe again here before then. While they have no subscription here, the renewal reminder email (if it is on) reminds them before that date.', 'paywallproject' ) );
		}
		$subscription_here = 'update' === $plan['action'] && '' !== (string) get_user_meta( (int) $plan['user_id'], Subscriber::META_SUBSCRIPTION, true );
		if ( 'stripe' === ( $row['gateway'] ?? null ) && ! isset( $row['subscription_id'] ) && ! $subscription_here && ! in_array( 'no_stripe_subscription', array_column( $plan['warnings'], 'code' ), true ) ) {
			self::warn( $plan, 'stripe_no_subscription', __( 'This reader pays through Stripe, but the row has no subscription_id, so Stripe renewals will not extend their access here. Add their subscription ID (sub_…), or a customer_id that has a running subscription.', 'paywallproject' ) );
		}
		if ( 'create' === $plan['action'] ) {
			if ( null === ( $row['level_id'] ?? null ) ) {
				self::warn( $plan, 'no_level', __( 'The row has no level, so the new account gets no access.', 'paywallproject' ) );
			}
			if ( null === ( $row['status'] ?? null ) ) {
				self::warn( $plan, 'no_status', __( 'The row has no status, so the new account gets no access. Map the old system\'s status to one of the allowed values.', 'paywallproject' ) );
			}
			$plan['message'] = __( 'Creates an account with a random password. No email is sent; the reader can sign in with a magic link or reset the password.', 'paywallproject' );
			return;
		}

		$user_id = (int) $plan['user_id'];
		$current = array(
			'level_id'        => (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ),
			'status'          => (string) get_user_meta( $user_id, Subscriber::META_STATUS, true ),
			'expires'         => (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true ),
			'customer_id'     => (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true ),
			'subscription_id' => (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true ),
			'gateway'         => (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true ),
			'first_name'      => (string) get_user_meta( $user_id, 'first_name', true ),
			'last_name'       => (string) get_user_meta( $user_id, 'last_name', true ),
			'phone'           => (string) get_user_meta( $user_id, '_ppaccess_phone', true ),
		);
		foreach ( $current as $field => $value ) {
			if ( isset( $row[ $field ] ) && $row[ $field ] !== $value ) {
				$plan['changes'][] = $field;
				$plan['details'][] = self::change_note( self::field_label( $field ), $this->shown( $field, $value ), $this->shown( $field, $row[ $field ] ) );
			}
		}
		$stored   = get_user_meta( $user_id, SubscriberAdminService::META_SHIPPING, true );
		$shipping = SubscriberImporter::shipping_changes( is_array( $stored ) ? $stored : array(), (array) ( $row['shipping'] ?? array() ) );
		if ( array() !== $shipping ) {
			$plan['changes'][] = 'shipping';
			foreach ( $shipping as $line => $change ) {
				$plan['details'][] = self::change_note( self::field_label( 'shipping_' . $line ), $change['old'], $change['new'] );
			}
		}
		if ( ! empty( $row['resubscribe'] ) && '' === (string) get_user_meta( $user_id, SubscriberImporter::META_RESUBSCRIBE, true ) ) {
			$plan['changes'][] = 'resubscribe';
			$plan['details'][] = __( 'Marks the reader to subscribe again here', 'paywallproject' );
		}
		foreach ( array( 'customer_id', 'subscription_id' ) as $field ) {
			if ( in_array( $field, $plan['changes'], true ) && '' !== $current[ $field ] ) {
				/* translators: 1: old Stripe ID, 2: new Stripe ID. */
				self::warn( $plan, 'replaces_stripe_id', sprintf( __( 'Replaces %1$s on this account with %2$s.', 'paywallproject' ), $current[ $field ], (string) $row[ $field ] ) );
			}
		}
		if ( array() === $plan['changes'] ) {
			$plan['action']      = 'skip';
			$plan['skip_reason'] = 'unchanged';
			/* translators: %d: user ID. */
			$plan['message'] = sprintf( __( 'User %d already has these values. Nothing to change.', 'paywallproject' ), $user_id );
			return;
		}
		/* translators: 1: user ID, 2: each change, such as "Changes status: expired → active", joined by ". ". */
		$plan['message'] = sprintf( __( 'Updates user %1$d. %2$s. No email is sent.', 'paywallproject' ), $user_id, implode( '. ', $plan['details'] ) );
	}

	/**
	 * One change as the preview and report show it.
	 *
	 * @param string $label  Field, such as "shipping postal code".
	 * @param string $before Value now, or '' when there is none.
	 * @param string $after  Value the row writes.
	 * @return string
	 */
	private static function change_note( string $label, string $before, string $after ): string {
		return '' === $before
			/* translators: 1: field, 2: new value. */
			? sprintf( __( 'Adds %1$s: %2$s', 'paywallproject' ), $label, $after )
			/* translators: 1: field, 2: value now, 3: new value. */
			: sprintf( __( 'Changes %1$s: %2$s → %3$s', 'paywallproject' ), $label, $before, $after );
	}

	/**
	 * A field's name in a change note.
	 *
	 * @param string $field Row field, or shipping_<line>.
	 * @return string
	 */
	private static function field_label( string $field ): string {
		$labels = array(
			'level_id'             => __( 'level', 'paywallproject' ),
			'status'               => __( 'status', 'paywallproject' ),
			'expires'              => __( 'end date', 'paywallproject' ),
			'customer_id'          => __( 'Stripe customer', 'paywallproject' ),
			'subscription_id'      => __( 'subscription', 'paywallproject' ),
			'gateway'              => __( 'gateway', 'paywallproject' ),
			'first_name'           => __( 'first name', 'paywallproject' ),
			'last_name'            => __( 'last name', 'paywallproject' ),
			'phone'                => __( 'phone', 'paywallproject' ),
			'shipping_name'        => __( 'shipping name', 'paywallproject' ),
			'shipping_line1'       => __( 'shipping street', 'paywallproject' ),
			'shipping_line2'       => __( 'shipping address line 2', 'paywallproject' ),
			'shipping_city'        => __( 'shipping city', 'paywallproject' ),
			'shipping_state'       => __( 'shipping state', 'paywallproject' ),
			'shipping_postal_code' => __( 'shipping postal code', 'paywallproject' ),
			'shipping_country'     => __( 'shipping country', 'paywallproject' ),
		);
		return $labels[ $field ] ?? $field;
	}

	/**
	 * A field's value in a change note: a level by name, an end date as a
	 * site-time date, and '' for "none".
	 *
	 * @param string $field Row field.
	 * @param mixed  $value Value.
	 * @return string
	 */
	private function shown( string $field, mixed $value ): string {
		if ( 'level_id' === $field ) {
			if ( (int) $value <= 0 ) {
				return '';
			}
			$level = $this->levels->find( (int) $value );
			return null !== $level ? (string) $level->name : (string) (int) $value;
		}
		if ( 'expires' === $field ) {
			return (int) $value > 0 ? wp_date( 'Y-m-d', (int) $value ) : '';
		}
		return (string) $value;
	}

	/**
	 * Read and check a row's fields.
	 *
	 * @param array<string,mixed> $input Row as given.
	 * @param string              $email Checked email.
	 * @return array<string,mixed>|string The row, or `reason|message` when a field is bad.
	 */
	private static function read_row( array $input, string $email ): array|string {
		$text = static function ( string $key ) use ( $input ): ?string {
			$value = sanitize_text_field( (string) ( $input[ $key ] ?? '' ) );
			return '' !== $value ? $value : null;
		};

		$status = $text( 'status' );
		if ( null !== $status ) {
			$status = strtolower( $status );
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				/* translators: 1: status as given, 2: allowed statuses. */
				return 'unknown_status|' . sprintf( __( 'Status "%1$s" is not one of: %2$s.', 'paywallproject' ), $status, implode( ', ', self::STATUSES ) );
			}
		}

		$expires = self::read_expires( $input['expires'] ?? null );
		if ( false === $expires ) {
			return 'bad_expires|' . __( 'Give expires as YYYY-MM-DD (access ends at the end of that day, site time), an ISO 8601 date and time, or a Unix timestamp.', 'paywallproject' );
		}

		$gateway  = sanitize_key( (string) ( $input['gateway'] ?? '' ) );
		$patterns = array(
			'customer_id'     => '/\Acus_\w+\z/',
			// WooCommerce Subscriptions numbers its subscriptions, and its integration stores that number here.
			'subscription_id' => 'woocommerce' === $gateway ? '/\A(sub_\w+|\d+)\z/' : '/\Asub_\w+\z/',
		);
		$ids      = array();
		foreach ( $patterns as $field => $pattern ) {
			$ids[ $field ] = $text( $field );
			if ( null !== $ids[ $field ] && 1 !== preg_match( $pattern, $ids[ $field ] ) ) {
				/* translators: 1: field, 2: value. */
				return 'bad_stripe_id|' . sprintf( __( '%1$s "%2$s" is not a Stripe ID of that kind.', 'paywallproject' ), $field, $ids[ $field ] );
			}
		}

		$shipping = array();
		foreach ( SubscriberImporter::SHIPPING_LINES as $line ) {
			$shipping[ $line ] = (string) ( $input[ 'shipping_' . $line ] ?? '' );
		}
		$note = $text( 'note' );
		return array(
			'email'           => $email,
			'first_name'      => $text( 'first_name' ),
			'last_name'       => $text( 'last_name' ),
			'level_id'        => null,
			'status'          => $status,
			'expires'         => $expires,
			'customer_id'     => $ids['customer_id'],
			'subscription_id' => $ids['subscription_id'],
			'gateway'         => '' !== $gateway ? $gateway : null,
			'shipping'        => SubscriberImporter::shipping( $shipping ),
			'phone'           => $text( 'phone' ),
			'resubscribe'     => in_array( strtolower( trim( (string) ( $input['resubscribe'] ?? '' ) ) ), array( '1', 'true', 'yes' ), true ) || true === ( $input['resubscribe'] ?? null ) ? true : null,
			'note'            => null === $note ? null : mb_substr( $note, 0, 500 ),
		);
	}

	/**
	 * @param mixed $value Expiry as given.
	 * @return int|null|false Unix time, null when not given, false when not readable.
	 */
	private static function read_expires( mixed $value ): int|null|false {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( ctype_digit( $value ) ) {
			return (int) $value > 0 ? (int) $value : false;
		}
		if ( 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $value ) ) {
			try {
				return SubscriberAdminService::parse_expiry( $value );
			} catch ( OperationException $e ) {
				return false;
			}
		}
		$time = strtotime( $value );
		return false !== $time && $time > 0 ? $time : false;
	}

	/**
	 * The level a row names by slug or ID.
	 *
	 * @param array<string,mixed> $input Row as given.
	 * @return array{id:int,slug:string}|null|false Null when not given, false when unknown.
	 */
	private function level( array $input ): array|null|false {
		$given = trim( (string) ( $input['level'] ?? $input['level_id'] ?? '' ) );
		if ( '' === $given ) {
			return null;
		}
		$level = ctype_digit( $given ) ? $this->levels->find( (int) $given ) : $this->levels->find_by_slug( $given );
		if ( null === $level && ctype_digit( $given ) ) {
			$level = $this->levels->find_by_slug( $given );
		}
		return null === $level ? false : array(
			'id'   => (int) $level->id,
			'slug' => (string) $level->slug,
		);
	}

	/**
	 * A Stripe GET that waits and retries when Stripe rate-limits it, and
	 * stops calling Stripe for the rest of the preview after repeated
	 * failures to reach it. Never request_idempotent(), which retries every
	 * error, including a missing object.
	 *
	 * @param string              $endpoint Endpoint.
	 * @param array<string,mixed> $query    Query.
	 * @return array<string,mixed>
	 */
	private function stripe_get( string $endpoint, array $query ): array {
		if ( $this->stripe_failures >= self::STRIPE_FAILURES_BEFORE_GIVING_UP ) {
			return array( 'error' => array( 'message' => __( 'Stripe did not answer several reads in a row, so the rest of this batch was not checked.', 'paywallproject' ) ) );
		}
		for ( $attempt = 0; ; ++$attempt ) {
			$response = $this->stripe->request( 'GET', $endpoint, $query );
			$limited  = 'rate_limit' === (string) ( $response['error']['code'] ?? '' ) || 'rate_limit_error' === (string) ( $response['error']['type'] ?? '' );
			if ( ! $limited || $attempt >= self::RATE_LIMIT_RETRIES ) {
				break;
			}
			$this->pause( 500 * ( 2 ** $attempt ) );
		}
		$unreachable           = array() === $response || ( isset( $response['error'] ) && '' === (string) ( $response['error']['type'] ?? '' ) && '' === (string) ( $response['error']['code'] ?? '' ) );
		$this->stripe_failures = $unreachable ? $this->stripe_failures + 1 : 0;
		return $response;
	}

	/**
	 * @param int $milliseconds How long.
	 * @return void
	 */
	private function pause( int $milliseconds ): void {
		if ( null !== $this->pause ) {
			( $this->pause )( $milliseconds );
			return;
		}
		usleep( $milliseconds * 1000 );
	}

	/**
	 * @param array<string,mixed> $response Stripe response.
	 */
	private static function missing( array $response ): bool {
		return 'resource_missing' === (string) ( $response['error']['code'] ?? '' );
	}

	/**
	 * @param array<string,mixed> $response Stripe response.
	 */
	private static function failed( array $response ): bool {
		return array() === $response || isset( $response['error'] );
	}

	/**
	 * @param array<string,mixed> $response Stripe response.
	 */
	private static function stripe_unavailable( array $response ): string {
		/* translators: %s: Stripe error message. */
		return sprintf( __( 'Stripe could not be read (%s). Preview this row again.', 'paywallproject' ), (string) ( $response['error']['message'] ?? __( 'no answer', 'paywallproject' ) ) );
	}

	/**
	 * @param array<string,mixed> $subscription Stripe subscription.
	 */
	private static function customer_of( array $subscription ): string {
		$customer = $subscription['customer'] ?? '';
		return (string) ( is_array( $customer ) ? ( $customer['id'] ?? '' ) : $customer );
	}

	/**
	 * @param array<string,mixed> $row Row.
	 */
	private static function has_stripe_ids( array $row ): bool {
		return isset( $row['customer_id'] ) || str_starts_with( (string) ( $row['subscription_id'] ?? '' ), 'sub_' );
	}

	/**
	 * Another account this Stripe ID is already linked to.
	 *
	 * @param string   $meta_key Meta key.
	 * @param string   $id       Stripe ID.
	 * @param int|null $user_id  The row's account, if any.
	 * @return int|null
	 */
	private static function owner( string $meta_key, string $id, ?int $user_id ): ?int {
		if ( '' === $id ) {
			return null;
		}
		$owners = array_diff(
			array_map(
				'intval',
				get_users(
					array(
						'meta_key'   => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'fields'     => 'ID',
						'number'     => 2,
					)
				)
			),
			null === $user_id ? array() : array( $user_id )
		);
		return array() === $owners ? null : (int) reset( $owners );
	}

	/**
	 * @param array<string,mixed> $plan    The plan, changed in place.
	 * @param string              $code    Warning code.
	 * @param string              $message What to tell the person.
	 * @return void
	 */
	private static function warn( array &$plan, string $code, string $message ): void {
		$plan['warnings'][] = array(
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $rows Plans or results.
	 * @param string[]                       $keys Actions to count.
	 * @return array<string,int>
	 */
	private static function totals( array $rows, array $keys ): array {
		$totals = array( 'rows' => count( $rows ) ) + array_fill_keys( $keys, 0 );
		foreach ( $rows as $row ) {
			++$totals[ (string) $row['action'] ];
		}
		$totals['warnings'] = array_sum( array_map( static fn( array $row ): int => count( (array) ( $row['warnings'] ?? array() ) ), $rows ) );
		return $totals;
	}

	/**
	 * A plan as the preview shows it.
	 *
	 * @param array<string,mixed> $plan The plan.
	 * @return array<string,mixed>
	 */
	private static function public_plan( array $plan ): array {
		$row     = (array) $plan['row'];
		$expires = $row['expires'] ?? null;
		return array(
			'index'           => $plan['index'],
			'ref'             => $plan['ref'],
			'email'           => $plan['email'],
			'action'          => $plan['action'],
			'user_id'         => $plan['user_id'],
			'skip_reason'     => $plan['skip_reason'],
			'message'         => $plan['message'],
			'warnings'        => $plan['warnings'],
			'changes'         => $plan['changes'],
			'details'         => $plan['details'] ?? array(),
			'level_id'        => $row['level_id'] ?? null,
			'level_slug'      => $plan['level_slug'] ?? null,
			'status'          => $row['status'] ?? null,
			'expires_at'      => null === $expires ? null : gmdate( 'c', (int) $expires ),
			'customer_id'     => $row['customer_id'] ?? null,
			'subscription_id' => $row['subscription_id'] ?? null,
			'gateway'         => $row['gateway'] ?? null,
			'stripe'          => $plan['stripe'],
		);
	}

	/**
	 * One row of an import's results.
	 *
	 * @param array<string,mixed> $planned Planned row.
	 * @param string              $action  created, updated, or skipped.
	 * @param int|null            $user_id Account.
	 * @param string|null         $reason  Why it was skipped.
	 * @param string              $message What happened.
	 * @return array<string,mixed>
	 */
	private static function result( array $planned, string $action, ?int $user_id, ?string $reason, string $message ): array {
		$row = (array) ( $planned['row'] ?? array() );
		return array(
			'index'           => (int) ( $planned['index'] ?? 0 ),
			'ref'             => (string) ( $planned['ref'] ?? '' ),
			'email'           => (string) ( $row['email'] ?? '' ),
			'action'          => $action,
			'user_id'         => $user_id,
			'skip_reason'     => $reason,
			'message'         => $message,
			'warnings'        => (array) ( $planned['warnings'] ?? array() ),
			'customer_id'     => $row['customer_id'] ?? null,
			'subscription_id' => $row['subscription_id'] ?? null,
		);
	}
}
