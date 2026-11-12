<?php
/**
 * What a level's free sign-up form asks a new reader for.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Domain\Level;

/**
 * Decides, per level, whether the free sign-up form asks a new reader to
 * choose a password and whether it confirms their email with a code first.
 *
 * The form that draws the fields and the endpoint that creates the account
 * both ask here, so the two cannot disagree about what is required.
 *
 * @package PaywallProjectAccess\Registration
 */
final class FreeSignupPolicy {

	/** Shortest password a reader may choose, matching the reset-password form. */
	public const MIN_PASSWORD_LENGTH = 8;

	/**
	 * Whether this level signs readers up through the free form at all.
	 *
	 * The same test the checkout uses to choose the free form over the paid
	 * one. A priced level never draws the free form, so a setting saved while
	 * the level was free must not start asking paying readers for anything.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	public static function uses_free_form( Level $level ): bool {
		return $level->price <= 0 && ! $level->custom_amount_active();
	}

	/**
	 * Whether a new reader chooses their own password on the free form.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	public static function asks_password( Level $level ): bool {
		return $level->free_signup_password && self::uses_free_form( $level );
	}

	/**
	 * Whether a new reader must confirm their email with a code before the
	 * account is created.
	 *
	 * Always true for a level restricted to email domains, whatever the
	 * setting says: without proof of the address, anyone could claim the
	 * plan by typing the domain.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	public static function requires_code( Level $level ): bool {
		if ( LevelDomainPolicy::restricts( $level ) ) {
			return true;
		}
		return $level->free_signup_otp && self::uses_free_form( $level );
	}

	/**
	 * Why a chosen password is refused, or null when it is acceptable.
	 *
	 * @param string $password Password as typed.
	 * @return string|null
	 */
	public static function password_problem( string $password ): ?string {
		if ( '' === $password ) {
			return __( 'Please choose a password.', 'paywallproject' );
		}
		if ( strlen( $password ) < self::MIN_PASSWORD_LENGTH ) {
			return sprintf(
				/* translators: %d: minimum number of characters. */
				__( 'Your password must be at least %d characters.', 'paywallproject' ),
				self::MIN_PASSWORD_LENGTH
			);
		}
		return null;
	}
}
