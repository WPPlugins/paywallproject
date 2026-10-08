<?php
/**
 * Currency labels, symbols, and display formatting.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Currency formatter for displaying monetary values.
 *
 * @package PaywallProjectAccess
 */
final class CurrencyFormatter {

	private const CURRENCIES = array(
		'USD' => array(
			'name'   => 'United States dollar',
			'symbol' => '$',
		),
		'EUR' => array(
			'name'   => 'Euro',
			'symbol' => '€',
		),
		'GBP' => array(
			'name'   => 'Pound sterling',
			'symbol' => '£',
		),
		'CAD' => array(
			'name'   => 'Canadian dollar',
			'symbol' => '$',
		),
		'AUD' => array(
			'name'   => 'Australian dollar',
			'symbol' => '$',
		),
		'NZD' => array(
			'name'   => 'New Zealand dollar',
			'symbol' => '$',
		),
		'JPY' => array(
			'name'   => 'Japanese yen',
			'symbol' => '¥',
		),
		'CHF' => array(
			'name'   => 'Swiss franc',
			'symbol' => 'CHF',
		),
		'SEK' => array(
			'name'   => 'Swedish krona',
			'symbol' => 'kr',
		),
		'NOK' => array(
			'name'   => 'Norwegian krone',
			'symbol' => 'kr',
		),
		'DKK' => array(
			'name'   => 'Danish krone',
			'symbol' => 'kr',
		),
		'PLN' => array(
			'name'   => 'Polish złoty',
			'symbol' => 'zł',
		),
		'BRL' => array(
			'name'   => 'Brazilian real',
			'symbol' => 'R$',
		),
		'MXN' => array(
			'name'   => 'Mexican peso',
			'symbol' => '$',
		),
		'SGD' => array(
			'name'   => 'Singapore dollar',
			'symbol' => '$',
		),
		'HKD' => array(
			'name'   => 'Hong Kong dollar',
			'symbol' => '$',
		),
		'INR' => array(
			'name'   => 'Indian rupee',
			'symbol' => '₹',
		),
		'IDR' => array(
			'name'   => 'Indonesian rupiah',
			'symbol' => 'Rp',
		),
		'PHP' => array(
			'name'   => 'Philippine peso',
			'symbol' => '₱',
		),
		'MYR' => array(
			'name'   => 'Malaysian ringgit',
			'symbol' => 'RM',
		),
		'THB' => array(
			'name'   => 'Thai baht',
			'symbol' => '฿',
		),
		'ZAR' => array(
			'name'   => 'South African rand',
			'symbol' => 'R',
		),
	);

	private const POSITIONS = array(
		'left'        => 'Left',
		'right'       => 'Right',
		'left_space'  => 'Left with space',
		'right_space' => 'Right with space',
	);

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings instance.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Get available currencies.
	 *
	 * @return array
	 */
	public static function currencies(): array {
		return self::CURRENCIES;
	}

	/**
	 * Get available currency positions.
	 *
	 * @return array
	 */
	public static function positions(): array {
		return self::POSITIONS;
	}

	/**
	 * Get supported currency or default.
	 *
	 * @param mixed  $currency Currency code.
	 * @param string $fallback Fallback currency code.
	 * @return string
	 */
	public static function supported_currency_or_default( mixed $currency, string $fallback = 'USD' ): string {
		$code     = self::normalize_currency_code( $currency, $fallback );
		$fallback = self::normalize_currency_code( $fallback, 'USD' );

		return array_key_exists( $code, self::CURRENCIES ) ? $code : $fallback;
	}

