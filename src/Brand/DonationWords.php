<?php
/**
 * What readers see on a donation-funded site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Brand;

/**
 * What readers see on a donation-funded site.
 *
 * The plugin's own strings ask a reader to subscribe. A newsroom that lives
 * on donations cannot say that: its readers are not buying access, and many
 * of its funders forbid a sale. This is the reader's path (the prompt on an
 * article, checkout, and the account page) in the words of giving.
 *
 * The keys are the exact English strings in the source. A key that no longer
 * matches a source string does nothing, so {@see \PaywallProjectAccess\Tests\Unit\DonationWordsTest}
 * checks every key against the code.
 *
 * Staff screens (the access explainer, lists, reports) keep the plugin's own
 * terms on purpose: "subscription" there names the Stripe object. The one
 * exception is the setup notice and the pages the wizard creates.
 *
 * @package PaywallProjectAccess\Brand
 */
final class DonationWords {

	/**
	 * English source string => what a donation site shows.
	 *
	 * @return array<string,string>
	 */
	public static function strings(): array {
		return array(
			// The prompt on an article.
			'Subscribe to keep reading'                  => 'Support our reporting',
			"You've reached premium local news content"  => 'Our reporting is free to read',
			"You've reached the free article limit on your account. Pick a plan to keep reading." => 'This story is free because readers like you give. Can you support our newsroom today?',
			'Sign up for a free account or subscribe to continue. We rely on reader support to keep our journalism going.' => 'Sign up for a free account to keep reading. Reader donations pay for our journalism.',
			'View subscription options'                  => 'Ways to give',
			"You've reached your plan's article limit"   => 'Thank you for reading',
			"Your plan doesn't include this story"       => "Your current level of support doesn't include this story",
			'Upgrade to a higher plan to keep reading.'  => 'Readers who give more keep our newsroom open for everyone.',
			'View upgrade options'                       => 'Ways to give',
			'Already a subscriber? %s'                   => 'Already a supporter? %s',
			'Already a subscriber? %s.'                  => 'Already a supporter? %s.',
			'Continue reading — subscribe to unlock the full article.' => 'Continue reading on our site. It is free, and reader donations keep it that way.',
			'Subscribe to read the full story at %1$s (%2$s).' => 'Read the full story at %1$s (%2$s). Reader donations keep it free.',

			// Choosing an amount and paying.
			'Subscribe'                                  => 'Donate',
			'Subscribed.'                                => 'Thank you for your gift.',
			'Could not start subscription.'              => 'Could not start your donation.',
			'Confirm your subscription.'                 => 'Confirm your donation.',
			'Your subscription'                          => 'Your donation',
			'Renewing your subscription'                 => 'Renewing your donation',
			'Renews automatically until canceled.'       => 'Repeats automatically until you stop it.',
			'Current plan'                               => 'Your level',
			'Switch plan'                                => 'Change level',
			'Switching plans'                            => 'Changing your donation',
			'You\'re switching from %1$s to %2$s.'       => 'You\'re changing your donation from %1$s to %2$s.',
			'No subscription levels are configured yet.' => 'No ways to give are set up yet.',
			'Add the details required for this plan.'    => 'Add the details we need for your donation.',
			'Click below to add this free plan to your account.' => 'Click below to add free access to your account.',

			// The account page.
			'Subscription'                               => 'Your support',
			'Manage subscription'                        => 'Manage your donation',
			'Sign in to manage your subscription and account details.' => 'Sign in to manage your donation and account details.',
			'No active subscription'                     => 'No active donation',
			'Start new subscription'                     => 'Start a donation',
			'Renew subscription'                         => 'Renew your donation',
			'Change plan'                                => 'Change your donation',
			'Upgrade'                                    => 'Donate',
			'Cancel subscription'                        => 'Stop my donation',
			'Cancel subscription?'                       => 'Stop your donation?',
			'Keep subscription'                          => 'Keep my donation',
			'Cancelling subscription…'                   => 'Stopping your donation…',
			'Could not cancel your subscription.'        => 'Could not stop your donation.',
			'Your subscription has expired.'             => 'Your donation has ended.',
			'Your subscription was canceled.'            => 'Your donation was stopped.',
			'Your subscription ends on {end_date}'       => 'Your donation ends on {end_date}',
			'Your {level_name} subscription renews on {renewal_date}' => 'Your {level_name} donation renews on {renewal_date}',
			'On sale for subscribers: %s. Add to your subscription in a click.' => 'On sale for supporters: %s. Add it to your support in a click.',
			'New for subscribers: %s. Add to your subscription in a click.' => 'New for supporters: %s. Add it to your support in a click.',
			'Our sale is on. Subscribe today and add extras for less.' => 'Give today and add extras for less while our sale is on.',
			'See plans'                                  => 'Ways to give',
			'Already a subscriber? Sign in'              => 'Already a supporter? Sign in',
			'Your renewal on %s was declined, so reading is paused. Update your card and you’ll be back in right away.' => 'Your donation on %s was declined. Update your card to keep it going.',
			'Your last payment was declined, so reading is paused. Update your card and you’ll be back in right away.' => 'Your last donation was declined. Update your card to keep it going.',
			'Your renewal on %s was declined, so reading is paused.' => 'Your donation on %s was declined.',
			'Your last renewal was declined, so reading is paused.' => 'Your last donation was declined.',
			'Your renewal on %s didn’t go through. Update your card to keep reading.' => 'Your donation on %s didn’t go through. Update your card to keep it going.',
			'Your last payment didn’t go through. Update your card to keep reading.' => 'Your last donation didn’t go through. Update your card to keep it going.',
			'Resume your subscription?'                  => 'Keep your donation going?',
			'It will renew as usual at the end of the current period.' => 'It will continue as usual at the end of the current period.',
			'Your plan'                                  => 'Your donation',
			'Your subscription is set to cancel at the end of the current billing period.' => 'Your donation stops at the end of the current billing period.',
			"Your access stays active until the end of the current billing period, then your subscription won't renew. You can resubscribe anytime." => 'Your donation stops at the end of the current billing period. You can keep reading, and you can give again at any time.',

			// Extras and add-ons bought on top of a donation.
			'Keeps your current plan.'                   => 'Keeps your current donation.',
			'Add-ons are added to a subscription. Subscribe to a plan first.' => 'Add-ons are added to a donation. Start a donation first.',
			'Your subscription is active, but the add-ons were not added.' => 'Thank you for your gift. The add-ons were not added.',
			'Your subscription is active, but the add-ons were not added. You can add them from your account.' => 'Thank you for your gift. The add-ons were not added. You can add them from your account.',
			'Your subscription is active, but the add-ons were not added: %s You can add them from your account.' => 'Thank you for your gift. The add-ons were not added: %s You can add them from your account.',
			'Add to my subscription'                     => 'Add to my donation',
			'Charged to the same payment method, separately from your plan.' => 'Charged to the same payment method, separately from your donation.',
			'%s cannot be added to your plan.'           => '%s cannot be added to your donation.',
			'Your plan already includes %s.'             => 'Your donation already includes %s.',
			'Your subscriptions'                         => 'Your giving',
			'Add a subscription'                         => 'Give more',
			'Used for all your subscriptions'            => 'Used for all your donations',
			'Add to your subscription'                   => 'Add to your giving',
			'Charged to %s, the payment method on your subscription.' => 'Charged to %s, the payment method you give with.',
			'Charged to the payment method on your subscription.' => 'Charged to the payment method you give with.',
			'This will be used for all your subscriptions. Anything you owe is charged to it now.' => 'This will be used for all your giving. Anything due is charged to it now.',
			'No active plan'                             => 'No active donation',
			'Your %1$s plan ended on %2$s. Your add-ons below are still active.' => 'Your %1$s donation ended on %2$s. Your add-ons below are still active.',
			'Your %1$s plan was canceled. You keep what it includes until %2$s. Your add-ons below are still active.' => 'Your %1$s donation was stopped. You keep what it includes until %2$s. Your add-ons below are still active.',
			'Your %s plan has ended. Your add-ons below are still active.' => 'Your %s donation has ended. Your add-ons below are still active.',
			'Choose a plan'                              => 'Give again',
			'You keep it until the end of the period you paid for, then it won’t renew. Your plan and your other add-ons aren’t affected.' => 'You keep it until the end of the period you paid for, then it won’t renew. Your donation and your other add-ons aren’t affected.',
			'This plan renews on a schedule our card processor cannot bill. Please choose a different plan.' => 'This donation repeats on a schedule our card processor cannot charge. Please choose a different way to give.',
			'This subscription is billed through Authorize.net. Change plans with a new checkout on the subscribe page.' => 'This donation is charged through Authorize.net. Change your donation by giving again on the donate page.',

			// The publisher's first screens: the setup notice and the pages the
			// wizard makes. A newsroom that cannot sell access should not be
			// told to "sell a subscription" before it has set anything up.
			'This site cannot take a subscription yet.'  => 'This site cannot take a donation yet.',
			'Nothing can be sold until Stripe is connected.' => 'No donation can be taken until Stripe is connected.',
			'No subscription plan exists'                => 'No way to give exists',
			'Readers need something to buy.'             => 'Readers need a way to give.',
			'What a reader is buying. You can add more later, and change the price without losing subscribers.' => 'What a reader gives. You can add more later, and change the amount without losing supporters.',
			'Where readers choose a plan and pay.'       => 'Where readers choose an amount and give.',
			'Where subscribers manage their plan, card and details.' => 'Where supporters manage their donation, card and details.',
			'Where returning subscribers sign in.'       => 'Where returning readers sign in.',
			'Gift a Subscription'                        => 'Gift a Membership',
			'Where a reader buys a subscription for someone else.' => 'Where a reader pays for a membership for someone else.',
		);
	}

	/**
	 * Keys that are also labels on staff screens, where they name the Stripe
	 * subscription and the plan a publisher configured. They are swapped for
	 * readers only, never inside wp-admin.
	 *
	 * @return array<int,string>
	 */
	public static function reader_only(): array {
		return array(
			'Subscription',
			'Change plan',
			'Upgrade',
			'Cancel subscription',
		);
	}
}
