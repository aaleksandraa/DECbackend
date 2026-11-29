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
        if (!Schema::hasTable('salons') || Schema::hasColumn('salons', 'is_hidden')) {
            return;
        }

        Schema::table('salons', function (Blueprint $table) {
            $table->boolean('is_hidden')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('salons') || !Schema::hasColumn('salons', 'is_hidden')) {
            return;
        }

        Schema::table('salons', function (Blueprint $table) {
            $table->dropColumn('is_hidden');
        });
    }
};
