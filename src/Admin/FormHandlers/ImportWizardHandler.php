<?php
/**
 * AJAX steps of the Tools → Import subscribers wizard.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\Pages\ImportWizardPanel;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Migration\LeakyPaywallHistory;
use PaywallProjectAccess\Migration\LeakyPaywallSettings;
use PaywallProjectAccess\Migration\Sources\ImportSources;
use PaywallProjectAccess\Migration\Sources\LeakyPaywallSource;
use PaywallProjectAccess\Migration\SubscriberImporter;
use PaywallProjectAccess\Migration\SubscriberImportService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

/**
 * The wizard converts the export in the browser, then sends it here in
 * chunks. Each chunk is previewed by the same service the MCP tools use and
 * returns its own token; importing sends those tokens back one at a time, so
 * no single request has to handle a whole file.
 *
 * @package PaywallProjectAccess
 */
final class ImportWizardHandler {

	public const NONCE = 'ppaccess_import_wizard';

	public const CHUNK = 100;

	public const OPERATION = 'import-subscribers';

	/**
	 * Fields a row may carry, as the preview service reads them.
	 *
	 * @var list<string>
	 */
	private const FIELDS = array( 'ref', 'email', 'first_name', 'last_name', 'level', 'level_id', 'status', 'expires', 'customer_id', 'subscription_id', 'gateway', 'phone', 'resubscribe', 'note' );

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_import_preview', array( $this, 'preview' ) );
		add_action( 'wp_ajax_ppaccess_import_apply', array( $this, 'apply' ) );
		add_action( 'wp_ajax_ppaccess_import_source_read', array( $this, 'source_read' ) );
		add_action( 'wp_ajax_ppaccess_import_source_connect', array( $this, 'source_connect' ) );
		add_action( 'wp_ajax_ppaccess_import_source_forget', array( $this, 'source_forget' ) );
		add_action( 'wp_ajax_ppaccess_import_lp_settings', array( $this, 'lp_settings' ) );
		add_action( 'wp_ajax_ppaccess_import_lp_settings_apply', array( $this, 'lp_settings_apply' ) );
		add_action( 'wp_ajax_ppaccess_import_lp_settings_undo', array( $this, 'lp_settings_undo' ) );
		add_action( 'wp_ajax_ppaccess_import_lp_history', array( $this, 'lp_history' ) );
		// The retired Leaky Paywall importer's batch call, from a page opened before the update.
		add_action( 'wp_ajax_ppaccess_migration_batch', array( $this, 'retired_batch' ) );
	}

	/**
	 * What bringing over Leaky Paywall's settings would change, and whether a
	 * copy from an earlier run can be put back.
	 *
	 * @return void
	 */
	public function lp_settings(): void {
		$this->guard();
		$this->run(
			function (): array {
				$lp     = $this->lp_settings_service();
				$backup = $lp->backup();
				if ( ! $lp->available() ) {
					throw new OperationException( 'ppaccess_import_lp_no_settings', __( 'There are no Leaky Paywall settings on this site.', 'paywallproject' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON; the script escapes it.
				}
				return array(
					'diff'   => $lp->diff(),
					'backup' => null === $backup ? null : wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $backup['saved_at'] ),
				);
			}
		);
	}

	/**
	 * Save Leaky Paywall's settings over PaywallProject's, keeping a copy.
	 *
	 * @return void
	 */
	public function lp_settings_apply(): void {
		$this->guard();
		$this->run(
			function (): array {
				$lp = $this->lp_settings_service();
				if ( ! $lp->available() ) {
					throw new OperationException( 'ppaccess_import_lp_no_settings', __( 'There are no Leaky Paywall settings on this site.', 'paywallproject' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON; the script escapes it.
				}
				return $lp->apply( get_current_user_id() );
			}
		);
	}

	/**
	 * Put back the settings saved before Leaky Paywall's were applied.
	 *
	 * @return void
	 * @throws OperationException When there is nothing to put back.
	 */
	public function lp_settings_undo(): void {
		$this->guard();
		$this->run( fn(): array => $this->lp_settings_service()->undo() ?? throw new OperationException( 'ppaccess_import_lp_no_backup', __( 'There are no saved settings to put back.', 'paywallproject' ), 404 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON; the script escapes it.
	}

	/**
	 * Bring over Leaky Paywall's group accounts, or one page of its payments,
	 * with the wizard's plan-to-level matches.
	 *
	 * @return void
	 */
	public function lp_history(): void {
		$this->guard();
		$phase  = isset( $_POST['phase'] ) ? sanitize_key( wp_unslash( (string) $_POST['phase'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( (string) $_POST['offset'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$map    = json_decode( isset( $_POST['plan_map'] ) ? (string) wp_unslash( $_POST['plan_map'] ) : '', true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; level_map() keeps only plan keys and positive IDs.
		$levels = LeakyPaywallHistory::level_map( is_array( $map ) ? $map : array() );
		$this->run(
			function () use ( $phase, $offset, $levels ): array {
				$history = $this->container->get( LeakyPaywallHistory::class );
				if ( 'groups' === $phase ) {
					return $history->groups( $levels );
				}
				if ( 'payments' === $phase ) {
					return $history->payments( $levels, $offset );
				}
				throw new OperationException( 'ppaccess_import_lp_phase', __( 'Unknown step.', 'paywallproject' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON; the script escapes it.
			}
		);
	}

	/**
	 * The old Leaky Paywall importer is gone; point to the wizard.
	 *
	 * @return void
	 */
	public function retired_batch(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			$this->fail( 'ppaccess_forbidden', __( 'You do not have permission to import subscribers.', 'paywallproject' ), 403 );
		}
		wp_send_json_error(
			array(
				'code'    => 'ppaccess_migrator_moved',
				'message' => __( 'The Leaky Paywall importer moved to Tools → Import subscribers. Reload the page.', 'paywallproject' ),
				'url'     => ImportWizardPanel::url( LeakyPaywallSource::ID ),
			),
			410
		);
	}

	/**
	 * Read one page of readers straight from a source. The browser matches
	 * plans and statuses, then sends the rows to preview() like a file's.
	 *
	 * @return void
	 */
	public function source_read(): void {
		$this->guard();
		$id     = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$cursor = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cursor'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$this->run(
			function () use ( $id, $cursor ): array {
				$page = $this->sources()->source( $id, get_current_user_id() )->read( $cursor, ImportSources::page_size( $id ) );
				return array(
					'records'     => $page['records'],
					'next_cursor' => $page['next_cursor'],
					'total'       => $page['total'],
					'done'        => null === $page['next_cursor'],
				);
			}
		);
	}

	/**
	 * Check a pasted Ghost or Memberful key by reading with it, and keep it
	 * for this admin for an hour. The key is never sent back.
	 *
	 * @return void
	 */
	public function source_connect(): void {
		$this->guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$id    = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : '';
		$input = array(
			'url' => isset( $_POST['url'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['url'] ) ) : '',
			'key' => isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->run( fn(): array => $this->sources()->connect( $id, get_current_user_id(), $input ) );
	}

	/**
	 * Forget this admin's key for a source.
	 *
	 * @return void
	 */
	public function source_forget(): void {
		$this->guard();
		$id = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$this->sources()->forget( $id, get_current_user_id() );
		wp_send_json_success( array( 'forgotten' => true ) );
	}

	/**
	 * Preview one chunk of rows.
	 *
	 * @return void
	 */
	public function preview(): void {
		$this->guard();
		$rows = json_decode( isset( $_POST['rows'] ) ? (string) wp_unslash( $_POST['rows'] ) : '', true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; each value is sanitized by self::rows() and the service.
		if ( ! is_array( $rows ) || count( $rows ) > self::CHUNK ) {
			/* translators: %d: most rows per request. */
			$this->fail( 'ppaccess_import_bad_chunk', sprintf( __( 'Send between 1 and %d rows per request.', 'paywallproject' ), self::CHUNK ), 400 );
		}
		$this->run( fn(): array => $this->service()->preview( self::rows( $rows ), $this->actor() ) );
	}

	/**
	 * Import one previewed chunk by its token.
	 *
	 * @return void
	 */
	public function apply(): void {
		$this->guard();
		$token = isset( $_POST['import_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['import_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$this->run( fn(): array => $this->service()->import( $token, $this->actor() ) );
	}

	/**
	 * Keep only the fields the service reads, as strings.
	 *
	 * @param array<int,mixed> $rows Decoded rows.
	 * @return list<array<string,string>>
	 */
	public static function rows( array $rows ): array {
		$fields = array_merge( self::FIELDS, array_map( static fn( string $line ): string => 'shipping_' . $line, SubscriberImporter::SHIPPING_LINES ) );
		$clean  = array();
		foreach ( $rows as $row ) {
			$kept = array();
			foreach ( $fields as $field ) {
				$value = is_array( $row ) ? ( $row[ $field ] ?? null ) : null;
				if ( is_scalar( $value ) ) {
					$kept[ $field ] = (string) $value;
				}
			}
			$clean[] = $kept;
		}
		return $clean;
	}

	/**
	 * Check the nonce and the capability, or answer with an error.
	 *
	 * @return void
	 */
	private function guard(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			$this->fail( 'ppaccess_forbidden', __( 'You do not have permission to import subscribers.', 'paywallproject' ), 403 );
		}
	}

	/**
	 * @param \Closure $call `fn(): array`, may throw OperationException.
	 * @return void
	 */
	private function run( \Closure $call ): void {
		try {
			wp_send_json_success( $call() );
		} catch ( OperationException $e ) {
			$this->fail( $e->operation_code(), $e->getMessage(), $e->status() );
		}
	}

	/**
	 * @param string $code    Error code.
	 * @param string $message What went wrong.
	 * @param int    $status  HTTP status.
	 * @return never
	 */
	private function fail( string $code, string $message, int $status ): never {
		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
		exit;
	}

	/**
	 * @return SubscriberImportService
	 */
	private function service(): SubscriberImportService {
		return $this->container->get( SubscriberImportService::class );
	}

	/**
	 * @return LeakyPaywallSettings
	 */
	private function lp_settings_service(): LeakyPaywallSettings {
		return $this->container->get( LeakyPaywallSettings::class );
	}

	/**
	 * @return ImportSources
	 */
	private function sources(): ImportSources {
		return $this->container->get( ImportSources::class );
	}

	/**
	 * @return ActorContext
	 */
	private function actor(): ActorContext {
		return ActorContext::admin( get_current_user_id(), self::OPERATION );
	}
}
