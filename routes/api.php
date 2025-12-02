<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SaleController;

   // 1. Product Endpoint (Fast, Cached Read)
    Route::get('/products/{id}', [SaleController::class, 'getProduct']);

    // 2. Create Hold (Concurrency Protected Write)
    Route::post('/holds', [SaleController::class, 'createHold']);

    // 3. Create Order (Concurrency Protected Write, converts hold)
    Route::post('/orders', [SaleController::class, 'createOrder']);

    // 4. Payment Webhook (Idempotent and Out-of-Order Safe)
    Route::post('/payments/webhook', [SaleController::class, 'handlePaymentWebhook'])->middleware('throttle:webhook');