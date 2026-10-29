<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seed_creates_users_and_usd_products(): void
    {
        $this->seed();

        $this->assertDatabaseHas('users', [
            'email' => 'demo@example.com',
        ]);

        $this->assertDatabaseHas('users', [
            'email' => 'admin@example.com',
        ]);

        $this->assertDatabaseHas('products', [
            'name' => 'Field notebook',
            'price_cents' => 2499,
            'currency' => 'USD',
            'is_active' => true,
        ]);
    }

    public function test_ordinary_demo_user_cannot_open_horizon(): void
    {
        $this->seed();

        $user = User::query()->where('email', 'demo@example.com')->firstOrFail();

        $this->actingAs($user)->get('/horizon')->assertForbidden();
    }

    public function test_seeded_administrator_can_open_horizon(): void
    {
        $this->seed();

        $administrator = User::query()->where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($administrator)->get('/horizon')->assertOk();
    }
}
