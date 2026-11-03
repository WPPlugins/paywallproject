<?php
/**
 * Coupon writes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\OperationException;

/**
 * Save and delete coupons. Checkout creates the Stripe coupon the first time a coupon is used.
 *
 * @package PaywallProjectAccess
 */
final class CouponService {

	/**
	 * Constructor.
	 *
	 * @param CouponRepository $coupons Coupon repository.
	 * @param StripeGateway    $stripe  Stripe gateway, for the audit row's mode.
	 * @param AuditLog         $audit   Audit log.
	 */
	public function __construct(
		private readonly CouponRepository $coupons,
		private readonly StripeGateway $stripe,
		private readonly AuditLog $audit
	) {}

	/**
	 * Turn a Coupons form submission into coupon data for save().
	 *
	 * @param array<string,mixed> $post Unslashed form fields.
	 * @return array<string,mixed>
	 */
	public function sanitize_form( array $post ): array {
		$data = array(
			'id'              => (int) ( $post['id'] ?? 0 ),
			'code'            => sanitize_text_field( (string) ( $post['code'] ?? '' ) ),
			'type'            => 'fixed' === ( $post['type'] ?? 'percent' ) ? 'fixed' : 'percent',
			'value'           => (float) ( $post['value'] ?? 0 ),
			'max_redemptions' => '' !== ( $post['max_redemptions'] ?? '' ) ? (int) $post['max_redemptions'] : null,
			'expires_at'      => ! empty( $post['expires_at'] ) ? sanitize_text_field( (string) $post['expires_at'] ) . ' 23:59:59' : null,
			'level_ids'       => array_values( array_map( 'absint', (array) ( $post['level_ids'] ?? array() ) ) ),
			'status'          => 'active',
		);
		return $data + CouponDuration::from_input( $post['duration'] ?? CouponDuration::ONCE, $post['duration_in_months'] ?? 0 );
	}

