<?php
/**
 * Saved subscriber export templates.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Export;

use PaywallProjectAccess\Domain\Subscriber;

/**
 * Stores subscriber export templates in one option and normalizes them.
 *
 * A template is an array with: id, name, builtin, levels (int[]), statuses
 * (string[]), columns ([{key, label}]), date_format, zip_plus4 (bool),
 * bom (bool), format (csv|xlsx), name_fallback (bool), address_source
 * (shipping_billing|shipping), require_address (bool: leave out subscribers
 * with no mailing address), sort (zip|account|name|last_payment), pinned (bool: show
 * as a quick button on the Subscribers page) and button_style
 * (default|red|primary: how that quick button looks), email_recipients
 * (string[]: who gets the file by email, at most MAX_RECIPIENTS) and
 * email_weekday (int: -1 for no email, 0 Sunday to 6 Saturday, in the site
 * timezone).
 *
 * A template emails only when it has both recipients and a weekday. The
 * weekly email of early test builds used other keys (email_to, email_day),
 * so a template saved on those builds stays off until someone turns it on.
 *
 * require_address defaults to on for the built-in Mailing list, including a
 * Mailing list saved before the option existed, and off for every other
 * template.
 *
 * The template decides the file type. The quick button does not.
 */
final class ExportTemplates {

	public const OPTION = 'ppaccess_export_templates';

	/**
	 * Option that early 4.1.1 test builds used for the same templates. Read
	 * once when OPTION has never been written, so templates saved on those
	 * builds carry over.
	 */
	public const LEGACY_OPTION = 'ppaccess_mailing_list_templates';

	public const MAILING_LIST_ID = 'mailing-list';

