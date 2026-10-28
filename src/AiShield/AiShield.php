<?php
/**
 * AI Shield — keeps AI crawlers off the site while search engines keep indexing it.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\AiShield;

use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Blocks the AI crawlers in AiBots two ways: robots.txt rules for the ones
 * that honour them, and a Cloudflare custom rule the publisher pastes in to
 * refuse the rest at the edge.
 *
 * Nothing here refuses requests inside WordPress. Most publishers serve pages
 * from a full-page cache or CDN, so a crawler's request for a cached page
 * never reaches WordPress; only a rule at the edge sees every request.
 *
 * Deliberately separate from the restriction engine. The paywall decides what
 * a reader may see; AI Shield changes nothing about who is let past it. The
 * search crawlers the paywall already lets index restricted articles
 * (BotVerifier) are the ones this never touches.
 *
 * @package PaywallProjectAccess\AiShield
 */
final class AiShield {

	/** Longest rule expression Cloudflare accepts, in characters. */
	public const CLOUDFLARE_EXPRESSION_MAX = 4096;

	/**
	 * What unblocked_bots() found, once worked out for this request.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $unblocked = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings  Plugin settings.
	 * @param string   $site_root Directory a physical robots.txt would sit in; '' for the WordPress home path.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly string $site_root = ''
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Last, so an SEO plugin that rebuilds robots.txt at its own late
		// priority cannot drop these lines.
		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), PHP_INT_MAX );
		add_action( 'current_screen', array( $this, 'check_before_admin_output' ) );
		add_action( 'ppaccess_admin_notices', array( $this, 'render_robots_notice' ) );
	}

	/**
	 * Whether the shield is switched on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return 1 === (int) $this->settings->get( 'ai_shield_enabled', 0 );
	}

	/**
	 * The bots this site blocks: the catalogue minus the ones it chose to allow.
	 *
	 * @return array<string,array{token:string,operator:string,group:string,robots_only:bool}>
	 */
	public function blocked_bots(): array {
		$allowed = array_map( 'strval', (array) $this->settings->get( 'ai_shield_allowed_bots', array() ) );
		return array_diff_key( AiBots::all(), array_flip( $allowed ) );
	}

	/**
	 * The robots.txt lines for the blocked bots, one group per kind of bot.
	 *
	 * @return string Rules ending in a newline, or '' when nothing is blocked.
	 */
	public function robots_rules(): string {
		$headings = array(
			AiBots::GROUP_TRAINING => '# PaywallProject AI Shield: AI training crawlers',
			AiBots::GROUP_SEARCH   => '# PaywallProject AI Shield: AI search and assistant fetchers',
		);

		$groups = array();
		foreach ( $this->blocked_bots() as $bot ) {
			$groups[ $bot['group'] ][] = 'User-agent: ' . $bot['token'];
		}

		$blocks = array();
		foreach ( $headings as $group => $heading ) {
			if ( ! empty( $groups[ $group ] ) ) {
				$blocks[] = $heading . "\n" . implode( "\n", $groups[ $group ] ) . "\nDisallow: /\n";
			}
		}
		return implode( "\n", $blocks );
	}

	/**
	 * Put the AI Shield groups ahead of whatever robots.txt already says.
	 *
	 * The existing output — WordPress's own rules, the sitemap line, an SEO
	 * plugin's additions — is kept as it is. A crawler obeys the group naming
	 * it and ignores "User-agent: *", so search engines read exactly what they
	 * read before.
	 *
	 * @param mixed $output robots.txt built so far.
	 * @return string
	 */
	public function filter_robots_txt( mixed $output ): string {
		$output = (string) $output;
		if ( ! $this->enabled() ) {
			return $output;
		}
		$rules = $this->robots_rules();
		if ( '' === $rules ) {
			return $output;
		}
		return $rules . "\n" . ltrim( $output );
	}

	/**
	 * The blocked bots that the robots.txt actually served does not keep out.
	 *
	 * Read from the file on disk when there is one, since that is what gets
	 * served. Otherwise robots.txt is built through the robots_txt filter,
	 * AI Shield's groups included, which catches a rule another plugin adds,
	 * such as an "Allow: /" for GPTBot typed into an SEO plugin's robots.txt
	 * editor. A crawler combines every group naming it, and an Allow wins
	 * over an equally long Disallow, so that one line undoes AI Shield's.
	 *
	 * Building robots.txt runs every plugin's robots_txt filter, and some send
	 * a header while they do, so check_before_admin_output() works this out
	 * before an admin page starts printing.
	 *
	 * @return array<int,string> Tokens, in catalogue order. Empty while the shield is off.
	 */
	public function unblocked_bots(): array {
		if ( null === $this->unblocked ) {
			$this->unblocked = $this->enabled()
				? self::unblocked_tokens( $this->served_robots_txt(), array_column( $this->blocked_bots(), 'token' ) )
				: array();
		}
		return $this->unblocked;
	}

