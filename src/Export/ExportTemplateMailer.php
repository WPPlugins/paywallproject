<?php
/**
 * Emails saved subscriber exports every week.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Export;

use PaywallProjectAccess\Admin\FormHandlers\RunExportTemplateHandler;
use PaywallProjectAccess\Support\Logger;

/**
 * Sends each template that has recipients and a weekday, once on that day,
 * as the same file the Download button gives.
 *
 * The plugin's hourly heartbeat finds the templates due today and gives each
 * its own cron event, so a list too big to build in memory takes down only
 * its own email, not the other hourly jobs. The file goes out with the first
 * cron runs after midnight, site time. Like all WP-Cron work, a site with no
 * visits runs it late.
 */
final class ExportTemplateMailer {

	/** Template id => the site-time date (Y-m-d) it was last sent by the schedule. */
	public const SENT_OPTION = 'ppaccess_export_email_sent';

	/** Template id => array{day: string, n: int}, failed sends on that day. */
	public const TRIES_OPTION = 'ppaccess_export_email_tries';

	/** Cron hook that sends one template. Args: template id, site-time date. */
	public const SEND_HOOK = 'ppaccess_send_export_email';

	/** Sends a day gets before it waits for next week. */
	public const MAX_TRIES = 3;

	/** Larger files are not attached; mail services refuse them (SES takes 10 MB). */
	public const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;

	/**
	 * Constructor.
	 *
	 * @param ExportTemplateBuilder $builder Builds the rows.
	 * @param Logger|null           $logger  Event log.
	 */
	public function __construct(
		private readonly ExportTemplateBuilder $builder,
		private readonly ?Logger $logger = null
	) {}

	/**
	 * Hook the hourly check.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run' ) );
		add_action( self::SEND_HOOK, array( $this, 'deliver' ), 10, 2 );
	}

	/**
	 * Queue every template that is due today and was not sent today.
	 *
	 * @param int|null $now Unix time; defaults to now.
	 * @return string[] Ids of the templates queued.
	 */
	public function run( ?int $now = null ): array {
		$now   = $now ?? time();
		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$today = $local->format( 'Y-m-d' );
		$day   = (int) $local->format( 'w' );
		$sent  = (array) get_option( self::SENT_OPTION, array() );
		$all   = ExportTemplates::all();
		$done  = array();

		// Forget templates that were deleted, and failures from other days.
		$sent  = array_intersect_key( $sent, $all );
		$tries = array_filter(
			array_intersect_key( (array) get_option( self::TRIES_OPTION, array() ), $all ),
			static fn( $attempt ): bool => is_array( $attempt ) && ( $attempt['day'] ?? '' ) === $today
		);
		update_option( self::TRIES_OPTION, $tries, false );

		foreach ( $all as $id => $tpl ) {
			if ( ! ExportTemplates::is_emailed( $tpl ) || (int) $tpl['email_weekday'] !== $day || ( $sent[ $id ] ?? '' ) === $today ) {
				continue;
			}
			// Claim the day first, so an overlapping cron run can't send twice.
			$sent[ $id ] = $today;
			update_option( self::SENT_OPTION, $sent, false );
			$args = array( (string) $id, $today );
			if ( false === wp_next_scheduled( self::SEND_HOOK, $args ) ) {
				wp_schedule_single_event( $now, self::SEND_HOOK, $args );
			}
			$done[] = (string) $id;
		}
		return $done;
	}

	/**
	 * Send one queued template. A failed send hands the day back, so the next
	 * hourly run tries again, up to MAX_TRIES times.
	 *
	 * @param string   $id  Template id.
	 * @param string   $day Site-time date (Y-m-d) it was queued for.
	 * @param int|null $now Unix time; defaults to now.
	 * @return bool Whether it was sent.
	 */
	public function deliver( string $id, string $day, ?int $now = null ): bool {
		$tpl = ExportTemplates::find( $id );
		if ( null === $tpl || ! ExportTemplates::is_emailed( $tpl ) ) {
			return false;
		}
		$tries = (array) get_option( self::TRIES_OPTION, array() );
		if ( $this->send( $tpl, $now ) ) {
			unset( $tries[ $id ] );
			update_option( self::TRIES_OPTION, $tries, false );
			return true;
		}

		$n            = ( ( $tries[ $id ]['day'] ?? '' ) === $day ? (int) ( $tries[ $id ]['n'] ?? 0 ) : 0 ) + 1;
		$tries[ $id ] = array(
			'day' => $day,
			'n'   => $n,
		);
		update_option( self::TRIES_OPTION, $tries, false );
		if ( $n < self::MAX_TRIES ) {
			$sent = (array) get_option( self::SENT_OPTION, array() );
			if ( ( $sent[ $id ] ?? '' ) === $day ) {
				unset( $sent[ $id ] );
				update_option( self::SENT_OPTION, $sent, false );
			}
		}
		return false;
	}

