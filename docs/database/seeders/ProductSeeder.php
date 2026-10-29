<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Seeds fictional catalog products priced in USD cents.
 *
 * Running the seeder again updates the same rows instead of inserting duplicates.
 */
class ProductSeeder extends Seeder
{
    /**
     * Seed the demonstration catalog.
     */
    public function run(): void
    {
        $products = [
            ['name' => 'Field notebook', 'price_cents' => 2499],
            ['name' => 'Canvas tote', 'price_cents' => 1899],
            ['name' => 'Desk lamp', 'price_cents' => 4299],
            ['name' => 'Ceramic mug', 'price_cents' => 1299],
        ];

        foreach ($products as $product) {
            Product::query()->updateOrCreate(
                ['name' => $product['name']],
                [
                    'price_cents' => $product['price_cents'],
                    'currency' => 'USD',
                    'is_active' => true,
                ],
            );
        }
    }
}
