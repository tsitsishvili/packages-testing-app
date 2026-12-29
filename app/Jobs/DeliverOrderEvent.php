<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Delivers an order event to an API consumer: the `orderPlaced` callback or the
 * `order.shipped` webhook documented on OrderController.
 *
 * Delivery is one best-effort POST. A failure is logged and never retried, so a
 * slow or broken receiver cannot fail the order operation that announced the
 * event (the job runs inline under the `sync` queue). Redirects are not
 * followed: the destination was validated or configured, a redirect target was
 * not.
 *
 * This is a request to the API's own consumer rather than to a third-party
 * provider, so it uses the plain HTTP client instead of an audited
 * `HttpLog::make()` client.
 */
class DeliverOrderEvent implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $url,
        public array $payload,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $host = parse_url($this->url, PHP_URL_HOST);

        try {
            $response = Http::timeout(5)
                ->withoutRedirecting()
                ->post($this->url, $this->payload);
        } catch (ConnectionException) {
            Log::warning('Order event delivery failed: the receiver is unreachable.', ['host' => $host]);

            return;
        }

        if ($response->failed()) {
            Log::warning('Order event delivery was rejected by the receiver.', [
                'host' => $host,
                'status' => $response->status(),
            ]);
        }
    }
}
