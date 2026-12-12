<?php
/**
 * Settings tabs for the donor CRM syncs (Givebutter, Little Green Light).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Integrations\Givebutter\GivebutterClient;
use PaywallProjectAccess\Integrations\LittleGreenLight\LittleGreenLightClient;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Error;

/**
 * Settings tabs for the donor CRM syncs.
 *
 * Everything below the switch hides while it is off. Lists that come from
 * the CRM (campaigns, funds, gift types) are read once a key is saved and
 * cached for ten minutes; if they can't be read, the value can be typed in.
 */
final class CrmSettingsPanel {

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Render the Givebutter tab.
	 *
	 * @param Settings $settings Site settings.
	 */
	public function render_givebutter( Settings $settings ): void {
		$api_key   = trim( (string) $settings->get( 'givebutter_api_key', '' ) );
		$campaigns = null;
		$error     = '';
		if ( '' !== $api_key ) {
			$campaigns = self::cached(
				'ppaccess_givebutter_campaigns_' . md5( $api_key ),
				static fn() => ( new GivebutterClient( $api_key ) )->campaigns(),
				$error
			);
		}
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Add new subscribers to Givebutter as contacts automatically, keep their level and status up to date with tags, and record their payments as Givebutter transactions.', 'paywallproject' ); ?></p>
		<?php $this->render_common( $settings, 'givebutter', __( 'Sync subscribers to Givebutter', 'paywallproject' ), __( 'In Givebutter, go to Settings → Integrations → API keys and create a key.', 'paywallproject' ), $api_key, null !== $campaigns, $error ); ?>
		<div class="ppaccess-form-row">
			<label for="givebutter_payments"><?php esc_html_e( 'Payments', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="givebutter_payments" name="givebutter_payments" value="1" <?php checked( (int) $settings->get( 'givebutter_payments', 1 ), 1 ); ?>> <?php esc_html_e( 'Record each payment as a Givebutter transaction', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Payments are recorded as made outside Givebutter, so Givebutter charges nothing and takes no fee. Refunds are not sent; mark them in Givebutter.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="givebutter_campaign_code"><?php esc_html_e( 'Campaign', 'paywallproject' ); ?></label>
			<div>
				<?php self::choice( 'givebutter_campaign_code', (string) $settings->get( 'givebutter_campaign_code', '' ), is_array( $campaigns ) ? $campaigns : null, __( '— No campaign —', 'paywallproject' ) ); ?>
				<p class="description"><?php esc_html_e( 'The campaign payments are recorded against. Optional.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="givebutter_fund_code"><?php esc_html_e( 'Fund code', 'paywallproject' ); ?></label>
			<div>
				<input id="givebutter_fund_code" name="givebutter_fund_code" type="text" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'givebutter_fund_code', '' ) ); ?>">
				<p class="description"><?php esc_html_e( 'The code of a Givebutter fund to record payments in. Optional.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php $this->render_how_it_works( 'Givebutter', __( 'tags', 'paywallproject' ) ); ?>
		</div>
		<?php
	}

	/**
	 * Render the Little Green Light tab.
	 *
	 * @param Settings $settings Site settings.
	 */
	public function render_lgl( Settings $settings ): void {
		$api_key = trim( (string) $settings->get( 'lgl_api_key', '' ) );
		$lists   = array();
		$error   = '';
		$ok      = false;
		if ( '' !== $api_key ) {
			$fetched = self::cached(
				'ppaccess_lgl_lists_' . md5( $api_key ),
				static function () use ( $api_key ) {
					$client = new LittleGreenLightClient( $api_key );
					$lists  = array();
					foreach ( array( 'gift_types', 'gift_categories', 'payment_types', 'campaigns', 'funds', 'appeals' ) as $list ) {
						$names = $client->names( $list );
						if ( $names instanceof WP_Error ) {
							return $names;
						}
						$lists[ $list ] = array_combine( $names, $names );
					}
					return $lists;
				},
				$error
			);
			$ok      = null !== $fetched;
			$lists   = is_array( $fetched ) ? $fetched : array();
		}
		$gift_fields = array(
			'lgl_gift_type'     => array( __( 'Gift type', 'paywallproject' ), 'gift_types', __( '— Gift —', 'paywallproject' ) ),
			'lgl_gift_category' => array( __( 'Gift category', 'paywallproject' ), 'gift_categories', __( '— None —', 'paywallproject' ) ),
			'lgl_payment_type'  => array( __( 'Payment type', 'paywallproject' ), 'payment_types', __( '— None —', 'paywallproject' ) ),
			'lgl_campaign'      => array( __( 'Campaign', 'paywallproject' ), 'campaigns', __( '— None —', 'paywallproject' ) ),
			'lgl_fund'          => array( __( 'Fund', 'paywallproject' ), 'funds', __( '— None —', 'paywallproject' ) ),
			'lgl_appeal'        => array( __( 'Appeal', 'paywallproject' ), 'appeals', __( '— None —', 'paywallproject' ) ),
		);
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Add new subscribers to Little Green Light as constituents automatically, keep their level and status up to date with groups, and record their payments as gifts.', 'paywallproject' ); ?></p>
		<?php $this->render_common( $settings, 'lgl', __( 'Sync subscribers to Little Green Light', 'paywallproject' ), __( 'In Little Green Light, go to Settings → Integration settings → LGL API and create a key.', 'paywallproject' ), $api_key, $ok, $error ); ?>
		<div class="ppaccess-form-row">
			<label for="lgl_payments"><?php esc_html_e( 'Payments', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="lgl_payments" name="lgl_payments" value="1" <?php checked( (int) $settings->get( 'lgl_payments', 1 ), 1 ); ?>> <?php esc_html_e( 'Record each payment as a gift', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Refunds are not sent; adjust the gift in Little Green Light.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php foreach ( $gift_fields as $key => [ $label, $list, $none ] ) : ?>
			<div class="ppaccess-form-row">
				<label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
				<div><?php self::choice( $key, (string) $settings->get( $key, '' ), $ok ? (array) ( $lists[ $list ] ?? array() ) : null, $none ); ?></div>
			</div>
		<?php endforeach; ?>
		<?php $this->render_how_it_works( 'Little Green Light', __( 'groups', 'paywallproject' ) ); ?>
		</div>
		<?php
	}

	/**
	 * The switch, then (inside the block it toggles, left open for the
	 * caller to fill and close) the key, connection, levels and tags rows.
	 *
	 * @param Settings $settings  Site settings.
	 * @param string   $id        CRM id (setting prefix).
	 * @param string   $switch_label Switch label.
	 * @param string   $key_help  Where to find a key.
	 * @param string   $api_key   Saved key.
	 * @param bool     $connected Whether the key worked.
	 * @param string   $error     Error when it didn't.
	 */
	private function render_common( Settings $settings, string $id, string $switch_label, string $key_help, string $api_key, bool $connected, string $error ): void {
		$enabled = 1 === (int) $settings->get( $id . '_enabled', 0 );
		$chosen  = array_map( 'intval', (array) $settings->get( $id . '_levels', array() ) );
		/** @var LevelRepository $level_repo */
		$level_repo = $this->container->get( LevelRepository::class );
		?>
		<div class="ppaccess-form-row">
			<label for="<?php echo esc_attr( $id ); ?>_enabled"><?php esc_html_e( 'Enable', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="<?php echo esc_attr( $id ); ?>_enabled" name="<?php echo esc_attr( $id ); ?>_enabled" value="1" data-ppaccess-toggle="#ppaccess-<?php echo esc_attr( $id ); ?>-options" <?php checked( $enabled ); ?>> <?php echo esc_html( $switch_label ); ?></label>
			</div>
		</div>
		<div id="ppaccess-<?php echo esc_attr( $id ); ?>-options" <?php echo $enabled ? '' : 'style="display:none"'; ?>>
		<div class="ppaccess-form-row">
			<label for="<?php echo esc_attr( $id ); ?>_api_key"><?php esc_html_e( 'API key', 'paywallproject' ); ?></label>
			<div>
				<input id="<?php echo esc_attr( $id ); ?>_api_key" name="<?php echo esc_attr( $id ); ?>_api_key" type="password" class="regular-text" autocomplete="new-password" spellcheck="false" value="<?php echo esc_attr( $api_key ); ?>">
				<p class="description"><?php echo esc_html( $key_help ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Connection', 'paywallproject' ); ?></label>
			<div>
				<?php if ( '' !== $api_key && $connected ) : ?>
					<span class="ppaccess-badge ppaccess-badge--success"><?php esc_html_e( 'Connected', 'paywallproject' ); ?></span>
				<?php else : ?>
					<span class="ppaccess-badge ppaccess-badge--neutral"><?php esc_html_e( 'Not connected', 'paywallproject' ); ?></span>
					<p class="description">
						<?php
						echo esc_html(
							'' === $api_key
								? __( 'Save your API key to connect.', 'paywallproject' )
								/* translators: %s: error message from the service. */
								: sprintf( __( 'The connection was refused: %s', 'paywallproject' ), $error )
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Levels', 'paywallproject' ); ?></label>
			<div>
				<?php foreach ( $level_repo->all() as $level ) : ?>
					<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $id ); ?>_levels[]" value="<?php echo (int) $level->id; ?>" <?php checked( in_array( (int) $level->id, $chosen, true ) ); ?>> <?php echo esc_html( $level->name ); ?></label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Add subscribers on these levels only. Leave all unticked to add every subscriber, free and paid.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="<?php echo esc_attr( $id ); ?>_tags"><?php esc_html_e( 'Level and status', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="<?php echo esc_attr( $id ); ?>_tags" name="<?php echo esc_attr( $id ); ?>_tags" value="1" <?php checked( (int) $settings->get( $id . '_tags', 1 ), 1 ); ?>> <?php esc_html_e( 'Keep each contact\'s level and status up to date', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Each contact gets their level\'s name, plus one of: Paid subscriber, Free subscriber, Payment failed or Lapsed subscriber. These change when the subscription does.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The closing "How it works" row.
	 *
	 * @param string $name CRM name.
	 * @param string $how  What carries level and status there (tags, groups).
	 */
	private function render_how_it_works( string $name, string $how ): void {
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'How it works', 'paywallproject' ); ?></label>
			<div>
				<p class="description"><?php esc_html_e( 'People are added once they become subscribers — after payment for paid levels. Their name, email, phone, mailing address, level and status are sent in the background, within a minute or so of a change. Someone already there with the same email is updated, not added twice.', 'paywallproject' ); ?></p>
				<p class="description">
					<?php
					/* translators: 1: service name, 2: what carries level and status there ("tags" or "groups"). */
					echo esc_html( sprintf( __( 'PaywallProject never deletes anyone from %1$s. When a subscription lapses, only their %2$s change.', 'paywallproject' ), $name, $how ) );
					?>
				</p>
				<p class="description">
					<?php
					/* translators: %s: service name. */
					echo esc_html( sprintf( __( 'To add the subscribers and payments you already have, use Sync to %s under PaywallProject → Tools.', 'paywallproject' ), $name ) );
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * A dropdown of choices from the CRM, or a text box when they couldn't
	 * be read. A saved value that isn't in the list stays selectable.
	 *
	 * @param string                    $name    Field name.
	 * @param string                    $value   Saved value.
	 * @param array<string,string>|null $choices Value => label, or null.
	 * @param string                    $none    Label for no choice.
	 */
	private static function choice( string $name, string $value, ?array $choices, string $none ): void {
		if ( null === $choices ) {
			printf( '<input id="%1$s" name="%1$s" type="text" class="regular-text" value="%2$s">', esc_attr( $name ), esc_attr( $value ) );
			return;
		}
		if ( '' !== $value && ! isset( $choices[ $value ] ) ) {
			$choices[ $value ] = $value;
		}
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html( $none ) );
		foreach ( $choices as $key => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( (string) $key ), selected( $value, (string) $key, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * A value from the CRM, cached for ten minutes.
	 *
	 * @param string   $key   Transient key.
	 * @param callable $fetch Returns the value or a WP_Error.
	 * @param string   $error Set to the error message on failure.
	 * @return array<string,mixed>|null Null on failure.
	 */
	private static function cached( string $key, callable $fetch, string &$error ): ?array {
		$value = get_transient( $key );
		if ( is_array( $value ) ) {
			return $value;
		}
		$value = $fetch();
		if ( $value instanceof WP_Error ) {
			$error = $value->get_error_message();
			return null;
		}
		$value = (array) $value;
		set_transient( $key, $value, 10 * MINUTE_IN_SECONDS );
		return $value;
	}
}
