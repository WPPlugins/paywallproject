<?php
/**
 * Canonical admin page registry for menu and shell navigation.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Admin\Pages\CheckoutPage;
use PaywallProjectAccess\Admin\Pages\GroupAccountsPage;
use PaywallProjectAccess\Admin\Pages\CouponsPage;
use PaywallProjectAccess\Admin\Pages\DashboardPage;
use PaywallProjectAccess\Admin\Pages\EmailsPage;
use PaywallProjectAccess\Admin\Pages\ExtrasPage;
use PaywallProjectAccess\Admin\Pages\ShippingPage;
use PaywallProjectAccess\Admin\Pages\GiftsPage;
use PaywallProjectAccess\Admin\Pages\AnalyticsPage;
use PaywallProjectAccess\Admin\Pages\IpProtectionPage;
use PaywallProjectAccess\Admin\Pages\LevelsPage;
use PaywallProjectAccess\Admin\Pages\PaywallPage;
use PaywallProjectAccess\Admin\Pages\RestrictionsPage;
use PaywallProjectAccess\Admin\Pages\SettingsPage;
use PaywallProjectAccess\Admin\Pages\SubscribersPage;
use PaywallProjectAccess\Admin\Pages\ToolsPage;
use PaywallProjectAccess\Admin\Pages\TransactionsPage;

/**
 * Central registry of all plugin admin pages: slugs, labels, classes, and icons.
 *
 * @package PaywallProjectAccess
 */
final class AdminPageRegistry {

	public const ROOT_SLUG = 'ppaccess';

	/**
	 * @return array<int,array{slug:string,label:string,class:class-string,icon:string}>
	 */
	public static function pages(): array {
		return array(
			array(
				'slug'  => self::ROOT_SLUG,
				'label' => __( 'Dashboard', 'paywallproject' ),
				'class' => DashboardPage::class,
				'icon'  => 'chart-bar',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-subscribers',
				'label' => __( 'Subscribers', 'paywallproject' ),
				'class' => SubscribersPage::class,
				'icon'  => 'groups',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-groups',
				'label' => __( 'Group Accounts', 'paywallproject' ),
				'class' => GroupAccountsPage::class,
				'icon'  => 'networking',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-levels',
				'label' => __( 'Levels', 'paywallproject' ),
				'class' => LevelsPage::class,
				'icon'  => 'awards',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-extras',
				'label' => __( 'Products', 'paywallproject' ),
				'class' => ExtrasPage::class,
				'icon'  => 'products',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-shipping',
				'label' => __( 'Shipping', 'paywallproject' ),
				'class' => ShippingPage::class,
				'icon'  => 'archive',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-checkout',
				'label' => __( 'Checkout', 'paywallproject' ),
				'class' => CheckoutPage::class,
				'icon'  => 'cart',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-restrictions',
				'label' => __( 'Restrictions', 'paywallproject' ),
				'class' => RestrictionsPage::class,
				'icon'  => 'lock',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-ip-protection',
				'label' => __( 'IP Protection', 'paywallproject' ),
				'class' => IpProtectionPage::class,
				'icon'  => 'shield-alt',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-paywall',
				'label' => __( 'Paywall', 'paywallproject' ),
				'class' => PaywallPage::class,
				'icon'  => 'shield',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-transactions',
				'label' => __( 'Transactions', 'paywallproject' ),
				'class' => TransactionsPage::class,
				'icon'  => 'money-alt',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-gifts',
				'label' => __( 'Gifts', 'paywallproject' ),
				'class' => GiftsPage::class,
				'icon'  => 'gift',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-coupons',
				'label' => __( 'Coupons', 'paywallproject' ),
				'class' => CouponsPage::class,
				'icon'  => 'tickets-alt',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-analytics',
				'label' => __( 'Analytics', 'paywallproject' ),
				'class' => AnalyticsPage::class,
				'icon'  => 'chart-line',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-emails',
				'label' => __( 'Emails', 'paywallproject' ),
				'class' => EmailsPage::class,
				'icon'  => 'email',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-tools',
				'label' => __( 'Tools', 'paywallproject' ),
				'class' => ToolsPage::class,
				'icon'  => 'admin-tools',
			),
			array(
				'slug'  => self::ROOT_SLUG . '-settings',
				'label' => __( 'Settings', 'paywallproject' ),
				'class' => SettingsPage::class,
				'icon'  => 'admin-settings',
			),
		);
	}

	/**
	 * @return array<int,array{slug:string,label:string,class:class-string,icon:string}>
	 */
	public static function submenu_pages(): array {
		return self::pages();
	}

	/**
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		$tabs = array();
		foreach ( self::pages() as $page ) {
			$tabs[ $page['slug'] ] = $page['label'];
		}
		return $tabs;
	}

	/**
	 * Returns the HTML icon markup for a given page slug.
	 *
	 * @param string $slug Admin page slug.
	 * @return string HTML icon markup.
	 */
	public static function icon_for( string $slug ): string {
		foreach ( self::pages() as $page ) {
			if ( $slug === $page['slug'] ) {
				if ( 'gift' === $page['icon'] ) {
					return '<svg class="ppaccess-nav-svg-icon" viewBox="0 0 20 20" focusable="false" aria-hidden="true"><rect x="3" y="8" width="14" height="10" rx="1"></rect><path d="M3 8V6a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v2"></path><path d="M10 8v10"></path><path d="M10 4c0 1.5-1 3-2.5 3S5 5.5 5 4s1-2 2.5-2 2.5 1.5 2.5 2Z"></path><path d="M10 4c0 1.5 1 3 2.5 3S15 5.5 15 4s-1-2-2.5-2S10 2.5 10 4Z"></path></svg>';
				}
				return '<span class="dashicons dashicons-' . esc_attr( $page['icon'] ) . '"></span>';
			}
		}

		return '<span class="dashicons dashicons-admin-generic"></span>';
	}
}
