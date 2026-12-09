<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MergeException;
use App\Http\Controllers\Controller;
use App\Models\MergeRequest;
use App\Services\MergeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Admin panel management of Unganisha Biashara merge requests.
 * Admin may approve/reject/confirm/cancel on behalf of the businesses,
 * alongside the normal email-token approval flow by the secondary boss.
 */
class MergeRequestController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->input('status');

        $query = MergeRequest::with(['mainCompany', 'secondaryCompany', 'requestedBy', 'secondaryBoss'])
            ->latest();
        if ($status && in_array($status, [
            MergeRequest::STATUS_PENDING, MergeRequest::STATUS_APPROVED,
            MergeRequest::STATUS_REJECTED, MergeRequest::STATUS_EXPIRED,
            MergeRequest::STATUS_CANCELLED, MergeRequest::STATUS_COMPLETED,
            MergeRequest::STATUS_ROLLED_BACK,
        ], true)) {
            $query->where('status', $status);
        }

        $requests = $query->paginate(20)->appends(['status' => $status]);

        return view('admin.merge-requests', [
            'requests'    => $requests,
            'status'      => $status,
            'pendingCount' => MergeRequest::where('status', MergeRequest::STATUS_PENDING)->count(),
            'approvedCount' => MergeRequest::where('status', MergeRequest::STATUS_APPROVED)->count(),
            'completedCount' => MergeRequest::where('status', MergeRequest::STATUS_COMPLETED)->count(),
        ]);
    }

    public function approve($id)
    {
        return $this->act($id, fn (MergeService $s) => $s->approve((int) $id, Auth::user(), null, 'admin'),
            'Ombi limeidhinishwa na admin. Sasa linaweza kuthibitishwa.');
    }

    public function reject($id)
    {
        return $this->act($id, fn (MergeService $s) => $s->reject((int) $id, Auth::user(), null, 'admin'),
            'Ombi limekataliwa na admin. Hakuna mabadiliko yaliyofanyika.');
    }

    public function confirm($id)
    {
        return $this->act($id, fn (MergeService $s) => $s->confirm((int) $id, Auth::user()),
            'Biashara imeunganishwa! Matawi yamehamishiwa kwenye kampuni kuu.');
    }

    public function cancel($id)
    {
        return $this->act($id, fn (MergeService $s) => $s->cancel((int) $id, Auth::user()),
            'Ombi limebatilishwa na admin.');
    }

    private function act($id, callable $call, string $successMessage)
    {
        try {
            $call(app(MergeService::class));
        } catch (MergeException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', $successMessage);
    }
}
