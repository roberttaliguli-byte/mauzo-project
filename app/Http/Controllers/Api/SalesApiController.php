<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ActivityHelper;
use App\Http\Controllers\Controller;
use App\Models\Bidhaa;
use App\Models\Madeni;
use App\Models\Mauzo;
use App\Models\Mteja;
use App\Models\Wafanyakazi;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Read-only sales (Mauzo) endpoints for the mobile app.
 *
 * All queries are scoped to the authenticated token owner's company_id.
 * With no filters the endpoint returns today's sales, matching the web app's
 * default view. Explicit dates/search/range reveal historical records.
 */
class SalesApiController extends Controller
{
    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $data = $request->validate([
            'search'     => 'nullable|string|max:100',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date'   => 'nullable|date_format:Y-m-d',
            'payment'    => 'nullable|in:cash,lipa_namba,bank',
            'range'      => 'nullable|in:today,week,month,all',
            'per_page'   => 'nullable|integer|min:1|max:100',
            'page'       => 'nullable|integer|min:1',
        ]);

        $startDate = $data['start_date'] ?? null;
        $endDate   = $data['end_date'] ?? null;

        if ($startDate && $endDate && $endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => ['Tarehe ya mwisho haiwezi kuwa kabla ya tarehe ya kuanza.'],
            ]);
        }

        $perPage = (int) ($data['per_page'] ?? 20);
        $search  = trim((string) ($data['search'] ?? ''));
        $payment = $data['payment'] ?? null;
        $range   = $data['range'] ?? null;

        $query = Mauzo::query()->where('company_id', $companyId);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('bidhaa', fn ($b) => $b->where('jina', 'like', "%{$search}%"))
                    ->orWhere('receipt_no', 'like', "%{$search}%")
                    ->orWhere('lipa_kwa', 'like', "%{$search}%");
            });
        }

        if ($payment) {
            $query->where('lipa_kwa', $payment);
        }

        $this->applyDateScope($query, $range, $startDate, $endDate, $search !== '');

        $filtered = (clone $query)->selectRaw(
            'COUNT(*) as count, COALESCE(SUM(jumla), 0) as total'
        )->first();

        $paginator = $query
            ->with('bidhaa:id,jina,aina,kipimo,bei_nunua')
            ->select([
                'id',
                'company_id',
                'receipt_no',
                'bidhaa_id',
                'idadi',
                'bei',
                'punguzo',
                'punguzo_aina',
                'jumla',
                'lipa_kwa',
                'lipa_kwa_type',
                'created_at',
                'sale_date',
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $canSeeProfit = $this->canSeeProfit($request);

        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        $todayAgg = Mauzo::where('company_id', $companyId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(jumla), 0) as total')
            ->first();

        $todayProfit = null;
        $marejeshoProfit = null;
        if ($canSeeProfit) {
            $profitRow = Mauzo::where('mauzos.company_id', $companyId)
                ->whereBetween('mauzos.created_at', [$todayStart, $todayEnd])
                ->join('bidhaas', 'bidhaas.id', '=', 'mauzos.bidhaa_id')
                ->selectRaw("COALESCE(SUM((mauzos.bei - bidhaas.bei_nunua) * mauzos.idadi - CASE WHEN mauzos.punguzo_aina = 'bidhaa' THEN mauzos.punguzo * mauzos.idadi ELSE mauzos.punguzo END), 0) as profit")
                ->first();
            // Faida includes marejesho (debt repayments), exactly like the
            // web Business Reports: a repayment becomes profit (FIFO) only
            // after the debt's product cost has been recovered.
            $marejeshoProfit = round(
                $this->fifoMarejeshoProfit($companyId, $todayStart, $todayEnd),
                2
            );
            $todayProfit = round(
                (float) ($profitRow->profit ?? 0) + $marejeshoProfit,
                2
            );
        }

        return response()->json([
            'success' => true,
            'data'    => collect($paginator->items())
                ->map(fn (Mauzo $sale) => $this->salePayload($sale, $canSeeProfit))
                ->values(),
            'summary' => [
                'today_total'      => round((float) ($todayAgg->total ?? 0), 2),
                'today_profit'     => $todayProfit,
                'today_marejesho_profit' => $marejeshoProfit,
                'today_count'      => (int) ($todayAgg->count ?? 0),
                'filtered_total'   => round((float) ($filtered->total ?? 0), 2),
                'filtered_count'   => (int) ($filtered->count ?? 0),
                'payment_breakdown' => $this->paymentBreakdown($companyId, $todayStart, $todayEnd),
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'from'         => $paginator->firstItem(),
                'to'           => $paginator->lastItem(),
            ],
            'filters' => [
                'search'     => $search,
                'start_date' => $startDate,
                'end_date'   => $endDate,
                'payment'    => $payment,
                'range'      => $range,
            ],
        ]);
    }

    /**
     * Faida ya marejesho (FIFO), mirrored from ReportsApiController so the
     * dashboard faida matches the web Business Reports: each repayment
     * counts as profit only after that debt's product cost
     * (bei_nunua × idadi) has been recovered from earlier repayments.
     */
    private function fifoMarejeshoProfit(int $companyId, Carbon $from, Carbon $to): float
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

    /** Raw DB::table queries bypass the branch global scope; apply it manually. */
    private function branchFilter($query, string $column)
    {
        return app(\App\Services\BranchContext::class)->applyToQuery($query, $column);
    }

    private function companyId(Request $request): ?int
    {
        $id = $request->user()?->company_id;
        return $id ? (int) $id : null;
    }

    private function noCompanyResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'Akaunti yako haijaunganishwa na kampuni.',
        ], 403);
    }

    private function canSeeProfit(Request $request): bool
    {
        $user = $request->user();

        if ($user instanceof Wafanyakazi) {
            return strtolower(trim((string) $user->uwezo)) === 'mkubwa';
        }

        return true;
    }

    private function applyDateScope(
        $query,
        ?string $range,
        ?string $startDate,
        ?string $endDate,
        bool $hasSearch
    ): void {
        if ($startDate || $endDate) {
            if ($startDate) {
                $query->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $query->whereDate('created_at', '<=', $endDate);
            }
            return;
        }

        if ($range === 'all') {
            return;
        }

        // A free-text search without an explicit range should look through
        // history instead of only today's rows.
        if ($hasSearch && $range === null) {
            return;
        }

        switch ($range ?? 'today') {
            case 'week':
                $query->whereBetween('created_at', [
                    Carbon::now()->startOfWeek(),
                    Carbon::now()->endOfWeek(),
                ]);
                break;
            case 'month':
                $query->whereBetween('created_at', [
                    Carbon::now()->startOfMonth(),
                    Carbon::now()->endOfMonth(),
                ]);
                break;
            case 'today':
            default:
                $query->whereBetween('created_at', [
                    Carbon::today()->startOfDay(),
                    Carbon::today()->endOfDay(),
                ]);
                break;
        }
    }

    private function salePayload(Mauzo $sale, bool $canSeeProfit): array
    {
        $product = $sale->bidhaa;
        $quantity = (float) $sale->idadi;

        $discount = $sale->punguzo_aina === 'bidhaa'
            ? (float) $sale->punguzo * $quantity
            : (float) $sale->punguzo;

        $profit = null;
        if ($canSeeProfit && $product) {
            $profit = round(
                (((float) $sale->bei - (float) $product->bei_nunua) * $quantity) - $discount,
                2
            );
        }

        $created = $sale->created_at;

        return [
            'id'              => (int) $sale->id,
            'receipt_no'      => $sale->receipt_no,
            'bidhaa_id'       => (int) $sale->bidhaa_id,
            'jina'            => $product?->jina ?? 'Bidhaa imeondolewa',
            'aina'            => $product?->aina,
            'kipimo'          => $product?->kipimo,
            'idadi'           => $quantity,
            'bei'             => (float) $sale->bei,
            'punguzo'         => round($discount, 2),
            'punguzo_aina'    => $sale->punguzo_aina,
            'jumla'           => (float) $sale->jumla,
            'lipa_kwa'        => $sale->lipa_kwa ?: 'cash',
            'lipa_kwa_type'   => $sale->lipa_kwa_type,
            'lipa_kwa_name'   => $sale->lipa_kwa_name,
            'faida'           => $profit,
            'created_at'      => $created?->toIso8601String(),
            'sale_date'       => $sale->sale_date
                ? Carbon::parse($sale->sale_date)->toIso8601String()
                : $created?->toIso8601String(),
        ];
    }

    private function paymentBreakdown(int $companyId, Carbon $start, Carbon $end): array
    {
        $labels = [
            'cash'       => 'Cash',
            'lipa_namba' => 'Lipa Namba',
            'bank'       => 'Benki',
        ];

        $rows = Mauzo::where('company_id', $companyId)
            ->whereBetween('created_at', [$start, $end])
            ->select(
                'lipa_kwa',
                DB::raw('COUNT(*) as count'),
                DB::raw('COALESCE(SUM(jumla), 0) as total')
            )
            ->groupBy('lipa_kwa')
            ->get()
            ->keyBy(fn ($row) => $row->lipa_kwa ?: 'cash');

        return collect($labels)
            ->map(function (string $label, string $method) use ($rows) {
                $row = $rows->get($method);
                return [
                    'method' => $method,
                    'label'  => $label,
                    'count'  => (int) ($row->count ?? 0),
                    'total'  => round((float) ($row->total ?? 0), 2),
                ];
            })
            ->values()
            ->all();
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/mauzo
     | Record a sale (or a credit sale when `kopesha` = 1).
     | Mirrors the web MauzoController rules without touching
     | any of the web routes or blade logic.
     ───────────────────────────────────────────────────── */
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        if ($request->boolean('kopesha')) {
            return $this->storeLoan($request);
        }

        $data = $request->validate([
            'bidhaa_id'     => 'required|integer|exists:bidhaas,id',
            'idadi'         => 'required|numeric|min:0.01',
            'bei'           => 'required|numeric|min:0',
            'punguzo'       => 'nullable|numeric|min:0',
            'punguzo_aina'  => 'nullable|in:bidhaa,jumla',
            'jumla'         => 'nullable|numeric',
            'lipa_kwa'      => 'nullable|in:cash,lipa_namba,bank',
            'lipa_kwa_type' => 'nullable|string|max:30',
            'mteja_id'      => 'nullable|integer|exists:mtejas,id',
            'bei_type'      => 'nullable|in:rejareja,jumla',
            'is_backdate'   => 'nullable|boolean',
            'backdate'      => 'nullable|date',
        ]);

        $bidhaa = Bidhaa::where('company_id', $companyId)
            ->find($data['bidhaa_id']);

        if (!$bidhaa) {
            return $this->jsonError('Bidhaa haipatikani.', 404);
        }

        if (!empty($data['mteja_id'])) {
            $ownsCustomer = Mteja::where('company_id', $companyId)
                ->whereKey($data['mteja_id'])
                ->exists();
            if (!$ownsCustomer) {
                return $this->jsonError('Mteja haipatikani kwenye kampuni hii.', 404);
            }
        }

        try {
            $pricing = $this->pricedSale($bidhaa, $data);
            [$method, $type] = $this->paymentType($data);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        $saleDate = $this->saleDate($request);
        $actor = $this->actorColumns($request);

        try {
        return DB::transaction(function () use (
            $request,
            $companyId,
            $bidhaa,
            $data,
            $pricing,
            $method,
            $type,
            $saleDate,
            $actor
        ) {
            $bidhaa->decrement('idadi', $pricing['quantity']);

            $mauzo = new Mauzo();
            $mauzo->company_id     = $companyId;
            $mauzo->branch_id      = $bidhaa->branch_id;
            $mauzo->receipt_no     = $this->nextReceiptNo($companyId, $bidhaa->branch_id);
            $mauzo->bidhaa_id      = $bidhaa->id;
            $mauzo->idadi          = $pricing['quantity'];
            $mauzo->bei            = $pricing['price'];
            $mauzo->bei_type_used  = $pricing['price_type'];
            $mauzo->punguzo        = $pricing['discount'];
            $mauzo->punguzo_aina   = $pricing['discount_type'];
            $mauzo->jumla          = $pricing['total'];
            $mauzo->lipa_kwa       = $method;
            $mauzo->lipa_kwa_type  = $type;
            $mauzo->mteja_id       = $data['mteja_id'] ?? null;
            $mauzo->sale_date      = $saleDate;
            $mauzo->created_at     = $saleDate;
            $mauzo->updated_at     = $saleDate;
            $mauzo->user_id        = $actor['user_id'];
            $mauzo->mfanyakazi_id  = $actor['mfanyakazi_id'];
            $mauzo->save();

            try {
                ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);
            } catch (\Throwable $e) {
                \Log::warning('Sale activity log failed: ' . $e->getMessage());
            }

            $mauzo->load('bidhaa:id,jina,aina,kipimo,bei_nunua');

            if ($request->user() instanceof Wafanyakazi && !$saleDate->isToday()) {
                $this->notifyBackdatedSale(
                    $request,
                    $bidhaa->branch_id,
                    $bidhaa->jina,
                    $pricing['quantity'],
                    $pricing['total'],
                    $saleDate
                );
            }

            return response()->json([
                'success'    => true,
                'message'    => 'Mauzo yamerekodiwa kikamilifu!',
                'notification' => 'Mauzo yamefanikiwa!',
                'receipt_no' => $mauzo->receipt_no,
                'data'       => $this->salePayload(
                    $mauzo,
                    $this->canSeeProfit($request)
                ),
            ]);
        });
        } catch (\Throwable $e) {
            Log::error('Cash sale failed', [
                'company_id' => $companyId,
                'bidhaa_id' => $bidhaa->id,
                'trace' => $e->getTraceAsString(),
                'error' => $e->getMessage(),
            ]);
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kuhifadhi mauzo: ' . $reason, 500);
        }
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/mauzo/kopesha
     | Credit sale — creates a debt (Madeni) exactly like web.
     ───────────────────────────────────────────────────── */
    public function storeLoan(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $request->merge([
            'jina_mkopaji' => trim((string) $request->input('jina_mkopaji', '')),
            'simu'         => trim((string) $request->input('simu', '')),
        ]);

        $data = $request->validate([
            'bidhaa_id'     => 'required|integer|exists:bidhaas,id',
            'idadi'         => 'required|numeric|min:0.01',
            'bei'           => 'required|numeric|min:0',
            'punguzo'       => 'nullable|numeric|min:0',
            'punguzo_aina'  => 'nullable|in:bidhaa,jumla',
            'jumla'         => 'nullable|numeric',
            'jina_mkopaji'  => 'required|string|max:255',
            'simu'          => 'required|string|max:50',
            'tarehe_malipo' => 'nullable|date',
            'mteja_id'      => 'nullable|integer|exists:mtejas,id',
            'bei_type'      => 'nullable|in:rejareja,jumla',
            'is_backdate'   => 'nullable|boolean',
            'backdate'      => 'nullable|date',
        ]);

        $bidhaa = Bidhaa::where('company_id', $companyId)
            ->find($data['bidhaa_id']);

        if (!$bidhaa) {
            return $this->jsonError('Bidhaa haipatikani.', 404);
        }

        // A supplied customer must belong to this branch (branch scope hides others).
        if (!empty($data['mteja_id']) && !Mteja::where('company_id', $companyId)->find($data['mteja_id'])) {
            return $this->jsonError('Mteja haipatikani katika tawi hili.', 404);
        }

        try {
            $pricing = $this->pricedSale($bidhaa, $data);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        $saleDate = $this->saleDate($request);
        $dueDate  = $request->filled('tarehe_malipo')
            ? $request->input('tarehe_malipo')
            : now()->addDays(7)->toDateString();
        $actor = $this->actorColumns($request);

        try {
            return DB::transaction(function () use (
                $request,
                $companyId,
                $bidhaa,
                $data,
                $pricing,
                $saleDate,
                $dueDate,
                $actor
            ) {
            $bidhaa->decrement('idadi', $pricing['quantity']);

            $mtejaId = $data['mteja_id'] ?? null;
            if (!$mtejaId) {
                // Match the web `firstOrCreate` lookup so the same customer
                // record is reused between the website and the mobile app.
                // branch_id is only included when the column exists: the
                // BelongsToBranch creating hook stamps it otherwise, and an
                // explicit unknown column would 500 the whole sale.
                $lookup = [
                    'company_id' => $companyId,
                    'jina'       => $data['jina_mkopaji'],
                    'simu'       => $data['simu'],
                ];
                if (Schema::hasColumn('mtejas', 'branch_id')) {
                    $lookup['branch_id'] = $bidhaa->branch_id;
                }
                $mteja = Mteja::firstOrCreate($lookup);
                $mtejaId = $mteja->id;
            }

            $deniData = [
                'company_id'    => $companyId,
                'bidhaa_id'     => $bidhaa->id,
                'mteja_id'      => $mtejaId,
                'idadi'         => $pricing['quantity'],
                'bei'           => $pricing['price'],
                'jumla'         => $pricing['total'],
                'punguzo'       => $pricing['discount'],
                'punguzo_aina'  => $pricing['discount_type'],
                'baki'          => $pricing['total'],
                'jina_mkopaji'  => $data['jina_mkopaji'],
                'simu'          => $data['simu'],
                'tarehe_malipo' => $dueDate,
                'user_id'       => $actor['user_id'],
                'mfanyakazi_id' => $actor['mfanyakazi_id'],
            ];
            if (Schema::hasColumn('madenis', 'branch_id')) {
                $deniData['branch_id'] = $bidhaa->branch_id;
            }
            // Production madenis may lack user_id/mfanyakazi_id (the web
            // POS kopesha path never writes them). Only write columns
            // that actually exist so the sale cannot 500 on schema drift.
            $deniData = array_intersect_key(
                $deniData,
                array_flip(Schema::getColumnListing('madenis'))
            );
            $deni = Madeni::create($deniData);

            if (!$saleDate->isSameSecond(now())) {
                $deni->created_at = $saleDate;
                $deni->updated_at = $saleDate;
                $deni->save();
            }

            $this->notifyDebtCreated(
                $request,
                $bidhaa->branch_id,
                $data['jina_mkopaji'],
                $pricing['total'],
                1
            );

            return response()->json([
                'success'    => true,
                'message'    => 'Deni limerekodiwa kikamilifu!',
                'notification' => 'Deni limefanikiwa!',
                'data'       => $deni,
            ]);
            });
        } catch (\Throwable $e) {
            Log::error('Kopesha sale failed', [
                'company_id' => $companyId,
                'bidhaa_id' => $bidhaa->id,
                'trace' => $e->getTraceAsString(),
                'error' => $e->getMessage(),
            ]);
            // Surface the short reason so the shop owner can report/fix it
            // (full trace stays in the log — never sent to the client).
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kuhifadhi deni: ' . $reason, 500);
        }
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/mauzo/kikapu
     | Multi-product (kikapu) paid sale — every item becomes a Mauzo
     | row sharing ONE receipt_no, so the whole basket prints as a
     | single receipt. Mirrors the web `MauzoController::storeKikapu`
     | rules (per-item discount caps, shared payment method) but
     | re-prices every line through pricedSale() like POST /api/mauzo,
     | and is fully atomic: any failing item rolls back the basket.
     ───────────────────────────────────────────────────── */
    public function storeKikapu(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $data = $request->validate([
            'items'                => 'required|array|min:1|max:100',
            'items.*.bidhaa_id'    => 'required|integer|exists:bidhaas,id',
            'items.*.idadi'        => 'required|numeric|min:0.01',
            'items.*.bei'          => 'required|numeric|min:0',
            'items.*.bei_type'     => 'nullable|in:rejareja,jumla',
            'items.*.punguzo'      => 'nullable|numeric|min:0',
            'items.*.punguzo_aina' => 'nullable|in:bidhaa,jumla',
            'items.*.jumla'        => 'nullable|numeric',
            'lipa_kwa'             => 'nullable|in:cash,lipa_namba,bank',
            'lipa_kwa_type'        => 'nullable|string|max:30',
            'mteja_id'             => 'nullable|integer|exists:mtejas,id',
            'is_backdate'          => 'nullable|boolean',
            'backdate'             => 'nullable|date',
        ]);

        if (!empty($data['mteja_id']) &&
            !Mteja::where('company_id', $companyId)->whereKey($data['mteja_id'])->exists()) {
            return $this->jsonError('Mteja haipatikani kwenye kampuni hii.', 404);
        }

        try {
            [$method, $type] = $this->paymentType($data);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        // Phase 1: resolve + price every line before any write, so a bad
        // line rejects the whole basket with nothing recorded.
        $prepared = [];
        foreach ($data['items'] as $index => $line) {
            $bidhaa = Bidhaa::where('company_id', $companyId)->find($line['bidhaa_id']);
            if (!$bidhaa) {
                return $this->jsonError('Bidhaa haipatikani.', 404);
            }
            try {
                $prepared[] = [
                    'line'    => $line,
                    'pricing' => $this->pricedSale($bidhaa, $line),
                ];
            } catch (ValidationException $e) {
                return $this->cartValidationError($e, $index);
            }
        }

        $saleDate = $this->saleDate($request);
        $actor    = $this->actorColumns($request);
        $receiptNo = null;

        try {
            return DB::transaction(function () use (
                $request, $companyId, $prepared, $data, $method, $type,
                $saleDate, $actor, &$receiptNo
            ) {
                $sales         = [];
                $subtotal      = 0.0;
                $discountTotal = 0.0;
                $total         = 0.0;

                foreach ($prepared as $index => $entry) {
                    // Re-fetch under lock so duplicate lines for the same
                    // product are charged against the remaining stock.
                    $bidhaa = Bidhaa::where('company_id', $companyId)
                        ->lockForUpdate()
                        ->find($entry['line']['bidhaa_id']);
                    if (!$bidhaa) {
                        throw new \RuntimeException('Bidhaa haipatikani.');
                    }
                    try {
                        $pricing = $this->pricedSale($bidhaa, $entry['line']);
                    } catch (ValidationException $e) {
                        throw $this->prefixedCartException($e, $index);
                    }

                    if ($receiptNo === null) {
                        $receiptNo = $this->nextReceiptNo($companyId, $bidhaa->branch_id);
                    }

                    $bidhaa->decrement('idadi', $pricing['quantity']);

                    $mauzo = new Mauzo();
                    $mauzo->company_id    = $companyId;
                    $mauzo->branch_id     = $bidhaa->branch_id;
                    $mauzo->receipt_no    = $receiptNo;
                    $mauzo->bidhaa_id     = $bidhaa->id;
                    $mauzo->idadi         = $pricing['quantity'];
                    $mauzo->bei           = $pricing['price'];
                    $mauzo->bei_type_used = $pricing['price_type'];
                    $mauzo->punguzo       = $pricing['discount'];
                    $mauzo->punguzo_aina  = $pricing['discount_type'];
                    $mauzo->jumla         = $pricing['total'];
                    $mauzo->lipa_kwa      = $method;
                    $mauzo->lipa_kwa_type = $type;
                    $mauzo->mteja_id      = $data['mteja_id'] ?? null;
                    $mauzo->sale_date     = $saleDate;
                    $mauzo->created_at    = $saleDate;
                    $mauzo->updated_at    = $saleDate;
                    $mauzo->user_id       = $actor['user_id'];
                    $mauzo->mfanyakazi_id = $actor['mfanyakazi_id'];
                    $mauzo->save();

                    try {
                        ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);
                    } catch (\Throwable $e) {
                        \Log::warning('Kikapu sale activity log failed: ' . $e->getMessage());
                    }

                    $mauzo->load('bidhaa:id,jina,aina,kipimo,bei_nunua');
                    $sales[] = $mauzo;

                    $subtotal += $pricing['price'] * $pricing['quantity'];
                    $discountTotal += $pricing['discount_type'] === 'bidhaa'
                        ? $pricing['discount'] * $pricing['quantity']
                        : $pricing['discount'];
                    $total += $pricing['total'];
                }

                if ($request->user() instanceof Wafanyakazi && !$saleDate->isToday()) {
                    $firstName = $sales[0]->bidhaa->jina ?? 'Bidhaa';
                    $this->notifyBackdatedSale(
                        $request,
                        $sales[0]->branch_id,
                        $firstName,
                        count($sales),
                        $total,
                        $saleDate,
                        true
                    );
                }

                $canSeeProfit = $this->canSeeProfit($request);

                return response()->json([
                    'success'    => true,
                    'message'    => 'Mauzo ya kikapu yamerekodiwa kikamilifu!',
                    'notification' => 'Kikapu kimefanikiwa!',
                    'receipt_no' => $receiptNo,
                    'data'       => [
                        'receipt_no'    => $receiptNo,
                        'items'         => collect($sales)
                            ->map(fn (Mauzo $sale) => $this->salePayload($sale, $canSeeProfit))
                            ->values(),
                        'subtotal'      => round($subtotal, 2),
                        'discount'      => round($discountTotal, 2),
                        'total'         => round($total, 2),
                        'item_count'    => count($sales),
                        'lipa_kwa'      => $method,
                        'lipa_kwa_type' => $type,
                        'lipa_kwa_name' => $sales[0]->lipa_kwa_name ?? null,
                    ],
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Kikapu sale failed', [
                'company_id' => $companyId,
                'trace'      => $e->getTraceAsString(),
                'error'      => $e->getMessage(),
            ]);
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kuhifadhi mauzo ya kikapu: ' . $reason, 500);
        }
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/mauzo/kikapu/kopesha
     | Multi-product credit sale: one Madeni per item (exactly like
     | web storeKikapuLoan), one borrower, one due date. No Mauzo
     | rows are created, mirroring the single-item kopesha API.
     ───────────────────────────────────────────────────── */
    public function storeKikapuLoan(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $request->merge([
            'jina_mkopaji' => trim((string) $request->input('jina_mkopaji', '')),
            'simu'         => trim((string) $request->input('simu', '')),
        ]);

        $data = $request->validate([
            'items'                => 'required|array|min:1|max:100',
            'items.*.bidhaa_id'    => 'required|integer|exists:bidhaas,id',
            'items.*.idadi'        => 'required|numeric|min:0.01',
            'items.*.bei'          => 'required|numeric|min:0',
            'items.*.bei_type'     => 'nullable|in:rejareja,jumla',
            'items.*.punguzo'      => 'nullable|numeric|min:0',
            'items.*.punguzo_aina' => 'nullable|in:bidhaa,jumla',
            'items.*.jumla'        => 'nullable|numeric',
            'jina_mkopaji'         => 'required|string|max:255',
            'simu'                 => 'required|string|max:50',
            'tarehe_malipo'        => 'nullable|date',
            'mteja_id'             => 'nullable|integer|exists:mtejas,id',
            'is_backdate'          => 'nullable|boolean',
            'backdate'             => 'nullable|date',
        ]);

        if (!empty($data['mteja_id']) &&
            !Mteja::where('company_id', $companyId)->find($data['mteja_id'])) {
            return $this->jsonError('Mteja haipatikani katika tawi hili.', 404);
        }

        $prepared = [];
        foreach ($data['items'] as $index => $line) {
            $bidhaa = Bidhaa::where('company_id', $companyId)->find($line['bidhaa_id']);
            if (!$bidhaa) {
                return $this->jsonError('Bidhaa haipatikani.', 404);
            }
            try {
                $prepared[] = [
                    'line'    => $line,
                    'pricing' => $this->pricedSale($bidhaa, $line),
                ];
            } catch (ValidationException $e) {
                return $this->cartValidationError($e, $index);
            }
        }

        $saleDate = $this->saleDate($request);
        $dueDate  = $request->filled('tarehe_malipo')
            ? $request->input('tarehe_malipo')
            : now()->addDays(7)->toDateString();
        $actor = $this->actorColumns($request);

        try {
            return DB::transaction(function () use (
                $request, $companyId, $prepared, $data, $saleDate, $dueDate, $actor
            ) {
                $debts = [];
                $total = 0.0;
                $notifyBranchId = null;
                $mtejaId = $data['mteja_id'] ?? null;

                foreach ($prepared as $index => $entry) {
                    $bidhaa = Bidhaa::where('company_id', $companyId)
                        ->lockForUpdate()
                        ->find($entry['line']['bidhaa_id']);
                    if (!$bidhaa) {
                        throw new \RuntimeException('Bidhaa haipatikani.');
                    }
                    try {
                        $pricing = $this->pricedSale($bidhaa, $entry['line']);
                    } catch (ValidationException $e) {
                        throw $this->prefixedCartException($e, $index);
                    }

                    $bidhaa->decrement('idadi', $pricing['quantity']);
                    $notifyBranchId = $notifyBranchId ?? $bidhaa->branch_id;

                    if (!$mtejaId) {
                        // Same firstOrCreate lookup as the single kopesha.
                        $lookup = [
                            'company_id' => $companyId,
                            'jina'       => $data['jina_mkopaji'],
                            'simu'       => $data['simu'],
                        ];
                        if (Schema::hasColumn('mtejas', 'branch_id')) {
                            $lookup['branch_id'] = $bidhaa->branch_id;
                        }
                        $mtejaId = Mteja::firstOrCreate($lookup)->id;
                    }

                    $deniData = [
                        'company_id'    => $companyId,
                        'bidhaa_id'     => $bidhaa->id,
                        'mteja_id'      => $mtejaId,
                        'idadi'         => $pricing['quantity'],
                        'bei'           => $pricing['price'],
                        'jumla'         => $pricing['total'],
                        'punguzo'       => $pricing['discount'],
                        'punguzo_aina'  => $pricing['discount_type'],
                        'baki'          => $pricing['total'],
                        'jina_mkopaji'  => $data['jina_mkopaji'],
                        'simu'          => $data['simu'],
                        'tarehe_malipo' => $dueDate,
                        'user_id'       => $actor['user_id'],
                        'mfanyakazi_id' => $actor['mfanyakazi_id'],
                    ];
                    if (Schema::hasColumn('madenis', 'branch_id')) {
                        $deniData['branch_id'] = $bidhaa->branch_id;
                    }
                    $deniData = array_intersect_key(
                        $deniData,
                        array_flip(Schema::getColumnListing('madenis'))
                    );
                    $deni = Madeni::create($deniData);

                    if (!$saleDate->isSameSecond(now())) {
                        $deni->created_at = $saleDate;
                        $deni->updated_at = $saleDate;
                        $deni->save();
                    }

                    $debts[] = $deni;
                    $total  += $pricing['total'];
                }

                $this->notifyDebtCreated(
                    $request,
                    $notifyBranchId,
                    $data['jina_mkopaji'],
                    $total,
                    count($debts)
                );

                return response()->json([
                    'success'    => true,
                    'message'    => 'Bidhaa zimekopeshwa kwa mafanikio!',
                    'notification' => 'Mikopo imefanikiwa!',
                    'data'       => [
                        'debts'      => $debts,
                        'total'      => round($total, 2),
                        'item_count' => count($debts),
                        'mteja_id'   => $mtejaId,
                        'jina_mkopaji' => $data['jina_mkopaji'],
                        'simu'       => $data['simu'],
                        'tarehe_malipo' => $dueDate,
                    ],
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Kikapu loan failed', [
                'company_id' => $companyId,
                'trace'      => $e->getTraceAsString(),
                'error'      => $e->getMessage(),
            ]);
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kuhifadhi deni la kikapu: ' . $reason, 500);
        }
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/mauzo/receipt/{receiptNo}
     | Full receipt for one receipt_no (single sale, kikapu basket,
     | or a paid order whose Mauzo rows carry the order number).
     | Mirrors web getReceiptData() but computes the subtotal from
     | each line's ACTUAL discount (salePayload), so per-item
     | ("bidhaa") discounts are not understated like the web sum.
     | Viewing a receipt increments reprint_count when present.
     ───────────────────────────────────────────────────── */
    public function receipt(Request $request, string $receiptNo)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $receiptNo = urldecode(trim($receiptNo));

        $sales = Mauzo::with('bidhaa')
            ->where('company_id', $companyId)
            ->where('receipt_no', $receiptNo)
            ->orderBy('id')
            ->get();

        if ($sales->isEmpty() && str_starts_with($receiptNo, 'MS-')) {
            $sales = Mauzo::with('bidhaa')
                ->where('company_id', $companyId)
                ->where('receipt_no', 'like', '%' . substr($receiptNo, 3) . '%')
                ->orderBy('id')
                ->get();
        }

        if ($sales->isEmpty()) {
            return $this->jsonError('Risiti haipatikani.', 404);
        }

        $incremented = false;
        try {
            if (Schema::hasColumn('mauzos', 'reprint_count')) {
                Mauzo::where('company_id', $companyId)
                    ->where('receipt_no', $sales->first()->receipt_no)
                    ->increment('reprint_count');
                $incremented = true;
            }
        } catch (\Throwable $e) {
            \Log::warning('Receipt reprint_count increment failed: ' . $e->getMessage());
        }

        $canSeeProfit = $this->canSeeProfit($request);
        $items = $sales->map(fn (Mauzo $sale) => $this->salePayload($sale, $canSeeProfit))->values();

        $subtotal = round($sales->sum(fn ($s) => (float) $s->bei * (float) $s->idadi), 2);
        $discount = round($items->sum(fn ($i) => (float) $i['punguzo']), 2);
        $total    = round((float) $sales->sum('jumla'), 2);
        $first    = $sales->first();

        $company = \App\Models\Company::find($companyId);
        $user    = $request->user();

        return response()->json([
            'success' => true,
            'data'    => [
                'receipt_no'    => $first->receipt_no,
                'date'          => $first->created_at?->toIso8601String(),
                'items'         => $items,
                'subtotal'      => $subtotal,
                'discount'      => $discount,
                'total'         => $total,
                'item_count'    => $sales->count(),
                'lipa_kwa'      => $first->lipa_kwa ?: 'cash',
                'lipa_kwa_type' => $first->lipa_kwa_type,
                'lipa_kwa_name' => $first->lipa_kwa_name,
                'reprint_count' => (int) ($first->reprint_count ?? 0) + ($incremented ? 1 : 0),
                'company'       => [
                    'company_name' => $company->company_name ?? ($user->company_name ?? 'BIASHARA YANGU'),
                    'owner_name'   => $company->owner_name ?? ($user->name ?? ''),
                    'location'     => $company->location ?? '',
                    'region'       => $company->region ?? '',
                    'phone'        => $company->phone ?? '',
                    'email'        => $company->email ?? '',
                ],
            ],
        ]);
    }

    /** Prefix a per-line pricedSale() error bag as items.{index}.{field}. */
    private function cartValidationError(ValidationException $e, int $index)
    {
        $prefixed = $this->prefixedCartException($e, $index);

        return response()->json([
            'success' => false,
            'message' => collect($prefixed->errors())->flatten()->first(),
            'errors'  => $prefixed->errors(),
        ], 422);
    }

    private function prefixedCartException(ValidationException $e, int $index): ValidationException
    {
        $errors = [];
        foreach ($e->errors() as $field => $messages) {
            $errors["items.{$index}.{$field}"] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    private function pricedSale(Bidhaa $bidhaa, array $data): array
    {
        $quantity = (float) $data['idadi'];

        if ($bidhaa->expiry &&
            Carbon::parse($bidhaa->expiry)->startOfDay()->lt(Carbon::today())) {
            throw ValidationException::withMessages([
                'bidhaa_id' => ['Bidhaa hii ime-expire.'],
            ]);
        }

        if ($quantity > (float) $bidhaa->idadi) {
            throw ValidationException::withMessages([
                'idadi' => ["Stock haijatosha, baki ni {$bidhaa->idadi}."],
            ]);
        }

        $priceType = $data['bei_type'] ?? 'rejareja';
        $price     = (float) $data['bei'];
        $retail    = (float) $bidhaa->bei_kuuza;
        $wholesale = (float) ($bidhaa->bei_uzo_jumla ?? 0);

        if ($priceType === 'jumla' && $wholesale > 0) {
            if (abs($price - $wholesale) > 0.01) {
                $price = $wholesale;
            }
        } else {
            $priceType = 'rejareja';
            if ($retail > 0 && abs($price - $retail) > 0.01) {
                $price = $retail;
            }
        }

        $base         = $price * $quantity;
        $discount     = (float) ($data['punguzo'] ?? 0);
        $discountType = $data['punguzo_aina'] ?? 'bidhaa';
        $actual       = $discountType === 'bidhaa'
            ? $discount * $quantity
            : $discount;
        $profit       = ($price - (float) $bidhaa->bei_nunua) * $quantity;

        if ($discountType === 'jumla') {
            if ($discount > $base) {
                throw ValidationException::withMessages([
                    'punguzo' => [
                        'Punguzo haliruhusiwi kuzidi jumla ya ' .
                        number_format($base, 2) . ' Tsh',
                    ],
                ]);
            }
            if ($discount > $profit) {
                throw ValidationException::withMessages([
                    'punguzo' => [
                        'Punguzo la jumla haliruhusiwi kuzidi faida ya ' .
                        number_format($profit, 2) . ' Tsh',
                    ],
                ]);
            }
        } else {
            $maxPerItem = $price - (float) $bidhaa->bei_nunua;
            if ($discount > $maxPerItem) {
                throw ValidationException::withMessages([
                    'punguzo' => [
                        'Punguzo haliruhusiwi kuzidi faida ya ' .
                        number_format($maxPerItem, 2) .
                        ' Tsh kwa kila bidhaa',
                    ],
                ]);
            }
        }

        $total = $base - $actual;

        if ($total < -0.01) {
            throw ValidationException::withMessages([
                'jumla' => ['Jumla haiwezi kuwa chini ya sifuri.'],
            ]);
        }

        if (array_key_exists('jumla', $data) &&
            $data['jumla'] !== null &&
            abs($total - (float) $data['jumla']) > 0.01) {
            throw ValidationException::withMessages([
                'jumla' => [
                    'Jumla iliyoingizwa si sahihi. Jumla sahihi ni ' .
                    number_format($total, 2),
                ],
            ]);
        }

        return [
            'quantity'      => $quantity,
            'price'         => $price,
            'price_type'    => $priceType,
            'discount'      => $discount,
            'discount_type' => $discountType,
            'total'         => round($total, 2),
        ];
    }

    private function paymentType(array $data): array
    {
        $method = $data['lipa_kwa'] ?? 'cash';
        $type   = $data['lipa_kwa_type'] ?? null;

        if ($method === 'lipa_namba') {
            $valid = ['mpesa', 'mixx_by_yas', 'airtel_money', 'halopesa', 'other'];
            if (!in_array($type, $valid, true)) {
                throw ValidationException::withMessages([
                    'lipa_kwa_type' => ['Chagua aina sahihi ya Lipa Namba.'],
                ]);
            }
        }

        if ($method === 'bank') {
            $valid = ['crdb', 'nmb', 'nbc', 'other'];
            if (!in_array($type, $valid, true)) {
                throw ValidationException::withMessages([
                    'lipa_kwa_type' => ['Chagua aina sahihi ya Benki.'],
                ]);
            }
        }

        if ($method === 'cash') {
            $type = null;
        }

        return [$method, $type];
    }

    private function saleDate(Request $request): Carbon
    {
        $user = $request->user();
        $canBackdate = true;

        if ($user instanceof Wafanyakazi) {
            $canBackdate =
                strtolower(trim((string) $user->uwezo)) === 'mkubwa';
        }

        if ($canBackdate &&
            $request->boolean('is_backdate') &&
            $request->filled('backdate')) {
            $timestamp = strtotime((string) $request->input('backdate'));
            if ($timestamp !== false && $timestamp <= time()) {
                return Carbon::parse($request->input('backdate'));
            }
        }

        return now();
    }

    private function actorColumns(Request $request): array
    {
        $user = $request->user();
        $isEmployee = $user instanceof Wafanyakazi;

        return [
            'user_id'       => $isEmployee ? null : $user?->id,
            'mfanyakazi_id' => $isEmployee ? $user?->id : null,
        ];
    }

    /** Receipt numbers follow the branch: MS[-CODE]-YYYYMMDD-XXXX, counted per branch. */
    private function nextReceiptNo(int $companyId, ?int $branchId = null): string
    {
        return app(\App\Services\BranchService::class)->nextSalesReceiptNo($companyId, $branchId);
    }

    private function notifyBackdatedSale(
        Request $request,
        $branchId,
        string $productName,
        $quantity,
        float $total,
        Carbon $saleDate,
        bool $isKikapu = false
    ): void {
        $user = $request->user();
        $service = app(NotificationService::class);
        $actorName = $user->jina ?? $user->name ?? 'Mfanyakazi';
        $detail = $isKikapu
            ? "{$actorName} ameuzisha kikapu (bidhaa {$quantity}) kwa Tsh " . number_format($total, 0)
            : "{$actorName} ameuza {$productName} x {$quantity} kwa Tsh " . number_format($total, 0);

        $service->send(
            $this->companyId($request),
            $branchId ? (int) $branchId : null,
            ['boss', 'mkubwa'],
            'sale.backdated',
            'Uuzaji wa nyuma',
            $detail . ' — tarehe ' . $saleDate->format('d/m/Y'),
            ['route' => '/home/sales'],
            $service->actorRef($user),
            'important'
        );
    }

    private function notifyDebtCreated(Request $request, $branchId, string $borrowerName, float $total, int $itemCount): void
    {
        $service = app(NotificationService::class);
        $body = $itemCount > 1
            ? "Mkopaji: {$borrowerName} — bidhaa {$itemCount}, Tsh " . number_format($total, 0)
            : "Mkopaji: {$borrowerName} — Tsh " . number_format($total, 0);

        $service->send(
            $this->companyId($request),
            $branchId ? (int) $branchId : null,
            ['boss', 'mkubwa'],
            'debt.created',
            'Deni jipya',
            $body,
            ['route' => '/home/debts'],
            $service->actorRef($request->user()),
            'important'
        );
    }

    private function jsonError(string $message, int $status = 422)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}
