<?php
/**
 * Keeps a reader's add-ons in step with their plan.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * Each add-on is its own subscription and outlives the plan it was bought
 * with. The one link left: it stops renewing when the reader moves to a
 * plan that already includes it, however they got there: switched in
 * place, a fresh checkout, staff, or a change made in Stripe.
 *
 * @package PaywallProjectAccess
 */
final class AddOnLifecycle {

	/**
	 * Constructor.
	 *
	 * @param AddOns $addons Add-ons.
	 */
	public function __construct( private readonly AddOns $addons ) {}

	/**
	 * Hook in. Sites with no add-on level pay one option read per event.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_level_changed', array( $this, 'on_level_changed' ), 20, 3 );
		add_action( 'ppaccess_plan_activated', array( $this, 'on_plan_activated' ), 20, 2 );
		add_action( 'ppaccess_subscriber_plan_changed', array( $this, 'on_plan_changed' ), 20, 4 );
	}

	/**
	 * A plan that went live from a fresh checkout (not switched in place):
	 * add-ons it includes stop renewing and run to the end of their period.
	 *
	 * @param int $user_id  Reader.
	 * @param int $level_id Their new plan.
	 * @return void
	 */
	public function on_plan_activated( $user_id, $level_id ): void {
		$this->on_level_changed( $user_id, $level_id );
	}

	/**
	 * Any other change of plan: staff changing the level, or a change made
	 * in Stripe. Run once the request is done, so that a switch made in
	 * place, which also fires ppaccess_subscriber_level_changed and may
	 * credit the unused time, is handled by that first.
	 *
	 * @param int    $user_id      Reader.
	 * @param int    $new_level_id Their new plan.
	 * @param int    $old_level_id Their old plan.
	 * @param string $source       What made the change.
	 * @return void
	 */
	public function on_plan_changed( $user_id, $new_level_id, $old_level_id = 0, $source = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Matches the action's arguments.
		$key = (int) $user_id . ':' . (int) $new_level_id;
		if ( isset( $this->queued[ $key ] ) ) {
			return;
		}
		$this->queued[ $key ] = true;
		add_action(
			'shutdown',
			function () use ( $user_id, $new_level_id ): void {
				$this->on_level_changed( $user_id, $new_level_id );
			}
		);
	}

	/**
	 * Plan changes already waiting for the end of the request.
	 *
	 * @var array<string,bool>
	 */
	private array $queued = array();

	/**
	 * Stop paying for add-ons the reader's new plan already includes. On a
	 * prorated plan change they end now with the unused time credited;
	 * otherwise they run to the end of the period paid for.
	 *
	 * @param int    $user_id      Reader.
	 * @param int    $level_id     Their new plan.
	 * @param string $billing_mode How the plan change was billed ('' when it was not a plan change).
	 * @return void
	 */
	public function on_level_changed( $user_id, $level_id, $billing_mode = '' ): void {
		if ( array() === LevelRepository::addon_level_ids() ) {
			return;
		}
		$this->addons->end_included_in( (int) $user_id, (int) $level_id, PlanChangeBilling::PRORATE === $billing_mode );
	}
}
