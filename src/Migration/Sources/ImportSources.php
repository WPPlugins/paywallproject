<?php
/**
 * The places readers can be imported from directly.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Integrations\WooCommerce\MappingRepository;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Finds which sources have readers here and builds a reader for one.
 *
 * Same-site sources (Leaky Paywall, MemberPress, Paid Memberships Pro,
 * Restrict Content Pro, WooCommerce Subscriptions) are found by their tables
 * or user meta, so they show up even with the plugin deactivated. Stripe is the account PaywallProject is
 * connected to. Ghost and Memberful need an API key, which the admin pastes
 * once; it is kept encrypted for that admin for an hour.
 *
 * @package PaywallProjectAccess
 */
final class ImportSources {

	public const SITE = array( LeakyPaywallSource::ID, 'memberpress', 'pmpro', 'rcp', 'woocommerce' );

	public const HOSTED = array( 'stripe', 'ghost', 'memberful' );

	/** Records per page from a same-site source. */
	public const SITE_PAGE = 200;

	/**
	 * Levels here, read once.
	 *
	 * @var list<array{id:int,name:string,slug:string,stripe_price_id:string,stripe_product_id:string}>|null
	 */
	private ?array $level_list = null;

	/**
	 * @param SourceDb          $db          Database.
	 * @param LevelRepository   $levels      Levels.
	 * @param StripeGateway     $stripe      Stripe.
	 * @param Settings          $settings    Settings.
	 * @param SourceCredentials $credentials Pasted API keys.
	 * @param SourceHttp        $http        HTTP for Ghost and Memberful.
	 * @param Closure|null      $clock       `fn(): int`, for tests.
	 * @param bool|null         $wcs_api     Whether WooCommerce Subscriptions' API is there; null to check.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly LevelRepository $levels,
		private readonly StripeGateway $stripe,
		private readonly Settings $settings,
		private readonly SourceCredentials $credentials,
		private readonly SourceHttp $http,
		private readonly ?Closure $clock = null,
		private readonly ?bool $wcs_api = null
	) {}

	/**
	 * Every source ID, as the MCP tool takes them.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_merge( self::SITE, self::HOSTED );
	}

	/**
	 * What the wizard offers: same-site sources that have readers, Stripe
	 * when it is connected, and Ghost and Memberful, which need a key.
	 * Leaky Paywall's entry also has `extras`: its group accounts and payments.
	 *
	 * @param int $user_id Admin.
	 * @return list<array<string,mixed>>
	 */
	public function catalog( int $user_id ): array {
		$found = array();
		foreach ( self::SITE as $id ) {
			$source = $this->build( $id, $user_id );
			$detect = null === $source ? null : $source->detect();
			if ( null !== $source && null !== $detect ) {
				$entry = $this->entry( $source, 'site', $detect, true );
				if ( $source instanceof LeakyPaywallSource ) {
					$entry['extras'] = $source->extras();
				}
				$found[] = $entry;
			}
		}
		$stripe = $this->build( 'stripe', $user_id );
		$detect = null === $stripe ? null : $stripe->detect();
		if ( null !== $stripe && null !== $detect ) {
			$found[] = $this->entry( $stripe, 'stripe', $detect, true );
		}
		foreach ( array(
			'ghost'     => 'Ghost',
			'memberful' => 'Memberful',
		) as $id => $label ) {
			$found[] = array(
				'id'        => $id,
				'label'     => $label,
				'kind'      => 'key',
				'members'   => null,
				'summary'   => '',
				'warning'   => '',
				'connected' => $this->credentials->has( $user_id, $id ),
			);
		}
		return $found;
	}

