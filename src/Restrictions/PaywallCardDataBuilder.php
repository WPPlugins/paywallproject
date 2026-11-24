<?php
/**
 * Canonical paywall card data builder.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Canonical paywall card data builder.
 *
 * @package PaywallProjectAccess
 */
final class PaywallCardDataBuilder {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels Levels.
	 * @param Settings        $settings Settings.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Build paywall card data.
	 *
	 * @param WP_Post             $post Post.
	 * @param array<string,mixed> $decision Decision.
	 * @param array<string,mixed> $context Context.
	 * @return array<string,mixed> Card data.
	 */
	public function build( WP_Post $post, array $decision, array $context = array() ): array {
		$reason     = (string) ( $decision['reason'] ?? '' );
		$is_upgrade = array_key_exists( 'variant', $context )
			? 'upgrade' === (string) $context['variant']
			: ( 'level_cap_exceeded' === $reason || 'level_no_access' === $reason );
		$variant    = $is_upgrade ? 'upgrade' : 'subscribe';
		$logged_in  = array_key_exists( 'logged_in', $context ) ? (bool) $context['logged_in'] : is_user_logged_in();

		// Check if specific levels are required and whether any are free.
		$allowed_level_ids = (array) ( $decision['allowed_levels'] ?? array() );
		$has_free_level    = $this->allowed_levels_include_free( $allowed_level_ids );

		$free_registration = ! $is_upgrade
			&& ! $logged_in
			&& (int) $this->settings->get( 'paywall_free_registration_enabled', 0 ) === 1
			&& $has_free_level; // Only show if free levels are allowed.

		// The editor can decline the offer for this post. Naming a free level
		// under "Require specific levels" says who may read the content; it is
		// not a request to put a sign-up form on the paywall, and until now the
		// two could not be separated.
		if ( $free_registration && $post instanceof WP_Post && get_post_meta( $post->ID, '_ppaccess_no_free_registration', true ) ) {
			$free_registration = false;
		}

		$copy            = $this->copy_for_variant( $is_upgrade, $logged_in, $free_registration, $post, $reason );
		$default_cta_url = $this->subscribe_url();
		$layout          = $free_registration ? 'inline' : (string) $this->settings->get( 'paywall_layout', 'inline' );

		$data = array(
			'variant'                 => $free_registration ? 'register' : $variant,
			'reason'                  => $reason,
			'preset'                  => (string) ( $context['preset'] ?? $this->preset() ),
			'layout'                  => (string) ( $context['layout'] ?? $layout ),
			'custom_colors'           => $this->custom_colors(),
			'heading'                 => $copy['heading'],
			'subhead'                 => $copy['subhead'],
			'cta_label'               => $copy['cta_label'],
			'cta_url'                 => $copy['cta_url'] ? $copy['cta_url'] : $this->with_source_post( $default_cta_url, $post, $context ),
			'show_login_link'         => $copy['show_login_link'],
			'login_url'               => $this->login_url( $post ),
			'plans'                   => $free_registration ? array() : $this->plans_data( $post, $context ),
			'free_registration_level' => $free_registration ? $this->resolve_free_level_slug_for_allowed( $allowed_level_ids ) : '',
			'footer_note'             => $free_registration ? (string) $this->settings->get( 'paywall_free_footer_text', '' ) : '',
			'footer_link_label'       => $free_registration ? (string) $this->settings->get( 'paywall_free_footer_link_label', '' ) : '',
			'footer_link_url'         => $free_registration ? $this->with_source_post( $this->subscribe_url(), $post, $context ) : '',
			'modal'                   => array(
				'trigger'         => (string) $this->settings->get( 'paywall_modal_trigger', 'load' ),
				'delay'           => (int) $this->settings->get( 'paywall_modal_delay', 6 ),
				'inline_checkout' => (int) $this->settings->get( 'paywall_modal_inline_checkout', 0 ) === 1,
			),
		);

		// A subscriber whose card was declined is not asked to subscribe
		// again: the box says it is their payment and opens the card form.
		// The editor's preview asks for it by name, with a sample date.
		$preview = 'past-due' === ( $context['variant'] ?? '' );
		$failed  = null;
		if ( ! $preview && $logged_in && ! array_key_exists( 'variant', $context ) ) {
			$failed = \PaywallProjectAccess\Frontend\PastDueNotice::failed_plan( get_current_user_id() );
		}
		$fix = $failed ? \PaywallProjectAccess\Frontend\PastDueNotice::fix_card_url( $this->settings ) : '';
		if ( $preview || ( $failed && '' !== $fix ) ) {
			$copy = $this->past_due_copy( $preview ? time() - 3 * DAY_IN_SECONDS : $failed->expires_at() );
			$data = array_merge(
				$data,
				array(
					'variant'         => 'past-due',
					'heading'         => $copy['heading'],
					'subhead'         => $copy['subhead'],
					'cta_label'       => $copy['cta_label'],
					'cta_url'         => $preview ? '#' : $fix,
					'show_login_link' => false,
					'plans'           => array(),
				)
			);
			return (array) apply_filters( 'ppaccess_paywall_card_data', $data, $post, $decision );
		}

		// A level that lets readers continue without upgrading once their free
		// articles are used up. Set by RestrictionEngine, which knows the reader.
		if ( ! empty( $context['meter_opt_out'] ) && is_array( $context['meter_opt_out'] ) ) {
			$data['meter_opt_out'] = $context['meter_opt_out'];
		}

		// A subscriber whose plan doesn't include the post may be able to add
		// the level that does, keeping their plan. Shown beside the Upgrade
		// button; the Upgrade copy itself is unchanged.
		if ( $is_upgrade && $logged_in && 'level_no_access' === $reason ) {
			$offer = $this->addon_offer( $allowed_level_ids, $post, $context );
			if ( null !== $offer ) {
				$data['addon_offer'] = $offer;
			}
		}

		if ( array_key_exists( 'include_register_form', $context ) ) {
			$data['include_register_form'] = (bool) $context['include_register_form'];
		}

		return (array) apply_filters( 'ppaccess_paywall_card_data', $data, $post, $decision );
	}

