<?php
/**
 * Swaps the plugin's words for the brand's and the wording's.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Brand;

use PaywallProjectAccess\Support\ScriptTranslations;
use PaywallProjectAccess\Support\Settings;

/**
 * Swaps the plugin's words for the brand's and the wording's.
 *
 * Every visible string in the plugin is written once, in PaywallProject's
 * subscription words. This class changes them on the way out, through
 * WordPress's translation filters, so no call site knows about brands:
 *
 * - `strings`: an exact English source string becomes another string. The
 *   brand supplies some (its menu labels), and donation wording supplies the
 *   rest ({@see DonationWords}).
 * - `terms`: a whole word is replaced inside every string (the product name).
 *
 * An exact string is only swapped while it is still in English. A site in
 * another language keeps its translation, because a swap would put an English
 * sentence in the middle of a translated page. Terms are names, so they are
 * replaced in every language.
 *
 * PaywallProject in subscription wording has neither, and then nothing is
 * hooked at all.
 *
 * @package PaywallProjectAccess\Brand
 */
final class Vocabulary {

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Exact-string swaps, resolved on first use.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $strings = null;

	/**
	 * Word swaps as one pattern and its lookup table, resolved on first use.
	 *
	 * @var array{0:string,1:array<string,string>}|null
	 */
	private ?array $terms = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings service.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the translation filters, if this site has any word to swap.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( array() === $this->strings() && array() === $this->term_map() ) {
			return;
		}

		$domain = ScriptTranslations::DOMAIN;
		add_filter( 'gettext_' . $domain, array( $this, 'filter_gettext' ), 10, 2 );
		add_filter( 'gettext_with_context_' . $domain, array( $this, 'filter_gettext' ), 10, 2 );
		add_filter( 'ngettext_' . $domain, array( $this, 'filter_ngettext' ), 10, 4 );
		add_filter( 'ngettext_with_context_' . $domain, array( $this, 'filter_ngettext' ), 10, 4 );