	/**
	 * A reader for a source that has readers and, for Ghost and Memberful,
	 * a key from this admin.
	 *
	 * @param string $id      Source ID.
	 * @param int    $user_id Admin.
	 * @throws OperationException When the source is unknown, empty here, or not connected.
	 */
	public function source( string $id, int $user_id ): ImportSource {
		if ( ! in_array( $id, self::ids(), true ) ) {
			/* translators: %s: allowed sources. */
			throw new OperationException( 'ppaccess_import_source_unknown', sprintf( __( 'Unknown source. Use one of: %s.', 'paywallproject' ), implode( ', ', self::ids() ) ), 400 );
		}
		$source = $this->build( $id, $user_id );
		if ( null === $source ) {
			throw new OperationException(
				'ppaccess_import_source_not_connected',
				'stripe' === $id
					? __( 'Stripe is not connected to PaywallProject. Connect it under Settings → Stripe first.', 'paywallproject' )
					/* translators: %s: Ghost or Memberful. */
					: sprintf( __( 'Connect %s first: in PaywallProject → Tools → Import subscribers, choose it and paste its API key. The key stays on this site for an hour, for you only, and is never shown to an AI app.', 'paywallproject' ), 'ghost' === $id ? 'Ghost' : 'Memberful' ),
				409
			);
		}
		if ( in_array( $id, self::SITE, true ) && null === $source->detect() ) {
			/* translators: %s: plugin name. */
			throw new OperationException( 'ppaccess_import_source_empty', sprintf( __( 'There are no %s members on this site to import.', 'paywallproject' ), $source->label() ), 404 );
		}
		return $source;
	}

	/**
	 * Check a pasted Ghost or Memberful key by reading with it, then keep it
	 * for this admin.
	 *
	 * @param string               $id      ghost or memberful.
	 * @param int                  $user_id Admin.
	 * @param array<string,string> $input   url and key.
	 * @return array{id:string,label:string,kind:string,members:int|null,summary:string,warning:string,connected:bool}
	 * @throws OperationException When the address or key is wrong.
	 */
	public function connect( string $id, int $user_id, array $input ): array {
		$key = trim( (string) ( $input['key'] ?? '' ) );
		if ( 'ghost' === $id ) {
			$url = GhostSource::normalize_url( (string) ( $input['url'] ?? '' ) );
			if ( null === $url ) {
				throw new OperationException( 'ppaccess_import_source_url', __( 'Enter your Ghost admin address, such as https://yoursite.ghost.io.', 'paywallproject' ), 400 );
			}
			if ( ! GhostSource::valid_key( $key ) ) {
				throw new OperationException( 'ppaccess_import_source_key', __( 'That isn\'t a Ghost Admin API key. Copy the Admin API key (two parts joined by a colon) from Ghost Settings → Advanced → Integrations → your custom integration.', 'paywallproject' ), 400 );
			}
			$source = new GhostSource( $url, $key, $this->level_list(), $this->http, $this->clock );
		} elseif ( 'memberful' === $id ) {
			$url = MemberfulSource::normalize_url( (string) ( $input['url'] ?? '' ) );
			if ( null === $url ) {
				throw new OperationException( 'ppaccess_import_source_url', __( 'Enter your Memberful account address, such as yoursite.memberful.com.', 'paywallproject' ), 400 );
			}
			if ( strlen( $key ) < 16 || 1 === preg_match( '/\s/', $key ) ) {
				throw new OperationException( 'ppaccess_import_source_key', __( 'That isn\'t a Memberful API key. Copy it from Memberful Settings → Custom applications → your application.', 'paywallproject' ), 400 );
			}
			$source = new MemberfulSource( $url, $key, $this->level_list(), $this->http, $this->clock );
		} else {
			throw new OperationException( 'ppaccess_import_source_unknown', __( 'Only Ghost and Memberful take an API key.', 'paywallproject' ), 400 );
		}
		$detect = $source->detect();
		$this->credentials->put(
			$user_id,
			$id,
			array(
				'url' => $url,
				'key' => $key,
			)
		);
		return $this->entry( $source, 'key', (array) $detect, true );
	}

