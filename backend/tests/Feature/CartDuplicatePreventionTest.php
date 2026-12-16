<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Combo;
use App\Models\Salon;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceProvider;
use App\Models\ServiceTemplate;
use App\Models\SubscriptionPlan;
use App\Models\SalonSubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CartDuplicatePreventionTest extends TestCase
{
    use DatabaseTransactions;
    use \Tests\Feature\Concerns\ActivatesSalons;

    private User $customer;
    private Salon $salon;
    private Service $serviceA;
    private Service $serviceB;
    private Combo $combo;

    protected function setUp(): void
    {
        parent::setUp();

        $unique = substr(bin2hex(random_bytes(6)), 0, 10);

        $this->customer = User::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => "Customer {$unique}",
            'phone' => '98' . substr((string) crc32($unique), 0, 8),
            'password_hash' => bcrypt('password'),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $admin = User::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => "Admin {$unique}",
            'phone' => '97' . substr((string) crc32($unique), 0, 8),
            'password_hash' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->salon = Salon::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'admin_id' => $admin->id,
            'name' => "Salon {$unique}",
            'slug' => "salon-{$unique}",
            'address' => '123 Test Street',
            'submitted_by' => $admin->id,
            'status' => 'active',
        ]);
        $this->activateSalon($this->salon);

        $category = ServiceCategory::firstOrCreate(
            ['name' => 'Hair Care'],
            ['id' => (string) \Illuminate\Support\Str::uuid(), 'is_active' => true]
        );

        $templateA = ServiceTemplate::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => "Haircut {$unique}",
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        $templateB = ServiceTemplate::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => "Shampoo {$unique}",
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        $this->serviceA = Service::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'salon_id' => $this->salon->id,
            'template_id' => $templateA->id,
            'price' => 500.0,
            'advance_percentage' => 20,
            'is_active' => true,
            'display_order' => 1,
        ]);

        $this->serviceB = Service::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'salon_id' => $this->salon->id,
            'template_id' => $templateB->id,
            'price' => 300.0,
            'advance_percentage' => 20,
            'is_active' => true,
            'display_order' => 2,
        ]);

        $this->combo = Combo::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'salon_id' => $this->salon->id,
            'name' => "Combo Pack {$unique}",
            'advance_percentage' => 25,
            'is_active' => true,
        ]);

        $this->combo->services()->attach($this->serviceA->id, ['combo_special_price' => 400.0]);
        $this->combo->services()->attach($this->serviceB->id, ['combo_special_price' => 250.0]);
    }

    private function addFromSecondSalon()
    {
        $other = $this->salon->replicate();
        $other->slug .= '-second';
        $other->save();
        $this->activateSalon($other);
        $service = $this->serviceA->replicate();
        $service->is_active = true;
        $service->salon_id = $other->id;
        $service->save();

        return $this->postJson("/api/customer/salons/{$other->id}/cart/items", ['service_id' => $service->id]);
    }

    public function test_removing_last_service_allows_switching_salons(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $cart = $this->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
            'service_id' => $this->serviceA->id,
        ])->assertOk()->json('cart');
        $this->deleteJson('/api/customer/cart/items/'.$cart['items'][0]['id'])->assertOk();
        $this->getJson('/api/customer/cart')->assertJsonPath('cart', null);
        $next = $this->addFromSecondSalon()->assertOk()->json('cart');
        $this->getJson('/api/customer/cart')->assertJsonPath('cart.id', $next['id'])->assertJsonCount(1, 'cart.items');
        $this->assertDatabaseMissing('carts', ['id' => $cart['id']]);
    }

    public function test_remaining_service_still_requires_confirmation(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $path = "/api/customer/salons/{$this->salon->id}/cart/items";
        $id = $this->postJson($path, ['service_id' => $this->serviceA->id])->json('cart.items.0.id');
        $this->postJson($path, ['service_id' => $this->serviceB->id])->assertOk();
        $this->deleteJson("/api/customer/cart/items/$id")->assertOk();
        $this->addFromSecondSalon()->assertConflict()->assertJsonPath('different_salon', true);
        $this->getJson('/api/customer/cart')->assertJsonPath('cart.items.0.service_id', $this->serviceB->id);
    }

    public function test_old_empty_cart_does_not_block_another_salon(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $empty = Cart::create(['customer_id' => $this->customer->id, 'salon_id' => $this->salon->id, 'status' => 'active']);
        $this->addFromSecondSalon()->assertOk();
        $this->assertDatabaseMissing('carts', ['id' => $empty->id]);
    }

    public function test_retired_service_does_not_block_another_salon(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $this->postJson("/api/customer/salons/{$this->salon->id}/cart/items", ['service_id' => $this->serviceA->id])->assertOk();
        $this->serviceA->update(['is_active' => false]);
        $this->addFromSecondSalon()->assertOk();
    }

    public function test_zero_quantity_removes_last_combo_and_allows_switching(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $id = $this->postJson("/api/customer/salons/{$this->salon->id}/cart/items", ['combo_id' => $this->combo->id])
            ->assertOk()->json('cart.items.0.id');
        $this->patchJson("/api/customer/cart/items/$id", ['quantity' => 0])->assertOk()->assertJsonPath('cart', null);
        $this->addFromSecondSalon()->assertOk();
    }

    public function test_both_clear_routes_release_the_salon_and_remove_combo_lines(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $path = "/api/customer/salons/{$this->salon->id}/cart";
        foreach ([$path, '/api/customer/cart'] as $clearPath) {
            $id = $this->postJson("$path/items", ['combo_id' => $this->combo->id])->assertOk()->json('cart.id');
            $this->deleteJson($clearPath)->assertOk();
            $this->assertDatabaseMissing('cart_items', ['cart_id' => $id]);
            $this->getJson($path)->assertJsonPath('cart', null);
            $this->getJson('/api/customer/cart')->assertJsonPath('cart', null);
        }
        $this->addFromSecondSalon()->assertOk();
    }

    public function test_invalid_service_or_disabled_combo_does_not_create_a_cart(): void
    {
        $this->actingAs($this->customer, 'sanctum');
        $path = "/api/customer/salons/{$this->salon->id}/cart/items";
        $this->serviceA->update(['is_active' => false]);
        $this->combo->update(['is_active' => false]);
        $this->postJson($path, ['service_id' => $this->serviceA->id])->assertUnprocessable();
        $this->postJson($path, ['combo_id' => $this->combo->id])->assertNotFound();
        $this->assertDatabaseMissing('carts', ['customer_id' => $this->customer->id]);
    }

    public function test_first_add_creates_one_cart_line_with_quantity_one(): void
    {
        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ]);

        $response->assertStatus(200);
        $cart = $response->json('cart');

        $this->assertCount(1, $cart['items']);
        $this->assertSame($this->serviceA->id, $cart['items'][0]['service_id']);
        $this->assertEquals(1, $cart['items'][0]['quantity']);

        $dbItem = CartItem::where('service_id', $this->serviceA->id)->first();
        $this->assertNotNull($dbItem);
        $this->assertEquals(1, $dbItem->quantity);
    }

    public function test_repeated_add_of_same_service_is_idempotent_and_does_not_increment_quantity(): void
    {
        // First add
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ])
            ->assertStatus(200);

        // Second add of the same service
        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ]);

        $response->assertStatus(200);
        $cart = $response->json('cart');

        // Must still have exactly 1 line with quantity = 1
        $this->assertCount(1, $cart['items']);
        $this->assertSame($this->serviceA->id, $cart['items'][0]['service_id']);
        $this->assertEquals(1, $cart['items'][0]['quantity']);

        // Database must have only 1 row for this service
        $itemsCount = CartItem::where('service_id', $this->serviceA->id)->count();
        $this->assertEquals(1, $itemsCount);
        $this->assertEquals(1, CartItem::where('service_id', $this->serviceA->id)->first()->quantity);
    }

    public function test_adding_service_with_quantity_greater_than_one_returns_422(): void
    {
        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
                'quantity' => 2,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        // Verify nothing was added
        $this->assertEquals(0, CartItem::where('service_id', $this->serviceA->id)->count());
    }

    public function test_updating_service_item_quantity_beyond_one_returns_422(): void
    {
        // Add service
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ])
            ->assertStatus(200);

        $item = CartItem::where('service_id', $this->serviceA->id)->first();

        // Attempt PATCH with quantity 2
        $response = $this->actingAs($this->customer, 'sanctum')
            ->patchJson("/api/customer/cart/items/{$item->id}", [
                'quantity' => 2,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        // Quantity in DB must remain 1
        $this->assertEquals(1, $item->fresh()->quantity);
    }

    public function test_updating_service_item_quantity_to_zero_removes_the_item(): void
    {
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ])
            ->assertStatus(200);

        $item = CartItem::where('service_id', $this->serviceA->id)->first();

        $response = $this->actingAs($this->customer, 'sanctum')
            ->patchJson("/api/customer/cart/items/{$item->id}", [
                'quantity' => 0,
            ]);

        $response->assertStatus(200);
        $this->assertNull(CartItem::find($item->id));
        $this->assertEmpty($response->json('cart.items'));
    }

    public function test_different_services_can_coexist_each_with_quantity_one(): void
    {
        // Add Service A
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceA->id,
            ])
            ->assertStatus(200);

        // Add Service B
        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'service_id' => $this->serviceB->id,
            ]);

        $response->assertStatus(200);
        $cart = $response->json('cart');

        $this->assertCount(2, $cart['items']);
        $serviceIds = collect($cart['items'])->pluck('service_id')->all();
        $this->assertContains($this->serviceA->id, $serviceIds);
        $this->assertContains($this->serviceB->id, $serviceIds);

        foreach ($cart['items'] as $item) {
            $this->assertEquals(1, $item['quantity']);
        }
    }

    public function test_a_combo_is_also_limited_to_quantity_one(): void
    {
        // Asking for two is refused.
        $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                'combo_id' => $this->combo->id,
                'quantity' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        // Added, then added again: still one line of one.
        foreach ([1, 2] as $_) {
            $this->actingAs($this->customer, 'sanctum')
                ->postJson("/api/customer/salons/{$this->salon->id}/cart/items", [
                    'combo_id' => $this->combo->id,
                ])
                ->assertStatus(200);
        }

        $item = CartItem::where('combo_id', $this->combo->id)->sole();
        $this->assertEquals(1, $item->quantity);

        // Raising it is refused too.
        $this->actingAs($this->customer, 'sanctum')
            ->patchJson("/api/customer/cart/items/{$item->id}", ['quantity' => 3])
            ->assertStatus(422);
        $this->assertEquals(1, $item->fresh()->quantity);
    }

    public function test_database_unique_index_prevents_duplicate_service_lines_in_same_cart(): void
    {
        $cart = Cart::create([
            'customer_id' => $this->customer->id,
            'salon_id' => $this->salon->id,
            'status' => 'active',
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'service_id' => $this->serviceA->id,
            'quantity' => 1,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        // Attempting to insert a duplicate service row directly into DB must throw QueryException
        CartItem::create([
            'cart_id' => $cart->id,
            'service_id' => $this->serviceA->id,
            'quantity' => 1,
        ]);
    }
}
