# High-Concurrency Flash Sale System

A Laravel application designed to manage product stock and sales during high-traffic events like flash sales, prioritizing stock accuracy and prevention of overselling under extreme load. The architecture uses pessimistic locking and caching.

## 1. Core Assumptions and Invariants Enforced

The system is built on specific principles to maintain consistency and integrity:

| Feature | Assumption / Invariant Enforced | Implementation Detail |
|---------|--------------------------------|----------------------|
| **Stock Accuracy** | The true available stock is calculated by deducting active holds from the product stock. Overselling is prevented at the database level. | The `Product` model uses product stock . |
| **Atomic Hold Creation** | A product hold (reservation) must be created, and the available stock figure must be updated, in a single, atomic operation to avoid race conditions. | `SaleController@createHold` uses a database transaction with pessimistic locking (`lockForUpdate()`) on the products table row. |
| **Cache Consistency** | The product cache must be invalidated immediately after any operation that changes the product's availability (Hold creation, Order completion, Stock release). | `Cache::forget()` is called immediately within the successful transaction of `createHold` and in the `handlePaymentWebhook` processing logic. |
| **Hold Lifecycle** | A hold is a temporary, single-use reservation (2 minutes). It must be either consumed by an order or expired (released). | The `HoldCleanupCommand` runs periodically to change status from `active` to `expired`. |
| **Payment Webhook Idempotency** | Processing an external payment webhook must be idempotent—receiving the same webhook multiple times must only affect the order once. | The `Order` model enforces a `UNIQUE INDEX` on `processed_webhook_id`, forcing duplicate keys to trigger a `QueryException` which is handled synchronously in the controller. |
| **Webhook Processing** | All processing (including the database transaction) is executed immediately upon receiving the external webhook request. | The logic is executed synchronously within `SaleController@handlePaymentWebhook`|

## 2. Running the Application and Tests

### Environment Setup (Using Laravel Sail)

This application is configured to run using Laravel Sail, which leverages Docker to provide a complete development environment, including a MySQL database and Redis for caching.

**Composer install:**
```bash
composer install
```
**Start Sail:**
```bash
./vendor/bin/sail up -d
```

**Run Migrations:**
Execute the database migrations to set up the products, holds, and orders tables.
```bash
./vendor/bin/sail artisan migrate --seed
```

**Schedule Command:**
To ensure expired holds are cleaned up, the scheduler needs to run periodically (typically via a cron job on the host system, but for testing, run manually):
```bash
./vendor/bin/sail artisan schedule:run
```

### Running Tests

To verify the core concurrency invariants (especially the pessimistic locking and idempotency), run the feature tests:

```bash
./vendor/bin/sail test
```

The test suite includes `SaleConcurrencyTest.php`, which specifically proves that concurrent requests cannot oversell the product stock.

## 3. Where to See Logs and Metrics

Structured logging is implemented across the core operations to provide observability into latency, contention, and processing outcomes.

| Operation | Log File | Log Key / Metric Focus | Statuses Logged |
|-----------|----------|------------------------|-----------------|
| **Hold Creation** | `storage/logs/laravel.log` | `type: hold_created` or `type: fail_db_lock`<br>`duration_ms`: Latency of the locked transaction. | ⚠️ Warning: Logged if `duration_ms > 500ms` (potential contention). |
| **Oversell Block** | `storage/logs/laravel.log` | `type: fail_oversell` | ⚠️ Warning: Logged when `available_stock` check fails due to concurrent access. |
| **Webhook Processing** | `storage/logs/laravel.log` | `type: webhook_processed` (in controller) | `paid`: Successful payment recorded.<br>`canceled`: Payment failure, stock released. |
| **Webhook Deduplication** | `storage/logs/laravel.log` | `type: webhook_deduped_key` / `webhook_deduped_status` | Info: Logged when a duplicate is blocked by either the unique index (key) or the order status (status). |
| **Hold Cleanup** | `storage/logs/laravel.log` | `type: hold_released` | Info: Logged for every hold that is successfully moved from `active` to `expired` by the command. |

