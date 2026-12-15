<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DeviceToken;
use Illuminate\Http\Request;

/**
 * FCM device-token registration for the mobile app.
 *
 * Tokens key off the Sanctum tokenable (User boss/admin or
 * Wafanyakazi employee), so rollout never needs a new auth channel:
 * the app registers after login / session restore / token rotation
 * and unregisters on logout.
 */
class DevicesApiController extends Controller
{
    /** POST /api/devices/register */
    public function register(Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Akaunti yako haijaunganishwa na kampuni.',
            ], 403);
        }

        $data = $request->validate([
            'token'       => 'required|string|max:2048',
            'platform'    => 'nullable|string|max:20',
            'app_version' => 'nullable|string|max:30',
            'branch_id'   => 'nullable|integer',
        ]);

        $branchId = $this->resolveBranchId($request, $user, $data['branch_id'] ?? null);

        $values = [
            'tokenable_type' => get_class($user),
            'tokenable_id'   => $user->id,
            'company_id'     => $user->company_id,
            'branch_id'      => $branchId,
            'token'          => $data['token'],
            'platform'       => $data['platform'] ?? null,
            'app_version'    => $data['app_version'] ?? null,
            'last_seen_at'   => now(),
        ];

        // Unique identity is the token hash (see migration); fall back
        // to the raw token on schemas migrated before token_hash existed.
        $key = \Illuminate\Support\Facades\Schema::hasColumn('device_tokens', 'token_hash')
            ? ['token_hash' => hash('sha256', $data['token'])]
            : ['token' => $data['token']];

        $device = DeviceToken::updateOrCreate($key, $values);

        return response()->json([
            'success' => true,
            'message' => 'Kifaa kimesajiliwa kwa ajili ya arifa.',
            'data'    => [
                'id'         => $device->id,
                'platform'   => $device->platform,
                'branch_id'  => $device->branch_id,
                'app_version' => $device->app_version,
            ],
        ]);
    }

    /** POST /api/devices/unregister */
    public function unregister(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $data = $request->validate([
            'token' => 'required|string|max:2048',
        ]);

        DeviceToken::query()
            ->where('token', $data['token'])
            ->where('tokenable_type', get_class($user))
            ->where('tokenable_id', $user->id)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kifaa kimeondolewa kwenye arifa.',
        ]);
    }

    private function resolveBranchId(Request $request, $user, ?int $requested): ?int
    {
        $candidates = [
            $requested,
            is_numeric($request->header('X-Branch-Id')) ? (int) $request->header('X-Branch-Id') : null,
            isset($user->branch_id) ? (int) $user->branch_id : null,
            isset($user->preferred_branch_id) ? (int) $user->preferred_branch_id : null,
        ];

        foreach ($candidates as $candidate) {
            if (!$candidate) {
                continue;
            }
            $owned = Branch::query()
                ->whereKey($candidate)
                ->where('company_id', $user->company_id)
                ->exists();
            if ($owned) {
                return $candidate;
            }
        }

        return null;
    }
}
