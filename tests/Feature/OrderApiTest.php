<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_places_an_order_and_prices_lines_from_the_catalog(): void
    {
        $user = User::factory()->create();
        $cheap = Product::factory()->create(['price' => 10.00]);
        $pricey = Product::factory()->create(['price' => 100.00]);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 2,
            'notes' => 'Leave at the door',
            'items' => [
                ['product_id' => $cheap->id, 'quantity' => 3],
                ['product_id' => $pricey->id, 'quantity' => 1],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('priority', 2)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('total', 130)
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.line_total', 30)
            ->assertMatchesDocumentation();

        $this->assertDatabaseHas('orders', ['user_id' => $user->id, 'total' => 130.00]);
        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_it_rejects_an_order_with_an_invalid_currency(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'XYZ',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrorFor('currency');
    }

    public function test_it_rejects_an_order_for_a_missing_product(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'EUR',
            'priority' => 1,
            'items' => [['product_id' => 999999, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrorFor('items.0.product_id');
    }

    public function test_guests_cannot_place_orders(): void
    {
        $this->postJson('/api/orders', [])->assertUnauthorized();
    }

    public function test_placing_an_order_with_a_callback_url_posts_the_order_to_it(): void
    {
        config(['services.order_events.callback_hosts' => ['hooks.example.test']]);
        Http::fake(['hooks.example.test/*' => Http::response(status: 204)]);
        $this->travelTo('2026-08-04 12:00:00');
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 25.00]);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'callback_url' => 'https://hooks.example.test/orders',
        ]);

        $response->assertCreated()
            ->assertJsonPath('total', 50)
            ->assertMatchesDocumentation();

        // The body on the wire, not the PHP array the client was handed.
        [$callback] = Http::recorded()->sole();
        $this->assertSame('POST', $callback->method());
        $this->assertSame('https://hooks.example.test/orders', $callback->url());
        $this->assertSame([
            'id' => $response->json('id'),
            'reference' => $response->json('reference'),
            'status' => 'pending',
            'currency' => 'USD',
            'priority' => 1,
            'total' => '50.00',
            'notes' => null,
            'placed_at' => '2026-08-04T12:00:00.000000Z',
            'created_at' => '2026-08-04T12:00:00.000000Z',
        ], json_decode($callback->body(), true));
    }

    public function test_placing_an_order_without_a_callback_url_sends_no_request(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        Http::assertNothingSent();
    }

    /**
     * @param  array<int, string>  $allowedHosts
     */
    #[DataProvider('rejectedCallbackUrls')]
    public function test_returns_422_and_places_no_order_when_the_callback_url_is_not_allowed(array $allowedHosts, string $callbackUrl): void
    {
        config(['services.order_events.callback_hosts' => $allowedHosts]);
        Http::fake();
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'callback_url' => $callbackUrl,
        ])->assertUnprocessable()->assertJsonValidationErrorFor('callback_url');

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{array<int, string>, string}>
     */
    public static function rejectedCallbackUrls(): array
    {
        return [
            'no host is allow-listed' => [[], 'https://hooks.example.test/orders'],
            'host outside the allow-list' => [['hooks.example.test'], 'https://attacker.example.test/orders'],
            'plain http on an allowed host' => [['hooks.example.test'], 'http://hooks.example.test/orders'],
            'allowed host as a prefix of another host' => [['hooks.example.test'], 'https://hooks.example.test.attacker.example/orders'],
            'allowed host in the userinfo' => [['hooks.example.test'], 'https://hooks.example.test@attacker.example.test/orders'],
            'credentials before an allowed host' => [['hooks.example.test'], 'https://user:secret@hooks.example.test/orders'],
        ];
    }

    public function test_an_unreachable_callback_receiver_does_not_fail_the_order(): void
    {
        config(['services.order_events.callback_hosts' => ['hooks.example.test']]);
        Http::fake(['hooks.example.test/*' => Http::failedConnection()]);
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'callback_url' => 'https://hooks.example.test/orders',
        ])->assertCreated();

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_it_lists_and_filters_a_users_orders(): void
    {
        $user = User::factory()->create();
        Order::factory()->for($user)->create(['status' => OrderStatus::Paid]);
        Order::factory()->for($user)->create(['status' => OrderStatus::Cancelled]);
        Order::factory()->create(['status' => OrderStatus::Paid]); // another user

        $this->actingAs($user)->getJson('/api/orders?status=paid')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'paid');
    }

    public function test_it_queries_orders_with_structured_body_criteria(): void
    {
        $user = User::factory()->create();
        Order::factory()->for($user)->create(['status' => OrderStatus::Paid]);
        Order::factory()->for($user)->create(['status' => OrderStatus::Cancelled]);
        Order::factory()->create(['status' => OrderStatus::Paid]);

        $this->actingAs($user)->json('QUERY', '/api/orders', ['status' => 'paid'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'paid');
    }

    public function test_guests_cannot_query_orders(): void
    {
        $this->json('QUERY', '/api/orders', ['status' => 'paid'])
            ->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('singleOrderEndpoints')]
    public function test_returns_403_and_changes_nothing_when_the_order_belongs_to_another_user(string $method, string $path, array $payload): void
    {
        config(['services.order_events.webhook_url' => 'https://hooks.example.test/events']);
        Http::fake();
        $order = Order::factory()->create(['status' => OrderStatus::Pending]);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->json($method, "/api/orders/{$order->id}{$path}", $payload)
            ->assertForbidden();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
        $this->assertDatabaseCount('shipments', 0);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function singleOrderEndpoints(): array
    {
        $shipment = [
            'tracking_number' => 'AB123456789CD',
            'carrier' => 'fedex',
            'weight_grams' => '1500',
            'declared_value' => '199.99',
            'parcel_count' => 2,
            'origin_ip' => '10.0.0.1',
        ];

        return [
            'show' => ['GET', '', []],
            'update' => ['PUT', '', ['status' => 'shipped']],
            'delete' => ['DELETE', '', []],
            'cancel' => ['POST', '/cancel', []],
            'ship' => ['POST', '/ship', $shipment],
            // Authorization must be decided before the payload is validated.
            'ship with an invalid payload' => ['POST', '/ship', []],
            'show the shipment' => ['GET', '/shipment', []],
            'reconcile' => ['POST', '/reconcile', []],
        ];
    }

    public function test_it_shows_an_order_with_its_lines(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create();
        $order->items()->create([
            'product_id' => Product::factory()->create(['price' => 25])->id,
            'quantity' => 2,
            'unit_price' => 25,
        ]);

        $this->actingAs($user)->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('id', $order->id)
            ->assertJsonPath('items.0.line_total', 50);
    }

    public function test_it_updates_an_order_status(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create(['status' => OrderStatus::Pending]);

        $this->actingAs($user)->putJson("/api/orders/{$order->id}", [
            'status' => 'shipped',
            'priority' => 3,
            'notes' => 'Express shipment',
        ])->assertOk()->assertJsonPath('status', 'shipped')->assertJsonPath('priority', 3);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'shipped']);
    }

    public function test_it_cancels_an_order_via_the_deprecated_endpoint(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create(['status' => OrderStatus::Pending]);

        $this->actingAs($user)->postJson("/api/orders/{$order->id}/cancel")
            ->assertOk()
            ->assertJsonPath('cancelled', true)
            ->assertJsonPath('status', 'cancelled');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
    }

    public function test_it_deletes_an_order(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create();

        $this->actingAs($user)->deleteJson("/api/orders/{$order->id}")->assertNoContent();

        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }

    public function test_it_stores_an_optional_gift_message_when_present(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 20]);

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'GBP',
            'priority' => 1,
            'gift_message' => 'Happy birthday!',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('gift_message', 'Happy birthday!');

        $this->assertDatabaseHas('orders', ['gift_message' => 'Happy birthday!']);
    }

    public function test_the_gift_message_is_null_when_omitted(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 20]);

        $this->actingAs($user)->postJson('/api/orders', [
            'currency' => 'USD',
            'priority' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('gift_message', null);
    }

    public function test_it_ships_an_order_and_returns_the_bare_shipment_model(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create(['status' => OrderStatus::Paid]);

        $this->actingAs($user)->post("/api/orders/{$order->id}/ship", [
            'tracking_number' => 'AB123456789CD',
            'carrier' => 'fedex',
            'weight_grams' => '1500',
            'declared_value' => '199.99',
            'parcel_count' => 2,
            'origin_ip' => '10.0.0.1',
            'label' => UploadedFile::fake()->image('label.jpg'),
        ])->assertCreated()
            ->assertJsonPath('tracking_number', 'AB123456789CD')
            ->assertJsonPath('weight_grams', 1500)
            ->assertJsonPath('parcel_count', 2)
            ->assertMatchesDocumentation();

        $this->assertDatabaseHas('shipments', ['order_id' => $order->id, 'carrier' => 'fedex']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'shipped']);
    }

    public function test_shipping_an_order_posts_the_order_shipped_webhook(): void
    {
        config(['services.order_events.webhook_url' => 'https://hooks.example.test/events']);
        Http::fake(['hooks.example.test/*' => Http::response(status: 204)]);
        $this->travelTo('2026-08-04 12:00:00');
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create(['reference' => 'ORD-WEBHOOK001']);

        $this->actingAs($user)->postJson("/api/orders/{$order->id}/ship", [
            'tracking_number' => 'AB123456789CD',
            'carrier' => 'fedex',
            'weight_grams' => '1500',
            'declared_value' => '199.99',
            'parcel_count' => 2,
            'origin_ip' => '10.0.0.1',
        ])->assertCreated();

        [$webhook] = Http::recorded()->sole();
        $this->assertSame('POST', $webhook->method());
        $this->assertSame('https://hooks.example.test/events', $webhook->url());
        $this->assertSame([
            'event' => 'order.shipped',
            'order_id' => $order->id,
            'reference' => 'ORD-WEBHOOK001',
            'tracking_number' => 'AB123456789CD',
            'carrier' => 'fedex',
            'shipped_at' => '2026-08-04T12:00:00.000000Z',
        ], json_decode($webhook->body(), true));
    }

    public function test_shipping_an_order_sends_no_webhook_when_no_url_is_configured(): void
    {
        config(['services.order_events.webhook_url' => null]);
        Http::fake();
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create();

        $this->actingAs($user)->postJson("/api/orders/{$order->id}/ship", [
            'tracking_number' => 'AB123456789CD',
            'carrier' => 'fedex',
            'weight_grams' => '1500',
            'declared_value' => '199.99',
            'parcel_count' => 2,
            'origin_ip' => '10.0.0.1',
        ])->assertCreated();

        Http::assertNothingSent();
    }

    public function test_it_rejects_a_shipment_with_an_invalid_tracking_number_or_ip(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create();

        $this->actingAs($user)->postJson("/api/orders/{$order->id}/ship", [
            'tracking_number' => 'not-a-tracking-number',
            'carrier' => 'fedex',
            'weight_grams' => '1500',
            'declared_value' => '199.99',
            'parcel_count' => 2,
            'origin_ip' => '999.999.999.999',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['tracking_number', 'origin_ip']);
    }

    public function test_it_shows_an_order_shipment(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->for($user)->create();
        Shipment::factory()->for($order)->create(['tracking_number' => 'ZZ000000000ZZ']);

        $this->actingAs($user)->getJson("/api/orders/{$order->id}/shipment")
            ->assertOk()
            ->assertJsonPath('tracking_number', 'ZZ000000000ZZ')
            ->assertMatchesDocumentation();
    }

    public function test_it_imports_orders_from_an_uploaded_file(): void
    {
        $user = User::factory()->create();
        $file = UploadedFile::fake()->createWithContent(
            'orders.csv',
            "name,price\nWidget,9.99\nGadget,19.99\n"
        );

        $this->actingAs($user)->post('/api/orders/import', [
            'file' => $file,
            'source' => 'shopify',
            'effective_date' => '2026-06-25',
            'dry_run' => true,
        ])->assertStatus(202)
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('rows', 2)
            ->assertJsonPath('dry_run', true)
            ->assertMatchesDocumentation();
    }
}
