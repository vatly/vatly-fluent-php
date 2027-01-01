<?php

declare(strict_types=1);

namespace Vatly\Fluent\Tests\Webhooks;

use Mockery;
use Vatly\API\VatlyApiClient;
use Vatly\Fluent\Contracts\CustomerBindingRepository;
use Vatly\Fluent\Contracts\EventDispatcherInterface;
use Vatly\Fluent\Contracts\RefundInterface;
use Vatly\Fluent\Contracts\RefundRepositoryInterface;
use Vatly\Fluent\Contracts\WebhookCallRepositoryInterface;
use Vatly\Fluent\Contracts\WebhookReactionInterface;
use Vatly\Fluent\Data\StoreRefundData;
use Vatly\Fluent\Data\UpdateRefundData;
use Vatly\API\Webhooks\Events\CheckoutPaid;
use Vatly\API\Webhooks\Events\OneOffProductArchived;
use Vatly\API\Webhooks\Events\OneOffProductUnarchived;
use Vatly\API\Webhooks\Events\OneOffProductUpdateApproved;
use Vatly\API\Webhooks\Events\OneOffProductUpdateRejected;
use Vatly\API\Webhooks\Events\OneOffProductUpdateSubmitted;
use Vatly\API\Webhooks\Events\OrderPaymentFailed;
use Vatly\API\Webhooks\Events\SubscriptionPlanArchived;
use Vatly\API\Webhooks\Events\SubscriptionPlanUnarchived;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateApproved;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateRejected;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateSubmitted;
use Vatly\API\Webhooks\Events\SubscriptionCanceledForNonpayment;
use Vatly\API\Webhooks\Events\SubscriptionStarted;
use Vatly\API\Webhooks\Events\UnsupportedWebhookReceived;
use Vatly\Fluent\Exceptions\InvalidWebhookSignatureException;
use Vatly\Fluent\Exceptions\WebhookModeMismatchException;
use Vatly\API\Webhooks\WebhookEventFactory;
use Vatly\Fluent\Tests\TestCase;
use Vatly\Fluent\Contracts\ChargebackInterface;
use Vatly\Fluent\Contracts\ChargebackRepositoryInterface;
use Vatly\Fluent\Data\UpdateChargebackData;
use Vatly\Fluent\Contracts\OrderInterface;
use Vatly\Fluent\Contracts\OrderRepositoryInterface;
use Vatly\Fluent\Data\StoreOrderData;
use Vatly\Fluent\Webhooks\Reactions\StoreOrderOnPaid;
use Vatly\Fluent\Webhooks\Reactions\StoreOrderOnPaymentFailed;
use Vatly\Fluent\Webhooks\Reactions\SyncChargebackOnStatusChange;
use Vatly\Fluent\Webhooks\Reactions\SyncRefundOnStatusChange;
use Vatly\Fluent\Webhooks\WebhookProcessor;

/**
 * End-to-end: the processor verifies the HMAC signature, builds a typed event
 * straight from the signed (fat) webhook payload — no follow-up API GET — runs
 * matching reactions, then dispatches. The {@see WebhookEventFactory} holds a
 * real, un-stubbed {@see VatlyApiClient} used only for in-memory hydration; any
 * HTTP attempt would fail (no API key), proving "zero API calls" by construction.
 */
class WebhookProcessorTest extends TestCase
{
    private string $secret;
    private WebhookEventFactory $eventFactory;
    private WebhookCallRepositoryInterface $repository;
    private EventDispatcherInterface $dispatcher;
    private WebhookProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secret = 'test-webhook-secret';
        $this->eventFactory = new WebhookEventFactory(new VatlyApiClient());
        $this->repository = Mockery::mock(WebhookCallRepositoryInterface::class);
        $this->dispatcher = Mockery::mock(EventDispatcherInterface::class);

