<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->unsignedInteger('price_cents');
            $table->string('currency', 3);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        DB::statement('alter table products add constraint products_price_cents_non_negative check (price_cents >= 0)');
        DB::statement("alter table products add constraint products_currency_iso_code check (currency ~ '^[A-Z]{3}$')");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
