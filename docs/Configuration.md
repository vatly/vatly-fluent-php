# Configuration

Install Fluent on your server with PHP 8.1 or newer and Composer. Keep API keys out of browser code and source control.

```sh
composer config minimum-stability alpha
composer config prefer-stable true
composer require vatly/vatly-fluent-php
```

> **Alpha — under active development. Every alpha release may include breaking changes. Lock the version you install and review the release notes before upgrading.**

Fluent is alpha, and Composer's default stable-only policy rejects it. The two `config` commands allow alpha releases while `prefer-stable` keeps your other dependencies on stable releases, including the underlying `vatly/vatly-api-php` SDK, which is stable. Composer installs the latest Fluent alpha and records it in `composer.lock`.

## Set keys and return URLs

Load `vendor/autoload.php` at your application's entry point. Set `VATLY_API_KEY` and `VATLY_WEBHOOK_SECRET` in your server environment. Get a test key from the [dashboard](https://my.vatly.com).

```php
use Vatly\Fluent\Configuration\ArrayConfiguration;
use Vatly\Fluent\Vatly;
use Vatly\Fluent\Wiring;

$config = new ArrayConfiguration([
    'api_key' => (string) getenv('VATLY_API_KEY'),
    'webhook_secret' => getenv('VATLY_WEBHOOK_SECRET') ?: null,
    'redirect_url_success' => 'https://app.example.com/billing/return',
    'redirect_url_canceled' => 'https://app.example.com/billing/canceled',
]);
$vatly = new Vatly(new Wiring(config: $config));
```

`test_` keys use test mode; `live_` keys can charge real money. Keep products, customers, and local records separated by mode. Missing environment variables are configuration errors: validate them at application startup. `getenv()` returns `false` for an unset variable, so the example maps it to `null`. Webhooks are refused until a secret is configured.

The default API URL is `https://api.vatly.com`. `ArrayConfiguration` also accepts `api_url`. The client always uses API `v1`; `api_version` is accepted but has no effect. Implement `ConfigurationInterface` instead if your framework already owns configuration.

Every request's `User-Agent` names each package involved, with its version: the API client's tokens, then `vatly/vatly-fluent-php/<version>`. A package or plugin built on Fluent adds its own token after it, with its Composer package name and version:

```php
$vatly->getApiClient()->addVersionString('acme/vatly-shop-plugin/<version>');
// User-Agent: vatly/vatly-api-php/<version> PHP/<version> curl/<version> vatly/vatly-fluent-php/<version> acme/vatly-shop-plugin/<version>
```

## Add storage only when you need it

The instance above can create checkouts, operate on products, and open customer portal sessions. `Vatly::apiOnly($apiKey)` is the shortcut when you do not need redirect defaults.

`customers()` needs customer bindings. `subscription($localSubscription)` needs a subscription repository. `webhookProcessor()` needs subscription, order, binding, and webhook-call repositories plus an event dispatcher. Missing dependencies raise `IncompleteWiringException`; see [Core concepts](CoreConcepts.md) for the wiring example.

Subscription checkout and billing-update flows use configured redirect defaults. One-off `CheckoutBuilder::create()` takes both redirect URLs explicitly.

## Handle a failed API call

This function accepts the configured `$vatly`, an authorized customer ID, and a plan ID. Return a retry message to the customer when it returns `null`:

```php
use Vatly\Fluent\CustomerProfile;
use Vatly\Fluent\Exceptions\VatlyException;
use Vatly\Fluent\Vatly;

function tryCheckout(Vatly $vatly, string $customerId, string $planId): ?string
{
    try {
        $checkout = $vatly->subscriptionBuilder(new CustomerProfile(vatlyId: $customerId))
            ->toPlan($planId)->create();
        return $checkout->links->checkoutUrl->href;
    } catch (VatlyException $error) {
        error_log('Vatly checkout failed: ' . $error->getCode());
        return null;
    }
}
```

Fluent wraps SDK failures in `ApiCallFailedException`, which implements `VatlyException` and preserves the error code. `apiException()` gives you the original SDK exception. Calls made directly through `getApiClient()` use the SDK's own exception types instead.

See [Checkouts](Checkouts.md) next. For field details, see the [API reference](https://docs.vatly.com/api-reference).
