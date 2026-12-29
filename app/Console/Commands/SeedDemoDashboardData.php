<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ElasticAudit\Demo\DemoEventType;
use App\Enums\ElasticAudit\Demo\DemoProvider;
use App\Enums\ElasticAudit\EntityType;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactionRules;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Services\ActivityLogIndexer;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\HttpLogIndexer;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;
use Tsitsishvili\ElasticAudit\Services\Redactors\HttpPayloadRedactorResolver;
use Tsitsishvili\ElasticAudit\Services\Redactors\SensitiveDataRedactor;

/**
 * Demo traffic for screenshots and recordings of the /logger dashboards.
 *
 * Every document is built by the package's own DTO factories and redactors and written through its
 * indexers, so what the dashboards show is what real capture would store. Only the clock is faked.
 *
 * Demo documents are told apart by their service name alone (SERVICES). Real documents carry APP_NAME,
 * so a run replaces earlier demo data and never touches anything the application itself logged.
 */
class SeedDemoDashboardData extends Command
{
    protected $signature = 'demo:seed
        {--days=14 : Days of history to generate, ending now}
        {--seed=7 : Random seed, so two runs draw the same shape}
        {--live : After seeding, keep adding traffic so new rows arrive while you watch}
        {--minutes=15 : How long --live runs before it stops by itself}
        {--purge-only : Delete the demo documents and stop}';

    protected $description = 'Fill the Elastic Audit dashboards with demo traffic (replaces earlier demo data).';

    private const SERVICES = ['storefront', 'backoffice', 'worker'];

    private const ENVIRONMENT = 'production';

    private const FLUSH_AT = 1500;

    /** Seconds between two rounds of --live traffic. Dashboard lists refresh every 10 in Live mode. */
    private const TICK_SECONDS = 3;

    /** Profiles are pruned after this many days (elastic_audit_metrics.profiles.retention_days), so older ones are not written. */
    private const PROFILE_DAYS = 6;

    private CarbonImmutable $end;

    /** The shipping provider's outage: the story the error and latency charts tell. */
    private CarbonImmutable $outageFrom;

    private CarbonImmutable $outageTo;

    /** A slow product search query ships here and stays, so the function page shows a regression. */
    private CarbonImmutable $searchSlowFrom;

    /** Price calculation gets a cache here, so the function page shows an improvement. */
    private CarbonImmutable $pricingFastFrom;

    /** @var list<HttpLogData> */
    private array $http = [];

    /** @var list<ActivityLogData> */
    private array $activity = [];

    /** @var list<MetricData> */
    private array $metrics = [];

    /** @var list<ProfileData> */
    private array $profiles = [];

    /** @var array<string, int> */
    private array $written = ['HTTP logs' => 0, 'Activity events' => 0, 'Transactions and spans' => 0, 'Profiles' => 0];

    private int $nextOrderId = 48210;

    private bool $running = true;

    private SensitiveDataRedactor $activityRedactor;

    private HttpLogIndexer $httpIndexer;

    private ActivityLogIndexer $activityIndexer;

    private MetricsIndexer $metricsIndexer;

    private ProfileIndexer $profileIndexer;

    private LogElasticsearchClientInterface $client;

    private HttpPayloadRedactorResolver $redactors;

