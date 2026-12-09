<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-branch support.
 *
 * A Branch belongs to a Company (the tenant). Every company gets one default
 * branch and ALL existing business rows are backfilled onto it, so existing
 * single-branch users see no change. The branch_id columns are nullable until
 * the backfill runs inside this same migration.
 *
 * Employee access lives in `branch_mfanyakazi`. Boss users (role=boss) are
 * company-wide by definition and need no pivot rows.
 */
return new class extends Migration
{
    /**
     * Operational tables that carry their own branch_id.
     * (users/wafanyakazis carry preferred/primary branch columns instead,
     *  and payments stays company-level on purpose: it is the SaaS package.)
     */
    private array $branchTables = [
        'bidhaas',
        'mauzos',
        'manunuzis',
        'matumizis',
        'aina_za_matumizi',
        'mtejas',
        'masaplayas',
        'madenis',
        'marejeshos',
        'bidhaa_histories',
        'orders',
        'shift_sessions',
        'stock_takes',
        'stock_take_items',
        'stock_take_unmatched',
        'stock_adjustments',
        'uzalishajis',
        'uzalishaji_gharama',
        'banking',
        'mengineyo',
        'employee_salaries',
        'employee_salary_deductions',
        'product_cleanup_logs',
        'activity_logs',
        'login_histories',
        'sms_logs',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $table->string('name');
                $table->string('code')->nullable();
                $table->string('location')->nullable();
                $table->string('region')->nullable();
                $table->string('phone')->nullable();
                $table->string('email')->nullable();
                $table->string('address')->nullable();
                $table->text('maelezo')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['company_id', 'is_active']);
                $table->index(['company_id', 'is_default']);
                $table->unique(['company_id', 'code']);
            });
        }

        if (!Schema::hasTable('branch_mfanyakazi')) {
            Schema::create('branch_mfanyakazi', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('mfanyakazi_id')->constrained('wafanyakazis')->cascadeOnDelete();
                // employee | manager (manager ~= uwezo=mkubwa in that branch)
                $table->string('access_level', 20)->default('employee');
                $table->boolean('is_primary')->default(false);
                $table->timestamps();

                $table->unique(['branch_id', 'mfanyakazi_id']);
                $table->index('mfanyakazi_id');
            });
        }

        // users: preferred (last selected) branch
        $this->addColumn('users', 'preferred_branch_id');
        // wafanyakazis: primary/home branch + preferred (last selected) branch
        $this->addColumn('wafanyakazis', 'branch_id');
        $this->addColumn('wafanyakazis', 'preferred_branch_id');

        foreach ($this->branchTables as $table) {
            $this->addColumn($table, 'branch_id');
        }

        $this->createDefaultBranchesAndBackfill();
        $this->rescopeUniques();
    }

    public function down(): void
    {
        // Restore company-wide uniques first (branch-scoped ones go away with
        // the columns, but drop them explicitly to keep this reversible).
        $this->dropUniqueByColumns('bidhaas', ['company_id', 'branch_id', 'barcode']);
        $this->dropUniqueByColumns('orders', ['company_id', 'branch_id', 'order_number']);
        $this->dropUniqueByColumns('mtejas', ['company_id', 'branch_id', 'customer_code']);
        $this->dropUniqueByColumns('aina_za_matumizi', ['jina', 'company_id', 'branch_id']);

        Schema::table('bidhaas', function (Blueprint $table) {
            if (!$this->hasUnique('bidhaas', ['company_id', 'barcode'])) {
                $table->unique(['company_id', 'barcode'], 'bidhaas_company_barcode_unique');
            }
        });
        Schema::table('orders', function (Blueprint $table) {
            if (!$this->hasUnique('orders', ['company_id', 'order_number'])) {
                $table->unique(['company_id', 'order_number'], 'orders_company_order_number_unique');
            }
        });
        Schema::table('mtejas', function (Blueprint $table) {
            if (!$this->hasUnique('mtejas', ['company_id', 'customer_code'])) {
                $table->unique(['company_id', 'customer_code'], 'mtejas_company_customer_code_unique');
            }
        });
        Schema::table('aina_za_matumizi', function (Blueprint $table) {
            if (!$this->hasUnique('aina_za_matumizi', ['jina', 'company_id'])) {
                $table->unique(['jina', 'company_id'], 'aina_za_matumizi_jina_company_unique');
            }
        });

        Schema::dropIfExists('branch_mfanyakazi');

        foreach (array_merge($this->branchTables, []) as $table) {
            $this->dropColumn($table, 'branch_id');
        }
        $this->dropColumn('wafanyakazis', 'branch_id');
        $this->dropColumn('wafanyakazis', 'preferred_branch_id');
        $this->dropColumn('users', 'preferred_branch_id');

        Schema::dropIfExists('branches');
    }

    /* ───────────────────────── helpers ───────────────────────── */

    private function addColumn(string $table, string $column): void
    {
        if (!Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($column) {
            // SQLite cannot add FK constraints to existing tables via ALTER;
            // MySQL (production) gets the real FK, sqlite (tests) a plain column.
            if (DB::connection()->getDriverName() === 'sqlite') {
                $t->unsignedBigInteger($column)->nullable();
            } else {
                $t->foreignId($column)->nullable()->constrained('branches')->nullOnDelete();
            }
            $t->index($column);
        });
    }

    private function dropColumn(string $table, string $column): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return;
        }

        // Drop every index that includes this column (single + composite),
        // otherwise SQLite/MySQL refuse the column drop.
        foreach (Schema::getIndexes($table) as $index) {
            if (in_array($column, $index['columns'] ?? [], true) && empty($index['primary'])) {
                $name = $index['name'];
                try {
                    Schema::table($table, function (Blueprint $t) use ($name) {
                        $t->dropIndex($name);
                    });
                } catch (\Throwable $e) {
                    // already gone
                }
            }
        }
        try {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropForeign([$column]);
            });
        } catch (\Throwable $e) {
            // sqlite test columns have no FK to drop
        }
        Schema::table($table, function (Blueprint $t) use ($column) {
            $t->dropColumn($column);
        });
    }

    private function createDefaultBranchesAndBackfill(): void
    {
        $now = now();
        $defaultByCompany = [];

        $companies = DB::table('companies')->select('id', 'company_name')->get();
        foreach ($companies as $company) {
            $existing = DB::table('branches')
                ->where('company_id', $company->id)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();

            if ($existing) {
                if (!$existing->is_default) {
                    DB::table('branches')->where('id', $existing->id)->update(['is_default' => true]);
                }
                $defaultByCompany[(int) $company->id] = (int) $existing->id;
                continue;
            }

            $defaultByCompany[(int) $company->id] = (int) DB::table('branches')->insertGetId([
                'company_id' => $company->id,
                'name'       => $company->company_name ?: 'Tawi Kuu',
                'code'       => 'MAIN',
                'is_active'  => true,
                'is_default' => true,
                'sort_order' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($defaultByCompany === []) {
            return;
        }

        // Operational rows -> their company's default branch.
        foreach ($this->branchTables as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'branch_id') || !Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            foreach ($defaultByCompany as $companyId => $branchId) {
                DB::table($table)
                    ->where('company_id', $companyId)
                    ->whereNull('branch_id')
                    ->update(['branch_id' => $branchId]);
            }
        }

        // Users: preferred branch = company default.
        if (Schema::hasColumn('users', 'preferred_branch_id') && Schema::hasColumn('users', 'company_id')) {
            foreach ($defaultByCompany as $companyId => $branchId) {
                DB::table('users')
                    ->where('company_id', $companyId)
                    ->whereNull('preferred_branch_id')
                    ->update(['preferred_branch_id' => $branchId]);
            }
        }

        // Employees: primary + preferred branch, and a pivot assignment row so
        // existing staff keep access exactly as before. uwezo=mkubwa -> manager.
        if (Schema::hasTable('wafanyakazis')) {
            $employees = DB::table('wafanyakazis')
                ->select('id', 'company_id', 'uwezo')
                ->whereNotNull('company_id')
                ->get();

            foreach ($employees as $emp) {
                $branchId = $defaultByCompany[(int) $emp->company_id] ?? null;
                if (!$branchId) {
                    continue;
                }

                $update = [];
                if (Schema::hasColumn('wafanyakazis', 'branch_id')) {
                    $update['branch_id'] = $branchId;
                }
                if (Schema::hasColumn('wafanyakazis', 'preferred_branch_id')) {
                    $update['preferred_branch_id'] = $branchId;
                }
                if ($update) {
                    DB::table('wafanyakazis')->where('id', $emp->id)->update($update);
                }

                DB::table('branch_mfanyakazi')->insertOrIgnore([
                    'branch_id'     => $branchId,
                    'mfanyakazi_id' => $emp->id,
                    'access_level'  => (($emp->uwezo ?? null) === 'mkubwa') ? 'manager' : 'employee',
                    'is_primary'    => true,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            }
        }
    }

    /**
     * Same barcode / order number / customer code may now repeat across
     * branches of one company, but never twice inside one branch.
     */
    private function rescopeUniques(): void
    {
        $this->rescope('bidhaas', ['company_id', 'barcode'], ['company_id', 'branch_id', 'barcode'], 'bidhaas_company_branch_barcode_unique');
        $this->rescope('orders', ['company_id', 'order_number'], ['company_id', 'branch_id', 'order_number'], 'orders_company_branch_order_number_unique');
        $this->rescope('mtejas', ['company_id', 'customer_code'], ['company_id', 'branch_id', 'customer_code'], 'mtejas_company_branch_customer_code_unique');
        $this->rescope('aina_za_matumizi', ['jina', 'company_id'], ['jina', 'company_id', 'branch_id'], 'aina_za_matumizi_jina_company_branch_unique');
    }

    private function rescope(string $table, array $oldColumns, array $newColumns, string $newName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach (array_merge($oldColumns, $newColumns) as $col) {
            if (!Schema::hasColumn($table, $col)) {
                return;
            }
        }

        if ($this->hasUnique($table, $newColumns)) {
            return;
        }

        try {
            // The old unique may be the only index backing the company_id FK
            // (MySQL then refuses to drop it, error 1553). Add a plain
            // (company_id, branch_id) index first — useful for queries too.
            $this->ensureCompanyBranchIndex($table);

            $this->dropUniqueByColumns($table, $oldColumns);

            $duplicates = DB::table($table)
                ->select($newColumns)
                ->whereNotNull($newColumns[count($newColumns) - 1])
                ->groupBy($newColumns)
                ->havingRaw('COUNT(*) > 1')
                ->limit(1)
                ->get()
                ->isNotEmpty();

            if ($duplicates) {
                return; // data problem reported by hand; never fail the deploy
            }

            Schema::table($table, function (Blueprint $t) use ($newColumns, $newName) {
                $t->unique($newColumns, $newName);
            });
        } catch (\Throwable $e) {
            // A unique-index rescope must never fail the whole deploy; the
            // branch Eloquent scope still enforces isolation at app level.
            \Illuminate\Support\Facades\Log::warning(
                "Skipped {$table} branch unique rescope: " . $e->getMessage()
            );
        }
    }

    private function ensureCompanyBranchIndex(string $table): void
    {
        if (!Schema::hasColumn($table, 'company_id') || !Schema::hasColumn($table, 'branch_id')) {
            return;
        }
        $name = "{$table}_company_branch_idx";
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name) {
                return;
            }
        }
        Schema::table($table, function (Blueprint $t) use ($name) {
            $t->index(['company_id', 'branch_id'], $name);
        });
    }

    private function hasUnique(string $table, array $columns): bool
    {
        $want = $this->sorted($columns);
        foreach (Schema::getIndexes($table) as $index) {
            if (!empty($index['unique']) && $this->sorted($index['columns'] ?? []) === $want) {
                return true;
            }
        }
        return false;
    }

    private function dropUniqueByColumns(string $table, array $columns): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        $want = $this->sorted($columns);
        foreach (Schema::getIndexes($table) as $index) {
            if (!empty($index['unique']) && $this->sorted($index['columns'] ?? []) === $want) {
                $name = $index['name'];
                try {
                    Schema::table($table, function (Blueprint $t) use ($name) {
                        $t->dropUnique($name);
                    });
                } catch (\Throwable $e) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
                }
            }
        }
    }

    private function sorted(array $values): array
    {
        $values = array_values($values);
        sort($values);
        return $values;
    }
};
