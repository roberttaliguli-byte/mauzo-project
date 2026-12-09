<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unganisha Biashara Zilizopo (email-based business merging).
 *
 * - merge_requests: approval workflow audit trail. The plain approval token
 *   is never stored — only its SHA-256 hash, with expiry + single-use stamps.
 * - companies.merged_into_company_id / merged_at: a merged company stops
 *   being a primary account; its branches move wholesale to the main company.
 * - branches.merged_from_company_id / merged_at: traceable origin of a
 *   converted branch.
 * - branch_user: branch assignments for restricted (formerly secondary)
 *   boss users. users.is_branch_restricted marks them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('merge_requests')) {
            Schema::create('merge_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('main_company_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('secondary_company_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('secondary_boss_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('secondary_email');
                $table->string('status', 20)->default('pending');
                $table->string('token_hash', 64)->nullable();
                $table->dateTime('token_expires_at')->nullable();
                $table->dateTime('token_used_at')->nullable();
                $table->dateTime('responded_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->string('approved_via', 20)->nullable();
                $table->json('branch_ids_converted')->nullable();
                $table->json('snapshot')->nullable();
                $table->timestamps();

                $table->index(['main_company_id', 'status']);
                $table->index(['secondary_company_id', 'status']);
                $table->index('token_hash');
                $table->index('status');
            });
        }

        if (!Schema::hasTable('branch_user')) {
            Schema::create('branch_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('access_level', 20)->default('manager');
                $table->timestamps();

                $table->unique(['branch_id', 'user_id']);
                $table->index('user_id');
            });
        }

        $this->addColumn('companies', 'merged_into_company_id', true);
        if (Schema::hasTable('companies') && !Schema::hasColumn('companies', 'merged_at')) {
            Schema::table('companies', function (Blueprint $t) {
                $t->dateTime('merged_at')->nullable();
            });
        }

        if (Schema::hasTable('branches') && !Schema::hasColumn('branches', 'merged_from_company_id')) {
            Schema::table('branches', function (Blueprint $t) {
                $t->foreignId('merged_from_company_id')->nullable()->constrained('companies')->nullOnDelete();
                $t->dateTime('merged_at')->nullable();
            });
        }

        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'is_branch_restricted')) {
            Schema::table('users', function (Blueprint $t) {
                $t->boolean('is_branch_restricted')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_user');
        Schema::dropIfExists('merge_requests');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_branch_restricted')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_branch_restricted'));
        }
        if (Schema::hasTable('branches')) {
            try {
                Schema::table('branches', fn (Blueprint $t) => $t->dropForeign(['merged_from_company_id']));
            } catch (\Throwable $e) {
            }
            if (Schema::hasColumn('branches', 'merged_from_company_id')) {
                Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('merged_from_company_id'));
            }
            if (Schema::hasColumn('branches', 'merged_at')) {
                Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('merged_at'));
            }
        }
        if (Schema::hasTable('companies')) {
            try {
                Schema::table('companies', fn (Blueprint $t) => $t->dropForeign(['merged_into_company_id']));
            } catch (\Throwable $e) {
            }
            if (Schema::hasColumn('companies', 'merged_into_company_id')) {
                Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('merged_into_company_id'));
            }
            if (Schema::hasColumn('companies', 'merged_at')) {
                Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('merged_at'));
            }
        }
    }

    private function addColumn(string $table, string $column, bool $selfFk = false): void
    {
        if (!Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }
        Schema::table($table, function (Blueprint $t) use ($column, $table) {
            $t->foreignId($column)->nullable()->constrained($table)->nullOnDelete();
        });
    }
};
