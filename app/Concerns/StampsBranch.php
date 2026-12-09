<?php

namespace App\Concerns;

use App\Models\Branch;
use App\Services\BranchContext;
use App\Services\BranchService;
use Illuminate\Support\Facades\Schema;

/**
 * Audit-style models (activity/login/sms logs): stamp branch_id when known,
 * but never scope queries by branch.
 */
trait StampsBranch
{
    public static function bootStampsBranch(): void
    {
        static::creating(function ($model) {
            if (!empty($model->branch_id)) {
                return;
            }
            try {
                if (!Schema::hasTable($model->getTable()) || !Schema::hasColumn($model->getTable(), 'branch_id')) {
                    return;
                }
            } catch (\Throwable $e) {
                return;
            }

            /** @var BranchContext $ctx */
            $ctx = app(BranchContext::class);
            if ($ctx->hasSpecificBranch()) {
                $model->branch_id = $ctx->branchId();
            } elseif (!empty($model->company_id)) {
                $model->branch_id = app(BranchService::class)
                    ->defaultBranchIdForCompany((int) $model->company_id);
            }
        });
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
