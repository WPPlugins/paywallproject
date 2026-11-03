<?php
/**
 * Parses an HTTP Range header against a file size.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

/**
 * Turns a Range header into the byte span to send.
 *
 * The pdf.js viewer inside dFlip asks for a PDF in chunks with single byte ranges, so
 * only one range is honoured. A request for several ranges gets the whole
 * file with 200, which RFC 9110 allows and every client handles.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class RangeHeader {

	/**
	 * Work out what to send.
	 *
	 * @param string $header Range header value, or '' when absent.
	 * @param int    $size   File size in bytes.
	 * @return array{status:int, start:int, end:int} 200 for the whole file, 206 for a span, 416 when no byte of the range exists. `end` is inclusive.
	 */
	public static function parse( string $header, int $size ): array {
		$whole  = array(
			'status' => 200,
			'start'  => 0,
			'end'    => max( 0, $size - 1 ),
		);
		$header = trim( $header );
		if ( '' === $header || $size <= 0 ) {
			return $whole;
		}
		if ( ! preg_match( '/^bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $m ) ) {
			// Several ranges, another unit, or junk: ignoring Range is allowed.
			return $whole;
		}
		$first = $m[1];
		$last  = $m[2];
		if ( '' === $first && '' === $last ) {
			return $whole;
		}

		if ( '' === $first ) {
			// Suffix range: the last N bytes.
			$length = (int) $last;
			if ( $length <= 0 ) {
				return self::unsatisfiable();
			}
			return array(
				'status' => 206,
				'start'  => max( 0, $size - $length ),
				'end'    => $size - 1,
			);
		}

		$start = (int) $first;
		if ( $start >= $size ) {
			return self::unsatisfiable();
		}
		$end = '' === $last ? $size - 1 : min( (int) $last, $size - 1 );
		if ( $end < $start ) {
			// bytes=500-100 is syntactically invalid, so the header is ignored.
			return $whole;
		}
		return array(
			'status' => 206,
			'start'  => $start,
			'end'    => $end,
		);
	}

	/**
	 * A range that starts past the end of the file.
	 *
	 * @return array{status:int, start:int, end:int}
	 */
	private static function unsatisfiable(): array {
		return array(
			'status' => 416,
			'start'  => 0,
			'end'    => -1,
		);
	}
}
