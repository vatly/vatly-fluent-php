<?php

declare(strict_types=1);

namespace Vatly\Fluent\Webhooks\Reactions;

use Vatly\Fluent\Contracts\ChargebackRepositoryInterface;
use Vatly\Fluent\Contracts\CustomerBindingRepository;
use Vatly\Fluent\Contracts\WebhookReactionInterface;
use Vatly\Fluent\Data\StoreChargebackData;
use Vatly\Fluent\Data\UpdateChargebackData;
use Vatly\API\Webhooks\Events\OrderChargebackReceived;
use Vatly\API\Types\Money;
use Vatly\API\Types\TaxSummaryCollection;
use Vatly\API\Webhooks\Events\OrderChargebackReversed;
use Vatly\API\Webhooks\WebhookEventInterface;

/**
 * Persists `order.chargeback_*` webhooks onto the driver's local chargeback row
 * — the chargeback mirror of {@see SyncRefundOnStatusChange}.
 *
 * Store-or-update: a chargeback seen for the first time (`chargeback_received`)
 * is stored, resolving the host customer via bindings; a subsequent
 * `chargeback_reversed` for the same chargeback updates the existing row's
 * status/totals rather than inserting a duplicate. `chargeback_completed` (the
 * dispute was lost or accepted) is stored or updated the same way. This SDK
 * version has no typed event for it, so it is matched by event name and read
 * from the signed `object`, which keeps matching once the SDK adds a class for
 * it. Registered only when a
 * {@see ChargebackRepositoryInterface} is wired — without one, the typed
 * chargeback events are still dispatched for drivers to handle.
 *
 * The events carry the full customer id, status, and tax breakdown — the
 * webhook payload is the fat, signed resource snapshot — so the stored row is
 * persistence-grade without any follow-up API call.
 *
 * @immutable
 */
class SyncChargebackOnStatusChange implements WebhookReactionInterface
{
    public const CHARGEBACK_COMPLETED = 'order.chargeback_completed';

    public function __construct(
        private ChargebackRepositoryInterface $chargebacks,
        private CustomerBindingRepository $bindings,
    ) {}

    public function supports(object $event): bool
    {
        return $event instanceof OrderChargebackReceived
            || $event instanceof OrderChargebackReversed
            || self::isCompleted($event);
    }

    public function handle(object $event): void
    {
        if ($event instanceof WebhookEventInterface && self::isCompleted($event)) {
            $this->syncCompleted($event);

            return;
        }

        if (! $event instanceof OrderChargebackReceived
            && ! $event instanceof OrderChargebackReversed) {
            return;
        }

        $this->sync(
            chargebackId: $event->chargebackId,
            customerId: $event->customerId,
            status: $event->status,
            total: $event->total,
            currency: $event->currency,
            subtotal: $event->subtotal,
            taxSummary: $event->taxSummary,
            reason: $event->reason,
            originalOrderId: $event->originalOrderId,
            testmode: $event->testmode,
        );
    }

    private function sync(
        string $chargebackId,
        string $customerId,
        string $status,
        ?Money $total,
        string $currency,
        ?Money $subtotal,
        ?TaxSummaryCollection $taxSummary,
        ?string $reason,
        string $originalOrderId,
        bool $testmode,
    ): void {
        $existing = $this->chargebacks->findByVatlyId($chargebackId);

        if ($existing !== null) {
            $this->chargebacks->update($existing, new UpdateChargebackData(
                status: $status,
                // Chargeback events carry nullable Money — flatten when present,
                // otherwise leave the field untouched (UpdateChargebackData
                // treats null as "no change").
                total: $total?->toMinorUnits(),
                currency: $currency,
                subtotal: $subtotal?->toMinorUnits(),
                taxSummary: $taxSummary,
                reason: $reason,
            ));

            return;
        }

        $hostCustomerId = null;
        if ($customerId !== '') {
            $hostCustomerId = $this->bindings->hostCustomerIdFor($customerId);
            $this->bindings->record($customerId);
        }

        $this->chargebacks->store(new StoreChargebackData(
            vatlyId: $chargebackId,
            customerId: $customerId,
            status: $status,
            // StoreChargebackData::$total is a non-null int; nullable Money
            // flattens to 0 when the sparse (un-enriched) webhook carried no
            // amount.
            total: $total?->toMinorUnits() ?? 0,
            currency: $currency,
            originalOrderId: $originalOrderId,
            testmode: $testmode,
            reason: $reason,
            subtotal: $subtotal?->toMinorUnits(),
            taxSummary: $taxSummary,
            hostCustomerId: $hostCustomerId,
        ));
    }

    /**
     * Sync a completed chargeback from the signed webhook `object`, the same
     * chargeback resource the received and reversed events are built from.
     */
    private function syncCompleted(WebhookEventInterface $event): void
    {
        $payload = $event->getRawPayload();
        $object = is_array($payload['object'] ?? null) ? $payload['object'] : [];
        $total = is_array($object['total'] ?? null) ? Money::createResourceFromApiResult($object['total']) : null;
        $reason = (string) ($object['reason'] ?? '');

        $this->sync(
            chargebackId: (string) ($object['id'] ?? ''),
            customerId: (string) ($object['customerId'] ?? ''),
            status: (string) ($object['status'] ?? ''),
            total: $total,
            currency: $total->currency ?? '',
            subtotal: is_array($object['subtotal'] ?? null) ? Money::createResourceFromApiResult($object['subtotal']) : null,
            taxSummary: is_array($object['taxSummary'] ?? null) ? new TaxSummaryCollection($object['taxSummary']) : null,
            reason: $reason !== '' ? $reason : null,
            originalOrderId: (string) ($object['originalOrderId'] ?? $payload['entityId'] ?? ''),
            testmode: (bool) ($object['testmode'] ?? $payload['testmode'] ?? false),
        );
    }

    private static function isCompleted(object $event): bool
    {
        return $event instanceof WebhookEventInterface
            && $event->getEventName() === self::CHARGEBACK_COMPLETED;
    }
}
