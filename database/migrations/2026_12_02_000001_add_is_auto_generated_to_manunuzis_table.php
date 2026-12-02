<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks manunuzi rows that were created automatically when a product was
 * entered (manually or via Excel). They are cost records only - the stock was
 * already set by the product entry - so edit/delete must not touch stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('manunuzis') || Schema::hasColumn('manunuzis', 'is_auto_generated')) {
            return;
        }

        Schema::table('manunuzis', function (Blueprint $table) {
            $table->boolean('is_auto_generated')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('manunuzis') || !Schema::hasColumn('manunuzis', 'is_auto_generated')) {
            return;
        }

        Schema::table('manunuzis', function (Blueprint $table) {
            $table->dropColumn('is_auto_generated');
        });
    }
};
