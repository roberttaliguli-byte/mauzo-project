<?php

namespace App\Http\Controllers;

use App\Models\Madeni;
use App\Models\Marejesho;
use App\Models\Bidhaa;
use App\Models\Mteja;
use App\Models\Mauzo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Helpers\ActivityHelper;

class MadeniController extends Controller
{
    /**
     * Get company ID for current user
     */
    private function getCompanyId()
    {
        if (Auth::guard('mfanyakazi')->check()) {
            return Auth::guard('mfanyakazi')->user()->company_id;
        }
        
        if (Auth::guard('web')->check()) {
            return Auth::guard('web')->user()->company_id;
        }
        
        abort(403, 'Unauthorized - Please login first');
    }
    
    /**
     * Get today's date range
     */
    private function getTodayRange()
    {
        return [
            now()->startOfDay(),
            now()->endOfDay()
        ];
    }
    
    /**
     * Check if user has full access (not mfanyakazi mdogo)
     */
    private function hasFullAccess()
    {
        if (Auth::guard('mfanyakazi')->check()) {
            $user = Auth::guard('mfanyakazi')->user();
            return ($user->uwezo ?? 'mdogo') === 'mkubwa';
        }
        
        // Boss or admin always has full access
        return true;
    }
    
    /**
     * Main index page
     */
    public function index(Request $request)
    {
        $companyId = $this->getCompanyId();
        $today = $this->getTodayRange();
        
        // CHECK USER PERMISSIONS
        $hasFullAccess = $this->hasFullAccess();
        $isMfanyakazi = Auth::guard('mfanyakazi')->check();
        
        // Today's statistics
        $todayDebts = Madeni::where('company_id', $companyId)
            ->whereBetween('created_at', $today)
            ->sum('jumla');
            
        // Total repayments received today (mapato)
        $todayRepayments = Marejesho::where('company_id', $companyId)
            ->whereBetween('tarehe', $today)
            ->sum('kiasi');
        
        // Calculate ACTUAL PROFIT from today's repayments using FIFO method
        $todayMarejeshos = Marejesho::where('company_id', $companyId)
            ->whereBetween('tarehe', $today)
            ->with(['madeni.bidhaa'])
            ->orderBy('tarehe', 'asc') // Process in chronological order
            ->get();
            
        $faidaMarejesho = 0;
        $totalRepaidToday = 0;
        
        // Track each debt's repayment progress
        $debtProgress = []; // Track cost recovery and profit for each debt
        
        foreach($todayMarejeshos as $marejesho) {
            if(isset($marejesho->madeni) && isset($marejesho->madeni->bidhaa)) {
                $debt = $marejesho->madeni;
                $debtId = $debt->id;
                $repaymentAmount = $marejesho->kiasi;
                $totalRepaidToday += $repaymentAmount;
                
                // Initialize debt tracking if not exists
                if (!isset($debtProgress[$debtId])) {
                    $buyingPrice = $debt->bidhaa->bei_nunua ?? 0;
                    $sellingPrice = $debt->jumla; // Total selling price
                    $quantity = $debt->idadi;
                    $totalCost = $buyingPrice * $quantity;
                    
                    $debtProgress[$debtId] = [
                        'total_cost' => $totalCost,
                        'total_selling_price' => $sellingPrice,
                        'recovered_so_far' => 0,
                        'profit_so_far' => 0,
                        'remaining_to_recover' => $totalCost,
                        'is_cost_recovered' => false
                    ];
                }
                
                $progress = &$debtProgress[$debtId];
                $remainingAmount = $repaymentAmount;
                
                // Stage 1: Recover cost first
                if (!$progress['is_cost_recovered']) {
                    $remainingToRecover = $progress['total_cost'] - $progress['recovered_so_far'];
                    
                    if ($remainingAmount <= $remainingToRecover) {
                        // All goes to cost recovery
                        $progress['recovered_so_far'] += $remainingAmount;
                        $progress['remaining_to_recover'] = $progress['total_cost'] - $progress['recovered_so_far'];
                        // No profit from this repayment
                        $profitFromThis = 0;
                        $remainingAmount = 0;
                    } else {
                        // Part goes to cost recovery, rest will go to profit
                        $costPortion = $remainingToRecover;
                        $progress['recovered_so_far'] += $costPortion;
                        $progress['remaining_to_recover'] = 0;
                        $progress['is_cost_recovered'] = true;
                        
                        $remainingAmount -= $costPortion;
                        $profitFromThis = 0; // Will handle remaining in Stage 2
                    }
                }
                
                // Stage 2: After cost recovered, remaining is profit
                if ($progress['is_cost_recovered'] && $remainingAmount > 0) {
                    // All remaining is profit
                    $progress['profit_so_far'] += $remainingAmount;
                    $profitFromThis = $remainingAmount;
                    $faidaMarejesho += $remainingAmount;
                    $remainingAmount = 0;
                }
                
                // Debug log
                \Log::info('Repayment FIFO Calculation:', [
                    'debt_id' => $debtId,
                    'bidhaa' => $debt->bidhaa->jina,
                    'repayment' => $repaymentAmount,
                    'total_cost' => $progress['total_cost'],
                    'total_selling' => $progress['total_selling_price'],
                    'recovered_so_far' => $progress['recovered_so_far'],
                    'profit_so_far' => $progress['profit_so_far'],
                    'profit_from_this' => $profitFromThis ?? 0,
                    'remaining_amount' => $remainingAmount
                ]);
            }
        }
        
        // Log totals for verification
        \Log::info('Today Repayments Summary:', [
            'totalRepayments' => $todayRepayments,
            'totalProfit' => $faidaMarejesho,
            'totalCostRecovered' => $todayRepayments - $faidaMarejesho,
            'verification' => ($todayRepayments - $faidaMarejesho) . ' (cost) + ' . $faidaMarejesho . ' (profit) = ' . $todayRepayments
        ]);
        
        // Calculate ACTUAL PROFIT from today's sales (mauzo) - for optional display
        $todayMauzos = Mauzo::where('company_id', $companyId)
            ->whereBetween('created_at', $today)
            ->with('bidhaa')
            ->get();
            
        $faidaMauzo = 0;
        foreach($todayMauzos as $mauzo) {
            if ($mauzo->bidhaa) {
                $buyingPrice = $mauzo->bidhaa->bei_nunua ?? 0;
                $sellingPrice = $mauzo->bei;
                $quantity = $mauzo->idadi;
                
                $totalDiscount = 0;
                if ($mauzo->punguzo_aina === 'bidhaa') {
                    $totalDiscount = $mauzo->punguzo * $quantity;
                } else {
                    $totalDiscount = $mauzo->punguzo;
                }
                
                $totalRevenueBeforeDiscount = $sellingPrice * $quantity;
                $totalRevenueAfterDiscount = $totalRevenueBeforeDiscount - $totalDiscount;
                $totalBuyingCost = $buyingPrice * $quantity;
                $profit = $totalRevenueAfterDiscount - $totalBuyingCost;
                $faidaMauzo += $profit;
            }
        }
            
        $todayNewBorrowers = Madeni::where('company_id', $companyId)
            ->whereBetween('created_at', $today)
            ->distinct('jina_mkopaji')
            ->count('jina_mkopaji');
            
        $todayPending = Madeni::where('company_id', $companyId)
            ->whereBetween('created_at', $today)
            ->where('baki', '>', 0)
            ->count();
        
        // Get all borrowers with their total debts (for grouping)
        $borrowers = Madeni::where('company_id', $companyId)
            ->select('jina_mkopaji', 'simu', DB::raw('COUNT(*) as total_debts'), DB::raw('SUM(baki) as total_balance'))
            ->where('baki', '>', 0)
            ->groupBy('jina_mkopaji', 'simu')
            ->orderBy('total_balance', 'desc')
            ->get();
        
        // Get all products for dropdown with aina and kipimo
        $bidhaa = Bidhaa::active()->where('company_id', $companyId)
            ->where('idadi', '>', 0)
            ->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi')
            ->orderBy('jina')
            ->get();
        
        // Get paginated debts (for initial load) with bidhaa including aina and kipimo
        $query = Madeni::with(['bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi');
        }])->where('company_id', $companyId);
        
        if ($request->filter === 'active') {
            $query->where('baki', '>', 0);
        } elseif ($request->filter === 'paid') {
            $query->where('baki', '<=', 0);
        }
        
        $madeni = $query->orderBy('created_at', 'desc')->paginate(20);
        
        // Get recent repayments with bidhaa including aina and kipimo
        $marejesho = Marejesho::with(['madeni.bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi');
        }])->where('company_id', $companyId)
            ->orderBy('tarehe', 'desc')
            ->paginate(15, ['*'], 'history_page');

            // Add these after the existing todayDebts query (around line 120)