	/**
	 * Forget an admin's key for a source.
	 *
	 * @param string $id      Source ID.
	 * @param int    $user_id Admin.
	 * @return void
	 */
	public function forget( string $id, int $user_id ): void {
		$this->credentials->forget( $user_id, $id );
	}

	/**
	 * Records per page for a source.
	 *
	 * @param string $id Source ID.
	 */
	public static function page_size( string $id ): int {
		return in_array( $id, self::SITE, true ) ? self::SITE_PAGE : StripeSource::PAGE;
	}

	/**
	 * A warning about what happens after importing from a source, or ''.
	 *
	 * @param string $id Source ID.
	 */
	public function warning( string $id ): string {
		if ( 'woocommerce' === $id && 1 !== (int) $this->settings->get( 'woocommerce_enabled', 0 ) ) {
			return __( 'Turn on the WooCommerce integration under PaywallProject → Settings → WooCommerce (Enable WooCommerce payments) before you import, so WooCommerce renewals keep these readers\' access up to date.', 'paywallproject' );
		}
		return '';
	}

	/**
	 * @param string $id      Source ID.
	 * @param int    $user_id Admin, for keys.
	 */
	private function build( string $id, int $user_id ): ?ImportSource {
		$levels = $this->level_list();
		$mode   = $this->stripe->mode();
		switch ( $id ) {
			case LeakyPaywallSource::ID:
				return new LeakyPaywallSource( $this->db, $levels, $mode, LeakyPaywallSource::stored_settings(), LeakyPaywallSource::site_suffix(), $this->clock );
			case 'memberpress':
				return new MemberPressSource( $this->db, $levels, $mode, $this->clock );
			case 'pmpro':
				return new PmproSource( $this->db, $levels, $mode, $this->clock );
			case 'rcp':
				return new RestrictContentSource( $this->db, $levels, $this->clock );
			case 'woocommerce':
				return new WooSubscriptionsSource( $this->db, $levels, new MappingRepository(), $this->wcs_api, $this->clock );
			case 'stripe':
				return $this->stripe->is_configured() ? new StripeSource( $this->stripe, $levels ) : null;
			case 'ghost':
			case 'memberful':
				$keys = $this->credentials->get( $user_id, $id );
				if ( null === $keys ) {
					return null;
				}
				return 'ghost' === $id
					? new GhostSource( (string) ( $keys['url'] ?? '' ), (string) ( $keys['key'] ?? '' ), $levels, $this->http, $this->clock )
					: new MemberfulSource( (string) ( $keys['url'] ?? '' ), (string) ( $keys['key'] ?? '' ), $levels, $this->http, $this->clock );
		}
		return null;
	}

	/**
	 * @param ImportSource        $source    Source.
	 * @param string              $kind      site, stripe, or key.
	 * @param array<string,mixed> $detect    What detect() found.
	 * @param bool                $connected Whether it can be read now.
	 * @return array{id:string,label:string,kind:string,members:int|null,summary:string,warning:string,connected:bool}
	 */
	private function entry( ImportSource $source, string $kind, array $detect, bool $connected ): array {
		return array(
			'id'        => $source->id(),
			'label'     => $source->label(),
			'kind'      => $kind,
			'members'   => isset( $detect['members'] ) ? (int) $detect['members'] : null,
			'summary'   => (string) ( $detect['summary'] ?? '' ),
			'warning'   => $this->warning( $source->id() ),
			'connected' => $connected,
		);
	}

	/**
	 * @return list<array{id:int,name:string,slug:string,stripe_price_id:string,stripe_product_id:string}>
	 */
	private function level_list(): array {
		$this->level_list ??= array_values(
			array_map(
				static fn( Level $level ): array => array(
					'id'                => (int) $level->id,
					'name'              => (string) $level->name,
					'slug'              => (string) $level->slug,
					'stripe_price_id'   => (string) $level->stripe_price_id,
					'stripe_product_id' => (string) $level->stripe_product_id,
				),
				$this->levels->all()
			)
		);
		return $this->level_list;
	}
}
