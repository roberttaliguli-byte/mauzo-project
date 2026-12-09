<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;

/**
 * Per-request holder for the resolved active branch.
 *
 * Set by ResolveBranch middleware. The BelongsToBranch trait reads it for
 * every query; old CLI/console/public contexts simply never resolve it and
 * stay unscoped, exactly like before multi-branch existed.
 */
class BranchContext
{
    protected ?Branch $branch = null;
    protected bool $all = false;
    protected bool $resolved = false;
    protected ?int $companyId = null;
    /** @var int[] branches the current actor may access */
    protected array $authorizedIds = [];

    /** @var array<string,bool> per-request schema column cache */
    protected array $columnCache = [];

    public function tableHasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $this->columnCache)) {
            try {
                $this->columnCache[$key] = Schema::hasTable($table) && Schema::hasColumn($table, $column);
            } catch (\Throwable $e) {
                $this->columnCache[$key] = false;
            }
        }
        return $this->columnCache[$key];
    }

    public function clear(): void
    {
        $this->branch = null;
        $this->all = false;
        $this->resolved = false;
        $this->companyId = null;
        $this->authorizedIds = [];
        // Schema may have changed since the last request (e.g. migration ran
        // mid-process in tests); re-check columns on the next request.
        $this->columnCache = [];
    }

    public function setBranch(?Branch $branch, ?int $companyId = null, array $authorizedIds = []): void
    {
        $this->clear();
        $this->branch = $branch;
        $this->resolved = $branch !== null;
        $this->companyId = $companyId ?? ($branch?->company_id ? (int) $branch->company_id : null);
        $this->authorizedIds = array_map('intval', $authorizedIds);
    }

    public function setAll(?int $companyId = null, array $authorizedIds = []): void
    {
        $this->clear();
        $this->all = true;
        $this->resolved = true;
        $this->companyId = $companyId;
        $this->authorizedIds = array_map('intval', $authorizedIds);
    }

    public function branch(): ?Branch
    {
        return $this->branch;
    }

    public function branchId(): ?int
    {
        return $this->branch?->id ? (int) $this->branch->id : null;
    }

    public function isAll(): bool
    {
        return $this->all;
    }

    public function isResolved(): bool
    {
        return $this->resolved;
    }

    public function hasSpecificBranch(): bool
    {
        return $this->branch !== null;
    }

    public function companyId(): ?int
    {
        return $this->companyId;
    }

    /** @return int[] */
    public function authorizedIds(): array
    {
        return $this->authorizedIds;
    }

    public function canAccessBranchId(?int $branchId): bool
    {
        return $branchId !== null && in_array((int) $branchId, $this->authorizedIds, true);
    }

    /**
     * Apply the resolved branch predicate to a query-builder
     * (DB::table) query, which bypasses Eloquent global scopes.
     *
     * @param  mixed  $query  Illuminate Query Builder
     * @param  string $column fully qualified column, e.g. 'mauzos.branch_id'
     */
    public function applyToQuery($query, string $column)
    {
        if (!$query instanceof QueryBuilder) {
            return $query;
        }

        $table = str_contains($column, '.') ? explode('.', $column)[0] : null;
        if ($table && (!Schema::hasTable($table) || !Schema::hasColumn($table, 'branch_id'))) {
            return $query;
        }

        if ($this->hasSpecificBranch()) {
            $query->where($column, $this->branchId());
        } elseif ($this->isAll() && $this->authorizedIds !== []) {
            $query->whereIn($column, $this->authorizedIds);
        }

        return $query;
    }
}
