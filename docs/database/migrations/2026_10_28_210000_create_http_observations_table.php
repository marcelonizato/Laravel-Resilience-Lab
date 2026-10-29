<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store bounded HTTP observations for the observability window.
     */
    public function up(): void
    {
        Schema::create('http_observations', function (Blueprint $table) {
            $table->id();
            $table->string('route_name', 120);
            $table->unsignedSmallInteger('status_code');
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
            $table->index('created_at');
        });
    }

    /**
     * Drop the HTTP observation table.
     */
    public function down(): void
    {
        Schema::dropIfExists('http_observations');
    }
};
