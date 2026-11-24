<?php
/**
 * Restrict commenting to subscribers on allowed levels.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\SubscriberAccess;
use PaywallProjectAccess\Support\Settings;

/**
 * Gates the native comment form and comment submission behind subscription
 * level, when enabled. Enforcement is server-side (comment submission is
 * rejected for disallowed users); the form is also hidden and a configurable
 * message shown on themes that use the standard comment template.
 *
 * @package PaywallProjectAccess\Restrictions
 */
final class CommentGate {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Per-request cache of user_can_comment().
	 *
	 * @var bool|null
	 */
	private ?bool $can_comment = null;

	/**
	 * Register hooks (front-end only).
	 *
	 * @return void
	 */
	public function register(): void {
		if ( is_admin() ) {
			return;
		}
		if ( 1 !== (int) $this->settings->get( 'comment_gate_enabled', 0 ) ) {
			return;
		}

		// Hard enforcement: reject a disallowed submission regardless of theme.
		add_filter( 'preprocess_comment', array( $this, 'enforce_submission' ), 1 );

		// Swap the comment form for the gate message through comment_form()'s own
		// filters: drop every field and the submit row, then print the message
		// where the form body would start. Works on any theme that calls
		// comment_form(), whatever fields or args it passes.
		add_filter( 'comment_form_defaults', array( $this, 'filter_form_defaults' ), 9999 );
		add_filter( 'comment_form_fields', array( $this, 'filter_form_fields' ), 9999 );
		add_filter( 'comment_form_logged_in', array( $this, 'filter_form_markup' ), 9999 );
		add_filter( 'comment_form_submit_field', array( $this, 'filter_form_markup' ), 9999 );
		add_action( 'comment_form_top', array( $this, 'print_gate' ), 0 );
		add_action( 'comment_form_must_log_in_after', array( $this, 'print_gate' ), 0 );
	}

