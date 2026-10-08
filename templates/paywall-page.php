<?php
/**
 * Minimal full-page paywall template.
 *
 * Used when a custom post type's template is swapped out entirely because
 * the post type's native template bypasses the_content (e.g. eec_events).
 * Renders the theme header/footer around the paywall card so the page looks
 * consistent with the rest of the site.
 *
 * @package PaywallProjectAccess
 */

defined( 'ABSPATH' ) || exit;

$ppaccess_paywall_html = (string) get_query_var( 'ppaccess_paywall_html', '' );

get_header();
?>
<div class="ppaccess-paywall-page" style="max-width:720px;margin:40px auto;padding:0 20px">
	<?php echo wp_kses( $ppaccess_paywall_html, \PaywallProjectAccess\Support\AllowedHtml::forms() ); ?>
</div>
<?php
get_footer();
