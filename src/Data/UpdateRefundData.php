<?php

declare(strict_types=1);

namespace Vatly\Fluent\Data;

use Vatly\API\Resources\RefundLineCollection;
use Vatly\API\Types\TaxSummaryCollection;

/**
 * Data for updating an existing refund from Vatly.
 *
 * @immutable
 */
class UpdateRefundData
{
    public function __construct(
        public ?string $status = null,
        public ?int $total = null,
        public ?string $currency = null,
        public ?int $subtotal = null,
        public ?TaxSummaryCollection $taxSummary = null,
        /**
         * The `metadata` sent when the refund was created. Null means "no
         * change": none was sent, or the refund predates Vatly storing it.
         *
         * @var array<string, mixed>|null
         */
        public ?array $metadata = null,
        /**
         * The refund's lines. Each carries `originalOrderLineId` (the refunded
         * order's line id), `productType` and `productId`. Null means "no
         * change": the webhook payload has no `lines` key (older payloads).
         */
        public ?RefundLineCollection $lines = null,
    ) {}
}
