<?php
/**
 * Per-post visibility metabox.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Adds a per-post visibility metabox to the post editor screen.
 *
 * @package PaywallProjectAccess
 */
final class VisibilityMetabox {

	/**
	 * Level repository instance used to fetch all available levels.
	 *
	 * @var LevelRepository
	 */
	private readonly LevelRepository $levels;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository|null $levels Optional level repository; defaults to a new instance.
	 */
	public function __construct( ?LevelRepository $levels = null ) {
		// Will be injected via container in practice.
		$this->levels = $levels ?? new LevelRepository();
	}

	/**
	 * Registers add_meta_boxes and save_post hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
	}

	/**
	 * Adds the visibility metabox to all applicable post types.
	 *
	 * @return void
	 */
	public function add(): void {
		$post_types = (array) apply_filters( 'ppaccess_visibility_metabox_post_types', array( 'post', 'page' ) );
		foreach ( $post_types as $type ) {
			add_meta_box(
				'ppaccess-visibility',
				__( 'Paywall visibility', 'paywallproject' ),
				array( $this, 'render' ),
				$type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Renders the metabox HTML inside the post editor.
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render( \WP_Post $post ): void {
		$current          = (string) get_post_meta( $post->ID, '_ppaccess_visibility', true );
		$allowed_levels   = (array) get_post_meta( $post->ID, '_ppaccess_allowed_levels', true );
		$lead_in_override = get_post_meta( $post->ID, '_ppaccess_lead_in_words', true );
		$all_levels       = $this->levels->all();

		wp_nonce_field( 'ppaccess_visibility', 'ppaccess_visibility_nonce' );
		?>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::style(
			<<<'PPACCESS_CSS'
			.ppaccess-level-checklist { max-height: 150px; overflow-y: auto; border: 1px solid #c3c4c7; padding: 8px; margin-top: 8px; background: #fff; }
			.ppaccess-level-checklist label { display: block; margin: 4px 0; }
			.ppaccess-level-checklist .level-free { color: #2271b1; }
			.ppaccess-level-checklist .level-paid { color: #1d2327; }
			PPACCESS_CSS
		);
		?>
		<p>
			<label><input type="radio" name="ppaccess_visibility" value="" <?php checked( $current, '' ); ?>> <?php esc_html_e( 'Use site rules', 'paywallproject' ); ?></label><br>
			<label><input type="radio" name="ppaccess_visibility" value="always_free" <?php checked( $current, 'always_free' ); ?>> <?php esc_html_e( 'Always free', 'paywallproject' ); ?></label><br>
			<label><input type="radio" name="ppaccess_visibility" value="always_require" <?php checked( $current, 'always_require' ); ?>> <?php esc_html_e( 'Always require subscription', 'paywallproject' ); ?></label><br>
			<label><input type="radio" name="ppaccess_visibility" value="require_specific_levels" <?php checked( $current, 'require_specific_levels' ); ?>> <?php esc_html_e( 'Require specific levels', 'paywallproject' ); ?></label>
		</p>

		<div id="ppaccess-level-selector" style="<?php echo 'require_specific_levels' === $current ? '' : 'display:none;'; ?>">
			<p class="description" style="margin: 8px 0 4px;"><?php esc_html_e( 'Select which levels can access this content:', 'paywallproject' ); ?></p>
			<div class="ppaccess-level-checklist">
				<?php foreach ( $all_levels as $level ) : ?>
					<label class="level-<?php echo $level->is_free() ? 'free' : 'paid'; ?>">
						<input type="checkbox" name="ppaccess_allowed_levels[]" value="<?php echo esc_attr( (string) $level->id ); ?>" <?php echo $level->is_free() ? 'data-free="1"' : ''; ?> <?php checked( in_array( (string) $level->id, $allowed_levels, true ) || in_array( (int) $level->id, $allowed_levels, true ) ); ?>>
						<?php echo esc_html( $level->name ); ?>
						<?php if ( $level->is_free() ) : ?>
							<span class="description">(<?php esc_html_e( 'free', 'paywallproject' ); ?>)</span>
						<?php else : ?>
							<span class="description">- <?php echo esc_html( $level->price > 0 ? '$' . number_format( $level->price, 2 ) : '' ); ?></span>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
			</div>
			<p class="description" style="margin-top: 4px; font-size: 11px; color: #646970;">
				<?php esc_html_e( 'Selecting a free level lets its subscribers read this content. By default it also offers free sign-up on the paywall, which you can turn off below.', 'paywallproject' ); ?>
			</p>
		</div>

		<?php
		// Two different questions that used to share one answer: which levels
		// may read this, and whether this post should advertise a free sign-up.
		// Choosing a free level so its existing subscribers get in is not the
		// same as wanting a registration form on the paywall.
		$no_free_registration = (bool) get_post_meta( $post->ID, '_ppaccess_no_free_registration', true );

		// Only worth asking where the answer changes something. The paywall
		// offers free sign-up when the site has it switched on, and either the
		// post names a free level or it names none at all and the site's own
		// rules decide. Anywhere else the checkbox would sit there doing
		// nothing, so it is not rendered at all.
		$site_offers_free_signup = 1 === (int) ( new Settings() )->get( 'paywall_free_registration_enabled', 0 );
		$free_level_selected     = false;
		foreach ( $all_levels as $level ) {
			if ( $level->is_free() && ( in_array( (string) $level->id, $allowed_levels, true ) || in_array( (int) $level->id, $allowed_levels, true ) ) ) {
				$free_level_selected = true;
				break;
			}
		}
		$offer_possible = $site_offers_free_signup
			&& 'always_free' !== $current
			&& ( 'require_specific_levels' === $current ? $free_level_selected : true );
		?>
		<?php if ( $site_offers_free_signup ) : ?>
			<?php // Marks the control as present, so saving a post that never rendered it cannot wipe a stored choice. ?>
			<input type="hidden" name="ppaccess_free_signup_option_present" value="1">
			<p id="ppaccess-free-signup-option" style="margin-top: 10px;<?php echo $offer_possible ? '' : 'display:none;'; ?>">
				<label>
					<input type="checkbox" name="ppaccess_no_free_registration" value="1" <?php checked( $no_free_registration ); ?>>
					<?php esc_html_e( 'Do not offer free sign-up on this content', 'paywallproject' ); ?>
				</label>
				<span class="description" style="display: block; margin-top: 2px; font-size: 11px; color: #646970;">
					<?php esc_html_e( 'The paywall shows the plans instead. Subscribers on a free level can still read it.', 'paywallproject' ); ?>
				</span>
			</p>
		<?php endif; ?>

		<hr style="margin: 16px 0; border: 0; border-top: 1px solid #c3c4c7;">

		<p>
			<label for="ppaccess_lead_in_words" style="display: block; margin-bottom: 4px; font-weight: 500;">
				<?php esc_html_e( 'Lead-in word count (optional override)', 'paywallproject' ); ?>
			</label>
			<input type="number" id="ppaccess_lead_in_words" name="ppaccess_lead_in_words" value="<?php echo '' !== $lead_in_override ? esc_attr( (string) (int) $lead_in_override ) : ''; ?>" min="0" style="width: 70px;">
			<span class="description"><?php esc_html_e( 'words', 'paywallproject' ); ?></span>
		</p>
		<p class="description" style="margin-top: 4px; font-size: 11px; color: #646970;">
			<?php esc_html_e( 'Leave blank to use site default. Set to 0 to hide all content before the paywall.', 'paywallproject' ); ?>
		</p>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		document.addEventListener('DOMContentLoaded', function() {
			var radios = document.querySelectorAll('input[name="ppaccess_visibility"]');
			var selector = document.getElementById('ppaccess-level-selector');
			var signupOption = document.getElementById('ppaccess-free-signup-option');

			// The sign-up option only means something where the paywall could
			// raise the offer: a post naming a free level, or one naming none
			// and left to the site's rules.
			function syncSignupOption() {
				if (!signupOption) { return; }
				var chosen = document.querySelector('input[name="ppaccess_visibility"]:checked');
				var mode = chosen ? chosen.value : '';
				var possible = mode !== 'always_free' && (
					mode === 'require_specific_levels'
						? !!document.querySelector('.ppaccess-level-checklist input[data-free="1"]:checked')
						: true
				);
				signupOption.style.display = possible ? '' : 'none';
			}

			radios.forEach(function(radio) {
				radio.addEventListener('change', function() {
					selector.style.display = this.value === 'require_specific_levels' ? '' : 'none';
					syncSignupOption();
				});
			});

			document.querySelectorAll('.ppaccess-level-checklist input[type="checkbox"]').forEach(function(box) {
				box.addEventListener('change', syncSignupOption);
			});

			syncSignupOption();
		});
		PPACCESS_JS
		);
		?>
		<?php
	}

	/**
	 * Saves the visibility settings when the post is saved.
	 *
	 * @param int      $post_id Post ID being saved.
	 * @param \WP_Post $post    Post object being saved.
	 * @return void
	 */
	public function save( int $post_id, \WP_Post $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		if ( ! current_user_can( 'edit_post', $post_id ) && ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		if ( ! isset( $_POST['ppaccess_visibility_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_visibility_nonce'] ) ), 'ppaccess_visibility' ) ) {
			return;
		}
		$value = isset( $_POST['ppaccess_visibility'] ) ? sanitize_key( wp_unslash( (string) $_POST['ppaccess_visibility'] ) ) : '';
		if ( in_array( $value, array( 'always_free', 'always_require', 'require_specific_levels' ), true ) ) {
			update_post_meta( $post_id, '_ppaccess_visibility', $value );
		} else {
			delete_post_meta( $post_id, '_ppaccess_visibility' );
		}

		// Save allowed levels.
		if ( 'require_specific_levels' === $value && isset( $_POST['ppaccess_allowed_levels'] ) ) {
			$levels = array_map( 'absint', (array) wp_unslash( $_POST['ppaccess_allowed_levels'] ) );
			update_post_meta( $post_id, '_ppaccess_allowed_levels', array_filter( $levels ) );
		} else {
			delete_post_meta( $post_id, '_ppaccess_allowed_levels' );
		}

		// Save the free sign-up opt-out, but only when the editor was actually
		// shown it. The control is left out entirely where the offer could not
		// appear, and an absent checkbox must not be read as "unticked" — that
		// would quietly discard the choice on the next save.
		if ( ! empty( $_POST['ppaccess_free_signup_option_present'] ) ) {
			if ( ! empty( $_POST['ppaccess_no_free_registration'] ) ) {
				update_post_meta( $post_id, '_ppaccess_no_free_registration', 1 );
			} else {
				delete_post_meta( $post_id, '_ppaccess_no_free_registration' );
			}
		}

		// Save lead-in word-count override.
		$lead_in = isset( $_POST['ppaccess_lead_in_words'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_lead_in_words'] ) ) : '';
		if ( '' !== $lead_in ) {
			update_post_meta( $post_id, '_ppaccess_lead_in_words', max( 0, (int) $lead_in ) );
		} else {
			delete_post_meta( $post_id, '_ppaccess_lead_in_words' );
		}
	}
}
