<?php

namespace App\Http\Controllers;

use App\Models\Hold;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
class SaleController extends Controller
{
    const HOLD_DURATION_SECONDS = 120; // 2 minutes

    /**
     * 1. Product Endpoint: Returns basic fields and accurate available stock.
     * Must stay fast under burst traffic.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function getProduct(int $id)
    {
        // Use a high-TTL cache key for fast reading of the product.
        // The available_stock attribute is computationally light and correct.
        $product = Cache::remember("product:{$id}", 60, function () use ($id) {
            $product = Product::find($id);
            if (!$product) {
                return null;
            }
            // Add the dynamic attribute to the cached product instance
            return $product;
        });

        if (!$product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'price' => $product->price,
            
            'available_stock' => $product->stock,
            'cache_hit' => Cache::has("product:{$id}") ? true : false,
        ]);
    }

    /**
     * 2. Create Hold: Creates a temporary reservation (~2 minutes).
     * Uses pessimistic locking to ensure atomic stock deduction.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function createHold(Request $request)
    {
             $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()
            ], 422);
        }

        $data = $validator->validated();
                $startTime = microtime(true);

        try {

        $hold = DB::transaction(function () use ($data) {
            $product = Product::lockForUpdate()->find($data['product_id']);

            // 1. Check Availability (Atomic & Correct)
            if ($product->stock < $data['qty']) {
                throw ValidationException::withMessages([
                    'qty' => ['Not enough stock available. Remaining: ' . $product->stock],
                ]);
            }

            // 2. Create the Hold (Reservation)
            $expiresAt = now()->addSeconds(self::HOLD_DURATION_SECONDS);

            $hold = Hold::create([
                'product_id' => $product->id,
                'qty' => $data['qty'],
                'expires_at' => $expiresAt,
                'status' => 'active',
            ]);
            $product->stock -= $data['qty'];
            $product->save();

            // Clear the product cache so the next GET request computes the new available stock.
            Cache::forget("product:{$product->id}");

            return $hold;
        });
     $durationMs = round((microtime(true) - $startTime) * 1000);

            // Log successful transaction and latency (flashsale.hold.latency)
            $logData = [
                'type' => 'hold_created',
                'hold_id' => $hold->id,
                'product_id' => $data['product_id'],
                'qty' => $data['qty'],
                'duration_ms' => $durationMs,
            ];
            Log::info('Hold successfully created.', $logData);

            // Warning for potential contention (e.g., if transaction took too long)
            if ($durationMs > 500) {
                Log::warning('High contention detected during hold creation.', $logData);
            }
        return response()->json([
            'hold_id' => $hold->id,
            'qty' => $hold->qty,
            'expires_at' => $hold->expires_at->toDateTimeString(),
            'message' => 'Stock successfully reserved.',
        ], 201);
    
        } catch (ValidationException $e){

          // Log overselling attempt (flashsale.hold.status: fail_oversell)
            Log::warning('Oversell attempt blocked.', [
                'type' => 'fail_oversell',
                'product_id' => $data['product_id'],
                'qty' => $data['qty'],
                'message' => $e->getMessage(),
            ]);
            throw $e;
        } catch (Throwable $e) {
            // Log generic database/locking errors (flashsale.hold.status: fail_db_lock)
            Log::error('Hold creation failed due to database error.', [
                'type' => 'fail_db_lock',
                'product_id' => $productId,
                'qty' => $qty,
                'error' => $e->getMessage(),
            ]);
            // Re-throw generic exception as internal server error
            return response()->json(['message' => 'Internal server error during reservation.'], 500);
        }
    }

    /**
     * 3. Create Order: Converts a valid, unexpired hold into a final order.
     * Each hold can be used once.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function createOrder(Request $request)
    {
            $validator = Validator::make($request->all(), [
            'hold_id' => 'required|exists:holds,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()
            ], 422);
        }

        $data = $validator->validated();
        
    
        $order = DB::transaction(function () use ($data) {
            // Lock the hold to ensure it hasn't been used or is currently being processed.
            $hold = Hold::lockForUpdate()->find($data['hold_id']);
            
            if (!$hold || !$hold->isActive()) {
                /*-throw ValidationException::withMessages([
                    'hold_id' => ['The reservation is invalid, expired, or already consumed.'],
                ]);*/
                return ['error' => 'Reservation is invalid, expired, or already consumed.'];
            }
            
            // Check if an order already exists for this hold (should be caught by unique index, but safe to check)
            if (Order::where('hold_id', $hold->id)->exists()) {
                /*throw ValidationException::withMessages([
                    'hold_id' => ['This hold has already been used to create an order.'],
                ]);*/
                return ['error' => 'This hold has already been used to create an order.'];
            }

            $product = Product::find($hold->product_id);

            // 1. Create the Order
            $order = Order::create([
                'hold_id' => $hold->id,
                'product_id' => $product->id,
                
                'qty' => $hold->qty, // Store the quantity for easier reconciliation
                'total_price' => $product->price * $hold->qty,
                'status' => 'pending', // Awaiting payment webhook
            ]);

            // 2. Mark the Hold as Consumed
            $hold->status = 'consumed';
            $hold->save();

            // Clear the product cache
            Cache::forget("product:{$product->id}");

            return $order;
        });
        if(isset($order['error'])) {
            return response()->json(['error' => $order['error']], 422);
        }
              Log::info('Order successfully created.', [
            'type' => 'order_created',
            'order_id' => $order->id,
            'hold_id' => $order->hold_id,
        ]);

        return response()->json([
            'order_id' => $order->id,
            'total_price' => $order->total_price,
            'status' => $order->status,
            'webhook_id' => $order->processed_webhook_id,
            'message' => 'Order created and awaiting payment.',
        ], 201);
    }

    /**
     * 4. Payment Webhook: Idempotent & Out-of-Order Safe.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handlePaymentWebhook(Request $request)
    {
        Log::info('Webhook received.', $request->all());
        
        $validator = Validator::make($request->all(),[
            'order_id' => 'required|exists:orders,id',
            'status' => 'required|in:success,failure',
            // Idempotency key from the payment gateway (must be unique)
            'webhook_key' => 'required|string|max:100|unique:orders,processed_webhook_id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()
            ], 422);
        }
        
        $data = $validator->validated();
        $orderId = $data['order_id'];
        $webhookKey = $data['webhook_key'];
        $newStatus = ($data['status'] === 'success') ? 'paid' : 'canceled';
        try {

        $result = DB::transaction(function () use ($orderId, $newStatus, $webhookKey) {
            // Lock the order to prevent concurrent updates from duplicate webhooks
            $order = Order::lockForUpdate()->find($orderId);

            // If the order is already in a final state, skip processing but return success.
            // This is the core of idempotency and out-of-order safety.
            if (in_array($order->status, ['paid', 'canceled'])) {
                return ['status' => 'skipped', 'message' => 'Order already processed.'];
            }

            // If success, update to 'paid'.
            if ($newStatus === 'paid') {
                $order->status = 'paid';
                $order->processed_webhook_id = $webhookKey;
                $order->save();
                // Stock is already reserved by the hold/order, no action needed on Product.
                return ['status' => 'processed', 'message' => 'Payment successful. Order marked as paid.'];
            }

            // If failure, update to 'canceled' and release stock.
            if ($newStatus === 'canceled') {
                $order->status = 'canceled';
                $order->processed_webhook_id = $webhookKey;
                $order->save();

                // 1. Release the stock by making the hold inactive/expired/canceled
                $hold = $order->hold;
                if ($hold) {
                    $hold->status = 'expired'; 
                    $hold->product->stock += $hold->quantity;
                    $hold->product->save();
                    // Using 'expired' status for cleanup consistency
                    $hold->save();
                }

                // 2. Clear the product cache so the available stock updates immediately.
                Cache::forget("product:{$order->product_id}");

                return ['status' => 'processed', 'message' => 'Payment failed. Order canceled and stock released.'];
            }
        });

        return response()->json($result);
    } catch (QueryException $e) {
            // Catch the unique constraint violation error on `processed_webhook_id`
            // SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry...
            if (str_contains($e->getMessage(), 'processed_webhook_id')) {
                 // Log deduplication via unique index (flashsale.webhook.deduped)
                Log::info('Webhook skipped: Deduplicated by unique key constraint.', [
                    'type' => 'webhook_deduped_key',
                    'order_id' => $orderId ?? 'N/A',
                    'webhook_key' => $webhookKey ?? 'N/A',
                ]);
                // Return success to the provider, indicating we handled the transaction.
                return response()->json(['status' => 'skipped', 'message' => 'Transaction already recorded (Idempotency Key used).']);
            }
            // Re-throw other query exceptions
            Log::error('Webhook database error.', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Internal server error.'], 500);

        } catch (Throwable $e) {
            // Log any other unhandled errors
            Log::error('Unhandled webhook error.', ['error' => $e->getMessage(), 'request' => $request->all()]);
            return response()->json(['message' => 'Internal server error.'], 500);
        }
    }
}