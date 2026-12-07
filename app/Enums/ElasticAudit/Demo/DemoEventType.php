<?php

declare(strict_types=1);

namespace App\Enums\ElasticAudit\Demo;

use Tsitsishvili\ElasticAudit\Contracts\EventTypeContract;

/** Event types for `php artisan demo:seed` only. See DemoProvider. */
enum DemoEventType: string implements EventTypeContract
{
    case PaymentCharge = 'payment.charge';
    case PaymentRefund = 'payment.refund';
    case PaymentSucceeded = 'payment.succeeded';
    case PaymentFailed = 'payment.failed';
    case ShipmentCreate = 'shipment.create';
    case ShipmentStatus = 'shipment.status';
    case SmsSend = 'sms.send';
    case EmailSend = 'email.send';
    case CatalogSync = 'catalog.sync';
    case RiskScore = 'risk.score';
}
