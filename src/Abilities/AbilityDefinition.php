<?php
/**
 * One PaywallProject ability, as the Abilities API expects it.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use Closure;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;

/**
 * Builds the `wp_register_ability()` arguments for one ability.
 *
 * @package PaywallProjectAccess
 */
final class AbilityDefinition {

	public const PREFIX   = 'paywallproject/';
	public const CATEGORY = 'paywallproject';

	private const TARGET_ID_MAX = 190;

	/**
	 * Constructor.
	 *
	 * @param string              $name          Name without the prefix, kebab-case.
	 * @param string              $label         Human-readable label.
	 * @param string              $description   What the ability does, for the client model.
	 * @param string              $capability    Capability the caller must hold.
	 * @param array<string,mixed> $input_schema  JSON Schema for the input.
	 * @param array<string,mixed> $output_schema JSON Schema for the output.
	 * @param Closure             $execute       `fn( array $input ): array|\WP_Error`.
	 * @param bool                $read_only     Changes nothing.
	 * @param bool                $destructive   May remove or irreversibly change something.
	 * @param bool                $idempotent    A repeat call with the same input has no further effect.
	 * @param Closure|null        $permission    `fn( array $input ): bool`, replacing the capability check when the answer depends on the input.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $description,
		public readonly string $capability,
		public readonly array $input_schema,
		public readonly array $output_schema,
		private readonly Closure $execute,
		public readonly bool $read_only = false,
		public readonly bool $destructive = false,
		public readonly bool $idempotent = false,
		private readonly ?Closure $permission = null
	) {}

	/**
	 * Name as registered, with the `paywallproject/` prefix.
	 */
	public function full_name(): string {
		return self::PREFIX . $this->name;
	}

	/**
	 * Whether the current user may call this ability.
	 *
	 * @param mixed $input Input the ability would run with.
	 */
	public function permission( mixed $input = null ): bool {
		if ( null !== $this->permission ) {
			return (bool) ( $this->permission )( is_array( $input ) ? $input : array() );
		}
		return current_user_can( $this->capability );
	}

	/**
	 * Run the ability.
	 *
	 * @param mixed $input Validated input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function execute( mixed $input ): mixed {
		if ( ! $this->read_only ) {
			$error = ( new RateLimiter() )->reserve();
			if ( null !== $error ) {
				return $error;
			}
		}
		return ( $this->execute )( is_array( $input ) ? $input : array() );
	}

	/**
	 * Run a local MCP write under an audit row and shape its failure. The
	 * input is redacted before it is recorded, and a target ID longer than
	 * the audit column keeps its start and gains a hash of the whole.
	 *
	 * @param Container           $container   DI container.
	 * @param string              $name        Ability name without the prefix.
	 * @param string              $target_type Target kind.
	 * @param string              $target_id   Target identifier.
	 * @param array<string,mixed> $input       Input to record.
	 * @param Closure             $write       `fn(): array`, may throw OperationException.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function audited( Container $container, string $name, string $target_type, string $target_id, array $input, Closure $write ): array|WP_Error {
		try {
			return $container->get( AuditLog::class )->record(
				ActorContext::mcp( get_current_user_id(), self::PREFIX . $name ),
				$target_type,
				strlen( $target_id ) > self::TARGET_ID_MAX ? substr( $target_id, 0, self::TARGET_ID_MAX - 33 ) . '#' . md5( $target_id ) : $target_id,
				(array) ToolsAbilities::redact_values( $input ),
				$write
			);
		} catch ( AuditUnavailableException $e ) {
			$e = AuditUnavailableException::for_staff();
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		}
	}

	/**
	 * Arguments for `wp_register_ability()`.
	 *
	 * @return array<string,mixed>
	 */
	public function args(): array {
		return array(
			'label'               => $this->label,
			'description'         => $this->description,
			'category'            => self::CATEGORY,
			'input_schema'        => $this->input_schema,
			'output_schema'       => $this->output_schema,
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'permission' ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => $this->read_only,
					'destructive' => $this->destructive,
					'idempotent'  => $this->idempotent,
				),
				'mcp'          => array( 'public' => false ),
				'show_in_rest' => false,
			),
		);
	}
}
