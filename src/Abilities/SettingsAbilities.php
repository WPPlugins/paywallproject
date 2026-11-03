<?php
/**
 * Settings abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Registration\RegistrationFields;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\SettingsDescriptors;
use PaywallProjectAccess\Support\SettingsService;
use WP_Error;

/**
 * Abilities that read and change plugin settings.
 *
 * @package PaywallProjectAccess
 */
final class SettingsAbilities {

	public const REDACTED = '[redacted]';

	private const SECRET_PATH = '/secret|password|passwd|token|api_?key|_key$|publishable|credential|auth|webhook_url/i';

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'get-settings',
				label: __( 'Get settings', 'paywallproject' ),
				description: __( 'Read the plugin settings in one settings group. Stripe keys, webhook secrets and URLs, captcha keys, and any other credential read as [redacted]. Use get-system-status to see whether Stripe keys and a webhook secret are set.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'tab' => array(
							'type' => 'string',
							'enum' => array_keys( SettingsDescriptors::domains() ),
						),
					),
					'required'             => array( 'tab' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'tab'      => array( 'type' => 'string' ),
						'settings' => array( 'type' => 'object' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array {
					$tab      = (string) ( $input['tab'] ?? '' );
					$settings = $container->get( Settings::class );
					$values   = array();
					foreach ( SettingsDescriptors::domains()[ $tab ] ?? array() as $key => $descriptor ) {
						$values[ $key ] = self::read( (string) $key, $descriptor, $settings->get( (string) $key ) );
					}
					return array(
						'tab'      => $tab,
						'settings' => $values,
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'update-settings',
				label: __( 'Update settings', 'paywallproject' ),
				description: __( 'Change some settings in one settings group, as saving that tab of the Settings screen does, and leave the rest as they are. Read the group with get-settings first; settings takes the same keys. Values are cleaned the way the Settings screen cleans them, so check the stored values in the reply. Credentials (Stripe keys, webhook URLs and secrets, captcha keys, the Slack URL) are refused, and so are the restriction rules, bypass roles, comment gate levels, newsletter lists, paywall category copy, and AI Shield bots, which only the Settings screen can change.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'tab'      => array(
							'type' => 'string',
							'enum' => array_values( array_filter( array_keys( SettingsDescriptors::domains() ), static fn( string $domain ): bool => null !== SettingsService::tab_for( $domain ) ) ),
						),
						'settings' => array(
							'type'          => 'object',
							'minProperties' => 1,
							'description'   => __( 'Setting key => new value.', 'paywallproject' ),
						),
					),
					'required'             => array( 'tab', 'settings' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'tab'      => array( 'type' => 'string' ),
						'settings' => array( 'type' => 'object' ),
						'message'  => array( 'type' => 'string' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$tab         = (string) ( $input['tab'] ?? '' );
					$fields      = (array) ( $input['settings'] ?? array() );
					$descriptors = SettingsDescriptors::domains()[ $tab ] ?? array();
					$known       = array_merge( ...array_values( SettingsDescriptors::domains() ) );
					$logged      = array();
					foreach ( $fields as $key => $value ) {
						$descriptor     = $known[ $key ] ?? null;
						$logged[ $key ] = null === $descriptor || ! empty( $descriptor['secret_fields'] ) ? self::REDACTED : self::read( (string) $key, $descriptor, $value );
					}
					return AbilityDefinition::audited(
						$container,
						'update-settings',
						'settings',
						$tab,
						array(
							'tab'      => $tab,
							'settings' => $logged,
						),
						static function () use ( $container, $tab, $fields, $descriptors ): array {
							$saved  = $container->get( SettingsService::class )->update_fields( $tab, $fields );
							$stored = array();
							foreach ( $saved['values'] as $key => $value ) {
								$stored[ $key ] = self::read( (string) $key, $descriptors[ $key ] ?? array(), $value );
							}
							return array(
								'tab'      => $tab,
								'settings' => $stored,
								'message'  => $saved['message'],
							);
						}
					);
				},
				idempotent: true
			),
			new AbilityDefinition(
				name: 'save-registration-field',
				label: __( 'Save registration field', 'paywallproject' ),
				description: __( 'Add a field to the registration form, the account page, or both, as the Registration fields tab of the Settings screen does. meta_key names where the answer is stored; it must be new.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'label'     => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'meta_key'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A schema property, not a query.
							'type'    => 'string',
							'pattern' => '^[a-z0-9_-]+$',
						),
						'type'      => array(
							'type'    => 'string',
							'enum'    => SettingsService::REGISTRATION_FIELD_TYPES,
							'default' => 'text',
						),
						'required'  => array( 'type' => 'boolean' ),
						'locations' => array(
							'type'     => 'array',
							'items'    => array(
								'type' => 'string',
								'enum' => SettingsService::REGISTRATION_FIELD_LOCATIONS,
							),
							'minItems' => 1,
							'default'  => array( 'registration' ),
						),
					),
					'required'             => array( 'label', 'meta_key' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'field'  => array( 'type' => 'object' ),
						'fields' => array( 'type' => 'array' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$meta_key = (string) ( $input['meta_key'] ?? '' );
					return AbilityDefinition::audited(
						$container,
						'save-registration-field',
						'registration_field',
						$meta_key,
						$input,
						static function () use ( $container, $input, $meta_key ): array {
							$fields = $container->get( RegistrationFields::class )->fields();
							foreach ( $fields as $field ) {
								if ( (string) ( $field['meta_key'] ?? '' ) === $meta_key ) {
									/* translators: %s: meta key. */
									throw new OperationException( 'ppaccess_registration_field_exists', sprintf( __( 'A registration field already stores its answer in %s.', 'paywallproject' ), $meta_key ), 409 );
								}
							}
							$field = $container->get( SettingsService::class )->add_registration_field(
								$input + array(
									'type'      => 'text',
									'locations' => array( 'registration' ),
								)
							);
							return array(
								'field'  => $field,
								'fields' => array_merge( $fields, array( $field ) ),
							);
						}
					);
				}
			),
			new AbilityDefinition(
				name: 'send-test-webhook',
				label: __( 'Send test webhook', 'paywallproject' ),
				description: __( 'Send a sample payload for one event to one saved webhook, as the Send test button on the Webhooks tab does, whatever events the webhook subscribes to. webhook is the webhook\'s position in the webhooks list get-settings returns for the webhooks tab, counting from 0.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'webhook' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'event'   => array(
							'type'    => 'string',
							'enum'    => AnalyticsEventTypes::webhook_test_events(),
							'default' => AnalyticsEventTypes::SUBSCRIBER_CREATED,
						),
					),
					'required'             => array( 'webhook' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'webhook' => array( 'type' => 'integer' ),
						'event'   => array( 'type' => 'string' ),
						'sent'    => array( 'type' => 'boolean' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$index = (int) ( $input['webhook'] ?? -1 );
					$event = (string) ( $input['event'] ?? AnalyticsEventTypes::SUBSCRIBER_CREATED );
					$hooks = array_values( (array) $container->get( Settings::class )->get( 'webhooks', array() ) );
					if ( ! isset( $hooks[ $index ] ) || ! is_array( $hooks[ $index ] ) ) {
						return new WP_Error( 'webhook_not_found', __( 'No saved webhook is at this position. Read the webhooks tab with get-settings.', 'paywallproject' ), array( 'status' => 404 ) );
					}
					if ( ! in_array( $event, AnalyticsEventTypes::webhook_test_events(), true ) ) {
						return new WP_Error( 'invalid_event', __( 'This event has no test payload.', 'paywallproject' ), array( 'status' => 400 ) );
					}
					return AbilityDefinition::audited(
						$container,
						'send-test-webhook',
						'webhook',
						(string) $index,
						array(
							'webhook' => $index,
							'event'   => $event,
						),
						static function () use ( $container, $hooks, $index, $event ): array {
							$container->get( SettingsService::class )->send_test_webhook( $hooks[ $index ], $event );
							return array(
								'webhook' => $index,
								'event'   => $event,
								'sent'    => true,
							);
						}
					);
				}
			),
		);
	}

	/**
	 * A setting value as get-settings returns it. The descriptor's `secret` and
	 * `secret_fields` flags decide what is a credential; the path pattern
	 * catches anything credential-shaped a descriptor forgot to flag.
	 *
	 * @param string              $key        Setting key.
	 * @param array<string,mixed> $descriptor Setting descriptor.
	 * @param mixed               $value      Stored value.
	 */
	public static function read( string $key, array $descriptor, mixed $value ): mixed {
		if ( ! empty( $descriptor['secret'] ) ) {
			return self::REDACTED;
		}
		if ( ! empty( $descriptor['secret_fields'] ) && is_array( $value ) ) {
			foreach ( $value as $index => $row ) {
				if ( is_array( $row ) ) {
					foreach ( (array) $descriptor['secret_fields'] as $field ) {
						if ( array_key_exists( $field, $row ) ) {
							$value[ $index ][ $field ] = self::REDACTED;
						}
					}
				}
			}
		}
		return self::redact( $key, $value );
	}

	/**
	 * A setting value with every credential-shaped path inside it replaced.
	 *
	 * @param string $path  Setting path.
	 * @param mixed  $value Stored value.
	 */
	public static function redact( string $path, mixed $value ): mixed {
		if ( self::is_secret( $path ) ) {
			return self::REDACTED;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::redact( $path . '.' . $key, $item );
		}
		return $value;
	}

	/**
	 * Whether a setting path holds a credential.
	 *
	 * @param string $path Setting path.
	 */
	public static function is_secret( string $path ): bool {
		return 1 === preg_match( self::SECRET_PATH, $path );
	}
}
