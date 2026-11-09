<?php
/**
 * "Share free link" control for newsroom staff, in wp-admin only.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\ArticleGifts\StaffShareService;
use PaywallProjectAccess\Restrictions\ContentAccessService;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Rest\RestRouter;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Shows staff a "Share free link" control on paywalled articles in wp-admin
 * only: a box in the post editor sidebar, and a row action in the post list
 * that opens the same form under the row. Readers never see it on the site.
 *
 * @package PaywallProjectAccess\Frontend
 */
final class StaffShareUi {

	/** Id of the editor box; the row action links to it when scripts are off. */
	public const ANCHOR = 'ppaccess-staff-share';

	/** Stands in for the post id in the post list's form template. */
	private const POST_PLACEHOLDER = '__PPACCESS_POST__';

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine $restrictions Restriction engine, for scope checks.
	 * @param Settings          $settings     Plugin settings.
	 */
	public function __construct(
		private readonly RestrictionEngine $restrictions,
		private readonly Settings $settings
	) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_list' ) );
		add_action( 'admin_footer-edit.php', array( $this, 'render_list_template' ) );
	}

	/**
	 * Whether the current user may share this post with a staff link.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function can_share( WP_Post $post ): bool {
		if ( ! StaffShareService::current_user_can_share() ) {
			return false;
		}
		if ( 'publish' !== $post->post_status ) {
			return false;
		}
		if ( ! $this->restrictions->post_is_in_scope( $post ) ) {
			return false;
		}
		foreach ( ArticleGiftUi::PLUGIN_PAGE_SETTINGS as $setting ) {
			if ( (int) $post->ID === (int) $this->settings->get( $setting, 0 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the current admin screen is a post list the user can share from.
	 *
	 * @return bool
	 */
	private function on_list_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen
			&& 'edit' === $screen->base
			&& in_array( (string) $screen->post_type, ContentAccessService::post_types(), true )
			&& StaffShareService::current_user_can_share();
	}

	/**
	 * Enqueue the script on a post list the current user can share from.
	 */
	public function maybe_enqueue_list(): void {
		if ( $this->on_list_screen() ) {
			$this->enqueue();
		}
	}

	/**
	 * Print the form the row action opens under its row, once per list.
	 */
	public function render_list_template(): void {
		if ( ! $this->on_list_screen() ) {
			return;
		}
		echo '<template id="ppaccess-staff-share-template">' . $this->render( self::POST_PLACEHOLDER, 'list' ) . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
	}

	/**
	 * Add the editor sidebar box on posts the current user can share.
	 *
	 * @param string $post_type Post type being edited.
	 */
	public function add_meta_box( string $post_type = '' ): void {
		if ( ! in_array( $post_type, ContentAccessService::post_types(), true ) || ! StaffShareService::current_user_can_share() ) {
			return;
		}
		add_meta_box(
			'ppaccess-staff-share',
			__( 'Share free link', 'paywallproject' ),
			array( $this, 'render_meta_box' ),
			$post_type,
			'side',
			'default'
		);
	}

	/**
	 * Render the editor sidebar box.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public function render_meta_box( WP_Post $post ): void {
		if ( 'publish' !== $post->post_status ) {
			echo '<p class="description">' . esc_html__( 'Publish the article first, then create a free link here.', 'paywallproject' ) . '</p>';
			return;
		}
		if ( ! $this->can_share( $post ) ) {
			echo '<p class="description">' . esc_html__( 'This article is not behind the paywall, so anyone can already read it.', 'paywallproject' ) . '</p>';
			return;
		}
		$this->enqueue();
		echo $this->render( (string) $post->ID, 'admin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
	}

	/**
	 * Add "Share free link" to the post list row actions.
	 *
	 * @param array<string,string> $actions Row actions.
	 * @param WP_Post              $post    Post in the row.
	 * @return array<string,string>
	 */
	public function row_action( array $actions, WP_Post $post ): array {
		if ( ! $this->can_share( $post ) ) {
			return $actions;
		}
		// Opens the form under the row; without scripts, the editor box.
		$url = (string) get_edit_post_link( $post->ID, 'url' );

		$actions['ppaccess_staff_share'] = sprintf(
			'<a href="%1$s" role="button" aria-expanded="false" data-ppaccess-staff-share-row="%2$s">%3$s</a>',
			esc_url( '' !== $url ? $url . '#' . self::ANCHOR : '#' ),
			esc_attr( (string) $post->ID ),
			esc_html__( 'Share free link', 'paywallproject' )
		);
		return $actions;
	}

	/**
	 * Enqueue the control's script and its REST config.
	 */
	private function enqueue(): void {
		wp_enqueue_script(
			'ppaccess-staff-share',
			PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-staff-share.js',
			array(),
			PPACCESS_VERSION,
			true
		);
		wp_localize_script(
			'ppaccess-staff-share',
			'ppaccessStaffShare',
			array(
				'rest'        => esc_url_raw( rest_url( RestRouter::NAMESPACE . '/staff/article-share' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'placeholder' => self::POST_PLACEHOLDER,
				'i18n'        => array(
					'copied'   => __( 'Link copied. Anyone who opens it can read this article.', 'paywallproject' ),
					'ready'    => __( 'Link ready. Copy it below.', 'paywallproject' ),
					'copyHint' => __( 'Press Ctrl/Cmd+C to copy the link.', 'paywallproject' ),
					'copyDone' => __( 'Copied', 'paywallproject' ),
					'failed'   => __( 'Could not create the link.', 'paywallproject' ),
					'network'  => __( 'Network error. Please try again.', 'paywallproject' ),
					'maxOpens' => __( 'Max opens must be blank or a whole number of 1 or more.', 'paywallproject' ),
				),
			)
		);
		\PaywallProjectAccess\Support\InlineAssets::style(
			<<<'PPACCESS_CSS'
			.ppaccess-staff-share--admin, .ppaccess-staff-share--admin *, .ppaccess-staff-share--admin *::before, .ppaccess-staff-share--admin *::after { box-sizing: border-box; }
			.ppaccess-staff-share--admin { width: 100%; max-width: 100%; min-width: 0; }
			.ppaccess-staff-share--admin [hidden] { display: none !important; }
			.ppaccess-staff-share--admin .ppaccess-agift-help { margin: 0 0 16px; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-fields { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; margin: 0 0 16px; }
			.ppaccess-staff-share--admin .ppaccess-agift-label { display: grid; gap: 6px; min-width: 0; margin: 0; font-weight: 600; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-fields select,
			.ppaccess-staff-share--admin .ppaccess-staff-share-fields input,
			.ppaccess-staff-share--admin .ppaccess-agift-link-row input { display: block; width: 100%; max-width: 100%; min-width: 0; height: 36px; min-height: 36px; margin: 0; line-height: 1.4; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-fields select { padding: 0 28px 0 10px; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-fields input,
			.ppaccess-staff-share--admin .ppaccess-agift-link-row input { padding: 0 10px; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-actions { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; }
			.ppaccess-staff-share--admin .ppaccess-staff-share-actions .button { min-height: 36px; margin: 0; }
			.ppaccess-staff-share--admin:not(.ppaccess-staff-share--list) [data-ppaccess-staff-share-create] { width: 100%; justify-content: center; text-align: center; }
			.ppaccess-staff-share--admin .ppaccess-agift-result { display: grid; gap: 6px; margin-top: 16px; }
			.ppaccess-staff-share--admin .ppaccess-agift-link-row { display: flex; gap: 8px; min-width: 0; }
			.ppaccess-staff-share--admin .ppaccess-agift-link-row input { flex: 1 1 auto; width: auto; }
			.ppaccess-staff-share--admin .ppaccess-agift-link-row .button { flex: 0 0 auto; min-height: 36px; margin: 0; }
			.ppaccess-staff-share--admin .ppaccess-agift-message:not(:empty) { margin-top: 12px; }
			.ppaccess-staff-share--admin .ppaccess-agift-message.is-error { color: #b32d2e; }
			tr.ppaccess-staff-share-row > td { padding: 16px !important; }
			.ppaccess-staff-share--list { max-width: 720px; }
			.ppaccess-staff-share--list .ppaccess-staff-share-fields { grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr)); gap: 12px 16px; }
			PPACCESS_CSS
		);
	}

	/**
	 * Render the form.
	 *
	 * @param string $id      Post id, or the list template's placeholder.
	 * @param string $context 'admin' in the editor box, 'list' under a post list row.
	 * @return string HTML.
	 */
	private function render( string $id, string $context ): string {
		$list    = 'list' === $context;
		$choices = array(
			1  => __( '1 day', 'paywallproject' ),
			7  => __( '7 days', 'paywallproject' ),
			30 => __( '30 days', 'paywallproject' ),
			0  => __( 'Never', 'paywallproject' ),
		);
		$suffix  = $id . '-' . $context;

		ob_start();
		try {
			?>
		<div class="ppaccess-staff-share--admin<?php echo $list ? ' ppaccess-staff-share--list' : ''; ?>" data-ppaccess-staff-share-root data-post-id="<?php echo esc_attr( $id ); ?>">
			<div class="ppaccess-agift-panel" data-ppaccess-staff-share-panel>
				<p class="ppaccess-agift-help description"><?php esc_html_e( 'Creates a link that unlocks this article for anyone who opens it. It does not use a subscriber gift.', 'paywallproject' ); ?></p>
				<div class="ppaccess-staff-share-fields">
					<label class="ppaccess-agift-label" for="ppaccess-staff-share-expiry-<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Expires after', 'paywallproject' ); ?>
						<select id="ppaccess-staff-share-expiry-<?php echo esc_attr( $suffix ); ?>" class="widefat" data-ppaccess-staff-share-expiry>
							<?php foreach ( $choices as $days => $label ) : ?>
								<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( StaffShareService::DEFAULT_EXPIRY_DAYS, $days ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="ppaccess-agift-label" for="ppaccess-staff-share-max-<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Max opens (optional)', 'paywallproject' ); ?>
						<input id="ppaccess-staff-share-max-<?php echo esc_attr( $suffix ); ?>" type="number" min="1" step="1" inputmode="numeric" class="widefat" data-ppaccess-staff-share-max placeholder="<?php esc_attr_e( 'No limit', 'paywallproject' ); ?>">
					</label>
				</div>
				<div class="ppaccess-staff-share-actions">
					<button type="button" class="button button-primary" data-ppaccess-staff-share-create><?php esc_html_e( 'Create and copy link', 'paywallproject' ); ?></button>
					<?php if ( $list ) : ?>
						<button type="button" class="button-link" data-ppaccess-staff-share-close><?php esc_html_e( 'Close', 'paywallproject' ); ?></button>
					<?php endif; ?>
				</div>
				<div class="ppaccess-agift-result" data-ppaccess-staff-share-result hidden>
					<label class="ppaccess-agift-label" for="ppaccess-staff-share-url-<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Free link', 'paywallproject' ); ?></label>
					<div class="ppaccess-agift-link-row">
						<input id="ppaccess-staff-share-url-<?php echo esc_attr( $suffix ); ?>" type="text" class="widefat" data-ppaccess-staff-share-url readonly>
						<button type="button" class="button" data-ppaccess-staff-share-copy><?php esc_html_e( 'Copy', 'paywallproject' ); ?></button>
					</div>
				</div>
				<div class="ppaccess-agift-message" data-ppaccess-staff-share-message role="status" aria-live="polite"></div>
			</div>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}
}