    /**
     * The storage services are injected here and not into the constructor: Artisan builds every
     * command as the console boots, and that must not build the indexers and their Elasticsearch
     * client for commands that never write to them.
     */
    public function handle(
        HttpLogIndexer $httpIndexer,
        ActivityLogIndexer $activityIndexer,
        MetricsIndexer $metricsIndexer,
        ProfileIndexer $profileIndexer,
        LogElasticsearchClientInterface $client,
        HttpPayloadRedactorResolver $redactors,
    ): int {
        $this->httpIndexer = $httpIndexer;
        $this->activityIndexer = $activityIndexer;
        $this->metricsIndexer = $metricsIndexer;
        $this->profileIndexer = $profileIndexer;
        $this->client = $client;
        $this->redactors = $redactors;

        $missing = array_filter([
            'http_logs.index_alias_write', 'activity_logs.index_alias_write',
            'elastic_audit_metrics.index_alias_write', 'elastic_audit_metrics.profiles.index_alias_write',
        ], fn (string $key): bool => ! $this->client->existsAlias((string) config($key)));

        if ($missing !== []) {
            $this->error('Missing write aliases: '.implode(', ', $missing).'. Run the four create-index commands first.');

            return self::FAILURE;
        }

        $this->info('Removed '.number_format($this->purge()).' earlier demo documents.');

        if ($this->option('purge-only')) {
            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        mt_srand((int) $this->option('seed'));

        $this->end = CarbonImmutable::now('UTC');
        $this->outageFrom = $this->end->subDays(3)->setTime(13, 10);
        $this->outageTo = $this->outageFrom->addMinutes(155);
        $this->searchSlowFrom = $this->end->subHours(20);
        $this->pricingFastFrom = $this->end->subDays(4);

        $this->activityRedactor = new SensitiveDataRedactor(body: new RedactionRules(
            allow: (array) config('activity_logs.redaction.allow', []),
            block: (array) config('activity_logs.redaction.block', []),
        ));

        $clock = Carbon::getTestNow();

        try {
            $start = $this->end->subDays($days)->startOfHour();

            for ($hour = $start; $hour->lessThan($this->end); $hour = $hour->addHour()) {
                // The window ends mid-hour, so the last hour gets only its share of traffic and of the clock.
                $share = min(1.0, $hour->diffInSeconds($this->end) / 3600);
                $load = $this->load($hour, $start) * $share;
                $within = fn (): CarbonImmutable => $hour->addMilliseconds(mt_rand(0, max(0, (int) (3_600_000 * $share) - 1)));

                $this->each($this->howMany(9 * $load), fn () => $this->checkout($within()));
                $this->each($this->howMany(26 * $load), fn () => $this->browse($within()));
                $this->each($this->howMany(5 * $load), fn () => $this->otp($within()));
                $this->each($this->howMany(($hour->hour >= 7 && $hour->hour < 18 && ! $hour->isWeekend() ? 3.2 : 0.2) * $share), fn () => $this->backoffice($within()));
                $this->catalogSync($hour->addMinutes(5)->addSeconds(mt_rand(0, 40)));

                $this->flush();

                if ($hour->hour === 23 || $hour->addHour()->greaterThanOrEqualTo($this->end)) {
                    $this->line('  '.$hour->format('D d M').'  '.number_format(array_sum($this->written)).' documents so far');
                }
            }

            $this->flush(force: true);
        } finally {
            Carbon::setTestNow($clock);
        }

        $this->newLine();
        $this->table(['Written', 'Documents'], array_map(
            fn (string $label, int $count): array => [$label, number_format($count)],
            array_keys($this->written),
            $this->written,
        ));
        $this->line("Covers {$days} days up to now. The shipping outage is on ".$this->outageFrom->format('D d M, H:i').' UTC.');
        $this->line('Run it again to refresh, or with --purge-only to remove the demo data.');

        if ($this->option('live')) {
            $this->live(max(0.0, (float) $this->option('minutes')));
        }

        return self::SUCCESS;
    }

    /**
     * Real-time traffic on top of the seeded history: a checkout roughly every ten seconds, with its
     * jobs and webhooks following when they would, so the dashboards' Live mode has rows to show.
     *
     * Bounded by --minutes: left running, it would bury the seeded history under its own volume.
     */
    private function live(float $minutes): void
    {
        $until = CarbonImmutable::now('UTC')->addSeconds((int) round($minutes * 60));
        $before = array_sum($this->written);

        $this->newLine();
        $this->info("Live: adding traffic for {$minutes} minutes, or until Ctrl+C.");

        if (extension_loaded('pcntl')) {
            $this->trap([SIGINT, SIGTERM], function (): void {
                $this->running = false;
            });
        }

        for ($tick = 0; $this->running && ($now = CarbonImmutable::now('UTC'))->lessThan($until); $tick++) {
            // The builders move the clock to stamp each document; it goes back to this tick's time afterwards.
            $clock = Carbon::getTestNow();

            // What a flow schedules up to a minute ahead (a job, a payment webhook) is built now and
            // written only once its time has come, so nothing is ever stored with a future timestamp.
            $this->end = $now->addMinute();
            $soon = fn (): CarbonImmutable => $now->addMilliseconds(mt_rand(0, self::TICK_SECONDS * 1000 - 1));

            if ($this->chance(0.3)) {
                $this->checkout($soon());
            }

            $this->each($this->howMany(1.0), fn () => $this->browse($soon()));

            if ($this->chance(0.15)) {
                $this->otp($soon());
            }

            if ($this->chance(0.08)) {
                $this->backoffice($soon());
            }

            if ($tick % 20 === 10) {
                $this->catalogSync($now);
            }

            Carbon::setTestNow($clock);
            $this->flush(dueBy: $this->stamp($now));

            if ($tick % 10 === 9) {
                $this->line('  '.$now->format('H:i:s').'  '.number_format(array_sum($this->written) - $before).' documents added');
            }

            Sleep::for(self::TICK_SECONDS)->seconds();
        }

        $this->flush(dueBy: $this->stamp(CarbonImmutable::now('UTC')));
        $this->info('Live stopped after '.number_format(array_sum($this->written) - $before).' documents.');
    }

    // ── Flows ───────────────────────────────────────────────────────────────

    private function checkout(CarbonImmutable $at): void
    {
        $source = $this->source('storefront', ExecutionOrigin::TYPE_HTTP, 'api/orders', 'App\Http\Controllers\Api\OrderController@store');
        $orderId = (string) $this->nextOrderId++;
        $userId = mt_rand(1000, 4999);
        $amount = mt_rand(1200, 48000);
        $email = "customer{$userId}@example.com";
        $payment = 'pi_'.Str::lower(Str::random(24));

        $pricingMs = $this->ms($at->greaterThanOrEqualTo($this->pricingFastFrom) ? 11 : 46);
        $riskMs = $this->ms(95);
        $chargeMs = $this->ms(340, 0.4);
        $blocked = $this->chance(0.012);
        $charge = $blocked ? null : ($this->chance(0.045) ? 402 : ($this->chance(0.008) ? 503 : 200));
        $paid = $charge === 200;
        $status = match (true) {
            $blocked => 403,
            $charge === 402 => 422,
            $charge === 503 => 502,
            default => 201,
        };

        $spans = [
            $this->query('select', 'select * from `products` where `id` in (?, ?, ?)', 2.4),
            $this->cache('get', $this->chance(0.8) ? 'hit' : 'miss'),
            $this->outbound('POST', 'api.risk.example', '/v1/score', $riskMs, 200),
        ];

        if (! $blocked) {
            $spans[] = $this->outbound('POST', 'api.stripe.com', '/v1/payment_intents', $chargeMs, $charge);
        }

        if ($paid) {
            $spans[] = $this->query('insert', 'insert into `orders` (`user_id`, `status`, `total`, `currency`) values (?, ?, ?, ?)', 3.1);
            $spans[] = $this->query('insert', 'insert into `order_items` (`order_id`, `product_id`, `quantity`, `price`) values (?, ?, ?, ?)', 2.2);
            $spans[] = $this->publish('App\Jobs\SendOrderConfirmation', 'notifications');
            $spans[] = $this->publish('App\Jobs\CreateShipment', 'fulfilment');
        }

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_HTTP_SERVER, 'POST api/orders',
            ['http' => ['method' => 'POST', 'route' => 'api/orders', 'controller' => 'App\Http\Controllers\Api\OrderController@store', 'status_code' => $status]],
            $spans,
            outcome: $status >= 500 ? MetricData::OUTCOME_FAILURE : MetricData::OUTCOME_SUCCESS,
            appMs: $pricingMs,
            functions: [
                ['App\Http\Controllers\Api\OrderController::store', null, 0.03],
                ['App\Services\OrderService::place', null, 0.06],
                ['App\Services\Pricing\PriceCalculator::total', $pricingMs, 0.9],
            ],
        );

        $this->httpLog(
            $tx['starts'][2], $source, DemoProvider::Risk, DemoEventType::RiskScore, HttpDirection::Outgoing,
            'POST', 'https://api.risk.example/v1/score', $riskMs, 200, EntityType::Order, $orderId,
            ['order_id' => $orderId, 'amount' => $amount, 'currency' => 'usd', 'email' => $email, 'ip' => '203.0.113.'.mt_rand(2, 250)],
            ['score' => $blocked ? 0.94 : round($this->rnd() * 0.4, 2), 'decision' => $blocked ? 'block' : 'allow'],
            $tx['trace'], $tx['spans'][2], $userId,
            requestHeaders: ['Authorization' => 'Bearer risk_demo_'.Str::random(24)],
        );

        if (! $blocked) {
            $this->httpLog(
                $tx['starts'][3], $source, DemoProvider::Stripe, DemoEventType::PaymentCharge, HttpDirection::Outgoing,
                'POST', 'https://api.stripe.com/v1/payment_intents', $chargeMs, $charge, EntityType::Order, $orderId,
                [
                    'amount' => $amount,
                    'currency' => 'usd',
                    'customer' => 'cus_'.Str::lower(Str::random(14)),
                    'receipt_email' => $email,
                    'card' => ['number' => '4242424242424242', 'exp_month' => 12, 'exp_year' => 2030, 'cvc' => '123'],
                    'metadata' => ['order_id' => $orderId],
                ],
                match ($charge) {
                    200 => ['id' => $payment, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $amount, 'client_secret' => $payment.'_secret_'.Str::random(16)],
                    402 => ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card was declined.']],
                    default => ['error' => ['type' => 'api_error', 'message' => 'Service temporarily unavailable.']],
                },
                $tx['trace'], $tx['spans'][3], $userId,
                externalId: $paid ? $payment : null,
                requestHeaders: ['Authorization' => 'Bearer sk_test_'.Str::random(24), 'Idempotency-Key' => (string) Str::uuid()],
            );
        }

        if (! $paid) {
            return;
        }

        $this->activity(
            $tx['end'], $source, 'order.created', 'user', $userId, 'order', $orderId,
            ['status' => ['old' => null, 'new' => 'pending'], 'total' => ['old' => null, 'new' => $amount / 100], 'currency' => ['old' => null, 'new' => 'usd']],
            ['channel' => $this->pick(['web', 'web', 'ios', 'android']), 'items' => mt_rand(1, 5)],
            $tx['trace'], $tx['id'],
        );

        $this->confirmationJob($tx['end']->addMilliseconds(mt_rand(200, 2500)), $tx['trace'], $tx['spans'][6], $orderId, $email, $amount);
        $this->shipmentJob($tx['end']->addMilliseconds(mt_rand(500, 4000)), $tx['trace'], $tx['spans'][7], $orderId, $userId);
        $this->paymentWebhook($tx['end']->addSeconds(mt_rand(2, 25)), $orderId, $payment, $amount, $email);
    }

