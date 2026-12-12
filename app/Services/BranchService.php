<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Wafanyakazi;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * All branch authorization + resolution rules in one place.
 *
 *  - Boss User (role=boss): every branch of their company, plus combined mode.
 *  - Platform admin (role=admin): company-less, branch logic does not apply.
 *  - Employee (Wafanyakazi): only branches assigned in branch_mfanyakazi.
 *    Legacy employees with no assignment rows fall back to the company's
 *    default branch only (backward compatibility with pre-branch data).
 */
class BranchService
{
    public function branchesTableExists(): bool
    {
        try {
            return Schema::hasTable('branches');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isBossUser($actor): bool
    {
        return $actor instanceof User
            && strtolower((string) ($actor->role ?? '')) === 'boss';
    }

    /**
     * Primary boss: owns the whole company (all branches, combined view,
     * branch lifecycle, merge initiation). A secondary boss converted by a
     * business merge keeps role=boss + login, but is branch-restricted.
     */
    public function isPrimaryBoss($actor): bool
    {
        return $this->isBossUser($actor)
            && empty($actor->is_branch_restricted ?? false);
    }

    public function isRestrictedBoss($actor): bool
    {
        return $this->isBossUser($actor)
            && !empty($actor->is_branch_restricted ?? false);
    }

    public function isAdminUser($actor): bool
    {
        return $actor instanceof User
            && strtolower((string) ($actor->role ?? '')) === 'admin';
    }

    public function isEmployee($actor): bool
    {
        return $actor instanceof Wafanyakazi;
    }

    public function ensureDefaultBranch($company): ?Branch
    {
        if (!$this->branchesTableExists()) {
            return null;
        }

        $companyId = $company instanceof Company ? (int) $company->id : (int) $company;
        if (!$companyId) {
            return null;
        }

        $existing = Branch::where('company_id', $companyId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($existing) {
            if (!$existing->is_default) {
                $existing->forceFill(['is_default' => true])->save();
            }
            return $existing;
        }

        $name = $company instanceof Company
            ? ($company->company_name ?: 'Tawi Kuu')
            : 'Tawi Kuu';

        return Branch::create([
            'company_id' => $companyId,
            'name'       => $name,
            'code'       => 'MAIN',
            'is_active'  => true,
            'is_default' => true,
            'sort_order' => 0,
        ]);
    }

    public function defaultBranchForCompany(?int $companyId): ?Branch
    {
        if (!$companyId || !$this->branchesTableExists()) {
            return null;
        }
        return Branch::where('company_id', $companyId)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    public function defaultBranchIdForCompany(?int $companyId): ?int
    {
        $branch = $this->defaultBranchForCompany($companyId);
        return $branch ? (int) $branch->id : null;
    }

    /** @return Collection<int,Branch> branches the actor may see/work in */
    public function authorizedBranches($actor): Collection
    {
        if (!$actor || empty($actor->company_id) || !$this->branchesTableExists()) {
            return collect();
        }

        $companyId = (int) $actor->company_id;

        if ($this->isBossUser($actor)) {
            if ($this->isRestrictedBoss($actor)) {
                // Converted secondary boss: only their assigned branches.
                try {
                    if (Schema::hasTable('branch_user')) {
                        return $actor->accessibleBranches()
                            ->where('branches.company_id', $companyId)
                            ->orderByDesc('branches.is_default')
                            ->orderBy('branches.sort_order')
                            ->orderBy('branches.id')
                            ->get();
                    }
                } catch (\Throwable $e) {
                }
                return collect();
            }

            return Branch::where('company_id', $companyId)
                ->orderByDesc('is_default')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
        }

        if ($this->isEmployee($actor)) {
            $assigned = $this->employeeBranches($actor);
            if ($assigned->isNotEmpty()) {
                return $assigned;
            }
            // Legacy fallback (e.g. registered on web before pivot sync):
            // the employee's primary branch is theirs; else company default.
            if (!empty($actor->branch_id)) {
                $primary = Branch::where('company_id', $companyId)
                    ->whereKey((int) $actor->branch_id)
                    ->first();
                if ($primary) {
                    return collect([$primary]);
                }
            }
            $default = $this->defaultBranchForCompany($companyId);
            return $default ? collect([$default]) : collect();
        }

        return collect();
    }

    /** @return int[] */
    public function authorizedBranchIds($actor): array
    {
        return $this->authorizedBranches($actor)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function employeeBranches(Wafanyakazi $employee): Collection
    {
        try {
            if (!Schema::hasTable('branch_mfanyakazi')) {
                return collect();
            }
        } catch (\Throwable $e) {
            return collect();
        }

        return $employee->branches()
            ->orderByDesc('branch_mfanyakazi.is_primary')
            ->orderBy('branches.sort_order')
            ->orderBy('branches.id')
            ->get();
    }

    public function canAccess($actor, ?Branch $branch): bool
    {
        if (!$actor || !$branch || empty($actor->company_id)) {
            return false;
        }
        if ((int) $branch->company_id !== (int) $actor->company_id) {
            return false;
        }
        if ($this->isBossUser($actor)) {
            return true;
        }
        if ($this->isEmployee($actor)) {
            $ids = $this->authorizedBranchIds($actor);
            return in_array((int) $branch->id, $ids, true);
        }
        return false;
    }

    /** Employee is a branch manager when assigned as manager, or uwezo=mkubwa. */
    public function isBranchManager($actor, ?int $branchId): bool
    {
        if (!$this->isEmployee($actor) || !$branchId) {
            return false;
        }
        if (strtolower((string) ($actor->uwezo ?? '')) !== 'mkubwa') {
            return false;
        }
        return in_array((int) $branchId, $this->authorizedBranchIds($actor), true);
    }

    public function canManageBranch($actor, ?Branch $branch): bool
    {
        if (!$branch) {
            return false;
        }
        if ($this->isPrimaryBoss($actor)) {
            return $this->canAccess($actor, $branch);
        }
        if ($this->isRestrictedBoss($actor)) {
            // Manager of their own converted branch(es) only.
            return $this->userAccessLevelInBranch($actor, (int) $branch->id) !== null
                && $this->canAccess($actor, $branch);
        }
        return $this->isBranchManager($actor, (int) $branch->id);
    }

    public function userAccessLevelInBranch(User $user, int $branchId): ?string
    {
        try {
            if (!Schema::hasTable('branch_user')) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        $row = $user->accessibleBranches()->where('branches.id', $branchId)->first();
        return $row?->pivot?->access_level;
    }

    /**
     * Resolve what the middleware should activate.
     * $requested: numeric id, 'all', or null (prefer stored/default).
     *
     * @return array{branch:?Branch, all:bool, error:?string, status:int}
     */
    public function resolve($actor, $requested = null): array
    {
        $fail = fn (string $msg, int $status = 403) => [
            'branch' => null, 'all' => false, 'error' => $msg, 'status' => $status,
        ];

        if (!$actor || empty($actor->company_id)) {
            return ['branch' => null, 'all' => false, 'error' => null, 'status' => 200];
        }

        $companyId = (int) $actor->company_id;
        $authorized = $this->authorizedBranches($actor);

        if ($requested === 'all') {
            if (!$this->isPrimaryBoss($actor)) {
                return $fail('Muunganiko wa matawi yote unaruhusiwa kwa boss mkuu pekee.');
            }
            return ['branch' => null, 'all' => true, 'error' => null, 'status' => 200];
        }

        if ($requested !== null && $requested !== '') {
            if (!is_numeric($requested)) {
                return $fail('Tawi halipatikani.', 404);
            }
            $branch = $authorized->firstWhere('id', (int) $requested);
            if (!$branch) {
                // Distinguish "does not exist in this company" (404) from
                // "exists but not yours" (403) without leaking other tenants.
                $exists = $this->branchesTableExists()
                    && Branch::where('company_id', $companyId)->whereKey((int) $requested)->exists();
                return $exists
                    ? $fail('Huna ruhusa ya kutumia tawi hili.')
                    : $fail('Tawi halipatikani.', 404);
            }
            if (!$branch->is_active) {
                return $fail('Tawi hili limezimwa. Chagua tawi lingine.', 403);
            }
            return ['branch' => $branch, 'all' => false, 'error' => null, 'status' => 200];
        }

        // No explicit request: preferred -> primary -> company default -> first active authorized.
        $candidates = [];

        $preferredId = $actor->preferred_branch_id ?? null;
        if ($preferredId) {
            $candidates[] = (int) $preferredId;
        }
        if ($this->isEmployee($actor) && !empty($actor->branch_id)) {
            $candidates[] = (int) $actor->branch_id;
        }
        $default = $this->defaultBranchForCompany($companyId)
            ?? $authorized->firstWhere('is_default', true);
        if ($default && $this->canAccess($actor, $default)) {
            $candidates[] = (int) $default->id;
        }

        foreach (array_unique($candidates) as $candidateId) {
            $branch = $authorized->firstWhere('id', $candidateId);
            if ($branch && $branch->is_active) {
                return ['branch' => $branch, 'all' => false, 'error' => null, 'status' => 200];
            }
        }

        $firstActive = $authorized->firstWhere('is_active', true);
        if ($firstActive) {
            return ['branch' => $firstActive, 'all' => false, 'error' => null, 'status' => 200];
        }

        // No authorized active branch at all: stay unresolved (company default
        // may be inactive / employee unassigned). Queries stay unscoped rather
        // than erroring, but middleware surfaces this in the payload.
        return ['branch' => null, 'all' => false, 'error' => null, 'status' => 200];
    }

    /** Remember the actor's last selected branch (switch endpoint). */
    public function rememberPreferredBranch($actor, Branch $branch): void
    {
        if (!$actor || !in_array($actor::class, [User::class, Wafanyakazi::class], true)) {
            return;
        }
        try {
            if (Schema::hasColumn($actor->getTable(), 'preferred_branch_id')) {
                $actor->forceFill(['preferred_branch_id' => $branch->id])->saveQuietly();
            }
        } catch (\Throwable $e) {
            // preference is best-effort; header/session still drive requests
        }
    }

    /**
     * Receipt/order number segment for a branch: '' for the default branch
     * (legacy format, e.g. MS-20261209-0001, so existing numbers continue
     * seamlessly), '-CODE' for other branches (e.g. MS-DAR-20261209-0001).
     * Branches without a code use 'B{id}'.
     */
    public function branchCodeSegment(?Branch $branch): string
    {
        if (!$branch || $branch->is_default) {
            return '';
        }
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($branch->code ?? '')));
        if ($code === '') {
            $code = 'B' . $branch->id;
        }
        return '-' . substr($code, 0, 12);
    }

    public function branchForId(?int $branchId): ?Branch
    {
        if (!$branchId || !$this->branchesTableExists()) {
            return null;
        }
        return Branch::find((int) $branchId);
    }

    /** Next sales receipt number for a branch: MS[-CODE]-YYYYMMDD-XXXX, counted per branch. */
    public function nextSalesReceiptNo(?int $companyId, ?int $branchId = null): string
    {
        $branchId = $branchId ?: app(BranchContext::class)->branchId();
        $prefix = 'MS' . $this->branchCodeSegment($this->branchForId($branchId))
            . '-' . now()->format('Ymd') . '-';

        $query = \App\Models\Mauzo::withoutGlobalScope('branch')
            ->where('receipt_no', 'like', $prefix . '%');
        if ($companyId) {
            $query->where('company_id', $companyId);
        }
        if ($branchId) {
            try {
                if (Schema::hasColumn('mauzos', 'branch_id')) {
                    $query->where('branch_id', $branchId);
                }
            } catch (\Throwable $e) {
            }
        }

        $last = $query->orderByDesc('receipt_no')->first();
        $next = $last ? ((int) substr((string) $last->receipt_no, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** Next order number for a branch: ORD[-CODE]-YYYYMMDD-XXXX, counted per branch. */
    public function nextOrderNumber(?int $companyId, ?int $branchId = null): string
    {
        $branchId = $branchId ?: app(BranchContext::class)->branchId();
        $prefix = 'ORD' . $this->branchCodeSegment($this->branchForId($branchId))
            . '-' . now()->format('Ymd') . '-';

        $query = \App\Models\Order::withoutGlobalScope('branch')
            ->where('order_number', 'like', $prefix . '%');
        if ($companyId) {
            $query->where('company_id', $companyId);
        }
        if ($branchId) {
            try {
                if (Schema::hasColumn('orders', 'branch_id')) {
                    $query->where('branch_id', $branchId);
                }
            } catch (\Throwable $e) {
            }
        }

        $last = $query->orderByDesc('order_number')->first();
        $next = $last ? ((int) substr((string) $last->order_number, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** Branch -> access_level for patching employee assignments. */
    public function employeeAccessLevel(Wafanyakazi $employee, int $branchId): ?string
    {
        try {
            if (!Schema::hasTable('branch_mfanyakazi')) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        $row = $employee->branches()->where('branches.id', $branchId)->first();
        return $row?->pivot?->access_level;
    }

    /**
     * Replace an employee's branch assignments. $branchIds must already be
     * validated to belong to the company. Primary = $primaryId ?? first id.
     */
    public function syncEmployeeBranches(Wafanyakazi $employee, array $branchIds, ?int $primaryId = null): void
    {
        if (!$this->branchesTableExists()) {
            return;
        }
        try {
            if (!Schema::hasTable('branch_mfanyakazi')) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        $branchIds = array_values(array_unique(array_map('intval', $branchIds)));
        if ($branchIds === []) {
            $defaultId = $this->defaultBranchIdForCompany((int) $employee->company_id);
            $branchIds = $defaultId ? [$defaultId] : [];
        }
        if ($primaryId === null || !in_array((int) $primaryId, $branchIds, true)) {
            $primaryId = $branchIds[0] ?? null;
        }

        $level = strtolower((string) ($employee->uwezo ?? '')) === 'mkubwa' ? 'manager' : 'employee';
        $sync = [];
        foreach ($branchIds as $branchId) {
            $sync[$branchId] = [
                'access_level' => $level,
                'is_primary'   => $primaryId ? (int) $branchId === (int) $primaryId : false,
            ];
        }

        $employee->branches()->sync($sync);

        $update = [];
        if (Schema::hasColumn($employee->getTable(), 'branch_id')) {
            $update['branch_id'] = $primaryId;
        }
        // Landing branch on login = their (primary) branch.
        if ($primaryId && Schema::hasColumn($employee->getTable(), 'preferred_branch_id')) {
            $update['preferred_branch_id'] = $primaryId;
        }
        if ($update) {
            $employee->forceFill($update)->saveQuietly();
        }
    }

    /** Payload fragment for login / /me responses. Extra keys are additive. */
    public function actorPayload($actor, ?Branch $currentBranch = null): array
    {
        if (!$actor || empty($actor->company_id) || !$this->branchesTableExists()) {
            return [
                'branches'              => [],
                'branch_id'             => null,
                'current_branch'        => null,
                'default_branch_id'     => null,
                'can_view_all_branches' => false,
            ];
        }

        $branches = $this->authorizedBranches($actor);
        $default = $branches->firstWhere('is_default', true) ?? $this->defaultBranchForCompany((int) $actor->company_id);

        $resolved = $this->resolve($actor, null);
        $current = $currentBranch ?? $resolved['branch'] ?? $default;

        return [
            'branches' => $branches->map(function (Branch $b) use ($actor) {
                $extra = [];
                if ($this->isEmployee($actor)) {
                    $extra['access_level'] = $this->employeeAccessLevel($actor, (int) $b->id);
                }
                return $b->toPayload($extra);
            })->values()->all(),
            'branch_id'             => $current ? (int) $current->id : null,
            'current_branch'        => $current ? $current->toPayload() : null,
            'default_branch_id'     => $default ? (int) $default->id : null,
            'can_view_all_branches' => $this->isPrimaryBoss($actor),
        ];
    }
}
