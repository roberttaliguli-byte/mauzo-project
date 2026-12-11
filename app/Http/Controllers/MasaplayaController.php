<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Masaplaya;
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
            return response()->json($query->paginate(30));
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

        DB::transaction(function () use ($company, $validated) {
            $masaplaya = $company->masaplaya()->create($validated);

            History::forceCreate([
                'user'    => $this->getUserName(),
                'action'  => 'Ameongeza Masaplaya',
                'details' => "Masaplaya mpya: {$masaplaya->jina}, Simu: {$masaplaya->simu}",
            ]);
        });

        if (request()->is('api/*')) {
            return response()->json(['success' => true], 201);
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
            return response()->json(['success' => true], 200);
        }
        return redirect()->route('masaplaya.index')->with('success', 'Taarifa zimebadilishwa kikamilifu!');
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