	/**
	 * The first level among those that open the post that the current
	 * reader can add to their plan now (one their plan offers at checkout,
	 * or an older add-on-only level), shaped for the card. Null when there is none, so
	 * sites without add-on levels never pay more than one option read.
	 *
	 * @param array<int,mixed>    $allowed_level_ids Levels that open the post.
	 * @param WP_Post             $post              Post.
	 * @param array<string,mixed> $context           Context.
	 * @return array{name:string,price:float,currency:string,recurring:bool,interval_label:string,url:string}|null
	 */
	private function addon_offer( array $allowed_level_ids, WP_Post $post, array $context ): ?array {
		$addon_ids = \PaywallProjectAccess\Subscriptions\LevelRepository::addon_level_ids();
		$user_id   = (int) get_current_user_id();
		if ( array() === $addon_ids || $user_id <= 0 ) {
			return null;
		}
		foreach ( array_map( 'absint', $allowed_level_ids ) as $id ) {
			if ( ! in_array( $id, $addon_ids, true ) ) {
				continue;
			}
			$level = $this->levels->find( $id );
			// purchase_refusal() also checks that the reader's plan offers it.
			if ( ! $level || null !== \PaywallProjectAccess\Subscriptions\AddOns::purchase_refusal( $user_id, $level ) ) {
				continue;
			}
			return array(
				'name'           => (string) $level->name,
				'price'          => (float) $level->price,
				'currency'       => (string) $level->currency,
				'recurring'      => (bool) $level->recurring,
				'interval_label' => \PaywallProjectAccess\Support\IntervalLabels::unit( (string) $level->interval ),
				'url'            => $level->addon
					? $this->with_source_post( add_query_arg( 'ppaccess_level', (string) $level->slug, $this->subscribe_url() ), $post, $context )
					: $this->add_on_url( $level->id ),
			);
		}
		return null;
	}

	/**
	 * Where a reader adds a level their plan offers: My Account, with that
	 * level ticked, charged to the card on their plan.
	 *
	 * @param int $level_id Level.
	 * @return string
	 */
	private function add_on_url( int $level_id ): string {
		$page = (int) $this->settings->get( 'page_for_account', 0 );
		$url  = $page > 0 ? (string) get_permalink( $page ) : '';
		return add_query_arg( 'ppaccess_add', $level_id, '' !== $url ? $url : home_url( '/' ) ) . '#ppaccess-add-ons';
	}

