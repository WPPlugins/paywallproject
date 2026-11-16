<?php
/**
 * Built-in list of throwaway email domains.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

/**
 * Well-known throwaway inbox services, whose inboxes anyone (or any script)
 * can read. The email-code way past a failed CAPTCHA refuses them, so a bot
 * cannot use one to get through (Rest\Routes\CaptchaCodeController).
 *
 * Kept short on purpose: only services that exist to hand out disposable
 * inboxes, never a real mail provider. Publishers add their own through the
 * free-registration blocklist (EmailDomainPolicy), which is checked too.
 *
 * @package PaywallProjectAccess\Registration
 */
final class DisposableDomains {

	/**
	 * The built-in domains. A domain also covers its subdomains.
	 *
	 * @var array<int,string>
	 */
	private const DOMAINS = array(
		'10minutemail.com',
		'10minutemail.net',
		'burnermail.io',
		'discard.email',
		'discardmail.com',
		'dispostable.com',
		'emailfake.com',
		'emailondeck.com',
		'fakeinbox.com',
		'generator.email',
		'getnada.com',
		'grr.la',
		'guerrillamail.biz',
		'guerrillamail.com',
		'guerrillamail.de',
		'guerrillamail.net',
		'guerrillamail.org',
		'guerrillamailblock.com',
		'harakirimail.com',
		'inboxkitten.com',
		'mailcatch.com',
		'maildrop.cc',
		'mailinator.com',
		'mailinator.net',
		'mailinator2.com',
		'mailnesia.com',
		'mailpoof.com',
		'mintemail.com',
		'moakt.cc',
		'moakt.com',
		'mohmal.com',
		'mytemp.email',
		'pokemail.net',
		'sharklasers.com',
		'spam4.me',
		'spamgourmet.com',
		'temp-mail.io',
		'temp-mail.org',
		'tempail.com',
		'tempinbox.com',
		'tempmailo.com',
		'tempr.email',
		'throwawaymail.com',
		'trashmail.com',
		'trashmail.de',
		'trashmail.net',
		'yopmail.com',
		'yopmail.fr',
		'yopmail.net',
	);

	/**
	 * Whether an email belongs to a known throwaway inbox service.
	 *
	 * @param string $email The email address.
	 * @return bool
	 */
	public static function is_disposable( string $email ): bool {
		return EmailDomainPolicy::email_matches( $email, self::domains() );
	}

	/**
	 * The domains checked: the built-in list, as filtered.
	 *
	 * @return array<int,string>
	 */
	public static function domains(): array {
		/**
		 * Filters the throwaway email domains that cannot receive a code in
		 * place of a failed CAPTCHA. Add a domain, or remove one a site's
		 * readers really use. A domain also covers its subdomains.
		 *
		 * @param array<int,string> $domains Lower-case domains.
		 */
		$domains = apply_filters( 'ppaccess_disposable_email_domains', self::DOMAINS );
		return EmailDomainPolicy::parse_list( implode( "\n", array_map( 'strval', (array) $domains ) ) );
	}
}