	/**
	 * Whether the current visitor may post comments.
	 *
	 * Site staff (moderators) always may. Otherwise the visitor must be
	 * logged in and, when specific levels are configured, an active
	 * subscriber on one of those levels or the holder of an active add-on on
	 * one, even after their plan lapsed. An empty level list means any active
	 * subscriber on their plan.
	 *
	 * @return bool
	 */
	public function user_can_comment(): bool {
		if ( current_user_can( 'moderate_comments' ) ) {
			return true;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		$plan_live  = $subscriber && $subscriber->is_active();
		$allowed    = array_values( array_filter( array_map( 'intval', (array) $this->settings->get( 'comment_gate_levels', array() ) ) ) );
		if ( empty( $allowed ) ) {
			return $plan_live;
		}
		$can = ( $plan_live && in_array( (int) $subscriber->level_id(), $allowed, true ) )
			|| array() !== array_intersect( SubscriberAccess::addon_level_ids( $user_id ), $allowed );

		return (bool) apply_filters( 'ppaccess_user_can_comment', $can, $subscriber, $allowed );
	}

	/**
	 * Strip the default copy around the comment form for a disallowed viewer.
	 *
	 * Args a theme passes to comment_form() still win over these defaults, so
	 * a theme's own reply title can remain above the gate message.
	 *
	 * @param mixed $defaults comment_form() defaults (core passes an array).
	 * @return mixed
	 */
	public function filter_form_defaults( mixed $defaults ): mixed {
		if ( ! is_array( $defaults ) || $this->viewer_can_comment() ) {
			return $defaults;
		}
		$defaults['title_reply']          = '';
		$defaults['title_reply_before']   = '';
		$defaults['title_reply_after']    = '';
		$defaults['cancel_reply_link']    = '';
		$defaults['must_log_in']          = '';
		$defaults['comment_notes_before'] = '';
		$defaults['comment_notes_after']  = '';
		$defaults['class_container']      = trim( (string) ( $defaults['class_container'] ?? 'comment-respond' ) . ' ppaccess-comment-gate-wrap' );
		return $defaults;
	}

	/**
	 * Remove every comment form field for a disallowed viewer.
	 *
	 * @param mixed $fields Field markup keyed by field name (core passes an array).
	 * @return mixed
	 */
	public function filter_form_fields( mixed $fields ): mixed {
		return $this->viewer_can_comment() ? $fields : array();
	}

	/**
	 * Blank a piece of comment form markup (logged-in notice, submit row) for a
	 * disallowed viewer.
	 *
	 * @param mixed $markup Markup from comment_form().
	 * @return mixed
	 */
	public function filter_form_markup( $markup ) {
		return $this->viewer_can_comment() ? $markup : '';
	}

	/**
	 * Print the gate message in place of the comment form body.
	 *
	 * @return void
	 */
	public function print_gate(): void {
		if ( $this->viewer_can_comment() ) {
			return;
		}
		$this->print_card();
	}

	/**
	 * Cached user_can_comment() for the form filters, which run several times
	 * per comment form.
	 *
	 * @return bool
	 */
	private function viewer_can_comment(): bool {
		if ( null === $this->can_comment ) {
			$this->can_comment = $this->user_can_comment();
		}
		return $this->can_comment;
	}

	/**
	 * Server-side guard: block a disallowed comment submission.
	 *
	 * @param mixed $commentdata Comment data (core passes an array).
	 * @return mixed
	 */
	public function enforce_submission( mixed $commentdata ): mixed {
		if ( $this->user_can_comment() ) {
			return $commentdata;
		}
		wp_die(
			esc_html( $this->field( 'heading', $this->defaults()['heading'] ) ),
			esc_html__( 'Commenting is restricted', 'paywallproject' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	/**
	 * Whether the current viewer is a logged-in member ('upgrade' prompt) or a
	 * guest ('guest' prompt).
	 *
	 * @return string
	 */
	private function state(): string {
		return is_user_logged_in() ? 'upgrade' : 'guest';
	}

	/**
	 * Default copy for the current prompt state.
	 *
	 * @return array{heading:string,subhead:string,cta:string}
	 */
	private function defaults(): array {
		if ( 'upgrade' === $this->state() ) {
			return array(
				'heading' => __( 'Upgrade to join the discussion', 'paywallproject' ),
				'subhead' => __( "Your plan doesn't include commenting.", 'paywallproject' ),
				'cta'     => __( 'View upgrade options', 'paywallproject' ),
			);
		}
		return array(
			'heading' => __( 'Become a member to comment', 'paywallproject' ),
			'subhead' => __( 'Join the discussion and support local journalism.', 'paywallproject' ),
			'cta'     => __( 'Become a member', 'paywallproject' ),
		);
	}

	/**
	 * Read a per-state setting, falling back to a default when blank.
	 *
	 * @param string $key      Field suffix (heading, subhead, cta_label).
	 * @param string $fallback Value used when the setting is empty.
	 * @return string
	 */
	private function field( string $key, string $fallback ): string {
		$value = trim( (string) $this->settings->get( 'comment_gate_' . $this->state() . '_' . $key, '' ) );
		return '' !== $value ? $value : $fallback;
	}

	/**
	 * The CTA URL for the current state, defaulting to the subscribe page.
	 *
	 * @return string
	 */
	private function cta_url(): string {
		$url = trim( (string) $this->settings->get( 'comment_gate_' . $this->state() . '_cta_url', '' ) );
		if ( '' !== $url ) {
			return $url;
		}
		$page = (int) $this->settings->get( 'page_for_subscribe', 0 );
		return $page ? (string) get_permalink( $page ) : home_url( '/' );
	}

	/**
	 * The login URL for the secondary link, returning the reader to this page.
	 *
	 * @return string
	 */
	private function login_url(): string {
		$here = get_permalink();
		$here = $here ? $here : home_url( '/' );
		$page = (int) $this->settings->get( 'page_for_login', 0 );
		if ( $page ) {
			return add_query_arg( 'ppaccess_redirect', rawurlencode( $here ), (string) get_permalink( $page ) );
		}
		return wp_login_url( $here );
	}

	/**
	 * Print the paywall-style gate card, reusing the subscribe box's classes and
	 * preset so it matches the site's paywall styling.
	 *
	 * @return void
	 */
	private function print_card(): void {
		$defaults   = $this->defaults();
		$heading    = $this->field( 'heading', $defaults['heading'] );
		$subhead    = $this->field( 'subhead', $defaults['subhead'] );
		$cta_label  = $this->field( 'cta_label', $defaults['cta'] );
		$cta_url    = $this->cta_url();
		$preset     = sanitize_html_class( (string) $this->settings->get( 'paywall_preset', 'default' ) );
		$show_login = 'guest' === $this->state() && 1 === (int) $this->settings->get( 'comment_gate_guest_show_login', 1 );

		// Mirror the paywall card's custom color overrides so the gate matches
		// the site's configured box/button colors instead of the bare preset.
		$color_map   = array(
			'--ppaccess-box-bg'          => (string) $this->settings->get( 'paywall_box_bg', '' ),
			'--ppaccess-box-text'        => (string) $this->settings->get( 'paywall_box_text', '' ),
			'--ppaccess-box-button-bg'   => (string) $this->settings->get( 'paywall_box_button_bg', '' ),
			'--ppaccess-box-button-text' => (string) $this->settings->get( 'paywall_box_button_text', '' ),
			'--ppaccess-box-terms-text'  => (string) $this->settings->get( 'paywall_box_terms_text', '' ),
		);
		$color_style = '';
		foreach ( $color_map as $var => $value ) {
			if ( '' !== $value ) {
				$color_style .= $var . ':' . $value . ';';
			}
		}
		$has_colors = '' !== $color_style;
		?>
		<aside class="ppaccess-paywall ppaccess-paywall--subscribe ppaccess-paywall--preset-<?php echo esc_attr( $preset ); ?>"<?php echo $has_colors ? ' style="' . esc_attr( $color_style ) . '"' : ''; ?><?php echo $has_colors ? ' data-custom-colors' : ''; ?> role="region" aria-label="<?php echo esc_attr( $heading ); ?>">
			<div class="ppaccess-paywall-card">
				<div class="ppaccess-paywall-icon" aria-hidden="true">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="32" height="32"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
				</div>
				<h2 class="ppaccess-paywall-heading"><?php echo esc_html( $heading ); ?></h2>
				<?php if ( '' !== $subhead ) : ?>
					<p class="ppaccess-paywall-subhead"><?php echo nl2br( esc_html( $subhead ) ); ?></p>
				<?php endif; ?>
				<div class="ppaccess-paywall-actions">
					<a class="ppaccess-button ppaccess-paywall-cta" href="<?php echo esc_url( $cta_url ); ?>"><?php echo esc_html( $cta_label ); ?></a>
					<?php if ( $show_login ) : ?>
						<p class="ppaccess-paywall-secondary">
							<?php
							printf(
								/* translators: %s: login link. */
								esc_html__( 'Already a member? %s.', 'paywallproject' ),
								'<a href="' . esc_url( $this->login_url() ) . '">' . esc_html__( 'Log in here', 'paywallproject' ) . '</a>'
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			</div>
		</aside>
		<?php
	}
}
