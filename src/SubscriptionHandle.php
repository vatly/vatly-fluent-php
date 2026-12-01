<?php

declare(strict_types=1);

namespace Vatly\Fluent;

use DateTimeInterface;
use Vatly\API\Types\ScheduledSubscriptionUpdate;
use Vatly\Fluent\Actions\CancelSubscription;
use Vatly\Fluent\Actions\UpdateSubscriptionBilling;
use Vatly\Fluent\Actions\GetSubscription;
use Vatly\Fluent\Actions\ResumeSubscription;
use Vatly\Fluent\Actions\SwapSubscriptionPlan;
use Vatly\Fluent\Contracts\SubscriptionInterface;
use Vatly\Fluent\Contracts\SubscriptionWriter;
use Vatly\Fluent\Data\UpdateSubscriptionData;
use Vatly\Fluent\Exceptions\IncompleteInformationException;

/**
 * Framework-agnostic operations on a subscription.
 *
 * Wraps a SubscriptionInterface (the persistent state, owned by the driver)
 * with the actions that operate on it. Drivers expose this via
 * Vatly::subscription().
 */
class SubscriptionHandle
{
    public function __construct(
        private SubscriptionInterface $subscription,
        private SubscriptionWriter $subscriptions,
        private SwapSubscriptionPlan $swapAction,
        private CancelSubscription $cancelAction,
        private ResumeSubscription $resumeAction,
        private GetSubscription $getSubscriptionAction,
        private UpdateSubscriptionBilling $updateBillingAction,
    ) {
        //
    }

    /**
     * The underlying persistent subscription record.
     */
    public function model(): SubscriptionInterface
    {
        return $this->subscription;
    }

    // --- State accessors (delegate to SubscriptionInterface) ---

    public function getVatlyId(): string
    {
        return $this->subscription->getVatlyId();
    }

    public function getType(): string
    {
        return $this->subscription->getType();
    }

    public function getPlanId(): string
    {
        return $this->subscription->getPlanId();
    }

    public function getName(): string
    {
        return $this->subscription->getName();
    }

    public function getQuantity(): int
    {
        return $this->subscription->getQuantity();
    }

    public function getEndsAt(): ?DateTimeInterface
    {
        return $this->subscription->getEndsAt();
    }

    public function isCancelled(): bool
    {
        return $this->subscription->isCancelled();
    }

    public function cancelled(): bool
    {
        return $this->subscription->isCancelled();
    }

    public function isOnGracePeriod(): bool
    {
        return $this->subscription->isOnGracePeriod();
    }

    public function onGracePeriod(): bool
    {
        return $this->subscription->isOnGracePeriod();
    }

    public function isActive(): bool
    {
        return $this->subscription->isActive();
    }

    public function active(): bool
    {
        return $this->subscription->isActive();
    }

    public function isValid(): bool
    {
        return $this->subscription->isValid();
    }

    public function valid(): bool
    {
        return $this->subscription->isValid();
    }

    public function isRecurring(): bool
    {
        return $this->subscription->isRecurring();
    }

    public function recurring(): bool
    {
        return $this->subscription->isRecurring();
    }

    public function isEnded(): bool
    {
        return $this->subscription->isEnded();
    }

    public function ended(): bool
    {
        return $this->subscription->isEnded();
    }

    // --- Operations ---

    /**
     * Swap the subscription to a different plan.
     *
     * @param array<string, mixed> $options Extra parameters passed to the Vatly API
     *                                      (e.g. applyImmediately, invoiceImmediately,
     *                                      prorationCharge).
     */
    public function swap(string $planId, array $options = []): self
    {
        $response = $this->swapAction->execute(
            $this->subscription->getVatlyId(),
            $planId,
            $options,
        );

        $updated = $this->subscriptions->update(
            $this->subscription,
            new UpdateSubscriptionData(
                planId: $response->subscriptionPlanId,
                quantity: $response->quantity,
            ),
        );

        $this->subscription = $updated;

        return $this;
    }

    /**
     * Swap to a new plan and invoice immediately.
     *
     * Applies the plan change right away and creates an invoice for prorated charges.
     *
     * @param array<string, mixed> $options
     */
    public function swapAndInvoice(string $planId, array $options = []): self
    {
        $options['applyImmediately'] = true;
        $options['invoiceImmediately'] = true;

        return $this->swap($planId, $options);
    }

    /**
     * Swap to a new plan right away without charging for the change.
     *
     * The customer gets the new plan now, nothing is prorated or invoiced, and
     * the next renewal bills the new price. Vatly only reads `prorationCharge`
     * on an immediate change, so this always sets `applyImmediately` too.
     *
     * @param array<string, mixed> $options
     */
    public function swapWithoutCharge(string $planId, array $options = []): self
    {
        $options['applyImmediately'] = true;
        $options['prorationCharge'] = false;

        return $this->swap($planId, $options);
    }

