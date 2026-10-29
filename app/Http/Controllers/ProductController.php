<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

/**
 * JSON API for the active catalog.
 */
class ProductController extends Controller
{
    /**
     * List active products with explicit USD prices.
     */
    public function index(): JsonResponse
    {
        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'price_cents' => $product->price_cents,
                'currency' => $product->currency,
                'price_display' => Money::format($product->price_cents, $product->currency),
            ])
            ->all();

        return response()->json(['data' => $products]);
    }
}
