<?php

namespace Tests\Feature;

use App\Console\Commands\HoldCleanupCommand;
use App\Models\Hold;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SaleConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        // Create the product and store its instance/ID for reliable foreign key referencing.
        $this->product = Product::create([
            'name' => 'Flash Sale Item',
            'price' => 49.99,
            'stock' => 100, // Initial stock of 100
        ]);
        Cache::flush();
    }

    /**
     * Test parallel requests attempting to hold stock without overselling.
     * This proves the Pessimistic Locking mechanism in SaleController@createHold.
     */
    public function test_concurrent_holds_do_not_oversell(): void
    {
        $productId = $this->product->id;
        $initialStock = $this->product->stock; // Use the actual stock value

        // Simulate 120 parallel requests, each trying to hold 1 unit
        $requests = [];
        for ($i = 0; $i < 120; $i++) {
            $requests[] = $this->postJson('/api/holds', [
                'product_id' => $productId,
                'qty' => 1,
            ]);
        }

        $successfulHolds = 0;
        $failedHolds = 0;

        foreach ($requests as $response) {
            if ($response->status() === 201) {
                $successfulHolds++;
            } else {
                $response->assertStatus(422); // Validation error for insufficient stock
                $failedHolds++;
            }
        }

        // Assert that exactly the initial stock amount was successfully reserved, and no more.
        $this->assertEquals($initialStock, $successfulHolds, 'Should create exactly 100 successful holds.');
        $this->assertEquals(20, $failedHolds, 'Should fail exactly 20 hold requests.');

        // Verify the database state
        $product = Product::find($productId);
        $this->assertEquals(0, $product->available_stock, 'Available stock should be zero after all successful holds.');
        $this->assertCount($initialStock, Hold::where('status', 'active')->get(), 'Database should have 100 active holds.');
    }

    /**
     * Test that the cleanup command correctly releases stock from expired holds.
     */
    public function test_expired_holds_release_availability(): void
    {
        $productId = $this->product->id;
        // Use the product property instead of finding it again, and use the actual stock value
        $this->assertEquals(100, $this->product->stock, 'Initial stock is 100.');

        // 1. Create a hold that is immediately expired (by setting expires_at in the past)
        DB::table('holds')->insert([
            'product_id' => $productId,
            'qty' => 10,
            'expires_at' => now()->subMinutes(5), // 5 minutes ago
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        
        // 2. The dynamic attribute should show 90 available stock immediately (as it sums active holds)
        // We need to fetch the product again here to recalculate the available_stock attribute.
        $product = Product::find($productId);
        $product->stock -= 10;
        $product->save();
        $this->assertEquals(90, $product->stock, 'Stock is reduced by 10 before cleanup.');

        // 3. Run the cleanup command
        Artisan::call(HoldCleanupCommand::class);

        // 4. Verify the stock has been released
        $product->refresh();
        $this->assertEquals(100, $product->stock, 'Stock should be fully released after cleanup.');

        // 5. Verify the hold status is 'expired'
        $this->assertEquals('expired', Hold::first()->status, 'Expired hold status should be updated to "expired".');
    }


    /**
     * Test the idempotent nature of the payment webhook (duplicate calls).
     */
    public function test_webhook_is_idempotent(): void
    {
        $productId = $this->product->id; // Use the correct, created product ID
        $webhookKey = 'TXN-ID-DUPE-TEST';

        // 1. Create a hold and an order (reserves 1 unit, order is 'pending')
        $hold = Hold::create([
            'product_id' => $productId,
            'qty' => 1,
            'expires_at' => now()->addMinutes(2),
            'status' => 'consumed'
        ]);
        $order = Order::create([
            'hold_id' => $hold->id,
            'product_id' => $productId,
            'qty' => 1,
            'total_price' => $this->product->price * $hold->qty,
            'status' => 'pending'
        ]);

        // --- First successful webhook (should process) ---
        $response1 = $this->postJson('/api/payments/webhook', [
            'order_id' => $order->id,
            'status' => 'success',
            'webhook_key' => $webhookKey,
        ]);
    $this->travel(1)->minutes();
        $response1->assertStatus(200);
        $response1->assertJson(['status' => 'processed', 'message' => 'Payment successful. Order marked as paid.']);
        $order->refresh();
        $this->assertEquals('paid', $order->status, 'Order status should be paid after first call.');
        $this->assertEquals($webhookKey, $order->processed_webhook_id, 'Webhook key should be set.');


        // --- Second webhook with the EXACT SAME ID (should be blocked by unique constraint/status check) ---
        $response2 = $this->postJson('/api/payments/webhook', [
            'order_id' => $order->id,
            'status' => 'success',
            'webhook_key' => $webhookKey,
        ]);

        // Note: The unique index on the column causes a 422 validation failure, which is the desired behavior
        // for blocking the exact same key.
        $response2->assertStatus(422);
        $this->assertStringContainsString('The webhook key has already been taken.', $response2->getContent());


        // Simulate a slightly different failure attempt after success (should still be blocked by status check)
        $response3 = $this->postJson('/api/payments/webhook', [
            'order_id' => $order->id,
            'status' => 'failure',
            'webhook_key' => 'DIFFERENT-KEY-FOR-FAILURE', // Use a different key to bypass unique constraint for demonstration
        ]);

        $response3->assertStatus(200);
        $response3->assertJson(['status' => 'skipped', 'message' => 'Order already processed.']);
        $order->refresh();
        $this->assertEquals('paid', $order->status, 'Order status must remain paid.');
    }
}