<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bidhaa_histories', function (Blueprint $table) {
            $table->string('mtumiaji_jina')->nullable()->after('mtumiaji_id');
            $table->string('mtumiaji_guard')->nullable()->after('mtumiaji_jina');
            $table->string('chanzo')->nullable()->after('aina_ya_shughuli');
        });
    }

    public function down(): void
    {
        Schema::table('bidhaa_histories', function (Blueprint $table) {
            $table->dropColumn(['mtumiaji_jina', 'mtumiaji_guard', 'chanzo']);
        });
    }
};
