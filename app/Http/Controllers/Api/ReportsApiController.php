<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Bidhaa;
use App\Models\LoginHistory;
use App\Models\Marejesho;
use App\Models\Mauzo;
use App\Models\User;
use App\Models\Wafanyakazi;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportsApiController extends Controller
{
    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/graphs
     | Faida/Mauzo/Marejesho series for Chart.js → Flutter.
     ───────────────────────────────────────────────────────── */
    public function graphs(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $from30 = Carbon::now()->subDays(30)->startOfDay();

        // 1. Faida kwa Bidhaa
        $faidaBidhaa = DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->groupBy('bidhaas.id', 'bidhaas.jina', 'bidhaas.bei_nunua')
            ->selectRaw('bidhaas.jina as jina, SUM(mauzos.idadi) as items_sold, SUM(mauzos.jumla) as revenue, bidhaas.bei_nunua as bei_nunua')
            ->get()
            ->map(fn ($r) => [
                'label'     => $r->jina,
                'profit'    => (float) $r->revenue - ((float) $r->items_sold * (float) $r->bei_nunua),
                'revenue'   => (float) $r->revenue,
                'cost'      => (float) $r->items_sold * (float) $r->bei_nunua,
                'itemsSold' => (float) $r->items_sold,
            ])
            ->filter(fn ($i) => $i['itemsSold'] > 0)
            ->values();

        // 2. Faida kwa Siku (last 30)
        $faidaSiku = DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->where('mauzos.created_at', '>=', $from30)
            ->groupBy(DB::raw('DATE(mauzos.created_at)'))
            ->selectRaw('DATE(mauzos.created_at) as d, SUM(mauzos.jumla) as revenue, SUM(mauzos.idadi * COALESCE(bidhaas.bei_nunua,0)) as cost')
            ->orderBy('d')
            ->get()
            ->map(fn ($r) => [
                'label'   => Carbon::parse($r->d)->format('d/m'),
                'profit'  => (float) $r->revenue - (float) $r->cost,
                'revenue' => (float) $r->revenue,
                'cost'    => (float) $r->cost,
            ]);

        // 3. Mauzo kwa Siku (last 30)
        $mauzoSiku = DB::table('mauzos')
            ->where('company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->where('created_at', '>=', $from30)
            ->groupBy(DB::raw('DATE(created_at)'))
            ->selectRaw('DATE(created_at) as d, SUM(jumla) as total')
            ->orderBy('d')
            ->get()
            ->map(fn ($r) => [
                'label' => Carbon::parse($r->d)->format('d/m'),
                'total' => (float) $r->total,
            ]);

        // 4. Faida ya Marejesho (FIFO, last 30)
        $marejesho = $this->fifoProfitByProduct(
            $companyId,
            Carbon::now()->subDays(30),
            Carbon::now()
        );

        // 5. Mauzo Jumla kwa Bidhaa
        $mauzo = DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->groupBy('bidhaas.id', 'bidhaas.jina')
            ->selectRaw('bidhaas.jina as jina, SUM(mauzos.jumla) as total, SUM(mauzos.idadi) as items_sold')
            ->get()
            ->map(fn ($r) => [
                'label'     => $r->jina,
                'total'     => (float) $r->total,
                'itemsSold' => (float) $r->items_sold,
            ])
            ->filter(fn ($i) => $i['itemsSold'] > 0)
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'faidaByProduct'  => $faidaBidhaa,
                'faidaByDay'      => $faidaSiku,
                'salesByDay'      => $mauzoSiku,
                'returnsProfit'   => $marejesho,
                'salesByProduct'  => $mauzo,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/mwenendo
     | Optional ?from=&to= → returns one summary for the range.
     | Without range → returns siku/wiki/mwezi/mwaka.
     ───────────────────────────────────────────────────────── */
    public function mwenendo(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        if ($request->filled('from') && $request->filled('to')) {
            $request->validate([
                'from' => 'required|date',
                'to'   => 'required|date|after_or_equal:from',
            ]);
            $from = Carbon::parse($request->from)->startOfDay();
            $to   = Carbon::parse($request->to)->endOfDay();
            return response()->json([
                'success' => true,
                'data'    => $this->summaryBetween($companyId, $from, $to),
            ]);
        }

        $today = Carbon::today();

        $siku  = $this->summaryBetween($companyId, $today->copy()->startOfDay(), $today->copy()->endOfDay());
        $siku['date'] = $today->format('d/m/Y');

        $wkS = Carbon::now()->startOfWeek();
        $wkE = Carbon::now()->endOfWeek();
        $wiki = $this->summaryBetween($companyId, $wkS, $wkE);
        $wiki['date'] = $wkS->format('d/m') . ' - ' . $wkE->format('d/m');

        $moS = Carbon::now()->startOfMonth();
        $moE = Carbon::now()->endOfMonth();
        $mwezi = $this->summaryBetween($companyId, $moS, $moE);
        $mwezi['date'] = $moS->format('F Y');

        $yrS = Carbon::now()->startOfYear();
        $yrE = Carbon::now()->endOfYear();
        $mwaka = $this->summaryBetween($companyId, $yrS, $yrE);
        $mwaka['date'] = $yrS->format('Y');

        return response()->json([
            'success' => true,
            'data'    => [
                'siku'  => $siku,
                'wiki'  => $wiki,
                'mwezi' => $mwezi,
                'mwaka' => $mwaka,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/kampuni
     ───────────────────────────────────────────────────────── */
    public function kampuni(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $products = Bidhaa::where('company_id', $companyId)
            ->select('id', 'jina', 'aina', 'kipimo', 'idadi', 'bei_nunua', 'bei_kuuza')
            ->get();

        $before = $products->sum(fn ($p) => $p->idadi * $p->bei_nunua);
        $after  = $products->sum(fn ($p) => $p->idadi * $p->bei_kuuza);
        $faida  = $after - $before;

        $list = $products->map(fn ($p) => [
            'id'        => (int) $p->id,
            'name'      => $p->jina,
            'type'      => $p->aina,
            'unit'      => $p->kipimo,
            'quantity'  => (float) $p->idadi,
            'buyPrice'  => (float) $p->bei_nunua,
            'sellPrice' => (float) $p->bei_kuuza,
            'profit'    => (float) (($p->bei_kuuza - $p->bei_nunua) * $p->idadi),
        ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'beforeTotal' => (float) $before,
                'afterTotal'  => (float) $after,
                'profitTotal' => (float) $faida,
                'products'    => $list,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/historia
     ───────────────────────────────────────────────────────── */
    public function historia(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $activities = ActivityLog::where('company_id', $companyId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn ($a) => [
                'id'          => (int) $a->id,
                'type'        => $a->activity_type,
                'description' => $a->description,
                'userName'    => $a->user_name,
                'userRole'    => $a->user_role,
                'amount'      => $a->amount !== null ? (float) $a->amount : null,
                'createdAt'   => $a->created_at?->toIso8601String(),
            ]);

        $logins = LoginHistory::where('company_id', $companyId)
            ->orderByDesc('login_at')
            ->limit(30)
            ->get()
            ->map(function ($l) {
                $name = 'Unknown';
                $role = 'Unknown';
                if ($l->user_id && $l->user) {
                    $name = $l->user->name ?? $l->user->username;
                    $role = 'Boss';
                } elseif ($l->mfanyakazi_id && $l->mfanyakazi) {
                    $name = $l->mfanyakazi->jina;
                    $role = 'Employee';
                }
                return [
                    'userName'  => $name,
                    'userRole'  => $role,
                    'loginAt'   => $l->login_at?->toIso8601String(),
                    'logoutAt'  => $l->logout_at?->toIso8601String(),
                    'ipAddress' => $l->ip_address,
                    'source'    => $l->source ?? 'web',
                ];
            });

        return response()->json([
            'success' => true,
            'data'    => [
                'activities' => $activities,
                'logins'     => $logins,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/app-users
     | Who in MY company has downloaded/used the mobile app?
     | "Downloaded" = logged in via the app at least once. Evidence:
     |  - login_histories rows with source='mobile' (new logins), plus
     |  - legacy Sanctum tokens named mobile:{id} / mobile-emp:{id}
     |    created by every mobile login before source tracking existed.
     | Boss/admin (or mfanyakazi with uwezo=mkubwa) only, own company.
     ───────────────────────────────────────────────────────── */
    public function appUsers(Request $request)
    {
        $actor = $request->user();
        $bossLike = ($actor instanceof User
                && in_array(strtolower((string) $actor->role), ['boss', 'admin'], true))
            || ($actor instanceof Wafanyakazi
                && strtolower((string) ($actor->uwezo ?? '')) === 'mkubwa');
        if (!$bossLike) {
            return response()->json([
                'success' => false,
                'message' => 'Sehemu hii ni kwa boss/admin pekee.',
            ], 403);
        }

        $companyId = $this->companyId($request);
        // Platform admin (role=admin, company-less): app users span ALL
        // companies. Previously this returned an empty list for admins,
        // which made the App Users screen look broken/empty. Bosses and
        // mkubwa employees stay scoped to their own company.
        $isPlatformAdmin = $actor instanceof User && !$companyId
            && strtolower((string) $actor->role) === 'admin';
        if (!$companyId && !$isPlatformAdmin) {
            return $this->err403();
        }
        $companyNames = $isPlatformAdmin
            ? \App\Models\Company::query()->pluck('company_name', 'id')
            : collect();

        $toCarbon = function ($v) {
            if (!$v) return null;
            return $v instanceof Carbon ? $v : Carbon::parse($v);
        };
        $maxOf = function (...$vals) use ($toCarbon) {
            $max = null;
            foreach ($vals as $v) {
                $c = $toCarbon($v);
                if ($c && (!$max || $c->gt($max))) $max = $c;
            }
            return $max;
        };

        if ($isPlatformAdmin) {
            // Every registered shop account; other platform admins are
            // staff, not app customers, so they are excluded here.
            $bosses    = User::with('preferredBranch')
                ->whereRaw('LOWER(role) = ?', ['boss'])->get();
            $employees = Wafanyakazi::with(['preferredBranch', 'primaryBranch'])->get();
        } else {
            $bosses    = User::with('preferredBranch')->where('company_id', $companyId)->get();
            $employees = Wafanyakazi::with(['preferredBranch', 'primaryBranch'])
                ->where('company_id', $companyId)->get();
        }

        // ── Mobile Sanctum tokens (legacy + current evidence of app use)
        $tokenAgg = [];
        $tokenRows = DB::table('personal_access_tokens')
            ->where(function ($q) use ($bosses, $employees) {
                $q->where(function ($q2) use ($bosses) {
                    $q2->where('tokenable_type', User::class)
                        ->whereIn('tokenable_id', $bosses->pluck('id'))
                        ->where('name', 'like', 'mobile:%');
                })->orWhere(function ($q2) use ($employees) {
                    $q2->where('tokenable_type', Wafanyakazi::class)
                        ->whereIn('tokenable_id', $employees->pluck('id'))
                        ->where('name', 'like', 'mobile-emp:%');
                });
            })
            ->get(['tokenable_type', 'tokenable_id', 'created_at', 'last_used_at']);
        foreach ($tokenRows as $t) {
            $key = ($t->tokenable_type === Wafanyakazi::class ? 'employee:' : 'boss:') . $t->tokenable_id;
            $created = $toCarbon($t->created_at);
            $used    = $toCarbon($t->last_used_at) ?? $created;
            $a = $tokenAgg[$key] ?? ['count' => 0, 'first' => null, 'lastUsed' => null];
            $a['count']++;
            if ($created && (!$a['first'] || $created->lt($a['first']))) $a['first'] = $created;
            if ($used && (!$a['lastUsed'] || $used->gt($a['lastUsed']))) $a['lastUsed'] = $used;
            $tokenAgg[$key] = $a;
        }

        // ── Mobile login_histories (accurate from the source-tracking fix)
        $histAgg = [];
        $histLatest = [];
        if (Schema::hasColumn('login_histories', 'source')) {
            $histScope = fn ($q) => $isPlatformAdmin
                ? $q->where('source', 'mobile')
                : $q->where('company_id', $companyId)->where('source', 'mobile');
            $aggUsers = $histScope(LoginHistory::query())
                ->whereNotNull('user_id')
                ->groupBy('user_id')
                ->selectRaw('user_id as k, COUNT(*) as c, MIN(login_at) as first_at, MAX(login_at) as last_at')
                ->get();
            foreach ($aggUsers as $r) {
                $histAgg['boss:' . $r->k] = [
                    'count' => (int) $r->c,
                    'first' => $toCarbon($r->first_at),
                    'last'  => $toCarbon($r->last_at),
                ];
            }
            $aggEmps = $histScope(LoginHistory::query())
                ->whereNotNull('mfanyakazi_id')
                ->groupBy('mfanyakazi_id')
                ->selectRaw('mfanyakazi_id as k, COUNT(*) as c, MIN(login_at) as first_at, MAX(login_at) as last_at')
                ->get();
            foreach ($aggEmps as $r) {
                $histAgg['employee:' . $r->k] = [
                    'count' => (int) $r->c,
                    'first' => $toCarbon($r->first_at),
                    'last'  => $toCarbon($r->last_at),
                ];
            }
            $recent = $histScope(LoginHistory::query())
                ->orderByDesc('login_at')->limit($isPlatformAdmin ? 5000 : 500)
                ->get(['user_id', 'mfanyakazi_id', 'app_version', 'device_name']);
            foreach ($recent as $r) {
                $key = $r->mfanyakazi_id ? 'employee:' . $r->mfanyakazi_id : 'boss:' . $r->user_id;
                if (!isset($histLatest[$key])) {
                    $histLatest[$key] = [
                        'appVersion'  => $r->app_version,
                        'deviceName'  => $r->device_name,
                    ];
                }
            }
        }

        $onlineCutoff = Carbon::now()->subMinutes(10);
        $today = Carbon::today();

        $build = function (string $type, int $id, ?string $name, ?string $username, ?string $role, ?string $uwezo, ?string $branchName, $lastLoginAt, $lastActivityAt, $loginCount, ?string $email = null, ?string $companyName = null, ?int $rowCompanyId = null) use ($tokenAgg, $histAgg, $histLatest, $maxOf, $toCarbon, $onlineCutoff) {
            $key = $type . ':' . $id;
            $tok = $tokenAgg[$key] ?? null;
            $his = $histAgg[$key] ?? null;
            $hasApp = $tok !== null || $his !== null;
            $firstApp = $his['first'] ?? ($tok['first'] ?? null);
            $lastApp  = $his['last'] ?? ($tok['lastUsed'] ?? null);
            $appCount = $his['count'] ?? ($tok['count'] ?? 0);
            $latest   = $histLatest[$key] ?? ['appVersion' => null, 'deviceName' => null];
            $lastActivity = $maxOf($lastActivityAt, $tok['lastUsed'] ?? null, $lastLoginAt);

            return [
                'id'              => $id,
                'type'            => $type,
                'name'            => $name ?: $username ?: 'Mtumiaji',
                'username'        => $username,
                'role'            => $role,
                'uwezo'           => $uwezo,
                'branchName'      => $branchName,
                'email'           => $email,
                'companyName'     => $companyName,
                'companyId'       => $rowCompanyId,
                'hasApp'          => $hasApp,
                'firstAppLoginAt' => $firstApp?->toIso8601String(),
                'lastAppLoginAt'  => $lastApp?->toIso8601String(),
                'appLoginCount'   => (int) $appCount,
                'lastLoginAt'     => $toCarbon($lastLoginAt)?->toIso8601String(),
                'loginCount'      => (int) ($loginCount ?? 0),
                'lastActivityAt'  => $lastActivity?->toIso8601String(),
                'isOnline'        => $lastActivity !== null && $lastActivity->gt($onlineCutoff),
                'appVersion'      => $latest['appVersion'],
                'deviceName'      => $latest['deviceName'],
            ];
        };

        $hasEmpEmail = Schema::hasColumn('wafanyakazis', 'barua_pepe');
        $rows = [];
        foreach ($bosses as $u) {
            $cid = $u->company_id ? (int) $u->company_id : null;
            $rows[] = $build('boss', (int) $u->id, $u->name, $u->username, $u->role, null,
                $u->preferredBranch?->name, $u->last_login_at, $u->last_activity_at ?? null, $u->login_count ?? 0,
                $u->email ?? null,
                $isPlatformAdmin ? ($companyNames[$cid] ?? null) : null,
                $cid);
        }
        foreach ($employees as $e) {
            $branch = $e->preferredBranch?->name ?? $e->primaryBranch?->name;
            $cid = $e->company_id ? (int) $e->company_id : null;
            $rows[] = $build('employee', (int) $e->id, $e->jina, $e->username, $e->role ?? 'mfanyakazi', $e->uwezo,
                $branch, $e->last_login_at, $e->last_activity_at ?? null, $e->login_count ?? 0,
                $hasEmpEmail ? ($e->barua_pepe ?? null) : null,
                $isPlatformAdmin ? ($companyNames[$cid] ?? null) : null,
                $cid);
        }

        usort($rows, function ($a, $b) {
            if ($a['hasApp'] !== $b['hasApp']) return $b['hasApp'] <=> $a['hasApp'];
            if ($a['isOnline'] !== $b['isOnline']) return $b['isOnline'] <=> $a['isOnline'];
            $c = strcmp((string) ($b['lastLoginAt'] ?? ''), (string) ($a['lastLoginAt'] ?? ''));
            return $c !== 0 ? $c : strcasecmp($a['name'], $b['name']);
        });

        $downloaded = count(array_filter($rows, fn ($r) => $r['hasApp']));
        $summary = [
            'totalUsers'     => count($rows),
            'downloadedApp'  => $downloaded,
            'neverDownloaded' => count($rows) - $downloaded,
            'onlineNow'      => count(array_filter($rows, fn ($r) => $r['isOnline'])),
            'loggedInToday'  => count(array_filter($rows, function ($r) use ($today) {
                return $r['lastLoginAt'] && Carbon::parse($r['lastLoginAt'])->startOfDay()->equalTo($today);
            })),
        ];

        return response()->json([
            'success' => true,
            'data'    => [
                'summary' => $summary,
                'users'   => $rows,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/companies  (platform admin only)
     | Company Registered: every company registered on MauzoSheet with
     | its registration/package details, branches and user counts.
     | The platform admin is company-less, so (unlike the company-
     | scoped endpoints) this deliberately spans all companies.
     ───────────────────────────────────────────────────────── */
    public function registeredCompanies(Request $request)
    {
        $actor = $request->user();
        if (!$actor instanceof User
            || strtolower((string) $actor->role) !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Sehemu hii ni kwa msimamizi mkuu (admin) pekee.',
            ], 403);
        }

        $companies = \App\Models\Company::query()
            ->with([
                'branches' => fn ($q) => $q->select(
                    array_values(array_intersect(
                        ['id', 'company_id', 'name', 'code', 'location', 'is_active', 'is_default'],
                        Schema::getColumnListing('branches')
                    ))
                ),
            ])
            ->withCount(['users', 'wafanyakazi', 'branches'])
            ->orderByDesc('created_at')
            ->get();

        $data = $companies->map(function (\App\Models\Company $c) {
            $packageActive = $c->hasActivePackage();

            return [
                'id'                    => (int) $c->id,
                'company_name'          => $c->company_name,
                'owner_name'            => $c->owner_name,
                'email'                 => $c->email,
                'phone'                 => $c->phone,
                'location'              => $c->location,
                'region'                => $c->region,
                'business_type'         => $c->business_type,
                'package'               => $c->package,
                'package_start'         => $c->package_start?->toIso8601String(),
                'package_end'           => $c->package_end?->toIso8601String(),
                'package_active'        => $packageActive,
                'is_verified'           => (bool) ($c->is_verified ?? false),
                'is_user_approved'      => (bool) ($c->is_user_approved ?? false),
                'merged_into_company_id' => $c->merged_into_company_id ? (int) $c->merged_into_company_id : null,
                'created_at'            => $c->created_at?->toIso8601String(),
                'users_count'           => (int) ($c->users_count ?? 0),
                'employees_count'       => (int) ($c->wafanyakazi_count ?? 0),
                'branches_count'        => (int) ($c->branches_count ?? 0),
                'branches'              => $c->branches->map(fn ($b) => [
                    'id'         => (int) $b->id,
                    'name'       => $b->name,
                    'code'       => $b->code ?? null,
                    'location'   => $b->location ?? null,
                    'is_active'  => (bool) ($b->is_active ?? true),
                    'is_default' => (bool) ($b->is_default ?? false),
                ])->values()->all(),
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => [
                'summary' => [
                    'totalCompanies' => $data->count(),
                    'activePackages' => $data->where('package_active', true)->count(),
                    'totalBranches'  => (int) $data->sum('branches_count'),
                    'totalUsers'     => (int) $data->sum(fn ($c) => $c['users_count'] + $c['employees_count']),
                ],
                'companies' => $data->values()->all(),
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/wauzaji
     | Returns lists of bosses + employees for the selector.
     ───────────────────────────────────────────────────────── */
    public function wauzaji(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $bosses = User::where('company_id', $companyId)
            ->where('role', 'boss')
            ->select('id', 'name', 'username')
            ->get()
            ->map(fn ($u) => [
                'id'       => (int) $u->id,
                'name'     => $u->name ?? $u->username,
                'username' => $u->username,
                'type'     => 'boss',
            ]);

        $employees = Wafanyakazi::where('company_id', $companyId)
            ->select('id', 'jina', 'username')
            ->get()
            ->map(fn ($e) => [
                'id'       => (int) $e->id,
                'name'     => $e->jina,
                'username' => $e->username,
                'type'     => 'employee',
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'bosses'    => $bosses,
                'employees' => $employees,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | GET /api/uchambuzi/user-report
     | Query: user_id, user_type (boss|employee), from, to
     ───────────────────────────────────────────────────────── */
    public function userReport(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $v = validator($request->all(), [
            'user_id'   => 'required|integer',
            'user_type' => 'required|in:boss,employee',
            'from'      => 'required|date',
            'to'        => 'required|date|after_or_equal:from',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        $from     = Carbon::parse($request->from)->startOfDay();
        $to       = Carbon::parse($request->to)->endOfDay();
        $userId   = (int) $request->user_id;
        $userType = $request->user_type;

        $name = $userType === 'boss'
            ? (User::where('id', $userId)->where('company_id', $companyId)->value('name') ?? '—')
            : (Wafanyakazi::where('id', $userId)->where('company_id', $companyId)->value('jina') ?? '—');

        $salesQ = Mauzo::where('company_id', $companyId)
            ->whereBetween('created_at', [$from, $to])
            ->with('bidhaa');
        if ($userType === 'boss') {
            $salesQ->where('user_id', $userId);
        } else {
            $salesQ->where('mfanyakazi_id', $userId);
        }
        $sales = $salesQ->orderByDesc('created_at')->get();

        $salesData = $sales->map(fn ($s) => [
            'id'        => (int) $s->id,
            'product'   => $s->bidhaa ? [
                'name' => $s->bidhaa->jina,
                'type' => $s->bidhaa->aina,
                'unit' => $s->bidhaa->kipimo,
            ] : null,
            'quantity'  => (float) $s->idadi,
            'price'     => (float) $s->bei,
            'discount'  => (float) $s->punguzo,
            'discountType' => $s->punguzo_aina,
            'total'     => (float) $s->jumla,
            'paidWith'  => $s->lipa_kwa,
            'paidType'  => $s->lipa_kwa_type,
            'createdAt' => $s->created_at?->toIso8601String(),
        ]);

        $actsQ = ActivityLog::where('company_id', $companyId)
            ->whereBetween('created_at', [$from, $to]);
        if ($userType === 'boss') {
            $actsQ->where('user_id', $userId);
        } else {
            $actsQ->where('mfanyakazi_id', $userId);
        }
        $activities = $actsQ->orderByDesc('created_at')->get()->map(fn ($a) => [
            'id'          => (int) $a->id,
            'type'        => $a->activity_type,
            'description' => $a->description,
            'amount'      => $a->amount !== null ? (float) $a->amount : null,
            'createdAt'   => $a->created_at?->toIso8601String(),
        ]);

        $profit = 0;
        foreach ($sales as $s) {
            if ($s->bidhaa) {
                $buy = (float) ($s->bidhaa->bei_nunua ?? 0);
                $disc = $s->punguzo_aina === 'bidhaa'
                    ? (float) $s->punguzo * (float) $s->idadi
                    : (float) $s->punguzo;
                $profit += ((float) $s->bei - $buy) * (float) $s->idadi - $disc;
            }
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'userName'          => $name,
                'userType'          => $userType,
                'sales'             => $salesData,
                'activities'        => $activities,
                'totalSalesAmount'  => (float) $sales->sum('jumla'),
                'totalSalesCount'   => (int) $sales->count(),
                'totalItemsSold'    => (float) $sales->sum('idadi'),
                'totalProfit'       => (float) $profit,
                'averageSaleValue'  => $sales->count() > 0
                    ? (float) ($sales->sum('jumla') / $sales->count())
                    : 0,
                'fromDate'          => $from->format('d/m/Y'),
                'toDate'            => $to->format('d/m/Y'),
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────────
     | Helpers
     ───────────────────────────────────────────────────────── */
    private function companyId(Request $request): ?int
    {
        return $request->user()?->company_id;
    }

    /** Raw DB::table queries bypass the branch global scope; apply it manually. */
    private function branchFilter($query, string $column)
    {
        return app(\App\Services\BranchContext::class)->applyToQuery($query, $column);
    }

    private function err403()
    {
        return response()->json([
            'success' => false,
            'message' => 'Akaunti yako haijaunganishwa na kampuni.',
        ], 403);
    }

    private function summaryBetween(int $companyId, Carbon $from, Carbon $to): array
    {
        $mapatoMauzo = (float) DB::table('mauzos')
            ->where('company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->whereBetween('created_at', [$from, $to])
            ->sum('jumla');

        $mapatoMadeni = (float) DB::table('marejeshos')
            ->where('company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'marejeshos.branch_id'))
            ->whereBetween('created_at', [$from, $to])
            ->sum('kiasi');

        $matumizi = (float) DB::table('matumizis')
            ->where('company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'matumizis.branch_id'))
            ->whereBetween('created_at', [$from, $to])
            ->sum('gharama');

        $cogs = (float) DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'mauzos.branch_id'))
            ->whereBetween('mauzos.created_at', [$from, $to])
            ->sum(DB::raw('mauzos.idadi * COALESCE(bidhaas.bei_nunua,0)'));

        $faidaMarejesho = $this->fifoProfitTotal($companyId, $from, $to);

        $faidaMauzo = $mapatoMauzo - $cogs;
        $faidaHalisi = ($faidaMauzo + $faidaMarejesho) - $matumizi;
        $fedhaDroo = $mapatoMauzo + $mapatoMadeni - $matumizi;

        return [
            'mapatoMauzo'     => $mapatoMauzo,
            'mapatoMadeni'    => $mapatoMadeni,
            'jumlaMapato'     => $mapatoMauzo + $mapatoMadeni,
            'jumlaMatumizi'   => $matumizi,
            'gharamaBidhaa'   => $cogs,
            'faidaMarejesho'  => $faidaMarejesho,
            'faidaMauzo'      => $faidaMauzo,
            'fedhaDroo'       => $fedhaDroo,
            'faidaHalisi'     => $faidaHalisi,
        ];
    }

    private function fifoProfitByProduct(int $companyId, Carbon $from, Carbon $to): array
    {
        $repayments = DB::table('marejeshos')
            ->join('madenis', 'marejeshos.madeni_id', '=', 'madenis.id')
            ->join('bidhaas', 'madenis.bidhaa_id', '=', 'bidhaas.id')
            ->where('marejeshos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'marejeshos.branch_id'))
            ->whereBetween('marejeshos.created_at', [$from, $to])
            ->orderBy('marejeshos.tarehe')
            ->selectRaw('madenis.id as debt_id, bidhaas.jina as name,
                        bidhaas.bei_nunua as buy_price,
                        madenis.idadi as qty,
                        marejeshos.kiasi as amount')
            ->get();

        $progress = [];
        $byProduct = [];

        foreach ($repayments as $r) {
            $id = $r->debt_id;
            $name = $r->name;
            if (!isset($byProduct[$name])) {
                $byProduct[$name] = ['label' => $name, 'total' => 0.0, 'repaymentCount' => 0];
            }
            if (!isset($progress[$id])) {
                $progress[$id] = [
                    'total_cost'   => (float) $r->buy_price * (float) $r->qty,
                    'recovered'    => 0.0,
                    'cost_covered' => false,
                ];
            }

            $remaining = (float) $r->amount;
            $profit = 0.0;
            if (!$progress[$id]['cost_covered']) {
                $toRecover = $progress[$id]['total_cost'] - $progress[$id]['recovered'];
                if ($remaining <= $toRecover) {
                    $progress[$id]['recovered'] += $remaining;
                } else {
                    $progress[$id]['recovered'] += $toRecover;
                    $progress[$id]['cost_covered'] = true;
                    $profit = $remaining - $toRecover;
                }
            } else {
                $profit = $remaining;
            }

            if ($profit > 0) $byProduct[$name]['total'] += $profit;
            $byProduct[$name]['repaymentCount']++;
        }

        return array_values($byProduct);
    }

    private function fifoProfitTotal(int $companyId, Carbon $from, Carbon $to): float
    {
        $repayments = DB::table('marejeshos')
            ->join('madenis', 'marejeshos.madeni_id', '=', 'madenis.id')
            ->join('bidhaas', 'madenis.bidhaa_id', '=', 'bidhaas.id')
            ->where('marejeshos.company_id', $companyId)
            ->when(true, fn ($q) => $this->branchFilter($q, 'marejeshos.branch_id'))
            ->whereBetween('marejeshos.created_at', [$from, $to])
            ->orderBy('marejeshos.tarehe')
            ->selectRaw('madenis.id as debt_id, bidhaas.bei_nunua as buy_price,
                        madenis.idadi as qty, marejeshos.kiasi as amount')
            ->get();

        $progress = [];
        $total = 0.0;

        foreach ($repayments as $r) {
            $id = $r->debt_id;
            if (!isset($progress[$id])) {
                $progress[$id] = [
                    'total_cost'   => (float) $r->buy_price * (float) $r->qty,
                    'recovered'    => 0.0,
                    'cost_covered' => false,
                ];
            }
            $remaining = (float) $r->amount;
            if (!$progress[$id]['cost_covered']) {
                $toRecover = $progress[$id]['total_cost'] - $progress[$id]['recovered'];
                if ($remaining <= $toRecover) {
                    $progress[$id]['recovered'] += $remaining;
                } else {
                    $progress[$id]['recovered'] += $toRecover;
                    $progress[$id]['cost_covered'] = true;
                    $total += ($remaining - $toRecover);
                }
            } else {
                $total += $remaining;
            }
        }

        return $total;
    }
}