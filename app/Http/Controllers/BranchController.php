<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\BranchesApiController;
use App\Models\Branch;
use App\Services\BranchContext;
use App\Services\BranchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Web branch management + switching. Write operations are delegated to the
 * API controller so web and API share exactly one authorization logic;
 * browser requests get redirects/flash, JSON requests get the API response.
 */
class BranchController extends Controller
{
    public function __construct(private BranchService $branches)
    {
    }

    private function actor()
    {
        return Auth::guard('web')->user()
            ?? Auth::guard('mfanyakazi')->user()
            ?? Auth::guard('admin')->user()
            ?? request()->user();
    }

    public function index(Request $request)
    {
        $actor = $this->actor();
        if (!$actor?->company_id) {
            return redirect()->route('login');
        }

        if ($request->expectsJson()) {
            return app(BranchesApiController::class)->index($request);
        }

        $branches = $this->branches->authorizedBranches($actor);
        $counts = [];
        foreach ($branches as $branch) {
            $counts[$branch->id] = [
                'products'  => Schema::hasTable('bidhaas') && Schema::hasColumn('bidhaas', 'branch_id')
                    ? DB::table('bidhaas')->where('branch_id', $branch->id)->count() : 0,
                'employees' => Schema::hasTable('branch_mfanyakazi')
                    ? DB::table('branch_mfanyakazi')->where('branch_id', $branch->id)->count() : 0,
            ];
        }

        $mergeOutgoing = collect();
        $mergeIncoming = collect();
        if ($actor instanceof \App\Models\User && $this->branches->isBossUser($actor)) {
            $mergeIncoming = \App\Models\MergeRequest::where('secondary_company_id', $actor->company_id)
                ->latest()->take(10)->get();
            if ($this->branches->isPrimaryBoss($actor)) {
                $mergeOutgoing = \App\Models\MergeRequest::where('main_company_id', $actor->company_id)
                    ->latest()->take(20)->get();
            }
        }

        $trashedBranches = collect();
        if ($this->branches->isPrimaryBoss($actor)) {
            try {
                $trashedBranches = Branch::onlyTrashed()
                    ->where('company_id', $actor->company_id)
                    ->orderByDesc('deleted_at')
                    ->get();
            } catch (\Throwable $e) {
                $trashedBranches = collect();
            }
        }

        return view('branches.index', [
            'branches'      => $branches,
            'counts'        => $counts,
            'isBoss'        => $this->branches->isPrimaryBoss($actor),
            'activeBranch'  => app(BranchContext::class)->branch(),
            'mergeOutgoing' => $mergeOutgoing,
            'mergeIncoming' => $mergeIncoming,
            'trashedBranches' => $trashedBranches,
        ]);
    }

    public function store(Request $request)
    {
        return $this->delegate($request, fn () => app(BranchesApiController::class)->store($request));
    }