	/**
	 * Coupon data for save() from a partial change, keeping every field the change leaves out.
	 *
	 * @param array<string,mixed>|null $existing Stored coupon row, or null to create one.
	 * @param array<string,mixed>      $changes  Fields to set: code, type, value, max_redemptions (null for no
	 *                                           limit), expires_on (Y-m-d, null for never), level_ids,
	 *                                           duration, duration_in_months.
	 * @return array<string,mixed>
	 * @throws OperationException When expires_on is not a date.
	 */
	public function apply_changes( ?array $existing, array $changes ): array {
		$level_ids = $existing ? json_decode( (string) ( $existing['level_ids'] ?? '' ), true ) : array();
		$expires   = $existing && ! empty( $existing['expires_at'] ) ? substr( (string) $existing['expires_at'], 0, 10 ) : '';
		if ( array_key_exists( 'expires_on', $changes ) ) {
			$expires = (string) ( $changes['expires_on'] ?? '' );
			$parsed  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $expires );
			if ( '' !== $expires && ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $expires ) ) {
				throw new OperationException( 'ppaccess_invalid_expiry', __( 'expires_on must be a date like 2026-12-31.', 'paywallproject' ), 400 );
			}
		}
		$max = $existing && null !== $existing['max_redemptions'] ? (string) $existing['max_redemptions'] : '';
		if ( array_key_exists( 'max_redemptions', $changes ) ) {
			$max = null === $changes['max_redemptions'] ? '' : (string) (int) $changes['max_redemptions'];
		}
		return $this->sanitize_form(
			array(
				'id'                 => $existing ? (int) $existing['id'] : 0,
				'code'               => $changes['code'] ?? ( $existing['code'] ?? '' ),
				'type'               => $changes['type'] ?? ( $existing['type'] ?? 'percent' ),
				'value'              => $changes['value'] ?? ( $existing['value'] ?? 0 ),
				'max_redemptions'    => $max,
				'expires_at'         => $expires,
				'level_ids'          => $changes['level_ids'] ?? ( is_array( $level_ids ) ? $level_ids : array() ),
				'duration'           => $changes['duration'] ?? ( $existing['duration'] ?? CouponDuration::ONCE ),
				'duration_in_months' => $changes['duration_in_months'] ?? ( $existing['duration_in_months'] ?? 0 ),
			)
		);
	}

	/**
	 * Save a coupon. An edit that changes the discount or duration drops the
	 * cached Stripe coupon, so the next checkout builds a fresh one.
	 *
	 * @param array<string,mixed> $data  Coupon data from sanitize_form() or apply_changes(). `id` 0 creates.
	 * @param ActorContext        $actor Who is saving.
	 * @return array{coupon:array<string,mixed>,created:bool,stripe_coupon_reset:bool}
	 * @throws OperationException When the data is invalid, the code is taken, or the row cannot be written; AuditUnavailableException when the audit log cannot record it.
	 * @throws \Throwable Whatever the write threw, after the audit row is closed as failed.
	 */
	public function save( array $data, ActorContext $actor ): array {
		return $this->save_over( $this->stored( (int) ( $data['id'] ?? 0 ) ), $data, $actor );
	}

	/**
	 * Apply a partial change to a coupon, or create one when `$id` is 0, and save it.
	 *
	 * @param int                 $id      Coupon ID, or 0.
	 * @param array<string,mixed> $changes Fields apply_changes() accepts.
	 * @param ActorContext        $actor   Who is saving.
	 * @return array{coupon:array<string,mixed>,created:bool,stripe_coupon_reset:bool}
	 * @throws OperationException When the coupon is missing or the change is invalid; AuditUnavailableException when the audit log cannot record it.
	 */
	public function save_changes( int $id, array $changes, ActorContext $actor ): array {
		$existing = $this->stored( $id );
		return $this->save_over( $existing, $this->apply_changes( $existing, $changes ), $actor );
	}

	/**
	 * @param int $id Coupon ID, or 0 for none.
	 * @return array<string,mixed>|null
	 * @throws OperationException When a non-zero ID names no live coupon.
	 */
	private function stored( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$coupon = $this->coupons->find( $id );
		if ( null === $coupon || 'deleted' === $coupon['status'] ) {
			throw new OperationException( 'ppaccess_coupon_not_found', __( 'Coupon not found.', 'paywallproject' ), 404 );
		}
		return $coupon;
	}

	/**
	 * @param array<string,mixed>|null $existing Stored coupon, or null to create.
	 * @param array<string,mixed>      $data     Coupon data.
	 * @param ActorContext             $actor    Who is saving.
	 * @return array{coupon:array<string,mixed>,created:bool,stripe_coupon_reset:bool}
	 * @throws OperationException When the data is invalid, the code is taken, or the row cannot be written; AuditUnavailableException when the audit log cannot record it.
	 * @throws \Throwable Whatever the write threw, after the audit row is closed as failed.
	 */
	private function save_over( ?array $existing, array $data, ActorContext $actor ): array {
		$id         = $existing ? (int) $existing['id'] : 0;
		$data['id'] = $id;
		$code       = strtoupper( (string) ( $data['code'] ?? '' ) );
		if ( '' === $code ) {
			throw new OperationException( 'ppaccess_coupon_code_required', __( 'Coupon code is required.', 'paywallproject' ), 400 );
		}
		$value = (float) ( $data['value'] ?? 0 );
		if ( $value < 0 || ( 'percent' === ( $data['type'] ?? '' ) && $value > 100 ) ) {
			throw new OperationException( 'ppaccess_invalid_coupon_value', __( 'The discount must be between 0 and 100 percent, or a fixed amount of 0 or more.', 'paywallproject' ), 400 );
		}
		$holder = $this->coupons->find_by_code( $code );
		if ( null !== $holder && (int) $holder['id'] !== $id ) {
			/* translators: %s: coupon code. */
			throw new OperationException( 'ppaccess_coupon_code_taken', sprintf( __( 'The code %s is already used by another coupon, including deleted ones. Choose another code.', 'paywallproject' ), $code ), 409 );
		}

		$reset = null !== $existing && ! empty( $existing['stripe_coupon_id'] ) && CouponDuration::stripe_terms_changed( $existing, $data );
		if ( $reset ) {
			$data['stripe_coupon_id'] = null;
		}
		$key = $this->begin( $actor, $existing ? (string) $id : 'new', $data );
		try {
			$saved_id = $this->coupons->save( $data );
			$coupon   = $saved_id > 0 ? $this->coupons->find( $saved_id ) : null;
		} catch ( \Throwable $e ) {
			$this->audit->fail( $key, $e->getMessage() );
			throw $e;
		}
		if ( null === $coupon ) {
			global $wpdb;
			$detail = ! empty( $wpdb->last_error ) ? ' (' . $wpdb->last_error . ')' : '';
			$this->audit->fail( $key, 'Could not save coupon.' . $detail );
			throw new OperationException( 'ppaccess_coupon_save_failed', __( 'Could not save coupon.', 'paywallproject' ) . $detail, 500 );
		}
		$this->audit->succeed( $key );
		return array(
			'coupon'              => $coupon,
			'created'             => null === $existing,
			'stripe_coupon_reset' => $reset,
		);
	}

	/**
	 * Delete a coupon. The row stays, marked deleted, so its code stays taken.
	 *
	 * @param int          $id    Coupon ID.
	 * @param ActorContext $actor Who is deleting.
	 * @return array{coupon:array<string,mixed>,deleted:bool}
	 * @throws OperationException When the coupon is missing; AuditUnavailableException when the audit log cannot record it.
	 */
	public function delete( int $id, ActorContext $actor ): array {
		$coupon = $this->coupons->find( $id );
		if ( null === $coupon ) {
			throw new OperationException( 'ppaccess_coupon_not_found', __( 'Coupon not found.', 'paywallproject' ), 404 );
		}
		if ( 'deleted' === $coupon['status'] ) {
			return array(
				'coupon'  => $coupon,
				'deleted' => false,
			);
		}
		$key = $this->begin( $actor, (string) $id, array( 'code' => $coupon['code'] ) );
		$this->coupons->delete( $id );
		$this->audit->succeed( $key );
		return array(
			'coupon'  => $coupon,
			'deleted' => true,
		);
	}

	/**
	 * @param ActorContext        $actor     Who is acting.
	 * @param string              $target_id Coupon ID, or `new`.
	 * @param array<string,mixed> $input     What is being written.
	 * @return string Audit key.
	 * @throws AuditUnavailableException When the row cannot be written.
	 */
	private function begin( ActorContext $actor, string $target_id, array $input ): string {
		try {
			return $this->audit->begin( $actor, 'coupon', $target_id, $input, $this->stripe->mode() );
		} catch ( AuditUnavailableException $e ) {
			throw AuditUnavailableException::for_staff();
		}
	}
}