	/**
	 * The robots.txt crawlers get: the file on disk, or what WordPress builds.
	 *
	 * @return string
	 */
	private function served_robots_txt(): string {
		$file = $this->physical_robots_file();
		if ( '' !== $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, not a remote request.
			return (string) file_get_contents( $file );
		}
		// What do_robots() passes the filter, without the header and echo it adds.
		$path = (string) wp_parse_url( site_url(), PHP_URL_PATH );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		return (string) apply_filters( 'robots_txt', "User-agent: *\nDisallow: $path/wp-admin/\nAllow: $path/wp-admin/admin-ajax.php\n", (bool) get_option( 'blog_public' ) );
	}

	/**
	 * The tokens a robots.txt does not keep away from the whole site.
	 *
	 * Read the way RFC 9309 has crawlers read it: every group naming the
	 * token, in any case, applies, and "User-agent: *" only when none does. A
	 * token is kept away when those rules say "Disallow: /" and allow nothing,
	 * since an Allow beats any Disallow no longer than itself.
	 *
	 * @param string            $robots robots.txt body.
	 * @param array<int,string> $tokens Crawler product tokens.
	 * @return array<int,string> The tokens not kept away, in the order given.
	 */
	public static function unblocked_tokens( string $robots, array $tokens ): array {
		$groups = array();
		$open   = false; // Whether the last group is still collecting User-agent lines.
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $robots ) ) as $line ) {
			$line = trim( (string) preg_replace( '/#.*/', '', $line ) );
			if ( ! str_contains( $line, ':' ) ) {
				continue;
			}
			[ $field, $value ] = array_map( 'trim', explode( ':', $line, 2 ) );
			$field             = strtolower( $field );
			if ( 'user-agent' === $field ) {
				if ( ! $open ) {
					$groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					$open     = true;
				}
				$groups[ count( $groups ) - 1 ]['agents'][] = strtolower( $value );
			} elseif ( array() !== $groups && ( 'allow' === $field || 'disallow' === $field ) ) {
				$groups[ count( $groups ) - 1 ]['rules'][] = array( $field, $value );
				$open                                      = false;
			}
		}

		$rules_for = static function ( string $agent ) use ( $groups ): array {
			$rules = array();
			foreach ( $groups as $group ) {
				if ( in_array( $agent, $group['agents'], true ) ) {
					array_push( $rules, ...$group['rules'] );
				}
			}
			return $rules;
		};

		$unblocked = array();
		foreach ( $tokens as $token ) {
			$rules = $rules_for( strtolower( $token ) );
			if ( array() === $rules ) {
				$rules = $rules_for( '*' );
			}
			$disallowed = false;
			$allowed    = false;
			foreach ( $rules as [ $field, $value ] ) {
				$disallowed = $disallowed || ( 'disallow' === $field && ( '/' === $value || '/*' === $value ) );
				$allowed    = $allowed || ( 'allow' === $field && '' !== $value );
			}
			if ( ! $disallowed || $allowed ) {
				$unblocked[] = $token;
			}
		}
		return $unblocked;
	}

	/**
	 * Why robots.txt is not keeping out every blocked bot, for the admin.
	 *
	 * @return string One or two sentences, or '' when it keeps them all out.
	 */
	public function robots_problem(): string {
		$unblocked = $this->unblocked_bots();
		if ( array() === $unblocked ) {
			return '';
		}
		$bots = implode( ', ', $unblocked );
		if ( '' !== $this->physical_robots_file() ) {
			return sprintf(
				/* translators: %s: crawler names. */
				__( 'This site has a robots.txt file on disk, which is served instead of the rules AI Shield adds, and it does not keep out %s.', 'paywallproject' ),
				$bots
			);
		}
		$fix = function_exists( 'aioseo' )
			? __( 'Remove those rules in All in One SEO → Tools → Robots.txt Editor, or untick the crawlers here.', 'paywallproject' )
			: __( 'Remove those rules from the plugin that adds them, or untick the crawlers here.', 'paywallproject' );
		return sprintf(
			/* translators: 1: crawler names, 2: how to fix it. */
			__( 'Another plugin adds robots.txt rules that allow %1$s. A crawler follows an Allow rule over AI Shield\'s "Disallow: /", so they are not kept out. %2$s', 'paywallproject' ),
			$bots,
			$fix
		);
	}

	/**
	 * Work out unblocked_bots() on this plugin's admin pages before they print.
	 *
	 * Some SEO plugins send a header from their robots_txt filter (AIOSEO calls
	 * do_robots()), which fails with a warning once output has started.
	 *
	 * @return void
	 */
	public function check_before_admin_output(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( str_starts_with( $page, 'ppaccess' ) && current_user_can( Capabilities::MANAGE ) ) {
			$this->unblocked_bots();
		}
	}

	/**
	 * Cloudflare custom-rule expressions that block the blocked bots at the edge.
	 *
	 * Built from the same selection as robots.txt, minus the robots.txt-only
	 * tokens, which no crawler sends as a User-Agent: a rule naming
	 * Google-Extended could only ever match Googlebot.
	 *
	 * @return array<int,string> One expression per Cloudflare rule — a single
	 *                           one unless the list outgrows Cloudflare's
	 *                           length limit. Empty when nothing is blocked.
	 */
	public function cloudflare_expressions(): array {
		$terms = array();
		foreach ( $this->blocked_bots() as $bot ) {
			if ( ! $bot['robots_only'] ) {
				$terms[] = $bot['token'];
			}
		}
		return self::cloudflare_expressions_for( $terms );
	}

	/**
	 * Join crawler tokens into Cloudflare Rules language expressions.
	 *
	 * Each token becomes `(lower(http.user_agent) contains "token")`. Lowering
	 * the header makes the match case-insensitive, so a crawler is caught
	 * however it capitalises its name; plain `contains` is case-sensitive,
	 * and a rule written as "GPTBot" would miss "gptbot". It is a
	 * substring match because regex matching needs a Business plan. Catalogue
	 * tokens are letters, digits and hyphens, so nothing needs escaping
	 * inside the quotes.
	 *
	 * Cloudflare rejects an expression longer than CLOUDFLARE_EXPRESSION_MAX,
	 * so a list that outgrows it is split across rules, never truncated.
	 *
	 * @param array<int,string> $tokens Crawler User-Agent tokens.
	 * @return array<int,string>
	 */
	public static function cloudflare_expressions_for( array $tokens ): array {
		$expressions = array();
		$current     = '';
		foreach ( $tokens as $token ) {
			$clause = '(lower(http.user_agent) contains "' . strtolower( $token ) . '")';
			if ( '' !== $current && strlen( $current . ' or ' . $clause ) > self::CLOUDFLARE_EXPRESSION_MAX ) {
				$expressions[] = $current;
				$current       = '';
			}
			$current = '' === $current ? $clause : $current . ' or ' . $clause;
		}
		if ( '' !== $current ) {
			$expressions[] = $current;
		}
		return $expressions;
	}

	/**
	 * Path of a robots.txt file on disk, which web servers send instead of the
	 * one WordPress builds — so none of the rules above would be served.
	 *
	 * @return string Path, or '' when there is no such file.
	 */
	public function physical_robots_file(): string {
		$root = $this->site_root;
		if ( '' === $root ) {
			$root = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;
		}
		$path = trailingslashit( $root ) . 'robots.txt';
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Say so when the shield is on but robots.txt lets some blocked bots in:
	 * a file on disk is served without its rules, or another plugin's Allow
	 * rule overrides them.
	 *
	 * Not shown on the AI Shield tab, which explains the same thing in place.
	 *
	 * @return void
	 */
	public function render_robots_notice(): void {
		if ( ! $this->enabled() || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		// phpcs:enable
		if ( 'ppaccess-settings' === $page && 'ai-shield' === $tab ) {
			return;
		}
		$problem = $this->robots_problem();
		if ( '' === $problem ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'AI Shield', 'paywallproject' ); ?></strong>
				<?php echo esc_html( $problem ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=ai-shield' ) ); ?>"><?php esc_html_e( 'See how to fix it', 'paywallproject' ); ?></a>
			</p>
		</div>
		<?php
	}
}