	public const STATUSES   = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED, Subscriber::STATUS_PENDING );
	public const DATE_FORMS = array( 'n/j/y', 'm/d/Y', 'n/j/Y', 'Y-m-d', 'F j, Y' );
	public const SORTS      = array( 'zip', 'name', 'account', 'last_payment' );
	public const ADDRESSES  = array( 'shipping_billing', 'shipping' );
	public const FORMATS    = array( 'csv', 'xlsx' );

	/**
	 * Looks for a pinned template's quick button. A short preset list, not a
	 * colour picker, so every choice keeps readable contrast. Each one but
	 * the default adds an `ppaccess-export-buttons__button--<style>` class
	 * that a site's own CSS can still restyle.
	 */
	public const BUTTON_STYLES = array( 'default', 'red', 'primary' );

	/**
	 * Most addresses one template emails. The file holds home addresses, so
	 * this stays a short list of named people, not a mailing list.
	 */
	public const MAX_RECIPIENTS = 5;

	/** The email_weekday of a template that is not emailed. */
	public const NO_EMAIL = -1;

	/**
	 * The default headings in English, as the msgids of columns(). A heading
	 * saved as one of these, or as the translated default, is stored blank
	 * and filled in on read, so it follows the site language (#347).
	 */
	private const ENGLISH_HEADINGS = array(
		'name'          => 'Name',
		'first_name'    => 'First name',
		'last_name'     => 'Last name',
		'email'         => 'Email',
		'phone'         => 'Phone',
		'address'       => 'Address',
		'address_line1' => 'Address line 1',
		'address_line2' => 'Address line 2',
		'city'          => 'City',
		'state'         => 'State',
		'zip'           => 'Zip',
		'country'       => 'Country',
		'account'       => 'Account number',
		'level'         => 'Level',
		'status'        => 'Status',
		'start_date'    => 'Start date',
		'expires'       => 'Expires',
		'last_payment'  => 'Last payment',
	);

	/**
	 * The built-in Mailing list's name in English, as its msgid.
	 */
	private const MAILING_LIST_ENGLISH_NAME = 'Mailing list';

	/**
	 * Column keys and their default headings.
	 *
	 * @return array<string,string>
	 */
	public static function columns(): array {
		return array(
			'name'          => __( 'Name', 'paywallproject' ),
			'first_name'    => __( 'First name', 'paywallproject' ),
			'last_name'     => __( 'Last name', 'paywallproject' ),
			'email'         => __( 'Email', 'paywallproject' ),
			'phone'         => __( 'Phone', 'paywallproject' ),
			'address'       => __( 'Address', 'paywallproject' ),
			'address_line1' => __( 'Address line 1', 'paywallproject' ),
			'address_line2' => __( 'Address line 2', 'paywallproject' ),
			'city'          => __( 'City', 'paywallproject' ),
			'state'         => __( 'State', 'paywallproject' ),
			'zip'           => __( 'Zip', 'paywallproject' ),
			'country'       => __( 'Country', 'paywallproject' ),
			'account'       => __( 'Account number', 'paywallproject' ),
			'level'         => __( 'Level', 'paywallproject' ),
			'status'        => __( 'Status', 'paywallproject' ),
			'start_date'    => __( 'Start date', 'paywallproject' ),
			'expires'       => __( 'Expires', 'paywallproject' ),
			'last_payment'  => __( 'Last payment', 'paywallproject' ),
		);
	}

	/**
	 * Quick button styles and their labels.
	 *
	 * @return array<string,string>
	 */
	public static function button_style_labels(): array {
		return array(
			'default' => __( 'Default (white with a border)', 'paywallproject' ),
			'red'     => __( 'Red', 'paywallproject' ),
			'primary' => __( 'Primary (dark blue)', 'paywallproject' ),
		);
	}

	/**
	 * Weekdays as date( 'w' ) numbers and their names.
	 *
	 * @return array<int,string>
	 */
	public static function weekday_labels(): array {
		return array(
			0 => __( 'Sunday', 'paywallproject' ),
			1 => __( 'Monday', 'paywallproject' ),
			2 => __( 'Tuesday', 'paywallproject' ),
			3 => __( 'Wednesday', 'paywallproject' ),
			4 => __( 'Thursday', 'paywallproject' ),
			5 => __( 'Friday', 'paywallproject' ),
			6 => __( 'Saturday', 'paywallproject' ),
		);
	}

	/**
	 * Split typed recipients into addresses. Commas, semicolons, spaces and
	 * line breaks all separate them.
	 *
	 * @param mixed $raw A string, or a list of strings.
	 * @return array{valid: string[], invalid: string[], over: string[]} Valid addresses (lowercase, unique, at most MAX_RECIPIENTS), the entries that were not addresses, and valid ones past the limit.
	 */
	public static function parse_recipients( $raw ): array {
		$parts   = is_array( $raw ) ? array_map( 'strval', $raw ) : preg_split( '/[\s,;]+/', (string) $raw );
		$valid   = array();
		$invalid = array();
		foreach ( (array) $parts as $part ) {
			$part = trim( (string) $part );
			if ( '' === $part ) {
				continue;
			}
			$email = strtolower( (string) sanitize_email( $part ) );
			if ( '' !== $email && is_email( $email ) ) {
				$valid[ $email ] = $email;
			} else {
				$invalid[] = $part;
			}
		}
		return array(
			'valid'   => array_slice( array_values( $valid ), 0, self::MAX_RECIPIENTS ),
			'invalid' => $invalid,
			'over'    => array_slice( array_values( $valid ), self::MAX_RECIPIENTS ),
		);
	}

	/**
	 * Whether a normalized template is emailed every week.
	 *
	 * @param array<string,mixed> $tpl Template.
	 * @return bool
	 */
	public static function is_emailed( array $tpl ): bool {
		return array() !== (array) ( $tpl['email_recipients'] ?? array() ) && (int) ( $tpl['email_weekday'] ?? self::NO_EMAIL ) >= 0;
	}

	/**
	 * Status keys and their labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels(): array {
		return array(
			Subscriber::STATUS_ACTIVE         => __( 'Active', 'paywallproject' ),
			Subscriber::STATUS_TRIALING       => __( 'Trialing', 'paywallproject' ),
			Subscriber::STATUS_PENDING_CANCEL => __( 'Pending cancel', 'paywallproject' ),
			Subscriber::STATUS_PAST_DUE       => __( 'Past due', 'paywallproject' ),
			Subscriber::STATUS_CANCELED       => __( 'Canceled', 'paywallproject' ),
			Subscriber::STATUS_EXPIRED        => __( 'Expired', 'paywallproject' ),
			Subscriber::STATUS_PENDING        => __( 'Pending confirmation', 'paywallproject' ),
		);
	}

	/**
	 * Built-in templates, keyed by id. Delete on a built-in resets it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function builtins(): array {
		return array(
			self::MAILING_LIST_ID => self::normalize(
				array(
					'id'              => self::MAILING_LIST_ID,
					'name'            => '',
					'levels'          => array(),
					'statuses'        => array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL ),
					'columns'         => array( 'name', 'address', 'city', 'state', 'zip', 'expires' ),
					'date_format'     => 'n/j/y',
					'name_fallback'   => true,
					'address_source'  => 'shipping_billing',
					'require_address' => true,
					'zip_plus4'       => true,
					'bom'             => true,
					'format'          => 'csv',
					'sort'            => 'zip',
					'pinned'          => false,
					'button_style'    => 'default',
					'email_weekday'   => self::NO_EMAIL,
				)
			),
		);
	}

	/**
	 * Saved templates as stored, before built-ins are merged in.
	 *
	 * @return array<int,mixed>
	 */
	private static function stored(): array {
		$saved = get_option( self::OPTION, null );
		if ( null === $saved || false === $saved ) {
			$saved = get_option( self::LEGACY_OPTION, array() );
		}
		return is_array( $saved ) ? array_values( $saved ) : array();
	}

	/**
	 * Every template: saved ones, plus built-ins that were never saved.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::stored() as $tpl ) {
			if ( is_array( $tpl ) && ! empty( $tpl['id'] ) ) {
				$tpl = self::normalize( $tpl );
				if ( '' !== $tpl['id'] ) {
					$out[ (string) $tpl['id'] ] = $tpl;
				}
			}
		}
		foreach ( self::builtins() as $id => $tpl ) {
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $tpl;
			}
		}
		return $out;
	}

	/**
	 * Templates shown as quick buttons on the Subscribers page.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function pinned(): array {
		return array_filter( self::all(), static fn( array $tpl ): bool => ! empty( $tpl['pinned'] ) );
	}

	/**
	 * Find a template by id or (case-insensitive) name.
	 *
	 * @param string $id_or_name Id or name.
	 * @return array<string,mixed>|null
	 */
	public static function find( string $id_or_name ): ?array {
		$all = self::all();
		if ( isset( $all[ $id_or_name ] ) ) {
			return $all[ $id_or_name ];
		}
		$wanted = trim( $id_or_name );
		if ( '' === $wanted ) {
			return null;
		}
		foreach ( $all as $tpl ) {
			if ( 0 === strcasecmp( (string) $tpl['name'], $wanted ) ) {
				return $tpl;
			}
		}
		return null;
	}

	/**
	 * Save a template; returns it normalized.
	 *
	 * @param array<string,mixed> $tpl Template.
	 * @return array<string,mixed>
	 */
	public static function save( array $tpl ): array {
		if ( empty( $tpl['id'] ) ) {
			$tpl['id'] = 'export-' . strtolower( wp_generate_password( 8, false ) );
		}
		$tpl                        = self::normalize( $tpl );
		$all                        = self::all();
		$all[ (string) $tpl['id'] ] = $tpl;
		self::store( $all );
		return $tpl;
	}

	/**
	 * Delete a template. A built-in comes back with its defaults.
	 *
	 * @param string $id Template id.
	 * @return void
	 */
	public static function delete( string $id ): void {
		$all = self::all();
		unset( $all[ $id ] );
		self::store( $all );
	}

	/**
	 * Write templates to the option. A heading left at its field's default,
	 * and the Mailing list's name left at its default, are stored blank so
	 * they keep following the site language instead of freezing in the one
	 * that was active when someone saved (#347).
	 *
	 * @param array<string,array<string,mixed>> $all Normalized templates.
	 * @return void
	 */
	private static function store( array $all ): void {
		$known  = self::columns();
		$stored = array();
		foreach ( $all as $tpl ) {
			foreach ( $tpl['columns'] as $i => $col ) {
				if ( self::is_default_heading( (string) $col['key'], (string) $col['label'], $known ) ) {
					$tpl['columns'][ $i ]['label'] = '';
				}
			}
			if ( self::MAILING_LIST_ID === $tpl['id'] && self::is_default_mailing_list_name( (string) $tpl['name'] ) ) {
				$tpl['name'] = '';
			}
			$stored[] = $tpl;
		}
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * Whether a heading is its field's default, in English or the site language.
	 *
	 * @param string               $key   Column key.
	 * @param string               $label Heading.
	 * @param array<string,string> $known columns().
	 */
	private static function is_default_heading( string $key, string $label, array $known ): bool {
		return ( $known[ $key ] ?? null ) === $label || ( self::ENGLISH_HEADINGS[ $key ] ?? null ) === $label;
	}

	/**
	 * Whether a name is the Mailing list's default, in English or the site language.
	 *
	 * @param string $name Template name.
	 */
	private static function is_default_mailing_list_name( string $name ): bool {
		return __( 'Mailing list', 'paywallproject' ) === $name || self::MAILING_LIST_ENGLISH_NAME === $name;
	}

	/**
	 * Clamp a template to known values. Keys this version does not know
	 * (such as the email_to and email_day weekly email or the print filters
	 * of early test builds) are dropped.
	 *
	 * @param array<string,mixed> $tpl Raw template.
	 * @return array<string,mixed>
	 */
	public static function normalize( array $tpl ): array {
		$known   = self::columns();
		$columns = array();
		foreach ( (array) ( $tpl['columns'] ?? array() ) as $col ) {
			$key = (string) ( is_array( $col ) ? ( $col['key'] ?? '' ) : $col );
			if ( ! isset( $known[ $key ] ) ) {
				continue;
			}
			$label     = trim( (string) ( is_array( $col ) ? ( $col['label'] ?? '' ) : '' ) );
			$columns[] = array(
				'key'   => $key,
				'label' => '' === $label || self::ENGLISH_HEADINGS[ $key ] === $label ? $known[ $key ] : $label,
			);
		}
		if ( array() === $columns ) {
			foreach ( array( 'name', 'email', 'level', 'status', 'expires' ) as $key ) {
				$columns[] = array(
					'key'   => $key,
					'label' => $known[ $key ],
				);
			}
		}
		$id       = sanitize_key( (string) ( $tpl['id'] ?? '' ) );
		$statuses = array_values( array_intersect( self::STATUSES, array_map( 'strval', (array) ( $tpl['statuses'] ?? array() ) ) ) );
		$date     = (string) ( $tpl['date_format'] ?? 'n/j/y' );
		$sort     = (string) ( $tpl['sort'] ?? 'zip' );
		$source   = (string) ( $tpl['address_source'] ?? 'shipping_billing' );
		$format   = (string) ( $tpl['format'] ?? 'csv' );
		$name     = trim( (string) ( $tpl['name'] ?? '' ) );
		$style    = (string) ( $tpl['button_style'] ?? 'default' );
		$weekday  = (int) ( $tpl['email_weekday'] ?? self::NO_EMAIL );
		if ( self::MAILING_LIST_ID === $id && ( '' === $name || self::is_default_mailing_list_name( $name ) ) ) {
			$name = __( 'Mailing list', 'paywallproject' );
		}
		return array(
			'id'               => $id,
			'name'             => '' !== $name ? $name : __( 'Subscriber export', 'paywallproject' ),
			'builtin'          => '' !== $id && array_key_exists( $id, self::builtin_ids() ),
			'levels'           => array_values( array_unique( array_filter( array_map( 'intval', (array) ( $tpl['levels'] ?? array() ) ) ) ) ),
			'statuses'         => array() !== $statuses ? $statuses : array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL ),
			'columns'          => $columns,
			'date_format'      => in_array( $date, self::DATE_FORMS, true ) ? $date : 'n/j/y',
			'zip_plus4'        => ! empty( $tpl['zip_plus4'] ),
			'bom'              => ! empty( $tpl['bom'] ),
			'format'           => in_array( $format, self::FORMATS, true ) ? $format : 'csv',
			'name_fallback'    => ! array_key_exists( 'name_fallback', $tpl ) || ! empty( $tpl['name_fallback'] ),
			'address_source'   => in_array( $source, self::ADDRESSES, true ) ? $source : 'shipping_billing',
			'require_address'  => array_key_exists( 'require_address', $tpl ) ? ! empty( $tpl['require_address'] ) : self::MAILING_LIST_ID === $id,
			'sort'             => in_array( $sort, self::SORTS, true ) ? $sort : 'zip',
			'pinned'           => ! empty( $tpl['pinned'] ),
			'button_style'     => in_array( $style, self::BUTTON_STYLES, true ) ? $style : 'default',
			'email_recipients' => self::parse_recipients( $tpl['email_recipients'] ?? array() )['valid'],
			'email_weekday'    => $weekday >= 0 && $weekday <= 6 ? $weekday : self::NO_EMAIL,
		);
	}

	/**
	 * Built-in ids, without building the templates (normalize() calls this).
	 *
	 * @return array<string,true>
	 */
	private static function builtin_ids(): array {
		return array( self::MAILING_LIST_ID => true );
	}
}
