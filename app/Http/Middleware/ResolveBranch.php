<?php

namespace App\Http\Middleware;

use App\Services\BranchContext;
use App\Services\BranchService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the active branch for the current request and puts it in
 * BranchContext (read by the BelongsToBranch scope on every model query).
 *
 * Source order: X-Branch-Id header -> branch_id input -> web session
 * 'active_branch_id' -> actor preference -> company default branch.
 * 'all' (header/input/session) is boss-only combined mode and is read-only:
 * writes are rejected so a record can never be stamped with the wrong branch.
 */
class ResolveBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var BranchContext $ctx */
        $ctx = app(BranchContext::class);
        $ctx->clear();

        $actor = $this->actor($request);

        if (!$actor || empty($actor->company_id)) {
            return $next($request);
        }

        /** @var BranchService $service */
        $service = app(BranchService::class);

        if ($service->isAdminUser($actor)) {
            return $next($request);
        }

        // Matawi Yote page: boss views the consolidated overview (all branches,
        // read-only reporting). Everyone else resolves normally and the
        // controller redirects them away.
        if ($request->route()?->getName() === 'matawi-yote' && $service->isBossUser($actor)) {
            $ctx->setAll((int) $actor->company_id, $service->authorizedBranchIds($actor));
            View::share('userBranches', $service->authorizedBranches($actor));
            View::share('activeBranch', null);
            View::share('branchContextAll', true);
            View::share('canViewAllBranches', true);
            return $next($request);
        }

        [$requested, $explicit] = $this->requestedBranch($request);

        $result = $service->resolve($actor, $requested);

        if ($result['error']) {
            return $this->deny($request, $result['error'], (int) $result['status']);
        }

        $authorizedIds = $service->authorizedBranchIds($actor);

        if (!empty($result['all'])) {
            $isWrite = !in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true);
            $path = '/' . ltrim($request->path(), '/');
            $exempt = str_contains($path, '/branches') && str_ends_with($path, 'switch')
                || str_ends_with($path, '/logout');
            if ($isWrite && !$exempt && ($request->is('api/*') || $request->expectsJson())) {
                return $this->deny(
                    $request,
                    'Uko katika hali ya kuona matawi yote (muunganiko). Chagua tawi moja kwanza kufanya uhariri.',
                    403
                );
            }
            $ctx->setAll((int) $actor->company_id, $authorizedIds);
        } elseif ($result['branch']) {
            $ctx->setBranch($result['branch'], (int) $actor->company_id, $authorizedIds);

            // Web: remember explicit choices in the session so plain page
            // navigation keeps the branch without any per-request input.
            if ($explicit && $requested !== null && $requested !== 'all' && $request->hasSession()) {
                $request->session()->put('active_branch_id', (int) $result['branch']->id);
            }
        }

        // Views (web layout branch selector) get the actor's branches.
        View::share('userBranches', $service->authorizedBranches($actor));
        View::share('activeBranch', $ctx->branch());
        View::share('branchContextAll', $ctx->isAll());
        View::share('canViewAllBranches', $service->isPrimaryBoss($actor));

        return $next($request);
    }

    private function actor(Request $request)
    {
        $user = $request->user();
        if ($user) {
            return $user;
        }
        foreach (['web', 'mfanyakazi', 'admin'] as $guard) {
            $guardUser = Auth::guard($guard)->user();
            if ($guardUser) {
                return $guardUser;
            }
        }
        return null;
    }

    /** @return array{0:mixed,1:bool} [requested value, was explicit] */
    private function requestedBranch(Request $request): array
    {
        $header = $request->header('X-Branch-Id');
        if ($header !== null && $header !== '') {
            return [$header, true];
        }

        if ($request->filled('branch_id')) {
            return [$request->input('branch_id'), true];
        }

        if ($request->hasSession()) {
            $sessionBranch = $request->session()->get('active_branch_id');
            if ($sessionBranch !== null && $sessionBranch !== '') {
                return [$sessionBranch, false];
            }
        }

        return [null, false];
    }

    private function deny(Request $request, string $message, int $status): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], $status);
        }

        abort($status, $message);
    }
}
