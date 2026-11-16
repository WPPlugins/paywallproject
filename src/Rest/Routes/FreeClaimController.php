<?php
/**
 * Free claim controller — activates a free Level for a guest or logged-in user
 * without going through Stripe.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Registration\FreeSignupPolicy;
use PaywallProjectAccess\Registration\OtpService;
use PaywallProjectAccess\Registration\Redirects;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Free claim controller — activates a free Level for a guest or logged-in user
 * without going through Stripe.
 *
 * @package PaywallProjectAccess
 */
final class FreeClaimController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/claim-free',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'claim' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
				'args'                => array(
					'source_post_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Asked by the checkout form once an email has been typed. It answers
		// one question — is this level free to this address — and changes
		// nothing: a "no" leaves the buyer on the checkout they were already
		// filling in, which is the whole point of asking separately.
		register_rest_route(
			$this->namespace,
			'/public/domain-eligibility',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'domain_eligibility' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Whether a level is free to an address because of its email domain.
	 *
	 * Deliberately says nothing about why the answer is no. "Not eligible"
	 * covers an unlisted domain, an address that already has an account and a
	 * level that grants nothing, so the endpoint cannot be used to enumerate
	 * which addresses are registered.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function domain_eligibility( WP_REST_Request $request ): WP_REST_Response {
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$slug   = sanitize_key( (string) $request->get_param( 'level' ) );
		$level  = '' !== $slug ? $levels->find_by_slug( $slug ) : null;
		$email  = sanitize_email( (string) $request->get_param( 'email' ) );

		$eligible = null !== $level
			&& 0 === get_current_user_id()
			&& is_email( $email )
			&& \PaywallProjectAccess\Registration\LevelDomainPolicy::grants( $level, $email )
			&& ! get_user_by( 'email', $email );

		return new WP_REST_Response( array( 'eligible' => $eligible ), 200 );
	}

	/**
	 * Claim free level.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function claim( WP_REST_Request $request ) {
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$slug   = sanitize_key( (string) $request->get_param( 'level' ) );
		$level  = '' !== $slug ? $levels->find_by_slug( $slug ) : null;
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Subscription level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		$restricted = \PaywallProjectAccess\Registration\LevelDomainPolicy::restricts( $level );

		// A priced level that names no domains is simply not claimable.
		if ( $level->price > 0 && ! $restricted ) {
			return new WP_Error( 'ppaccess_not_free', __( 'This level is not free.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		if ( $restricted ) {
			// Everything below must hold. On a priced level this is the
			// institution's people taking the plan their institution pays for;
			// on a free level it is the only thing standing between a staff or
			// student plan and the entire internet.
			$email = sanitize_email( (string) $request->get_param( 'email' ) );

			$ineligible = new WP_Error(
				'ppaccess_domain_not_eligible',
				__( 'This plan is only available to members of specific organizations, and this email address is not one of them.', 'paywallproject' ),
				array( 'status' => 403 )
			);

			// New accounts only. A logged-in claimer may already be paying for
			// this level, and swapping them onto a free grant would cancel a
			// live subscription on the strength of their email domain.
			if ( 0 !== get_current_user_id() || ! is_email( $email ) ) {
				return $ineligible;
			}

			if ( ! \PaywallProjectAccess\Registration\LevelDomainPolicy::grants( $level, $email ) ) {
				return $ineligible;
			}

			if ( get_user_by( 'email', $email ) ) {
				return new WP_Error( 'ppaccess_email_exists', __( 'An account with that email already exists. Please sign in first.', 'paywallproject' ), array( 'status' => 409 ) );
			}

			// Proof of the address is checked with the other new-account
			// rules below: FreeSignupPolicy::requires_code() is always true
			// for a restricted level, so the plan never goes to someone who
			// only typed a domain.
		}

		// Enforce whatever this level's Subscribe form fields require (e.g. a
		// shipping address for a free print tier). Applies to both new and
		// already-logged-in claimers.
		$ff      = (array) $level->form_fields;
		$missing = array();
		if ( FormFields::is_required( $ff, 'first_name' ) && '' === sanitize_text_field( (string) $request->get_param( 'first_name' ) ) ) {
			$missing[] = __( 'first name', 'paywallproject' );
		}
		if ( FormFields::is_required( $ff, 'last_name' ) && '' === sanitize_text_field( (string) $request->get_param( 'last_name' ) ) ) {
			$missing[] = __( 'last name', 'paywallproject' );
		}
		if ( FormFields::is_required( $ff, 'phone' ) && '' === sanitize_text_field( (string) $request->get_param( 'phone' ) ) ) {
			$missing[] = __( 'phone number', 'paywallproject' );
		}
		if ( FormFields::is_required( $ff, 'company' ) && '' === sanitize_text_field( (string) $request->get_param( 'company' ) ) ) {
			$missing[] = __( 'company name', 'paywallproject' );
		}
		if ( FormFields::is_required( $ff, 'address' ) && ! $this->address_is_complete( $this->address_from_request( $request, 'address' ) ) ) {
			$missing[] = __( 'billing address', 'paywallproject' );
		}
		if ( FormFields::is_required( $ff, 'shipping' ) && ! $this->address_is_complete( $this->address_from_request( $request, 'shipping' ) ) ) {
			$missing[] = __( 'shipping address', 'paywallproject' );
		}
		// A level open only to some postal codes (or to all but some) checks
		// the shipping postal code before anything is created. Applies to new
		// and logged-in claimers alike: the plan is for an address, not a person.
		$postal_refusal = \PaywallProjectAccess\Subscriptions\PostalCodePolicy::refusal(
			$level,
			sanitize_text_field( (string) $request->get_param( 'shipping_postal_code' ) ),
			\PaywallProjectAccess\Subscriptions\PostalCodePolicy::alternative( $level, $levels, $this->container->get( Settings::class ) )
		);
		if ( null !== $postal_refusal ) {
			return new WP_Error(
				'ppaccess_postal_code_not_eligible',
				$postal_refusal['message'],
				array(
					'status'    => 403,
					'alt_url'   => $postal_refusal['alt_url'],
					'alt_label' => $postal_refusal['alt_label'],
				)
			);
		}

		if ( ! empty( $missing ) ) {
			return new WP_Error(
				'ppaccess_missing_fields',
				/* translators: %s: comma-separated list of missing field names. */
				sprintf( __( 'Please complete the required fields: %s.', 'paywallproject' ), implode( ', ', $missing ) ),
				array( 'status' => 400 )
			);
		}

		$user_id        = get_current_user_id();
		$created        = false;
		$source_post_id = $this->source_post_id_from_request( $request );

		if ( 0 === $user_id ) {
			$email      = sanitize_email( (string) $request->get_param( 'email' ) );
			$first_name = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
			$last_name  = sanitize_text_field( (string) $request->get_param( 'last_name' ) );

			if ( ! is_email( $email ) ) {
				return new WP_Error( 'ppaccess_invalid_input', __( 'A valid email is required.', 'paywallproject' ), array( 'status' => 400 ) );
			}
			if ( \PaywallProjectAccess\Registration\EmailDomainPolicy::is_blocked( $this->container->get( \PaywallProjectAccess\Support\Settings::class ), $email ) ) {
				return new WP_Error(
					'ppaccess_email_domain_blocked',
					__( 'This email address can’t be used for free registration. Please use a different email, or subscribe to a paid plan.', 'paywallproject' ),
					array( 'status' => 403 )
				);
			}
			$existing = get_user_by( 'email', $email );
			if ( $existing ) {
				return new WP_Error( 'ppaccess_email_exists', __( 'An account with that email already exists. Please sign in first.', 'paywallproject' ), array( 'status' => 409 ) );
			}

			// A level may let the reader choose their password. Otherwise
			// they get a random one and sign in later by emailed link.
			$password = wp_generate_password( 16, true );
			if ( FreeSignupPolicy::asks_password( $level ) ) {
				$password = (string) $request->get_param( 'password' );
				$problem  = FreeSignupPolicy::password_problem( $password );
				if ( null !== $problem ) {
					return new WP_Error( 'ppaccess_invalid_password', $problem, array( 'status' => 400 ) );
				}
			}

			// Proof of the address, when the level asks for it. The token is
			// the single-use one verify-otp handed to the browser that typed
			// the code, so nobody else can take an account for an address
			// someone has just confirmed — which matters all the more when
			// the claimer also chooses the password. Checked last because
			// reading the token spends it.
			$otp = null;
			if ( FreeSignupPolicy::requires_code( $level ) ) {
				$otp         = new OtpService(
					$this->container->get( EmailService::class ),
					$this->container->get( Settings::class )
				);
				$token_email = $otp->verify_submit_token( (string) $request->get_param( 'otp_token' ) );
				if ( ! $otp->is_verified( $email ) || '' === $token_email || strtolower( $token_email ) !== strtolower( $email ) ) {
					return new WP_Error( 'ppaccess_otp_required', __( 'Please confirm your email address before continuing.', 'paywallproject' ), array( 'status' => 403 ) );
				}
			}

			$user_id = wp_create_user( $email, $password, $email );
			if ( is_wp_error( $user_id ) ) {
				return new WP_Error( 'ppaccess_user_create_failed', $user_id->get_error_message(), array( 'status' => 502 ) );
			}
			wp_update_user(
				array(
					'ID'         => $user_id,
					'first_name' => $first_name,
					'last_name'  => $last_name,
				)
			);

			// Don't send the welcome email here: SubscriptionService::activate()
			// below sets the subscriber active, which fires
			// ppaccess_subscriber_status_changed and lets WelcomeEmail::on_status_changed()
			// send it with the correct level resolved. Sending it here too
			// would duplicate it, since that path doesn't know the level yet.

			// The code and its confirmation are spent: neither can open a
			// second account, or this one again.
			if ( null !== $otp ) {
				$otp->consume_code( $email );
				$otp->consume_verification( $email );
			}

			self::log_in_user( (int) $user_id );
			$created = true;
		}

		// Compute expiry from the level's interval; 0 = lifetime.
		$expires = null;
		if ( (int) $level->interval_count > 0 ) {
			$ts      = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $level->interval );
			$expires = $ts ? (int) $ts : null;
		}

		// Persist the profile / mailing fields BEFORE activating, so the
		// shipping address is on file when activation fires
		// ppaccess_subscriber_status_changed — integrations that sync on that
		// event (e.g. Givebutter) then see the address on the first sync
		// instead of creating an address-less record.
		$this->save_profile_fields( (int) $user_id, $request, $ff );

		/** @var SubscriptionService $service */
		$service = $this->container->get( SubscriptionService::class );
		$service->activate( (int) $user_id, $level->id, $expires, null, null );
		update_user_meta( (int) $user_id, '_ppaccess_payment_type', 'free' );

		if ( $source_post_id > 0 ) {
			/** @var AnalyticsEvents $analytics */
			$analytics = $this->container->get( AnalyticsEvents::class );
			$analytics->free_conversion( (int) $user_id, (int) $level->id, $source_post_id, array( 'created' => $created ) );
		}

		do_action( 'ppaccess_free_level_claimed', (int) $user_id, $level->id, $created );

		// Post-claim destination: the article they were reading (if any), else
		// home — never the subscribe page they're on.
		$fallback = home_url( '/' );
		if ( $source_post_id > 0 ) {
			$perm = (string) get_permalink( $source_post_id );
			if ( '' !== $perm ) {
				$fallback = add_query_arg( 'ppaccess_subscribed', 1, $perm );
			}
		}
		$redirect = apply_filters( 'ppaccess_free_level_redirect_url', $fallback, $level, (int) $user_id );
		if ( $created ) {
			/** @var Redirects $redirects */
			$redirects = $this->container->get( Redirects::class );
			$redirect  = $redirects->registration_redirect( (int) $user_id, (string) ( $request->get_param( 'redirect_to' ) ?? '' ), (string) $redirect );
		}

		return new WP_REST_Response(
			array(
				'status'   => 'succeeded',
				'redirect' => (string) $redirect,
				'debug'    => array(
					'level_id'        => $level->id,
					'level_slug'      => $level->slug,
					'level_price'     => $level->price,
					'level_recurring' => $level->recurring,
					'user_id'         => $user_id,
					'expires'         => $expires,
					'interval_count'  => $level->interval_count,
					'interval'        => $level->interval,
					'meta_level_id'   => (int) get_user_meta( (int) $user_id, '_ppaccess_level_id', true ),
					'meta_status'     => (string) get_user_meta( (int) $user_id, '_ppaccess_status', true ),
					'meta_expires'    => (int) get_user_meta( (int) $user_id, '_ppaccess_expires', true ),
				),
			)
		);
	}

	/**
	 * Get source post ID from request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int Post ID.
	 */
	private function source_post_id_from_request( WP_REST_Request $request ): int {
		$post_id = absint( $request->get_param( 'source_post_id' ) );
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * Build a normalized address array from prefixed request params
	 * (e.g. shipping_line1 -> line1) matching the keys used elsewhere for
	 * _ppaccess_shipping_address / _ppaccess_address.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param string          $prefix  'shipping' or 'address'.
	 * @return array<string,string>
	 */
	private function address_from_request( WP_REST_Request $request, string $prefix ): array {
		return array(
			'line1'       => sanitize_text_field( (string) $request->get_param( $prefix . '_line1' ) ),
			'line2'       => sanitize_text_field( (string) $request->get_param( $prefix . '_line2' ) ),
			'city'        => sanitize_text_field( (string) $request->get_param( $prefix . '_city' ) ),
			'state'       => sanitize_text_field( (string) $request->get_param( $prefix . '_state' ) ),
			'postal_code' => sanitize_text_field( (string) $request->get_param( $prefix . '_postal_code' ) ),
			'country'     => sanitize_text_field( (string) $request->get_param( $prefix . '_country' ) ),
		);
	}

	/**
	 * Whether an address has the parts needed to be usable/shippable.
	 *
	 * @param array<string,string> $addr Address array.
	 * @return bool
	 */
	private function address_is_complete( array $addr ): bool {
		return '' !== ( $addr['line1'] ?? '' )
			&& '' !== ( $addr['city'] ?? '' )
			&& '' !== ( $addr['postal_code'] ?? '' )
			&& '' !== ( $addr['country'] ?? '' );
	}

	/**
	 * Persist the level's collected profile / address fields to user meta,
	 * mirroring the paid checkout's storage keys.
	 *
	 * @param int                 $user_id User ID.
	 * @param WP_REST_Request     $request REST request.
	 * @param array<string,mixed> $ff  Level form-field config.
	 * @return void
	 */
	private function save_profile_fields( int $user_id, WP_REST_Request $request, array $ff ): void {
		$first = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		$last  = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		$name  = array();
		if ( '' !== $first ) {
			$name['first_name'] = $first;
		}
		if ( '' !== $last ) {
			$name['last_name'] = $last;
		}
		if ( ! empty( $name ) ) {
			$name['ID'] = $user_id;
			wp_update_user( $name );
		}

		if ( FormFields::is_visible( $ff, 'phone' ) ) {
			$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
			if ( '' !== $phone ) {
				update_user_meta( $user_id, '_ppaccess_phone', $phone );
			}
		}
		if ( FormFields::is_visible( $ff, 'company' ) ) {
			$company = sanitize_text_field( (string) $request->get_param( 'company' ) );
			if ( '' !== $company ) {
				update_user_meta( $user_id, '_ppaccess_company', $company );
			}
		}
		if ( FormFields::is_visible( $ff, 'address' ) ) {
			$billing = array_filter( $this->address_from_request( $request, 'address' ) );
			if ( ! empty( $billing ) ) {
				update_user_meta( $user_id, '_ppaccess_address', $billing );
			}
		}
		if ( FormFields::is_visible( $ff, 'shipping' ) ) {
			$shipping = array_filter( $this->address_from_request( $request, 'shipping' ) );
			if ( ! empty( $shipping ) ) {
				update_user_meta( $user_id, '_ppaccess_shipping_address', $shipping );
			}
		}
	}
}
