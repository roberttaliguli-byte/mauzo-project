<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LoginHistory;
use App\Models\User;
use App\Models\Wafanyakazi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AuthApiController extends Controller
{
    /**
     * POST /api/login
     * Body: { username, password, guard? }
     *   guard: 'auto' (default) | 'web' | 'mfanyakazi'
     *
     * 'auto' mirrors the web loginPost(): it tries a boss/admin account
     * first, then falls back to an employee (mfanyakazi) account. This lets
     * wafanyakazi use the same single login form as on the website.
     *
     * Returns: { token, guard, user: {...} }
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'username'    => 'required|string',
            'password'    => 'required|string',
            'guard'       => 'nullable|in:auto,web,mfanyakazi',
            'app_version' => 'nullable|string|max:30',
            'device_name' => 'nullable|string|max:120',
        ]);
        $data['_ip'] = $request->ip();

        $guard = $data['guard'] ?? 'auto';

        if ($guard === 'mfanyakazi') {
            return $this->loginEmployee($data);
        }
        if ($guard === 'web') {
            return $this->loginUser($data);
        }

        // Auto-detect: a matching web account wins (so its approval checks
        // still apply), otherwise try the employee guard with the same
        // credentials — exactly like the web login does.
        $webUser = User::where('username', $data['username'])->first();
        if ($webUser && Hash::check($data['password'], $webUser->password)) {
            return $this->loginUser($data);
        }

        return $this->loginEmployee($data);
    }

    private function loginUser(array $data)
    {
        $user = User::where('username', $data['username'])->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'username' => ['Taarifa za kuingia si sahihi.'],
            ]);
        }

        // Mirror web loginPost validation
        if ($user->role === 'admin') {
            if (!$user->is_approved) {
                throw ValidationException::withMessages([
                    'username' => ['Akaunti haijaidhinishwa.'],
                ]);
            }
        } else { // boss
            if ($user->role !== 'boss') {
                throw ValidationException::withMessages([
                    'username' => ['Huna ruhusa ya kuingia hapa.'],
                ]);
            }
            if (!$user->company_id || !$user->company) {
                throw ValidationException::withMessages([
                    'username' => ['Akaunti yako haijaunganishwa na kampuni.'],
                ]);
            }
        }

        $user->forceFill([
            'last_login_at'   => now(),
            'last_activity_at'=> now(),
            'login_count'     => ($user->login_count ?? 0) + 1,
        ])->save();

        $this->recordMobileLogin($data, $user, false);

        $token = $user->createToken('mobile:' . $user->id)->plainTextToken;

        $branchPayload = app(\App\Services\BranchService::class)->actorPayload($user);

        return response()->json([
            'token' => $token,
            'guard' => 'web',
            'user'  => [
                'id'         => $user->id,
                'username'   => $user->username,
                'name'       => $user->name,
                'email'      => $user->email,
                'role'       => $user->role,
                'company_id' => $user->company_id,
                'company'    => $user->company ? [
                    'id'           => $user->company->id,
                    'company_name' => $user->company->company_name ?? null,
                    'package'      => $user->company->package ?? null,
                    'package_end'  => $user->company->package_end ?? null,
                ] : null,
                'branches'              => $branchPayload['branches'],
                'branch_id'             => $branchPayload['branch_id'],
                'current_branch'        => $branchPayload['current_branch'],
                'default_branch_id'     => $branchPayload['default_branch_id'],
                'can_view_all_branches' => $branchPayload['can_view_all_branches'],
            ],
        ]);
    }

    private function loginEmployee(array $data)
    {
        $emp = Wafanyakazi::where('username', $data['username'])->first();

        if (!$emp || !Hash::check($data['password'], $emp->password)) {
            throw ValidationException::withMessages([
                'username' => ['Taarifa za kuingia si sahihi.'],
            ]);
        }

        // Mirror the web login: the `getini` flag decides whether an employee
        // may sign in ('ingia' = allowed, 'simama' = stopped).
        if ($emp->getini !== 'ingia') {
            throw ValidationException::withMessages([
                'username' => ['Hauruhusiwi kuingia kwa sasa.'],
            ]);
        }

        if (!$emp->company_id) {
            throw ValidationException::withMessages([
                'username' => ['Hujaunganishwa na kampuni.'],
            ]);
        }

        // Mirror the web login's package-expiry check for employees.
        $company = $emp->company;
        if (!$company
            || $company->package_end === null
            || \Carbon\Carbon::parse($company->package_end)->isPast()) {
            throw ValidationException::withMessages([
                'username' => [
                    'Samahani, kifurushi cha kampuni kimeisha muda. Wasiliana na mwajiri wako.',
                ],
            ]);
        }

        $empUpdate = [
            'last_login_at' => now(),
            'login_count'   => ($emp->login_count ?? 0) + 1,
        ];
        if (Schema::hasColumn('wafanyakazis', 'last_activity_at')) {
            $empUpdate['last_activity_at'] = now();
        }
        $emp->forceFill($empUpdate)->save();

        $this->recordMobileLogin($data, $emp, true);

        $token = $emp->createToken('mobile-emp:' . $emp->id)->plainTextToken;

        $branchPayload = app(\App\Services\BranchService::class)->actorPayload($emp);

        return response()->json([
            'token' => $token,
            'guard' => 'mfanyakazi',
            'user'  => [
                'id'         => $emp->id,
                'username'   => $emp->username,
                'name'       => $emp->jina,
                'email'      => $emp->barua_pepe,
                'phone'      => $emp->simu,
                'role'       => $emp->role ?? 'mfanyakazi',
                'uwezo'      => $emp->uwezo ?? 'mdogo',
                'company_id' => $emp->company_id,
                'company'    => [
                    'id'           => $company->id,
                    'company_name' => $company->company_name ?? null,
                    'package'      => $company->package ?? null,
                    'package_end'  => $company->package_end ?? null,
                ],
                'branches'              => $branchPayload['branches'],
                'branch_id'             => $branchPayload['branch_id'],
                'current_branch'        => $branchPayload['current_branch'],
                'default_branch_id'     => $branchPayload['default_branch_id'],
                'can_view_all_branches' => $branchPayload['can_view_all_branches'],
            ],
        ]);
    }

    /**
     * Records a mobile-app login in login_histories (source=mobile) so the
     * boss/admin "Watumiaji wa App" screen can show who downloaded and uses
     * the app. Web logins already do this via User/Wafanyakazi::recordLogin();
     * the API login bypassed it, which made app users invisible in historia.
     * Never fails the login itself — history is best-effort telemetry.
     */
    private function recordMobileLogin(array $data, $account, bool $isEmployee): void
    {
        try {
            $attrs = [
                'company_id' => $account->company_id,
                'login_at'   => now(),
                'ip_address' => $data['_ip'] ?? request()->ip(),
            ];
            if ($isEmployee) {
                $attrs['mfanyakazi_id'] = $account->id;
            } else {
                $attrs['user_id'] = $account->id;
            }
            if (Schema::hasColumn('login_histories', 'source')) {
                $attrs['source']      = 'mobile';
                $attrs['app_version'] = $data['app_version'] ?? null;
                $attrs['device_name'] = $data['device_name'] ?? null;
            }
            LoginHistory::create($attrs);
        } catch (\Throwable $e) {
            Log::warning('Mobile login history failed: ' . $e->getMessage());
        }
    }

    /**
     * POST /api/logout  (auth:sanctum)
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['success' => true]);
    }

    /**
     * GET /api/me  (auth:sanctum)
     */
    public function me(Request $request)
    {
        $u = $request->user();

        // Determine guard from token name
        $token = $request->user()->currentAccessToken();
        $guard = str_starts_with($token->name, 'mobile-emp:') ? 'mfanyakazi' : 'web';

        $branchPayload = app(\App\Services\BranchService::class)->actorPayload($u);

        $payload = [
            'id'         => $u->id,
            'username'   => $u->username,
            'role'       => $u->role,
            'company_id' => $u->company_id,
            'guard'      => $guard,
            'branches'              => $branchPayload['branches'],
            'branch_id'             => $branchPayload['branch_id'],
            'current_branch'        => $branchPayload['current_branch'],
            'default_branch_id'     => $branchPayload['default_branch_id'],
            'can_view_all_branches' => $branchPayload['can_view_all_branches'],
        ];

        if ($guard === 'mfanyakazi') {
            $payload['name']  = $u->jina;
            $payload['email'] = $u->barua_pepe;
            $payload['phone'] = $u->simu;
            $payload['uwezo'] = $u->uwezo;
            $payload['company'] = $u->company ? [
                'id'           => $u->company->id,
                'company_name' => $u->company->company_name ?? null,
                'package'      => $u->company->package ?? null,
                'package_end'  => $u->company->package_end ?? null,
            ] : null;
        } else {
            $payload['name']    = $u->name;
            $payload['email']   = $u->email;
            $payload['company'] = $u->company ? [
                'id'           => $u->company->id,
                'company_name' => $u->company->company_name ?? null,
                'package'      => $u->company->package ?? null,
                'package_end'  => $u->company->package_end ?? null,
            ] : null;
        }

        return response()->json(['user' => $payload]);
    }
}