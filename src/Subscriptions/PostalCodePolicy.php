<?php
/**
 * Per-level postal-code eligibility.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Frontend\FrontendUrlResolver;
use PaywallProjectAccess\Support\Settings;

/**
 * Decides whether a shipping postal code may take a level.
 *
 * A local paper is often free to readers in its own town and sold to everyone
 * else: "free print delivery in 10580, $60 a year anywhere outside it". The
 * shipping surcharge cannot express that, because it adds to a price and a
 * free level has no price to add to. So eligibility is set on each level
 * instead:
 *
 *   only    Only these postal codes may take the level (the free local plan).
 *   except  Every postal code but these may take it (the paid out-of-area plan).
 *
 * A level can also name the plan an ineligible reader should take instead, so
 * the two plans point at each other and nobody reaches a dead end.
 *
 * The shipping address is the one checked, and a restricted level always asks
 * for it: LevelService makes the shipping address required on save.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class PostalCodePolicy {

	public const ANY    = 'any';
	public const ONLY   = 'only';
	public const EXCEPT = 'except';

	public const MODES = array( self::ANY, self::ONLY, self::EXCEPT );

	/**
	 * A stored or submitted mode, or "any" when it is not one.
	 *
	 * @param mixed $mode Raw mode.
	 * @return string
	 */
	public static function sanitize_mode( mixed $mode ): string {
		return is_string( $mode ) && in_array( $mode, self::MODES, true ) ? $mode : self::ANY;
	}

	/**
	 * One postal code as it is compared: upper case, no spaces.
	 *
	 * "sw1a 1aa" and "SW1A1AA" are the same code, and so are " 10580 " and "10580".
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function normalize( string $code ): string {
		return strtoupper( (string) preg_replace( '/\s+/', '', $code ) );
	}

	/**
	 * Postal codes from a textarea or a list: one per line, commas also accepted.
	 *
	 * @param string|array<int,string> $raw Raw codes.
	 * @return array<int,string> Normalized, unique, non-empty codes.
	 */
	public static function parse_list( string|array $raw ): array {
		$parts = is_array( $raw ) ? $raw : preg_split( '/[\r\n,]+/', $raw );
		// A list, not array keys: PHP turns the key "10580" into the integer 10580.
		$codes = array();
		foreach ( (array) $parts as $part ) {
			$code = self::normalize( (string) $part );
			if ( '' !== $code && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}
		return $codes;
	}

	/**
	 * Whether this level limits who may take it by postal code.
	 *
	 * "Only" with no codes would refuse everyone and "except" with no codes
	 * would refuse no one, so a level with no codes is not restricted at all.
	 *
	 * @param Level $level Level to inspect.
	 * @return bool
	 */
	public static function restricts( Level $level ): bool {
		return self::ANY !== self::sanitize_mode( $level->postal_codes_mode ) && ! empty( self::parse_list( $level->postal_codes ) );
	}

	/**
	 * Whether a postal code is on the level's list.
	 *
	 * A US ZIP+4 ("10580-1234") matches its five-digit ZIP, so a publisher
	 * lists "10580" and readers may type either.
	 *
	 * @param Level  $level       Level to check.
	 * @param string $postal_code Shipping postal code.
	 * @return bool
	 */
	private static function listed( Level $level, string $postal_code ): bool {
		$code = self::normalize( $postal_code );
		$list = self::parse_list( $level->postal_codes );
		if ( in_array( $code, $list, true ) ) {
			return true;
		}
		$dash = strpos( $code, '-' );
		return false !== $dash && in_array( substr( $code, 0, $dash ), $list, true );
	}

	/**
	 * Whether a shipping postal code may take this level.
	 *
	 * A restricted level refuses an empty postal code: without one there is
	 * nothing to decide by, and a free local plan must not be open to anyone
	 * who leaves the field blank.
	 *
	 * @param Level  $level       Level being taken.
	 * @param string $postal_code Shipping postal code.
	 * @return bool
	 */
	public static function allows( Level $level, string $postal_code ): bool {
		if ( ! self::restricts( $level ) ) {
			return true;
		}
		if ( '' === self::normalize( $postal_code ) ) {
			return false;
		}
		$listed = self::listed( $level, $postal_code );
		return self::ONLY === self::sanitize_mode( $level->postal_codes_mode ) ? $listed : ! $listed;
	}

	/**
	 * What the sign-up form tells a reader about who this level is for.
	 *
	 * @param Level $level Level being taken.
	 * @return string Empty when the level is not restricted.
	 */
	public static function notice_for( Level $level ): string {
		if ( ! self::restricts( $level ) ) {
			return '';
		}
		$notice = trim( (string) $level->postal_codes_notice );
		if ( '' === $notice ) {
			$codes  = implode( ', ', self::parse_list( $level->postal_codes ) );
			$notice = self::ONLY === self::sanitize_mode( $level->postal_codes_mode )
				/* translators: %s: comma-separated postal codes. */
				? sprintf( __( 'This plan is for delivery addresses in %s.', 'paywallproject' ), $codes )
				/* translators: %s: comma-separated postal codes. */
				: sprintf( __( 'This plan is for delivery addresses outside %s.', 'paywallproject' ), $codes );
		}

		/**
		 * Filters the notice shown above a postal-code-restricted level's sign-up form.
		 *
		 * @param string $notice The notice text.
		 * @param Level  $level  The level being taken.
		 */
		return (string) apply_filters( 'ppaccess_postal_code_notice', $notice, $level );
	}

	/**
	 * The level an ineligible reader is sent to, and its sign-up URL.
	 *
	 * @param Level           $level    Level being taken.
	 * @param LevelRepository $levels   Level repository.
	 * @param Settings        $settings Plugin settings.
	 * @return array{level:Level,url:string}|null Null when the level names none, or the one it names is gone.
	 */
	public static function alternative( Level $level, LevelRepository $levels, Settings $settings ): ?array {
		$alt_id = (int) $level->postal_codes_alt_level;
		if ( $alt_id <= 0 || $alt_id === $level->id ) {
			return null;
		}
		$alt = $levels->find( $alt_id );
		if ( ! $alt || 'active' !== $alt->status ) {
			return null;
		}
		return array(
			'level' => $alt,
			'url'   => ( new FrontendUrlResolver( $settings ) )->subscribe_level_url( $alt->slug ),
		);
	}

	/**
	 * Why a postal code cannot take this level, or null when it can.
	 *
	 * @param Level                              $level       Level being taken.
	 * @param string                             $postal_code Shipping postal code.
	 * @param array{level:Level,url:string}|null $alternative From alternative().
	 * @return array{message:string,alt_url:string,alt_label:string}|null
	 */
	public static function refusal( Level $level, string $postal_code, ?array $alternative ): ?array {
		if ( self::allows( $level, $postal_code ) ) {
			return null;
		}
		if ( '' === self::normalize( $postal_code ) ) {
			return array(
				'message'   => __( 'Please enter the postal code of your delivery address.', 'paywallproject' ),
				'alt_url'   => '',
				'alt_label' => '',
			);
		}
		/* translators: %s: plan name. */
		$message = sprintf( __( '%s is not available for this postal code.', 'paywallproject' ), $level->name );
		if ( null === $alternative ) {
			return array(
				'message'   => $message,
				'alt_url'   => '',
				'alt_label' => '',
			);
		}
		return array(
			'message'   => $message,
			'alt_url'   => $alternative['url'],
			/* translators: %s: plan name. */
			'alt_label' => sprintf( __( 'Sign up for %s instead', 'paywallproject' ), $alternative['level']->name ),
		);
	}

	/**
	 * Data attributes that let the checkout warn as soon as the postal code is typed.
	 *
	 * The server decides; this only saves the reader a submit.
	 *
	 * @param Level                              $level       Level being taken.
	 * @param array{level:Level,url:string}|null $alternative From alternative().
	 * @return string Attribute markup with a leading space, or empty.
	 */
	public static function form_attributes( Level $level, ?array $alternative ): string {
		if ( ! self::restricts( $level ) ) {
			return '';
		}
		/* translators: %s: plan name. */
		$message = sprintf( __( '%s is not available for this postal code.', 'paywallproject' ), $level->name );
		$attrs   = array(
			'data-postal-mode'    => self::sanitize_mode( $level->postal_codes_mode ),
			'data-postal-codes'   => implode( ',', self::parse_list( $level->postal_codes ) ),
			'data-postal-message' => $message,
		);
		if ( null !== $alternative ) {
			$attrs['data-postal-alt-url'] = $alternative['url'];
			/* translators: %s: plan name. */
			$attrs['data-postal-alt-label'] = sprintf( __( 'Sign up for %s instead', 'paywallproject' ), $alternative['level']->name );
		}
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}
}