    /**
     * Resume a subscription that is currently on its grace period.
     *
     * Reverses a pending cancellation while the subscription is still active.
     * Clears the local end date so the subscription is treated as active again.
     */
    public function resume(): self
    {
        $response = $this->resumeAction->execute($this->subscription->getVatlyId());

        $updated = $this->subscriptions->update(
            $this->subscription,
            new UpdateSubscriptionData(
                planId: $response->subscriptionPlanId,
                quantity: $response->quantity,
                clearEndsAt: true,
            ),
        );

        $this->subscription = $updated;

        return $this;
    }

    /**
     * Create a signed URL where the customer can update billing details
     * (billing address, VAT number, company name) via a hosted flow.
     *
     * Each call returns a fresh time-bounded link.
     *
     * Missing `redirectUrlSuccess` / `redirectUrlCanceled` keys are filled in
     * from the configured defaults
     * ({@see \Vatly\Fluent\Contracts\ConfigurationInterface::getDefaultRedirectUrlSuccess()}
     * and `getDefaultRedirectUrlCanceled()`); caller-supplied values always win.
     * If neither the caller nor the config provides a value, an
     * {@see IncompleteInformationException} is thrown.
     *
     * @param array<string, mixed> $prefillData May override `redirectUrlSuccess` /
     *                                          `redirectUrlCanceled`, and may include
     *                                          `billingAddress` as an optional prefill.
     *
     * @throws IncompleteInformationException When a required redirect URL resolves to an empty string.
     */
    public function updateBilling(array $prefillData = []): string
    {
        $link = $this->updateBillingAction->execute(
            $this->subscription->getVatlyId(),
            $prefillData,
        );

        return $link->href;
    }

    /**
     * Cancel the subscription at Vatly at the end of the current period
     * (grace period).
     *
     * The webhook reaction is responsible for updating the local end date
     * once Vatly confirms it.
     */
    public function cancel(): void
    {
        $this->cancelAction->execute($this->subscription->getVatlyId());
    }

    /**
     * The change scheduled to take effect at the next billing cycle, read live
     * from Vatly, or `null` when nothing is pending.
     *
     * A scheduled update is created by an update sent with `applyImmediately:
     * false`; it is cleared when the change is applied at renewal or discarded on
     * cancellation. Returns the typed
     * {@see \Vatly\API\Types\ScheduledSubscriptionUpdate} (plan id, name,
     * description, base price, quantity, interval, interval count, and
     * `effectiveAt` — the next-renewal date the change applies, nullable), so
     * consumers read its fields directly (e.g.
     * `->scheduledUpdate()?->effectiveAt`). This performs a live `GET` on the
     * subscription.
     */
    public function scheduledUpdate(): ?ScheduledSubscriptionUpdate
    {
        return $this->getSubscriptionAction
            ->execute($this->subscription->getVatlyId())
            ->scheduledUpdate;
    }

    /**
     * Whether the subscription currently has a change scheduled for its next
     * billing cycle. Performs a live `GET` on the subscription.
     */
    public function hasScheduledUpdate(): bool
    {
        return $this->scheduledUpdate() !== null;
    }

    /**
     * Why the subscription was canceled, read live from Vatly, or `null` unless a
     * cancellation has been requested. One of
     * {@see \Vatly\API\Types\CancellationReason} — `payment_failure` (recovery
     * exhausted after failed renewals), `merchant_request`, or `customer_request`
     * (from the self-service portal). Performs a live `GET` on the subscription.
     */
    public function cancellationReason(): ?string
    {
        return $this->getSubscriptionAction
            ->execute($this->subscription->getVatlyId())
            ->cancellationReason;
    }

    /**
     * Refresh the local subscription record from Vatly.
     */
    public function sync(): self
    {
        $response = $this->getSubscriptionAction->execute($this->subscription->getVatlyId());

        $endsAt = $this->resolveEndsAt($response);

        // Distinguish real mandate removal from the transient "no mandate yet"
        // state freshly-subscribed customers can be in (per
        // Vatly\API\Types\Mandate::$maskedIdentifier's docblock):
        //   - local had a mandate + API says null  → real removal, clear it
        //   - local had no mandate + API says null → transient, leave alone
        // Always-clear would wipe fresh mandates; never-clear would leave
        // removed mandates stale forever. The heuristic handles both.
        $localHasMandate = $this->subscription->getMandateMethod() !== null;
        $apiHasMandate = $response->mandate !== null;
        $shouldClearMandate = $localHasMandate && ! $apiHasMandate;

        $updated = $this->subscriptions->update(
            $this->subscription,
            new UpdateSubscriptionData(
                planId: $response->subscriptionPlanId,
                name: $response->name,
                quantity: $response->quantity,
                endsAt: $endsAt,
                mandate: $response->mandate,
                clearMandate: $shouldClearMandate,
            ),
        );

        $this->subscription = $updated;

        return $this;
    }

    private function resolveEndsAt(\Vatly\API\Resources\Subscription $response): ?DateTimeInterface
    {
        if ($response->endedAt !== null) {
            return new \DateTimeImmutable($response->endedAt);
        }

        if ($response->canceledAt !== null && $this->subscription->getEndsAt() === null) {
            return new \DateTimeImmutable($response->canceledAt);
        }

        return $this->subscription->getEndsAt();
    }
}
