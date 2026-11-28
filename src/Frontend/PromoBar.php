<?php
/**
 * A promo bar for the add-ons a signed-in reader can still add.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Integrations\Minilytics\Tracker as MinilyticsTracker;
use PaywallProjectAccess\Support\Settings;

/**
 * An optional bar at the top of every page, for a sale like Black Friday.
 * Signed-in readers with a live plan see it while their level offers
 * something they don't have yet. Visitors who aren't signed in can get a
 * version of their own, when the publisher turns it on. Its button opens My Account with the
 * "Add to your subscription" box open, so buying takes one more click on the
 * card they already pay with.
 *
 * Off unless a publisher turns it on under Products. A failed-payment strip
 * takes its place while one shows.
 */
final class PromoBar {

	/**
	 * Settings keys.
	 */
	public const ENABLED = 'promo_bar_enabled';
	public const MESSAGE = 'promo_bar_message';
	public const BUTTON  = 'promo_bar_button';
	public const STARTS  = 'promo_bar_starts';
	public const ENDS    = 'promo_bar_ends';
	public const ITEMS   = 'promo_bar_items';

	/**
	 * Settings keys for the version visitors who aren't signed in see.
	 */
	public const GUEST_ENABLED = 'promo_bar_guest_enabled';
	public const GUEST_MESSAGE = 'promo_bar_guest_message';
	public const GUEST_BUTTON  = 'promo_bar_guest_button';

	/**
	 * The query arg My Account opens the add box for.
	 */
	public const QUERY_ARG = 'ppaccess_promo';

