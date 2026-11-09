<?php
/**
 * StaffShareService — free share links that newsroom staff create.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\ArticleGifts;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Settings;
use Closure;
use WP_Post;

/**
 * Creates, lists and revokes staff share links.
 *
 * A staff link is a row in the article gift table with kind = staff. It needs
 * no gifting level and no quota, it can let in many readers (max_opens, 0 for
 * no limit), and it never counts as a subscriber gift in quotas or reports.
 *
 * @package PaywallProjectAccess\ArticleGifts
 */
final class StaffShareService {

	/** Setting that switches staff share links on. Off by default. */
	public const SETTING = 'staff_share_enabled';

	/** Capability needed to create a link, before the filter. */
	public const DEFAULT_CAPABILITY = 'edit_posts';

	/** Expiry choices in days; 0 means the link never expires. */
	public const EXPIRY_CHOICES = array( 1, 7, 30, 0 );

	/** Expiry used when none is given. */
	public const DEFAULT_EXPIRY_DAYS = 7;

	/** Highest max_opens a link can have. */
	public const MAX_OPENS_LIMIT = 100000;

	/** Links one user can create per hour. */
	public const RATE_LIMIT = 30;

	/** Rate bucket option prefix. */
	public const RATE_PREFIX = 'ppaccess_rl_staff_share_';

	/**
	 * Takes one slot from a rate bucket: fn( string $name, int $limit, int $window ): bool.
	 *
	 * @var Closure
	 */
	private Closure $rate_gate;

	/**
	 * Constructor.
	 *
	 * @param ArticleGiftRepository $gifts     Gift repository.
	 * @param Logger                $logger    Logger.
	 * @param Closure|null          $rate_gate Rate bucket, RateBucket::take() by default.
	 */
	public function __construct(
		private readonly ArticleGiftRepository $gifts,
		private readonly Logger $logger,
		?Closure $rate_gate = null
	) {
		$this->rate_gate = $rate_gate ?? static fn( string $name, int $limit, int $window ): bool => RateBucket::take( $name, $limit, $window );
	}

	/**
	 * Whether the site has switched staff share links on.
	 *
	 * Only creating links depends on this. Links already sent keep working
	 * while it is off, until they expire or someone revokes them.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$settings = (array) get_option( Settings::OPTION_KEY, array() );
		return 1 === (int) ( $settings[ self::SETTING ] ?? 0 );
	}

	/**
	 * Message for a create request while the setting is off.
	 *
	 * @return string
	 */
	public static function disabled_message(): string {
		return __( 'Staff share links are turned off. An administrator can turn them on in PaywallProject → Settings → Advanced.', 'paywallproject' );
	}