		// Scripts translate in the browser with wp.i18n, which never calls the
		// PHP filters, so they get the same swaps as a wp.hooks filter.
		add_action( 'wp_enqueue_scripts', array( $this, 'add_script_filter' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'add_script_filter' ), 1 );
	}

	/**
	 * Filter for a singular string.
	 *
	 * @param mixed $translation The translated text.
	 * @param mixed $text        The English source text.
	 * @return string
	 */
	public function filter_gettext( mixed $translation, mixed $text ): string {
		return $this->apply( (string) $translation, (string) $text );
	}

	/**
	 * Filter for a singular/plural pair.
	 *
	 * @param mixed $translation The translated text.
	 * @param mixed $single      The English singular.
	 * @param mixed $plural      The English plural.
	 * @param mixed $number      The count.
	 * @return string
	 */
	public function filter_ngettext( mixed $translation, mixed $single, mixed $plural, mixed $number ): string {
		return $this->apply( (string) $translation, 1 === (int) $number ? (string) $single : (string) $plural );
	}

	/**
	 * Swap one string.
	 *
	 * @param string $translation The text WordPress is about to show.
	 * @param string $text        Its English source.
	 * @return string
	 */
	public function apply( string $translation, string $text ): string {
		$strings = $this->strings();
		if ( $translation === $text && isset( $strings[ $text ] ) ) {
			$translation = $strings[ $text ];
		}

		list( $pattern, $map ) = $this->term_pattern();
		if ( '' === $pattern ) {
			return $translation;
		}

		$replaced = preg_replace_callback(
			$pattern,
			static fn( array $found ): string => $map[ $found[0] ] ?? $found[0],
			$translation
		);
		return is_string( $replaced ) ? $replaced : $translation;
	}

	/**
	 * Give the browser the same swaps.
	 *
	 * @return void
	 */
	public function add_script_filter(): void {
		$data = wp_json_encode(
			array(
				'strings' => (object) $this->strings(),
				'terms'   => (object) $this->term_map(),
			)
		);
		if ( false === $data ) {
			return;
		}

		// The same rules as term_pattern(): whole words only, never inside an
		// identifier such as "ppaccess-paywall", all words in one pass, longest first.
		$script = '(function(){var v=' . $data . ';if(!window.wp||!wp.hooks){return;}'
			. 'var esc=function(s){return s.replace(/[.*+?^${}()|[\\]\\\\]/g,"\\\\$&");};'
			. 'var words=Object.keys(v.terms).sort(function(a,b){return b.length-a.length;});'
			. 'var re=words.length?new RegExp("(^|[^\\\\w-])("+words.map(esc).join("|")+")(?![\\\\w-])","g"):null;'
			. 'var swap=function(t,text){if(t===text&&Object.prototype.hasOwnProperty.call(v.strings,text)){t=v.strings[text];}'
			. 'return re?t.replace(re,function(m,lead,word){return lead+v.terms[word];}):t;};'
			. 'wp.hooks.addFilter("i18n.gettext_' . ScriptTranslations::DOMAIN . '","ppaccess/brand",function(t,text){return swap(t,text);});'
			. 'wp.hooks.addFilter("i18n.gettext_with_context_' . ScriptTranslations::DOMAIN . '","ppaccess/brand",function(t,text){return swap(t,text);});'
			. 'wp.hooks.addFilter("i18n.ngettext_' . ScriptTranslations::DOMAIN . '","ppaccess/brand",function(t,single,plural,n){return swap(t,1===n?single:plural);});'
			. '})();';

		wp_add_inline_script( 'wp-i18n', $script, 'after' );
	}

	/**
	 * The exact-string swaps in force: donation words first, then the
	 * brand's own, which win.
	 *
	 * @return array<string,string>
	 */
	public function strings(): array {
		if ( null !== $this->strings ) {
			return $this->strings;
		}

		$strings = Wording::is_donation( $this->settings ) ? DonationWords::strings() : array();
		if ( array() !== $strings && is_admin() && ! wp_doing_ajax() ) {
			$strings = array_diff_key( $strings, array_flip( DonationWords::reader_only() ) );
		}
		foreach ( (array) Brand::get( 'strings' ) as $source => $replacement ) {
			if ( is_string( $source ) && is_string( $replacement ) && '' !== $source ) {
				$strings[ $source ] = $replacement;
			}
		}

		$this->strings = $strings;
		return $this->strings;
	}

	/**
	 * The word swaps in force.
	 *
	 * @return array<string,string>
	 */
	public function term_map(): array {
		$terms = array();
		foreach ( (array) Brand::get( 'terms' ) as $word => $replacement ) {
			if ( is_string( $word ) && is_string( $replacement ) && '' !== $word ) {
				$terms[ $word ] = $replacement;
			}
		}
		return $terms;
	}

	/**
	 * The word swaps as one regular expression.
	 *
	 * A word matches only when it stands alone: not inside a longer word, and
	 * not inside an identifier joined by hyphens or underscores, so a slug
	 * such as "ppaccess-paywall" in a help text is left as it is.
	 *
	 * All words are tried in one pass, longest first, and replaced text is
	 * never looked at again. A brand can therefore protect a name that
	 * contains one of its words by mapping the name to itself.
	 *
	 * @return array{0:string,1:array<string,string>}
	 */
	private function term_pattern(): array {
		if ( null !== $this->terms ) {
			return $this->terms;
		}

		$map   = $this->term_map();
		$words = array_keys( $map );
		usort( $words, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$pattern = '';
		if ( array() !== $words ) {
			$quoted  = array_map( static fn( string $word ): string => preg_quote( $word, '/' ), $words );
			$pattern = '/(?<![\w-])(?:' . implode( '|', $quoted ) . ')(?![\w-])/u';
		}

		$this->terms = array( $pattern, $map );
		return $this->terms;
	}
}
