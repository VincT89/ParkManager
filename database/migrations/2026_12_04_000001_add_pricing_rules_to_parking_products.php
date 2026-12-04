<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parking_products', function (Blueprint $table): void {
            /** Le categorie esistenti conservano la tariffa fissa e i prezzi delle prenotazioni restano salvati separatamente. */
            $table->string('pricing_mode', 16)->default('fixed');
            $table->json('pricing_tiers')->nullable();
            $table->decimal('minimum_price', 10, 2)->nullable();
            $table->decimal('maximum_price', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('parking_products', function (Blueprint $table): void {
            $table->dropColumn(['pricing_mode', 'pricing_tiers', 'minimum_price', 'maximum_price']);
        });
    }
};