	/**
	 * The capability that lets a user create staff share links.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability that lets a user create free staff share links.
		 *
		 * @param string $capability Capability, edit_posts by default.
		 */
		$cap = apply_filters( 'ppaccess_staff_share_capability', self::DEFAULT_CAPABILITY );
		return is_string( $cap ) && '' !== $cap ? $cap : self::DEFAULT_CAPABILITY;
	}

	/**
	 * Whether the current user can create staff share links. Always false
	 * while the setting is off.
	 *
	 * @return bool
	 */
	public static function current_user_can_share(): bool {
		return self::enabled() && is_user_logged_in() && current_user_can( self::capability() );
	}

	/**
	 * Create a staff share link for a post, for the current user.
	 *
	 * @param int $user_id     Current user id.
	 * @param int $post_id     Post to share.
	 * @param int $expiry_days One of EXPIRY_CHOICES; 0 never expires.
	 * @param int $max_opens   Readers allowed, 0 for no limit.
	 * @return array<string,mixed> Link summary for the UI.
	 * @throws OperationException When the link cannot be created.
	 */
	public function create( int $user_id, int $post_id, int $expiry_days = self::DEFAULT_EXPIRY_DAYS, int $max_opens = 0 ): array {
		if ( ! self::enabled() ) {
			throw new OperationException( 'ppaccess_staff_share_disabled', self::disabled_message(), 403 );
		}
		if ( $user_id <= 0 || get_current_user_id() !== $user_id || ! self::current_user_can_share() ) {
			throw new OperationException(
				'ppaccess_staff_share_forbidden',
				__( 'You are not allowed to create free share links.', 'paywallproject' ),
				403
			);
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			throw new OperationException(
				'ppaccess_staff_share_invalid_post',
				__( 'Only a published article can be shared.', 'paywallproject' ),
				404
			);
		}

		if ( ! in_array( $expiry_days, self::EXPIRY_CHOICES, true ) ) {
			throw new OperationException(
				'ppaccess_staff_share_invalid_expiry',
				__( 'Choose an expiry of 1, 7 or 30 days, or never.', 'paywallproject' ),
				400
			);
		}

		if ( $max_opens < 0 || $max_opens > self::MAX_OPENS_LIMIT ) {
			throw new OperationException(
				'ppaccess_staff_share_invalid_max_opens',
				__( 'Max opens must be blank (no limit) or a whole number.', 'paywallproject' ),
				400
			);
		}

		if ( ! ( $this->rate_gate )( self::RATE_PREFIX . $user_id, self::RATE_LIMIT, HOUR_IN_SECONDS ) ) {
			throw new OperationException(
				'ppaccess_staff_share_rate_limited',
				__( 'You have created a lot of share links in the last hour. Please wait a while and try again.', 'paywallproject' ),
				429
			);
		}

		$expires_ts = 0 === $expiry_days ? 0 : time() + ( $expiry_days * DAY_IN_SECONDS );
		$token      = wp_generate_password( 32, false );
		$id         = $this->gifts->create(
			$user_id,
			(int) $post->ID,
			$token,
			'',
			0 === $expires_ts ? ArticleGiftRepository::NEVER_EXPIRES : gmdate( 'Y-m-d H:i:s', $expires_ts ),
			ArticleGiftRepository::KIND_STAFF,
			$max_opens
		);
		if ( $id <= 0 ) {
			throw new OperationException(
				'ppaccess_staff_share_create_failed',
				__( 'Could not create the share link. Please try again.', 'paywallproject' ),
				500
			);
		}

		$url = ArticleGiftService::gift_url( (int) $post->ID, $token );
		$this->logger->info(
			'staff_share.created',
			array(
				'gift_id'     => $id,
				'post_id'     => (int) $post->ID,
				'expiry_days' => $expiry_days,
				'max_opens'   => $max_opens,
			),
			$user_id
		);

		/**
		 * Fires after a staff share link is created.
		 *
		 * @param int    $id      Link id.
		 * @param int    $user_id Creator user id.
		 * @param int    $post_id Shared post id.
		 * @param string $url     Share URL.
		 */
		do_action( 'ppaccess_staff_share_created', $id, $user_id, (int) $post->ID, $url );

		return array(
			'id'         => $id,
			'url'        => $url,
			'post_title' => get_the_title( $post ),
			'expires_at' => $expires_ts,
			'max_opens'  => $max_opens,
		);
	}

	/**
	 * Revoke a staff share link.
	 *
	 * @param int $id      Link id.
	 * @param int $user_id User doing it, for the log.
	 * @return bool Whether a live link was revoked.
	 */
	public function revoke( int $id, int $user_id ): bool {
		if ( $id <= 0 || ! $this->gifts->revoke_staff( $id ) ) {
			return false;
		}
		$this->logger->info( 'staff_share.revoked', array( 'gift_id' => $id ), $user_id );
		return true;
	}

	/**
	 * Staff links for the admin list, newest first.
	 *
	 * @param int      $limit Maximum rows.
	 * @param int|null $now   Timestamp to judge expiry against.
	 * @return array<int,array<string,mixed>>
	 */
	public function links( int $limit = 100, ?int $now = null ): array {
		$now = $now ?? time();
		$out = array();
		foreach ( $this->gifts->staff_links( $limit ) as $row ) {
			$out[] = self::shape( $row, $now );
		}
		return $out;
	}

	/**
	 * One staff link row, shaped for display.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @param int                 $now Timestamp to judge expiry against.
	 * @return array<string,mixed>
	 */
	public static function shape( array $row, int $now ): array {
		$expires_raw = (string) ( $row['expires_at'] ?? '' );
		$never       = ArticleGiftRepository::NEVER_EXPIRES === $expires_raw;
		$expires_ts  = $never ? 0 : (int) strtotime( $expires_raw . ' UTC' );
		$created_ts  = (int) strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
		$opens       = (int) ( $row['opens'] ?? 0 );
		$max_opens   = (int) ( $row['max_opens'] ?? 0 );
		$status      = (string) ( $row['status'] ?? '' );

		if ( ArticleGiftRepository::STATUS_REVOKED === $status ) {
			$state = 'revoked';
		} elseif ( ! $never && $expires_ts <= $now ) {
			$state = 'expired';
		} elseif ( $max_opens > 0 && $opens >= $max_opens ) {
			$state = 'limit';
		} else {
			$state = 'active';
		}

		return array(
			'id'           => (int) ( $row['id'] ?? 0 ),
			'post_id'      => (int) ( $row['post_id'] ?? 0 ),
			'url'          => ArticleGiftService::gift_url( (int) ( $row['post_id'] ?? 0 ), (string) ( $row['token'] ?? '' ) ),
			'creator_id'   => (int) ( $row['sender_user_id'] ?? 0 ),
			'creator_name' => (string) ( $row['creator_name'] ?? '' ),
			'created_at'   => $created_ts,
			'expires_at'   => $expires_ts,
			'opens'        => $opens,
			'max_opens'    => $max_opens,
			'state'        => $state,
			'can_revoke'   => ArticleGiftRepository::STATUS_ACTIVE === $status,
		);
	}
}