	/**
	 * Normalize currency code.
	 *
	 * @param mixed  $currency Currency code.
	 * @param string $fallback Fallback currency code.
	 * @return string
	 */
	public static function normalize_currency_code( mixed $currency, string $fallback = 'USD' ): string {
		$code = strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) $currency ) ?? '' );
		if ( '' === $code ) {
			$code = strtoupper( preg_replace( '/[^A-Z0-9]/', '', $fallback ) ?? 'USD' );
		}

		return substr( $code, 0, 8 );
	}

	/**
	 * Get currency label.
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function currency_label( string $currency ): string {
		$code = self::normalize_currency_code( $currency );
		if ( ! isset( self::CURRENCIES[ $code ] ) ) {
			return $code;
		}

		return sprintf( '%s - %s', self::CURRENCIES[ $code ]['name'], self::CURRENCIES[ $code ]['symbol'] );
	}

	/**
	 * Get currency symbol.
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function currency_symbol( string $currency ): string {
		$code = self::normalize_currency_code( $currency );

		return self::CURRENCIES[ $code ]['symbol'] ?? $code;
	}

	/**
	 * Normalize currency position.
	 *
	 * @param mixed  $position Currency position.
	 * @param string $fallback Fallback position.
	 * @return string
	 */
	public static function normalize_position( mixed $position, string $fallback = 'left' ): string {
		$key = sanitize_key( (string) $position );

		return array_key_exists( $key, self::POSITIONS ) ? $key : $fallback;
	}

	/**
	 * Format amount with currency.
	 *
	 * @param float       $amount   Amount to format.
	 * @param string|null $currency Currency code.
	 * @return string
	 */
	public function format( float $amount, ?string $currency = null ): string {
		$currency = self::normalize_currency_code( $currency ?? (string) $this->settings->get( 'currency', 'USD' ) );

		return self::format_with_options( $amount, $currency, $this->options() );
	}

	/**
	 * Get script configuration.
	 *
	 * @return array
	 */
	public function script_config(): array {
		$decimal_separator = (string) $this->settings->get( 'decimal_separator', '.' );
		$decimal_separator = '' === $decimal_separator ? '.' : $decimal_separator;

		return array(
			'position'           => self::normalize_position( $this->settings->get( 'currency_position', 'left' ) ),
			'thousand_separator' => (string) $this->settings->get( 'thousand_separator', ',' ),
			'decimal_separator'  => $decimal_separator,
			'decimals'           => max( 0, min( 6, (int) $this->settings->get( 'number_decimals', 2 ) ) ),
			'symbols'            => self::currency_symbols(),
		);
	}

	/**
	 * Get all currency symbols.
	 *
	 * @return array
	 */
	public static function currency_symbols(): array {
		$symbols = array();
		foreach ( self::CURRENCIES as $code => $data ) {
			$symbols[ $code ] = $data['symbol'];
		}
		return $symbols;
	}

	/**
	 * Get formatting options.
	 *
	 * @return array
	 */
	private function options(): array {
		return array(
			'position'           => self::normalize_position( $this->settings->get( 'currency_position', 'left' ) ),
			'thousand_separator' => (string) $this->settings->get( 'thousand_separator', ',' ),
			'decimal_separator'  => (string) $this->settings->get( 'decimal_separator', '.' ),
			'decimals'           => max( 0, min( 6, (int) $this->settings->get( 'number_decimals', 2 ) ) ),
		);
	}

	/**
	 * Format amount with options.
	 *
	 * @param float  $amount   Amount to format.
	 * @param string $currency Currency code.
	 * @param array  $options  Formatting options.
	 * @return string
	 */
	private static function format_with_options( float $amount, string $currency, array $options ): string {
		$position           = self::normalize_position( $options['position'] ?? 'left' );
		$thousand_separator = (string) ( $options['thousand_separator'] ?? ',' );
		$decimal_separator  = (string) ( $options['decimal_separator'] ?? '.' );
		$decimal_separator  = '' === $decimal_separator ? '.' : $decimal_separator;
		$decimals           = max( 0, min( 6, (int) ( $options['decimals'] ?? 2 ) ) );
		$number             = number_format( $amount, $decimals, $decimal_separator, $thousand_separator );
		$symbol             = self::currency_symbol( $currency );

		return match ( $position ) {
			'right'       => $number . $symbol,
			'left_space'  => $symbol . ' ' . $number,
			'right_space' => $number . ' ' . $symbol,
			default       => $symbol . $number,
		};
	}
}
