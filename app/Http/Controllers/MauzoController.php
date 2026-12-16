<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use App\Services\SMSService;
use App\Models\Mauzo;
use App\Models\Bidhaa;
use App\Models\Matumizi;
use App\Models\Madeni;
use App\Models\Mteja;
use App\Models\Marejesho;
use Carbon\Carbon;
use App\Helpers\ActivityHelper;

class MauzoController extends Controller
{
    protected $smsService;

    public function __construct(SMSService $smsService)
    {
        $this->smsService = $smsService;
    }

    // ------------------- HELPER METHODS -------------------
    private function getAuthUser()
    {
        if (Auth::guard('admin')->check()) {
            return Auth::guard('admin')->user();
        }
        if (Auth::guard('web')->check()) {
            return Auth::guard('web')->user();
        }
        if (Auth::guard('mfanyakazi')->check()) {
            return Auth::guard('mfanyakazi')->user();
        }
        return null;
    }

    private function getCompanyId()
    {
        $user = $this->getAuthUser();
        return $user ? $user->company_id : null;
    }

    /** Receipt numbers follow the branch: MS[-CODE]-YYYYMMDD-XXXX, counted per branch. */
    private function generateReceiptNo($companyId, $branchId = null)
    {
        return app(\App\Services\BranchService::class)
            ->nextSalesReceiptNo($companyId ? (int) $companyId : null, $branchId ? (int) $branchId : null);
    }

    /** The signed-in web/mfanyakazi actor (for push actor-exclusion). */
    private function webActor()
    {
        return Auth::guard('web')->user() ?? Auth::guard('mfanyakazi')->user();
    }

    /** Mirror of SalesApiController::notifyBackdatedSale for web sales. */
    private function notifyBackdatedSale($companyId, $branchId, string $productName, $quantity, float $total, Carbon $saleDate, bool $isKikapu = false): void
    {
        $actor = $this->webActor();
        $service = app(\App\Services\NotificationService::class);
        $actorName = $actor ? ($actor->jina ?? $actor->name ?? 'Mfanyakazi') : 'Mfanyakazi';
        $detail = $isKikapu
            ? "{$actorName} ameuzisha kikapu (bidhaa {$quantity}) kwa Tsh " . number_format($total, 0)
            : "{$actorName} ameuza {$productName} x {$quantity} kwa Tsh " . number_format($total, 0);

        $service->send(
            $companyId ? (int) $companyId : null,
            $branchId ? (int) $branchId : null,
            ['boss', 'mkubwa'],
            'sale.backdated',
            'Uuzaji wa nyuma',
            $detail . ' — tarehe ' . $saleDate->format('d/m/Y'),
            ['route' => '/home/sales'],
            $service->actorRef($actor),
            'important'
        );
    }

    /** Mirror of SalesApiController::notifyDebtCreated for web kopesha sales. */
    private function notifyDebtCreated($companyId, $branchId, string $borrowerName, float $total, int $itemCount): void
    {
        $service = app(\App\Services\NotificationService::class);
        $body = $itemCount > 1
            ? "Mkopaji: {$borrowerName} — bidhaa {$itemCount}, Tsh " . number_format($total, 0)
            : "Mkopaji: {$borrowerName} — Tsh " . number_format($total, 0);

        $service->send(
            $companyId ? (int) $companyId : null,
            $branchId ? (int) $branchId : null,
            ['boss', 'mkubwa'],
            'debt.created',
            'Deni jipya',
            $body,
            ['route' => '/home/debts'],
            $service->actorRef($this->webActor()),
            'important'
        );
    }

    private function checkDoubleSaleInController($bidhaaId, $companyId)
    {
        $recentSale = Mauzo::where('company_id', $companyId)
            ->where('bidhaa_id', $bidhaaId)
            ->where('created_at', '>=', Carbon::now()->subSeconds(10))
            ->first();
        return $recentSale ? true : false;
    }

    private function actualDiscount($sale)
    {
        return $sale->punguzo_aina === 'bidhaa'
            ? $sale->punguzo * $sale->idadi
            : $sale->punguzo;
    }

    /**
     * Resolve a product's display image (same logic as Order/Showcase pages).
     * Returns storage URL/base64 data URL, or null when the product has no image
     * (blade then shows a clear placeholder). No business logic affected.
     */
    private function getProductImageUrl($product)
    {
        if (!$product->has_image) {
            return null;
        }
        if ($product->image_path) {
            $path = storage_path('app/public/' . $product->image_path);
            if (file_exists($path)) {
                try {
                    $content = file_get_contents($path);
                    $mimeType = $product->image_mime_type ?: mime_content_type($path);
                    return 'data:' . $mimeType . ';base64,' . base64_encode($content);
                } catch (\Exception $e) {
                    \Log::warning('Failed to read product image from filesystem: ' . $e->getMessage());
                }
            }
            if (Storage::disk('public')->exists($product->image_path)) {
                try {
                    $content = Storage::disk('public')->get($product->image_path);
                    $mimeType = $product->image_mime_type ?: Storage::disk('public')->mimeType($product->image_path);
                    return 'data:' . $mimeType . ';base64,' . base64_encode($content);
                } catch (\Exception $e) {
                    \Log::warning('Failed to read product image from storage: ' . $e->getMessage());
                }
            }
        }
        if (!empty($product->image)) {
            try {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = finfo_buffer($finfo, $product->image);
                finfo_close($finfo);
                return 'data:' . $mimeType . ';base64,' . base64_encode($product->image);
            } catch (\Exception $e) {
                \Log::warning('Failed to read product image from BLOB: ' . $e->getMessage());
            }
        }
        return null;
    }

