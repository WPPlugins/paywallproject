<?php
/**
 * Admin warning for levels Authorize.net cannot bill.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\AuthorizeNet;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Support\Settings;

/**
 * Lists recurring levels whose billing interval Authorize.net cannot bill, and warns about them.
 */
final class UnsupportedLevels {

	/**
	 * Levels Authorize.net cannot bill.
	 *
	 * @param array<int,Level> $levels Levels.
	 * @return array<int,Level>
	 */
	public static function filter( array $levels ): array {
		return array_values(
			array_filter(
				$levels,
				static fn( Level $level ): bool => ! AuthorizeNetGateway::supports_level( $level )
			)
		);
	}

	/**
	 * Print a warning naming those levels, when the Authorize.net integration is on.
	 *
	 * @param array<int,Level> $levels   Levels.
	 * @param Settings         $settings Site settings.
	 * @return void
	 */
	public static function render_notice( array $levels, Settings $settings ): void {
		if ( ! GatewayResolver::is_authorizenet_enabled( $settings ) ) {
			return;
		}
		$unsupported = self::filter( $levels );
		if ( empty( $unsupported ) ) {
			return;
		}
		$names = implode( ', ', array_map( static fn( Level $level ): string => $level->name, $unsupported ) );
		?>
		<div class="notice notice-warning inline" style="margin-bottom:12px">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: comma-separated level names. */
						__( 'Authorize.net can only bill recurring levels that renew every 7 to 365 days or every 1 to 12 months. Readers cannot buy these levels with Authorize.net: %s. Change their billing interval, or keep Stripe as the active gateway.', 'paywallproject' ),
						$names
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}
