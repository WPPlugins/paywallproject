<?php
/**
 * The page a reader sees when a protected PDF is refused.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use PaywallProjectAccess\Restrictions\PaywallCardDataBuilder;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Sanitize;
use PaywallProjectAccess\Support\Settings;

/**
 * Turns a refused PDF request into a subscribe page.
 *
 * People reach a protected PDF from old or shared links and from search
 * results, so the refusal is a sales page: it names the issue, shows its
 * cover and offers Subscribe and Log in (signed out, 401) or Upgrade (signed
 * in without the right plan, 403). It renders inside the theme's own header
 * and footer, uses the paywall card's markup, colours and links, and keeps
 * the status code and the noindex header.
 *
 * Themes can replace the card by copying templates/e-edition-access.php to
 * `paywall-project-access/e-edition-access.php`.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class AccessPage {

	/** Query arg that shows the page to an admin without a real file. */
	public const PREVIEW_VAR = 'ppaccess_file_preview';

	/** Nonce action for the preview links. */
	public const PREVIEW_NONCE = 'ppaccess_e_edition_access_preview';

	/**
	 * Constructor.
	 *
	 * @param PaywallCardDataBuilder $card     Paywall card links and colours.
	 * @param ProtectedFiles         $files    Protected attachments.
	 * @param Settings|null          $settings Publisher's wording for the page.
	 */
	public function __construct(
		private readonly PaywallCardDataBuilder $card,
		private readonly ProtectedFiles $files,
		private readonly ?Settings $settings = null
	) {}

	/**
	 * Link that previews the page in one state, for Settings → E-edition.
	 *
	 * @param int $status 401 or 403.
	 * @return string
	 */
	public static function preview_url( int $status ): string {
		return add_query_arg(
			array(
				self::PREVIEW_VAR => $status,
				'_wpnonce'        => wp_create_nonce( self::PREVIEW_NONCE ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Which state a preview request asks for: 401, 403, or 0 when the
	 * request isn't a preview or the visitor may not see one.
	 *
	 * @param array<string,mixed> $query The request's query args, unslashed.
	 * @return int
	 */
	public static function preview_status( array $query ): int {
		if ( ! isset( $query[ self::PREVIEW_VAR ] ) ) {
			return 0;
		}
		$status = (int) $query[ self::PREVIEW_VAR ];
		if ( ! in_array( $status, array( 401, 403 ), true ) || ! current_user_can( Capabilities::MANAGE ) ) {
			return 0;
		}
		if ( ! wp_verify_nonce( (string) ( $query['_wpnonce'] ?? '' ), self::PREVIEW_NONCE ) ) {
			return 0;
		}
		return $status;
	}

	/**
	 * What the page says and links to.
	 *
	 * @param int    $status        401, 403 or 404.
	 * @param int    $attachment_id The PDF, 0 when unknown.
	 * @param string $return_url    Where Log in brings the reader back to.
	 * @return array{status:int,variant:string,heading:string,subhead:string,issue:string,cover_url:string,primary_label:string,primary_url:string,login_label:string,login_url:string,back_label:string,back_url:string,preset:string,custom_colors:array<string,string>,site_name:string}
	 */
	public function content( int $status, int $attachment_id, string $return_url ): array {
		$book  = $attachment_id > 0 && 404 !== $status ? DflipBooks::book_for_attachment( $attachment_id, $this->files ) : 0;
		$issue = '';
		$cover = '';
		if ( $book > 0 ) {
			$issue = get_the_title( $book );
			$cover = DflipBooks::cover_url( $book );
		}
		if ( $attachment_id > 0 && 404 !== $status ) {
			if ( '' === $issue ) {
				$issue = get_the_title( $attachment_id );
			}
			if ( '' === $cover ) {
				$preview = wp_get_attachment_image_url( $attachment_id, 'medium' );
				$cover   = is_string( $preview ) ? $preview : '';
			}
		}

		$text = self::default_text();
		$data = array(
			'status'        => $status,
			'variant'       => 'subscribe',
			'heading'       => $text['401_heading'],
			'subhead'       => $text['401_message'],
			'issue'         => wp_strip_all_tags( $issue ),
			'cover_url'     => $cover,
			'primary_label' => $text['subscribe_label'],
			'primary_url'   => $this->card->subscribe_url(),
			'login_label'   => $text['login_label'],
			'login_url'     => $this->card->login_url_to( $return_url ),
			'back_label'    => $text['back_label'],
			'back_url'      => home_url( '/' ),
			'preset'        => $this->card->preset(),
			'custom_colors' => $this->card->custom_colors(),
			'site_name'     => (string) get_bloginfo( 'name' ),
		);

		if ( 403 === $status ) {
			$data['variant']       = 'upgrade';
			$data['heading']       = $text['403_heading'];
			$data['subhead']       = $text['403_message'];
			$data['primary_label'] = $text['upgrade_label'];
			$data['primary_url']   = $this->card->upgrade_url();
			$data['login_label']   = '';
			$data['login_url']     = '';
		} elseif ( 404 === $status ) {
			$data['variant']       = 'missing';
			$data['heading']       = __( 'This file does not exist', 'paywallproject' );
			$data['subhead']       = __( 'The link may be out of date. You can find every issue on the site.', 'paywallproject' );
			$data['primary_label'] = '';
			$data['primary_url']   = '';
			$data['login_label']   = '';
			$data['login_url']     = '';
		}

		$data = $this->apply_settings( $data );

		/**
		 * Filters what the e-edition access page shows. Runs after the
		 * Settings → E-edition wording, so code can still override it.
		 *
		 * @param array<string,mixed> $data          Page content.
		 * @param int                 $attachment_id The PDF, 0 when unknown.
		 */
		return (array) apply_filters( 'ppaccess_e_edition_access_page', $data, $attachment_id );
	}

	/**
	 * The translated wording used when a setting is empty. Settings →
	 * E-edition shows it as each field's placeholder.
	 *
	 * @return array<string,string>
	 */
	public static function default_text(): array {
		return array(
			'401_heading'     => __( 'Subscribers can read the e-edition', 'paywallproject' ),
			'401_message'     => __( 'Subscribe to read this issue and every e-edition. Already a subscriber? Log in and you will come straight back here.', 'paywallproject' ),
			'403_heading'     => __( "Your current plan doesn't include the e-edition", 'paywallproject' ),
			'403_message'     => __( 'Upgrade your subscription to read this issue and every e-edition.', 'paywallproject' ),
			'subscribe_label' => __( 'Subscribe', 'paywallproject' ),
			'login_label'     => __( 'Log in', 'paywallproject' ),
			'upgrade_label'   => __( 'Upgrade', 'paywallproject' ),
			'back_label'      => __( 'Back to the site', 'paywallproject' ),
		);
	}

	/**
	 * Swap in the publisher's wording and links. An empty setting keeps the
	 * translated default.
	 *
	 * @param array<string,mixed> $data Page content.
	 * @return array<string,mixed>
	 */
	private function apply_settings( array $data ): array {
		if ( null === $this->settings ) {
			return $data;
		}
		$text = fn( string $key ): string => trim( (string) $this->settings->get( 'e_edition_access_' . $key, '' ) );
		$set  = static function ( array &$data, string $field, string $value ): void {
			if ( '' !== $value ) {
				$data[ $field ] = $value;
			}
		};

		$status = (int) $data['status'];
		if ( 401 === $status || 403 === $status ) {
			$set( $data, 'heading', $text( $status . '_heading' ) );
			$set( $data, 'subhead', $text( $status . '_message' ) );
		}
		if ( 401 === $status ) {
			$set( $data, 'primary_label', $text( 'subscribe_label' ) );
			$set( $data, 'primary_url', $text( 'subscribe_url' ) );
			$set( $data, 'login_label', $text( 'login_label' ) );
		} elseif ( 403 === $status ) {
			$set( $data, 'primary_label', $text( 'upgrade_label' ) );
			$set( $data, 'primary_url', $text( 'upgrade_url' ) );
		}
		$set( $data, 'back_label', $text( 'back_label' ) );
		if ( 1 !== (int) $this->settings->get( 'e_edition_access_show_cover', 1 ) ) {
			$data['cover_url'] = '';
		}
		return $data;
	}

	/**
	 * Where Log in should return to: the site page that linked here (the
	 * flipbook), else the PDF itself.
	 *
	 * @param string $pdf_url Protected PDF URL.
	 * @param string $referer HTTP referer, '' when none.
	 * @return string
	 */
	public static function return_url( string $pdf_url, string $referer ): string {
		if ( '' === $referer ) {
			return $pdf_url;
		}
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$from = (string) wp_parse_url( $referer, PHP_URL_HOST );
		$path = (string) wp_parse_url( $referer, PHP_URL_PATH );
		if ( '' === $host || 0 !== strcasecmp( $host, $from ) || str_contains( $path, 'wp-login.php' ) ) {
			return $pdf_url;
		}
		return $referer;
	}

	/**
	 * Send the page and stop.
	 *
	 * @param array<string,mixed> $data From content().
	 * @return never
	 */
	public function render( array $data ): never {
		status_header( (int) $data['status'] );
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		$title = '' !== $data['issue'] ? $data['issue'] . ' · ' . $data['heading'] : $data['heading'];
		add_filter( 'pre_get_document_title', static fn(): string => $title . ' – ' . $data['site_name'], 99 );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_filter( 'body_class', static fn( $classes ): array => array_merge( is_array( $classes ) ? $classes : array_filter( explode( ' ', HookArgs::string( $classes ) ) ), array( 'ppaccess-e-edition-access-page' ) ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );

		$main = $this->card_html( $data );

		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$this->render_block_theme( $main );
		}
		if ( '' !== locate_template( 'header.php' ) && (bool) apply_filters( 'ppaccess_e_edition_access_page_in_theme', true ) ) {
			get_header();
			echo $main; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
			get_footer();
			exit;
		}
		$this->render_standalone( $main, $data );
	}

	/**
	 * Styles: the paywall card's own sheet plus a few page rules.
	 */
	public function enqueue(): void {
		if ( ! wp_style_is( 'ppaccess-frontend', 'registered' ) ) {
			wp_register_style( 'ppaccess-frontend', PPACCESS_PLUGIN_URL . 'assets/frontend/css/paywall.css', array(), PPACCESS_VERSION );
		}
		wp_enqueue_style( 'ppaccess-frontend' );
		wp_add_inline_style( 'ppaccess-frontend', self::css() );
	}

	/**
	 * The card markup.
	 *
	 * @param array<string,mixed> $data From content().
	 * @return string
	 */
	private function card_html( array $data ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Used by the included template.
		$theme_template = locate_template( array( 'paywall-project-access/e-edition-access.php' ) );
		$template       = '' !== $theme_template ? $theme_template : PPACCESS_PLUGIN_DIR . 'templates/e-edition-access.php';
		ob_start();
		include $template;
		return (string) ob_get_clean();
	}

	/**
	 * A block theme: render its header and footer parts around the card.
	 *
	 * The parts render before wp_head() so the styles their blocks enqueue
	 * are printed in the head, which is what template-canvas.php does too.
	 *
	 * @param string $main Card markup.
	 * @return never
	 */
	private function render_block_theme( string $main ): never {
		$header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
		$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
		<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
		<?php wp_body_open(); ?>
<div class="wp-site-blocks">
		<?php
		echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered blocks.
		echo '<main class="wp-block-group">' . $main . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
		echo $footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered blocks.
		?>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * No usable theme header: a small page with the site's logo and name.
	 *
	 * @param string              $main Card markup.
	 * @param array<string,mixed> $data From content().
	 * @return never
	 */
	private function render_standalone( string $main, array $data ): never {
		$logo = function_exists( 'get_custom_logo' ) ? get_custom_logo() : '';
		if ( '' === $logo && has_site_icon() ) {
			$logo = '<img src="' . esc_url( get_site_icon_url( 64 ) ) . '" alt="" width="40" height="40">';
		}
		?>
		<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
		<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
		<?php wp_body_open(); ?>
<header class="ppaccess-eedition-masthead">
	<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="ppaccess-eedition-brand">
		<?php echo wp_kses_post( $logo ); ?>
		<span><?php echo esc_html( (string) $data['site_name'] ); ?></span>
	</a>
</header>
		<?php echo $main; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template. ?>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Page rules on top of paywall.css. Colours default to the card's navy;
	 * the paywall colour settings override them through the same custom
	 * properties the article card uses.
	 *
	 * @return string
	 */
	private static function css(): string {
		return '.ppaccess-eedition-access{max-width:640px;margin:48px auto 64px;padding:0 16px;box-sizing:border-box}'
			. '.ppaccess-eedition-access .ppaccess-paywall{margin:0 auto}'
			. '.ppaccess-eedition-access .ppaccess-paywall-card{padding:36px 32px}'
			. '.ppaccess-eedition-issue{display:flex;align-items:center;gap:16px;margin:0 auto 24px;padding:12px;max-width:440px;border:1px solid #e5e7eb;border-radius:10px;background:#f8fafc;text-align:left}'
			. '.ppaccess-eedition-issue img{flex:none;width:72px;height:auto;max-height:96px;object-fit:cover;object-position:top;border-radius:4px;border:1px solid #e5e7eb;background:#fff}'
			. '.ppaccess-eedition-issue-text{display:flex;flex-direction:column;gap:2px;min-width:0}'
			. '.ppaccess-eedition-issue-label{font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#475569}'
			. '.ppaccess-eedition-issue-name{font-size:16px;font-weight:700;line-height:1.3;color:#0f172a;overflow-wrap:anywhere}'
			. '.ppaccess-eedition-access .ppaccess-paywall-actions{flex-direction:row;flex-wrap:wrap;justify-content:center;gap:12px}'
			. '.ppaccess-eedition-access .ppaccess-paywall-cta,.ppaccess-eedition-login{min-width:160px;box-sizing:border-box;text-align:center}'
			. '.ppaccess-eedition-login{display:inline-block;padding:11px 27px;border:1px solid currentColor;border-radius:999px;background:transparent;color:var(--ppaccess-box-text,#1e2747);font-weight:600;font-size:15px;text-decoration:none}'
			. '.ppaccess-eedition-login:hover{background:rgba(30,39,71,.06);color:var(--ppaccess-box-text,#1e2747)}'
			. '.ppaccess-eedition-back{margin:24px 0 0;font-size:14px}'
			. '.ppaccess-eedition-back a{color:var(--ppaccess-box-text,#334155);text-decoration:underline;text-underline-offset:3px}'
			. '.ppaccess-eedition-access a:focus-visible{outline:3px solid #1e2747;outline-offset:3px;box-shadow:0 0 0 5px #fff}'
			. '.ppaccess-eedition-masthead{padding:16px;border-bottom:1px solid #e5e7eb;text-align:center}'
			. '.ppaccess-eedition-brand{display:inline-flex;align-items:center;gap:10px;color:#0f172a;font-weight:700;font-size:20px;text-decoration:none}'
			. '.ppaccess-eedition-brand img{max-height:48px;width:auto}'
			. '@media (max-width:520px){.ppaccess-eedition-access{margin:24px auto 40px}.ppaccess-eedition-access .ppaccess-paywall-card{padding:28px 18px}.ppaccess-eedition-access .ppaccess-paywall-heading{font-size:22px}.ppaccess-eedition-access .ppaccess-paywall-actions{flex-direction:column;align-items:stretch}}';
	}
}
