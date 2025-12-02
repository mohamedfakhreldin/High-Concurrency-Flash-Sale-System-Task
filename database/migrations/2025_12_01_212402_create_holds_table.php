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
        Schema::create('holds', function (Blueprint $table) {
                $table->id();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->integer('qty')->comment('Quantity reserved by this hold.');
            $table->dateTime('expires_at')->index()->comment('Timestamp when the hold should automatically expire.');
            $table->enum('status', ['active', 'consumed', 'expired'])->default('active')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('holds');
    }
};