	/**
	 * Whether the bar was already printed on this request.
	 *
	 * @var bool
	 */
	private bool $printed = false;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Site settings.
	 * @param ExtraService  $extras   What a reader can add.
	 * @param PastDueNotice $past_due The failed-payment strip, which wins.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ExtraService $extras,
		private readonly PastDueNotice $past_due
	) {}

	/**
	 * Hook in. At the top of the page, above the theme's header; themes
	 * without wp_body_open get it from the footer and the script moves it up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_body_open', array( $this, 'render' ), 2 );
		add_action( 'wp_footer', array( $this, 'render' ), 6 );
	}

	/**
	 * Print the bar when it applies.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( $this->printed ) {
			return;
		}
		$html = $this->html();
		if ( '' !== $html ) {
			$this->printed = true;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
		}
	}

	/**
	 * Whether the bar is on and inside its dates.
	 *
	 * @param int|null $now Time to check, or null for now.
	 * @return bool
	 */
	public function live( ?int $now = null ): bool {
		$now    = $now ?? time();
		$starts = (int) $this->settings->get( self::STARTS, 0 );
		$ends   = (int) $this->settings->get( self::ENDS, 0 );
		return 1 === (int) $this->settings->get( self::ENABLED, 0 )
			&& ( $starts <= 0 || $now >= $starts )
			&& ( $ends <= 0 || $now < $ends );
	}

	/**
	 * The bar for the current reader, or '' when it doesn't apply.
	 *
	 * @return string HTML.
	 */
	public function html(): string {
		if ( ! $this->live() ) {
			return '';
		}
		if ( ! is_user_logged_in() ) {
			return $this->guest_html();
		}
		$account = (int) $this->settings->get( 'page_for_account', 0 );
		// My Account has the add box right there.
		if ( $account <= 0 || is_page( $account ) ) {
			return '';
		}
		if ( '' !== $this->past_due->html() ) {
			return '';
		}
		$items = $this->items_for( get_current_user_id() );
		if ( array() === $items ) {
			return '';
		}
		$names   = array_map( static fn( Extra|Level $item ): string => (string) $item->name, $items );
		$message = $this->message( $names, $this->any_sale( $items ) );
		$button  = trim( (string) $this->settings->get( self::BUTTON, '' ) );
		$button  = '' !== $button ? $button : __( 'See add-ons', 'paywallproject' );
		$key     = substr( md5( $message . '|' . (int) $this->settings->get( self::STARTS, 0 ) ), 0, 12 );
		return '<div class="ppaccess-promo" role="region" aria-label="' . esc_attr__( 'Offer', 'paywallproject' ) . '" data-ppaccess-promo="' . esc_attr( $key ) . '"' . $this->window_attributes() . ' hidden>'
			. '<div class="ppaccess-promo-inner">'
			. '<p class="ppaccess-promo-text">' . esc_html( $message ) . '</p>'
			. '<span class="ppaccess-promo-actions">'
			. '<a class="ppaccess-promo-button" href="' . esc_url( $this->link( $account, $items ) ) . '"' . MinilyticsTracker::goal_attributes( 'promo_bar_click', array( 'items' => implode( ', ', $names ) ) ) . '>' . esc_html( $button ) . '</a>'
			. '<button type="button" class="ppaccess-promo-close" data-ppaccess-promo-close aria-label="' . esc_attr__( 'Close this offer', 'paywallproject' ) . '">×</button>'
			. '</span></div></div>';
	}

	/**
	 * The bar for visitors who aren't signed in, when the publisher turned it
	 * on: their message, a button to the plans, where checkout shows the
	 * sale, and a sign-in link for subscribers that lands on My Account with
	 * the add box open.
	 *
	 * @return string HTML, or '' when it is off.
	 */
	private function guest_html(): string {
		if ( 1 !== (int) $this->settings->get( self::GUEST_ENABLED, 0 ) ) {
			return '';
		}
		$message = trim( (string) $this->settings->get( self::GUEST_MESSAGE, '' ) );
		$message = '' !== $message ? $message : __( 'Our sale is on. Subscribe today and add extras for less.', 'paywallproject' );
		$button  = trim( (string) $this->settings->get( self::GUEST_BUTTON, '' ) );
		$button  = '' !== $button ? $button : __( 'See plans', 'paywallproject' );
		$plans   = (int) $this->settings->get( 'page_for_subscribe', 0 );
		$plans   = $plans > 0 ? (string) get_permalink( $plans ) : '';
		if ( '' === $plans ) {
			// Nowhere to send them: no bar rather than one without a button.
			return '';
		}
		$account = (int) $this->settings->get( 'page_for_account', 0 );
		$account = $account > 0 ? (string) get_permalink( $account ) : '';
		$key     = 'g' . substr( md5( $message . '|' . (int) $this->settings->get( self::STARTS, 0 ) ), 0, 11 );
		$html    = '<div class="ppaccess-promo" role="region" aria-label="' . esc_attr__( 'Offer', 'paywallproject' ) . '" data-ppaccess-promo="' . esc_attr( $key ) . '"' . $this->window_attributes() . ' hidden>'
			. '<div class="ppaccess-promo-inner">'
			. '<p class="ppaccess-promo-text">' . esc_html( $message );
		if ( '' !== $account ) {
			$html .= ' <a class="ppaccess-promo-signin" href="' . esc_url( $this->login_url_to( add_query_arg( self::QUERY_ARG, '1', $account ) ) ) . '"' . MinilyticsTracker::goal_attributes( 'promo_bar_sign_in' ) . '>' . esc_html__( 'Already a subscriber? Sign in', 'paywallproject' ) . '</a>';
		}
		$html .= '</p><span class="ppaccess-promo-actions">'
			. '<a class="ppaccess-promo-button" href="' . esc_url( $plans ) . '"' . MinilyticsTracker::goal_attributes( 'promo_bar_guest_click' ) . '>' . esc_html( $button ) . '</a>';
		return $html . '<button type="button" class="ppaccess-promo-close" data-ppaccess-promo-close aria-label="' . esc_attr__( 'Close this offer', 'paywallproject' ) . '">×</button>'
			. '</span></div></div>';
	}

	/**
	 * The bar's dates for the script, which hides it outside them: a page
	 * cache can keep serving the bar after it ends.
	 *
	 * @return string Attributes with a leading space, or ''.
	 */
	private function window_attributes(): string {
		$starts = (int) $this->settings->get( self::STARTS, 0 );
		$ends   = (int) $this->settings->get( self::ENDS, 0 );
		return ( $starts > 0 ? ' data-ppaccess-promo-starts="' . $starts . '"' : '' ) . ( $ends > 0 ? ' data-ppaccess-promo-ends="' . $ends . '"' : '' );
	}

	/**
	 * The sign-in link that brings the reader back to a given address: the
	 * plugin's login page when there is one, else WordPress's.
	 *
	 * @param string $to Where to return after signing in.
	 * @return string
	 */
	private function login_url_to( string $to ): string {
		$page = (int) $this->settings->get( 'page_for_login', 0 );
		$link = $page > 0 ? (string) get_permalink( $page ) : '';
		return '' !== $link ? add_query_arg( 'ppaccess_redirect', rawurlencode( $to ), $link ) : wp_login_url( $to );
	}

	/**
	 * What the bar offers a reader: the products and add-on levels their
	 * level offers that they don't already have, limited to the featured
	 * ones when the publisher picked some.
	 *
	 * @param int $user_id Reader.
	 * @return array<int,Extra|Level>
	 */
	public function items_for( int $user_id ): array {
		$subscriber = $user_id > 0 ? Subscriber::for_user( $user_id ) : null;
		$live       = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE );
		if ( ! $subscriber || ! $subscriber->is_active() || ! in_array( $subscriber->status(), $live, true ) ) {
			return array();
		}
		$level_id = $subscriber->level_id();
		$items    = array_merge( $this->extras->available_levels( $user_id, $level_id ), $this->extras->available_for( $user_id, $level_id ) );
		$featured = self::featured( $this->settings );
		if ( array() === $featured ) {
			return $items;
		}
		return array_values(
			array_filter(
				$items,
				static fn( Extra|Level $item ): bool => in_array( self::item_key( $item ), $featured, true )
			)
		);
	}

	/**
	 * The featured items, as "extra:12" and "level:3" keys. Empty for all.
	 *
	 * @param Settings $settings Settings.
	 * @return string[]
	 */
	public static function featured( Settings $settings ): array {
		return array_values( array_filter( array_map( 'strval', (array) $settings->get( self::ITEMS, array() ) ) ) );
	}

	/**
	 * An item's key for the featured list.
	 *
	 * @param Extra|Level $item Product or level.
	 * @return string
	 */
	public static function item_key( Extra|Level $item ): string {
		return ( $item instanceof Level ? 'level:' : 'extra:' ) . $item->id;
	}

	/**
	 * Whether any item is on sale now.
	 *
	 * @param array<int,Extra|Level> $items Items.
	 * @return bool
	 */
	private function any_sale( array $items ): bool {
		foreach ( $items as $item ) {
			$sale = $item instanceof Level ? $item->addon_sale() : $item->sale();
			if ( $sale->running() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The publisher's message with {items} filled in, or a default.
	 *
	 * @param string[] $names    Item names.
	 * @param bool     $any_sale Whether any is on sale.
	 * @return string
	 */
	public function message( array $names, bool $any_sale ): string {
		$list   = self::list_names( $names );
		$custom = trim( (string) $this->settings->get( self::MESSAGE, '' ) );
		if ( '' !== $custom ) {
			return str_replace( '{items}', $list, $custom );
		}
		return $any_sale
			/* translators: %s: names of the products, such as "T-shirt, Mug and Print edition". */
			? sprintf( __( 'On sale for subscribers: %s. Add to your subscription in a click.', 'paywallproject' ), $list )
			/* translators: %s: names of the products, such as "T-shirt, Mug and Print edition". */
			: sprintf( __( 'New for subscribers: %s. Add to your subscription in a click.', 'paywallproject' ), $list );
	}

	/**
	 * "A", "A and B", "A, B and C", or "A, B and 2 more".
	 *
	 * @param string[] $names Names.
	 * @return string
	 */
	public static function list_names( array $names ): string {
		$names = array_values( $names );
		$count = count( $names );
		if ( $count <= 1 ) {
			return (string) ( $names[0] ?? '' );
		}
		if ( $count > 3 ) {
			/* translators: 1: two item names joined by a comma, 2: how many more. */
			return sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $count - 2, 'paywallproject' ), $names[0] . ', ' . $names[1], $count - 2 );
		}
		$last = array_pop( $names );
		/* translators: 1: item names joined by commas, 2: the last item name. */
		return sprintf( __( '%1$s and %2$s', 'paywallproject' ), implode( ', ', $names ), $last );
	}

	/**
	 * My Account, with the add box open. One item is ticked for the reader;
	 * with several, they pick.
	 *
	 * @param int                    $account Account page.
	 * @param array<int,Extra|Level> $items   Items offered.
	 * @return string
	 */
	private function link( int $account, array $items ): string {
		$args = array( self::QUERY_ARG => '1' );
		if ( 1 === count( $items ) ) {
			$item = $items[0];
			if ( $item instanceof Level ) {
				$args['ppaccess_add'] = $item->id;
			} else {
				$args['ppaccess_add_extra'] = $item->id;
			}
		}
		return add_query_arg( $args, (string) get_permalink( $account ) ) . '#subscriptions';
	}
}
