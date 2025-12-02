<?php

namespace App\Console\Commands;

use App\Models\Hold;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/**
 * Console command to automatically find and expire/release stock from old holds.
 */
class HoldCleanupCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sale:cleanup-holds';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Releases stock from expired, unconsumed holds.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $expiredHolds = Hold::where('status', 'active')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        $productIds = [];

        foreach ($expiredHolds as $hold) {
            DB::transaction(function () use ($hold, &$count, &$productIds) {
                // Lock the hold record just in case a user is trying to process it concurrently
                $hold->lockForUpdate();

                // Double check status, in case it was used/canceled milliseconds ago
                if ($hold->status === 'active' && $hold->expires_at->isPast()) {
                    $hold->status = 'expired';
                    $hold->save();
                    $product = $hold->product;
                    $product->stock += $hold->qty;
                    $product->save();
                    $productIds[] = $hold->product_id;
                    $count++;
                }
            });
        }

        // Only clear the cache for products that had holds released
        foreach (array_unique($productIds) as $productId) {
            Cache::forget("product:{$productId}");
        }

        $this->info("Successfully released {$count} expired holds.");
    }
}