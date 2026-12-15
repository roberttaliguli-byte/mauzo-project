<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\BranchContext;
use App\Services\BranchService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Branch CRUD + switching + combined (all-branches) reporting.
 *
 * Authorization (enforced here, server-side):
 *  - Boss: every branch of the company; create/delete/activate/deactivate;
 *    combined reports.
 *  - Employee branch-manager (uwezo=mkubwa + assigned): edit own branch info.
 *  - Employee: only assigned branches.
 */
class BranchesApiController extends Controller
{
    public function __construct(private BranchService $branches)
    {
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/branches
     ───────────────────────────────────────────────────── */
    public function index(Request $request)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }

        $branches = $this->branches->authorizedBranches($actor);
        $ctx = app(BranchContext::class);

        return response()->json([
            'success' => true,
            'data'    => $branches->map(function (Branch $b) use ($ctx) {
                return $b->toPayload([
                    'is_current'      => $ctx->hasSpecificBranch() && (int) $ctx->branchId() === (int) $b->id,
                    'products_count'  => $this->countInBranch('bidhaas', $b->id),
                    'employees_count' => $this->countInBranch('branch_mfanyakazi', $b->id),
                ]);
            })->values(),
            'current_branch_id' => $ctx->branchId(),
            'is_combined'       => $ctx->isAll(),
            'can_view_all'      => $this->branches->isPrimaryBoss($actor),
            'can_manage'        => $this->branches->isPrimaryBoss($actor),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/branches  (boss only)
     ───────────────────────────────────────────────────── */
    public function store(Request $request)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ni boss pekee anayeweza kuunda tawi.', 403);
        }

        $v = validator($request->all(), $this->rules($actor, true));
        if ($v->fails()) {
            return $this->invalid($v);
        }

        $data = $v->validated();
        $data['company_id'] = (int) $actor->company_id;
        $data['is_active']  = $data['is_active'] ?? true;
        $data['is_default'] = false;

        if (!empty($data['code'])) {
            $exists = Branch::withTrashed()->where('company_id', $actor->company_id)
                ->where('code', $data['code'])->exists();
            if ($exists) {
                return $this->err('Code hii ya tawi tayari inatumika.', 422);
            }
        }

        $branch = Branch::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Tawi limeundwa!',
            'data'    => $branch->toPayload(),
        ], 201);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/branches/{id}
     ───────────────────────────────────────────────────── */
    public function show(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }

        $branch = $this->findAuthorized($actor, (int) $id);
        if (!$branch) {
            return $this->err('Tawi halipatikani.', 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $branch->toPayload([
                'products_count'  => $this->countInBranch('bidhaas', $branch->id),
                'employees_count' => $this->countInBranch('branch_mfanyakazi', $branch->id),
            ]),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | PUT/PATCH /api/branches/{id}
     ───────────────────────────────────────────────────── */
    public function update(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }

        $branch = $this->findAuthorized($actor, (int) $id);
        if (!$branch) {
            return $this->err('Tawi halipatikani.', 404);
        }

        $isBoss = $this->branches->isPrimaryBoss($actor);
        if (!$isBoss && !$this->branches->canManageBranch($actor, $branch)) {
            return $this->err('Huna ruhusa ya kubadilisha tawi hili.', 403);
        }

        $v = validator($request->all(), $this->rules($actor, false));
        if ($v->fails()) {
            return $this->invalid($v);
        }

        $data = $v->validated();
        unset($data['company_id']);

        if (!$isBoss) {
            // Managers may edit branch details, not lifecycle/default flags.
            unset($data['is_active'], $data['is_default'], $data['code']);
        }

        if (!empty($data['code']) && $data['code'] !== $branch->code) {
            $exists = Branch::withTrashed()->where('company_id', $actor->company_id)
                ->where('code', $data['code'])
                ->whereKeyNot($branch->id)
                ->exists();
            if ($exists) {
                return $this->err('Code hii ya tawi tayari inatumika.', 422);
            }
        }

        if ($isBoss && array_key_exists('is_active', $data) && !$data['is_active'] && $branch->is_default) {
            return $this->err('Tawi la msingi (default) haliwezi kuzimwa.', 422);
        }

        if ($isBoss && $branch->is_default
            && array_key_exists('is_default', $data) && !$data['is_default']) {
            return $this->err('Chagua tawi lingine kuwa la msingi kwanza.', 422);
        }

        DB::transaction(function () use ($branch, $data, $isBoss, $actor) {
            if ($isBoss && !empty($data['is_default'])) {
                Branch::where('company_id', $actor->company_id)
                    ->whereKeyNot($branch->id)
                    ->update(['is_default' => false]);
            }
            $branch->fill($data)->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'Tawi limesasishwa!',
            'data'    => $branch->fresh()->toPayload(),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | DELETE /api/branches/{id}  (boss only + password confirmation, empty branches only)
     | Body: { password } — the boss must re-enter their account password.
     ───────────────────────────────────────────────────── */
    public function destroy(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ni boss pekee anayeweza kufuta tawi.', 403);
        }

        $branch = Branch::where('company_id', $actor->company_id)->find($id);
        if (!$branch) {
            return $this->err('Tawi halipatikani.', 404);
        }

        // Password confirmation is mandatory before any deletion.
        $password = (string) $request->input('password', '');
        if ($password === '') {
            return $this->err('Weka neno lako la siri kuthibitisha kufuta tawi.', 422);
        }
        if (!Hash::check($password, $actor->password ?? '')) {
            return $this->err('Neno la siri si sahihi. Tawi halikufutwa.', 403);
        }
        if ($branch->is_default) {
            return $this->err('Tawi la msingi haliwezi kufutwa.', 422);
        }

        $recordTables = [
            'bidhaas', 'mauzos', 'manunuzis', 'matumizis', 'mtejas', 'masaplayas',
            'madenis', 'marejeshos', 'orders', 'shift_sessions', 'stock_takes',
            'uzalishajis', 'banking', 'mengineyo', 'bidhaa_histories',
        ];
        foreach ($recordTables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'branch_id')
                && DB::table($table)->where('branch_id', $branch->id)->exists()) {
                return $this->err(
                    'Tawi hili lina rekodi za biashara, haliwezi kufutwa. Lizime badala yake (deactivate).',
                    422
                );
            }
        }

        $branch->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tawi limefutwa!',
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/branches/trashed  (primary boss only)
     | Deleted branches that can still be retrieved (restored).
     ───────────────────────────────────────────────────── */
    public function trashed(Request $request)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ni boss mkuu pekee anayeweza kuona matawi yaliyofutwa.', 403);
        }

        $rows = Branch::onlyTrashed()
            ->where('company_id', $actor->company_id)
            ->orderByDesc('deleted_at')
            ->get()
            ->map(fn (Branch $b) => $b->toPayload([
                'deleted_at' => $b->deleted_at?->toIso8601String(),
            ]));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/branches/{id}/restore  (primary boss only)
     | Retrieve a soft-deleted branch. The main (default) branch can
     | never be deleted, so it never needs restoring.
     ───────────────────────────────────────────────────── */
    public function restore(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ni boss mkuu pekee anayeweza kurejesha tawi.', 403);
        }

        $branch = Branch::onlyTrashed()
            ->where('company_id', $actor->company_id)
            ->find($id);
        if (!$branch) {
            return $this->err('Tawi lililofutwa halipatikani.', 404);
        }

        // Code uniqueness still applies against active branches.
        if (!empty($branch->code)) {
            $collision = Branch::where('company_id', $actor->company_id)
                ->where('code', $branch->code)
                ->whereKeyNot($branch->id)
                ->exists();
            if ($collision) {
                return $this->err('Code ya tawi hili sasa inatumika na tawi lingine. Badilisha code ya tawi jingine kwanza au futa tawi hili kabisa.', 422);
            }
        }

        $branch->restore();

        return response()->json([
            'success' => true,
            'message' => 'Tawi limerejeshwa: ' . $branch->name,
            'data'    => $branch->fresh()->toPayload(),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/branches/{id}/activate|deactivate  (boss only)
     ───────────────────────────────────────────────────── */
    public function activate(Request $request, $id)
    {
        return $this->setActive($request, (int) $id, true);
    }

    public function deactivate(Request $request, $id)
    {
        return $this->setActive($request, (int) $id, false);
    }

    private function setActive(Request $request, int $id, bool $active)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ni boss pekee anayeweza kubadilisha hali ya tawi.', 403);
        }

        $branch = Branch::where('company_id', $actor->company_id)->find($id);
        if (!$branch) {
            return $this->err('Tawi halipatikani.', 404);
        }
        if (!$active && $branch->is_default) {
            return $this->err('Tawi la msingi (default) haliwezi kuzimwa.', 422);
        }

        $branch->update(['is_active' => $active]);

        return response()->json([
            'success' => true,
            'message' => $active ? 'Tawi limewashwa!' : 'Tawi limezimwa!',
            'data'    => $branch->fresh()->toPayload(),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/branches/{id}/switch
     | Remember this branch as the actor's preferred branch.
     ───────────────────────────────────────────────────── */
    public function switchBranch(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }

        if ((string) $id === 'all') {
            if (!$this->branches->isPrimaryBoss($actor)) {
                return $this->err('Muunganiko wa matawi yote unaruhusiwa kwa boss pekee.', 403);
            }
            if ($request->hasSession()) {
                $request->session()->put('active_branch_id', 'all');
            }
            return response()->json([
                'success'  => true,
                'message'  => 'Unaona matawi yote (muunganiko).',
                'data'     => null,
                'combined' => true,
                'context'  => $this->contextPayload($actor),
            ]);
        }

        $branch = $this->findAuthorized($actor, (int) $id);
        if (!$branch) {
            return $this->err('Tawi halipatikani au huna ruhusa kulitumia.', 404);
        }
        if (!$branch->is_active) {
            return $this->err('Tawi hili limezimwa.', 403);
        }

        $this->branches->rememberPreferredBranch($actor, $branch);
        if ($request->hasSession()) {
            $request->session()->put('active_branch_id', (int) $branch->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tawi limebadilishwa: ' . $branch->name,
            'data'    => $branch->toPayload(),
            'combined' => false,
            'context' => $this->contextPayload($actor, $branch),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/branches/combined   (boss only)
     | GET /api/branches/comparison (boss only)
     | Combined totals + per-branch breakdown for a period.
     | ?from=YYYY-MM-DD&to=YYYY-MM-DD (default: current month)
     ───────────────────────────────────────────────────── */
    public function combined(Request $request)
    {
        return $this->combinedReport($request, false);
    }

    public function comparison(Request $request)
    {
        return $this->combinedReport($request, true);
    }

    private function combinedReport(Request $request, bool $ranked)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$this->branches->isPrimaryBoss($actor)) {
            return $this->err('Ripoti za matawi yote ni za boss pekee.', 403);
        }

        $v = validator($request->all(), [
            'from' => 'nullable|date',
            'to'   => 'nullable|date|after_or_equal:from',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }

        $from = $request->filled('from')
            ? Carbon::parse($request->from)->startOfDay()
            : Carbon::now()->startOfMonth();
        $to = $request->filled('to')
            ? Carbon::parse($request->to)->endOfDay()
            : Carbon::now()->endOfDay();

        $companyId = (int) $actor->company_id;

        // Matawi Yote: full consolidated sections from the shared service.
        // Rows keep the legacy alias keys (sales/purchases/…) for older clients.
        $report = app(\App\Services\ConsolidatedReportService::class)->generate($companyId, $from, $to);
        $rows = collect($report['branches']);

        if ($ranked) {
            $rows = $rows->sortByDesc('sales')->values();
            $rows = $rows->map(function ($row, $i) {
                $row['rank'] = $i + 1;
                return $row;
            });
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'from'     => $report['from'],
                'to'       => $report['to'],
                'branches' => $rows->values(),
                'totals'   => $report['totals'],
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | Unganisha Biashara Zilizopo (email-based merging)
     ───────────────────────────────────────────────────── */

    /** POST /api/branches/merge-requests/identify {email} */
    public function identifyMerge(Request $request)
    {
        return $this->mergeCall($request, function ($actor) use ($request) {
            $v = validator($request->all(), ['email' => 'required|email|max:255']);
            if ($v->fails()) {
                return $this->invalid($v);
            }
            $result = app(\App\Services\MergeService::class)->identify($actor, $v->validated()['email']);
            return response()->json(['success' => true, 'data' => $result]);
        });
    }

    /** GET /api/branches/merge-requests — requests initiated by my company */
    public function mergeRequests(Request $request)
    {
        return $this->mergeCall($request, function ($actor) {
            $this->assertMergeBoss($actor, primary: true);
            $rows = \App\Models\MergeRequest::where('main_company_id', $actor->company_id)
                ->latest()->get()
                ->map(fn ($r) => $r->toPayload());
            return response()->json(['success' => true, 'data' => $rows]);
        });
    }

    /** GET /api/branches/merge-requests/incoming — requests targeting my company */
    public function mergeIncoming(Request $request)
    {
        return $this->mergeCall($request, function ($actor) {
            if (!$this->branches->isBossUser($actor)) {
                return $this->err('Ni boss pekee anayeweza kuona maombi ya kuunganisha.', 403);
            }
            $rows = \App\Models\MergeRequest::where('secondary_company_id', $actor->company_id)
                ->latest()->get()
                ->map(fn ($r) => $r->toPayload());
            return response()->json(['success' => true, 'data' => $rows]);
        });
    }

    /** POST /api/branches/merge-requests {email} */
    public function storeMergeRequest(Request $request)
    {
        return $this->mergeCall($request, function ($actor) use ($request) {
            $v = validator($request->all(), ['email' => 'required|email|max:255']);
            if ($v->fails()) {
                return $this->invalid($v);
            }
            $service = app(\App\Services\MergeService::class);
            $mergeRequest = $service->createRequest($actor, $v->validated()['email']);
            $service->sendApprovalEmail($mergeRequest, $mergeRequest->plain_token ?? '');

            $this->notifyMergeCompanies(
                $request,
                $mergeRequest,
                [$mergeRequest->secondary_company_id],
                'merge.requested',
                'Ombi la kuunganisha biashara',
                'Kampuni ya ' . ($mergeRequest->mainCompany?->company_name ?? 'nyingine')
                    . ' imeomba kuunganishwa na biashara yako. Angalia ombi sasa.',
                'important'
            );

            return response()->json([
                'success' => true,
                'message' => 'Ombi limetumwa! Barua pepe ya idhini imetumwa kwa biashara husika.',
                'data'    => $mergeRequest->toPayload(),
            ], 201);
        });
    }

    /** POST /api/branches/merge-requests/{id}/approve {token?} */
    public function approveMergeRequest(Request $request, $id)
    {
        return $this->mergeCall($request, function ($actor) use ($request, $id) {
            $r = app(\App\Services\MergeService::class)
                ->approve((int) $id, $actor, $request->input('token'), 'api');
            $this->notifyMergeCompanies(
                $request,
                $r,
                [(int) $r->main_company_id, (int) $r->secondary_company_id],
                'merge.approved',
                'Kuunganishwa kumeidhinishwa',
                'Ombi la kuunganisha biashara limeidhinishwa. Mmiliki mkuu sasa anaweza kuthibitisha kuunganisha.',
                'important'
            );
            return response()->json([
                'success' => true,
                'message' => 'Umeiidhinisha kuunganishwa. Mmiliki mkuu sasa anaweza kuthibitisha kuunganisha.',
                'data'    => $r->toPayload(),
            ]);
        });
    }

    /** POST /api/branches/merge-requests/{id}/reject {token?} */
    public function rejectMergeRequest(Request $request, $id)
    {
        return $this->mergeCall($request, function ($actor) use ($request, $id) {
            $r = app(\App\Services\MergeService::class)
                ->reject((int) $id, $actor, $request->input('token'), 'api');
            $this->notifyMergeCompanies(
                $request,
                $r,
                [(int) $r->main_company_id, (int) $r->secondary_company_id],
                'merge.rejected',
                'Ombi limekataliwa',
                'Ombi la kuunganisha biashara limekataliwa. Hakuna mabadiliko yaliyofanyika.',
                'info'
            );
            return response()->json([
                'success' => true,
                'message' => 'Ombi limekataliwa. Hakuna mabadiliko yaliyofanyika.',
                'data'    => $r->toPayload(),
            ]);
        });
    }

    /** POST /api/branches/merge-requests/{id}/cancel */
    public function cancelMergeRequest(Request $request, $id)
    {
        return $this->mergeCall($request, function ($actor) use ($request, $id) {
            $r = app(\App\Services\MergeService::class)->cancel((int) $id, $actor);
            $this->notifyMergeCompanies(
                $request,
                $r,
                [(int) $r->main_company_id, (int) $r->secondary_company_id],
                'merge.cancelled',
                'Ombi limebatilishwa',
                'Ombi la kuunganisha biashara limebatilishwa.',
                'info'
            );
            return response()->json([
                'success' => true,
                'message' => 'Ombi limebatilishwa.',
                'data'    => $r->toPayload(),
            ]);
        });
    }

    /** POST /api/branches/merge-requests/{id}/confirm — execute the merge */
    public function confirmMergeRequest(Request $request, $id)
    {
        return $this->mergeCall($request, function ($actor) use ($request, $id) {
            $r = app(\App\Services\MergeService::class)->confirm((int) $id, $actor);
            $this->notifyMergeCompanies(
                $request,
                $r,
                [(int) $r->main_company_id, (int) $r->secondary_company_id],
                'merge.completed',
                'Biashara imeunganishwa',
                'Biashara imeunganishwa kikamilifu na sasa ni tawi chini ya kampuni kuu.',
                'important'
            );
            return response()->json([
                'success' => true,
                'message' => 'Biashara imeunganishwa! Sasa ni tawi chini ya kampuni yako.',
                'data'    => $r->toPayload(),
            ]);
        });
    }

    private function notifyMergeCompanies(Request $request, $mergeRequest, array $companyIds, string $type, string $title, string $body, string $priority): void
    {
        try {
            $service = app(\App\Services\NotificationService::class);
            foreach (array_unique(array_filter($companyIds)) as $companyId) {
                $service->send(
                    (int) $companyId,
                    null,
                    ['boss'],
                    $type,
                    $title,
                    $body,
                    [
                        'route' => '/home/merge',
                        'merge_request_id' => $mergeRequest->id ?? null,
                        'main_company_id' => $mergeRequest->main_company_id ?? null,
                        'secondary_company_id' => $mergeRequest->secondary_company_id ?? null,
                    ],
                    $service->actorRef($request->user()),
                    $priority
                );
            }
        } catch (\Throwable $e) {
            \Log::warning('Merge push failed: ' . $e->getMessage());
        }
    }

    private function assertMergeBoss($actor, bool $primary): void
    {
        $ok = $primary
            ? $this->branches->isPrimaryBoss($actor)
            : $this->branches->isBossUser($actor);
        if (!$ok) {
            throw new \App\Exceptions\MergeException('Huna ruhusa ya kufanya kitendo hiki.', 403);
        }
    }

    private function mergeCall(Request $request, callable $call)
    {
        $actor = $request->user();
        if (!$actor?->company_id) {
            return $this->err403();
        }
        if (!$actor instanceof \App\Models\User) {
            return $this->err('Ni boss (mtumiaji wa web) pekee anayeweza kuunganisha biashara.', 403);
        }
        try {
            return $call($actor);
        } catch (\App\Exceptions\MergeException $e) {
            return $this->err($e->getMessage(), $e->status);
        }
    }

    /* ───────────────────────── helpers ───────────────────────── */

    private function rules($actor, bool $creating): array
    {
        return [
            'name'       => ($creating ? 'required' : 'sometimes') . '|string|max:255',
            'code'       => 'nullable|string|max:50|regex:/^[A-Za-z0-9_-]+$/',
            'location'   => 'nullable|string|max:255',
            'region'     => 'nullable|string|max:255',
            'phone'      => 'nullable|string|max:30',
            'email'      => 'nullable|email|max:255',
            'address'    => 'nullable|string|max:500',
            'maelezo'    => 'nullable|string|max:1000',
            'is_active'  => 'nullable|boolean',
            'is_default' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ];
    }

    private function findAuthorized($actor, int $id): ?Branch
    {
        $branch = Branch::where('company_id', (int) $actor->company_id)->find($id);
        if (!$branch || !$this->branches->canAccess($actor, $branch)) {
            return null;
        }
        return $branch;
    }

    private function contextPayload($actor, ?Branch $current = null): array
    {
        return $this->branches->actorPayload($actor, $current);
    }

    private function countInBranch(string $table, int $branchId, ?int $companyId = null): int
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'branch_id')) {
            return 0;
        }
        $q = DB::table($table)->where('branch_id', $branchId);
        if ($companyId && Schema::hasColumn($table, 'company_id')) {
            $q->where('company_id', $companyId);
        }
        return (int) $q->count();
    }

    private function sumBranch(string $table, int $branchId, int $companyId, string $column, $from = null, $to = null, ?callable $extra = null): float
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'branch_id') || !Schema::hasColumn($table, $column)) {
            return 0.0;
        }
        $q = DB::table($table)
            ->where('branch_id', $branchId)
            ->where('company_id', $companyId);
        if ($extra) {
            $extra($q);
        }
        if ($from && $to && Schema::hasColumn($table, 'created_at')) {
            $q->whereBetween('created_at', [$from, $to]);
        }
        return (float) $q->sum($column);
    }

    private function cogsForBranch(int $branchId, int $companyId, $from, $to): float
    {
        if (!Schema::hasTable('mauzos') || !Schema::hasColumn('mauzos', 'branch_id')) {
            return 0.0;
        }
        return (float) DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->where('mauzos.branch_id', $branchId)
            ->whereBetween('mauzos.created_at', [$from, $to])
            ->sum(DB::raw('mauzos.idadi * COALESCE(bidhaas.bei_nunua,0)'));
    }

    private function err403()
    {
        return response()->json([
            'success' => false,
            'message' => 'Akaunti yako haijaunganishwa na kampuni.',
        ], 403);
    }

    private function err(string $msg, int $code = 422)
    {
        return response()->json(['success' => false, 'message' => $msg], $code);
    }

    private function invalid($validator)
    {
        return response()->json([
            'success' => false,
            'errors'  => $validator->errors(),
            'message' => $validator->errors()->first(),
        ], 422);
    }
}