	/**
	 * The paywall colours set under Paywall → Design ('' when unset).
	 *
	 * @return array{box_bg:string,text:string,button_bg:string,button_text:string,terms_text:string}
	 */
	public function custom_colors(): array {
		return array(
			'box_bg'      => (string) $this->settings->get( 'paywall_box_bg', '' ),
			'text'        => (string) $this->settings->get( 'paywall_box_text', '' ),
			'button_bg'   => (string) $this->settings->get( 'paywall_box_button_bg', '' ),
			'button_text' => (string) $this->settings->get( 'paywall_box_button_text', '' ),
			'terms_text'  => (string) $this->settings->get( 'paywall_box_terms_text', '' ),
		);
	}

	/**
	 * The paywall style preset (Paywall → Design).
	 *
	 * @return string Preset slug.
	 */
	public function preset(): string {
		return (string) $this->settings->get( 'paywall_preset', 'default' );
	}

	/**
	 * Where "Upgrade" goes: the configured upgrade link, else the subscribe page.
	 *
	 * @return string URL.
	 */
	public function upgrade_url(): string {
		$url = (string) $this->settings->get( 'paywall_upgrade_cta_url', '' );
		return '' !== $url ? $url : $this->subscribe_url();
	}

	/**
	 * Build the "Log in here" URL for the paywall.
	 *
	 * Prefers the configured [ppaccess_login] page so readers land on the themed
	 * login form, carrying the current article as ppaccess_redirect so they are
	 * returned to it after signing in. Falls back to the WordPress login when no
	 * login page is configured.
	 *
	 * @param WP_Post $post Post being gated.
	 * @return string Login URL.
	 */
	private function login_url( WP_Post $post ): string {
		return $this->login_url_to( get_permalink( $post ) ? get_permalink( $post ) : home_url( '/' ) );
	}

	/**
	 * The "Log in" URL that brings the reader back to a given address.
	 *
	 * @param string $article Where to return after signing in.
	 * @return string Login URL.
	 */
	public function login_url_to( string $article ): string {
		$login_page_id = (int) $this->settings->get( 'page_for_login', 0 );
		$login_page    = $login_page_id ? (string) get_permalink( $login_page_id ) : '';
		if ( '' !== $login_page ) {
			return add_query_arg( 'ppaccess_redirect', rawurlencode( $article ), $login_page );
		}
		return wp_login_url( $article );
	}

	/**
	 * The failed-payment box's words: the publisher's, else the defaults.
	 * "{date}" in a custom subhead becomes the date the renewal was due.
	 *
	 * @param int $failed_on When the renewal was due, 0 when unknown.
	 * @return array{heading:string,subhead:string,cta_label:string}
	 */
	public function past_due_copy( int $failed_on ): array {
		$date    = $failed_on > 0 ? wp_date( (string) get_option( 'date_format' ), $failed_on ) : '';
		$heading = (string) $this->settings->get( 'paywall_past_due_heading', '' );
		$subhead = (string) $this->settings->get( 'paywall_past_due_subhead', '' );
		$cta     = (string) $this->settings->get( 'paywall_past_due_cta_label', '' );
		if ( '' === $subhead ) {
			$subhead = '' !== $date
				/* translators: %s: date the renewal was due. */
				? sprintf( __( 'Your renewal on %s was declined, so reading is paused. Update your card and you’ll be back in right away.', 'paywallproject' ), $date )
				: __( 'Your last payment was declined, so reading is paused. Update your card and you’ll be back in right away.', 'paywallproject' );
		} else {
			$subhead = str_replace( '{date}', $date, $subhead );
		}
		return array(
			'heading'   => '' !== $heading ? $heading : __( 'Your payment didn’t go through', 'paywallproject' ),
			'subhead'   => $subhead,
			'cta_label' => '' !== $cta ? $cta : __( 'Update card', 'paywallproject' ),
		);
	}

