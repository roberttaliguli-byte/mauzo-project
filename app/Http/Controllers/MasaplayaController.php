<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Masaplaya;
use App\Models\Manunuzi;
use App\Models\History;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MasaplayaController extends Controller
{
    /**
     * Get the authenticated user from either guard
     */
    private function getAuthenticatedUser()
    {
        if (request()->is('api/*')) {
            $actor = request()->user();
            abort_unless($actor && $actor->company_id, 403);
            return $actor;
        }

        if (Auth::guard('mfanyakazi')->check()) {
            return Auth::guard('mfanyakazi')->user();
        }
        
        if (Auth::guard('web')->check()) {
            return Auth::guard('web')->user();
        }
        
        abort(403, 'Unauthorized - Please login first');
    }
    
    /**
     * Get company for current user
     */
    private function getCompany()
    {
        $user = $this->getAuthenticatedUser();
        return $user->company;
    }
    
    /**
     * Get user name for history
     */
    private function getUserName()
    {
        $user = $this->getAuthenticatedUser();
        return $user->name ?? $user->jina ?? 'Mfanyakazi';
    }
    
    /**
     * Display list of all masaplaya (suppliers)
     */
    public function index(Request $request)
    {
        $company = $this->getCompany();

        $query = Masaplaya::where('company_id', $company->id)->latest()->orderByDesc('id');
        if ($request->is('api/*')) {
            $search = trim((string) $request->query('search', ''));
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('jina', 'like', "%{$search}%")
                      ->orWhere('simu', 'like', "%{$search}%")
                      ->orWhere('barua_pepe', 'like', "%{$search}%");
                });
            }
            $paginator = $query->paginate(30);
            $this->attachPurchaseAggregates($paginator->items(), $company->id);
            return response()->json($paginator);
        }
        $masaplaya = $query->get();

        return view('masaplaya.index', compact('masaplaya'));
    }

    /**
     * Store a new masaplaya
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'jina' => 'required|string|max:255',
            'simu' => 'nullable|string|max:20',
            'barua_pepe' => 'nullable|email|max:255',
            'anaopoishi' => 'nullable|string|max:255',
            'ofisi' => 'nullable|string|max:255',
            'maelezo' => 'nullable|string',
        ]);

        $company = $this->getCompany();

        $created = null;
        DB::transaction(function () use ($company, $validated, &$created) {
            $created = $company->masaplaya()->create($validated);

            History::forceCreate([
                'user'    => $this->getUserName(),
                'action'  => 'Ameongeza Masaplaya',
                'details' => "Masaplaya mpya: {$created->jina}, Simu: {$created->simu}",
            ]);
        });

        if (request()->is('api/*')) {
            return response()->json(['success' => true, 'data' => $created], 201);
        }
        return redirect()->route('masaplaya.index')->with('success', 'Masaplaya ameongezwa kikamilifu!');
    }

    /**
     * Update an existing masaplaya
     */
    public function update(Request $request, Masaplaya $masaplaya)
    {
        $companyId = $this->getCompany()->id;
        
        if (!Masaplaya::where('company_id', $companyId)->whereKey($masaplaya->id)->exists()) {
            abort(403, 'Huna ruhusa ya kubadilisha msambazaji huyu.');
        }

        $validated = $request->validate([
            'jina' => 'required|string|max:255',
            'simu' => 'nullable|string|max:20',
            'barua_pepe' => 'nullable|email|max:255',
            'anaopoishi' => 'nullable|string|max:255',
            'ofisi' => 'nullable|string|max:255',
            'maelezo' => 'nullable|string',
        ]);

        DB::transaction(function () use ($masaplaya, $validated) {
            $masaplaya->update($validated);

            History::forceCreate([
                'user'    => $this->getUserName(),
                'action'  => 'Amebadilisha Masaplaya',
                'details' => "Masaplaya: {$masaplaya->jina} amebadilishwa.",
            ]);
        });

        if (request()->is('api/*')) {
            return response()->json(['success' => true, 'data' => $masaplaya->fresh()], 200);
        }
        return redirect()->route('masaplaya.index')->with('success', 'Taarifa zimebadilishwa kikamilifu!');
    }

    /**
     * Supplier detail (API only — there is no web show page).
     * Purchases link to suppliers by the free-text `saplaya` name on
     * manunuzis (no FK), so balances use the same matching the web
     * consolidated reports use: SUM(deni_lililobaki) per supplier name.
     */
    public function show(Request $request, Masaplaya $masaplaya)
    {
        abort_unless($request->is('api/*'), 404);

        $companyId = $this->getCompany()->id;
        if (!Masaplaya::where('company_id', $companyId)->whereKey($masaplaya->id)->exists()) {
            abort(403, 'Huna ruhusa ya kuona msambazaji huyu.');
        }

        $purchases = Manunuzi::with('bidhaa:id,jina,aina,kipimo')
            ->where('company_id', $companyId)
            ->where('status', 'final')
            ->where('saplaya', $masaplaya->jina)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $this->attachPurchaseAggregates(collect([$masaplaya]), $companyId);

        return response()->json([
            'success' => true,
            'data' => array_merge($masaplaya->toArray(), [
                'purchases' => $purchases->map(fn ($m) => [
                    'id' => (int) $m->id,
                    'productName' => $m->bidhaa->jina ?? '',
                    'productType' => $m->bidhaa->aina ?? '',
                    'quantity' => (float) $m->idadi,
                    'buyTotal' => (float) $m->bei,
                    'unitCost' => (float) $m->unit_cost,
                    'paymentStatus' => $m->hali_ya_malipo,
                    'paidAmount' => (float) $m->kiasi_kilicholipwa,
                    'remainingDebt' => (float) $m->deni_lililobaki,
                    'date' => $m->created_at?->toIso8601String(),
                ])->values(),
            ]),
        ]);
    }

    /**
     * Attach outstanding_balance / total_spent / purchase_count to each
     * supplier model in the collection (one grouped query).
     */
    private function attachPurchaseAggregates($items, int $companyId): void
    {
        $names = collect($items)->pluck('jina')->filter()->unique()->values();
        $agg = collect();
        if ($names->isNotEmpty()) {
            $agg = Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->whereIn('saplaya', $names)
                ->selectRaw('saplaya, SUM(deni_lililobaki) as outstanding, SUM(bei) as spent, COUNT(*) as purchases_count')
                ->groupBy('saplaya')
                ->get()
                ->keyBy('saplaya');
        }

        foreach ($items as $supplier) {
            $row = $agg[$supplier->jina] ?? null;
            $supplier->setAttribute('outstanding_balance', $row ? (float) $row->outstanding : 0.0);
            $supplier->setAttribute('total_spent', $row ? (float) $row->spent : 0.0);
            $supplier->setAttribute('purchase_count', $row ? (int) $row->purchases_count : 0);
        }
    }

    /**
     * Delete masaplaya
     */
    public function destroy(Masaplaya $masaplaya)
    {
        $companyId = $this->getCompany()->id;
        
        if (!Masaplaya::where('company_id', $companyId)->whereKey($masaplaya->id)->exists()) {
            abort(403, 'Huna ruhusa ya kufuta msambazaji huyu.');
        }

        DB::transaction(function () use ($masaplaya) {
            $name = $masaplaya->jina;
            $masaplaya->delete();

            History::forceCreate([
                'user'    => $this->getUserName(),
                'action'  => 'Amefuta Masaplaya',
                'details' => "Masaplaya: {$name}",
            ]);
        });

        if (request()->is('api/*')) {
            return response()->json(['success' => true], 200);
        }
        return redirect()->route('masaplaya.index')->with('success', 'Masaplaya amefutwa kikamilifu!');
    }
}