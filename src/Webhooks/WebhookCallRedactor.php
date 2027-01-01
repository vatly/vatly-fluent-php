<?php

declare(strict_types=1);

namespace Vatly\Fluent\Webhooks;

/**
 * Redacts the personal data in a webhook's `object` before it is recorded in
 * the webhook-call log: the customer's name, email, address, tax ID and
 * payment method details. A customer object (`resource` is `customer`, as on
 * `customer.newsletter_consent_given`) also has its own top-level `email` and
 * `name` redacted; a top-level `name` on any other resource, such as a plan or
 * product, is kept. Keys and nesting stay as they are; only string
 * values inside the personal fields become {@see self::REDACTED}. The event
 * passed to reactions and listeners is built from the unredacted object.
 */
final class WebhookCallRedactor
{
    public const REDACTED = '[redacted]';

    /** Top-level fields of Vatly's event objects that hold personal data. */
    public const PERSONAL_FIELDS = ['customerDetails', 'billingAddress', 'shippingAddress', 'mandate'];

    /** Top-level fields that hold personal data only on a customer object. */
    public const CUSTOMER_PERSONAL_FIELDS = ['email', 'name'];

    /**
     * @param array<string, mixed> $object
     *
     * @return array<string, mixed>
     */
    public static function redact(array $object): array
    {
        $fields = ($object['resource'] ?? null) === 'customer'
            ? [...self::PERSONAL_FIELDS, ...self::CUSTOMER_PERSONAL_FIELDS]
            : self::PERSONAL_FIELDS;

        foreach ($fields as $field) {
            if (array_key_exists($field, $object)) {
                $object[$field] = self::redactValue($object[$field]);
            }
        }

        return $object;
    }

    private static function redactValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::redactValue(...), $value);
        }

        return is_string($value) ? self::REDACTED : $value;
    }
}
