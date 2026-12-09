<?php

namespace App\Services;

use App\Exceptions\MergeException;
use App\Mail\MergeApprovalMail;
use App\Mail\MergeCompletedMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MergeRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Unganisha Biashara Zilizopo — email-based merging of existing businesses.
 *
 * Conversion strategy (no data copying, no deletion):
 *  - Every branch of the secondary company keeps its id and all of its rows;
 *    only `company_id` is reassigned from the secondary company to the main
 *    company (branches, users, employees and every operational table).
 *  - The secondary boss keeps their account/email and login, but becomes a
 *    branch-restricted boss of the merged company, assigned only to their
 *    former branches (branch_user pivot). Employees keep exactly their
 *    existing branch assignments.
 *  - The secondary company row is retained and marked merged_into the main
 *    company, so the operation is traceable and can be rolled back
 *    (branch-merge:rollback) by reversing the same company_id moves.
 */
class MergeService
{
    /** Days an approval token stays valid. */
    public const TOKEN_TTL_DAYS = 7;

    /** Tables whose company_id moves from secondary to main on conversion (and back on rollback). */
    private const COMPANY_TABLES = [
        'bidhaas', 'mauzos', 'manunuzis', 'matumizis', 'aina_za_matumizi',
        'mtejas', 'masaplayas', 'madenis', 'marejeshos', 'bidhaa_histories',
        'orders', 'shift_sessions', 'stock_takes', 'stock_take_items',
        'stock_take_unmatched', 'stock_adjustments', 'uzalishajis',
        'uzalishaji_gharama', 'banking', 'mengineyo',
        'employee_salaries', 'employee_salary_deductions',
        'product_cleanup_logs', 'activity_logs', 'login_histories',
        'sms_logs', 'payments', 'company_comments',
        'users', 'wafanyakazis',
    ];

    public function __construct(private BranchService $branches)
    {
    }

    /* ─────────────────── identification ─────────────────── */

    /**
     * Identify an existing business by its registered boss email.
     * Returns only non-sensitive identity info to an authenticated primary boss.
     */
    public function identify(User $mainBoss, string $email): array
    {
        $this->assertPrimaryBoss($mainBoss);
        [$boss, $company] = $this->resolveTarget($mainBoss, $email, checkDuplicate: false);

        return [
            'found'                => true,
            'eligible'             => true,
            'company_id'           => (int) $company->id,
            'company_name'         => $company->company_name,
            'branches_count'       => Branch::where('company_id', $company->id)->count(),
            'secondary_boss_name'  => $boss->name,
            'secondary_email'      => $boss->email,
        ];
    }

    /* ─────────────────── request lifecycle ─────────────────── */

