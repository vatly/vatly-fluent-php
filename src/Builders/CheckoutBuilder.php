<?php

declare(strict_types=1);

namespace Vatly\Fluent\Builders;

use Vatly\API\Resources\Checkout;
use Vatly\API\Types\Money;
use Vatly\Fluent\Actions\CreateCheckout;
use Vatly\Fluent\Builders\Concerns\ManagesTestmode;
use Vatly\Fluent\CustomerProfile;
use Vatly\Fluent\Exceptions\IncompleteInformationException;

class CheckoutBuilder
{
    use ManagesTestmode;

    protected string $redirectUrlSuccess = '';

    protected string $redirectUrlCanceled = '';

    /** @var array<string, mixed>|null */
    protected ?array $metadata = null;

    protected ?string $locale = null;

    /** @var array<string, string|null>|null */
    protected ?array $billingAddress = null;

    /** @var array<int, array<string, mixed>> */
    protected array $items = [];

    /** @var array<int, array<string, mixed>> */
    protected array $discounts = [];

    public function __construct(
        /** @readonly */
        protected CustomerProfile $customer,
        /** @readonly */
        protected CreateCheckout $createCheckout,
    ) {
        //
    }

    /**
     * Build the checkout payload.
     *
     * Holds only fields the checkout API defines. Test mode is not one of them:
     * Vatly takes it from the API key, so {@see self::withTestmode()} does not
     * change the request. Empty `metadata` is omitted, and integer or float
     * metadata values are sent as strings, since the API takes an object of
     * string values.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function payload(array $overrides = [], bool $filtered = true): array
    {
        $payload = array_merge([
            'products' => $this->items,
            'customerId' => $this->customer->vatlyId,
            'redirectUrlSuccess' => $this->redirectUrlSuccess,
            'redirectUrlCanceled' => $this->redirectUrlCanceled,
            'metadata' => $this->metadata,
            'locale' => $this->locale,
            'billingAddress' => $this->billingAddress,
            'discounts' => $this->discounts === [] ? null : $this->discounts,
        ], $overrides);

        if (($payload['metadata'] ?? null) === []) {
            // PHP encodes an empty array as a JSON list, which the API rejects.
            $payload['metadata'] = null;
        } elseif (is_array($payload['metadata'] ?? null)) {
            $payload['metadata'] = array_map(
                fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value,
                $payload['metadata'],
            );
        }

        return $filtered ? array_filter($payload, fn ($value) => $value !== null) : $payload;
    }

    /**
     * Create the checkout session.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $payloadOverrides
     */
    public function create(
        array $items,
        string $redirectUrlSuccess,
        string $redirectUrlCanceled,
        array $payloadOverrides = [],
    ): Checkout {
        $this
            ->withTestmode($this->testmode)
            ->withItems($items)
            ->withRedirectUrlSuccess($redirectUrlSuccess)
            ->withRedirectUrlCanceled($redirectUrlCanceled);

        $payload = $this->payload(overrides: $payloadOverrides);

        if (empty($payload['products'])) {
            throw IncompleteInformationException::noCheckoutItems();
        }

        return $this->createCheckout->execute($payload);
    }

    public function withRedirectUrlSuccess(string $url): static
    {
        $this->redirectUrlSuccess = $url;

        return $this;
    }

    public function withRedirectUrlCanceled(string $url): static
    {
        $this->redirectUrlCanceled = $url;

        return $this;
    }

    /**
     * Attach metadata to the checkout; Vatly copies it onto the order and
     * subscription it creates.
     *
     * The API takes an object of string values: at most 50 keys, keys up to 40
     * characters, values up to 500 characters. Integer and float values are sent
     * as strings; an empty array sends no metadata.
     *
     * @param array<string, mixed> $metadata
     */
    public function withMetadata(array $metadata): static
    {
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Set the language the hosted checkout is presented in.
     *
     * Set this when you already know the customer's language — it is a better
     * signal than their browser's. Accepts a bare language code (`de`), a BCP 47
     * tag (`de-AT`), or a POSIX / ISO 15897 locale (`de_DE`); all three fold to
     * the same language. Supported languages: `en`, `de`, `fr`, `nl`, `es`, `it`,
     * `pt`, `pl`. Pass `null` (the default) to let the checkout detect the
     * language from the shopper's browser.
     */
    public function withLocale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    /**
     * Prefill the billing address fields on the hosted checkout.
     *
     * The customer can still edit every field. A supplied `country` takes
     * precedence over the shopper's IP address for determining their country,
     * and a `taxId` is only registered once the customer submits the checkout.
     * Pass `null` (the default) to leave the fields empty.
     *
     * @param array{fullName?: ?string, companyName?: ?string, streetAndNumber?: ?string, streetAdditional?: ?string, postalCode?: ?string, city?: ?string, region?: ?string, country?: ?string, taxId?: ?string}|null $billingAddress
     */
    public function withBillingAddress(?array $billingAddress): static
    {
        $this->billingAddress = $billingAddress;

        return $this;
    }

    /**
     * Take a percentage off the checkout.
     *
     * Vatly spreads the discount over the products in proportion to their
     * prices and takes it off each product's first payment; renewals are
     * charged the full price. For a subscription on trial, that is its first
     * payment after the trial. The percentage must be above 0 and below 100,
     * with at most three decimals. The `description` (up to 255 characters) is
     * shown on the checkout, the receipt and the invoice.
     *
     * Each call adds a discount. The API takes one discount per checkout for
     * now and answers a second with a `422`.
     */
    public function withPercentageDiscount(int|float|string $percentage, ?string $description = null): static
    {
        return $this->addDiscount(['percentage' => $percentage], $description);
    }

    /**
     * Take a fixed amount off the checkout.
     *
     * The amount is in EUR (a string such as `'10.00'`, or a {@see Money}) and on
     * the same basis as the products' prices: excluding taxes on tax-exclusive
     * products, including them on tax-inclusive ones. It must be below the
     * subtotal of the products it discounts, counting a subscription on trial at
     * its first payment. Vatly splits it over the products' first payments in
     * proportion to their prices; renewals are charged the full price. A
     * customer paying in another currency gets it converted at checkout.
     *
     * Each call adds a discount. The API takes one discount per checkout for
     * now and answers a second with a `422`.
     */
    public function withAmountDiscount(Money|string $amount, ?string $description = null): static
    {
        $amount = is_string($amount) ? new Money('EUR', $amount) : $amount;

        return $this->addDiscount(
            ['amount' => ['value' => $amount->value, 'currency' => $amount->currency]],
            $description,
        );
    }

    /**
     * @param array<string, mixed> $discount
     */
    private function addDiscount(array $discount, ?string $description): static
    {
        if ($description !== null) {
            $discount = ['description' => $description] + $discount;
        }

        $this->discounts[] = $discount;

        return $this;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function withItems(array $items): static
    {
        foreach ($items as $item) {
            $this->items[] = $item;
        }

        return $this;
    }
}
