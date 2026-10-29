<?php

use App\Http\Controllers\LabPageController;
use App\Http\Controllers\ObservabilityPageController;
use App\Http\Controllers\OrderPageController;
use App\Http\Controllers\ReadinessController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');
Route::get('ready', [ReadinessController::class, 'show'])->name('ready');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::get('orders', [OrderPageController::class, 'index'])->name('orders.index');
    Route::get('orders/create', [OrderPageController::class, 'create'])->name('orders.create');
    Route::get('orders/{order}', [OrderPageController::class, 'show'])->name('orders.show');
    Route::get('lab', [LabPageController::class, 'index'])->name('lab.index');
    Route::get('observability', [ObservabilityPageController::class, 'index'])->name('observability.index');
});

require __DIR__.'/settings.php';