// Today's repayments by payment method
$todayCashRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'cash')
    ->sum('kiasi');

$todayLipaNambaRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'lipa_namba')
    ->sum('kiasi');

$todayBankRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'bank')
    ->sum('kiasi');

// Optional: Get detailed breakdown of Lipa Namba types
$todayMpesaRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'lipa_namba')
    ->where('lipa_kwa_type', 'mpesa')
    ->sum('kiasi');

$todayMixxRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'lipa_namba')
    ->where('lipa_kwa_type', 'mixx_by_yas')
    ->sum('kiasi');

$todayAirtelRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'lipa_namba')
    ->where('lipa_kwa_type', 'airtel_money')
    ->sum('kiasi');

$todayHaloRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'lipa_namba')
    ->where('lipa_kwa_type', 'halopesa')
    ->sum('kiasi');

// Bank types breakdown
$todayCrdbRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'bank')
    ->where('lipa_kwa_type', 'crdb')
    ->sum('kiasi');

$todayNmbRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'bank')
    ->where('lipa_kwa_type', 'nmb')
    ->sum('kiasi');

$todayNbcRepayments = Marejesho::where('company_id', $companyId)
    ->whereBetween('tarehe', $today)
    ->where('lipa_kwa', 'bank')
    ->where('lipa_kwa_type', 'nbc')
    ->sum('kiasi');
        
        return view('madeni.index', compact(
            'madeni',
            'marejesho',
            'bidhaa',
            'borrowers',
            'todayDebts',
            'todayRepayments',
            'faidaMarejesho',
            'faidaMauzo',
            'todayNewBorrowers',
            'todayPending',
            'hasFullAccess',
            'isMfanyakazi',
            'todayCashRepayments',      // ADD
            'todayLipaNambaRepayments', // ADD
            'todayBankRepayments',      // ADD
            // Optional breakdowns:
            'todayMpesaRepayments',
            'todayMixxRepayments',
            'todayAirtelRepayments',
            'todayHaloRepayments',
            'todayCrdbRepayments',
            'todayNmbRepayments',
            'todayNbcRepayments',
        ));
    }
    
    /**
     * AJAX search for debts (unpaginated)
     */
    public function search(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        // Add permission check for search results
        $hasFullAccess = $this->hasFullAccess();
        
        $query = Madeni::with(['bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi');
        }])->where('company_id', $companyId);
        
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('jina_mkopaji', 'like', "%{$search}%")
                  ->orWhere('simu', 'like', "%{$search}%")
                  ->orWhereHas('bidhaa', function($q2) use ($search) {
                      $q2->where('jina', 'like', "%{$search}%")
                         ->orWhere('aina', 'like', "%{$search}%")
                         ->orWhere('kipimo', 'like', "%{$search}%");
                  });
            });
        }
        
        if ($request->filled('filter')) {
            if ($request->filter === 'active') {
                $query->where('baki', '>', 0);
            } elseif ($request->filter === 'paid') {
                $query->where('baki', '<=', 0);
            }
        }
        
        if ($request->filled('borrower')) {
            $query->where('jina_mkopaji', $request->borrower);
        }
        
        $debts = $query->orderBy('created_at', 'desc')->get();
        
        return response()->json([
            'success' => true,
            'debts' => $debts,
            'hasFullAccess' => $hasFullAccess
        ]);
    }
        
    /**
     * Get debts for a specific borrower
     */
    public function borrowerDebts(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $debts = Madeni::with(['bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi');
        }])->where('company_id', $companyId)
            ->where('jina_mkopaji', $request->borrower)
            ->where('baki', '>', 0)
            ->orderBy('created_at', 'desc')
            ->get();
        
        $totalBalance = $debts->sum('baki');
        $totalDebts = $debts->count();
        
        return response()->json([
            'success' => true,
            'debts' => $debts,
            'total_balance' => $totalBalance,
            'total_debts' => $totalDebts,
            'borrower' => $request->borrower
        ]);
    }
    
    /**
     * Store a new debt
     */
    public function store(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $request->validate([
            'jina_mkopaji' => 'required|string|max:255',
            'simu' => 'required|string|max:20',
            'bidhaa_id' => 'required|exists:bidhaas,id',
            'idadi' => 'required|numeric|min:0.01',
            'bei' => 'required|numeric|min:0',
            'punguzo' => 'nullable|numeric|min:0',
            'punguzo_aina' => 'nullable|in:bidhaa,jumla',
            'tarehe_malipo' => 'required|date',
        ]);
        
        return DB::transaction(function () use ($request, $companyId) {
            $bidhaa = Bidhaa::where('id', $request->bidhaa_id)
                ->where('company_id', $companyId)
                ->firstOrFail();
            
            if ($request->idadi > $bidhaa->idadi) {
                return back()->withErrors(['idadi' => "Idadi imezidi stock iliyopo ({$bidhaa->idadi})."]);
            }
            
            // Calculate total with discount
            $baseTotal = $request->idadi * $request->bei;
            $punguzo = $request->punguzo ?? 0;
            
            if ($request->punguzo_aina === 'bidhaa') {
                $punguzo = $punguzo * $request->idadi;
            }
            
            $jumla = max($baseTotal - $punguzo, 0);
            
            $bidhaa->decrement('idadi', $request->idadi);
            
            // Find or create customer
            $mteja = Mteja::firstOrCreate(
                ['simu' => $request->simu, 'company_id' => $companyId],
                [
                    'jina' => $request->jina_mkopaji,
                    'barua_pepe' => null,
                    'anapoishi' => null,
                    'maelezo' => 'Mkopaji mpya kutoka madeni',
                    'company_id' => $companyId,
                ]
            );
            
 $debt = Madeni::create([
            'company_id' => $companyId,
            'mteja_id' => $mteja->id,
            'bidhaa_id' => $bidhaa->id,
            'idadi' => $request->idadi,
            'bei' => $request->bei,
            'punguzo' => $punguzo,
            'punguzo_aina' => $request->punguzo_aina ?? 'bidhaa',
            'jumla' => $jumla,
            'baki' => $jumla,
            'jina_mkopaji' => $request->jina_mkopaji,
            'simu' => $request->simu,
            'tarehe_malipo' => $request->tarehe_malipo,
            // ✅ ADD THESE LINES
            'user_id' => Auth::guard('web')->check() ? Auth::id() : null,
            'mfanyakazi_id' => Auth::guard('mfanyakazi')->check() ? Auth::guard('mfanyakazi')->id() : null,
        ]);
        
        // ✅ Add activity logging for new debt
        ActivityHelper::log('debt_created', "Deni jipya: {$debt->jina_mkopaji} - {$bidhaa->jina} - Tsh " . number_format($debt->jumla, 0), $debt, $debt->jumla);

        // Push to phones (mirrors the mobile kopesha notification).
        $notifyService = app(\App\Services\NotificationService::class);
        $notifyService->send(
            $companyId ? (int) $companyId : null,
            isset($debt->branch_id) && $debt->branch_id ? (int) $debt->branch_id : (isset($bidhaa->branch_id) && $bidhaa->branch_id ? (int) $bidhaa->branch_id : null),
            ['boss', 'mkubwa'],
            'debt.created',
            'Deni jipya',
            "Mkopaji: {$debt->jina_mkopaji} — Tsh " . number_format((float) $debt->jumla, 0),
            ['route' => '/home/debts', 'debt_id' => $debt->id],
            $notifyService->actorRef(Auth::guard('web')->user() ?? Auth::guard('mfanyakazi')->user()),
            'important'
        );
        
        return redirect()->route('madeni.index')
            ->with('success', 'Deni limehifadhiwa kikamilifu!');
    });
}
    