	/**
	 * Get copy for variant.
	 *
	 * @param bool         $is_upgrade        Is upgrade.
	 * @param bool         $logged_in         Is logged in.
	 * @param bool         $free_registration Is free registration.
	 * @param WP_Post|null $post              Post being gated (for category overrides).
	 * @param string       $reason            Why the post is gated (picks the Upgrade default heading).
	 * @return array{heading:string,subhead:string,cta_label:string,cta_url:string,show_login_link:bool} Copy data.
	 */
	private function copy_for_variant( bool $is_upgrade, bool $logged_in, bool $free_registration, ?WP_Post $post = null, string $reason = '' ): array {
		$legacy_upgrade = (string) $this->settings->get( 'paywall_message_upgrade', '' );

		if ( $is_upgrade ) {
			// The Upgrade box covers two reasons. Only a metered plan that ran out
			// has reached a limit; a plan that never included the post has not.
			$default_heading = 'level_no_access' === $reason
				? __( "Your plan doesn't include this story", 'paywallproject' )
				: __( "You've reached your plan's article limit", 'paywallproject' );
			$default_subhead = __( 'Upgrade to a higher plan to keep reading.', 'paywallproject' );
			$default_cta     = __( 'View upgrade options', 'paywallproject' );
			$heading         = (string) $this->settings->get( 'paywall_upgrade_heading', '' );
			$subhead         = (string) $this->settings->get( 'paywall_upgrade_subhead', '' );
			$cta             = (string) $this->settings->get( 'paywall_upgrade_cta_label', '' );
			$cta_url         = (string) $this->settings->get( 'paywall_upgrade_cta_url', '' );
			if ( '' === $heading && '' !== $legacy_upgrade ) {
				$heading = wp_strip_all_tags( $legacy_upgrade );
				$subhead = '';
			}

			return array(
				'heading'         => '' !== $heading ? $heading : $default_heading,
				'subhead'         => '' !== $subhead ? $subhead : $default_subhead,
				'cta_label'       => '' !== $cta ? $cta : $default_cta,
				'cta_url'         => $cta_url,
				'show_login_link' => false,
			);
		}

		if ( $free_registration ) {
			$default_heading = __( 'Create a free account, or log in', 'paywallproject' );
			$default_subhead = __( 'Gain access to this article plus our newsletter.', 'paywallproject' );
			$default_cta     = __( 'Continue', 'paywallproject' );
			$heading         = (string) $this->settings->get( 'paywall_free_heading', '' );
			$subhead         = (string) $this->settings->get( 'paywall_free_subhead', '' );
			$cta             = (string) $this->settings->get( 'paywall_free_cta_label', '' );
			$cta_url         = (string) $this->settings->get( 'paywall_free_cta_url', '' );
			$show_login      = (int) $this->settings->get( 'paywall_free_show_login', 1 );
			$box_key         = PaywallCategoryCopy::BOX_FREE;
		} else {
			$default_heading = $logged_in
				? __( 'Subscribe to keep reading', 'paywallproject' )
				: __( "You've reached premium local news content", 'paywallproject' );
			$default_subhead = $logged_in
				? __( "You've reached the free article limit on your account. Pick a plan to keep reading.", 'paywallproject' )
				: __( 'Sign up for a free account or subscribe to continue. We rely on reader support to keep our journalism going.', 'paywallproject' );
			$default_cta     = __( 'View subscription options', 'paywallproject' );
			$heading         = (string) $this->settings->get( 'paywall_subscribe_heading', '' );
			$subhead         = (string) $this->settings->get( 'paywall_subscribe_subhead', '' );
			$cta             = (string) $this->settings->get( 'paywall_subscribe_cta_label', '' );
			$cta_url         = (string) $this->settings->get( 'paywall_subscribe_cta_url', '' );
			$show_login      = (int) $this->settings->get( 'paywall_subscribe_show_login', 1 );
			$box_key         = PaywallCategoryCopy::BOX_SUBSCRIBE;
		}

		$copy = array(
			'heading'         => '' !== $heading ? $heading : $default_heading,
			'subhead'         => '' !== $subhead ? $subhead : $default_subhead,
			'cta_label'       => '' !== $cta ? $cta : $default_cta,
			'cta_url'         => $cta_url,
			'show_login_link' => ! $logged_in && $show_login,
		);

		if ( $post instanceof WP_Post ) {
			$overrides = (array) $this->settings->get( 'paywall_category_copy_overrides', array() );
			$matched   = PaywallCategoryCopy::match_for_post( $post, $overrides );
			if ( null !== $matched && isset( $matched[ $box_key ] ) && is_array( $matched[ $box_key ] ) ) {
				$copy = PaywallCategoryCopy::apply_box( $copy, $matched[ $box_key ] );
			}
		}

		return $copy;
	}

