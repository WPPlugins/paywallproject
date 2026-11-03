<?php
/**
 * Email abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;

/**
 * Abilities that read, change, and test email templates.
 *
 * @package PaywallProjectAccess
 */
final class EmailAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'get-email-template',
				label: __( 'Get email template', 'paywallproject' ),
				description: __( 'Read one email template as the Emails screen saves it: subject, body, and whether it is enabled. Pass level_id to read the version that level’s subscribers get, where the template supports a per-level version.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'key'      => self::key_schema(),
						'level_id' => self::level_id_schema(),
					),
					'required'             => array( 'key' ),
					'additionalProperties' => false,
				),
				output_schema: self::template_schema(),
				execute: static fn( array $input ): array => self::template_output( $container->get( EmailService::class ), (string) ( $input['key'] ?? '' ), isset( $input['level_id'] ) ? (int) $input['level_id'] : null ),
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'save-email-template',
				label: __( 'Save email template', 'paywallproject' ),
				description: __( 'Change one email template, as the Emails screen saves it. Pass any of subject, body, and enabled; the rest stay as they are. Pass level_id to change only the version that level’s subscribers get, where the template supports a per-level version. Read the template with get-email-template first.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'key'      => self::key_schema(),
						'level_id' => self::level_id_schema(),
						'subject'  => array( 'type' => 'string' ),
						'body'     => array( 'type' => 'string' ),
						'enabled'  => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'key' ),
					'minProperties'        => 2,
					'additionalProperties' => false,
				),
				output_schema: self::template_schema(),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$key      = (string) ( $input['key'] ?? '' );
					$level_id = isset( $input['level_id'] ) ? (int) $input['level_id'] : null;
					return AbilityDefinition::audited(
						$container,
						'save-email-template',
						'email_template',
						null === $level_id ? $key : $key . ':' . $level_id,
						$input,
						static function () use ( $container, $input, $key, $level_id ): array {
							$emails = $container->get( EmailService::class );
							$data   = array();
							if ( array_key_exists( 'enabled', $input ) ) {
								$data['enabled'] = (bool) $input['enabled'];
							}
							if ( array_key_exists( 'subject', $input ) ) {
								$data['subject'] = sanitize_text_field( (string) $input['subject'] );
							}
							if ( array_key_exists( 'body', $input ) ) {
								$data['body'] = $emails->sanitize_body( (string) $input['body'] );
							}
							if ( array() === $data ) {
								throw new OperationException( 'ppaccess_email_template_empty', __( 'Pass at least one of subject, body, and enabled.', 'paywallproject' ), 400 );
							}
							if ( null === $level_id ) {
								$emails->update_template( $key, $data );
							} else {
								self::level( $container, $level_id );
								if ( ! $emails->supports_level_override( $key ) ) {
									throw new OperationException( 'ppaccess_no_level_template', __( 'This template has no per-level version. Leave out level_id.', 'paywallproject' ), 400 );
								}
								$emails->update_level_template( $level_id, $key, $data );
							}
							return self::template_output( $emails, $key, $level_id );
						}
					);
				},
				idempotent: true
			),
			new AbilityDefinition(
				name: 'send-test-email',
				label: __( 'Send test email', 'paywallproject' ),
				description: __( 'Send one email template to one address with sample merge values, as the Send test button on the Emails screen does. Pass level_id to send that level’s version.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'key'      => self::key_schema(),
						'to'       => array(
							'type'   => 'string',
							'format' => 'email',
						),
						'level_id' => self::level_id_schema(),
					),
					'required'             => array( 'key', 'to' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'key'  => array( 'type' => 'string' ),
						'to'   => array( 'type' => 'string' ),
						'sent' => array( 'type' => 'boolean' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$key      = (string) ( $input['key'] ?? '' );
					$to       = sanitize_email( (string) ( $input['to'] ?? '' ) );
					$level_id = (int) ( $input['level_id'] ?? 0 );
					if ( ! is_email( $to ) ) {
						return new WP_Error( 'invalid_email', __( 'to must be an email address.', 'paywallproject' ), array( 'status' => 400 ) );
					}
					return AbilityDefinition::audited(
						$container,
						'send-test-email',
						'email_template',
						$key,
						$input,
						static function () use ( $container, $key, $to, $level_id ): array {
							$level_name = $level_id > 0 ? self::level( $container, $level_id )->name : __( 'Test Plan', 'paywallproject' );
							$emails     = $container->get( EmailService::class );
							if ( ! $emails->send_test( $key, $to, $level_id, $level_name ) ) {
								/* translators: %s: why the mail was not sent. */
								throw new OperationException( 'ppaccess_test_email_failed', sprintf( __( 'The test email was not sent: %s', 'paywallproject' ), $emails->last_error() ), 502 );
							}
							return array(
								'key'  => $key,
								'to'   => $to,
								'sent' => true,
							);
						}
					);
				}
			),
		);
	}

	/**
	 * A template's subject, body, and status.
	 *
	 * @param EmailService $emails   Email service.
	 * @param string       $key      Template key.
	 * @param int|null     $level_id Level whose version to read.
	 * @return array<string,mixed>
	 */
	private static function template_output( EmailService $emails, string $key, ?int $level_id ): array {
		$template = $emails->template( $key, $level_id );
		return array(
			'key'            => $key,
			'label'          => EmailService::TEMPLATES[ $key ] ?? $key,
			'subject'        => (string) ( $template['subject'] ?? '' ),
			'body'           => (string) ( $template['body'] ?? '' ),
			'enabled'        => (bool) ( $template['enabled'] ?? true ),
			'level_override' => null !== $level_id && $emails->supports_level_override( $key ) && $emails->has_level_override( $level_id, $key ),
		);
	}

	/**
	 * @param Container $container DI container.
	 * @param int       $level_id  Level ID.
	 * @return Level
	 * @throws OperationException When no level has the ID.
	 */
	private static function level( Container $container, int $level_id ): Level {
		$level = $container->get( LevelRepository::class )->find( $level_id );
		if ( null === $level ) {
			throw new OperationException( 'ppaccess_level_not_found', __( 'No level has this level_id. Find level IDs with list-levels.', 'paywallproject' ), 404 );
		}
		return $level;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function key_schema(): array {
		return array(
			'type' => 'string',
			'enum' => array_keys( EmailService::TEMPLATES ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function level_id_schema(): array {
		return array(
			'type'    => 'integer',
			'minimum' => 1,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function template_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'key'            => array( 'type' => 'string' ),
				'label'          => array( 'type' => 'string' ),
				'subject'        => array( 'type' => 'string' ),
				'body'           => array( 'type' => 'string' ),
				'enabled'        => array( 'type' => 'boolean' ),
				'level_override' => array( 'type' => 'boolean' ),
			),
		);
	}
}
