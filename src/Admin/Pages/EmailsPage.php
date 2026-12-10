<?php
/**
 * Emails admin page — template editor with live preview.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\RenewalNotice;
use PaywallProjectAccess\Support\Settings;

/**
 * Email templates admin page.
 *
 * @package PaywallProjectAccess
 */
final class EmailsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-emails';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Email templates';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Customize the emails sent to subscribers — welcome, renewal reminders, payment failures, and more.';

	private const COMMON_TAGS = array(
		'{site_name}',
		'{site_url}',
		'{user_email}',
		'{user_name}',
		'{first_name}',
		'{last_name}',
		'{phone}',
		'{shipping_address}',
		'{billing_address}',
		'{level_name}',
		'{level_price}',
		'{expires_date}',
		'{login_url}',
		'{account_url}',
	);

	private const PER_TEMPLATE_TAGS = array(
		'double_opt_in'               => array( '{confirm_link}' ),
		'gift_subscription'           => array( '{sender_name}', '{redeem_link}', '{gift_message}' ),
		'gift_recipient'              => array( '{sender_name}', '{sender_email}', '{recipient_name}', '{recipient_email}', '{redeem_link}', '{redeem_code}', '{gift_message}', '{delivery_date}', '{amount}' ),
		'gift_purchaser'              => array( '{sender_name}', '{sender_email}', '{recipient_name}', '{recipient_email}', '{redeem_link}', '{redeem_code}', '{delivery_date}', '{amount}', '{gift_id}' ),
		'admin_gift_subscription'     => array( '{sender_name}', '{sender_email}', '{recipient_name}', '{recipient_email}', '{redeem_code}', '{delivery_date}', '{amount}', '{gift_id}', '{stripe_payment_intent_id}' ),
		'renewal_reminder'            => array( '{manage_url}', '{days_remaining}' ),
		'renewal_notice'              => array( '{renewal_date}', '{renewal_amount}', '{manage_url}', '{days_remaining}' ),
		'checkout_resume'             => array( '{resume_link}', '{link_expires}' ),
		'abandoned_checkout'          => array( '{resume_link}', '{coupon_code}', '{coupon_line}', '{unsubscribe_link}', '{business_address}' ),
		'abandoned_checkout_second'   => array( '{resume_link}', '{coupon_code}', '{coupon_line}', '{unsubscribe_link}', '{business_address}' ),
		'payment_failed'              => array( '{item_name}', '{amount}', '{update_card_url}', '{retry_date}' ),
		'cancellation'                => array( '{end_date}' ),
		'admin_new_subscriber'        => array( '{subscriber_url}' ),
		'admin_payment_succeeded'     => array( '{payment_type}', '{amount}', '{payment_date}', '{transaction_ref}', '{gateway}', '{subscriber_url}' ),
		'admin_subscription_canceled' => array( '{subscriber_url}' ),
		'admin_subscription_expired'  => array( '{subscriber_url}' ),
		'admin_shipping_changed'      => array( '{old_address}', '{surcharge_note}', '{subscriber_url}' ),
		'extra_order_admin'           => array( '{reader_name}', '{reader_email}', '{items}', '{ship_to}', '{shipping_url}' ),
		'extra_shipped'               => array( '{item_name}', '{carrier}', '{tracking_number}', '{tracking_url}', '{account_url}' ),
		'extra_needs_approval'        => array( '{item_name}', '{price}', '{approve_url}', '{account_url}' ),
	);

	/**
	 * Template picker groups, in display order. Keys are translated group
	 * labels; values are the template keys (from EmailService::TEMPLATES) that
	 * belong under each <optgroup>.
	 *
	 * @return array<string,array<int,string>>
	 */
	private function template_groups(): array {
		return array(
			__( 'Subscriber emails', 'paywallproject' )   => array( 'new_subscriber', 'renewal_reminder', 'renewal_notice', 'payment_failed', 'cancellation', 'double_opt_in', 'otp_code' ),
			__( 'Checkout recovery', 'paywallproject' )   => array( 'checkout_resume', 'abandoned_checkout', 'abandoned_checkout_second' ),
			__( 'Admin notifications', 'paywallproject' ) => array( 'admin_new_subscriber', 'admin_payment_succeeded', 'admin_subscription_canceled', 'admin_subscription_expired', 'admin_gift_subscription', 'admin_shipping_changed' ),
			__( 'Gift emails', 'paywallproject' )         => array( 'gift_subscription', 'gift_recipient', 'gift_purchaser' ),
			__( 'Group accounts', 'paywallproject' )      => array( 'group_invitation', 'group_removal' ),
			__( 'Products and shipping', 'paywallproject' ) => array( 'extra_order_admin', 'extra_shipped', 'extra_needs_approval' ),
		);
	}

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		/** @var EmailService $emails */
		$emails = $this->container->get( EmailService::class );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$selected = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( (string) $_GET['template'] ) ) : '';
		$level_id = isset( $_GET['level_id'] ) ? absint( wp_unslash( $_GET['level_id'] ) ) : 0;
		// phpcs:enable

		$key = '' !== $selected ? $selected : 'new_subscriber';
		if ( ! array_key_exists( $key, EmailService::TEMPLATES ) ) {
			$key = 'new_subscriber';
		}
		$label = isset( EmailService::TEMPLATES[ $key ] ) ? EmailService::template_label( $key ) : __( 'Template', 'paywallproject' );

		// Per-level overrides apply only to certain templates (e.g. the welcome email).
		$supports_levels = $emails->supports_level_override( $key );
		$levels          = $supports_levels ? $this->container->get( LevelRepository::class )->all() : array();
		if ( ! $supports_levels ) {
			$level_id = 0;
		}
		$active_level = null;
		foreach ( $levels as $candidate ) {
			if ( (int) $candidate->id === $level_id ) {
				$active_level = $candidate;
				break;
			}
		}
		if ( null === $active_level ) {
			$level_id = 0;
		}
		$has_override = $level_id > 0 && $emails->has_level_override( $level_id, $key );
		$tpl          = $emails->template( $key, $level_id > 0 ? $level_id : null );

		$save_label = __( 'Save template', 'paywallproject' );
		if ( $level_id > 0 ) {
			$save_label = $has_override
				? __( 'Save custom version', 'paywallproject' )
				: __( 'Create custom version', 'paywallproject' );
		}

		$current_user       = wp_get_current_user();
		$current_user_email = $current_user->user_email;
		$site_name          = get_bloginfo( 'name' );
		$site_url           = home_url();

		$sample_send_vars = array(
			'site_name'                => $site_name,
			'site_url'                 => $site_url,
			'user_email'               => $current_user_email,
			'user_name'                => $current_user->display_name ? $current_user->display_name : 'Reader',
			'first_name'               => $current_user->first_name ? $current_user->first_name : 'Alex',
			'last_name'                => $current_user->last_name ? $current_user->last_name : 'Reader',
			'level_name'               => $active_level ? $active_level->name : __( 'Digital Subscription', 'paywallproject' ),
			'level_price'              => '$12.00',
			'expires_date'             => wp_date( get_option( 'date_format' ), time() + ( 30 * DAY_IN_SECONDS ) ),
			'login_url'                => wp_login_url(),
			'account_url'              => $site_url,
			'confirm_link'             => $site_url . '/?ppaccess_confirm=sample',
			'sender_name'              => 'A Friend',
			'sender_email'             => 'friend@example.test',
			'recipient_name'           => 'Alex Reader',
			'recipient_email'          => 'alex@example.test',
			'redeem_link'              => $site_url . '/?ppaccess_redeem=sample',
			'redeem_code'              => 'GIFT-SAMPLE',
			'gift_message'             => __( 'Hope you enjoy!', 'paywallproject' ),
			'delivery_date'            => wp_date( get_option( 'date_format' ), time() + DAY_IN_SECONDS ),
			'amount'                   => '$12.00',
			'gift_id'                  => '123',
			'stripe_payment_intent_id' => 'pi_sample',
			'group_name'               => __( 'Newsroom Team', 'paywallproject' ),
			'invite_link'              => $site_url . '/?ppaccess_invite=sample',
			'renewal_amount'           => '$12.00',
			'renewal_date'             => wp_date( get_option( 'date_format' ), time() + ( 7 * DAY_IN_SECONDS ) ),
			'days_remaining'           => '14',
			'manage_url'               => $site_url . '/?ppaccess_account=manage',
			'update_card_url'          => $site_url . '/?ppaccess_account=billing',
			'retry_date'               => wp_date( get_option( 'date_format' ), time() + ( 3 * DAY_IN_SECONDS ) ),
			'end_date'                 => wp_date( get_option( 'date_format' ), time() + ( 7 * DAY_IN_SECONDS ) ),
			'subscriber_url'           => admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=1' ),
			'admin_url'                => admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=1' ),
			'shipping_address'         => "Alex Reader\n123 Main St\nSpringfield, IL 62701\nUS",
			'billing_address'          => "123 Main St\nSpringfield, IL 62701\nUS",
			'phone'                    => '+1 555-0100',
			'payment_date'             => wp_date( get_option( 'date_format' ), time() ),
			'transaction_ref'          => 'ch_sample123',
			'payment_type'             => __( 'Renewal', 'paywallproject' ),
			'gateway'                  => 'stripe',
			'resume_link'              => $site_url . '/?ppaccess_resume=sample',
			'link_expires'             => __( '1 hour', 'paywallproject' ),
			'coupon_code'              => 'WELCOME10',
			'coupon_line'              => __( 'Use code WELCOME10 for a discount. It’s already applied when you use the link above.', 'paywallproject' ),
			'unsubscribe_link'         => $site_url . '/?ppaccess_unsubscribe=sample',
			'business_address'         => nl2br( esc_html( "The Daily Example\n123 Main St\nSpringfield, IL 62701" ) ),
		);
		$sample_vars      = array();
		foreach ( $sample_send_vars as $tag => $value ) {
			$sample_vars[ '{' . $tag . '}' ] = $value;
		}

		$rendered_subject = strtr( (string) $tpl['subject'], $sample_vars );
		// Mirror the send path (EmailService::send): skip wpautop() when the body
		// is already a full HTML document, so the preview matches what is sent.
		$rendered_body = strtr( (string) $tpl['body'], $sample_vars );
		if ( ! $emails->body_is_structured_html( $rendered_body ) ) {
			$rendered_body = wpautop( $rendered_body );
		}
		$rendered_body = apply_filters( 'ppaccess_email_body', $rendered_body, $key, $sample_send_vars );

		// The previewing admin is the same trust context that saves the template.
		// If they can save raw HTML (unfiltered_html), render the preview faithfully
		// in a sandboxed iframe (see below); otherwise kses-restrict it so a
		// non-privileged editor never renders untrusted markup in the admin DOM.
		$can_raw_html = current_user_can( 'unfiltered_html' );

		$tags_for_template = array_merge(
			self::COMMON_TAGS,
			self::PER_TEMPLATE_TAGS[ $key ] ?? array()
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ppaccess-emails-form">
			<?php wp_nonce_field( 'ppaccess_save_email_template' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_email_template">
			<input type="hidden" name="template" value="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="level_id" value="<?php echo (int) $level_id; ?>">

			<div class="ppaccess-page-toolbar" style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:16px;flex-wrap:wrap">
				<label style="display:flex;align-items:center;gap:8px;font-weight:500">
					<span><?php esc_html_e( 'Template', 'paywallproject' ); ?></span>
					<select data-ppaccess-email-template-select style="min-width:280px">
						<?php
						$render_option = function ( string $tpl_key ) use ( $key ) {
							if ( ! isset( EmailService::TEMPLATES[ $tpl_key ] ) ) {
								return;
							}
							$url   = add_query_arg(
								array(
									'page'     => $this->slug,
									'template' => $tpl_key,
								),
								admin_url( 'admin.php' )
							);
							$about = EmailService::description( $tpl_key );
							printf(
								'<option value="%1$s" title="%4$s" %2$s>%3$s</option>',
								esc_url( $url ),
								selected( $tpl_key, $key, false ),
								esc_html( EmailService::template_label( $tpl_key ) ),
								/* translators: 1: who gets the email, 2: when it is sent. */
								esc_attr( sprintf( __( 'Who gets this: %1$s When: %2$s', 'paywallproject' ), $about['who'], $about['when'] ) )
							);
						};
						$grouped       = array();
		foreach ( $this->template_groups() as $group_label => $group_keys ) :
			?>
							<optgroup label="<?php echo esc_attr( $group_label ); ?>">
				<?php
				foreach ( $group_keys as $tpl_key ) {
					$grouped[] = $tpl_key;
					$render_option( $tpl_key );
				}
				?>
							</optgroup>
			<?php
						endforeach;
						// Defensive: surface any template not assigned to a group above.
						$ungrouped = array_diff( array_keys( EmailService::TEMPLATES ), $grouped );
		if ( ! empty( $ungrouped ) ) :
			?>
							<optgroup label="<?php esc_attr_e( 'Other', 'paywallproject' ); ?>">
				<?php
				foreach ( $ungrouped as $tpl_key ) {
					$render_option( $tpl_key );
				}
				?>
							</optgroup>
						<?php endif; ?>
					</select>
				</label>
				<?php if ( $supports_levels ) : ?>
					<label style="display:flex;align-items:center;gap:8px;font-weight:500">
						<span><?php esc_html_e( 'Audience', 'paywallproject' ); ?></span>
						<select data-ppaccess-email-audience-select style="min-width:220px">
							<?php
							$all_url = add_query_arg(
								array(
									'page'     => $this->slug,
									'template' => $key,
								),
								admin_url( 'admin.php' )
							);
							?>
							<option value="<?php echo esc_url( $all_url ); ?>" <?php selected( 0, $level_id ); ?>><?php esc_html_e( 'All subscribers (default)', 'paywallproject' ); ?></option>
							<?php foreach ( $levels as $lvl ) : ?>
								<?php
								$lvl_url = add_query_arg(
									array(
										'page'     => $this->slug,
										'template' => $key,
										'level_id' => (int) $lvl->id,
									),
									admin_url( 'admin.php' )
								);
								?>
								<option value="<?php echo esc_url( $lvl_url ); ?>" <?php selected( (int) $lvl->id, $level_id ); ?>><?php echo esc_html( $lvl->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
				<div style="display:flex;gap:8px">
					<button type="button" class="button button-secondary" data-ppaccess-email-test-toggle style="display:inline-flex;align-items:center;gap:6px">
						<span class="dashicons dashicons-email-alt" style="font-size:16px;width:16px;height:16px;line-height:1"></span>
						<?php esc_html_e( 'Send test', 'paywallproject' ); ?>
					</button>
					<button class="ppaccess-button" type="submit"><?php echo esc_html( $save_label ); ?></button>
				</div>
			</div>

			<div class="ppaccess-emails-grid" style="display:grid;grid-template-columns:minmax(0,1fr) 420px;gap:16px;align-items:start">
				<div>
					<div class="ppaccess-card" style="padding:20px;margin-bottom:16px">
						<h3 style="margin:0 0 6px 0;font-size:15px;font-weight:600;color:#1f2937"><?php echo esc_html( $label ); ?></h3>
						<?php $about = EmailService::description( $key ); ?>
						<div class="ppaccess-email-audience" style="margin:0 0 14px 0;font-size:13px;line-height:1.5;color:#4b5563">
							<p style="margin:0"><strong><?php esc_html_e( 'Who gets this:', 'paywallproject' ); ?></strong> <?php echo esc_html( $about['who'] ); ?></p>
							<p style="margin:0"><strong><?php esc_html_e( 'When:', 'paywallproject' ); ?></strong> <?php echo esc_html( $about['when'] ); ?></p>
						</div>

					<?php if ( $level_id > 0 && $active_level ) : ?>
						<?php $banner_level = '<strong>' . esc_html( $active_level->name ) . '</strong>'; ?>
						<div style="margin:0 0 16px 0;padding:12px 14px;border-radius:6px;font-size:13px;line-height:1.5;color:#1f2937;border:1px solid <?php echo esc_attr( $has_override ? '#bbf7d0' : '#fde68a' ); ?>;background:<?php echo esc_attr( $has_override ? '#f0fdf4' : '#fffbeb' ); ?>">
							<?php
							if ( $has_override ) {
								/* translators: %s: level name. */
								$banner_text = sprintf( esc_html__( 'You are editing the custom welcome email for the %s level. Changes apply to this level only.', 'paywallproject' ), $banner_level );
							} else {
								/* translators: %s: level name. */
								$banner_text = sprintf( esc_html__( 'The %s level uses the default welcome email. Saving here creates a custom version for this level only — other levels are unaffected.', 'paywallproject' ), $banner_level );
							}
							echo wp_kses( $banner_text, array( 'strong' => array() ) );
							?>
						</div>
					<?php endif; ?>

						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Enabled', 'paywallproject' ); ?></label>
							<div>
								<label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $tpl['enabled'] ) ); ?>> <?php esc_html_e( 'Send this email when triggered.', 'paywallproject' ); ?></label>
							</div>
						</div>

						<?php if ( 'admin_new_subscriber' === $key ) : ?>
							<?php
							// Levels are fetched here rather than reusing $levels
							// above: that one is only populated for templates
							// supporting per-level overrides, which this is not.
							$notify_levels = array_filter( array_map( 'intval', (array) ( $tpl['levels'] ?? array() ) ) );
							$all_levels    = $this->container->get( LevelRepository::class )->all();
							$notify_all    = empty( $notify_levels );
							?>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( 'Notify for levels', 'paywallproject' ); ?></label>
								<div>
									<?php if ( empty( $all_levels ) ) : ?>
										<p class="description" style="margin:0"><?php esc_html_e( 'No subscription levels exist yet.', 'paywallproject' ); ?></p>
									<?php else : ?>
										<div style="display:flex;flex-direction:column;gap:6px;max-height:220px;overflow:auto;padding:10px 12px;border:1px solid #e5e7eb;border-radius:6px;background:#fff">
											<?php foreach ( $all_levels as $lvl ) : ?>
												<label style="display:flex;align-items:center;gap:8px;font-size:13px">
													<input type="checkbox" name="notify_levels[]" value="<?php echo esc_attr( (string) $lvl->id ); ?>" <?php checked( in_array( (int) $lvl->id, $notify_levels, true ) ); ?>>
													<span><?php echo esc_html( $lvl->name ); ?></span>
													<?php if ( $lvl->is_free() ) : ?>
														<span style="font-size:11px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#6b7280;background:#f3f4f6;border:1px solid #e5e7eb;border-radius:999px;padding:1px 7px"><?php esc_html_e( 'Free', 'paywallproject' ); ?></span>
													<?php endif; ?>
												</label>
											<?php endforeach; ?>
										</div>
										<p class="description" style="margin:6px 0 0">
											<?php esc_html_e( 'Leave all unchecked to be notified about every level. Tick only the levels you want a signup email for — for example the paid plans, so free registrations stay out of your inbox.', 'paywallproject' ); ?>
											<?php if ( ! $notify_all ) : ?>
												<br><strong><?php esc_html_e( 'Note:', 'paywallproject' ); ?></strong>
												<?php esc_html_e( 'levels you add later will not be included until you tick them here.', 'paywallproject' ); ?>
											<?php endif; ?>
										</p>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( 'admin_subscription_expired' === $key ) : ?>
							<?php
							$sched_dir  = 'before' === ( $tpl['schedule_direction'] ?? 'after' ) ? 'before' : 'after';
							$sched_days = max( 0, (int) ( $tpl['schedule_days'] ?? 0 ) );
							?>
							<div class="ppaccess-form-row">
								<label for="schedule_days"><?php esc_html_e( 'When to send', 'paywallproject' ); ?></label>
								<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
									<input type="number" id="schedule_days" name="schedule_days" min="0" value="<?php echo esc_attr( (string) $sched_days ); ?>" style="width:72px">
									<span><?php esc_html_e( 'day(s)', 'paywallproject' ); ?></span>
									<select name="schedule_direction">
										<option value="after" <?php selected( 'after', $sched_dir ); ?>><?php esc_html_e( 'after expiry', 'paywallproject' ); ?></option>
										<option value="before" <?php selected( 'before', $sched_dir ); ?>><?php esc_html_e( 'before expiry', 'paywallproject' ); ?></option>
									</select>
									<p class="description" style="flex-basis:100%;margin:4px 0 0"><?php esc_html_e( 'Use 0 days after to notify on the expiry date. "Before" sends a heads-up while the subscription is still active (runs once a day via cron).', 'paywallproject' ); ?></p>
								</div>
							</div>
						<?php endif; ?>

						<div class="ppaccess-form-row">
							<label for="subject"><?php esc_html_e( 'Subject', 'paywallproject' ); ?></label>
							<div>
								<input id="subject" name="subject" type="text" class="large-text" value="<?php echo esc_attr( (string) $tpl['subject'] ); ?>" data-ppaccess-email-subject>
							</div>
						</div>

						<div class="ppaccess-form-row">
							<label for="body"><?php esc_html_e( 'Body', 'paywallproject' ); ?></label>
							<div>
								<textarea id="body" name="body" rows="10" class="large-text" data-ppaccess-email-body><?php echo esc_textarea( (string) $tpl['body'] ); ?></textarea>
							</div>
						</div>

						<?php if ( 'renewal_reminder' === $key ) : ?>
							<?php
							/** @var Settings $settings_for_reminders */
							$settings_for_reminders = $this->container->get( Settings::class );
							$reminder_days          = array_map( 'intval', (array) $settings_for_reminders->get( 'renewal_reminder_days', array( 30, 14, 1 ) ) );
							?>
							<div class="ppaccess-form-row">
								<label for="renewal_reminder_days"><?php esc_html_e( 'Send reminder days before expiry', 'paywallproject' ); ?></label>
								<div>
									<input id="renewal_reminder_days" name="renewal_reminder_days" type="text" class="regular-text" value="<?php echo esc_attr( implode( ', ', $reminder_days ) ); ?>" placeholder="30, 14, 1">
									<p class="description"><?php esc_html_e( 'Comma-separated days before a non-recurring subscription expires — one reminder per day, e.g. "30, 14, 1". Blank disables reminders. Recurring (auto-renewing) plans don\'t receive these, except readers marked to re-subscribe after an import, until they subscribe. Use {days_remaining} in the body to show the countdown.', 'paywallproject' ); ?></p>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( 'renewal_notice' === $key ) : ?>
							<?php
							$notice_levels = array_filter( array_map( 'intval', (array) ( $tpl['levels'] ?? array() ) ) );
							$notice_days   = RenewalNotice::days( $tpl );
							$renew_levels  = array_filter( $this->container->get( LevelRepository::class )->all(), array( RenewalNotice::class, 'level_can_renew' ) );
							?>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( 'Send for levels', 'paywallproject' ); ?></label>
								<div>
									<?php if ( empty( $renew_levels ) ) : ?>
										<p class="description" style="margin:0"><?php esc_html_e( 'No renewing levels exist yet.', 'paywallproject' ); ?></p>
									<?php else : ?>
										<div style="display:flex;flex-direction:column;gap:6px;max-height:220px;overflow:auto;padding:10px 12px;border:1px solid #e5e7eb;border-radius:6px;background:#fff">
											<?php foreach ( $renew_levels as $lvl ) : ?>
												<label style="display:flex;align-items:center;gap:8px;font-size:13px">
													<input type="checkbox" name="notice_levels[]" value="<?php echo esc_attr( (string) $lvl->id ); ?>" <?php checked( in_array( (int) $lvl->id, $notice_levels, true ) ); ?>>
													<span><?php echo esc_html( $lvl->name ); ?></span>
												</label>
											<?php endforeach; ?>
										</div>
										<p class="description" style="margin:6px 0 0"><?php esc_html_e( 'Only readers on the levels you tick get this email. None ticked sends it to nobody. Leave a level unticked if Stripe already emails its readers about upcoming renewals (Stripe Dashboard → Settings → Billing → Subscriptions and emails), or they get two.', 'paywallproject' ); ?></p>
									<?php endif; ?>
								</div>
							</div>
							<div class="ppaccess-form-row">
								<label for="notice_days"><?php esc_html_e( 'Send notice days before renewal', 'paywallproject' ); ?></label>
								<div>
									<input id="notice_days" name="notice_days" type="text" class="regular-text" value="<?php echo esc_attr( implode( ', ', $notice_days ) ); ?>" placeholder="7">
									<p class="description"><?php esc_html_e( 'Comma-separated days before Stripe charges a renewal, one notice for each, e.g. "14, 3". Blank means 7. A number as long as a level’s billing period is skipped for that level, so a monthly plan never gets a notice the day after it pays.', 'paywallproject' ); ?></p>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( in_array( $key, array( 'abandoned_checkout', 'abandoned_checkout_second' ), true ) ) : ?>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( 'When it sends', 'paywallproject' ); ?></label>
								<div>
									<p class="description" style="margin-top:0">
										<?php
										printf(
											/* translators: %s: link to the Abandoned checkout settings tab. */
											esc_html__( 'Timing, the number of reminders and the coupon for each reminder are on the %s settings tab. {coupon_line} is a whole sentence, and it and {coupon_code} are empty when this reminder carries no coupon, so write the offer with {coupon_line}. If this body leaves out {unsubscribe_link} or {business_address}, they are added at the bottom automatically.', 'paywallproject' ),
											'<a href="' . esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=abandoned-checkout' ) ) . '">' . esc_html__( 'Abandoned checkout', 'paywallproject' ) . '</a>'
										);
										?>
									</p>
								</div>
							</div>
						<?php endif; ?>

						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Merge tags', 'paywallproject' ); ?></label>
							<div>
								<div class="ppaccess-merge-tags" style="display:flex;flex-wrap:wrap;gap:6px">
									<?php foreach ( $tags_for_template as $tag ) : ?>
										<button type="button" class="ppaccess-merge-tag" data-ppaccess-merge-tag="<?php echo esc_attr( $tag ); ?>" title="<?php echo esc_attr( $sample_vars[ $tag ] ?? '' ); ?>" style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;background:#f1f5f9;border:1px solid #e2e8f0;color:#1e293b;padding:4px 10px;border-radius:999px;cursor:pointer"><?php echo esc_html( $tag ); ?></button>
									<?php endforeach; ?>
								</div>
								<p class="description" style="margin-top:8px"><?php esc_html_e( 'Click any tag to insert it at the cursor in the body. Tags specific to this template are listed alongside the common ones.', 'paywallproject' ); ?></p>
							</div>
						</div>

						<div class="ppaccess-page-toolbar" style="margin-top:8px;display:flex;gap:8px;align-items:center">
							<button class="ppaccess-button" type="submit"><?php echo esc_html( $save_label ); ?></button>
							<?php if ( $has_override ) : ?>
								<button type="button" class="button button-link-delete" data-ppaccess-email-revert><?php esc_html_e( 'Revert to default', 'paywallproject' ); ?></button>
							<?php endif; ?>
						</div>
					</div>

					<div class="ppaccess-card ppaccess-email-test-card" data-ppaccess-email-test-card style="padding:20px;margin-bottom:16px;display:none">
						<h3 style="margin:0 0 14px 0;font-size:15px;font-weight:600;color:#1f2937"><?php esc_html_e( 'Send test email', 'paywallproject' ); ?></h3>
						<div class="ppaccess-form-row">
							<label for="test_to"><?php esc_html_e( 'Send test to', 'paywallproject' ); ?></label>
							<div>
								<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
									<input id="test_to" type="email" class="regular-text" value="<?php echo esc_attr( $current_user_email ); ?>" data-ppaccess-email-test-to style="flex:1;min-width:240px">
								</div>
							</div>
						</div>
						<button class="ppaccess-button" type="button" data-ppaccess-email-test-send style="display:inline-flex;align-items:center;gap:6px">
							<span class="dashicons dashicons-email-alt" style="font-size:16px;width:16px;height:16px;line-height:1"></span>
							<?php esc_html_e( 'Send test email', 'paywallproject' ); ?>
						</button>
						<p data-ppaccess-email-test-result role="status" aria-live="polite" style="margin:10px 0 0 0;font-size:13px"></p>
					</div>
				</div>

				<aside class="ppaccess-emails-preview" style="position:sticky;top:32px">
					<div class="ppaccess-card" style="padding:20px">
						<h3 style="margin:0 0 4px 0;font-size:15px;font-weight:600"><?php esc_html_e( 'Preview', 'paywallproject' ); ?></h3>
						<p class="description" style="margin:0 0 14px 0;font-size:12px"><?php esc_html_e( 'Uses sample merge-tag values. Subject and body are shown separately.', 'paywallproject' ); ?></p>

						<div style="margin-bottom:12px;font-size:12px;color:#64748b;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px">
							<span style="display:block;color:#64748b;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;margin-bottom:3px"><?php esc_html_e( 'Subject', 'paywallproject' ); ?></span>
							<strong style="display:block;color:#1f2937;font-size:13px;line-height:1.4" data-ppaccess-preview-subject><?php echo esc_html( $rendered_subject ); ?></strong>
						</div>

						<div class="ppaccess-email-preview-stage" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px;min-height:420px">
							<div data-ppaccess-preview-body-card class="ppaccess-email-message" style="max-width:380px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;box-shadow:0 6px 24px rgba(15,23,42,0.06)">
								<div style="padding:10px 16px;background:#f9fafb;border-bottom:1px solid #e5e7eb;color:#64748b;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase"><?php esc_html_e( 'Email body', 'paywallproject' ); ?></div>
								<?php
								// Render the body inside a sandboxed iframe so full HTML emails
								// (<html>/<head>/<style>) render faithfully — matching what subscribers
								// receive — while the sandbox (no allow-scripts) neutralizes any script or
								// event-handler markup, so nothing executes in the admin page. Editors
								// without unfiltered_html get a kses-restricted body first, consistent with
								// the save path (SaveEmailTemplateHandler::sanitize_email_body).
								$preview_seed = $can_raw_html ? $rendered_body : wp_kses_post( $rendered_body );
								?>
								<iframe
									data-ppaccess-preview-body
									data-ppaccess-can-raw-html="<?php echo $can_raw_html ? '1' : '0'; ?>"
									title="<?php esc_attr_e( 'Email body preview', 'paywallproject' ); ?>"
									sandbox=""
									referrerpolicy="no-referrer"
									style="width:100%;min-height:360px;border:0;background:#fff;display:block"
									srcdoc="<?php echo esc_attr( $preview_seed ); ?>"></iframe>
							</div>
						</div>
					</div>
				</aside>
			</div>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ppaccess-emails-test-form" style="display:none">
			<?php wp_nonce_field( 'ppaccess_send_test_email' ); ?>
			<input type="hidden" name="action" value="ppaccess_send_test_email">
			<input type="hidden" name="template" value="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="level_id" value="<?php echo (int) $level_id; ?>">
			<input type="hidden" name="to" value="">
			<input type="hidden" name="subject" value="">
			<input type="hidden" name="body" value="">
		</form>

		<?php if ( $has_override ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ppaccess-emails-revert-form" style="display:none">
			<?php wp_nonce_field( 'ppaccess_save_email_template' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_email_template">
			<input type="hidden" name="template" value="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="level_id" value="<?php echo (int) $level_id; ?>">
			<input type="hidden" name="revert" value="1">
		</form>
		<?php endif; ?>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var SAMPLE = __PPACCESS_SAMPLE_VARS__;

			var subjectInput = document.querySelector('[data-ppaccess-email-subject]');
			var bodyInput    = document.querySelector('[data-ppaccess-email-body]');
			var bodyPane     = document.querySelector('[data-ppaccess-preview-body]');
			var subjectPane  = document.querySelector('[data-ppaccess-preview-subject]');
			// Same trust gate as the server render / save path: privileged editors
			// preview raw HTML, everyone else gets the JS sanitizer applied.
			var canRawHtml   = bodyPane && bodyPane.getAttribute('data-ppaccess-can-raw-html') === '1';

			function applyTags(s) {
				Object.keys(SAMPLE).forEach(function (k) {
					s = s.split(k).join(SAMPLE[k]);
				});
				return s;
			}
			function hasBlockHtml(text) {
				return /<\/?(address|blockquote|div|h[1-6]|hr|ol|p|pre|table|ul)\b/i.test(text);
			}
			// Mirror EmailService::is_structured_html — document-level markers only.
			// A stray <div>/<table> must NOT bypass paragraph wrapping.
			function isStructuredHtml(text) {
				return /<(?:!doctype|html|head|body)[\s>]/i.test(text);
			}
			function sanitizeEmailHtml(html) {
				var allowedTags = {
					a: ['href', 'title', 'target', 'rel'],
					br: [],
					blockquote: [],
					code: [],
					div: [],
					em: [],
					h1: [],
					h2: [],
					h3: [],
					h4: [],
					hr: [],
					li: [],
					ol: [],
					p: [],
					pre: [],
					span: [],
					strong: [],
					table: [],
					tbody: [],
					td: ['colspan', 'rowspan'],
					th: ['colspan', 'rowspan'],
					thead: [],
					tr: [],
					u: [],
					ul: []
				};
				var template = document.createElement('template');
				template.innerHTML = html;
				Array.prototype.slice.call(template.content.querySelectorAll('*')).forEach(function (node) {
					var tag = node.nodeName.toLowerCase();
					if (!Object.prototype.hasOwnProperty.call(allowedTags, tag)) {
						node.replaceWith(document.createTextNode(node.textContent || ''));
						return;
					}
					Array.prototype.slice.call(node.attributes).forEach(function (attr) {
						var name = attr.name.toLowerCase();
						var value = attr.value || '';
						if (allowedTags[tag].indexOf(name) === -1 || name.indexOf('on') === 0) {
							node.removeAttribute(attr.name);
							return;
						}
						if (name === 'href' && !/^(https?:|mailto:|\/|#)/i.test(value)) {
							node.removeAttribute(attr.name);
						}
					});
					if (tag === 'a' && node.getAttribute('target') === '_blank' && !node.getAttribute('rel')) {
						node.setAttribute('rel', 'noopener noreferrer');
					}
				});
				return template.innerHTML;
			}
			// Wrap a fragment (privileged: raw; otherwise sanitized) the same way the
			// send path does: bypass wpautop-style wrapping only for full documents.
			function maybeSanitize(html) {
				return canRawHtml ? html : sanitizeEmailHtml(html);
			}
			function paragraphize(text) {
				text = String(text || '').replace(/\r\n?/g, '\n').trim();
				if (!text) { return ''; }
				// Full HTML document: render as-is (matches EmailService skipping wpautop).
				if (isStructuredHtml(text)) {
					return maybeSanitize(text);
				}
				if (hasBlockHtml(text)) {
					return maybeSanitize(text);
				}
				return text.split(/\n{2,}/).map(function (p) {
					return '<p style="margin:0 0 14px 0">' + maybeSanitize(p).replace(/\n/g, '<br>') + '</p>';
				}).join('');
			}
			function renderPreview() {
				var subject = applyTags(subjectInput ? subjectInput.value : '');
				var bodyTxt = applyTags(bodyInput ? bodyInput.value : '');
				var html    = paragraphize(bodyTxt);
				// The preview pane is a sandboxed iframe; write via srcdoc so full
				// HTML documents render faithfully and nothing executes in the admin DOM.
				if (bodyPane) {
					if (!isStructuredHtml(html)) {
						html = '<div style="padding:20px 18px;color:#1f2937;background:#fff;'
							+ 'font-family:Arial,sans-serif;font-size:14px;line-height:1.55">' + html + '</div>';
					}
					bodyPane.setAttribute('srcdoc', html);
				}
				if (subjectPane) { subjectPane.textContent = subject; }
			}
			[subjectInput, bodyInput].forEach(function (el) {
				if (!el) { return; }
				el.addEventListener('input', renderPreview);
			});
			renderPreview();

			document.querySelectorAll('[data-ppaccess-merge-tag]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					if (!bodyInput) { return; }
					var tag = btn.getAttribute('data-ppaccess-merge-tag');
					var start = bodyInput.selectionStart || 0;
					var end   = bodyInput.selectionEnd   || 0;
					var v = bodyInput.value;
					bodyInput.value = v.slice(0, start) + tag + v.slice(end);
					bodyInput.focus();
					var pos = start + tag.length;
					bodyInput.setSelectionRange(pos, pos);
					renderPreview();
				});
			});

			var templateSelect = document.querySelector('[data-ppaccess-email-template-select]');
			if (templateSelect) {
				templateSelect.addEventListener('change', function () {
					if (templateSelect.value) { window.location.href = templateSelect.value; }
				});
			}

			var audienceSelect = document.querySelector('[data-ppaccess-email-audience-select]');
			if (audienceSelect) {
				audienceSelect.addEventListener('change', function () {
					if (audienceSelect.value) { window.location.href = audienceSelect.value; }
				});
			}

			var revertBtn  = document.querySelector('[data-ppaccess-email-revert]');
			var revertForm = document.getElementById('ppaccess-emails-revert-form');
			if (revertBtn && revertForm) {
				revertBtn.addEventListener('click', function () {
					if (window.confirm(__PPACCESS_REVERT_CONFIRM__)) {
						revertForm.submit();
					}
				});
			}

			var testCard   = document.querySelector('[data-ppaccess-email-test-card]');
			var testToggle = document.querySelector('[data-ppaccess-email-test-toggle]');
			if (testCard && testToggle) {
				testToggle.addEventListener('click', function () {
					var hidden = testCard.style.display === 'none' || !testCard.style.display;
					testCard.style.display = hidden ? '' : 'none';
					if (hidden) { testCard.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
				});
			}

			var testSend = document.querySelector('[data-ppaccess-email-test-send]');
			var testTo   = document.querySelector('[data-ppaccess-email-test-to]');
			var testForm = document.getElementById('ppaccess-emails-test-form');
			if (testSend && testTo && testForm) {
				var testResult = document.querySelector('[data-ppaccess-email-test-result]');
				testSend.addEventListener('click', function () {
					if (!testTo.value) { testTo.focus(); return; }
					// Send what is in the editor (what the preview shows), not the
					// last save, and stay on the page so unsaved edits are kept.
					testForm.querySelector('input[name="to"]').value = testTo.value;
					testForm.querySelector('input[name="subject"]').value = subjectInput ? subjectInput.value : '';
					testForm.querySelector('input[name="body"]').value = bodyInput ? bodyInput.value : '';
					if (!window.fetch || !window.FormData) { testForm.submit(); return; }
					var data = new FormData(testForm);
					data.append('json', '1');
					testSend.disabled = true;
					if (testResult) { testResult.textContent = ''; }
					function show(ok, message) {
						if (!testResult) { return; }
						testResult.style.color = ok ? '#15803d' : '#b91c1c';
						testResult.textContent = message;
					}
					// getAttribute: the form's own "action" input shadows form.action.
					fetch(testForm.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
						.then(function (res) { return res.json(); })
						.then(function (json) {
							show(!!json.success, json.data && json.data.message ? json.data.message : __PPACCESS_TEST_FAILED__);
						})
						.catch(function () { show(false, __PPACCESS_TEST_FAILED__); })
						.then(function () { testSend.disabled = false; });
				});
			}
		})();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_SAMPLE_VARS__'    => $sample_vars,
				'__PPACCESS_TEST_FAILED__'    => __( 'Failed to send test email.', 'paywallproject' ),
				'__PPACCESS_REVERT_CONFIRM__' => __( 'Revert this level to the default welcome email? The custom version will be removed.', 'paywallproject' ),
			)
		);
		?>
		<?php
	}
}