	/**
	 * Get plans data.
	 *
	 * @param WP_Post             $post Post.
	 * @param array<string,mixed> $context Context.
	 * @return array<int,array<string,mixed>> Plans data.
	 */
	private function plans_data( WP_Post $post, array $context ): array {
		if ( (int) $this->settings->get( 'paywall_show_plans', 0 ) !== 1 ) {
			return array();
		}
		$ids = array_filter( array_map( 'absint', (array) $this->settings->get( 'paywall_plan_ids', array() ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$subscribe_page = $this->subscribe_url();
		$plans          = array();
		foreach ( $ids as $id ) {
			$level = $this->levels->find( (int) $id );
			if ( ! $level ) {
				continue;
			}

			$args = array( 'ppaccess_level' => (string) $level->slug );
			if ( ! array_key_exists( 'include_source_post', $context ) || (bool) $context['include_source_post'] ) {
				$args['ppaccess_source_post'] = (int) $post->ID;
			}

			$plans[] = array(
				'id'             => (int) $level->id,
				'name'           => (string) $level->name,
				'slug'           => (string) $level->slug,
				'description'    => (string) $level->description,
				'price'          => (float) $level->price,
				'currency'       => (string) $level->currency,
				'interval'       => (string) $level->interval,
				// The translated unit, for display. Themes that override the
				// templates may still print the raw 'interval' key.
				'interval_label' => \PaywallProjectAccess\Support\IntervalLabels::unit( (string) $level->interval ),
				'recurring'      => (bool) $level->recurring,
				'url'            => add_query_arg( $args, $subscribe_page ),
			);
		}

		return $plans;
	}

	/**
	 * Add source post to URL.
	 *
	 * @param string              $url URL.
	 * @param WP_Post             $post Post.
	 * @param array<string,mixed> $context Context.
	 * @return string URL with source post.
	 */
	private function with_source_post( string $url, WP_Post $post, array $context ): string {
		if ( array_key_exists( 'include_source_post', $context ) && ! (bool) $context['include_source_post'] ) {
			return $url;
		}

		return add_query_arg( 'ppaccess_source_post', (int) $post->ID, $url );
	}

	/**
	 * Get subscribe URL.
	 *
	 * @return string Subscribe URL.
	 */
	public function subscribe_url(): string {
		$page_id = (int) $this->settings->get( 'page_for_subscribe', 0 );
		if ( $page_id ) {
			$link = get_permalink( $page_id );
			if ( $link ) {
				return $link;
			}
		}
		return home_url( '/' );
	}

	/**
	 * Check if the allowed level IDs include any free levels.
	 * If no specific levels are set (empty array), assumes free levels may be allowed.
	 *
	 * @param array $allowed_level_ids Allowed level IDs.
	 * @return bool True if includes free levels.
	 */
	private function allowed_levels_include_free( array $allowed_level_ids ): bool {
		if ( empty( $allowed_level_ids ) ) {
			// No specific restriction - use global setting.
			return true;
		}

		foreach ( $allowed_level_ids as $level_id ) {
			$level = $this->levels->find( (int) $level_id );
			if ( $level && $level->is_free() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the first free level slug from the allowed levels (for free registration).
	 * Falls back to global free level setting if no specific levels restricted.
	 *
	 * @param array $allowed_level_ids Allowed level IDs.
	 * @return string Free level slug.
	 */
	private function resolve_free_level_slug_for_allowed( array $allowed_level_ids ): string {
		if ( ! empty( $allowed_level_ids ) ) {
			// Find first free level from allowed list.
			foreach ( $allowed_level_ids as $level_id ) {
				$level = $this->levels->find( (int) $level_id );
				if ( $level && $level->is_free() ) {
					return $level->slug;
				}
			}
			return ''; // No free levels in allowed list.
		}

		// Fall back to global setting.
		return $this->resolve_free_level_slug_global();
	}

	/**
	 * Resolve free level slug from global settings.
	 *
	 * @return string Free level slug.
	 */
	private function resolve_free_level_slug_global(): string {
		$slug = sanitize_key( (string) $this->settings->get( 'paywall_free_registration_level', '' ) );
		if ( '' !== $slug ) {
			return $slug;
		}
		// No explicit setting — auto-pick the first free (price=0, non-recurring) level.
		foreach ( $this->levels->all() as $level ) {
			if ( $level->price <= 0 && ! $level->recurring ) {
				return $level->slug;
			}
		}
		// Broader fallback: any price=0 level regardless of recurring flag.
		foreach ( $this->levels->all() as $level ) {
			if ( $level->price <= 0 ) {
				return $level->slug;
			}
		}
		return '';
	}

	/**
	 * Resolve free level slug.
	 *
	 * @return string Free level slug.
	 */
	private function resolve_free_level_slug(): string {
		// Kept for backward compatibility, delegates to global resolver.
		return $this->resolve_free_level_slug_global();
	}
}