    private function confirmationJob(CarbonImmutable $at, string $traceId, string $publishSpanId, string $orderId, string $email, int $amount): void
    {
        $job = 'App\Jobs\SendOrderConfirmation';
        $source = $this->source('worker', ExecutionOrigin::TYPE_QUEUE, $job);
        $sendMs = $this->ms(180);
        $failed = $this->chance(0.01);

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_QUEUE_JOB, $job,
            ['queue' => ['connection' => 'redis', 'name' => 'notifications', 'job' => $job, 'attempt' => 1, 'wait_ms' => $this->ms(420, 0.6)]],
            [
                $this->query('select', 'select * from `orders` where `id` = ? limit ?', 1.9),
                $this->outbound('POST', 'api.mailer.example', '/v3/send', $sendMs, $failed ? 500 : 202),
            ],
            outcome: $failed ? MetricData::OUTCOME_FAILURE : MetricData::OUTCOME_SUCCESS,
            traceId: $traceId, parentSpanId: $publishSpanId,
        );

        $this->httpLog(
            $tx['starts'][1], $source, DemoProvider::Mailer, DemoEventType::EmailSend, HttpDirection::Outgoing,
            'POST', 'https://api.mailer.example/v3/send', $sendMs, $failed ? 500 : 202, EntityType::Order, $orderId,
            ['recipient' => $email, 'template' => 'order_confirmation', 'variables' => ['order_id' => $orderId, 'total' => $amount / 100]],
            $failed ? ['error' => 'internal_error'] : ['message_id' => 'msg_'.Str::lower(Str::random(18)), 'status' => 'queued'],
            $traceId, $tx['spans'][1],
            requestHeaders: ['X-Api-Key' => 'mailer_demo_'.Str::random(20)],
        );
    }

    private function shipmentJob(CarbonImmutable $at, string $traceId, string $publishSpanId, string $orderId, int $userId): void
    {
        $job = 'App\Jobs\CreateShipment';
        $source = $this->source('worker', ExecutionOrigin::TYPE_QUEUE, $job);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $outage = $at->betweenIncluded($this->outageFrom, $this->outageTo);
            $timedOut = $outage && $this->chance(0.3);
            $status = $timedOut ? null : ($outage && $this->chance(0.55) ? 503 : ($this->chance(0.006) ? 500 : 201));
            $callMs = $timedOut ? 30000.0 : $this->ms($outage ? 4200 : 310, $outage ? 0.5 : 0.35);
            $ok = $status === 201;

            $tx = $this->transaction(
                $at, $source, MetricData::TYPE_QUEUE_JOB, $job,
                ['queue' => ['connection' => 'redis', 'name' => 'fulfilment', 'job' => $job, 'attempt' => $attempt, 'wait_ms' => $this->ms(380, 0.6)]],
                [
                    $this->query('select', 'select * from `orders` where `id` = ? limit ?', 2.0),
                    $this->outbound('POST', 'api.shipping.example', '/v2/shipments', $callMs, $status),
                ],
                outcome: $ok ? MetricData::OUTCOME_SUCCESS : MetricData::OUTCOME_FAILURE,
                traceId: $traceId, parentSpanId: $publishSpanId,
            );

            $tracking = 'TRK'.mt_rand(100000000, 999999999);

            $this->httpLog(
                $tx['starts'][1], $source, DemoProvider::Shipping, DemoEventType::ShipmentCreate, HttpDirection::Outgoing,
                'POST', 'https://api.shipping.example/v2/shipments', $callMs, $status, EntityType::Order, $orderId,
                ['order_id' => $orderId, 'service' => 'standard', 'address' => ['name' => "Customer {$userId}", 'line1' => mt_rand(1, 90).' Demo Street', 'city' => 'Tbilisi', 'country' => 'GE', 'phone' => '+9955550'.mt_rand(10000, 99999)], 'parcels' => [['weight_g' => mt_rand(200, 4000)]]],
                $ok
                    ? ['shipment_id' => 'shp_'.Str::lower(Str::random(12)), 'tracking_number' => $tracking, 'status' => 'label_created']
                    : ['error' => ['code' => 'upstream_unavailable', 'message' => 'Carrier gateway is not responding.']],
                $traceId, $tx['spans'][1], $userId,
                externalId: $ok ? $tracking : null, attempt: $attempt, timedOut: $timedOut,
                requestHeaders: ['Authorization' => 'Bearer ship_demo_'.Str::random(24)],
            );

            if ($ok) {
                $this->activity($tx['end'], $source, 'order.shipment_requested', 'system', null, 'order', $orderId, ['tracking_number' => ['old' => null, 'new' => $tracking]], ['carrier' => 'standard'], $traceId, $tx['id']);
                $this->shippingWebhook($tx['end']->addMinutes(mt_rand(180, 2400)), $orderId, $tracking);

                return;
            }

            $at = $tx['end']->addSeconds([10, 30, 120][$attempt - 1]);
        }

        $this->activity(
            $at, $source, 'order.shipment_failed', 'system', null, 'order', $orderId, [], ['attempts' => 3], $traceId, null,
            success: false, errorClass: 'App\Exceptions\CarrierUnavailable', errorMessage: 'Carrier gateway is not responding.',
        );
    }

    private function paymentWebhook(CarbonImmutable $at, string $orderId, string $payment, int $amount, string $email): void
    {
        $source = $this->source('storefront', ExecutionOrigin::TYPE_HTTP, 'webhooks/stripe', 'App\Http\Controllers\Webhooks\StripeWebhookController@handle');
        $failed = $this->chance(0.03);

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_HTTP_SERVER, 'POST webhooks/stripe',
            ['http' => ['method' => 'POST', 'route' => 'webhooks/stripe', 'controller' => 'App\Http\Controllers\Webhooks\StripeWebhookController@handle', 'status_code' => 200]],
            [
                $this->query('select', 'select * from `orders` where `payment_reference` = ? limit ?', 2.1),
                $this->query('update', 'update `orders` set `status` = ?, `paid_at` = ? where `id` = ?', 3.4),
            ],
        );

        $this->httpLog(
            $at, $source, DemoProvider::Stripe, $failed ? DemoEventType::PaymentFailed : DemoEventType::PaymentSucceeded, HttpDirection::Incoming,
            'POST', 'https://storefront.example/webhooks/stripe', $tx['ms'], 200, EntityType::Order, $orderId,
            [
                'id' => 'evt_'.Str::lower(Str::random(24)),
                'type' => $failed ? 'payment_intent.payment_failed' : 'payment_intent.succeeded',
                'data' => ['object' => ['id' => $payment, 'amount' => $amount, 'currency' => 'usd', 'receipt_email' => $email, 'payment_method_details' => ['type' => 'card', 'brand' => 'visa', 'last4' => '4242']]],
            ],
            ['received' => true],
            $tx['trace'], $tx['id'],
            externalId: $payment,
            requestHeaders: ['Stripe-Signature' => 't='.$at->timestamp.',v1='.Str::lower(Str::random(64)), 'User-Agent' => 'Stripe/1.0 (+https://stripe.com/docs/webhooks)'],
        );

        $this->activity(
            $tx['end'], $source, $failed ? 'order.payment_failed' : 'order.paid', 'webhook', 'stripe', 'order', $orderId,
            ['status' => ['old' => 'pending', 'new' => $failed ? 'payment_failed' : 'paid']],
            ['payment_reference' => $payment],
            $tx['trace'], $tx['id'], success: ! $failed,
        );
    }

    private function shippingWebhook(CarbonImmutable $at, string $orderId, string $tracking): void
    {
        $source = $this->source('storefront', ExecutionOrigin::TYPE_HTTP, 'webhooks/shipping', 'App\Http\Controllers\Webhooks\ShippingWebhookController@handle');

        if ($at->greaterThan($this->end)) {
            return;
        }

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_HTTP_SERVER, 'POST webhooks/shipping',
            ['http' => ['method' => 'POST', 'route' => 'webhooks/shipping', 'controller' => 'App\Http\Controllers\Webhooks\ShippingWebhookController@handle', 'status_code' => 200]],
            [$this->query('update', 'update `orders` set `status` = ?, `shipped_at` = ? where `id` = ?', 3.0)],
        );

        $this->httpLog(
            $at, $source, DemoProvider::Shipping, DemoEventType::ShipmentStatus, HttpDirection::Incoming,
            'POST', 'https://storefront.example/webhooks/shipping', $tx['ms'], 200, EntityType::Order, $orderId,
            ['tracking_number' => $tracking, 'status' => 'in_transit', 'location' => $this->pick(['Tbilisi hub', 'Batumi depot', 'Kutaisi depot'])],
            ['ok' => true],
            $tx['trace'], $tx['id'],
            externalId: $tracking,
            requestHeaders: ['X-Signature' => Str::lower(Str::random(64))],
        );

        $this->activity($tx['end'], $source, 'order.shipped', 'webhook', 'shipping', 'order', $orderId, ['status' => ['old' => 'paid', 'new' => 'shipped']], ['tracking_number' => $tracking], $tx['trace'], $tx['id']);
    }

    private function browse(CarbonImmutable $at): void
    {
        $roll = $this->rnd();

        if ($roll < 0.42) {
            $failed = $this->chance(0.004);
            $this->page($at, 'GET', 'api/products', 'App\Http\Controllers\Api\ProductController@index', $failed ? 500 : 200, [
                $this->cache('get', $this->chance(0.6) ? 'hit' : 'miss'),
                $this->query('select', 'select * from `products` where `status` = ? order by `id` desc limit ? offset ?', 14),
                $this->query('select', 'select count(*) as aggregate from `products` where `status` = ?', 6),
            ], [['App\Http\Controllers\Api\ProductController::index', null, 0.05], ['App\Repositories\ProductRepository::paginate', null, 0.12]]);
        } elseif ($roll < 0.78) {
            $hit = $this->chance(0.85);
            $this->page($at, 'GET', 'api/products/{product}', 'App\Http\Controllers\Api\ProductController@show', $this->chance(0.02) ? 404 : 200, array_merge(
                [$this->cache('get', $hit ? 'hit' : 'miss')],
                $hit ? [] : [$this->query('select', 'select * from `products` where `id` = ? limit ?', 3.2)],
                [$this->query('insert', 'insert into `temp_product_view_events` (`product_id`, `user_id`) values (?, ?)', 1.8)],
            ), [['App\Http\Controllers\Api\ProductController::show', null, 0.08]]);
        } elseif ($roll < 0.94) {
            $searchMs = $this->ms($at->greaterThanOrEqualTo($this->searchSlowFrom) ? 380 : 58, 0.45);
            $this->page($at, 'GET', 'api/products/search', 'App\Http\Controllers\Api\ProductController@search', 200, [
                ['db.query', 'select mysql', $searchMs, ['db' => $this->statement('select', 'select * from `products` where `name` like ? order by `views` desc limit ?')]],
            ], [['App\Http\Controllers\Api\ProductController::search', null, 0.03], ['App\Repositories\ProductRepository::search', $searchMs * 1.04, 0.05]]);
        } else {
            $this->page($at, 'GET', 'api/user', 'App\Http\Controllers\Api\UserController@show', 200, [
                $this->query('select', 'select * from `personal_access_tokens` where `token` = ? limit ?', 2.0),
                $this->query('select', 'select * from `users` where `id` = ? limit ?', 1.7),
            ], [['App\Http\Controllers\Api\UserController::show', null, 0.1]]);
        }
    }

    private function otp(CarbonImmutable $at): void
    {
        $source = $this->source('storefront', ExecutionOrigin::TYPE_HTTP, 'api/auth/otp', 'App\Http\Controllers\Api\AuthController@otp');
        $userId = mt_rand(1000, 4999);
        $sendMs = $this->ms(210);
        $status = $this->chance(0.015) ? 429 : ($this->chance(0.01) ? 500 : 202);

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_HTTP_SERVER, 'POST api/auth/otp',
            ['http' => ['method' => 'POST', 'route' => 'api/auth/otp', 'controller' => 'App\Http\Controllers\Api\AuthController@otp', 'status_code' => $status === 202 ? 204 : 503]],
            [
                ['redis.command', 'INCR', $this->ms(0.6), ['redis' => ['command' => 'INCR', 'connection' => 'default']]],
                $this->outbound('POST', 'api.sms.example', '/v1/messages', $sendMs, $status),
            ],
            outcome: $status === 202 ? MetricData::OUTCOME_SUCCESS : MetricData::OUTCOME_FAILURE,
        );

        $this->httpLog(
            $tx['starts'][1], $source, DemoProvider::Sms, DemoEventType::SmsSend, HttpDirection::Outgoing,
            'POST', 'https://api.sms.example/v1/messages', $sendMs, $status, EntityType::None, 'none',
            ['phone' => '+9955551'.mt_rand(10000, 99999), 'template' => 'otp_login', 'otp_code' => (string) mt_rand(100000, 999999), 'ttl_seconds' => 300],
            $status === 202 ? ['message_id' => 'sms_'.Str::lower(Str::random(16)), 'status' => 'queued', 'segments' => 1] : ['error' => $status === 429 ? 'rate_limited' : 'internal_error'],
            $tx['trace'], $tx['spans'][1], $userId,
            requestHeaders: ['X-Api-Key' => 'sms_demo_'.Str::random(20)],
        );

        if ($status === 202) {
            $this->activity($tx['end'], $source, 'user.otp_requested', 'user', $userId, 'user', (string) $userId, [], ['channel' => 'sms'], $tx['trace'], $tx['id']);
        }
    }

    private function backoffice(CarbonImmutable $at): void
    {
        $adminId = mt_rand(1, 8);
        $roll = $this->rnd();

        if ($roll < 0.6) {
            $productId = (string) mt_rand(1, 240);
            $old = mt_rand(900, 22000) / 100;
            $source = $this->source('backoffice', ExecutionOrigin::TYPE_HTTP, 'admin/products/{product}', 'App\Http\Controllers\Admin\ProductController@update');

            $tx = $this->transaction($at, $source, MetricData::TYPE_HTTP_SERVER, 'PUT admin/products/{product}',
                ['http' => ['method' => 'PUT', 'route' => 'admin/products/{product}', 'controller' => 'App\Http\Controllers\Admin\ProductController@update', 'status_code' => 200]],
                [
                    $this->query('select', 'select * from `products` where `id` = ? limit ?', 2.6),
                    $this->query('update', 'update `products` set `price` = ?, `stock` = ?, `updated_at` = ? where `id` = ?', 4.1),
                    $this->cache('forget', 'deleted'),
                ]);

            $this->activity($tx['end'], $source, 'product.updated', 'admin', $adminId, 'product', $productId, array_filter([
                'price' => ['old' => $old, 'new' => round($old * (0.85 + $this->rnd() * 0.3), 2)],
                'stock' => $this->chance(0.5) ? ['old' => mt_rand(0, 60), 'new' => mt_rand(20, 200)] : null,
            ]), ['reason' => $this->pick(['price review', 'restock', 'promotion'])], $tx['trace'], $tx['id']);
        } elseif ($roll < 0.8) {
            $userId = (string) mt_rand(1000, 4999);
            $source = $this->source('backoffice', ExecutionOrigin::TYPE_HTTP, 'admin/users/{user}', 'App\Http\Controllers\Admin\UserController@update');

            $tx = $this->transaction($at, $source, MetricData::TYPE_HTTP_SERVER, 'PUT admin/users/{user}',
                ['http' => ['method' => 'PUT', 'route' => 'admin/users/{user}', 'controller' => 'App\Http\Controllers\Admin\UserController@update', 'status_code' => 200]],
                [
                    $this->query('select', 'select * from `users` where `id` = ? limit ?', 2.2),
                    $this->query('update', 'update `users` set `email` = ?, `role` = ?, `updated_at` = ? where `id` = ?', 3.6),
                ]);

            // The email and phone diffs are stored as [REDACTED] by the same key rules the HTTP logs use.
            $this->activity($tx['end'], $source, 'user.updated', 'admin', $adminId, 'user', $userId, [
                'email' => ['old' => "customer{$userId}@example.com", 'new' => "customer{$userId}@example.org"],
                'phone' => ['old' => '+9955550'.mt_rand(10000, 99999), 'new' => '+9955550'.mt_rand(10000, 99999)],
                'role' => ['old' => 'customer', 'new' => $this->pick(['customer', 'wholesale'])],
            ], ['ticket' => 'SUP-'.mt_rand(1000, 9999)], $tx['trace'], $tx['id']);
        } else {
            $orderId = (string) mt_rand(48210, max(48211, $this->nextOrderId - 1));
            $amount = mt_rand(1200, 48000);
            $refundMs = $this->ms(290);
            $source = $this->source('backoffice', ExecutionOrigin::TYPE_HTTP, 'admin/orders/{order}/cancel', 'App\Http\Controllers\Admin\OrderController@cancel');

            $tx = $this->transaction($at, $source, MetricData::TYPE_HTTP_SERVER, 'POST admin/orders/{order}/cancel',
                ['http' => ['method' => 'POST', 'route' => 'admin/orders/{order}/cancel', 'controller' => 'App\Http\Controllers\Admin\OrderController@cancel', 'status_code' => 200]],
                [
                    $this->query('select', 'select * from `orders` where `id` = ? limit ?', 2.3),
                    $this->outbound('POST', 'api.stripe.com', '/v1/refunds', $refundMs, 200),
                    $this->query('update', 'update `orders` set `status` = ?, `cancelled_at` = ? where `id` = ?', 3.3),
                ]);

            $this->httpLog(
                $tx['starts'][1], $source, DemoProvider::Stripe, DemoEventType::PaymentRefund, HttpDirection::Outgoing,
                'POST', 'https://api.stripe.com/v1/refunds', $refundMs, 200, EntityType::Order, $orderId,
                ['payment_intent' => 'pi_'.Str::lower(Str::random(24)), 'amount' => $amount, 'reason' => 'requested_by_customer'],
                ['id' => 're_'.Str::lower(Str::random(24)), 'object' => 'refund', 'status' => 'succeeded', 'amount' => $amount],
                $tx['trace'], $tx['spans'][1], $adminId,
                requestHeaders: ['Authorization' => 'Bearer sk_test_'.Str::random(24), 'Idempotency-Key' => (string) Str::uuid()],
            );

            $this->activity($tx['end'], $source, 'order.cancelled', 'admin', $adminId, 'order', $orderId, ['status' => ['old' => 'paid', 'new' => 'cancelled']], ['reason' => 'requested by customer', 'refunded' => $amount / 100], $tx['trace'], $tx['id']);
        }
    }

    private function catalogSync(CarbonImmutable $at): void
    {
        if ($at->greaterThan($this->end)) {
            return;
        }

        $source = $this->source('worker', ExecutionOrigin::TYPE_CONSOLE, 'catalog:sync');
        $pages = [];
        $spans = [];

        for ($page = 1, $count = mt_rand(5, 9); $page <= $count; $page++) {
            $status = $this->chance(0.03) ? 502 : 200;
            $pages[] = [$page, $status, $callMs = $this->ms(260, 0.4)];
            $spans[] = $this->outbound('GET', 'catalog.example', '/v2/products', $callMs, $status);
            $spans[] = $this->query('insert', 'insert into `products` (`sku`, `name`, `price`, `stock`) values (?, ?, ?, ?) on duplicate key update `price` = values(`price`), `stock` = values(`stock`)', 11);
        }

        $failures = count(array_filter($pages, fn (array $page): bool => $page[1] !== 200));

        $tx = $this->transaction(
            $at, $source, MetricData::TYPE_CONSOLE_COMMAND, 'catalog:sync',
            ['console' => ['command' => 'catalog:sync', 'exit_code' => $failures > 1 ? 1 : 0]],
            $spans,
            outcome: $failures > 1 ? MetricData::OUTCOME_FAILURE : MetricData::OUTCOME_SUCCESS,
            functions: [['App\Console\Commands\SyncCatalog::handle', null, 0.02], ['App\Services\Catalog\CatalogImporter::import', null, 0.07]],
        );

        foreach ($pages as $index => [$page, $status, $callMs]) {
            $this->httpLog(
                $tx['starts'][$index * 2], $source, DemoProvider::Catalog, DemoEventType::CatalogSync, HttpDirection::Outgoing,
                'GET', "https://catalog.example/v2/products?page={$page}", $callMs, $status, EntityType::None, 'none',
                [],
                $status === 200 ? ['page' => $page, 'per_page' => 100, 'items' => mt_rand(60, 100), 'next' => $page < count($pages)] : ['error' => 'bad_gateway'],
                $tx['trace'], $tx['spans'][$index * 2],
                requestHeaders: ['X-Api-Key' => 'catalog_demo_'.Str::random(20)],
            );
        }

        $this->each(mt_rand(0, 3), function () use ($tx, $source): void {
            $old = mt_rand(900, 22000) / 100;

            $this->activity($tx['end'], $source, 'product.updated', 'system', null, 'product', (string) mt_rand(1, 240),
                ['price' => ['old' => $old, 'new' => round($old * (0.9 + $this->rnd() * 0.2), 2)]],
                ['source' => 'catalog.sync'], $tx['trace'], $tx['id']);
        });
    }

    /**
     * @param  list<array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>}>  $spans
     * @param  list<array{0: string, 1: float|null, 2: float}>  $functions
     */
    private function page(CarbonImmutable $at, string $method, string $route, string $controller, int $status, array $spans, array $functions): void
    {
        $this->transaction(
            $at, $this->source('storefront', ExecutionOrigin::TYPE_HTTP, $route, $controller), MetricData::TYPE_HTTP_SERVER, "{$method} {$route}",
            ['http' => ['method' => $method, 'route' => $route, 'controller' => $controller, 'status_code' => $status]],
            $spans,
            outcome: $status >= 500 ? MetricData::OUTCOME_FAILURE : MetricData::OUTCOME_SUCCESS,
            functions: $functions,
        );
    }

    // ── Document builders ───────────────────────────────────────────────────

    /**
     * One transaction with its spans laid end to end.
     *
     * @param  array<string, array<string, mixed>>  $detail  The transaction's typed detail, e.g. ['http' => [...]].
     * @param  list<array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>, 4?: string}>  $spans  [type, name, ms, detail, outcome]
     * @param  list<array{0: string, 1: float|null, 2: float}>  $functions  [name, ms or null for the whole transaction, self share]
     * @return array{trace: string, id: string, spans: list<string>, starts: list<CarbonImmutable>, ms: int, end: CarbonImmutable}
     */
    private function transaction(
        CarbonImmutable $at,
        AuditSource $source,
        string $type,
        string $name,
        array $detail,
        array $spans,
        string $outcome = MetricData::OUTCOME_SUCCESS,
        ?string $traceId = null,
        ?string $parentSpanId = null,
        float $appMs = 0.0,
        array $functions = [],
    ): array {
        $traceId ??= MetricData::randomId(16);
        $id = MetricData::randomId(8);
        $cursor = $this->ms(2.5) + $appMs;
        $ids = [];
        $starts = [];
        $documents = [];

        foreach ($spans as $span) {
            $ids[] = $spanId = MetricData::randomId(8);
            $starts[] = $start = $at->addMicroseconds((int) ($cursor * 1000));

            $documents[] = MetricData::make(
                ...$span[3],
                type: $span[0], name: $span[1], outcome: $span[4] ?? MetricData::OUTCOME_SUCCESS, durationMs: $span[2],
                traceId: $traceId, spanId: $spanId, parentSpanId: $id, source: $source, transactionId: $id,
                timestamp: $this->stamp($start),
            );

            $cursor += $span[2] + $this->ms(0.6);
        }

        $duration = round($cursor + $this->ms(3.0), 3);
        $finished = $at->addMicroseconds((int) ($duration * 1000));
        $profileId = null;
        $profile = null;

        // Sampled, like real profiling: only some transactions carry function timings.
        if ($functions !== [] && $this->chance(0.3)) {
            foreach ($functions as [$function, $ms, $selfShare]) {
                $inclusive = round($ms ?? $duration * 0.96, 1);

                $documents[] = MetricData::make(
                    type: MetricData::TYPE_APP_FUNCTION_PROFILED, name: $function, outcome: MetricData::OUTCOME_SUCCESS, durationMs: $inclusive,
                    traceId: $traceId, parentSpanId: $id, source: $source, transactionId: $id,
                    timestamp: $this->stamp($at), code: ['self_ms' => round($inclusive * $selfShare, 1)],
                );
            }

            if ($at->greaterThan($this->end->subDays(self::PROFILE_DAYS))) {
                $profile = $this->profile($profileId = (string) Str::ulid(), $at, $source, $traceId, $id, $name, $type, $duration, $functions);
            }
        }

        $documents[] = MetricData::make(
            ...$detail,
            type: $type, name: $name, outcome: $outcome, durationMs: $duration,
            traceId: $traceId, spanId: $id, parentSpanId: $parentSpanId, source: $source,
            kind: MetricData::KIND_TRANSACTION, transactionId: $id, spanCount: count($spans), profileId: $profileId,
            timestamp: $this->stamp($at),
        );

        // Capture writes a transaction once it has finished, so one still running at the end of the
        // window leaves nothing behind. The caller's follow-ups apply the same rule to themselves.
        if (! $finished->greaterThan($this->end)) {
            array_push($this->metrics, ...$documents);

            if ($profile !== null) {
                $this->profiles[] = $profile;
            }
        }

        return ['trace' => $traceId, 'id' => $id, 'spans' => $ids, 'starts' => $starts, 'ms' => (int) round($duration), 'end' => $finished];
    }

    /**
     * @param  list<array{0: string, 1: float|null, 2: float}>  $functions
     */
    private function profile(string $profileId, CarbonImmutable $at, AuditSource $source, string $traceId, string $transactionId, string $name, string $type, float $durationMs, array $functions): ProfileData
    {
        $samples = max(2, (int) round($durationMs / 10.1));
        $frames = array_merge(['Illuminate\Foundation\Application::handleRequest', 'Illuminate\Routing\Router::dispatch'], array_column($functions, 0));
        $stacks = [];

        // Every sample runs through the framework frames, then stops at one of the application's.
        for ($sample = 0; $sample < $samples; $sample++) {
            $stacks[] = range(0, 1 + mt_rand(1, count($functions)));
        }

        return new ProfileData(
            profileId: $profileId,
            timestamp: $this->stamp($at),
            traceId: $traceId,
            transactionId: $transactionId,
            transactionName: $name,
            transactionType: $type,
            durationMs: $durationMs,
            driver: 'excimer',
            mode: 'sampling',
            format: 'speedscope',
            sampleRateHz: 99.00990099009901,
            sampleCount: $samples,
            truncated: false,
            payload: [
                '$schema' => 'https://www.speedscope.app/file-format-schema.json',
                'exporter' => 'Excimer',
                'shared' => ['frames' => array_map(fn (string $frame): array => ['name' => $frame], $frames)],
                'profiles' => [['type' => 'sampled', 'name' => '', 'unit' => 'nanoseconds', 'startValue' => 0, 'endValue' => $samples * 10_100_000, 'samples' => $stacks, 'weights' => array_fill(0, $samples, 10_100_000)]],
            ],
            hotFrames: array_map(fn (int $index): array => [
                'function' => $frames[$index],
                'file' => null,
                'line' => null,
                'self_samples' => count(array_filter($stacks, fn (array $stack): bool => end($stack) === $index)),
                'total_samples' => count(array_filter($stacks, fn (array $stack): bool => in_array($index, $stack, true))),
            ], array_keys($frames)),
            retentionDays: (int) config('elastic_audit_metrics.profiles.retention_days', 7),
            source: $source,
        );
    }

    /**
     * @param  array<string, mixed>  $requestBody
     * @param  array<string, mixed>  $responseBody
     * @param  array<string, string>  $requestHeaders
     */
    private function httpLog(
        CarbonImmutable $at,
        AuditSource $source,
        DemoProvider $provider,
        DemoEventType $event,
        HttpDirection $direction,
        string $method,
        string $url,
        float $latencyMs,
        ?int $status,
        EntityType $entityType,
        string $entityId,
        array $requestBody,
        array $responseBody,
        ?string $traceId,
        ?string $spanId,
        int|string|null $userId = null,
        ?string $externalId = null,
        int $attempt = 1,
        bool $timedOut = false,
        array $requestHeaders = [],
    ): void {
        // Capture runs when the call returns, so the log is stamped at its end; $at is when it started.
        $at = $at->addMilliseconds((int) round($latencyMs));

        if ($at->greaterThan($this->end)) {
            return;
        }

        // The DTO stamps itself with now(), so the clock is moved to when this call "happened".
        Carbon::setTestNow($at);

        $redactor = $this->redactors->forProvider($provider);
        $maxBytes = (int) config('http_logs.body_max_bytes', 32768);
        $preview = (int) config('http_logs.body_preview_bytes', 4096);
        $json = ['Content-Type' => 'application/json'];

        $this->http[] = HttpLogData::make(
            provider: $provider,
            eventType: $event,
            direction: $direction,
            httpMethod: $method,
            httpUrl: $url,
            latencyMs: (int) round($latencyMs),
            context: HttpLogContext::forEntity($entityType, $entityId, $externalId, $userId, traceId: $traceId, spanId: $spanId),
            request: $redactor->buildPayload($requestHeaders + $json + ['X-Request-Id' => (string) Str::uuid()], $requestBody === [] ? '' : (string) json_encode($requestBody), $maxBytes, $preview),
            response: $timedOut ? RedactedHttpPayload::empty() : $redactor->buildPayload($json, (string) json_encode($responseBody), $maxBytes, $preview),
            httpStatusCode: $status,
            success: $status !== null && $status < 400,
            attempt: $attempt,
            errorClass: $timedOut ? 'Illuminate\Http\Client\ConnectionException' : null,
            errorMessage: $timedOut ? 'cURL error 28: Operation timed out after 30001 milliseconds' : null,
            timedOut: $timedOut,
            source: $source,
        );
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>  $metadata
     */
    private function activity(
        CarbonImmutable $at,
        AuditSource $source,
        string $action,
        string $actorType,
        int|string|null $actorId,
        string $entityType,
        string $entityId,
        array $changes = [],
        array $metadata = [],
        ?string $traceId = null,
        ?string $spanId = null,
        bool $success = true,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        if ($at->greaterThan($this->end)) {
            return;
        }

        Carbon::setTestNow($at);

        // As ActivityLogger::record() does: a sensitive field keeps its {old, new} shape with both values redacted.
        $changes = array_map(
            fn (mixed $change): mixed => $change === '[REDACTED]' ? ['old' => '[REDACTED]', 'new' => '[REDACTED]'] : $change,
            (array) $this->activityRedactor->redactBody($changes),
        );

        $this->activity[] = ActivityLogData::make(
            action: $action,
            context: ActivityLogContext::forActor($actorType, $actorId, $entityType, $entityId, traceId: $traceId, spanId: $spanId),
            changes: $changes,
            metadata: (array) $this->activityRedactor->redactBody($metadata),
            success: $success,
            errorClass: $errorClass,
            errorMessage: $errorMessage,
            source: $source,
        );
    }

    // ── Span shorthands: [type, name, ms, detail, outcome] ──────────────────

    /** @return array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>} */
    private function query(string $operation, string $statement, float $medianMs): array
    {
        return [MetricData::TYPE_DB_QUERY, "{$operation} mysql", $this->ms($medianMs), ['db' => $this->statement($operation, $statement)]];
    }

    /** @return array<string, string> */
    private function statement(string $operation, string $statement): array
    {
        return ['connection' => 'mysql', 'driver' => 'mysql', 'operation' => $operation, 'statement' => $statement, 'fingerprint' => hash('sha256', $statement)];
    }

    /** @return array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>} */
    private function cache(string $operation, string $result): array
    {
        return [MetricData::TYPE_CACHE_OPERATION, "cache.{$operation} redis", $this->ms(0.7), ['cache' => ['operation' => $operation, 'store' => 'redis', 'result' => $result]]];
    }

    /** @return array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>, 4: string} */
    private function outbound(string $method, string $host, string $path, float $ms, ?int $status): array
    {
        return [
            MetricData::TYPE_HTTP_CLIENT, "{$method} {$host}{$path}", $ms,
            ['http' => ['method' => $method, 'host' => $host, 'path' => $path, 'status_code' => $status]],
            $status !== null && $status < 500 ? MetricData::OUTCOME_SUCCESS : MetricData::OUTCOME_FAILURE,
        ];
    }

    /** @return array{0: string, 1: string, 2: float, 3: array<string, array<string, mixed>>} */
    private function publish(string $job, string $queue): array
    {
        return [MetricData::TYPE_QUEUE_PUBLISH, $job, $this->ms(1.1), ['queue' => ['connection' => 'redis', 'name' => $queue, 'job' => $job]]];
    }

    private function source(string $service, string $type, ?string $name = null, ?string $action = null): AuditSource
    {
        return new AuditSource($service, self::ENVIRONMENT, new ExecutionOrigin($type, $name, $action));
    }

    private function stamp(CarbonImmutable $at): string
    {
        return $at->utc()->toIso8601ZuluString('millisecond');
    }

    // ── Storage ─────────────────────────────────────────────────────────────

    private function purge(): int
    {
        $deleted = 0;

        foreach (['http_logs.index_alias', 'activity_logs.index_alias', 'elastic_audit_metrics.index_alias', 'elastic_audit_metrics.profiles.index_alias'] as $key) {
            $deleted += (int) ($this->client->deleteByQuery([
                'index' => (string) config($key),
                'conflicts' => 'proceed',
                'refresh' => true,
                'body' => ['query' => ['terms' => ['service.name' => self::SERVICES]]],
            ])['deleted'] ?? 0);
        }

        return $deleted;
    }

    /**
     * @param  string|null  $dueBy  Write only documents stamped at or before this time and keep the rest
     *                              waiting; null writes whatever a full buffer holds.
     */
    private function flush(bool $force = false, ?string $dueBy = null): void
    {
        $force = $force || $dueBy !== null;

        if ($force || count($this->http) >= self::FLUSH_AT) {
            $this->written['HTTP logs'] += $this->write($this->http, $this->httpIndexer->bulk(...), $dueBy);
        }

        if ($force || count($this->activity) >= self::FLUSH_AT) {
            $this->written['Activity events'] += $this->write($this->activity, $this->activityIndexer->bulk(...), $dueBy);
        }

        if ($force || count($this->metrics) >= self::FLUSH_AT) {
            $this->written['Transactions and spans'] += $this->write($this->metrics, $this->metricsIndexer->bulk(...), $dueBy);
        }

        if ($force || count($this->profiles) >= 50) {
            // The profile indexer has no bulk call.
            $this->written['Profiles'] += $this->write($this->profiles, fn (array $profiles) => array_map($this->profileIndexer->index(...), $profiles), $dueBy);
        }
    }

    /**
     * @param  list<HttpLogData|ActivityLogData|MetricData|ProfileData>  $buffer
     * @param  callable(list<object>): mixed  $send
     */
    private function write(array &$buffer, callable $send, ?string $dueBy): int
    {
        // Every document carries the same millisecond UTC format, so the strings compare as times do.
        $due = $dueBy === null ? $buffer : array_values(array_filter($buffer, fn (object $document): bool => $document->timestamp <= $dueBy));
        $buffer = $dueBy === null ? [] : array_values(array_filter($buffer, fn (object $document): bool => $document->timestamp > $dueBy));

        foreach (array_chunk($due, 1000) as $chunk) {
            $send($chunk);
        }

        return count($due);
    }

    // ── Randomness ──────────────────────────────────────────────────────────

    /** Share of peak traffic for this hour: a daytime curve, quieter weekends, and slow growth across the window. */
    private function load(CarbonImmutable $hour, CarbonImmutable $start): float
    {
        $day = $hour->hour >= 6 && $hour->hour < 22 ? 0.18 + 0.82 * sin(M_PI * ($hour->hour - 6) / 16) ** 1.3 : 0.18;
        $progress = $start->diffInHours($hour) / max(1, $start->diffInHours($this->end));

        return $day * ($hour->isWeekend() ? 0.62 : 1.0) * (0.85 + 0.3 * $progress);
    }

    private function each(int $times, callable $callback): void
    {
        for ($i = 0; $i < $times; $i++) {
            $callback();
        }
    }

    private function rnd(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private function chance(float $probability): bool
    {
        return $this->rnd() < $probability;
    }

    private function gauss(): float
    {
        return sqrt(-2 * log(max($this->rnd(), 1e-9))) * cos(2 * M_PI * $this->rnd());
    }

    /** A count scattered around a mean, the way arrivals per hour are. */
    private function howMany(float $mean): int
    {
        return max(0, (int) round($mean + sqrt($mean) * $this->gauss()));
    }

    /** A duration with a long right tail, like real latency. */
    private function ms(float $median, float $spread = 0.35): float
    {
        return round($median * exp($spread * $this->gauss()), 3);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }
}