	/**
	 * Email one template's file to its recipients.
	 *
	 * @param array<string,mixed> $tpl Normalized template.
	 * @param int|null            $now Unix time; defaults to now.
	 * @return bool Whether wp_mail() accepted the email.
	 */
	public function send( array $tpl, ?int $now = null ): bool {
		$to = (array) $tpl['email_recipients'];
		if ( array() === $to ) {
			return false;
		}
		$now     = $now ?? time();
		$payload = array(
			'template'   => (string) $tpl['id'],
			'name'       => (string) $tpl['name'],
			// Who was sent subscribers' details, by address.
			'recipients' => implode( ', ', $to ),
		);
		try {
			$file = RunExportTemplateHandler::file( $this->builder, $tpl );
		} catch ( \Throwable $e ) {
			$this->logger?->warning( 'export_email_failed', $payload + array( 'error' => $e->getMessage() ), 0 );
			return false;
		}
		$payload['rows'] = (int) $file['total'];

		$site    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$date    = wp_date( (string) get_option( 'date_format', 'F j, Y' ), $now );
		$subject = sprintf( /* translators: 1: site name, 2: export template name, 3: date. */ __( '[%1$s] %2$s for %3$s', 'paywallproject' ), $site, (string) $tpl['name'], $date );
		$limit   = (int) apply_filters( 'ppaccess_export_email_max_bytes', self::MAX_ATTACHMENT_BYTES, $tpl );

		if ( strlen( $file['bytes'] ) > $limit ) {
			// Too big to attach: say so, instead of failing every week.
			$ok = wp_mail( $to, $subject, self::too_large_body( $tpl, $file, $site, $date ) );
			$this->logger?->warning( $ok ? 'export_email_too_large' : 'export_email_failed', $payload + array( 'bytes' => strlen( $file['bytes'] ) ), 0 );
			return (bool) $ok;
		}

		$dir = trailingslashit( get_temp_dir() ) . 'ppaccess-export-' . strtolower( wp_generate_password( 12, false ) );
		wp_mkdir_p( $dir );
		$path = $dir . '/' . $file['name'];
		file_put_contents( $path, $file['bytes'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary attachment, deleted below.
		$ok = wp_mail( $to, $subject, self::body( $tpl, $file, $site, $date ), array(), array( $path ) );
		wp_delete_file( $path );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort temp cleanup.

		if ( $ok ) {
			$this->logger?->event( 'export_email_sent', $payload, 0 );
		} else {
			$this->logger?->warning( 'export_email_failed', $payload, 0 );
		}
		return (bool) $ok;
	}

	/**
	 * Plain-text body for a file too big to attach.
	 *
	 * @param array<string,mixed>                                          $tpl  Template.
	 * @param array{name: string, type: string, bytes: string, total: int} $file The file that was not attached.
	 * @param string                                                       $site Site name.
	 * @param string                                                       $date Formatted date.
	 * @return string
	 */
	private static function too_large_body( array $tpl, array $file, string $site, string $date ): string {
		$lines = array(
			sprintf( /* translators: 1: export template name, 2: site name, 3: date. */ __( 'The %1$s export from %2$s for %3$s is too large to attach to an email.', 'paywallproject' ), (string) $tpl['name'], $site, $date ),
			sprintf( /* translators: %d: number of subscribers in the file. */ _n( 'It lists %d subscriber.', 'It lists %d subscribers.', (int) $file['total'], 'paywallproject' ), (int) $file['total'] ),
			'',
			__( 'Download it from Tools > Export subscribers:', 'paywallproject' ),
			admin_url( 'admin.php?page=ppaccess-tools' ),
		);
		return implode( "\n", $lines );
	}

	/**
	 * Plain-text email body: what the file is and the count per level.
	 *
	 * @param array<string,mixed>                                          $tpl  Template.
	 * @param array{name: string, type: string, bytes: string, total: int} $file The attached file.
	 * @param string                                                       $site Site name.
	 * @param string                                                       $date Formatted date.
	 * @return string
	 */
	private static function body( array $tpl, array $file, string $site, string $date ): string {
		$lines = array(
			sprintf( /* translators: 1: export template name, 2: site name, 3: date. */ __( 'Attached is the %1$s export from %2$s for %3$s.', 'paywallproject' ), (string) $tpl['name'], $site, $date ),
			sprintf( /* translators: %d: number of subscribers in the file. */ _n( 'It lists %d subscriber.', 'It lists %d subscribers.', (int) $file['total'], 'paywallproject' ), (int) $file['total'] ),
			'',
			__( 'This file holds subscribers\' personal details. Please don\'t forward it.', 'paywallproject' ),
			'',
			__( 'This email is sent every week from Tools > Export subscribers. An administrator can change or stop it there.', 'paywallproject' ),
		);
		return implode( "\n", $lines );
	}
}
