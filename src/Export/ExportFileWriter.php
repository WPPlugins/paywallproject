<?php
/**
 * Writes subscriber exports as CSV or XLSX.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Export;

/**
 * CSV and a minimal, dependency-free XLSX writer.
 *
 * Every XLSX cell is an inline string with the Text number format ("@"), so
 * Excel and Numbers keep ZIP codes such as 01450 and 01450-1234 as typed,
 * and a cell edited later stays text.
 *
 * A CSV has no cell types. The file holds 01450, but Excel and Numbers turn
 * it into the number 1450 when they open a CSV. Mail-house software reads
 * the raw text and keeps the zero, so CSV values are never wrapped in
 * ="01450"-style formulas; pick XLSX for a file people open in a spreadsheet.
 */
final class ExportFileWriter {

	/** Built-in number format 49 is Text ("@"). */
	private const STYLE_TEXT = 1;

	/** Text format in bold, for the header row. */
	private const STYLE_HEADER = 2;

	/**
	 * Whether this PHP can write XLSX.
	 *
	 * @return bool
	 */
	public static function xlsx_available(): bool {
		return class_exists( \ZipArchive::class );
	}

	/**
	 * Spreadsheet-safe cell: a leading = + - @ is prefixed with a quote so it
	 * cannot run as a formula.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	public static function safe( string $value ): string {
		return ( '' !== $value && 1 === preg_match( '/^[\s\x00-\x1F]*[=+\-@]/', $value ) ) ? "'" . $value : $value;
	}

	/**
	 * CSV text.
	 *
	 * @param string[]            $header Header row.
	 * @param array<int,string[]> $rows   Rows.
	 * @param bool                $bom    Prefix a UTF-8 byte order mark (helps Excel).
	 * @return string
	 */
	public static function csv( array $header, array $rows, bool $bom = false ): string {
		$h = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		fputcsv( $h, $header, ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $h, array_map( array( self::class, 'safe' ), $row ), ',', '"', '' );
		}
		rewind( $h );
		$out = (string) stream_get_contents( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		return ( $bom ? "\xEF\xBB\xBF" : '' ) . $out;
	}

	/**
	 * XLSX bytes: the rows on sheet 1 and the count per level on sheet 2.
	 *
	 * @param string[]            $header Header row.
	 * @param array<int,string[]> $rows   Rows.
	 * @param array<string,int>   $counts Count per level.
	 * @return string
	 */
	public static function xlsx( array $header, array $rows, array $counts ): string {
		$count_rows = array();
		foreach ( $counts as $level => $n ) {
			$count_rows[] = array( (string) $level, (string) $n );
		}
		$count_rows[] = array( __( 'Total', 'paywallproject' ), (string) array_sum( $counts ) );

		$file = (string) tempnam( get_temp_dir(), 'ppx' );
		$zip  = new \ZipArchive();
		$zip->open( $file, \ZipArchive::OVERWRITE | \ZipArchive::CREATE );
		$zip->addFromString( '[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>' );
		$zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Subscribers" sheetId="1" r:id="rId1"/><sheet name="Levels" sheetId="2" r:id="rId2"/></sheets></workbook>' );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>' );
		$zip->addFromString( 'xl/styles.xml', self::styles() );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', self::sheet( array_merge( array( $header ), $rows ) ) );
		$zip->addFromString( 'xl/worksheets/sheet2.xml', self::sheet( array_merge( array( array( __( 'Level', 'paywallproject' ), __( 'Subscribers', 'paywallproject' ) ) ), $count_rows ) ) );
		$zip->close();
		$bytes = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
		wp_delete_file( $file );
		return $bytes;
	}

	/**
	 * Cell formats: 0 default, STYLE_TEXT, STYLE_HEADER.
	 *
	 * @return string
	 */
	private static function styles(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
			. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
			. '<xf numFmtId="49" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}

	/**
	 * One worksheet of inline text cells; the first row is the header.
	 *
	 * @param array<int,string[]> $rows Rows.
	 * @return string
	 */
	private static function sheet( array $rows ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
		foreach ( array_values( $rows ) as $r => $row ) {
			$style = 0 === $r ? self::STYLE_HEADER : self::STYLE_TEXT;
			$xml  .= '<row r="' . ( $r + 1 ) . '">';
			foreach ( array_values( $row ) as $c => $value ) {
				$text = htmlspecialchars( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
				$xml .= '<c r="' . self::col( $c ) . ( $r + 1 ) . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
			}
			$xml .= '</row>';
		}
		return $xml . '</sheetData></worksheet>';
	}

	/**
	 * Column letters for a zero-based index.
	 *
	 * @param int $i Index.
	 * @return string
	 */
	private static function col( int $i ): string {
		$s = '';
		for ( ++$i; $i > 0; $i = intdiv( $i - 1, 26 ) ) {
			$s = chr( 65 + ( $i - 1 ) % 26 ) . $s;
		}
		return $s;
	}

	/**
	 * File name for a download: the template name and today's date.
	 *
	 * @param array<string,mixed> $tpl Template.
	 * @param string              $ext csv or xlsx.
	 * @return string
	 */
	public static function filename( array $tpl, string $ext ): string {
		$slug = sanitize_title( (string) $tpl['name'] );
		return ( '' !== $slug ? $slug : 'subscribers' ) . '-' . wp_date( 'Y-m-d', time() ) . '.' . $ext;
	}
}