    public function createRequest(User $mainBoss, string $email): MergeRequest
    {
        $this->assertPrimaryBoss($mainBoss);
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($mainBoss, $email) {
            [$boss, $company] = $this->resolveTarget($mainBoss, $email, checkDuplicate: true);

            // Lock the secondary company row to serialize concurrent requests.
            Company::whereKey($company->id)->lockForUpdate()->first();

            $active = MergeRequest::where('secondary_company_id', $company->id)
                ->whereIn('status', MergeRequest::ACTIVE_STATUSES)
                ->exists();
            if ($active) {
                throw new MergeException('Kuna ombi la kuunganisha lililopo tayari kwa biashara hii. Angalia hali yake.', 409);
            }

            $plainToken = Str::random(64);
            $branches = Branch::where('company_id', $company->id)->get();

            $request = MergeRequest::create([
                'main_company_id'        => (int) $mainBoss->company_id,
                'secondary_company_id'   => (int) $company->id,
                'requested_by_user_id'   => (int) $mainBoss->id,
                'secondary_boss_user_id' => (int) $boss->id,
                'secondary_email'        => $email,
                'status'                 => MergeRequest::STATUS_PENDING,
                'token_hash'             => hash('sha256', $plainToken),
                'token_expires_at'       => now()->addDays(self::TOKEN_TTL_DAYS),
                'snapshot'               => [
                    'main_company_name'      => $mainBoss->company?->company_name,
                    'secondary_company_name' => $company->company_name,
                    'branches' => $branches->map(fn (Branch $b) => [
                        'id' => (int) $b->id, 'name' => $b->name, 'is_default' => (bool) $b->is_default,
                    ])->values()->all(),
                ],
            ]);

            $request->plain_token = $plainToken; // transient, for the approval email only

            return $request;
        });
    }

    /** Send (or re-send) the approval email for a pending request. Returns the plain token for tests/mailables. */
    public function sendApprovalEmail(MergeRequest $request, string $plainToken): void
    {
        $boss = User::find($request->secondary_boss_user_id);
        $email = $boss?->email ?: $request->secondary_email;
        if (!$email) {
            return;
        }

        try {
            Mail::to($email)->send(new MergeApprovalMail($request, $plainToken));
        } catch (\Throwable $e) {
            Log::warning('Merge approval email failed: ' . $e->getMessage(), [
                'merge_request_id' => $request->id,
            ]);
        }
    }

    /** Public landing preview by email token (expires stale pending requests). */
    public function previewByToken(string $plainToken): MergeRequest
    {
        $request = $this->findByToken($plainToken);
        $this->expireIfStale($request);
        return $request;
    }

    public function approve(int $requestId, User $actor, ?string $plainToken = null, string $via = 'api'): MergeRequest
    {
        $isAdmin = $this->isAdminActor($actor);

        // Expire stale requests outside the transaction so the status sticks.
        // Platform admin may still approve (trusted operator override).
        if (!$isAdmin && $peek = MergeRequest::find($requestId)) {
            $this->expireIfStale($peek);
        }

        return DB::transaction(function () use ($requestId, $actor, $plainToken, $via, $isAdmin) {
            $request = MergeRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MergeException('Ombi halipatikani.', 404);

            $this->assertSecondaryBoss($request, $actor);
            if (!$isAdmin) {
                $this->assertTokenUsable($request, $plainToken);
                $this->expireIfStale($request);
            }

            $approvable = $isAdmin
                ? [$request->isPending(), $request->status === MergeRequest::STATUS_EXPIRED]
                : [$request->isPending()];
            if (!in_array(true, $approvable, true)) {
                throw new MergeException('Ombi hili si pending tena (hali: ' . $request->status . ').', 409);
            }

            $request->update([
                'status'        => MergeRequest::STATUS_APPROVED,
                'responded_at'  => now(),
                'token_used_at' => now(),
                'token_hash'    => null,
                'approved_via'  => $via,
            ]);

            return $request->fresh();
        });
    }

    /** Approve via the email link token (web flow): resolve request by token hash. */
    public function approveByToken(string $plainToken, User $actor, string $via = 'web'): MergeRequest
    {
        $request = $this->findByToken($plainToken);
        return $this->approve((int) $request->id, $actor, $plainToken, $via);
    }

    public function reject(int $requestId, User $actor, ?string $plainToken = null, string $via = 'api'): MergeRequest
    {
        $isAdmin = $this->isAdminActor($actor);
        if (!$isAdmin && $peek = MergeRequest::find($requestId)) {
            $this->expireIfStale($peek);
        }

        return DB::transaction(function () use ($requestId, $actor, $plainToken, $via, $isAdmin) {
            $request = MergeRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MergeException('Ombi halipatikani.', 404);

            $this->assertSecondaryBoss($request, $actor);
            if (!$isAdmin) {
                $this->assertTokenUsable($request, $plainToken);
                $this->expireIfStale($request);
            }

            $rejectable = $isAdmin
                ? [$request->isPending(), $request->status === MergeRequest::STATUS_EXPIRED]
                : [$request->isPending()];
            if (!in_array(true, $rejectable, true)) {
                throw new MergeException('Ombi hili si pending tena (hali: ' . $request->status . ').', 409);
            }

            $request->update([
                'status'        => MergeRequest::STATUS_REJECTED,
                'responded_at'  => now(),
                'token_used_at' => now(),
                'token_hash'    => null,
                'approved_via'  => $via,
            ]);

            return $request->fresh();
        });
    }

    public function rejectByToken(string $plainToken, User $actor, string $via = 'web'): MergeRequest
    {
        $request = $this->findByToken($plainToken);
        return $this->reject((int) $request->id, $actor, $plainToken, $via);
    }

    public function cancel(int $requestId, User $actor): MergeRequest
    {
        $isAdmin = $this->isAdminActor($actor);
        if (!$isAdmin && $peek = MergeRequest::find($requestId)) {
            $this->assertMainBoss($peek, $actor);
            $this->expireIfStale($peek);
        }

        return DB::transaction(function () use ($requestId, $actor, $isAdmin) {
            $request = MergeRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MergeException('Ombi halipatikani.', 404);

            if (!$isAdmin) {
                $this->assertMainBoss($request, $actor);
                $this->expireIfStale($request);
            }

            $cancellable = [MergeRequest::STATUS_PENDING, MergeRequest::STATUS_APPROVED];
            if ($isAdmin) {
                $cancellable[] = MergeRequest::STATUS_EXPIRED;
            }
            if (!in_array($request->status, $cancellable, true)) {
                throw new MergeException('Ombi hili haliwezi kubatilishwa tena (hali: ' . $request->status . ').', 409);
            }

            $request->update([
                'status'        => MergeRequest::STATUS_CANCELLED,
                'responded_at'  => now(),
                'token_used_at' => now(),
                'token_hash'    => null,
            ]);

            return $request->fresh();
        });
    }

    /** Final confirmation by the main owner: executes the branch conversion. */
    public function confirm(int $requestId, User $actor): MergeRequest
    {
        $request = DB::transaction(function () use ($requestId, $actor) {
            $request = MergeRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MergeException('Ombi halipatikani.', 404);

            // Platform admin may confirm from the admin panel; otherwise the
            // main company's primary boss confirms.
            if (!$this->isAdminActor($actor)) {
                $this->assertMainBoss($request, $actor);
            }

            if ($request->isCompleted()) {
                throw new MergeException('Biashara hii tayari imeunganishwa.', 409);
            }
            if (!$request->isApproved()) {
                throw new MergeException('Kuunganisha kunaweza kufanyika baada ya idhini ya mwenye biashara nyingine.', 409);
            }

            $this->executeConversion($request);

            return $request->fresh();
        });

        $this->notifyCompletion($request);

        return $request;
    }

    /* ─────────────────── conversion / rollback ─────────────────── */

    private function executeConversion(MergeRequest $request): void
    {
        $mainId = (int) $request->main_company_id;
        $secondaryId = (int) $request->secondary_company_id;

        $main = Company::whereKey($mainId)->lockForUpdate()->first()
            ?? throw new MergeException('Kampuni kuu haipatikani.', 422);
        $secondary = Company::whereKey($secondaryId)->lockForUpdate()->first()
            ?? throw new MergeException('Biashara ya pili haipatikani.', 422);

        if ($main->merged_into_company_id) {
            throw new MergeException('Kampuni kuu tayari imeunganishwa kwenye kampuni nyingine.', 409);
        }
        if ($secondary->merged_into_company_id) {
            throw new MergeException('Biashara hii tayari imeunganishwa kwenye kampuni nyingine.', 409);
        }
        if ((int) $secondary->id === (int) $main->id) {
            throw new MergeException('Biashara haiwezi kuunganishwa yenyewe.', 422);
        }

        $branchRows = Branch::where('company_id', $secondaryId)->lockForUpdate()->get();
        $convertedIds = $branchRows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $secondaryDefaultId = (int) ($branchRows->firstWhere('is_default', true)?->id
            ?? $branchRows->first()?->id);

        // Capture secondary bosses BEFORE any company_id moves.
        $secondaryBosses = User::where('company_id', $secondaryId)->where('role', 'boss')->get();
        $secondaryBossIds = $secondaryBosses->pluck('id')->map(fn ($id) => (int) $id)->all();
        $secondaryPrimaryBossIds = $secondaryBosses
            ->filter(fn ($u) => empty($u->is_branch_restricted ?? false))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $request->update(['snapshot' => array_merge($request->snapshot ?? [], [
            'secondary_boss_user_ids'       => $secondaryBossIds,
            'secondary_primary_boss_ids'    => $secondaryPrimaryBossIds,
        ])]);

        // 1) Branches move wholesale (ids, names, settings preserved).
        //    Branch codes are unique per company: a converted branch whose
        //    code (e.g. every company's default "MAIN") collides in the main
        //    company gets a disambiguated code ("MAIN-2").
        $takenCodes = Branch::withTrashed()->where('company_id', $mainId)->pluck('code')
            ->filter()->map(fn ($c) => strtoupper((string) $c))->all();
        foreach ($branchRows as $branch) {
            $code = $branch->code;
            if ($code !== null && $code !== '' && in_array(strtoupper((string) $code), $takenCodes, true)) {
                $code = \Illuminate\Support\Str::limit($code . '-' . $branch->id, 50, '');
                $suffix = 1;
                while (in_array(strtoupper($code), $takenCodes, true)) {
                    $code = \Illuminate\Support\Str::limit($branch->code . '-' . $branch->id . '-' . (++$suffix), 50, '');
                }
            }
            if ($code !== null && $code !== '') {
                $takenCodes[] = strtoupper((string) $code);
            }
            $branch->forceFill([
                'company_id'             => $mainId,
                'code'                   => $code,
                'is_default'             => false,
                'merged_from_company_id' => $branch->merged_from_company_id ?: $secondaryId,
                'merged_at'              => now(),
            ])->saveQuietly();
        }

        // 2) Every operational/user row of the secondary company moves with its branches.
        $this->moveCompanyRows($secondaryId, $mainId);

        // 3) Primary secondary boss(es): keep login, become restricted to their former branches.
        //    Already-restricted bosses (from an earlier merge into the secondary
        //    company) keep their existing branch_user rows — still valid.
        $bosses = User::whereIn('id', $secondaryPrimaryBossIds)->get();

        foreach ($bosses as $boss) {
            $update = [
                'is_branch_restricted' => true,
            ];
            if ($secondaryDefaultId) {
                $update['preferred_branch_id'] = $secondaryDefaultId;
            }
            $boss->forceFill($update)->saveQuietly();

            foreach ($convertedIds as $branchId) {
                DB::table('branch_user')->insertOrIgnore([
                    'branch_id'    => $branchId,
                    'user_id'      => $boss->id,
                    'access_level' => 'manager',
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ]);
            }
        }

        // 4) Mark secondary company merged; main keeps its own default branch.
        $secondary->forceFill([
            'merged_into_company_id' => $mainId,
            'merged_at'              => now(),
        ])->saveQuietly();

        $this->branches->ensureDefaultBranch($main);

        $request->update([
            'status'               => MergeRequest::STATUS_COMPLETED,
            'completed_at'         => now(),
            'branch_ids_converted' => $convertedIds,
            'token_hash'           => null,
            'token_used_at'        => now(),
        ]);

        $this->audit($request, 'merge_completed', 'Biashara imeunganishwa (merge completed)');
    }

    /**
     * Reverse a completed merge (artisan branch-merge:rollback). Moves the
     * converted branches and their rows back, unrestricts the secondary boss.
     */
    public function rollback(int $requestId): MergeRequest
    {
        return DB::transaction(function () use ($requestId) {
            $request = MergeRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MergeException('Ombi halipatikani.', 404);

            if ($request->status !== MergeRequest::STATUS_COMPLETED) {
                throw new MergeException('Kurudisha nyuma kunawezekana tu kwa ombi lililokamilika.', 409);
            }

            $mainId = (int) $request->main_company_id;
            $secondaryId = (int) $request->secondary_company_id;
            $branchIds = array_map('intval', $request->branch_ids_converted ?? []);

            $secondary = Company::whereKey($secondaryId)->lockForUpdate()->first();
            if (!$secondary) {
                throw new MergeException('Biashara ya pili haipatikani tena.', 422);
            }

            // Branches back to the secondary company; restore its default flag
            // on the branch recorded as default in the snapshot.
            $snapshotDefaultId = null;
            foreach (($request->snapshot['branches'] ?? []) as $b) {
                if (!empty($b['is_default'])) {
                    $snapshotDefaultId = (int) $b['id'];
                }
            }
            foreach (Branch::whereIn('id', $branchIds)->lockForUpdate()->get() as $branch) {
                $branch->forceFill([
                    'company_id' => $secondaryId,
                    'is_default' => $snapshotDefaultId !== null && (int) $branch->id === $snapshotDefaultId,
                ])->saveQuietly();
            }

            // Rows of the converted branches back to the secondary company.
            foreach (self::COMPANY_TABLES as $table) {
                if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'company_id')) {
                    continue;
                }
                if (Schema::hasColumn($table, 'branch_id')) {
                    DB::table($table)
                        ->where('company_id', $mainId)
                        ->whereIn('branch_id', $branchIds)
                        ->update(['company_id' => $secondaryId]);
                }
            }

            // Bosses captured at conversion time move back; only those who were
            // primary before the merge become unrestricted again (and lose
            // their branch_user rows). Previously restricted bosses keep both.
            $allBossIds = $request->snapshot['secondary_boss_user_ids'] ?? [];
            if ($allBossIds === [] && $request->secondary_boss_user_id) {
                $allBossIds = [(int) $request->secondary_boss_user_id];
            }
            $primaryBossIds = $request->snapshot['secondary_primary_boss_ids'] ?? $allBossIds;
            foreach (User::whereIn('id', $allBossIds)->get() as $boss) {
                $isPrimary = in_array((int) $boss->id, array_map('intval', (array) $primaryBossIds), true);
                $boss->forceFill([
                    'company_id'           => $secondaryId,
                    'is_branch_restricted' => $isPrimary ? false : $boss->is_branch_restricted,
                    'preferred_branch_id'  => $snapshotDefaultId ?: $boss->preferred_branch_id,
                ])->saveQuietly();
                if ($isPrimary && Schema::hasTable('branch_user')) {
                    DB::table('branch_user')->where('user_id', $boss->id)->delete();
                }
            }

            $secondary->forceFill([
                'merged_into_company_id' => null,
                'merged_at'              => null,
            ])->saveQuietly();

            $request->update([
                'status'       => MergeRequest::STATUS_ROLLED_BACK,
                'completed_at' => null,
            ]);

            return $request->fresh();
        });
    }

    /* ─────────────────── helpers ─────────────────── */

    /** @return array{0:User,1:Company} */
    private function resolveTarget(User $mainBoss, string $email, bool $checkDuplicate): array
    {
        $email = strtolower(trim($email));

        $boss = User::where('email', $email)->where('role', 'boss')->first()
            ?? User::where('email', $email)->first();

        if (!$boss) {
            throw new MergeException('Hakuna akaunti ya biashara iliyosajiliwa kwa barua pepe hii.', 404);
        }

        $company = $boss->company;
        if (!$company) {
            throw new MergeException('Akaunti hii haijaunganishwa na biashara yoyote.', 422);
        }

        if ((int) $company->id === (int) $mainBoss->company_id) {
            throw new MergeException('Hii tayari ni akaunti yako kuu. Tafadhali weka barua pepe ya biashara nyingine.', 422);
        }

        $mainCompany = Company::find((int) $mainBoss->company_id);
        if ($mainCompany?->merged_into_company_id) {
            throw new MergeException('Kampuni yako kuu tayari imeunganishwa kwenye kampuni nyingine.', 409);
        }

        if ($company->merged_into_company_id) {
            throw new MergeException('Biashara hii tayari imeunganishwa kwenye kampuni nyingine.', 409);
        }

        if ($checkDuplicate) {
            $active = MergeRequest::where('secondary_company_id', $company->id)
                ->whereIn('status', MergeRequest::ACTIVE_STATUSES)
                ->exists();
            if ($active) {
                throw new MergeException('Kuna ombi la kuunganisha lililopo tayari kwa biashara hii.', 409);
            }
        }

        return [$boss, $company];
    }

    private function assertPrimaryBoss(User $actor): void
    {
        if (!$this->branches->isPrimaryBoss($actor)) {
            throw new MergeException('Ni boss mkuu wa kampuni pekee anayeweza kuunganisha biashara.', 403);
        }
    }

    private function assertMainBoss(MergeRequest $request, User $actor): void
    {
        $this->assertPrimaryBoss($actor);
        if ((int) $actor->company_id !== (int) $request->main_company_id) {
            throw new MergeException('Ombi hili si la kampuni yako.', 403);
        }
    }

    public function isAdminActor(User $actor): bool
    {
        return strtolower((string) ($actor->role ?? '')) === 'admin';
    }

    private function assertSecondaryBoss(MergeRequest $request, User $actor): void
    {
        // Platform admin (admin panel) may approve/reject on behalf of the
        // secondary business — a trusted operator override alongside the
        // email-token flow.
        if ($this->isAdminActor($actor)) {
            return;
        }
        if (!$this->branches->isBossUser($actor)) {
            throw new MergeException('Ni mwenye biashara (boss) wa biashara husika pekee anayeweza kukubali au kukataa.', 403);
        }
        if ((int) $actor->company_id !== (int) $request->secondary_company_id
            && (int) $actor->id !== (int) $request->secondary_boss_user_id) {
            throw new MergeException('Huna ruhusa ya kujibu ombi hili. Lazima uingie na akaunti ya biashara iliyolengwa.', 403);
        }
    }

    private function assertTokenUsable(MergeRequest $request, ?string $plainToken): void
    {
        // Authenticated in-app responses may omit the token; the email-link
        // flow always passes one and it must match, be unused and unexpired.
        if ($plainToken !== null && $plainToken !== '') {
            if ($request->token_used_at || !$request->token_hash) {
                throw new MergeException('Kiungo hiki cha idhini tayari kimetumika.', 410);
            }
            if (!hash_equals((string) $request->token_hash, hash('sha256', $plainToken))) {
                throw new MergeException('Kiungo cha idhini si sahihi.', 403);
            }
        }
    }

    private function expireIfStale(MergeRequest $request): void
    {
        if ($request->isPending() && $request->isTokenExpired()) {
            $request->update([
                'status'        => MergeRequest::STATUS_EXPIRED,
                'token_used_at' => now(),
                'token_hash'    => null,
            ]);
            throw new MergeException('Kiungo cha idhini kimesh expire. Ombi limetengwa kama limeisha muda; mwenye biashara kuu anaweza kutuma ombi jipya.', 410);
        }
    }

    private function findByToken(string $plainToken): MergeRequest
    {
        $request = MergeRequest::where('token_hash', hash('sha256', $plainToken))->first();
        if (!$request) {
            throw new MergeException('Kiungo cha idhini si sahihi au tayari kimetumika.', 404);
        }
        return $request;
    }

    private function moveCompanyRows(int $fromCompanyId, int $toCompanyId): void
    {
        foreach (self::COMPANY_TABLES as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            DB::table($table)->where('company_id', $fromCompanyId)->update(['company_id' => $toCompanyId]);
        }
    }

    private function audit(MergeRequest $request, string $type, string $description): void
    {
        try {
            if (!Schema::hasTable('activity_logs')) {
                return;
            }
            $boss = User::find($request->requested_by_user_id);
            \App\Models\ActivityLog::create([
                'company_id'    => $request->main_company_id,
                'user_id'       => $request->requested_by_user_id,
                'mfanyakazi_id' => null,
                'user_name'     => $boss?->name ?? 'Mfumo',
                'user_role'     => 'boss',
                'activity_type' => $type,
                'description'   => $description . ' (merge_request #' . $request->id . ')',
                'model_type'    => MergeRequest::class,
                'model_id'      => $request->id,
                'created_at'    => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Merge audit log failed: ' . $e->getMessage());
        }
    }

    private function notifyCompletion(MergeRequest $request): void
    {
        try {
            $mainBoss = User::find($request->requested_by_user_id);
            if ($mainBoss?->email) {
                Mail::to($mainBoss->email)->send(new MergeCompletedMail($request));
            }
            $secondaryBoss = User::find($request->secondary_boss_user_id);
            if ($secondaryBoss?->email && $secondaryBoss->email !== $mainBoss?->email) {
                Mail::to($secondaryBoss->email)->send(new MergeCompletedMail($request, secondary: true));
            }
        } catch (\Throwable $e) {
            Log::warning('Merge completion email failed: ' . $e->getMessage());
        }
    }
}
