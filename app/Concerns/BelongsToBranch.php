<?php

namespace App\Concerns;

use App\Models\Branch;
use App\Services\BranchContext;
use App\Services\BranchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Scopes a model to the request's resolved branch and stamps branch_id on
 * create. When no branch has been resolved (console, public showcase,
 * legacy tests with minimal schemas) the model behaves exactly as before.
 */
trait BelongsToBranch
{
    // Column-cache lives on the per-request BranchContext singleton (see
    // tableHasColumn) so it never leaks across app lifecycles/tests.

    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $query) {
            /** @var BranchContext $ctx */
            $ctx = app(BranchContext::class);
            if (!$ctx->hasSpecificBranch()) {
                return;
            }
            $model = $query->getModel();
            $modelClass = get_class($model);
            $modelClass::applyBranchScope($query, (int) $ctx->branchId());
        });

        static::creating(function ($model) {
            if (!empty($model->branch_id)) {
                return;
            }
            if (!static::modelHasBranchColumn($model->getTable())) {
                return;
            }

            /** @var BranchContext $ctx */
            $ctx = app(BranchContext::class);
            if ($ctx->hasSpecificBranch()) {
                $model->branch_id = $ctx->branchId();
                return;
            }

            // No resolved context (public showcase, derived records such as a
            // repayment created from its debt): fall back to the company's
            // default branch so the record is never left branch-less.
            if (!empty($model->company_id)) {
                $model->branch_id = app(BranchService::class)
                    ->defaultBranchIdForCompany((int) $model->company_id);
            }
        });
    }

    /** Overridable: Wafanyakazi widens this to primary-OR-assigned. */
    public static function applyBranchScope(Builder $query, int $branchId): void
    {
        $table = $query->getModel()->getTable();
        if (!static::modelHasBranchColumn($table)) {
            return;
        }
        $query->where("{$table}.branch_id", $branchId);
    }

    protected static function modelHasBranchColumn(string $table): bool
    {
        try {
            return app(BranchContext::class)->tableHasColumn($table, 'branch_id');
        } catch (\Throwable $e) {
            try {
                return Schema::hasTable($table) && Schema::hasColumn($table, 'branch_id');
            } catch (\Throwable $e2) {
                return false;
            }
        }
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function scopeForBranch($query, $branchId)
    {
        if ($branchId === null || $branchId === 'all' || $branchId === '') {
            return $query;
        }
        $table = $this->getTable();
        if (!static::modelHasBranchColumn($table)) {
            return $query;
        }
        return $query->where("{$table}.branch_id", (int) $branchId);
    }
}
