<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
       Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hold_id')->unique()->constrained()->onDelete('cascade')->comment('The hold that initiated this order. Unique constraint ensures one order per hold.');
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->integer('qty')->comment('Quantity of products ordered.');
            $table->decimal('total_price', 8, 2)->comment('Total price for this order.');
            $table->enum('status', ['pending', 'paid', 'canceled'])->default('pending')->index()->comment('Order status: pending, paid, or canceled.');
            $table->string('processed_webhook_id', 100)->nullable()->unique()->comment('Idempotency key from the payment provider.');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