    // ------------------- DISPLAY PAGE — lean & fast, original logic kept clear -------------------
    public function index()
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return redirect()->route('login')->withErrors(['Unauthorized access']);
        }
        $companyId = $user->company_id;

        // Ultra-lean first paint — defer heavy lists to AJAX (makes refresh as fast as other pages).
        // Only 2 paginated queries + financial aggregates on initial load; bidhaa/wateja via AJAX search.
        // MAUZO = TODAY'S SALES BY DEFAULT: initial page loads today's slice only (company-scoped,
        // indexed via company_id+created_at). Historical data stays in DB and remains available
        // through existing Reports + explicit filters (getFilteredSales / searchReceipts).
        // Calculations, workflow and business rules are unchanged — only the retrieved slice changes.
        $mauzosQuery = Mauzo::with('bidhaa:id,jina,aina,kipimo,bei_nunua')
            ->where('company_id', $companyId)
            ->select('id','company_id','receipt_no','bidhaa_id','idadi','bei','punguzo','punguzo_aina','jumla','lipa_kwa','lipa_kwa_type','created_at');
        $showHistory = request()->boolean('history')
            || request()->input('show') === 'all'
            || request()->filled('search')
            || request()->filled('start_date')
            || request()->filled('end_date');
        if ($showHistory) {
            // Explicit history request (e.g. user searched/filtered): honor it, company-scoped.
            if (request()->filled('search')) {
                $search = request()->input('search');
                $mauzosQuery->where(function ($q) use ($search) {
                    $q->whereHas('bidhaa', fn($b) => $b->where('jina', 'like', "%{$search}%"))
                      ->orWhere('receipt_no', 'like', "%{$search}%")
                      ->orWhere('lipa_kwa', 'like', "%{$search}%");
                });
            }
            if (request()->filled('start_date')) {
                $mauzosQuery->whereDate('created_at', '>=', request()->input('start_date'));
            }
            if (request()->filled('end_date')) {
                $mauzosQuery->whereDate('created_at', '<=', request()->input('end_date'));
            }
        } else {
            $mauzosQuery->whereDate('created_at', Carbon::today());
        }
        $mauzos = $mauzosQuery
            ->orderBy('created_at', 'desc')
            ->paginate(20);
        $mauzos->appends(request()->except('page'));

        // Products for sale dropdown + Weka Order grid (user must see/choose bidhaa).
        // Same product set/logic as Order page: lightweight cacheable storage URL first,
        // base64 fallback for legacy BLOB; products without images get null and the
        // blade shows a clear placeholder icon. Company-scoped, ordered by jina.
        $bidhaa = Bidhaa::active()->where('company_id', $companyId)
            ->select('id', 'jina', 'bei_kuuza', 'bei_uzo_jumla', 'bei_nunua', 'idadi', 'barcode', 'aina', 'kipimo', 'image', 'image_path', 'image_mime_type', 'image_size')
            ->orderBy('jina')->get();
        foreach ($bidhaa as $product) {
            $useUrl = ($product->image_path && Storage::disk('public')->exists($product->image_path))
                ? $product->image_url
                : null;
            $product->image_data_url = $useUrl ?? $this->getProductImageUrl($product);
        }
        // Lightweight JSON for JS price/stock lookups (no images — keeps page small).
        $bidhaaData = \Illuminate\Support\Facades\Cache::remember("mauzo_bidhaa_json_{$companyId}", 60, function () use ($companyId) {
            return Bidhaa::active()->where('company_id', $companyId)
                ->select('id', 'jina', 'bei_kuuza', 'bei_uzo_jumla', 'bei_nunua', 'idadi', 'barcode', 'aina', 'kipimo')
                ->orderBy('jina')->get();
        });
        $matumizi = collect();
        $wateja = Mteja::where('company_id', $companyId)->select('id','jina','simu','barua_pepe','anapoishi','customer_code')->orderBy('jina')->limit(30)->get();
        $madeni = collect();
        $marejeshos = collect();

        // Financial — use DB aggregates (fast)
        $financial = $this->getFinancialAggregates($companyId);

        // Keep legacy vars for original blade compat — lean but present so original loops don't break (view now prefers $financial)
        $todaysMauzos = collect();
        $todaysMarejeshos = collect();
        $todaysMatumizi = collect();
        $weeklyMatumizi = collect();
        $allTimeMauzos = collect();
        $allTimeMarejeshos = collect();
        $allMatumizi = collect();
        // Jumla tab: TODAY ONLY by default; explicit date request shows that date's groups.
        // Same DB-side grouping/math as before — only the date slice changes. Company-scoped.
        $jumlaPage = request()->input('jumla_page', 1);
        $jumlaSearch = request()->input('jumla_search');
        $jumlaDate = request()->input('jumla_date');
        if (!$jumlaDate || !strtotime($jumlaDate)) {
            $jumlaDate = Carbon::today()->format('Y-m-d');
        }
        $jumlaQuery = DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->when(true, fn ($q) => app(\App\Services\BranchContext::class)->applyToQuery($q, 'mauzos.branch_id'))
            ->whereDate('mauzos.created_at', $jumlaDate)
            ->when($jumlaSearch, function($q) use ($jumlaSearch) {
                $q->where(function($sub) use ($jumlaSearch) {
                    $sub->where('bidhaas.jina', 'like', "%{$jumlaSearch}%")
                        ->orWhere('bidhaas.aina', 'like', "%{$jumlaSearch}%");
                });
            })
            ->groupBy(DB::raw('DATE(mauzos.created_at)'), 'bidhaas.id', 'bidhaas.jina', 'bidhaas.aina', 'bidhaas.kipimo')
            ->selectRaw("DATE(mauzos.created_at) as tarehe, bidhaas.jina as jina, bidhaas.aina as aina, bidhaas.kipimo as kipimo, SUM(mauzos.idadi) as idadi, SUM(CASE WHEN mauzos.punguzo_aina='bidhaa' THEN mauzos.punguzo * mauzos.idadi ELSE mauzos.punguzo END) as punguzo, SUM(mauzos.jumla) as jumla, SUM((mauzos.bei - COALESCE(bidhaas.bei_nunua,0)) * mauzos.idadi - CASE WHEN mauzos.punguzo_aina='bidhaa' THEN mauzos.punguzo * mauzos.idadi ELSE mauzos.punguzo END) as faida")
            ->orderByDesc('tarehe');
        $groupedMauzos = $jumlaQuery->paginate(20, ['*'], 'jumla_page', $jumlaPage);
        $groupedMauzos->appends(request()->except('jumla_page'));
        // Keep old var for backward compat (now paginated, not 800)
        $allMauzos = $groupedMauzos;

        return view('mauzo.index', compact(
            'bidhaa', 'bidhaaData', 'mauzos', 'matumizi', 'wateja', 'madeni', 'marejeshos',
            'todaysMauzos', 'todaysMarejeshos', 'todaysMatumizi', 'weeklyMatumizi',
            'allTimeMauzos', 'allTimeMarejeshos', 'allMatumizi', 'allMauzos', 'financial', 'groupedMauzos'
        ));
    }

    private function getFinancialAggregates($companyId)
    {
        // Modernized: DB sums for aggregates, whereBetween for indexes — logic identical
        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        // Only today's slice needs row-level FIFO — keep SELECT minimal, indexed via company_id+created_at / tarehe
        $todayMauzos = Mauzo::with('bidhaa:id,bei_nunua')->where('company_id', $companyId)->whereBetween('created_at', [$todayStart, $todayEnd])->select('id','bidhaa_id','idadi','bei','punguzo','punguzo_aina','jumla')->get();
        $todayMarejeshos = Marejesho::with(['madeni.bidhaa:id,bei_nunua'])->where('company_id', $companyId)->whereBetween('tarehe', [$todayStart, $todayEnd])->get();
        $todayMatumiziCount = Matumizi::where('company_id', $companyId)->whereBetween('created_at', [$todayStart, $todayEnd])->count();

        // DB aggregates — no full table hydration (critical for high-volume companies)
        $mauzoLeoSum = (float) Mauzo::where('company_id', $companyId)->whereBetween('created_at', [$todayStart, $todayEnd])->sum('jumla');
        $mauzoLeoCount = Mauzo::where('company_id', $companyId)->whereBetween('created_at', [$todayStart, $todayEnd])->count();
        $marejeshoLeoSum = (float) Marejesho::where('company_id', $companyId)->whereBetween('tarehe', [$todayStart, $todayEnd])->sum('kiasi');
        $matumiziLeoSum = (float) Matumizi::where('company_id', $companyId)->whereBetween('created_at', [$todayStart, $todayEnd])->sum('gharama');
        $matumiziTotal = (float) Matumizi::where('company_id', $companyId)->sum('gharama');
        $mauzoTotalSum = (float) Mauzo::where('company_id', $companyId)->sum('jumla');
        $marejeshoTotal = (float) Marejesho::where('company_id', $companyId)->sum('kiasi');
        $mapatoLeo = $mauzoLeoSum + $marejeshoLeoSum;
        $fedhaLeo = $mapatoLeo - $matumiziLeoSum;
        $jumlaKuu = ($mauzoTotalSum + $marejeshoTotal) - $matumiziTotal;

        // FIFO profit — identical logic, only today's slice (small)
        $faidaMauzo = 0;
        foreach($todayMauzos as $mauzo){
            if($mauzo->bidhaa){
                $buyingPrice = $mauzo->bidhaa->bei_nunua ?? 0;
                $totalDiscount = $mauzo->punguzo_aina === 'bidhaa' ? $mauzo->punguzo * $mauzo->idadi : $mauzo->punguzo;
                $faidaMauzo += ($mauzo->bei - $buyingPrice) * $mauzo->idadi - $totalDiscount;
            }
        }
        $faidaMarejesho = 0;
        $debtProgress = [];
        $sorted = $todayMarejeshos->sortBy('tarehe');
        foreach($sorted as $marejesho){
            if(isset($marejesho->madeni) && isset($marejesho->madeni->bidhaa)){
                $debt = $marejesho->madeni;
                $debtId = $debt->id;
                $repaymentAmount = $marejesho->kiasi;
                if(!isset($debtProgress[$debtId])){
                    $buyingPrice = $debt->bidhaa->bei_nunua ?? 0;
                    $quantity = $debt->idadi;
                    $totalCost = $buyingPrice * $quantity;
                    $debtProgress[$debtId] = ['total_cost'=>$totalCost,'recovered_so_far'=>0,'is_cost_recovered'=>false];
                }
                $progress = &$debtProgress[$debtId];
                $remaining = $repaymentAmount;
                if(!$progress['is_cost_recovered']){
                    $toRecover = $progress['total_cost'] - $progress['recovered_so_far'];
                    if($remaining <= $toRecover){ $progress['recovered_so_far'] += $remaining; $remaining=0; }
                    else { $costPortion=$toRecover; $progress['recovered_so_far']+=$costPortion; $progress['is_cost_recovered']=true; $faidaMarejesho += ($remaining - $costPortion); $remaining=0; }
                }
                if($progress['is_cost_recovered'] && $remaining>0) $faidaMarejesho += $remaining;
            }
        }
        $faidaLeo = $faidaMauzo + $faidaMarejesho;
        $faidaHalisi = $faidaLeo - $matumiziLeoSum;

        return [
            'mauzo_leo_sum' => $mauzoLeoSum,
            'mauzo_leo_count' => $mauzoLeoCount,
            'marejesho_leo_sum' => $marejeshoLeoSum,
            'matumizi_leo_sum' => $matumiziLeoSum,
            'matumizi_leo_count' => $todayMatumiziCount,
            'matumizi_total' => $matumiziTotal,
            'mauzo_total_sum' => $mauzoTotalSum,
            'marejesho_total' => $marejeshoTotal,
            'mapato_leo' => $mapatoLeo,
            'fedha_leo' => $fedhaLeo,
            'jumla_kuu' => $jumlaKuu,
            'faida_leo' => $faidaLeo,
            'faida_mauzo' => $faidaMauzo,
            'faida_marejesho' => $faidaMarejesho,
            'faida_jumla' => $faidaLeo,
            'faida_halisi' => $faidaHalisi,
        ];
    }

    // ------------------- FINANCIAL DATA (AJAX) — lean wrapper, existing logic kept clear -------------------
    public function getFinancialData(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $agg = $this->getFinancialAggregates($companyId);
        return response()->json([
            'success' => true,
            'data' => [
                'mapato_leo' => number_format($agg['mapato_leo'], 2),
                'faida_leo' => number_format($agg['faida_leo'], 2),
                'matumizi_leo' => number_format($agg['matumizi_leo_sum'], 2),
                'fedha_leo' => number_format($agg['fedha_leo'], 2),
                'faida_halisi' => number_format($agg['faida_halisi'], 2),
                'jumla_kuu' => number_format($agg['jumla_kuu'], 2),
                'mapato_mauzo' => number_format($agg['mauzo_leo_sum'], 2),
                'faida_mauzo' => number_format($agg['faida_mauzo'], 2),
                'matumizi_jumla' => number_format($agg['matumizi_total'], 2),
                'total_mapato' => number_format($agg['mauzo_total_sum'] + $agg['marejesho_total'], 2),
                'total_matumizi' => number_format($agg['matumizi_total'], 2),
                'raw' => $agg
            ]
        ]);
    }

    // ------------------- AJAX SEARCH: Bidhaa for fast dropdown (deferred) -------------------
    public function searchBidhaa(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $q = trim($request->input('q', ''));
        $query = Bidhaa::active()->where('company_id', $companyId)
            ->select('id','jina','bei_kuuza','bei_uzo_jumla','bei_nunua','idadi','barcode','aina','kipimo')
            ->orderBy('jina');
        if ($q !== '') {
            $query->where(function($sub) use ($q) {
                $sub->where('jina', 'LIKE', "%{$q}%")
                    ->orWhere('aina', 'LIKE', "%{$q}%")
                    ->orWhere('barcode', 'LIKE', "%{$q}%")
                    ->orWhere('kipimo', 'LIKE', "%{$q}%");
            });
        }
        $data = $query->limit(30)->get();
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function searchCustomers(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $q = trim($request->input('q', ''));
        $query = Mteja::where('company_id', $companyId)
            ->select('id','jina','simu','barua_pepe','anapoishi','customer_code')
            ->orderBy('jina');
        if ($q !== '') {
            $query->where(function($sub) use ($q) {
                $sub->where('jina', 'LIKE', "%{$q}%")
                    ->orWhere('simu', 'LIKE', "%{$q}%")
                    ->orWhere('customer_code', 'LIKE', "%{$q}%");
            });
        }
        $data = $query->limit(20)->get();
        return response()->json(['success' => true, 'data' => $data]);
    }

    // ------------------- CHECK DOUBLE SALE -------------------
    public function checkDoubleSale($bidhaaId)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $recentSale = Mauzo::where('company_id', $companyId)
            ->where('bidhaa_id', $bidhaaId)
            ->where('created_at', '>=', Carbon::now()->subMinutes(3))
            ->orderBy('created_at', 'desc')
            ->first();
        return response()->json([
            'success' => true,
            'recent_sale' => $recentSale,
            'has_double_sale' => $recentSale ? true : false
        ]);
    }

    // ------------------- MAIN STORE ENTRY -------------------
    public function store(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        $companyId = $user->company_id;
        if ($request->has('kopesha') && $request->kopesha == '1') {
            return $this->storeLoan($request);
        }
        if ($request->has('check_double_sale') && $request->check_double_sale == '1') {
            if ($this->checkDoubleSaleInController($request->bidhaa_id, $companyId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Double sale detected! Please confirm you want to proceed.',
                    'notification' => 'Double sale detected!',
                    'double_sale' => true
                ], 422);
            }
        }
        return $this->storeRegularSale($request, $companyId);
    }

    private function storeRegularSale(Request $request, $companyId)
    {
        return DB::transaction(function () use ($request, $companyId) {
            $validator = Validator::make($request->all(), [
                'bidhaa_id'    => 'required|exists:bidhaas,id',
                'idadi'        => 'required|numeric|min:0.01',
                'bei'          => 'required|numeric',
                'punguzo'      => 'nullable|numeric|min:0',
                'punguzo_aina' => 'nullable|in:bidhaa,jumla',
                'jumla'        => 'required|numeric',
                'lipa_kwa'     => 'nullable|in:cash,lipa_namba,bank',
                'lipa_kwa_type' => 'nullable|required_if:lipa_kwa,lipa_namba,bank',
                'mteja_id'     => 'nullable|exists:mtejas,id',
                'bei_type'     => 'nullable|in:rejareja,jumla',
                'send_receipt' => 'nullable|boolean',
                'send_to_phone' => 'nullable|string|max:20',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'notification' => 'Kosa katika taarifa!'], 422);
            }

            // Validate lipa_kwa_type based on lipa_kwa
            if ($request->lipa_kwa === 'lipa_namba') {
                $validLipaLipaTypes = ['mpesa', 'mixx_by_yas', 'airtel_money', 'halopesa', 'other'];
                if (!in_array($request->lipa_kwa_type, $validLipaLipaTypes)) {
                    return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Lipa Namba', 'notification' => 'Aina ya Lipa Namba si sahihi!'], 422);
                }
            }
            
            if ($request->lipa_kwa === 'bank') {
                $validBankTypes = ['crdb', 'nmb', 'nbc', 'other'];
                if (!in_array($request->lipa_kwa_type, $validBankTypes)) {
                    return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Benki', 'notification' => 'Aina ya Benki si sahihi!'], 422);
                }
            }

            $bidhaa = Bidhaa::where('id', $request->bidhaa_id)->where('company_id', $companyId)->first();
            if (!$bidhaa) {
                return response()->json(['success' => false, 'message' => 'Bidhaa haipatikani', 'notification' => 'Bidhaa haipo!'], 404);
            }
            
            if ($bidhaa->expiry && $bidhaa->expiry < now()->toDateString()) {
                return response()->json(['success' => false, 'message' => 'Bidhaa hii ime-expire', 'notification' => 'Bidhaa ime-expire!'], 422);
            }
            
            // Determine which price to use based on bei_type selection
            $priceType = $request->bei_type ?? 'rejareja';
            $priceToUse = $request->bei;
            
            // Validate that the price matches the selected type
            if ($priceType === 'rejareja') {
                $expectedPrice = $bidhaa->bei_kuuza;
                if (abs($priceToUse - $expectedPrice) > 0.01 && $expectedPrice > 0) {
                    $priceToUse = $expectedPrice;
                }
            } elseif ($priceType === 'jumla' && $bidhaa->bei_uzo_jumla && $bidhaa->bei_uzo_jumla > 0) {
                $expectedPrice = $bidhaa->bei_uzo_jumla;
                if (abs($priceToUse - $expectedPrice) > 0.01 && $expectedPrice > 0) {
                    $priceToUse = $expectedPrice;
                }
            }
            
            if ($request->idadi > $bidhaa->idadi) {
                return response()->json(['success' => false, 'message' => "Stock haijatosha, baki ni {$bidhaa->idadi}", 'notification' => 'Stock haitoshi!'], 422);
            }

            $baseTotal = $priceToUse * $request->idadi;
            $discount = $request->punguzo ?? 0;
            $discountType = $request->punguzo_aina ?? 'bidhaa';
            $actualDiscount = ($discountType === 'bidhaa') ? $discount * $request->idadi : $discount;
            $profit = ($priceToUse - $bidhaa->bei_nunua) * $request->idadi;

            // Validate discount based on type
            if ($discountType === 'jumla') {
                if ($discount > $baseTotal) {
                    return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi jumla ya " . number_format($baseTotal, 2) . " Tsh", 'notification' => 'Punguzo limepita kiasi!'], 422);
                }
                if ($discount > $profit) {
                    return response()->json(['success' => false, 'message' => "Punguzo la jumla haliruhusiwi kuzidi faida ya " . number_format($profit, 2) . " Tsh", 'notification' => 'Punguzo limezidi faida!'], 422);
                }
            } else {
                $maxDiscountPerItem = $priceToUse - $bidhaa->bei_nunua;
                if ($discount > $maxDiscountPerItem) {
                    return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi faida ya " . number_format($maxDiscountPerItem, 2) . " Tsh kwa kila bidhaa", 'notification' => 'Punguzo limepita kiasi!'], 422);
                }
            }

            $finalTotal = $baseTotal - $actualDiscount;
            if (abs($finalTotal - $request->jumla) > 0.01) {
                return response()->json(['success' => false, 'message' => "Jumla iliyoingizwa (" . number_format($request->jumla, 2) . ") si sahihi. Jumla sahihi ni " . number_format($finalTotal, 2), 'notification' => 'Jumla si sahihi!'], 422);
            }

            $bidhaa->decrement('idadi', $request->idadi);
            $receiptNo = $this->generateReceiptNo($companyId, $bidhaa->branch_id);
            $saleDate = $this->getSaleDate($request);

            $mauzo = new Mauzo();
            $mauzo->company_id = $companyId;
            $mauzo->receipt_no = $receiptNo;
            $mauzo->bidhaa_id = $request->bidhaa_id;
            $mauzo->idadi = $request->idadi;
            $mauzo->bei = $priceToUse;
            $mauzo->bei_type_used = $priceType;
            $mauzo->punguzo = $discount;
            $mauzo->punguzo_aina = $discountType;
            $mauzo->jumla = $finalTotal;
            $mauzo->lipa_kwa = $request->lipa_kwa ?? 'cash';
            $mauzo->lipa_kwa_type = ($request->lipa_kwa === 'cash') ? null : $request->lipa_kwa_type;
            $mauzo->mteja_id = $request->mteja_id;
            $mauzo->sale_date = $saleDate;
            $mauzo->created_at = $saleDate;
            $mauzo->updated_at = $saleDate;
            
            // Add user tracking (who made the sale)
            if (Auth::guard('web')->check()) {
                $mauzo->user_id = Auth::id();
                $mauzo->mfanyakazi_id = null;
            } elseif (Auth::guard('mfanyakazi')->check()) {
                $mauzo->user_id = null;
                $mauzo->mfanyakazi_id = Auth::guard('mfanyakazi')->id();
            }
            
            $mauzo->save();
            ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);

            if ($this->webActor() instanceof \App\Models\Wafanyakazi && !$saleDate->isToday()) {
                $this->notifyBackdatedSale($companyId, $bidhaa->branch_id, $bidhaa->jina, $request->idadi, (float) $finalTotal, $saleDate);
            }

            // Send SMS receipt if requested
            $sendReceipt = $request->input('send_receipt', false);
            if ($sendReceipt == '1' || $sendReceipt === true || $sendReceipt === 'true') {
                $phoneNumber = null;
                
                if ($request->mteja_id) {
                    $mteja = Mteja::find($request->mteja_id);
                    if ($mteja && $mteja->simu) {
                        $phoneNumber = $mteja->simu;
                    }
                } else {
                    $phoneNumber = $request->input('send_to_phone');
                }
                
                if ($phoneNumber && !empty(trim($phoneNumber))) {
                    $this->sendReceiptAfterSale($mauzo, $phoneNumber);
                }
            }

            return response()->json([
                'success' => true, 
                'message' => 'Mauzo yamerekodiwa kikamilifu!', 
                'notification' => 'Mauzo yamefanikiwa!', 
                'receipt_no' => $receiptNo, 
                'data' => $mauzo
            ]);
        });
    }

    /**
     * Send receipt SMS after successful sale
     */
    private function sendReceiptAfterSale($sale, $phoneNumber)
    {
        try {
            $company = \App\Models\Company::find($sale->company_id);
            $user = $this->getAuthUser();
            
            $sales = Mauzo::with('bidhaa')
                ->where('company_id', $sale->company_id)
                ->where('receipt_no', $sale->receipt_no)
                ->get();
            
            $phone = preg_replace('/[^0-9]/', '', $phoneNumber);
            if (substr($phone, 0, 1) == '0') $phone = '255' . substr($phone, 1);
            if (substr($phone, 0, 1) == '7') $phone = '255' . $phone;
            if (strlen($phone) != 12) {
                \Log::warning("Invalid phone number format: {$phone}");
                return false;
            }
            
            $websiteUrl = 'www.mauzosheetai.co.tz';
            
            $message = "";
            if ($company && $company->company_name) {
                $message .= strtoupper($company->company_name) . "\n";
            }
            $message .= "RISITI: " . $sale->receipt_no . "\n";
            $message .= "Tarehe: " . now()->format('d/m/Y H:i') . "\n";
            $message .= str_repeat("-", 25) . "\n";
            
            foreach ($sales as $item) {
                $message .= $item->bidhaa->jina . "\n";
                $message .= "  " . number_format($item->idadi, 2) . " x " . number_format($item->bei, 0) . " = " . number_format($item->jumla, 0) . "\n";
                if ($item->punguzo > 0) {
                    $discountAmount = $item->punguzo_aina === 'bidhaa' ? $item->punguzo * $item->idadi : $item->punguzo;
                    $message .= "  Punguzo: -" . number_format($discountAmount, 0) . "\n";
                }
            }
            
            $message .= str_repeat("-", 25) . "\n";
            $totalPunguzo = $sales->sum(function($item) {
                return $item->punguzo_aina === 'bidhaa' ? $item->punguzo * $item->idadi : $item->punguzo;
            });
            $subtotal = $sales->sum('jumla') + $totalPunguzo;
            
            if ($totalPunguzo > 0) {
                $message .= "Jumla Ndogo: " . number_format($subtotal, 0) . "\n";
                $message .= "Punguzo: -" . number_format($totalPunguzo, 0) . "\n";
                $message .= str_repeat("-", 25) . "\n";
            }
            
            $message .= "JUMLA: " . number_format($sales->sum('jumla'), 0) . "/=\n";
            $paymentText = match($sale->lipa_kwa) {
                'cash' => 'CASH',
                'lipa_namba' => 'LIPA NAMBA',
                'bank' => 'BENKI',
                default => strtoupper($sale->lipa_kwa)
            };
            $message .= "Malipo: " . $paymentText . "\n";
            $message .= str_repeat("-", 25) . "\n";
            $message .= "ASANTE KWA KUNUNUA!\n";
            $message .= $websiteUrl . "\n";
            
            $result = $this->smsService->sendSms($phone, $message, 'RECEIPT_' . $sale->receipt_no);
            \Log::info("SMS sent for receipt {$sale->receipt_no} to {$phone}: " . ($result['success'] ? 'Success' : 'Failed'));
            
            return $result['success'] ?? false;
        } catch (\Exception $e) {
            \Log::error('Error sending receipt SMS after sale: ' . $e->getMessage());
            return false;
        }
    }

    private function storeLoan(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        $companyId = $user->company_id;

        return DB::transaction(function () use ($request, $companyId) {
            $validator = Validator::make($request->all(), [
                'bidhaa_id'      => 'required|exists:bidhaas,id',
                'idadi'          => 'required|numeric|min:0.01',
                'bei'            => 'required|numeric',
                'jumla'          => 'required|numeric',
                'punguzo'        => 'nullable|numeric|min:0',
                'punguzo_aina'   => 'nullable|in:bidhaa,jumla',
                'jina_mkopaji'   => 'required|string|max:255',
                'simu'           => 'required|string|max:20',
                'tarehe_malipo'  => 'required|date',
                'mteja_id'       => 'nullable|exists:mtejas,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false, 
                    'message' => $validator->errors()->first(), 
                    'notification' => 'Kosa katika taarifa!'
                ], 422);
            }

            $bidhaa = Bidhaa::where('id', $request->bidhaa_id)->where('company_id', $companyId)->first();
            if (!$bidhaa) {
                return response()->json([
                    'success' => false, 
                    'message' => 'Bidhaa haipatikani', 
                    'notification' => 'Bidhaa haipo!'
                ], 404);
            }
            
            $priceToUse = $request->bei;
            
            if ($bidhaa->expiry && $bidhaa->expiry < now()->toDateString()) {
                return response()->json([
                    'success' => false, 
                    'message' => "Bidhaa hii ime-expire.", 
                    'notification' => 'Bidhaa ime-expire!'
                ], 422);
            }
            
            if ($request->idadi > $bidhaa->idadi) {
                return response()->json([
                    'success' => false, 
                    'message' => "Stock haijatosha, baki ni {$bidhaa->idadi}.", 
                    'notification' => 'Stock haitoshi!'
                ], 422);
            }

            $baseTotal = $priceToUse * $request->idadi;
            $discount = $request->punguzo ?? 0;
            $discountType = $request->punguzo_aina ?? 'bidhaa';
            $actualDiscount = ($discountType === 'bidhaa') ? $discount * $request->idadi : $discount;
            $profit = ($priceToUse - $bidhaa->bei_nunua) * $request->idadi;

            // Validate discount
            if ($discountType === 'jumla') {
                if ($discount > $baseTotal) {
                    return response()->json([
                        'success' => false, 
                        'message' => "Punguzo haliruhusiwi kuzidi jumla ya " . number_format($baseTotal, 2) . " Tsh", 
                        'notification' => 'Punguzo limepita kiasi!'
                    ], 422);
                }
                if ($discount > $profit) {
                    return response()->json([
                        'success' => false, 
                        'message' => "Punguzo la jumla haliruhusiwi kuzidi faida ya " . number_format($profit, 2) . " Tsh", 
                        'notification' => 'Punguzo limezidi faida!'
                    ], 422);
                }
            } else {
                $maxDiscountPerItem = $priceToUse - $bidhaa->bei_nunua;
                if ($discount > $maxDiscountPerItem) {
                    return response()->json([
                        'success' => false, 
                        'message' => "Punguzo haliruhusiwi kuzidi faida ya " . number_format($maxDiscountPerItem, 2) . " Tsh kwa kila bidhaa", 
                        'notification' => 'Punguzo limepita kiasi!'
                    ], 422);
                }
            }

            $finalTotal = $baseTotal - $actualDiscount;
            
            if (abs($finalTotal - $request->jumla) > 0.01) {
                return response()->json([
                    'success' => false, 
                    'message' => "Jumla iliyoingizwa (" . number_format($request->jumla, 2) . ") si sahihi. Jumla sahihi ni " . number_format($finalTotal, 2), 
                    'notification' => 'Jumla si sahihi!'
                ], 422);
            }

            // Decrement stock
            $bidhaa->decrement('idadi', $request->idadi);

            // Customer handling
            $mtejaName = $request->jina_mkopaji;
            $mtejaPhone = $request->simu;
            $actualMtejaId = $request->mteja_id;
            
            if (!$actualMtejaId) {
                $existingMteja = Mteja::where('simu', $request->simu)
                    ->where('company_id', $companyId)
                    ->first();
                
                if ($existingMteja) {
                    $actualMtejaId = $existingMteja->id;
                } else {
                    $newMteja = Mteja::create([
                        'company_id' => $companyId,
                        'jina' => $request->jina_mkopaji,
                        'simu' => $request->simu,
                        'barua_pepe' => $request->barua_pepe ?? null,
                        'anapoishi' => $request->anapoishi ?? null
                    ]);
                    $actualMtejaId = $newMteja->id;
                }
            }
            
            $saleDate = $this->getSaleDate($request);
            
            // Create the loan record
            $deni = Madeni::create([
                'company_id'     => $companyId,
                'bidhaa_id'      => $request->bidhaa_id,
                'mteja_id'       => $actualMtejaId,
                'idadi'          => $request->idadi,
                'bei'            => $priceToUse,
                'jumla'          => $finalTotal,
                'punguzo'        => $discount,
                'punguzo_aina'   => $discountType,
                'baki'           => $finalTotal,
                'jina_mkopaji'   => $mtejaName,
                'simu'           => $mtejaPhone,
                'tarehe_malipo'  => $request->tarehe_malipo,
            ]);

            // Add activity logging for loan
            ActivityHelper::log('debt_created', "Deni jipya: {$deni->jina_mkopaji} - {$bidhaa->jina} - Tsh " . number_format($deni->jumla, 0), $deni, $deni->jumla);

            // Manually set timestamps for backdating if needed
            if ($saleDate != now()) {
                $deni->created_at = $saleDate;
                $deni->updated_at = $saleDate;
                $deni->save();
            }

            $this->notifyDebtCreated($companyId, $bidhaa->branch_id ?? null, (string) $deni->jina_mkopaji, (float) $deni->jumla, 1);

            return response()->json([
                'success' => true, 
                'message' => 'Deni limerekodiwa kikamilifu!', 
                'notification' => 'Deni limefanikiwa!', 
                'data' => $deni
            ]);
        });
    }

    // ------------------- BARCODE SALE (multiple rows) -------------------
    public function storeBarcode(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        $companyId = $user->company_id;
        $items = $request->input('items', []);
        $paymentMethod = $request->input('lipa_kwa', 'cash');
        $paymentType = $request->input('lipa_kwa_type', null);
        $priceType = $request->input('bei_type', 'rejareja');

        // Validate payment type
        if ($paymentMethod === 'lipa_namba') {
            $validTypes = ['mpesa', 'mixx_by_yas', 'airtel_money', 'halopesa', 'other'];
            if (!in_array($paymentType, $validTypes)) {
                return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Lipa Namba', 'notification' => 'Aina ya Lipa Namba si sahihi!'], 422);
            }
        }
        
        if ($paymentMethod === 'bank') {
            $validTypes = ['crdb', 'nmb', 'nbc', 'other'];
            if (!in_array($paymentType, $validTypes)) {
                return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Benki', 'notification' => 'Aina ya Benki si sahihi!'], 422);
            }
        }
        
        $saleDate = $this->getSaleDate($request);
        
        return DB::transaction(function () use ($items, $companyId, $paymentMethod, $paymentType, $priceType, $saleDate, $request) {
            $receiptNo = $this->generateReceiptNo($companyId);
            foreach ($items as $item) {
                $validated = Validator::make($item, [
                    'bidhaa_id' => 'required|exists:bidhaas,id',
                    'idadi'     => 'required|numeric|min:0.01',
                    'punguzo'   => 'nullable|numeric|min:0',
                    'punguzo_aina' => 'nullable|in:bidhaa,jumla',
                ])->validate();

                $bidhaa = Bidhaa::where('id', $validated['bidhaa_id'])->where('company_id', $companyId)->first();
                if (!$bidhaa) {
                    return response()->json(['success' => false, 'message' => "Bidhaa haipatikani!", 'notification' => 'Bidhaa haipo!'], 404);
                }
                if ($bidhaa->expiry && $bidhaa->expiry < now()->toDateString()) {
                    return response()->json(['success' => false, 'message' => "Bidhaa {$bidhaa->jina} ime-expire.", 'notification' => 'Bidhaa ime-expire!'], 422);
                }
                if ($validated['idadi'] > $bidhaa->idadi) {
                    return response()->json(['success' => false, 'message' => "Stock haijatosha kwa {$bidhaa->jina}, baki ni {$bidhaa->idadi}.", 'notification' => 'Stock haitoshi!'], 422);
                }

                $priceToUse = $bidhaa->bei_kuuza;
                if ($priceType === 'jumla' && $bidhaa->bei_uzo_jumla && $bidhaa->bei_uzo_jumla > 0) {
                    $priceToUse = $bidhaa->bei_uzo_jumla;
                }

                $baseTotal = $priceToUse * $validated['idadi'];
                $discount = $validated['punguzo'] ?? 0;
                $discountType = $validated['punguzo_aina'] ?? 'bidhaa';
                $actualDiscount = ($discountType === 'bidhaa') ? $discount * $validated['idadi'] : $discount;
                $profit = ($priceToUse - $bidhaa->bei_nunua) * $validated['idadi'];

                if ($discountType === 'jumla') {
                    if ($discount > $baseTotal) {
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi jumla ya " . number_format($baseTotal, 2) . " Tsh", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                    if ($discount > $profit) {
                        return response()->json(['success' => false, 'message' => "Punguzo la jumla haliruhusiwi kuzidi faida ya " . number_format($profit, 2) . " Tsh kwa {$bidhaa->jina}", 'notification' => 'Punguzo limezidi faida!'], 422);
                    }
                } else {
                    $maxDiscount = ($priceToUse - $bidhaa->bei_nunua) * $validated['idadi'];
                    if ($actualDiscount > $maxDiscount) {
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi faida ya " . number_format($maxDiscount, 2) . " Tsh kwa {$bidhaa->jina}", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                }

                $jumla = $baseTotal - $actualDiscount;
                $bidhaa->decrement('idadi', $validated['idadi']);
                
                $mauzo = new Mauzo();
                $mauzo->company_id = $companyId;
                $mauzo->receipt_no = $receiptNo;
                $mauzo->bidhaa_id = $bidhaa->id;
                $mauzo->idadi = $validated['idadi'];
                $mauzo->bei = $priceToUse;
                $mauzo->bei_type_used = $priceType;
                $mauzo->punguzo = $discount;
                $mauzo->punguzo_aina = $discountType;
                $mauzo->jumla = $jumla;
                $mauzo->lipa_kwa = $paymentMethod;
                $mauzo->lipa_kwa_type = ($paymentMethod === 'cash') ? null : $paymentType;
                $mauzo->sale_date = $saleDate;
                $mauzo->created_at = $saleDate;
                $mauzo->updated_at = $saleDate;
                
                // Add user tracking
                if (Auth::guard('web')->check()) {
                    $mauzo->user_id = Auth::id();
                    $mauzo->mfanyakazi_id = null;
                } elseif (Auth::guard('mfanyakazi')->check()) {
                    $mauzo->user_id = null;
                    $mauzo->mfanyakazi_id = Auth::guard('mfanyakazi')->id();
                }
                
                $mauzo->save();
                ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);
            }

            if ($this->webActor() instanceof \App\Models\Wafanyakazi && !$saleDate->isToday()) {
                $barcodeTotal = (float) Mauzo::where('company_id', $companyId)->where('receipt_no', $receiptNo)->sum('jumla');
                $barcodeBranchId = Mauzo::where('company_id', $companyId)->where('receipt_no', $receiptNo)->value('branch_id');
                $this->notifyBackdatedSale($companyId, $barcodeBranchId, '', count($items), $barcodeTotal, $saleDate, true);
            }

            return response()->json(['success' => true, 'message' => 'Mauzo yamerekodiwa kikamilifu!', 'notification' => 'Mauzo yamefanikiwa!', 'receipt_no' => $receiptNo]);
        });
    }

    // ------------------- KIKAPU SALE (multiple products) -------------------
    public function storeKikapu(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        $companyId = $user->company_id;

        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1',
            'items.*.jina' => 'required|string',
            'items.*.bei' => 'required|numeric',
            'items.*.idadi' => 'required|numeric|min:0.01',
            'items.*.punguzo' => 'nullable|numeric|min:0',
            'items.*.punguzo_aina' => 'nullable|in:bidhaa,jumla',
            'items.*.bidhaa_id' => 'required|exists:bidhaas,id',
            'lipa_kwa' => 'nullable|in:cash,lipa_namba,bank',
            'lipa_kwa_type' => 'nullable|required_if:lipa_kwa,lipa_namba,bank',
            'mteja_id' => 'nullable|exists:mtejas,id',
            'send_receipt' => 'nullable|boolean',
            'send_to_phone' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'notification' => 'Kosa katika taarifa!'], 422);
        }
        
        if ($request->lipa_kwa === 'lipa_namba') {
            $validTypes = ['mpesa', 'mixx_by_yas', 'airtel_money', 'halopesa', 'other'];
            if (!in_array($request->lipa_kwa_type, $validTypes)) {
                return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Lipa Namba', 'notification' => 'Aina ya Lipa Namba si sahihi!'], 422);
            }
        }
        
        if ($request->lipa_kwa === 'bank') {
            $validTypes = ['crdb', 'nmb', 'nbc', 'other'];
            if (!in_array($request->lipa_kwa_type, $validTypes)) {
                return response()->json(['success' => false, 'message' => 'Tafadhali chagua aina sahihi ya Benki', 'notification' => 'Aina ya Benki si sahihi!'], 422);
            }
        }
        
        $saleDate = $this->getSaleDate($request);
        $receiptNo = $this->generateReceiptNo($companyId);
        $paymentMethod = $request->input('lipa_kwa', 'cash');
        $paymentType = $request->input('lipa_kwa_type', null);
        $sendReceipt = $request->input('send_receipt', false);
        $sendToPhone = $request->input('send_to_phone');

        try {
            DB::beginTransaction();

            foreach ($request->items as $item) {
                $bidhaa = Bidhaa::where('id', $item['bidhaa_id'])->where('company_id', $companyId)->first();
                if (!$bidhaa) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => "Bidhaa {$item['jina']} haipatikani", 'notification' => 'Bidhaa haipo!'], 404);
                }

                if ($item['idadi'] > $bidhaa->idadi) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => "Stock haitoshi kwa {$bidhaa->jina}, baki ni {$bidhaa->idadi}", 'notification' => 'Stock haitoshi!'], 422);
                }

                $baseTotal = $item['bei'] * $item['idadi'];
                $discount = $item['punguzo'] ?? 0;
                $discountType = $item['punguzo_aina'] ?? 'bidhaa';
                $actualDiscount = ($discountType === 'bidhaa') ? $discount * $item['idadi'] : $discount;
                $profit = ($item['bei'] - $bidhaa->bei_nunua) * $item['idadi'];

                if ($discountType === 'jumla') {
                    if ($discount > $baseTotal) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi jumla ya " . number_format($baseTotal, 2) . " Tsh kwa {$bidhaa->jina}", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                    if ($discount > $profit) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo la jumla haliruhusiwi kuzidi faida ya " . number_format($profit, 2) . " Tsh kwa {$bidhaa->jina}", 'notification' => 'Punguzo limezidi faida!'], 422);
                    }
                } else {
                    $maxDiscountPerItem = $item['bei'] - $bidhaa->bei_nunua;
                    if ($discount > $maxDiscountPerItem) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi faida ya " . number_format($maxDiscountPerItem, 2) . " Tsh kwa kila {$bidhaa->jina}", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                }

                $jumla = $baseTotal - $actualDiscount;

                $mauzo = new Mauzo();
                $mauzo->company_id = $companyId;
                $mauzo->receipt_no = $receiptNo;
                $mauzo->bidhaa_id = $bidhaa->id;
                $mauzo->idadi = $item['idadi'];
                $mauzo->bei = $item['bei'];
                $mauzo->punguzo = $discount;
                $mauzo->punguzo_aina = $discountType;
                $mauzo->jumla = $jumla;
                $mauzo->lipa_kwa = $paymentMethod;
                $mauzo->lipa_kwa_type = ($paymentMethod === 'cash') ? null : $paymentType;
                $mauzo->mteja_id = $request->mteja_id;
                $mauzo->sale_date = $saleDate;
                $mauzo->created_at = $saleDate;
                $mauzo->updated_at = $saleDate;

                // Add user tracking
                if (Auth::guard('web')->check()) {
                    $mauzo->user_id = Auth::id();
                    $mauzo->mfanyakazi_id = null;
                } elseif (Auth::guard('mfanyakazi')->check()) {
                    $mauzo->user_id = null;
                    $mauzo->mfanyakazi_id = Auth::guard('mfanyakazi')->id();
                }

                $mauzo->save();
                ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);

                $bidhaa->decrement('idadi', $item['idadi']);
            }

            DB::commit();

            if ($this->webActor() instanceof \App\Models\Wafanyakazi && !$saleDate->isToday()) {
                $kikapuTotal = (float) Mauzo::where('company_id', $companyId)->where('receipt_no', $receiptNo)->sum('jumla');
                $kikapuBranchId = Mauzo::where('company_id', $companyId)->where('receipt_no', $receiptNo)->value('branch_id');
                $this->notifyBackdatedSale($companyId, $kikapuBranchId, '', count($request->items), $kikapuTotal, $saleDate, true);
            }
            
            if ($sendReceipt && $sendToPhone) {
                $sales = Mauzo::with('bidhaa')
                    ->where('company_id', $companyId)
                    ->where('receipt_no', $receiptNo)
                    ->get();
                
                if ($sales->isNotEmpty()) {
                    $this->sendKikapuReceiptSms($sales, $sendToPhone, $companyId);
                }
            }
            
            return response()->json(['success' => true, 'message' => 'Mauzo ya kikapu yamehifadhiwa kikamilifu!', 'notification' => 'Kikapu kimefanikiwa!', 'receipt_no' => $receiptNo]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Kuna tatizo kwenye kuhifadhi mauzo: ' . $e->getMessage(), 'notification' => 'Kuna tatizo!'], 500);
        }
    }

    /**
     * Send SMS receipt for kikapu sales
     */
    private function sendKikapuReceiptSms($sales, $phoneNumber, $companyId)
    {
        try {
            $company = \App\Models\Company::find($companyId);
            
            $phone = preg_replace('/[^0-9]/', '', $phoneNumber);
            if (substr($phone, 0, 1) == '0') $phone = '255' . substr($phone, 1);
            if (substr($phone, 0, 1) == '7') $phone = '255' . $phone;
            if (strlen($phone) != 12) {
                \Log::warning("Invalid phone number format for kikapu receipt: {$phone}");
                return false;
            }
            
            $receiptNo = $sales->first()->receipt_no;
            $websiteUrl = 'www.mauzosheetai.co.tz';
            
            $message = "";
            if ($company && $company->company_name) {
                $message .= strtoupper($company->company_name) . "\n";
            }
            $message .= "RISITI: " . $receiptNo . "\n";
            $message .= "Tarehe: " . now()->format('d/m/Y H:i') . "\n";
            $message .= str_repeat("-", 25) . "\n";
            
            $subtotal = 0;
            $totalPunguzo = 0;
            
            foreach ($sales as $item) {
                $message .= $item->bidhaa->jina . "\n";
                $message .= "  " . number_format($item->idadi, 2) . " x " . number_format($item->bei, 0) . " = " . number_format($item->jumla, 0) . "\n";
                
                $discountAmount = ($item->punguzo_aina === 'bidhaa') 
                    ? $item->punguzo * $item->idadi 
                    : $item->punguzo;
                
                if ($discountAmount > 0) {
                    $message .= "  Punguzo: -" . number_format($discountAmount, 0) . "\n";
                    $totalPunguzo += $discountAmount;
                }
                
                $subtotal += $item->bei * $item->idadi;
            }
            
            $message .= str_repeat("-", 25) . "\n";
            
            if ($totalPunguzo > 0) {
                $message .= "Jumla Ndogo: " . number_format($subtotal, 0) . "\n";
                $message .= "Punguzo: -" . number_format($totalPunguzo, 0) . "\n";
                $message .= str_repeat("-", 25) . "\n";
            }
            
            $total = $sales->sum('jumla');
            $message .= "JUMLA: " . number_format($total, 0) . "/=\n";
            
            $paymentMethod = $sales->first()->lipa_kwa ?? 'cash';
            $paymentText = match($paymentMethod) {
                'cash' => 'CASH',
                'lipa_namba' => 'LIPA NAMBA',
                'bank' => 'BENKI',
                default => strtoupper($paymentMethod)
            };
            $message .= "Malipo: " . $paymentText . "\n";
            $message .= str_repeat("-", 25) . "\n";
            $message .= "ASANTE KWA KUNUNUA!\n";
            $message .= $websiteUrl . "\n";
            
            $result = $this->smsService->sendSms($phone, $message, 'RECEIPT_' . $receiptNo);
            \Log::info("Kikapu SMS sent for receipt {$receiptNo} to {$phone}: " . ($result['success'] ? 'Success' : 'Failed'));
            
            return $result['success'] ?? false;
        } catch (\Exception $e) {
            \Log::error('Error sending kikapu receipt SMS: ' . $e->getMessage());
            return false;
        }
    }

    // ------------------- KIKAPU LOAN (multiple products) -------------------
    public function storeKikapuLoan(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        $companyId = $user->company_id;
        $items = json_decode($request->items, true);

        $validator = Validator::make($request->all(), [
            'jina_mkopaji' => 'required|string|max:255',
            'simu' => 'required|string|max:20',
            'tarehe_malipo' => 'required|date',
            'mteja_id' => 'nullable|exists:mtejas,id', 
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'notification' => 'Kosa katika taarifa!'], 422);
        }

        try {
            DB::beginTransaction();

            $mteja = Mteja::firstOrCreate([
                'jina' => $request->jina_mkopaji,
                'simu' => $request->simu,
                'company_id' => $companyId,
            ], [
                'barua_pepe' => $request->barua_pepe ?? null,
                'anapoishi' => $request->anapoishi ?? null,
            ]);

            $loanTotal = 0.0;
            $loanBranchId = null;
            foreach ($items as $item) {
                $bidhaa = Bidhaa::where('id', $item['bidhaa_id'])->where('company_id', $companyId)->first();
                if (!$bidhaa) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => "Bidhaa {$item['jina']} haipatikani", 'notification' => 'Bidhaa haipo!'], 404);
                }

                $quantity = $item['idadi'];
                $price = $item['bei'];
                $discount = $item['punguzo'] ?? 0;
                $discountType = $item['punguzo_aina'] ?? 'bidhaa';

                if ($quantity > $bidhaa->idadi) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => "Stock haitoshi kwa {$bidhaa->jina}, baki ni {$bidhaa->idadi}", 'notification' => 'Stock haitoshi!'], 422);
                }

                $baseTotal = $price * $quantity;
                $actualDiscount = ($discountType === 'bidhaa') ? $discount * $quantity : $discount;
                $profit = ($price - $bidhaa->bei_nunua) * $quantity;

                if ($discountType === 'jumla') {
                    if ($discount > $baseTotal) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi jumla ya " . number_format($baseTotal, 2) . " Tsh", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                    if ($discount > $profit) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo la jumla haliruhusiwi kuzidi faida ya " . number_format($profit, 2) . " Tsh", 'notification' => 'Punguzo limezidi faida!'], 422);
                    }
                } else {
                    $maxDiscountPerItem = $price - $bidhaa->bei_nunua;
                    if ($discount > $maxDiscountPerItem) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Punguzo haliruhusiwi kuzidi faida ya " . number_format($maxDiscountPerItem, 2) . " Tsh kwa kila bidhaa", 'notification' => 'Punguzo limepita kiasi!'], 422);
                    }
                }

                $jumla = $baseTotal - $actualDiscount;
                $bidhaa->decrement('idadi', $quantity);

                $debt = Madeni::create([
                    'company_id'    => $companyId,
                    'bidhaa_id'     => $bidhaa->id,
                    'idadi'         => $quantity,
                    'bei'           => $price,
                    'punguzo'       => $discount,
                    'punguzo_aina'  => $discountType,
                    'jumla'         => $jumla,
                    'jina_mkopaji'  => $request->jina_mkopaji,
                    'simu'          => $request->simu,
                    'barua_pepe'    => $request->barua_pepe ?? null,
                    'anapoishi'     => $request->anapoishi ?? null,
                    'tarehe_malipo' => $request->tarehe_malipo,
                    'baki'          => $jumla,
                    'mteja_id'      => $request->mteja_id, 
                ]);
                
                // Add activity logging for each loan item
                ActivityHelper::log('debt_created', "Deni jipya: {$request->jina_mkopaji} - {$bidhaa->jina} - Tsh " . number_format($jumla, 0), $debt, $jumla);

                $loanTotal += (float) $jumla;
                if ($loanBranchId === null && isset($bidhaa->branch_id)) {
                    $loanBranchId = $bidhaa->branch_id;
                }
            }

            DB::commit();

            $this->notifyDebtCreated($companyId, $loanBranchId, (string) $request->jina_mkopaji, $loanTotal, is_array($items) ? count($items) : 1);
            return response()->json(['success' => true, 'message' => 'Bidhaa zimekopeshwa kwa mafanikio!', 'notification' => 'Mikopo imefanikiwa!']);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Kuna tatizo kwenye kukopesha bidhaa: ' . $e->getMessage(), 'notification' => 'Kuna tatizo!'], 500);
        }
    }

    // ------------------- DELETE SALE -------------------
    public function destroy($id)
    {
        $user = $this->getAuthUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access', 'notification' => 'Unauthorized!'], 401);
        }
        
        $isMfanyakazi = Auth::guard('mfanyakazi')->check();
        $hasFullAccess = true;
        
        if ($isMfanyakazi) {
            $mfanyakaziUser = Auth::guard('mfanyakazi')->user();
            $hasFullAccess = ($mfanyakaziUser->uwezo ?? 'mdogo') === 'mkubwa';
            
            if (!$hasFullAccess) {
                return response()->json([
                    'success' => false, 
                    'message' => 'Huna ruhusa ya kufuta mauzo! Wasiliana na msimamizi wako.', 
                    'notification' => 'Huna ruhusa!'
                ], 403);
            }
        }
        
        $companyId = $user->company_id;
        $mauzo = Mauzo::where('id', $id)->where('company_id', $companyId)->first();
        if (!$mauzo) {
            return response()->json(['success' => false, 'message' => 'Rekodi ya mauzo haipatikani', 'notification' => 'Rekodi haipo!'], 404);
        }

        try {
            DB::beginTransaction();
            $bidhaa = $mauzo->bidhaa;
            if ($bidhaa) $bidhaa->increment('idadi', $mauzo->idadi);
            $mauzo->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Rekodi ya mauzo imefutwa kikamilifu! Stock imerudishwa.', 'notification' => 'Rekodi imefutwa! Stock imerudishwa.', 'stock_restored' => $mauzo->idadi, 'product_name' => $bidhaa->jina ?? 'Unknown']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Kuna tatizo katika kufuta mauzo: ' . $e->getMessage(), 'notification' => 'Kuna tatizo!'], 500);
        }
    }

    // ------------------- RECEIPT PRINTING / DATA -------------------
    public function getReceiptForPrint($receiptNo)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized access'], 401);
        $companyId = $user->company_id;
        $sales = Mauzo::with('bidhaa')->where('company_id', $companyId)->where('receipt_no', $receiptNo)->get();
        if ($sales->isEmpty()) return response()->json(['success' => false, 'message' => 'Hakuna taarifa za risiti hii'], 404);
        Mauzo::where('receipt_no', $receiptNo)->where('company_id', $companyId)->increment('reprint_count');
        $items = $sales->map(fn($sale) => [
            'bidhaa' => $sale->bidhaa->jina ?? 'Unknown',
            'idadi' => $sale->idadi,
            'bei' => $sale->bei,
            'punguzo' => $sale->punguzo,
            'punguzo_aina' => $sale->punguzo_aina,
            'jumla' => $sale->jumla
        ]);
        $total = $sales->sum('jumla');
        $totalPunguzo = $sales->sum('punguzo');
        $subtotal = $total + $totalPunguzo;
        return response()->json(['success' => true, 'receipt_no' => $receiptNo, 'items' => $items, 'subtotal' => $subtotal, 'punguzo' => $totalPunguzo, 'total' => $total, 'date' => $sales->first()->created_at->format('d/m/Y H:i'), 'reprint_count' => $sales->first()->reprint_count + 1]);
    }

    public function printThermalReceipt($receiptNo)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized access'], 401);
        $companyId = $user->company_id;
        $company = \App\Models\Company::find($companyId);
        if (!$company) {
            $company = (object) ['company_name' => $user->company_name ?? 'BIASHARA YANGU', 'location' => $user->location ?? '', 'region' => $user->region ?? '', 'phone' => $user->phone ?? '', 'email' => $user->email ?? '', 'owner_name' => $user->name ?? ''];
        }
        $sales = Mauzo::with('bidhaa')->where('company_id', $companyId)->where('receipt_no', $receiptNo)->get();
        if ($sales->isEmpty()) return response()->json(['success' => false, 'message' => 'Hakuna taarifa za risiti hii'], 404);
        $date = $sales->first()->created_at->format('d/m/Y H:i');
        $total = $sales->sum('jumla');
        $totalPunguzo = $sales->sum('punguzo');
        $subtotal = $total + $totalPunguzo;
        return view('mauzo.thermal-receipt', compact('receiptNo', 'sales', 'date', 'subtotal', 'totalPunguzo', 'total', 'company'));
    }

    public function getReceiptData($receiptNo)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $receiptNo = urldecode(trim($receiptNo));
        $sales = Mauzo::with('bidhaa')->where('company_id', $companyId)->where('receipt_no', $receiptNo)->get();
        if ($sales->isEmpty()) {
            if (strpos($receiptNo, 'MS-') === 0) {
                $receiptNo = substr($receiptNo, 3);
                $sales = Mauzo::with('bidhaa')->where('company_id', $companyId)->where('receipt_no', 'like', '%' . $receiptNo . '%')->get();
            }
            if ($sales->isEmpty()) return response()->json(['success' => false, 'message' => 'Receipt not found'], 404);
        }
        $items = $sales->map(fn($sale) => [
            'bidhaa' => $sale->bidhaa->jina ?? 'Unknown',
            'idadi' => $sale->idadi,
            'bei' => $sale->bei,
            'punguzo' => $sale->punguzo,
            'punguzo_aina' => $sale->punguzo_aina,
            'jumla' => $sale->jumla,
        ]);
        $total = $sales->sum('jumla');
        $totalPunguzo = $sales->sum('punguzo');
        $subtotal = $total + $totalPunguzo;
        $first = $sales->first();

        // Company details for the receipt image header.
        $company = \App\Models\Company::find($companyId);
        $companyName = $company->company_name ?? ($user->company_name ?? 'BIASHARA YANGU');
        $ownerName = $company->owner_name ?? ($user->name ?? '');

        return response()->json([
            'success' => true,
            'receipt_no' => $first->receipt_no,
            'items' => $items,
            'subtotal' => $subtotal,
            'total' => $total,
            'punguzo' => $totalPunguzo,
            'date' => $first->created_at->format('d/m/Y H:i'),
            'item_count' => $sales->count(),
            'lipa_kwa' => $first->lipa_kwa,
            'lipa_kwa_type' => $first->lipa_kwa_type,
            'lipa_kwa_name' => $first->lipa_kwa ? $first->lipa_kwa_name : null,
            'reprint_count' => (int) $first->reprint_count,
            'company' => [
                'company_name' => $companyName,
                'owner_name' => $ownerName,
                'location' => $company->location ?? '',
                'region' => $company->region ?? '',
                'phone' => $company->phone ?? '',
                'email' => $company->email ?? '',
            ],
        ]);
    }

    public function searchReceipts(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized access'], 401);
        $companyId = $user->company_id;
        $searchTerm = $request->input('search', '');
        $receipts = Mauzo::where('company_id', $companyId)->whereNotNull('receipt_no')->where('receipt_no', 'like', "%{$searchTerm}%")
            ->select('receipt_no', DB::raw('count(*) as item_count'), DB::raw('sum(jumla) as total'), DB::raw('max(created_at) as last_date'))
            ->groupBy('receipt_no')->orderBy('last_date', 'desc')->limit(20)->get();
        return response()->json(['success' => true, 'receipts' => $receipts]);
    }

    // ------------------- PRODUCT BY BARCODE -------------------
    public function getProductByBarcode($barcode)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        $barcode = trim((string) $barcode);
        if ($barcode === '') return response()->json(['success' => false, 'message' => 'Bidhaa haipatikani kwa barcode hii'], 404);
        $product = Bidhaa::active()->where('barcode', $barcode)->where('company_id', $companyId)->first();
        if (!$product) return response()->json(['success' => false, 'message' => 'Bidhaa haipatikani kwa barcode hii'], 404);
        return response()->json(['success' => true, 'product' => ['id' => $product->id, 'jina' => $product->jina, 'bei_kuuza' => $product->bei_kuuza, 'bei_nunua' => $product->bei_nunua, 'idadi' => $product->idadi, 'aina' => $product->aina, 'kipimo' => $product->kipimo, 'barcode' => $product->barcode]]);
    }

    // ------------------- FILTERED SALES (AJAX) -------------------
    public function getFilteredSales(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $companyId = $user->company_id;
        
        $isMfanyakazi = Auth::guard('mfanyakazi')->check();
        $hasFullAccess = true;
        
        if ($isMfanyakazi) {
            $mfanyakaziUser = Auth::guard('mfanyakazi')->user();
            $hasFullAccess = ($mfanyakaziUser->uwezo ?? 'mdogo') === 'mkubwa';
        }
        
        // Performance: explicit filters query history on demand (Reports owns reporting);
        // with no filters this returns today's slice only so the post-sale table refresh
        // (which POSTs an empty body) never hydrates the full sales history into PHP.
        // Calculations and rendered HTML below are unchanged — only the retrieved slice is scoped.
        $query = Mauzo::with('bidhaa:id,jina,aina,kipimo,bei_nunua')
            ->where('company_id', $companyId)
            ->select('id','company_id','receipt_no','bidhaa_id','idadi','bei','punguzo','punguzo_aina','jumla','lipa_kwa','lipa_kwa_type','created_at');

        $hasSearch = $request->filled('search');
        $hasStart = $request->filled('start_date');
        $hasEnd = $request->filled('end_date');
        if (!$hasSearch && !$hasStart && !$hasEnd) {
            $query->whereDate('created_at', Carbon::today());
        } else {
            if ($hasSearch) {
                $search = $request->search;
                // Grouped so company_id scope is never bypassed by orWhere (data isolation).
                $query->where(function ($q) use ($search) {
                    $q->whereHas('bidhaa', fn($b) => $b->where('jina', 'like', "%{$search}%"))
                      ->orWhere('receipt_no', 'like', "%{$search}%")
                      ->orWhere('lipa_kwa', 'like', "%{$search}%");
                });
            }
            if ($hasStart) $query->whereDate('created_at', '>=', $request->start_date);
            if ($hasEnd) $query->whereDate('created_at', '<=', $request->end_date);
        }

        $sales = $query->orderBy('created_at', 'desc')->limit(500)->get();
        $html = '';
        $today = Carbon::today()->format('Y-m-d');
        
        foreach ($sales as $item) {
            $itemDate = $item->created_at->format('Y-m-d');
            $buyingPrice = $item->bidhaa->bei_nunua ?? 0;
            $actualDiscount = $this->actualDiscount($item);
            $faida = (($item->bei - $buyingPrice) * $item->idadi) - $actualDiscount;
            $total = $item->jumla;
            
            $paymentMethod = match($item->lipa_kwa) {
                'cash' => '<span class="bg-green-100 text-green-800 px-2 py-1 rounded text-xs">Cash</span>',
                'lipa_namba' => '<span class="bg-blue-100 text-blue-800 px-2 py-1 rounded text-xs">Lipa Namba</span>',
                'bank' => '<span class="bg-purple-100 text-purple-800 px-2 py-1 rounded text-xs">Bank</span>',
                default => '<span class="bg-gray-100 text-gray-800 px-2 py-1 rounded text-xs">Cash</span>',
            };
            
            $productColumn = '<div class="flex flex-col">
                <span class="font-medium">' . e($item->bidhaa->jina) . '</span>';
            if ($item->bidhaa->aina || $item->bidhaa->kipimo) {
                $productColumn .= '<div class="flex flex-wrap gap-1 mt-1">';
                if ($item->bidhaa->aina) {
                    $productColumn .= '<span class="inline-flex items-center px-2 py-0.5 rounded text-xs bg-blue-100 text-blue-700">
                        <i class="fas fa-tag mr-1"></i>' . e($item->bidhaa->aina) . '</span>';
                }
                if ($item->bidhaa->kipimo) {
                    $productColumn .= '<span class="inline-flex items-center px-2 py-0.5 rounded text-xs bg-green-100 text-green-700">
                        <i class="fas fa-ruler mr-1"></i>' . e($item->bidhaa->kipimo) . '</span>';
                }
                $productColumn .= '</div>';
            }
            $productColumn .= '</div>';
            
            $actionsColumn = '<div class="flex gap-1 justify-center">';
            if ($item->receipt_no) {
                $actionsColumn .= '<button type="button" class="print-single-receipt bg-blue-200 hover:bg-blue-400 text-gray-700 px-2 py-1 rounded-lg text-xs" data-receipt-no="' . $item->receipt_no . '">
                    <i class="fas fa-print mr-1"></i>
                </button>';
            }
            
            if ($hasFullAccess) {
                $actionsColumn .= '<button type="button" class="delete-sale-btn bg-red-200 hover:bg-red-400 text-gray-700 px-2 py-1 rounded-lg text-xs" 
                    data-id="' . $item->id . '" 
                    data-product-name="' . e($item->bidhaa->jina) . '" 
                    data-quantity="' . $item->idadi . '">
                    <i class="fas fa-trash mr-1"></i>
                </button>';
            } else {
                $actionsColumn .= '<button type="button" class="bg-gray-200 text-gray-500 px-2 py-1 rounded-lg text-xs cursor-not-allowed" disabled title="Huna ruhusa ya kufuta">
                    <i class="fas fa-lock mr-1"></i>
                </button>';
            }
            $actionsColumn .= '</div>';
            
            $html .= '<tr class="sales-row" data-product="'.strtolower($item->bidhaa->jina).'" data-date="'.$itemDate.'" data-id="'.$item->id.'">
                <td class="border px-3 py-2">'.($itemDate === $today ? '<span class="bg-green-100 text-green-800 px-2 py-1 rounded font-semibold text-xs whitespace-nowrap">Leo '.$item->created_at->format('H:i:s').'</span>' : '<span class="whitespace-nowrap">'.$item->created_at->format('d/m/Y H:i:s').'</span>').'</td>
                <td class="border px-3 py-2 font-mono">'.($item->receipt_no ? '<span class="bg-blue-100 text-blue-800 px-2 py-1 rounded text-xs copy-receipt cursor-pointer" data-receipt="'.$item->receipt_no.'">'.substr($item->receipt_no, -8).'</span>' : '<span class="text-gray-400 text-xs">-</span>').'</td>
                <td class="border px-3 py-2">'.$productColumn.'</td>
                <td class="border px-3 py-2 text-center">'.number_format($item->idadi, 2).'</td>
                <td class="border px-3 py-2 text-right">'.number_format($item->bei, 2).'</td>
                <td class="border px-3 py-2 text-right">'.number_format($actualDiscount, 2).'</td>
                <td class="border px-3 py-2 text-right">'.number_format($faida, 2).'</td>
                <td class="border px-3 py-2 text-center">'.$paymentMethod.'</td>
                <td class="border px-3 py-2 text-right">'.number_format($total, 2).'</td>
                <td class="border px-3 py-2 text-center">'.$actionsColumn.'</td>
            </td>';
        }
        
        if (!$html) {
            $colspan = 10;
            $html = '<tr><td colspan="'.$colspan.'" class="text-center py-4 text-gray-500">Hakuna mauzo yaliyopatikana kwenye filter hii.</td></tr>';
        }
        
        return response()->json(['success' => true, 'html' => $html]);
    }

    // ------------------- SEND RECEIPT SMS -------------------
    public function sendReceiptSmsSimple(Request $request)
    {
        try {
            $phone = $request->input('phone');
            $receiptNo = $request->input('receipt_no');
            if (empty($phone) || empty($receiptNo)) {
                return response()->json(['success' => false, 'message' => 'Namba ya simu na namba ya risiti inahitajika']);
            }
            $phone = preg_replace('/[^0-9]/', '', $phone);
            if (substr($phone, 0, 1) == '0') $phone = '255' . substr($phone, 1);
            if (strlen($phone) != 12) {
                return response()->json(['success' => false, 'message' => 'Namba ya simu si sahihi. Tumia 255XXXXXXXXX']);
            }
            $user = $this->getAuthUser();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized access'], 401);
            $companyId = $user->company_id;
            $company = \App\Models\Company::find($companyId);
            $sales = Mauzo::with('bidhaa')->where('company_id', $companyId)->where('receipt_no', $receiptNo)->get();
            if ($sales->isEmpty()) return response()->json(['success' => false, 'message' => 'Risiti haipatikani']);
            $subtotal = $sales->sum('jumla') + $sales->sum('punguzo');
            $totalPunguzo = $sales->sum(fn($sale) => $sale->punguzo_aina === 'bidhaa' ? $sale->punguzo * $sale->idadi : $sale->punguzo);
            $total = $sales->sum('jumla');
            $paymentMethod = $sales->first()->lipa_kwa ?? 'cash';
            $message = "";
            if ($company && $company->company_name) $message .= strtoupper($company->company_name) . "\n";
            $message .= "RISITI: " . $receiptNo . "\n";
            $message .= "Tarehe: " . now()->format('d/m/Y H:i') . "\n";
            $message .= str_repeat("-", 25) . "\n";
            foreach ($sales as $sale) {
                $message .= $sale->bidhaa->jina . "\n";
                $message .= "  " . number_format($sale->idadi, 2) . " x " . number_format($sale->bei, 0) . " = " . number_format($sale->jumla, 0) . "\n";
                if ($sale->punguzo > 0) {
                    $discountAmount = $sale->punguzo_aina === 'bidhaa' ? $sale->punguzo * $sale->idadi : $sale->punguzo;
                    $message .= "  Punguzo: -" . number_format($discountAmount, 0) . "\n";
                }
            }
            $message .= str_repeat("-", 25) . "\n";
            if ($totalPunguzo > 0) {
                $message .= "Jumla Ndogo: " . number_format($subtotal, 0) . "\n";
                $message .= "Punguzo: -" . number_format($totalPunguzo, 0) . "\n";
                $message .= str_repeat("-", 25) . "\n";
            }
            $message .= "JUMLA: " . number_format($total, 0) . "/=\n";
            $paymentText = match($paymentMethod) { 
                'cash' => 'CASH', 
                'lipa_namba' => 'LIPA NAMBA', 
                'bank' => 'BENKI', 
                default => strtoupper($paymentMethod) 
            };
            $message .= "Malipo: " . $paymentText . "\n";
            $message .= str_repeat("-", 25) . "\n";
            $message .= "ASANTE KWA KUNUNUA!\n";
            $result = $this->smsService->sendSms($phone, $message, 'RECEIPT_' . $receiptNo);
            return response()->json($result);
        } catch (\Exception $e) {
            \Log::error('Send receipt SMS error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Hitilafu: ' . $e->getMessage()]);
        }
    }

    /**
     * Get the effective sale date (for backdating support)
     */
    private function getSaleDate(Request $request)
    {
        $user = $this->getAuthUser();
        if (!$user) return now();
        
        $hasBackdatePermission = false;
        
        if (Auth::guard('web')->check()) {
            $hasBackdatePermission = true;
        }
        
        if (Auth::guard('mfanyakazi')->check()) {
            $mfanyakazi = Auth::guard('mfanyakazi')->user();
            $hasBackdatePermission = ($mfanyakazi->uwezo ?? 'mdogo') === 'mkubwa';
        }
        
        if (!$hasBackdatePermission) {
            return now();
        }
        
        $isBackdate = $request->input('is_backdate') == '1' || 
                      $request->input('is_backdate') === true ||
                      $request->input('is_backdate') === 'true';
        
        if (!$isBackdate) {
            return now();
        }
        
        $backdate = $request->input('backdate');
        
        if (!$backdate && $request->isJson()) {
            $backdate = $request->json('backdate');
        }
        
        if ($backdate && strtotime($backdate)) {
            $backdateTimestamp = strtotime($backdate);
            if ($backdateTimestamp <= time()) {
                $carbonDate = \Carbon\Carbon::parse($backdate);
                \Log::info("Backdating sale to: " . $carbonDate->format('Y-m-d H:i:s'));
                return $carbonDate;
            }
        }
        
        return now();
    }
}