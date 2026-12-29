<?php

namespace Tests\Feature\Policies;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The permission matrix for a single order, asserted through the gate so the
 * policy's auto-discovery for the Order model is covered too.
 */
class OrderPolicyTest extends TestCase
{
    #[DataProvider('abilities')]
    public function test_allows_the_owner_of_the_order(string $ability): void
    {
        $owner = User::factory()->make(['id' => 1]);
        $order = Order::factory()->make(['user_id' => 1]);

        $this->assertTrue(Gate::forUser($owner)->allows($ability, $order));
    }

    #[DataProvider('abilities')]
    public function test_denies_a_user_who_does_not_own_the_order(string $ability): void
    {
        $intruder = User::factory()->make(['id' => 2]);
        $order = Order::factory()->make(['user_id' => 1]);

        $this->assertFalse(Gate::forUser($intruder)->allows($ability, $order));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function abilities(): array
    {
        return [
            'view' => ['view'],
            'update' => ['update'],
            'delete' => ['delete'],
        ];
    }
}