        $this->processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
        );
    }

    public function test_it_processes_a_valid_webhook_end_to_end(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: $this->fatSubscription([
                'id' => 'sub_123',
                'customerId' => 'cus_456',
                'subscriptionPlanId' => 'plan_789',
                'name' => 'Premium Plan',
                'quantity' => 1,
                'mandate' => null,
            ]),
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository
            ->shouldReceive('record')
            ->once()
            ->withArgs(function (
                string $id,
                string $resource,
                string $eventName,
                string $entityType,
                string $entityId,
                bool $testmode,
                \DateTimeInterface $createdAt,
                array $object,
                ?string $vatlyCustomerId,
            ) {
                return $id === 'webhook_event_abc'
                    && $resource === 'webhook_event'
                    && $eventName === 'subscription.started'
                    && $entityType === 'subscription'
                    && $entityId === 'sub_123'
                    && $testmode === false
                    && $createdAt->format('Y-m-d') === '2024-01-15'
                    && $object['customerId'] === 'cus_456'
                    && $vatlyCustomerId === 'cus_456';
            });

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(function (object $event) {
                return $event instanceof SubscriptionStarted
                    && $event->customerId === 'cus_456'
                    && $event->subscriptionId === 'sub_123'
                    && $event->planId === 'plan_789';
            });

        $this->processor->handle($payload, $signature);
    }

    public function test_the_log_gets_the_customers_personal_data_redacted_and_keeps_its_shape(): void
    {
        $object = $this->fatSubscription([
            'id' => 'sub_123',
            'customerId' => 'cus_456',
            'subscriptionPlanId' => 'plan_789',
            'name' => 'Premium Plan',
            'quantity' => 1,
            'mandate' => ['method' => 'creditcard', 'maskedIdentifier' => '**** 4242'],
        ]);
        $object['billingAddress'] = [
            'fullName' => 'Erin Tester',
            'email' => 'erin@example.com',
            'streetAndNumber' => 'Keizersgracht 1',
            'region' => null,
            'country' => 'NL',
            'isBusiness' => false,
            'taxId' => 'NL123456789B01',
        ];
        $payload = $this->makePayload(
            id: 'webhook_event_pii',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: $object,
        );

        $recorded = null;
        $this->repository->shouldReceive('record')->once()->withArgs(
            function (string $id, string $resource, string $eventName, string $entityType, string $entityId, bool $testmode, \DateTimeInterface $createdAt, array $object) use (&$recorded) {
                $recorded = $object;

                return true;
            }
        );
        // Listeners still get the event built from the unredacted payload.
        $this->dispatcher->shouldReceive('dispatch')->once()->withArgs(
            fn (object $event) => $event instanceof SubscriptionStarted && $event->customerId === 'cus_456'
        );

        $this->processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));

        self::assertSame([
            'fullName' => '[redacted]',
            'email' => '[redacted]',
            'streetAndNumber' => '[redacted]',
            'region' => null,
            'country' => '[redacted]',
            'isBusiness' => false,
            'taxId' => '[redacted]',
        ], $recorded['billingAddress']);
        self::assertSame(['method' => '[redacted]', 'maskedIdentifier' => '[redacted]'], $recorded['mandate']);
        // Everything outside the personal fields is recorded as Vatly sent it.
        self::assertSame('cus_456', $recorded['customerId']);
        self::assertSame('Premium Plan', $recorded['name']);
        self::assertSame(array_keys($object), array_keys($recorded));

        // Nested structures keep their shape too.
        self::assertSame(
            ['customerDetails' => ['address' => ['city' => '[redacted]', 'lines' => ['[redacted]']]]],
            \Vatly\Fluent\Webhooks\WebhookCallRedactor::redact(['customerDetails' => ['address' => ['city' => 'Amsterdam', 'lines' => ['Keizersgracht 1']]]]),
        );
    }

    public function test_the_log_redacts_a_customer_objects_own_email_and_name(): void
    {
        // customer.newsletter_consent_given sends the customer itself as `object`.
        $object = [
            'id' => 'cus_456',
            'resource' => 'customer',
            'email' => 'erin@example.com',
            'name' => 'Erin Tester',
            'testmode' => false,
            'createdAt' => '2024-01-15T10:00:00+00:00',
            'metadata' => [],
        ];
        $payload = $this->makePayload(
            id: 'webhook_event_newsletter',
            eventName: 'customer.newsletter_consent_given',
            entityType: 'customer',
            entityId: 'cus_456',
            object: $object,
        );

        $recorded = null;
        $this->repository->shouldReceive('record')->once()->withArgs(
            function (string $id, string $resource, string $eventName, string $entityType, string $entityId, bool $testmode, \DateTimeInterface $createdAt, array $object) use (&$recorded) {
                $recorded = $object;

                return true;
            }
        );
        // Listeners still get the customer's real email.
        $this->dispatcher->shouldReceive('dispatch')->once()->withArgs(
            fn (object $event) => $event instanceof UnsupportedWebhookReceived && $event->object['email'] === 'erin@example.com'
        );

        $this->processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));

        self::assertSame(array_replace($object, ['email' => '[redacted]', 'name' => '[redacted]']), $recorded);
        self::assertSame(array_keys($object), array_keys($recorded));
    }

    public function test_the_log_keeps_the_top_level_name_and_email_of_other_resources(): void
    {
        $plan = ['id' => 'plan_1', 'resource' => 'subscription_plan', 'name' => 'Pro', 'email' => 'not-personal'];

        self::assertSame($plan, \Vatly\Fluent\Webhooks\WebhookCallRedactor::redact($plan));
    }

    public function test_a_completed_chargeback_updates_the_local_row(): void
    {
        $existing = Mockery::mock(ChargebackInterface::class);
        $chargebacks = Mockery::mock(ChargebackRepositoryInterface::class);
        $chargebacks->shouldReceive('findByVatlyId')->with('chargeback_1')->once()->andReturn($existing);
        $chargebacks->shouldReceive('update')->once()->with($existing, Mockery::on(
            fn (UpdateChargebackData $data) => $data->status === 'lost'
                && $data->total === 9900
                && $data->subtotal === 8182
                && $data->currency === 'EUR'
                && $data->reason === 'fraudulent'
                && $data->taxSummary?->items[0]->amount->toMinorUnits() === 1718,
        ))->andReturn($existing);
        $bindings = Mockery::mock(CustomerBindingRepository::class);
        $bindings->shouldNotReceive('record');

        $this->repository->shouldReceive('record')->once();
        $this->dispatcher->shouldReceive('dispatch')->once();

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            reactions: [new SyncChargebackOnStatusChange($chargebacks, $bindings)],
        );

        $payload = $this->makePayload('webhook_event_cb_completed', 'order.chargeback_completed', 'chargeback', 'ord_1', [
            'id' => 'chargeback_1',
            'resource' => 'chargeback',
            'customerId' => 'cus_456',
            'createdAt' => '2024-01-15T10:00:00+00:00',
            'testmode' => false,
            'status' => 'lost',
            'amount' => ['currency' => 'EUR', 'value' => '99.00'],
            'settlementAmount' => ['currency' => 'EUR', 'value' => '99.00'],
            'total' => ['currency' => 'EUR', 'value' => '99.00'],
            'subtotal' => ['currency' => 'EUR', 'value' => '81.82'],
            'taxSummary' => [[
                'taxRate' => ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0],
                'amount' => ['currency' => 'EUR', 'value' => '17.18'],
            ]],
            'reason' => 'fraudulent',
            'originalOrderId' => 'ord_1',
        ]);
        $processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));
    }

    public function test_it_runs_matching_reactions_before_dispatching(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_xyz',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: $this->fatSubscription([
                'id' => 'sub_123',
                'customerId' => 'cus_456',
                'subscriptionPlanId' => 'plan_789',
                'name' => 'Premium Plan',
                'quantity' => 1,
                'mandate' => null,
            ]),
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository->shouldReceive('record')->once();
        $this->dispatcher->shouldReceive('dispatch')->once();

        $matchingReaction = Mockery::mock(WebhookReactionInterface::class);
        $matchingReaction->shouldReceive('supports')->once()->andReturn(true);
        $matchingReaction->shouldReceive('handle')->once()->withArgs(function ($event) {
            return $event instanceof SubscriptionStarted;
        });

        $nonMatchingReaction = Mockery::mock(WebhookReactionInterface::class);
        $nonMatchingReaction->shouldReceive('supports')->once()->andReturn(false);
        $nonMatchingReaction->shouldNotReceive('handle');

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            reactions: [$matchingReaction, $nonMatchingReaction],
        );

        $processor->handle($payload, $signature);
    }

    public function test_it_processes_a_payment_failed_webhook_end_to_end(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_pf',
            eventName: 'order.payment_failed',
            entityType: 'order',
            entityId: 'ord_dunning_1',
            object: $this->fatOrder([
                'id' => 'ord_dunning_1',
                'customerId' => 'cus_456',
                'status' => 'pending',
                'total' => ['currency' => 'EUR', 'value' => '49.00'],
                'subtotal' => ['currency' => 'EUR', 'value' => '40.50'],
                'paymentMethod' => 'sepa_direct_debit',
                'taxRates' => [
                    ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '8.50'],
                ],
            ]),
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository->shouldReceive('record')->once();

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(function (object $event) {
                return $event instanceof OrderPaymentFailed
                    && $event->customerId === 'cus_456'
                    && $event->orderId === 'ord_dunning_1'
                    && $event->status === 'pending'
                    && $event->total->toCents() === 4900
                    && $event->subtotal->toCents() === 4050
                    && $event->total->currency === 'EUR'
                    && $event->paymentMethod === 'sepa_direct_debit'
                    && $event->taxSummary->items[0]->amount->toCents() === 850;
            });

        $this->processor->handle($payload, $signature);
    }

    public function test_it_processes_a_checkout_paid_webhook_end_to_end(): void
    {
        // Checkout events route straight from the payload envelope (no money/tax
        // resource to hydrate), like every other event — no API GET ever.
        $payload = $this->makePayload(
            id: 'webhook_event_cp',
            eventName: 'checkout.paid',
            entityType: 'checkout',
            entityId: 'checkout_123',
            object: [
                'customerId' => 'cus_456',
                'orderId' => 'ord_789',
                'status' => 'paid',
                'metadata' => ['cart_id' => 'cart_1'],
            ],
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository
            ->shouldReceive('record')
            ->once()
            ->withArgs(function (
                string $id,
                string $resource,
                string $eventName,
                string $entityType,
                string $entityId,
                bool $testmode,
                \DateTimeInterface $createdAt,
                array $object,
                ?string $vatlyCustomerId,
            ) {
                return $id === 'webhook_event_cp'
                    && $eventName === 'checkout.paid'
                    && $entityType === 'checkout'
                    && $entityId === 'checkout_123'
                    && $vatlyCustomerId === 'cus_456';
            });

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(function (object $event) {
                return $event instanceof CheckoutPaid
                    && $event->checkoutId === 'checkout_123'
                    && $event->customerId === 'cus_456'
                    && $event->orderId === 'ord_789'
                    && $event->status === 'paid'
                    && $event->metadata === ['cart_id' => 'cart_1'];
            });

        $this->processor->handle($payload, $signature);
    }

    public function test_it_throws_exception_for_invalid_signature(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
        );

        $this->repository->shouldNotReceive('record');
        $this->dispatcher->shouldNotReceive('dispatch');

        $this->expectException(InvalidWebhookSignatureException::class);

        $this->processor->handle($payload, 't='.time().',v1=deadbeef');
    }

    /**
     * @dataProvider blankSecrets
     */
    public function test_it_refuses_every_webhook_while_no_secret_is_configured(string $blankSecret): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
        );

        $processor = new WebhookProcessor($this->eventFactory, $this->repository, $this->dispatcher, $blankSecret);

        $this->repository->shouldNotReceive('record');
        $this->dispatcher->shouldNotReceive('dispatch');

        try {
            // Signed with the same blank key, so only the secret check can refuse it.
            $processor->handle($payload, $this->makeSignatureHeader($payload, $blankSecret));
            $this->fail('A webhook was processed without a configured secret.');
        } catch (InvalidWebhookSignatureException $exception) {
            $this->assertTrue($exception->isSecretNotConfigured());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankSecrets(): array
    {
        return ['empty' => [''], 'whitespace' => [" \n"]];
    }

    public function test_an_invalid_signature_is_not_reported_as_a_missing_secret(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
        );

        try {
            $this->processor->handle($payload, 't='.time().',v1=deadbeef');
            $this->fail('An invalid signature was accepted.');
        } catch (InvalidWebhookSignatureException $exception) {
            $this->assertFalse($exception->isSecretNotConfigured());
        }
    }

    /**
     * @dataProvider mismatchedModes
     */
    public function test_it_refuses_a_webhook_for_the_other_mode_than_the_api_key(bool $keyTestmode, bool $webhookTestmode, string $message): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: $this->fatSubscription(['id' => 'sub_123', 'customerId' => 'cus_456', 'subscriptionPlanId' => 'plan_789', 'name' => 'Premium Plan', 'quantity' => 1, 'mandate' => null]),
            testmode: $webhookTestmode,
        );

        $reaction = Mockery::mock(WebhookReactionInterface::class);
        $reaction->shouldNotReceive('supports');
        $reaction->shouldNotReceive('handle');

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            [$reaction],
            testmode: $keyTestmode,
        );

        $this->repository->shouldNotReceive('record');
        $this->dispatcher->shouldNotReceive('dispatch');

        try {
            $processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));
            $this->fail('A webhook for the other mode was processed.');
        } catch (WebhookModeMismatchException $exception) {
            $this->assertInstanceOf(InvalidWebhookSignatureException::class, $exception);
            $this->assertFalse($exception->isSecretNotConfigured());
            $this->assertSame($webhookTestmode, $exception->webhookTestmode);
            $this->assertSame($message, $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function mismatchedModes(): array
    {
        return [
            'test webhook, live key' => [false, true, 'This Vatly webhook is for test mode, but the configured API key is for live mode.'],
            'live webhook, test key' => [true, false, 'This Vatly webhook is for live mode, but the configured API key is for test mode.'],
        ];
    }

    public function test_it_processes_a_webhook_for_the_same_mode_as_the_api_key(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: $this->fatSubscription(['id' => 'sub_123', 'customerId' => 'cus_456', 'subscriptionPlanId' => 'plan_789', 'name' => 'Premium Plan', 'quantity' => 1, 'mandate' => null]),
            testmode: true,
        );

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            testmode: true,
        );

        $this->repository->shouldReceive('record')->once()
            ->withArgs(fn (string $id, string $resource, string $eventName, string $entityType, string $entityId, bool $testmode) => $testmode === true);
        $this->dispatcher->shouldReceive('dispatch')->once()
            ->withArgs(fn (object $event) => $event instanceof SubscriptionStarted);

        $processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));
    }

    public function test_it_throws_exception_for_missing_signature(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'subscription.started',
            entityType: 'subscription',
            entityId: 'sub_123',
        );

        $this->repository->shouldNotReceive('record');
        $this->dispatcher->shouldNotReceive('dispatch');

        $this->expectException(InvalidWebhookSignatureException::class);

        $this->processor->handle($payload, '');
    }

    public function test_it_throws_exception_for_malformed_payload(): void
    {
        $this->repository->shouldNotReceive('record');
        $this->dispatcher->shouldNotReceive('dispatch');

        $payload = json_encode(['eventName' => 'subscription.started']); // missing required fields
        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->expectException(InvalidWebhookSignatureException::class);

        $this->processor->handle($payload, $signature);
    }

    public function test_a_refund_webhook_stores_its_lines_and_ignores_fields_and_values_it_does_not_know(): void
    {
        $line = fn (string $id, array $extra) => $extra + [
            'id' => $id,
            'resource' => 'refundline',
            'description' => 'Refund',
            'quantity' => 1,
            'basePrice' => ['currency' => 'EUR', 'value' => '8.26'],
            'total' => ['currency' => 'EUR', 'value' => '10.00'],
            'subtotal' => ['currency' => 'EUR', 'value' => '8.26'],
            'taxes' => [],
        ];

        $object = $this->fatRefund('refund_lines_1', 'a_status_from_the_future', [
            $line('refund_item_1', [
                'originalOrderLineId' => 'order_item_course',
                'productType' => 'one_off_product',
                'productId' => 'one_off_product_course',
            ]),
            $line('refund_item_2', [
                'originalOrderLineId' => 'order_item_new_kind',
                'productType' => 'a_product_type_from_the_future',
                'productId' => 'future_product_1',
                'aLineFieldFromTheFuture' => ['nested' => true],
            ]),
        ]);
        $object['aRefundFieldFromTheFuture'] = 'ignored';

        $payload = $this->makePayload(
            id: 'webhook_event_refund_lines',
            eventName: 'refund.completed',
            entityType: 'refund',
            entityId: 'refund_lines_1',
            object: $object,
        );

        $refunds = Mockery::mock(RefundRepositoryInterface::class);
        $refunds->shouldReceive('findByVatlyId')->with('refund_lines_1')->once()->andReturnNull();
        $refunds->shouldReceive('store')->once()->with(Mockery::on(function (StoreRefundData $data) {
            $lines = $data->lines === null ? [] : iterator_to_array($data->lines);

            return $data->status === 'a_status_from_the_future'
                && count($lines) === 2
                && $lines[0]->originalOrderLineId === 'order_item_course'
                && $lines[0]->productType === 'one_off_product'
                && $lines[0]->productId === 'one_off_product_course'
                && $lines[1]->originalOrderLineId === 'order_item_new_kind'
                && $lines[1]->productType === 'a_product_type_from_the_future'
                && $lines[1]->productId === 'future_product_1'
                && $lines[1]->subtotal->toCents() === 826;
        }))->andReturnNull();

        $this->processRefundWebhook($payload, $refunds);
    }

    public function test_a_refund_webhook_without_lines_updates_the_refund_with_null_lines(): void
    {
        $object = $this->fatRefund('refund_old_1', 'refunded', []);
        unset($object['lines']);

        $payload = $this->makePayload(
            id: 'webhook_event_refund_old',
            eventName: 'refund.failed',
            entityType: 'refund',
            entityId: 'refund_old_1',
            object: $object,
        );

        $existing = Mockery::mock(RefundInterface::class);
        $refunds = Mockery::mock(RefundRepositoryInterface::class);
        $refunds->shouldReceive('findByVatlyId')->with('refund_old_1')->once()->andReturn($existing);
        $refunds->shouldReceive('update')->once()->with($existing, Mockery::on(
            fn (UpdateRefundData $data) => $data->status === 'refunded' && $data->lines === null,
        ))->andReturn($existing);

        $this->processRefundWebhook($payload, $refunds);
    }

    /**
     * Amounts reach the persistence DTOs in the currency's minor unit: cents
     * for EUR, whole yen for JPY (0 decimals), fils for BHD (3 decimals).
     *
     * @dataProvider minorUnitCurrencies
     */
    public function test_money_webhooks_store_amounts_in_the_currency_minor_unit(
        string $currency,
        string $total,
        string $subtotal,
        string $tax,
        int $totalMinor,
        int $subtotalMinor,
        int $taxMinor,
    ): void {
        $money = fn (string $value) => ['currency' => $currency, 'value' => $value];
        $taxSummary = [[
            'taxRate' => ['name' => 'VAT', 'percentage' => 10.0, 'taxablePercentage' => 100.0],
            'amount' => $money($tax),
        ]];
        $order = fn (string $status) => $this->fatOrder([
            'id' => 'ord_1',
            'customerId' => 'cus_456',
            'status' => $status,
            'total' => $money($total),
            'subtotal' => $money($subtotal),
            'taxRates' => [['name' => 'VAT', 'percentage' => 10.0, 'taxablePercentage' => 100.0, 'amount' => $tax]],
        ]);
        $refund = ['total' => $money($total), 'subtotal' => $money($subtotal), 'taxSummary' => $taxSummary]
            + $this->fatRefund('refund_1', 'completed', []);
        $chargeback = [
            'id' => 'chargeback_1',
            'resource' => 'chargeback',
            'customerId' => 'cus_456',
            'createdAt' => '2024-01-15T10:00:00+00:00',
            'testmode' => false,
            'status' => 'received',
            'amount' => $money($total),
            'settlementAmount' => $money($total),
            'total' => $money($total),
            'subtotal' => $money($subtotal),
            'taxSummary' => $taxSummary,
            'reason' => 'fraudulent',
            'originalOrderId' => 'ord_1',
        ];

        $stored = [];
        $capture = function (string $kind) use (&$stored) {
            return function (object $data) use (&$stored, $kind) {
                $stored[$kind] = $data;

                return null;
            };
        };

        $orders = Mockery::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findByVatlyId')->andReturnNull();
        $orders->shouldReceive('store')->twice()->andReturnUsing(function (StoreOrderData $data) use (&$stored) {
            $stored['order.'.$data->status] = $data;

            return Mockery::mock(OrderInterface::class);
        });
        $refunds = Mockery::mock(RefundRepositoryInterface::class);
        $refunds->shouldReceive('findByVatlyId')->andReturnNull();
        $refunds->shouldReceive('store')->once()->andReturnUsing($capture('refund'));
        $chargebacks = Mockery::mock(ChargebackRepositoryInterface::class);
        $chargebacks->shouldReceive('findByVatlyId')->andReturnNull();
        $chargebacks->shouldReceive('store')->once()->andReturnUsing($capture('chargeback'));
        $bindings = Mockery::mock(CustomerBindingRepository::class);
        $bindings->shouldReceive('hostCustomerIdFor')->andReturnNull();
        $bindings->shouldReceive('record');

        $this->repository->shouldReceive('record');
        $this->dispatcher->shouldReceive('dispatch');

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            reactions: [
                new StoreOrderOnPaid($orders, $bindings, $this->dispatcher),
                new StoreOrderOnPaymentFailed($orders, $bindings),
                new SyncRefundOnStatusChange($refunds, $bindings),
                new SyncChargebackOnStatusChange($chargebacks, $bindings),
            ],
        );

        foreach ([
            ['order.paid', 'order', 'ord_1', $order('paid')],
            ['order.payment_failed', 'order', 'ord_1', $order('pending')],
            ['refund.completed', 'refund', 'refund_1', $refund],
            ['order.chargeback_received', 'chargeback', 'ord_1', $chargeback],
        ] as $i => [$eventName, $entityType, $entityId, $object]) {
            $payload = $this->makePayload("webhook_event_{$i}", $eventName, $entityType, $entityId, $object);
            $processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));
        }

        self::assertSame(['order.paid', 'order.pending', 'refund', 'chargeback'], array_keys($stored));
        foreach ($stored as $kind => $data) {
            self::assertSame($totalMinor, $data->total, "{$kind} total");
            self::assertSame($subtotalMinor, $data->subtotal, "{$kind} subtotal");
            self::assertSame($currency, $data->currency, "{$kind} currency");
            self::assertSame($taxMinor, $data->taxSummary->items[0]->amount->toMinorUnits(), "{$kind} tax");
        }
    }

    /**
     * @return array<string, array{string, string, string, string, int, int, int}>
     */
    public static function minorUnitCurrencies(): array
    {
        return [
            'EUR, unchanged: cents' => ['EUR', '99.00', '81.82', '17.18', 9900, 8182, 1718],
            'JPY: whole yen, not yen x 100' => ['JPY', '1234', '1122', '112', 1234, 1122, 112],
            'BHD: fils, no truncated third decimal' => ['BHD', '12.345', '11.223', '1.122', 12345, 11223, 1122],
        ];
    }

    private function processRefundWebhook(string $payload, RefundRepositoryInterface $refunds): void
    {
        $bindings = Mockery::mock(CustomerBindingRepository::class);
        $bindings->shouldReceive('hostCustomerIdFor')->andReturnNull();
        $bindings->shouldReceive('record');

        $this->repository->shouldReceive('record')->once();
        $this->dispatcher->shouldReceive('dispatch')->once();

        $processor = new WebhookProcessor(
            $this->eventFactory,
            $this->repository,
            $this->dispatcher,
            $this->secret,
            reactions: [new SyncRefundOnStatusChange($refunds, $bindings)],
        );

        $processor->handle($payload, $this->makeSignatureHeader($payload, $this->secret));
    }

    public function test_it_dispatches_unsupported_webhook_received_for_unknown_events(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_abc',
            eventName: 'unknown.event',
            entityType: 'unknown',
            entityId: 'res_123',
            object: [],
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository->shouldReceive('record')->once();

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(function (object $event) {
                return $event instanceof UnsupportedWebhookReceived
                    && $event->eventName === 'unknown.event';
            });

        $this->processor->handle($payload, $signature);
    }

    public function test_it_dispatches_subscription_canceled_for_nonpayment_typed(): void
    {
        $payload = $this->makePayload(
            id: 'webhook_event_np',
            eventName: 'subscription.canceled_for_nonpayment',
            entityType: 'subscription',
            entityId: 'sub_123',
            object: ['customerId' => 'cus_456', 'cancellationReason' => 'payment_failure'],
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository->shouldReceive('record')->once();

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(function (object $event) {
                return $event instanceof SubscriptionCanceledForNonpayment
                    && $event->subscriptionId === 'sub_123'
                    && $event->customerId === 'cus_456'
                    && $event->cancellationReason === 'payment_failure';
            });

        $this->processor->handle($payload, $signature);
    }

    /**
     * The ten product events resolve to their typed api-php DTOs (api-php
     * ≥ 0.1.0-alpha.25 hydrates the OneOffProduct / SubscriptionPlan resource
     * straight from the signed webhook payload). The processor records and
     * dispatches them like any other typed event — no Unsupported fallback.
     *
     * @dataProvider productEventProvider
     */
    public function test_it_dispatches_typed_product_events(
        string $eventName,
        string $entityType,
        string $expectedClass,
        string $idProperty,
        string $id,
    ): void {
        $payload = $this->makePayload(
            id: 'webhook_event_prod',
            eventName: $eventName,
            entityType: $entityType,
            entityId: $id,
            // The signed object is the full resource (GET-body shape); the
            // factory hydrates it, so it needs at least id + testmode.
            object: ['id' => $id, 'testmode' => false],
        );

        $signature = $this->makeSignatureHeader($payload, $this->secret);

        $this->repository
            ->shouldReceive('record')
            ->once()
            ->withArgs(fn (string $rid, string $resource, string $recordedEventName) => $recordedEventName === $eventName);

        $this->dispatcher
            ->shouldReceive('dispatch')
            ->once()
            ->withArgs(fn (object $event) => $event instanceof $expectedClass && $event->{$idProperty} === $id);

        $this->processor->handle($payload, $signature);
    }

    /**
     * @return array<string, array{string, string, class-string, string, string}>
     */
    public static function productEventProvider(): array
    {
        return [
            'one_off_product.update_submitted' => ['one_off_product.update_submitted', 'one_off_product', OneOffProductUpdateSubmitted::class, 'oneOffProductId', 'one_off_product_1'],
            'one_off_product.update_approved' => ['one_off_product.update_approved', 'one_off_product', OneOffProductUpdateApproved::class, 'oneOffProductId', 'one_off_product_1'],
            'one_off_product.update_rejected' => ['one_off_product.update_rejected', 'one_off_product', OneOffProductUpdateRejected::class, 'oneOffProductId', 'one_off_product_1'],
            'one_off_product.archived' => ['one_off_product.archived', 'one_off_product', OneOffProductArchived::class, 'oneOffProductId', 'one_off_product_1'],
            'one_off_product.unarchived' => ['one_off_product.unarchived', 'one_off_product', OneOffProductUnarchived::class, 'oneOffProductId', 'one_off_product_1'],
            'subscription_plan.update_submitted' => ['subscription_plan.update_submitted', 'subscription_plan', SubscriptionPlanUpdateSubmitted::class, 'subscriptionPlanId', 'subscription_plan_1'],
            'subscription_plan.update_approved' => ['subscription_plan.update_approved', 'subscription_plan', SubscriptionPlanUpdateApproved::class, 'subscriptionPlanId', 'subscription_plan_1'],
            'subscription_plan.update_rejected' => ['subscription_plan.update_rejected', 'subscription_plan', SubscriptionPlanUpdateRejected::class, 'subscriptionPlanId', 'subscription_plan_1'],
            'subscription_plan.archived' => ['subscription_plan.archived', 'subscription_plan', SubscriptionPlanArchived::class, 'subscriptionPlanId', 'subscription_plan_1'],
            'subscription_plan.unarchived' => ['subscription_plan.unarchived', 'subscription_plan', SubscriptionPlanUnarchived::class, 'subscriptionPlanId', 'subscription_plan_1'],
        ];
    }

    /**
     * @param array<string, mixed> $object
     */
    private function makePayload(
        string $id,
        string $eventName,
        string $entityType,
        string $entityId,
        array $object = [],
        string $resource = 'webhook_event',
        bool $testmode = false,
        string $createdAt = '2024-01-15T10:00:00Z',
    ): string {
        return (string) json_encode([
            'id' => $id,
            'resource' => $resource,
            'eventName' => $eventName,
            'entityType' => $entityType,
            'entityId' => $entityId,
            'testmode' => $testmode,
            'createdAt' => $createdAt,
            'object' => (object) $object,
        ]);
    }

    private function makeSignatureHeader(string $payload, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return "t={$timestamp},v1={$signature}";
    }

    /**
     * The fat (signed) `subscription` webhook `object`.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function fatSubscription(array $data): array
    {
        return [
            'id' => $data['id'],
            'resource' => 'subscription',
            'customerId' => $data['customerId'],
            'subscriptionPlanId' => $data['subscriptionPlanId'],
            'testmode' => false,
            'name' => $data['name'],
            'description' => 'A subscription',
            'quantity' => $data['quantity'],
            'interval' => '1 month',
            'intervalCount' => 1,
            'status' => 'active',
            'startedAt' => '2024-01-15T10:00:00+00:00',
            'endedAt' => null,
            'canceledAt' => null,
            'renewedAt' => null,
            'renewedUntil' => null,
            'nextRenewalAt' => null,
            'mandate' => $data['mandate'],
        ];
    }

    /**
     * The fat (signed) `order` webhook `object`.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function fatOrder(array $data): array
    {
        $currency = $data['total']['currency'];

        return [
            'id' => $data['id'],
            'resource' => 'order',
            'customerId' => $data['customerId'],
            'createdAt' => '2024-01-15T10:00:00+00:00',
            'testmode' => false,
            'status' => $data['status'],
            'total' => $data['total'],
            'subtotal' => $data['subtotal'],
            'reversedSubtotal' => ['currency' => $currency, 'value' => '0.00'],
            'refundableSubtotal' => $data['subtotal'],
            'invoiceNumber' => $data['invoiceNumber'] ?? null,
            'paymentMethod' => $data['paymentMethod'] ?? null,
            'taxSummary' => array_map(
                fn (array $rate) => [
                    'taxRate' => [
                        'name' => $rate['name'],
                        'percentage' => $rate['percentage'],
                        'taxablePercentage' => $rate['taxablePercentage'],
                    ],
                    'amount' => ['currency' => $currency, 'value' => $rate['amount']],
                ],
                $data['taxRates'],
            ),
            'metadata' => null,
            'lines' => [],
        ];
    }

    /**
     * The fat (signed) `refund` webhook `object`.
     *
     * @param array<int, array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private function fatRefund(string $id, string $status, array $lines): array
    {
        return [
            'id' => $id,
            'resource' => 'refund',
            'createdAt' => '2024-01-15T10:00:00+00:00',
            'testmode' => false,
            'status' => $status,
            'customerId' => 'cus_456',
            'originalOrderId' => 'ord_original_1',
            'total' => ['currency' => 'EUR', 'value' => '20.00'],
            'subtotal' => ['currency' => 'EUR', 'value' => '16.52'],
            'taxSummary' => [],
            'lines' => $lines,
        ];
    }
}