    public function update(Request $request, $branch)
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;
        return $this->delegate($request, fn () => app(BranchesApiController::class)->update($request, $id));
    }

    public function destroy(Request $request, $branch)
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;
        return $this->delegate($request, fn () => app(BranchesApiController::class)->destroy($request, $id));
    }

    public function restore(Request $request, $branch)
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;
        return $this->delegate($request, fn () => app(BranchesApiController::class)->restore($request, $id));
    }

    public function activate(Request $request, $branch)
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;
        return $this->delegate($request, fn () => app(BranchesApiController::class)->activate($request, $id));
    }

    public function deactivate(Request $request, $branch)
    {
        $id = $branch instanceof Branch ? $branch->id : $branch;
        return $this->delegate($request, fn () => app(BranchesApiController::class)->deactivate($request, $id));
    }

    /**
     * Switch active branch. Accepts {branch} route param (API-style) or a
     * branch_id form field (web layout selector).
     */
    public function switchBranch(Request $request, $branch = null)
    {
        $actor = $this->actor();
        if (!$actor?->company_id) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Akaunti yako haijaunganishwa na kampuni.'], 403)
                : redirect()->route('login');
        }

        $id = $branch ?? $request->input('branch_id');
        if ($id === null || $id === '') {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Chagua tawi.'], 422)
                : redirect()->back()->with('error', 'Chagua tawi.');
        }

        // Combined mode is report-only and API-driven; web always works in one branch.
        if ((string) $id === 'all' && !$request->expectsJson()) {
            return redirect()->back()->with('error', 'Muunganiko wa matawi yote unapatikana kupitia ripoti za API.');
        }

        // API controller expects a Sanctum user; on web the actor comes from guards.
        $request->setUserResolver(fn () => $actor);

        $response = app(BranchesApiController::class)->switchBranch($request, $id);

        if ($request->expectsJson()) {
            return $response;
        }

        $payload = json_decode($response->getContent(), true);
        if (($payload['success'] ?? false) === true) {
            $request->session()->put('active_branch_id', (int) $id);
            return redirect()->back()
                ->with('success', $payload['message'] ?? 'Tawi limebadilishwa.');
        }

        return redirect()->back()
            ->with('error', $payload['message'] ?? 'Imeshindikana kubadilisha tawi.');
    }

    /**
     * Matawi Yote — consolidated all-branches overview (boss only, read-only).
     * Individual branch pages keep working per-branch; nothing is ever recorded
     * against Matawi Yote.
     */
    public function consolidated(Request $request)
    {
        $actor = $this->actor();
        if (!$actor?->company_id) {
            return redirect()->route('login');
        }

        if (!$this->branches->isPrimaryBoss($actor)) {
            return redirect()->route('branches.index')
                ->with('error', 'Matawi Yote ni kwa boss mkuu pekee. Unaweza kutumia tawi ulilopewa tu.');
        }

        $validated = $request->validate([
            'from' => 'nullable|date',
            'to'   => 'nullable|date|after_or_equal:from',
        ]);

        $from = !empty($validated['from'])
            ? \Carbon\Carbon::parse($validated['from'])->startOfDay()
            : \Carbon\Carbon::now()->startOfMonth();
        $to = !empty($validated['to'])
            ? \Carbon\Carbon::parse($validated['to'])->endOfDay()
            : \Carbon\Carbon::now()->endOfDay();

        $report = app(\App\Services\ConsolidatedReportService::class)
            ->generate((int) $actor->company_id, $from, $to);

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'data' => $report]);
        }

        return view('branches.consolidated', [
            'report' => $report,
            'from'   => $from,
            'to'     => $to,
        ]);
    }

    /* ───────── Unganisha Biashara Zilizopo (web) ───────── */

    public function storeMergeRequest(Request $request)
    {
        $actor = $this->actor();
        if (!$actor instanceof \App\Models\User) {
            return redirect()->back()->with('error', 'Ni boss pekee anayeweza kuunganisha biashara.');
        }

        $validated = $request->validate(['email' => 'required|email|max:255']);

        try {
            $service = app(\App\Services\MergeService::class);
            $mergeRequest = $service->createRequest($actor, $validated['email']);
            $service->sendApprovalEmail($mergeRequest, $mergeRequest->plain_token ?? '');
        } catch (\App\Exceptions\MergeException $e) {
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('branches.index')
            ->with('success', 'Ombi limetumwa! Barua pepe ya idhini imetumwa kwa ' . $validated['email'] . '.');
    }

    public function cancelMergeRequest(Request $request, $id)
    {
        return $this->mergeWebAction($request, function ($actor) use ($id) {
            app(\App\Services\MergeService::class)->cancel((int) $id, $actor);
            return 'Ombi limebatilishwa.';
        });
    }

    public function confirmMergeRequest(Request $request, $id)
    {
        return $this->mergeWebAction($request, function ($actor) use ($id) {
            app(\App\Services\MergeService::class)->confirm((int) $id, $actor);
            return 'Biashara imeunganishwa! Sasa unaweza kubadilisha matawi.';
        });
    }

    public function approveMergeRequest(Request $request, $id)
    {
        return $this->mergeWebAction($request, function ($actor) use ($id) {
            app(\App\Services\MergeService::class)->approve((int) $id, $actor, null, 'web');
            return 'Umeikubali kuunganishwa. Mmiliki mkuu sasa anaweza kuthibitisha.';
        });
    }

    public function rejectMergeRequest(Request $request, $id)
    {
        return $this->mergeWebAction($request, function ($actor) use ($id) {
            app(\App\Services\MergeService::class)->reject((int) $id, $actor, null, 'web');
            return 'Ombi limekataliwa. Hakuna mabadiliko yaliyofanyika.';
        });
    }

    private function mergeWebAction(Request $request, callable $call)
    {
        $actor = $this->actor();
        if (!$actor instanceof \App\Models\User) {
            return redirect()->back()->with('error', 'Ni boss pekee anayeweza kufanya kitendo hiki.');
        }
        try {
            $message = $call($actor);
        } catch (\App\Exceptions\MergeException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
        return redirect()->route('branches.index')->with('success', $message);
    }

    /** Public email-link landing page for merge approval. */
    public function mergeLanding(Request $request, string $token)
    {
        try {
            $mergeRequest = app(\App\Services\MergeService::class)->previewByToken($token);
            $error = null;
            if ($mergeRequest->token_used_at || $mergeRequest->status !== \App\Models\MergeRequest::STATUS_PENDING) {
                $error = 'Kiungo hiki tayari kimetumika au ombi halipo tena katika hali ya kusubiri.';
                $mergeRequest = null;
            }
        } catch (\App\Exceptions\MergeException $e) {
            $mergeRequest = null;
            $error = $e->getMessage();
        }

        return view('merge.landing', [
            'mergeRequest' => $mergeRequest,
            'token'        => $token,
            'error'        => $error,
        ]);
    }

    public function mergeApproveByToken(Request $request, string $token)
    {
        $actor = $this->actor();
        if (!$actor instanceof \App\Models\User) {
            return redirect()->route('login');
        }
        try {
            app(\App\Services\MergeService::class)->approveByToken($token, $actor, 'web');
        } catch (\App\Exceptions\MergeException $e) {
            return redirect()->to('/merge/' . $token)->with('error', $e->getMessage());
        }
        return redirect()->route('branches.index')
            ->with('success', 'Umeikubali kuunganishwa. Mmiliki mkuu sasa anaweza kuthibitisha kuunganisha.');
    }

    public function mergeRejectByToken(Request $request, string $token)
    {
        $actor = $this->actor();
        if (!$actor instanceof \App\Models\User) {
            return redirect()->route('login');
        }
        try {
            app(\App\Services\MergeService::class)->rejectByToken($token, $actor, 'web');
        } catch (\App\Exceptions\MergeException $e) {
            return redirect()->to('/merge/' . $token)->with('error', $e->getMessage());
        }
        return redirect()->route('branches.index')
            ->with('success', 'Ombi limekataliwa. Hakuna mabadiliko yaliyofanyika.');
    }

    private function delegate(Request $request, callable $call)
    {
        // API controller reads $request->user(); on web that is the default
        // guard user, which is exactly our actor for both guards here.
        if (!$request->user()) {
            $request->setUserResolver(fn () => $this->actor());
        }

        $response = $call();

        if ($request->expectsJson()) {
            return $response;
        }

        $payload = json_decode($response->getContent(), true);
        if (($payload['success'] ?? false) === true) {
            return redirect()->route('branches.index')
                ->with('success', $payload['message'] ?? 'Imefanikiwa!');
        }

        return redirect()->back()
            ->with('error', $payload['message'] ?? 'Imeshindikana.')
            ->withInput();
    }
}
