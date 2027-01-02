<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('availability_blocks', function (Blueprint $table) {
            /** Eliminando una categoria il suo blocco non deve diventare globale. */
            $table->foreignId('parking_product_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('availability_blocks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parking_product_id');
        });
    }
};
