<?php
/**
 * A place readers can be imported from directly.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

/**
 * Reads readers from another membership system, read only, a page at a time.
 *
 * Every page is a list of SourceRecord records. The records go through the
 * same plan and status matching, preview, and import as an uploaded file, so
 * a source never writes anything itself.
 *
 * @package PaywallProjectAccess
 */
interface ImportSource {

	/**
	 * Source ID, such as memberpress.
	 */
	public function id(): string;

	/**
	 * Name people know it by.
	 */
	public function label(): string;

	/**
	 * What this source holds here, or null when there is nothing to import.
	 * Cheap enough to run on every wizard load.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array;

	/**
	 * One page of records.
	 *
	 * @param string $cursor Where the last page ended; '' for the first page.
	 * @param int    $limit  Most records to return.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 */
	public function read( string $cursor, int $limit ): array;
}
