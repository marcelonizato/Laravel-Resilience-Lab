<?php

use App\Http\Controllers\LabController;
use App\Http\Controllers\ObservabilityController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ShippingQuoteController;
use Illuminate\Support\Facades\Route;

Route::get('products', [ProductController::class, 'index'])->name('products.index');
Route::post('shipping/quotes', [ShippingQuoteController::class, 'store'])->name('shipping.quotes.store');
Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
Route::post('orders/drafts', [OrderController::class, 'storeDraft'])->name('orders.drafts.store');
Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
Route::get('orders/{order}/timeline', [OrderController::class, 'timeline'])->name('orders.timeline');
Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
Route::get('lab/providers', [LabController::class, 'index'])->name('lab.providers.index');
Route::put('lab/providers/{provider}/scenario', [LabController::class, 'update'])->name('lab.providers.update');
Route::post('lab/reset', [LabController::class, 'reset'])->name('lab.reset');
Route::get('observability/summary', [ObservabilityController::class, 'show'])->name('observability.summary');
