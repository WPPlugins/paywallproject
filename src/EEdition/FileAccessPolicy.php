<?php
/**
 * Decides who may open a protected e-edition PDF.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\SubscriberAccess;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Access rules for protected PDFs.
 *
 * Deliberately separate from the article paywall: there is no meter, no
 * free window and no search-engine bypass here, because the point is that
 * nobody without an account (crawlers included) gets the file.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class FileAccessPolicy {

	public const ALLOW     = 'allow';
	public const LOGIN     = 'login';
	public const FORBIDDEN = 'forbidden';

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Site settings.
	 * @param LevelRepository $levels   Levels, to tell paid from free.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LevelRepository $levels
	) {}

	/**
	 * Decide for a user.
	 *
	 * @param int $user_id       User, 0 when signed out.
	 * @param int $attachment_id The PDF, for the editor check.
	 * @return string One of the class constants.
	 */
	public function decide( int $user_id, int $attachment_id = 0 ): string {
		if ( $user_id <= 0 ) {
			return self::LOGIN;
		}
		$user   = get_userdata( $user_id );
		$bypass = (array) $this->settings->get( 'bypass_restriction_roles', array( 'administrator' ) );
		$staff  = ( $user && array() !== array_intersect( (array) $user->roles, $bypass ) )
			|| ( $attachment_id > 0 && user_can( $user_id, 'edit_post', $attachment_id ) );

		$subscriber = Subscriber::for_user( $user_id );
		$level_id   = $subscriber ? $subscriber->level_id() : 0;
		$level      = $level_id > 0 ? $this->levels->find( $level_id ) : null;

		return self::rule(
			array(
				'logged_in'     => true,
				'staff'         => $staff,
				'active'        => $subscriber ? $subscriber->is_active() : false,
				'level_id'      => $level_id,
				'level_is_free' => $level ? $level->is_free() : true,
				'addon_levels'  => SubscriberAccess::addon_level_ids( $user_id ),
				'levels'        => array_map( 'intval', (array) $this->settings->get( 'e_edition_levels', array() ) ),
				'allow_free'    => 1 === (int) $this->settings->get( 'e_edition_allow_free', 0 ),
			)
		);
	}

	/**
	 * The rule itself, on plain facts.
	 *
	 * An empty level list means "every paid plan", so a plan added later is
	 * covered without a trip back to this screen. An add-on opens the
	 * e-edition only when its level is listed, and then even after the
	 * reader's plan has lapsed.
	 *
	 * @param array{logged_in:bool, staff:bool, active:bool, level_id:int, level_is_free:bool, levels:list<int>, allow_free:bool, addon_levels?:list<int>} $facts Facts about the reader.
	 * @return string One of the class constants.
	 */
	public static function rule( array $facts ): string {
		if ( ! $facts['logged_in'] ) {
			return self::LOGIN;
		}
		if ( $facts['staff'] || $facts['allow_free'] ) {
			return self::ALLOW;
		}
		if ( self::ALLOW === self::plan_rule( $facts ) ) {
			return self::ALLOW;
		}
		$addon_levels = (array) ( $facts['addon_levels'] ?? array() );
		if ( array() === $facts['levels'] || array() === $addon_levels ) {
			return self::FORBIDDEN;
		}
		return array() !== array_intersect( $addon_levels, $facts['levels'] ) ? self::ALLOW : self::FORBIDDEN;
	}

	/**
	 * The reader's own plan, judged on its own.
	 *
	 * @param array{active:bool, level_id:int, level_is_free:bool, levels:list<int>} $facts Facts about the reader.
	 * @return string ALLOW or FORBIDDEN.
	 */
	private static function plan_rule( array $facts ): string {
		if ( ! $facts['active'] || $facts['level_id'] <= 0 ) {
			return self::FORBIDDEN;
		}
		if ( array() === $facts['levels'] ) {
			return $facts['level_is_free'] ? self::FORBIDDEN : self::ALLOW;
		}
		return in_array( $facts['level_id'], $facts['levels'], true ) ? self::ALLOW : self::FORBIDDEN;
	}
}
