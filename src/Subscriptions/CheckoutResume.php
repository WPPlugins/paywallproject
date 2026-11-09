<?php
/**
 * Emailed links that let a reader finish a checkout they abandoned.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Token claims and mail limits are single atomic statements; the object cache cannot make them atomic.

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Request;

/**
 * Emailed links that let a reader finish a checkout they abandoned.
 *
 * Checkout creates a `pending_confirmation` account with a random password
 * before the reader pays. A reader who leaves and comes back cannot sign in
 * to it, and anonymous checkout never adopts an existing account, because
 * typing someone's email must not sign you in as them. The way back is a
 * link sent to that email: opening it proves the reader controls the
 * address, so it may sign them in to the pending account.
 *
 * Tokens are random, stored only as an HMAC, single use and short lived. A
 * link only signs in an account that is still resumable when it is opened.
 * The HMAC covers the account's email at issue, so a link stops working once
 * the email changes; changing the email or password also revokes every link.
 * That email is always read from the users table, never the cached user, so
 * a direct database edit the object cache has not seen still counts.
 *
 * Each token is its own user meta row, `<hash>:<expires>`. Spending one is a
 * single conditional DELETE, and only the request whose DELETE removed the
 * row signs in, so two clicks racing on one link cannot both win. A DELETE
 * reports rows removed even with CLIENT_FOUND_ROWS, which only changes how
 * UPDATE counts.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class CheckoutResume {

	/** User meta key of the live tokens, one row per token: `<hash>:<expires>`. */
	public const META_TOKENS = '_ppaccess_resume_tokens';

	/** Option name prefix of the resume email rate buckets. */
	public const MAIL_BUCKET_PREFIX = 'ppaccess_resume_mail_';

	/** Query arg that marks a resume link. */
	public const QUERY_ARG = 'ppaccess_resume';

	/** Lifetime of the link sent when a reader returns to checkout. */
	public const RETURN_LINK_TTL = HOUR_IN_SECONDS;

	/** Minimum gap between two resume emails to the same account. */
	public const SEND_COOLDOWN = 2 * MINUTE_IN_SECONDS;

	/** Resume emails one IP address may trigger per hour, across accounts. Matches the OTP cap. */
	public const MAIL_PER_IP = 20;

	/** Resume emails the whole site sends per hour. */
	public const MAIL_PER_SITE = 200;

	/** Live tokens kept per account; the oldest is dropped beyond this. */
	private const MAX_TOKENS = 5;

	/**
	 * Constructor.
	 *
	 * @param EmailService          $emails       Email service.
	 * @param TransactionRepository $transactions Transaction repository.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly TransactionRepository $transactions
	) {}

	/**
	 * Register the link handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_resume' ), 1 );
		add_action( 'profile_update', array( $this, 'revoke_on_profile_change' ), 10, 2 );
		add_action( 'wp_set_password', array( $this, 'revoke_on_password_set' ), 10, 2 );
	}

	/**
	 * Whether an account is an unfinished checkout that a link may sign in to.
	 *
	 * Only a pending account with no completed payment qualifies. Staff never
	 * do, whatever their status meta says.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function is_resumable( int $user_id ): bool {
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			return false;
		}
		if ( Subscriber::STATUS_PENDING !== (string) get_user_meta( $user_id, Subscriber::META_STATUS, true ) ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_posts' ) ) {
			return false;
		}
		return ! $this->transactions->has_completed_for_user( $user_id );
	}

	/**
	 * Issue a token and build the link that spends it.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $target  Same-site URL to land on once signed in.
	 * @param int    $ttl     Link lifetime in seconds.
	 * @return string Resume URL.
	 */
	public function link( int $user_id, string $target, int $ttl ): string {
		global $wpdb;
		$token = wp_generate_password( 32, false );
		$wpdb->insert(
			$wpdb->usermeta,
			array(
				'user_id'    => $user_id,
				'meta_key'   => self::META_TOKENS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row per token, read by user ID.
				'meta_value' => self::hash( $user_id, (string) self::current_email( $user_id ), $token ) . ':' . ( time() + $ttl ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The row is the token.
			)
		);
		$this->prune( $user_id );

		return add_query_arg(
			array(
				self::QUERY_ARG => 1,
				'user'          => $user_id,
				'token'         => $token,
				'redirect_to'   => rawurlencode( $target ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Email a resume link to a returning reader.
	 *
	 * At most one email per account per cooldown, and a per-IP and per-site
	 * hourly cap, so the form cannot be used to flood inboxes. Each limit is
	 * reserved atomically before sending.
	 *
	 * @param int    $user_id    Pending account.
	 * @param string $target     Same-site checkout URL to return to.
	 * @param string $level_name Plan the reader was buying.
	 * @return bool Whether a link was sent (false while a limit holds).
	 */
	public function send_return_link( int $user_id, string $target, string $level_name ): bool {
		$email = self::current_email( $user_id );
		if ( null === $email || ! $this->may_send( $user_id ) ) {
			return false;
		}

		return $this->emails->send(
			'checkout_resume',
			$email,
			array(
				'level_name'   => $level_name,
				'resume_link'  => $this->link( $user_id, $target, self::RETURN_LINK_TTL ),
				'link_expires' => __( '1 hour', 'paywallproject' ),
			),
			$user_id
		);
	}

	/**
	 * Spend a token. Every live token for the account is revoked on success.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $token   Token from the link.
	 * @return bool Whether this request spent a valid token.
	 */
	public function consume( int $user_id, string $token ): bool {
		$email = $user_id > 0 && '' !== $token ? self::current_email( $user_id ) : null;
		if ( null === $email || ! $this->claim( $user_id, self::hash( $user_id, $email, $token ) ) ) {
			return false;
		}
		$this->revoke( $user_id );
		return true;
	}

	/**
	 * Revoke every resume link of an account.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function revoke( int $user_id ): void {
		global $wpdb;
		$wpdb->delete(
			$wpdb->usermeta,
			array(
				'user_id'  => $user_id,
				'meta_key' => self::META_TOKENS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Scoped by user ID.
			)
		);
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * Revoke an account's links when its email or password changes.
	 *
	 * @param mixed    $user_id  WordPress user ID (core passes an int).
	 * @param \WP_User $old_user The account before the update.
	 * @return void
	 */
	public function revoke_on_profile_change( mixed $user_id, $old_user = null ): void {
		$user_id = HookArgs::id( $user_id );
		if ( $user_id <= 0 ) {
			return;
		}
		$user  = get_user_by( 'id', $user_id );
		$email = self::current_email( $user_id );
		if ( ! $user || null === $email || ! is_object( $old_user ) ) {
			return;
		}
		if ( strtolower( (string) $old_user->user_email ) !== strtolower( $email )
			|| (string) ( $old_user->user_pass ?? '' ) !== (string) ( $user->user_pass ?? '' ) ) {
			$this->revoke( $user_id );
		}
	}

	/**
	 * Revoke an account's links when its password is set directly.
	 *
	 * @param mixed $password New password (unused).
	 * @param mixed $user_id  WordPress user ID (core passes an int).
	 * @return void
	 */
	public function revoke_on_password_set( mixed $password, mixed $user_id = 0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- wp_set_password action signature.
		$user_id = HookArgs::id( $user_id );
		if ( $user_id > 0 ) {
			$this->revoke( $user_id );
		}
	}

	/**
	 * Handle a resume link: sign the reader in and send them to checkout.
	 *
	 * @return void
	 */
	public function maybe_resume(): void {
		// No nonce: an emailed link opened while signed out. The single-use,
		// expiring token checked in consume() is the authorisation.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the hashed one-time resume token.
		if ( empty( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}
		$user_id   = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		$token     = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '';
		$requested = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// A spent or expired link still lands on checkout, signed out, where
		// entering the email again sends a fresh one.
		wp_safe_redirect( $this->resume( $user_id, $token, $requested ) ?? self::landing( $requested ) );
		exit;
	}

	/**
	 * Spend a resume link and sign its reader in when the account still
	 * qualifies.
	 *
	 * @param int    $user_id   Account named by the link.
	 * @param string $token     Token from the link.
	 * @param string $requested Requested landing URL.
	 * @return string|null Same-site URL to land on, or null for a bad link.
	 */
	public function resume( int $user_id, string $token, string $requested ): ?string {
		if ( ! $this->consume( $user_id, $token ) ) {
			return null;
		}
		// Re-checked at click time: an account that has since paid, or been
		// promoted, is no longer one a mailed link may open. Its owner signs
		// in normally.
		if ( $this->is_resumable( $user_id ) && get_current_user_id() !== $user_id ) {
			RestController::log_in_user( $user_id );
		}
		return self::landing( $requested );
	}

	/**
	 * The account's email as the users table holds it now, or null if there
	 * is no such account.
	 *
	 * Read past the object cache on purpose: a direct database edit leaves
	 * the cached user with the old address, and a link issued to that
	 * address must stop working at once. Reminders check their recipient
	 * against this too, so a link is only ever mailed to the address it is
	 * bound to.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|null
	 */
	public static function current_email( int $user_id ): ?string {
		global $wpdb;
		$email = $wpdb->get_var( $wpdb->prepare( 'SELECT user_email FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
		return null === $email ? null : (string) $email;
	}

	/**
	 * The requested landing URL if it is on this site, else the home page.
	 *
	 * @param string $requested Requested URL.
	 * @return string
	 */
	private static function landing( string $requested ): string {
		return '' !== $requested ? wp_validate_redirect( $requested, home_url( '/' ) ) : home_url( '/' );
	}

	/**
	 * Delete the token row with this hash if it is unexpired. True only for
	 * the request whose DELETE removed it.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $hash    Token hash.
	 * @return bool
	 */
	private function claim( int $user_id, string $hash ): bool {
		global $wpdb;
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE user_id = %d AND meta_key = %s AND meta_value LIKE %s AND CAST(SUBSTRING_INDEX(meta_value, ':', -1) AS UNSIGNED) > %d",
				$wpdb->usermeta,
				$user_id,
				self::META_TOKENS,
				$wpdb->esc_like( $hash . ':' ) . '%',
				time()
			)
		);
		wp_cache_delete( $user_id, 'user_meta' );
		return 0 < (int) $deleted;
	}

	/**
	 * Drop an account's expired tokens and all but the newest MAX_TOKENS.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	private function prune( int $user_id ): void {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id DESC', $wpdb->usermeta, $user_id, self::META_TOKENS ),
			ARRAY_A
		);
		$kept = 0;
		foreach ( $rows as $row ) {
			$expires = (int) substr( (string) strrchr( (string) $row['meta_value'], ':' ), 1 );
			if ( $expires > time() && $kept < self::MAX_TOKENS ) {
				++$kept;
				continue;
			}
			$wpdb->delete( $wpdb->usermeta, array( 'umeta_id' => (int) $row['umeta_id'] ) );
		}
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * Reserve one resume email against the account, IP and site limits.
	 *
	 * @param int $user_id Pending account.
	 * @return bool Whether every limit had room.
	 */
	private function may_send( int $user_id ): bool {
		RateBucket::sweep( self::MAIL_BUCKET_PREFIX, time() - DAY_IN_SECONDS );

		/**
		 * Filters the hourly resume email caps per IP address and per site.
		 *
		 * @param array{ip:int,site:int} $limits Caps.
		 */
		$limits = (array) apply_filters(
			'ppaccess_checkout_resume_mail_limits',
			array(
				'ip'   => self::MAIL_PER_IP,
				'site' => self::MAIL_PER_SITE,
			)
		);
		$ip     = Request::remote_ip();

		return $this->reserve( 'u_' . $user_id, 1, self::SEND_COOLDOWN )
			&& ( '' === $ip || $this->reserve( 'ip_' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), (int) ( $limits['ip'] ?? self::MAIL_PER_IP ), HOUR_IN_SECONDS ) )
			&& $this->reserve( 'site', (int) ( $limits['site'] ?? self::MAIL_PER_SITE ), HOUR_IN_SECONDS );
	}

	/**
	 * Take one slot from a resume email rate bucket.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Sends allowed per window.
	 * @param int    $window Window length in seconds.
	 * @return bool Whether a slot was taken.
	 */
	private function reserve( string $bucket, int $limit, int $window ): bool {
		return RateBucket::take( self::MAIL_BUCKET_PREFIX . $bucket, $limit, $window );
	}

	/**
	 * Keyed hash of a token, bound to the account and its current email, so
	 * the stored value is useless on its own and dies with an email change.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $email   Account email.
	 * @param string $token   Raw token.
	 * @return string
	 */
	private static function hash( int $user_id, string $email, string $token ): string {
		return hash_hmac( 'sha256', $user_id . '|' . strtolower( $email ) . '|' . $token, wp_salt( 'auth' ) );
	}
}
