<?php

namespace App\Jobs;

use App\Models\Hold;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use Throwable;

class ProcessPaymentWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;

    /**
     * The number of times the job may be attempted.
     * We set a maximum of 3 retries for this critical job.
     *
     * @var int
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     * Retries are delayed by 5s, then 15s, then 60s.
     *
     * @var array
     */
    public array $backoff = [5, 15, 60];

    /**
     * Create a new job instance.
     *
     * @param array $data The validated request data from the webhook.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $orderId = $this->data['order_id'];
        $webhookKey = $this->data['webhook_key'];
        $newStatus = ($this->data['status'] === 'success') ? 'paid' : 'canceled';

        try {
            DB::transaction(function () use ($orderId, $newStatus, $webhookKey) {
                // Lock the order to prevent concurrent updates from duplicate webhooks
                $order = Order::lockForUpdate()->find($orderId);

                // If the order is already in a final state, skip processing.
                if (in_array($order->status, ['paid', 'canceled'])) {
                    // Log deduplication via status check (flashsale.webhook.deduped)
                    Log::info('Webhook skipped: Order already processed.', [
                        'type' => 'webhook_deduped_status',
                        'order_id' => $orderId,
                        'webhook_key' => $webhookKey,
                        'current_status' => $order->status,
                    ]);
                    return;
                }

                // If success, update to 'paid'.
                if ($newStatus === 'paid') {
                    $order->status = 'paid';
                    $order->processed_webhook_id = $webhookKey;
                    $order->save();

                    // Log successful payment (flashsale.webhook.status: paid)
                    Log::info('Payment successful. Order updated.', [
                        'type' => 'webhook_processed',
                        'order_id' => $orderId,
                        'webhook_key' => $webhookKey,
                        'final_status' => 'paid',
                    ]);
                    return;
                }

                // If failure, update to 'canceled' and release stock.
                if ($newStatus === 'canceled') {
                    $order->status = 'canceled';
                    $order->processed_webhook_id = $webhookKey;
                    $order->save();

                    // 1. Release the stock by making the hold inactive/expired/canceled
                    $hold = $order->hold;
                    if ($hold) {
                        $hold->status = 'expired'; // Using 'expired' status for cleanup consistency
                        $hold->save();
                    }

                    // 2. Clear the product cache so the available stock updates immediately.
                    Cache::forget("product:{$order->product_id}");

                    // Log canceled payment and stock release (flashsale.webhook.status: canceled)
                    Log::warning('Payment failed. Order canceled and stock released.', [
                        'type' => 'webhook_processed',
                        'order_id' => $orderId,
                        'webhook_key' => $webhookKey,
                        'final_status' => 'canceled',
                    ]);
                    return;
                }
            });

        } catch (QueryException $e) {
            // Catch the unique constraint violation error on `processed_webhook_id`
            if (str_contains($e->getMessage(), 'processed_webhook_id')) {
                 // Log deduplication via unique index (flashsale.webhook.deduped)
                Log::info('Webhook skipped: Deduplicated by unique key constraint.', [
                    'type' => 'webhook_deduped_key',
                    'order_id' => $orderId,
                    'webhook_key' => $webhookKey,
                ]);
                // IMPERATIVE: If successfully deduplicated by unique index, delete the job.
                // This prevents the job from retrying endlessly due to a handled exception.
                $this->delete();
                return;
            }
            // If it's another QueryException (e.g., database connection dropped), let the queue handle retries
            throw $e;

        } catch (Throwable $e) {
            // Log any other unhandled errors and let the queue handle retries
            Log::error('Unhandled webhook error during job processing.', [
                'error' => $e->getMessage(),
                'order_id' => $orderId,
                'webhook_key' => $webhookKey,
                'data' => $this->data,
            ]);
            throw $e;
        }
    }
}