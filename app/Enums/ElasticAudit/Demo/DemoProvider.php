<?php

declare(strict_types=1);

namespace App\Enums\ElasticAudit\Demo;

use Tsitsishvili\ElasticAudit\Contracts\ProviderContract;

/**
 * Providers for `php artisan demo:seed` only. Kept apart from App\Enums\ElasticAudit\Provider so the
 * application's real integration list, and the schema version tied to it, stay untouched.
 */
enum DemoProvider: string implements ProviderContract
{
    // Listed in config('http_logs.payment_provider_values'), so the payment redactor handles its bodies.
    case Stripe = 'stripe';
    case Shipping = 'shipping';
    case Sms = 'sms';
    case Mailer = 'mailer';
    case Catalog = 'catalog';
    case Risk = 'risk';
}
