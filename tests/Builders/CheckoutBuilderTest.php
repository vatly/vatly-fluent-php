<?php

declare(strict_types=1);

namespace Vatly\Fluent\Tests\Builders;

use Vatly\API\Resources\Checkout;
use Vatly\API\Types\Money;
use Vatly\Fluent\Actions\CreateCheckout;
use Vatly\Fluent\Builders\CheckoutBuilder;
use Vatly\Fluent\CustomerProfile;
use Vatly\Fluent\Exceptions\IncompleteInformationException;
use Vatly\Fluent\Tests\TestCase;

class CheckoutBuilderTest extends TestCase
{
    private CustomerProfile $customer;
    private CreateCheckout $createCheckout;
    private CheckoutBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = new CustomerProfile(vatlyId: 'vat_owner_123', email: 'test@example.com', name: 'Test User');
        $this->createCheckout = $this->createMockCreateCheckout();
        $this->builder = new CheckoutBuilder($this->customer, $this->createCheckout);
    }

    public function test_it_builds_payload_with_customer_vatly_id(): void
    {
        $payload = $this->builder->payload();

        $this->assertSame('vat_owner_123', $payload['customerId']);
    }

    public function test_it_includes_items_in_payload(): void
    {
        $this->builder->withItems([
            ['id' => 'item_1', 'quantity' => 2],
            ['id' => 'item_2', 'quantity' => 1],
        ]);

        $payload = $this->builder->payload();

        $this->assertCount(2, $payload['products']);
        $this->assertSame('item_1', $payload['products'][0]['id']);
        $this->assertSame('item_2', $payload['products'][1]['id']);
    }

    public function test_it_includes_redirect_urls_in_payload(): void
    {
        $this->builder
            ->withRedirectUrlSuccess('https://example.com/success')
            ->withRedirectUrlCanceled('https://example.com/canceled');

        $payload = $this->builder->payload();

        $this->assertSame('https://example.com/success', $payload['redirectUrlSuccess']);
        $this->assertSame('https://example.com/canceled', $payload['redirectUrlCanceled']);
    }

    public function test_it_includes_metadata_in_payload(): void
    {
        $this->builder->withMetadata(['order_id' => '12345']);

        $payload = $this->builder->payload();

        $this->assertSame(['order_id' => '12345'], $payload['metadata']);
    }

    public function test_it_includes_locale_in_payload(): void
    {
        $this->builder->withLocale('de');

        $payload = $this->builder->payload();

        $this->assertSame('de', $payload['locale']);
    }

    public function test_it_omits_locale_from_payload_by_default(): void
    {
        $payload = $this->builder->payload();

        $this->assertArrayNotHasKey('locale', $payload);
    }

    public function test_it_includes_billing_address_in_payload(): void
    {
        $address = ['fullName' => 'Jane Doe', 'country' => 'NL', 'taxId' => 'NL123456789B01'];

        $result = $this->builder->withBillingAddress($address);

        $this->assertSame($this->builder, $result);
        $this->assertSame($address, $this->builder->payload()['billingAddress']);
    }

    public function test_it_omits_billing_address_from_payload_by_default(): void
    {
        $this->assertArrayNotHasKey('billingAddress', $this->builder->payload());
    }

    public function test_billing_address_override_wins_over_builder_value(): void
    {
        $this->builder->withBillingAddress(['country' => 'NL']);

        $payload = $this->builder->payload(['billingAddress' => ['country' => 'DE']]);

        $this->assertSame(['country' => 'DE'], $payload['billingAddress']);
    }

    public function test_with_locale_returns_builder_instance(): void
    {
        $result = $this->builder->withLocale('nl');

        $this->assertSame($this->builder, $result);
    }

    public function test_it_never_sends_testmode_because_vatly_takes_it_from_the_api_key(): void
    {
        $this->assertArrayNotHasKey('testmode', $this->builder->inTestmode()->payload());
        $this->assertArrayNotHasKey('testmode', $this->builder->inLiveMode()->payload(filtered: false));
    }

    public function test_it_sends_numeric_metadata_values_as_strings(): void
    {
        $this->builder->withMetadata(['level_id' => 7, 'ratio' => 1.5, 'order_code' => 'A1']);

        $this->assertSame(
            ['level_id' => '7', 'ratio' => '1.5', 'order_code' => 'A1'],
            $this->builder->payload()['metadata'],
        );
        $this->assertSame(
            ['wp_user_id' => '42'],
            $this->builder->payload(['metadata' => ['wp_user_id' => 42]])['metadata'],
        );
    }

    public function test_it_omits_empty_metadata_instead_of_sending_a_json_list(): void
    {
        $this->builder->withMetadata([]);

        $this->assertArrayNotHasKey('metadata', $this->builder->payload());
        $this->assertArrayNotHasKey('metadata', $this->builder->payload(['metadata' => []]));
        $this->assertNull($this->builder->payload(filtered: false)['metadata']);
    }

    public function test_it_filters_null_values_by_default(): void
    {
        $payload = $this->builder->payload();

        $this->assertArrayNotHasKey('metadata', $payload);
    }

    public function test_it_can_include_null_values_when_filtered_is_false(): void
    {
        $payload = $this->builder->payload(filtered: false);

        $this->assertArrayHasKey('metadata', $payload);
        $this->assertNull($payload['metadata']);
    }

    public function test_it_merges_overrides(): void
    {
        $payload = $this->builder->payload(['extra' => 'value']);

        $this->assertSame('value', $payload['extra']);
    }

    public function test_with_redirect_url_success_returns_builder_instance(): void
    {
        $result = $this->builder->withRedirectUrlSuccess('https://example.com/success');

        $this->assertSame($this->builder, $result);
    }

    public function test_with_redirect_url_canceled_returns_builder_instance(): void
    {
        $result = $this->builder->withRedirectUrlCanceled('https://example.com/canceled');

        $this->assertSame($this->builder, $result);
    }

    public function test_with_metadata_returns_builder_instance(): void
    {
        $result = $this->builder->withMetadata(['key' => 'value']);

        $this->assertSame($this->builder, $result);
    }

    public function test_with_items_returns_builder_instance(): void
    {
        $result = $this->builder->withItems([['id' => 'item_1', 'quantity' => 1]]);

        $this->assertSame($this->builder, $result);
    }

    public function test_with_testmode_returns_builder_instance(): void
    {
        $result = $this->builder->withTestmode(true);

        $this->assertSame($this->builder, $result);
    }

    public function test_it_throws_exception_when_no_items_provided(): void
    {
        $this->expectException(IncompleteInformationException::class);
        $this->expectExceptionMessage('No checkout items provided');

        $this->builder->create(
            items: [],
            redirectUrlSuccess: 'https://example.com/success',
            redirectUrlCanceled: 'https://example.com/canceled',
        );
    }

    public function test_it_omits_discounts_from_payload_by_default(): void
    {
        $this->assertArrayNotHasKey('discounts', $this->builder->payload());
    }

    public function test_it_adds_a_percentage_discount_with_its_description(): void
    {
        $this->builder->withPercentageDiscount('12.5', 'Black Friday');

        $this->assertSame(
            [['description' => 'Black Friday', 'percentage' => '12.5']],
            $this->builder->payload()['discounts'],
        );
    }

    public function test_it_sends_a_string_amount_discount_in_eur_without_a_description(): void
    {
        $this->builder->withAmountDiscount('10.00');

        $this->assertSame(
            [['amount' => ['value' => '10.00', 'currency' => 'EUR']]],
            $this->builder->payload()['discounts'],
        );
    }

    public function test_it_sends_a_money_amount_discount_as_given(): void
    {
        $this->builder->withAmountDiscount(new Money('EUR', '7.50'), 'Welcome');

        $this->assertSame(
            [['description' => 'Welcome', 'amount' => ['value' => '7.50', 'currency' => 'EUR']]],
            $this->builder->payload()['discounts'],
        );
    }

    public function test_each_discount_call_appends_in_order(): void
    {
        // The API takes the list in order and rejects a second entry for now;
        // the builder does not drop or replace earlier calls.
        $this->builder->withPercentageDiscount(10)->withAmountDiscount('5.00');

        $this->assertSame(
            [['percentage' => 10], ['amount' => ['value' => '5.00', 'currency' => 'EUR']]],
            $this->builder->payload()['discounts'],
        );
    }

    public function test_payload_overrides_replace_the_builder_discounts(): void
    {
        $this->builder->withPercentageDiscount(10);

        $payload = $this->builder->payload(['discounts' => [['percentage' => 20]]]);

        $this->assertSame([['percentage' => 20]], $payload['discounts']);
    }

    private function createMockCreateCheckout(): CreateCheckout
    {
        return new class extends CreateCheckout {
            public function __construct() {}

            public function execute(array $payload, array $filters = []): Checkout
            {
                $checkout = new Checkout();
                $checkout->id = 'chk_test_123';
                $checkout->status = 'created';
                $checkout->testmode = false;
                $checkout->redirectUrlSuccess = 'https://example.com/success';
                $checkout->redirectUrlCanceled = 'https://example.com/canceled';

                return $checkout;
            }
        };
    }
}
