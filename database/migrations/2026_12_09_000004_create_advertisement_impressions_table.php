<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user popup impression counts: a login advert popup is shown to a
 * given user at most twice (not on every login).
 * subject_type: 'user' (boss/admin) or 'mfanyakazi' (employee).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('advertisement_impressions')) {
            // Heal a partially-created table from a failed earlier run.
            $names = collect(Schema::getIndexes('advertisement_impressions'))->pluck('name');
            if (!$names->contains('adv_imp_subject_unique')) {
                Schema::table('advertisement_impressions', function (Blueprint $table) {
                    $table->unique(['advertisement_id', 'subject_type', 'subject_id'], 'adv_imp_subject_unique');
                });
            }
            return;
        }

        Schema::create('advertisement_impressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertisement_id')->constrained('advertisements')->cascadeOnDelete();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedInteger('impressions')->default(0);
            $table->dateTime('last_shown_at')->nullable();
            $table->timestamps();

            // Short explicit name: MySQL limits identifiers to 64 chars.
            $table->unique(['advertisement_id', 'subject_type', 'subject_id'], 'adv_imp_subject_unique');
            $table->index(['subject_type', 'subject_id'], 'adv_imp_subject_idx');
        });

        return;
    }

    public function down(): void
    {
        Schema::dropIfExists('advertisement_impressions');
    }
};