/**
 * Record a repayment
 */
public function rejesha(Request $request, Madeni $madeni)
{
    $companyId = $this->getCompanyId();
    
    abort_unless($madeni->company_id === $companyId, 403);
    
    $request->validate([
        'kiasi' => 'required|numeric|min:0.01|max:' . $madeni->baki,
        'tarehe' => 'required|date',
        'lipa_kwa' => 'required|in:cash,lipa_namba,bank',
        'lipa_kwa_type' => 'nullable|required_if:lipa_kwa,lipa_namba,bank', // ADD THIS
    ]);
    
    // Validate payment type
    if ($request->lipa_kwa === 'lipa_namba') {
        $validTypes = ['mpesa', 'mixx_by_yas', 'airtel_money', 'halopesa', 'other'];
        if (!in_array($request->lipa_kwa_type, $validTypes)) {
            return response()->json([
                'success' => false, 
                'message' => 'Tafadhali chagua aina sahihi ya Lipa Namba'
            ], 422);
        }
    }
    
    if ($request->lipa_kwa === 'bank') {
        $validTypes = ['crdb', 'nmb', 'nbc', 'other'];
        if (!in_array($request->lipa_kwa_type, $validTypes)) {
            return response()->json([
                'success' => false, 
                'message' => 'Tafadhali chagua aina sahihi ya Benki'
            ], 422);
        }
    }
    
    return DB::transaction(function () use ($request, $madeni, $companyId) {
        Marejesho::create([
            'madeni_id' => $madeni->id,
            'kiasi' => $request->kiasi,
            'tarehe' => $request->tarehe,
            'lipa_kwa' => $request->lipa_kwa,
            'lipa_kwa_type' => ($request->lipa_kwa === 'cash') ? null : $request->lipa_kwa_type, // ADD THIS
            'company_id' => $companyId,
        ]);
        
        $madeni->decrement('baki', $request->kiasi);
        
        return response()->json([
            'success' => true,
            'message' => 'Rejesho limehifadhiwa!'
        ]);
    });
}
    
    /**
     * Update a debt
     */
    public function update(Request $request, Madeni $madeni)
    {
        $companyId = $this->getCompanyId();
        
        abort_unless($madeni->company_id === $companyId, 403);
        
        $request->validate([
            'jina_mkopaji' => 'required|string|max:255',
            'simu' => 'nullable|string|max:20',
            'bidhaa_id' => 'required|exists:bidhaas,id',
            'idadi' => 'required|numeric|min:0.01',
            'bei' => 'required|numeric|min:0',
            'punguzo' => 'nullable|numeric|min:0',
            'punguzo_aina' => 'nullable|in:bidhaa,jumla',
            'tarehe_malipo' => 'required|date',
        ]);
        
        return DB::transaction(function () use ($request, $madeni, $companyId) {
            $oldBidhaa = $madeni->bidhaa;
            $newBidhaa = Bidhaa::where('id', $request->bidhaa_id)
                ->where('company_id', $companyId)
                ->firstOrFail();
            
            $oldIdadi = $madeni->idadi;
            $newIdadi = $request->idadi;
            
            // Handle stock changes
            if ($oldBidhaa->id !== $newBidhaa->id) {
                // Return old stock
                $oldBidhaa->increment('idadi', $oldIdadi);
                
                // Check new stock
                if ($newIdadi > $newBidhaa->idadi) {
                    return response()->json([
                        'errors' => ['idadi' => ["Idadi imezidi stock iliyopo ({$newBidhaa->idadi})."]]
                    ], 422);
                }
                
                // Reduce new stock
                $newBidhaa->decrement('idadi', $newIdadi);
            } else {
                $difference = $newIdadi - $oldIdadi;
                
                if ($difference > 0) {
                    if ($difference > $newBidhaa->idadi) {
                        return response()->json([
                            'errors' => ['idadi' => ["Idadi imezidi stock iliyopo ({$newBidhaa->idadi})."]]
                        ], 422);
                    }
                    $newBidhaa->decrement('idadi', $difference);
                } elseif ($difference < 0) {
                    $newBidhaa->increment('idadi', abs($difference));
                }
            }
            
            // Calculate new totals
            $baseTotal = $request->idadi * $request->bei;
            $punguzo = $request->punguzo ?? $madeni->punguzo;
            
            if ($request->punguzo_aina === 'bidhaa') {
                $punguzo = ($request->punguzo ?? 0) * $request->idadi;
            }
            
            $newJumla = max($baseTotal - $punguzo, 0);
            $amountPaid = $madeni->jumla - $madeni->baki;
            $newBaki = max($newJumla - $amountPaid, 0);
            
            $madeni->update([
                'bidhaa_id' => $request->bidhaa_id,
                'idadi' => $request->idadi,
                'bei' => $request->bei,
                'punguzo' => $punguzo,
                'punguzo_aina' => $request->punguzo_aina ?? $madeni->punguzo_aina,
                'jumla' => $newJumla,
                'baki' => $newBaki,
                'jina_mkopaji' => $request->jina_mkopaji,
                'simu' => $request->simu ?? $madeni->simu,
                'tarehe_malipo' => $request->tarehe_malipo,
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Deni limebadilishwa!'
            ]);
        });
    }
    
    /**
     * Delete a debt
     */
    public function destroy(Madeni $madeni)
    {
        $companyId = $this->getCompanyId();
        
        abort_unless($madeni->company_id === $companyId, 403);
        
        return DB::transaction(function () use ($madeni) {
            if ($madeni->baki > 0) {
                $madeni->bidhaa->increment('idadi', $madeni->idadi);
            }
            
            $madeni->marejeshos()->delete();
            $madeni->delete();
            
            return response()->json([
                'success' => true,
                'message' => 'Deni limefutwa!'
            ]);
        });
    }
    
    /**
     * Export to Excel
     */
    public function export(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $query = Madeni::with(['bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'idadi');
        }])->where('company_id', $companyId);
        
        if ($request->filter === 'active') {
            $query->where('baki', '>', 0);
        } elseif ($request->filter === 'paid') {
            $query->where('baki', '<=', 0);
        }
        
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('jina_mkopaji', 'like', "%{$search}%")
                  ->orWhere('simu', 'like', "%{$search}%")
                  ->orWhereHas('bidhaa', function($q2) use ($search) {
                      $q2->where('jina', 'like', "%{$search}%")
                         ->orWhere('aina', 'like', "%{$search}%")
                         ->orWhere('kipimo', 'like', "%{$search}%");
                  });
            });
        }
        
        $debts = $query->orderBy('created_at', 'desc')->get();
        
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename=madeni_' . date('Y-m-d') . '.csv',
        ];
        
        $callback = function() use ($debts) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Tarehe', 'Mkopaji', 'Simu', 'Bidhaa', 'Aina', 'Kipimo', 'Idadi', 'Deni', 'Punguzo', 'Baki', 'Hali']);
            
            foreach ($debts as $debt) {
                $status = $debt->baki <= 0 ? 'Imelipwa' : 'Inayongoza';
                fputcsv($file, [
                    $debt->created_at->format('d/m/Y'),
                    $debt->jina_mkopaji,
                    $debt->simu,
                    $debt->bidhaa->jina ?? 'N/A',
                    $debt->bidhaa->aina ?? 'N/A',
                    $debt->bidhaa->kipimo ?? 'N/A',
                    $debt->idadi,
                    number_format($debt->jumla, 2),
                    number_format($debt->punguzo, 2),
                    number_format($debt->baki, 2),
                    $status
                ]);
            }
            
            fclose($file);
        };
        
        return response()->stream($callback, 200, $headers);
    }
    
    /**
     * Generate PDF report
     */
    public function reportPdf(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $company = (object) [
            'company_name' => auth()->user()->company_name ?? 'N/A',
            'owner_name' => auth()->user()->name ?? 'N/A',
            'location' => auth()->user()->location ?? 'N/A',
            'phone' => auth()->user()->phone ?? 'N/A',
        ];
        
        $startDate = $request->start_date ?? now()->startOfMonth();
        $endDate = $request->end_date ?? now();
        $reportType = $request->report_type ?? 'detailed';
        $status = $request->status ?? 'all';
        
        $query = Madeni::with(['bidhaa' => function($query) {
            $query->select('id', 'jina', 'aina', 'kipimo', 'bei_kuuza', 'bei_nunua', 'idadi');
        }])->where('company_id', $companyId)
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        
        if ($status === 'active') {
            $query->where('baki', '>', 0);
        } elseif ($status === 'paid') {
            $query->where('baki', '<=', 0);
        }
        
        $debts = $query->orderBy('created_at', 'desc')->get();
        
        $totalAmount = $debts->sum('jumla');
        $totalPaid = $debts->sum(function($d) { 
            return $d->jumla - $d->baki; 
        });
        $totalBalance = $totalAmount - $totalPaid;
        
        $pdf = Pdf::loadView('madeni.report-pdf', compact(
            'debts', 'startDate', 'endDate', 'reportType', 
            'totalAmount', 'totalPaid', 'totalBalance', 'status', 'company'
        ));
        
        $pdf->setPaper('A4', 'landscape');
        return $pdf->download('madeni-report-'.date('Y-m-d').'.pdf');
    }
}