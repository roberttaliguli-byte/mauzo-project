<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('device_tokens')) {
            Schema::create('device_tokens', function (Blueprint $table) {
                $table->id();
                // Sanctum tokenable morph: User (boss/admin) or Wafanyakazi.
                $table->string('tokenable_type');
                $table->unsignedBigInteger('tokenable_id');
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                // Raw FCM token (can exceed 2k chars) is kept as plain
                // text; identity/uniqueness lives in token_hash because
                // a UNIQUE index on the long token exceeds MySQL's
                // 3072-byte key limit (error 1071 on production).
                $table->text('token');
                $table->char('token_hash', 64)->unique();
                $table->string('platform')->nullable();
                $table->string('app_version')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->index(['tokenable_type', 'tokenable_id']);
            });

            return;
        }

        // Repair path for databases where the original migration
        // failed partway (table created, unique index rejected).
        if (!Schema::hasColumn('device_tokens', 'token_hash')) {
            Schema::table('device_tokens', function (Blueprint $table) {
                $table->char('token_hash', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
