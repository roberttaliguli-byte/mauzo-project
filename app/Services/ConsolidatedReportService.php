<?php

namespace App\Services;

use App\Models\Branch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Matawi Yote — consolidated (all-branches) business overview for a company.
 *
 * Rules (mirroring existing branch report logic):
 *  - Profit per window = (sales − COGS at current buy price) + FIFO debt-repayment
 *    profit − expenses — the same formula as Uchambuzi / ReportsApi summaryBetween.
 *  - Customer outstanding = SUM(madenis.baki) now; supplier outstanding =
 *    SUM(manunuzis.deni_lililobaki) for final purchases now. Historical debt
 *    transaction totals are never presented as outstanding balances.
 *  - Capital = inventory valuation at buy price (SUM(idadi × bei_nunua) over
 *    active products) — the valuation the dashboard already uses. There is no
 *    inter-branch transfer module in the system, so per-branch stock values
 *    simply add up with no double-counting.
 *  - Products: row count (per-branch products) and distinct-product count
 *    (jina+aina+kipimo) are reported separately; quantities are summed.
 *
 * Every figure is computed per branch first, then summed — transactions are
 * never double-counted because each row carries exactly one branch_id.
 */
class ConsolidatedReportService
{
    /**
     * @return array{from:string,to:string,branches:array<int,array>,totals:array}
     */
    public function generate(int $companyId, Carbon $from, Carbon $to): array
    {
        $branches = Branch::where('company_id', $companyId)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $windows = [
            'today'  => [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()],
            'month'  => [Carbon::now()->startOfMonth(), Carbon::now()->endOfDay()],
            'period' => [$from->copy()->startOfDay(), $to->copy()->endOfDay()],
        ];

        $rows = $branches->map(fn (Branch $b) => $this->branchRow($b, $companyId, $windows))->all();

        return [
            'from'     => $from->format('Y-m-d'),
            'to'       => $to->format('Y-m-d'),
            'branches' => $rows,
            'totals'   => $this->totals($companyId, $rows),
        ];
    }

    private function branchRow(Branch $branch, int $companyId, array $windows): array
    {
        $branchId = (int) $branch->id;

        $sales = $expenses = $purchases = $repayments = $profit = [];
        foreach ($windows as $name => [$wFrom, $wTo]) {
            $sales[$name]     = $this->sumWindow('mauzos', $companyId, $branchId, 'jumla', $wFrom, $wTo);
            $expenses[$name]  = $this->sumWindow('matumizis', $companyId, $branchId, 'gharama', $wFrom, $wTo);
            $purchases[$name] = $this->sumWindow('manunuzis', $companyId, $branchId, 'bei', $wFrom, $wTo,
                fn ($q) => $q->where('status', 'final'));
            $repayments[$name] = $this->sumWindow('marejeshos', $companyId, $branchId, 'kiasi', $wFrom, $wTo);
            $profit[$name] = round(
                ($sales[$name] - $this->cogs($companyId, $branchId, $wFrom, $wTo))
                + $this->fifoRepaymentProfit($companyId, $branchId, $wFrom, $wTo)
                - $expenses[$name],
                2
            );
        }

        $cogsPeriod = $this->cogs($companyId, $branchId, $windows['period'][0], $windows['period'][1]);
        $stock = $this->stockSnapshot($companyId, $branchId);
        $customerOutstanding = $this->sumAll('madenis', $companyId, $branchId, 'baki');
        $supplierOutstanding = $this->sumAll('manunuzis', $companyId, $branchId, 'deni_lililobaki',
            fn ($q) => $q->where('status', 'final'));

        return $branch->toPayload([
            // Windowed sections (Leo / Mwezi / Kipindi)
            'sales_by_window'      => $sales,
            'profit_by_window'     => $profit,
            'expenses_by_window'   => $expenses,
            'purchases_by_window'  => $purchases,
            'repayments_by_window' => $repayments,
            'other_income_period'  => $this->otherIncome($companyId, $branchId, $windows['period'][0], $windows['period'][1]),
            'purchases_count_period' => $this->countWindow('manunuzis', $companyId, $branchId, $windows['period'][0], $windows['period'][1],
                fn ($q) => $q->where('status', 'final')),

            // Outstanding balances (current, not historical)
            'customer_debts_outstanding' => $customerOutstanding,
            'supplier_debts_outstanding' => $supplierOutstanding,

            // Capital = stock valuation at buy price (existing dashboard method)
            'capital' => $stock['stock_value_cost'],
            'products' => $stock,

            // Legacy combined-endpoint aliases (period values)
            'sales'              => $sales['period'],
            'purchases'          => $purchases['period'],
            'expenses'           => $expenses['period'],
            'repayments'         => $repayments['period'],
            'cogs'               => $cogsPeriod,
            'gross_profit'       => round($sales['period'] - $cogsPeriod, 2),
            'net_after_expenses' => $profit['period'],
            'cash_in'            => round($sales['period'] + $repayments['period'] - $expenses['period'], 2),
            'debts_outstanding'  => $customerOutstanding,
            'profit_period'      => $profit['period'],
            'products_count'     => $stock['count'],
            'stock_value_cost'   => $stock['stock_value_cost'],
            'stock_value_sale'   => $stock['stock_value_sale'],
        ]);
    }

    private function totals(int $companyId, array $rows): array
    {
        $sumWindow = function (string $key, string $window) use ($rows) {
            return round((float) collect($rows)->sum(fn ($r) => $r[$key][$window] ?? 0), 2);
        };

        $sections = [
            'mauzo' => [
                'today'  => $sumWindow('sales_by_window', 'today'),
                'month'  => $sumWindow('sales_by_window', 'month'),
                'period' => $sumWindow('sales_by_window', 'period'),
            ],
            'faida' => [
                'today'  => $sumWindow('profit_by_window', 'today'),
                'month'  => $sumWindow('profit_by_window', 'month'),
                'period' => $sumWindow('profit_by_window', 'period'),
            ],
            'matumizi' => [
                'today'  => $sumWindow('expenses_by_window', 'today'),
                'month'  => $sumWindow('expenses_by_window', 'month'),
                'period' => $sumWindow('expenses_by_window', 'period'),
            ],
            'manunuzi' => [
                'today'  => $sumWindow('purchases_by_window', 'today'),
                'month'  => $sumWindow('purchases_by_window', 'month'),
                'period' => $sumWindow('purchases_by_window', 'period'),
                'count_period' => (int) collect($rows)->sum('purchases_count_period'),
                'supplier_outstanding' => round((float) collect($rows)->sum('supplier_debts_outstanding'), 2),
            ],
            'madeni' => [
                'customer_outstanding' => round((float) collect($rows)->sum('customer_debts_outstanding'), 2),
                'supplier_outstanding' => round((float) collect($rows)->sum('supplier_debts_outstanding'), 2),
                'repayments' => [
                    'today'  => $sumWindow('repayments_by_window', 'today'),
                    'month'  => $sumWindow('repayments_by_window', 'month'),
                    'period' => $sumWindow('repayments_by_window', 'period'),
                ],
            ],
            'capital' => [
                'total' => round((float) collect($rows)->sum('capital'), 2),
            ],
            'bidhaa' => [
                'count'        => (int) collect($rows)->sum(fn ($r) => $r['products']['count']),
                // Distinct products company-wide (not the sum of per-branch distincts).
                'unique_count' => $this->distinctProductCount($companyId, null),
                'total_quantity' => round((float) collect($rows)->sum(fn ($r) => $r['products']['total_quantity']), 2),
                'stock_value_cost' => round((float) collect($rows)->sum(fn ($r) => $r['products']['stock_value_cost']), 2),
                'stock_value_sale' => round((float) collect($rows)->sum(fn ($r) => $r['products']['stock_value_sale']), 2),
                'low_stock'  => (int) collect($rows)->sum(fn ($r) => $r['products']['low_stock']),
                'out_stock'  => (int) collect($rows)->sum(fn ($r) => $r['products']['out_stock']),
            ],
            'mengineyo' => [
                'period' => round((float) collect($rows)->sum('other_income_period'), 2),
            ],
        ];

        $aliases = [];
        foreach (['sales', 'purchases', 'expenses', 'repayments', 'cogs', 'gross_profit', 'net_after_expenses', 'cash_in', 'debts_outstanding', 'stock_value_cost', 'stock_value_sale'] as $key) {
            $aliases[$key] = round((float) collect($rows)->sum($key), 2);
        }
        $aliases['products_count'] = (int) collect($rows)->sum('products_count');
        $aliases['profit_period'] = $sections['faida']['period'];

        return array_merge($aliases, ['sections' => $sections]);
    }

    /* ───────────────────── query helpers ───────────────────── */

    private function baseQuery(string $table, int $companyId, ?int $branchId)
    {
        $q = DB::table($table)->where('company_id', $companyId);
        if ($branchId !== null && Schema::hasColumn($table, 'branch_id')) {
            $q->where('branch_id', $branchId);
        }
        return $q;
    }

    private function sumWindow(string $table, int $companyId, ?int $branchId, string $column, Carbon $from, Carbon $to, ?callable $extra = null): float
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return 0.0;
        }
        $q = $this->baseQuery($table, $companyId, $branchId)->whereBetween('created_at', [$from, $to]);
        if ($extra) {
            $extra($q);
        }
        return round((float) $q->sum($column), 2);
    }

    private function sumAll(string $table, int $companyId, ?int $branchId, string $column, ?callable $extra = null): float
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return 0.0;
        }
        $q = $this->baseQuery($table, $companyId, $branchId);
        if ($extra) {
            $extra($q);
        }
        return round((float) $q->sum($column), 2);
    }

    private function countWindow(string $table, int $companyId, ?int $branchId, Carbon $from, Carbon $to, ?callable $extra = null): int
    {
        if (!Schema::hasTable($table)) {
            return 0;
        }
        $q = $this->baseQuery($table, $companyId, $branchId)->whereBetween('created_at', [$from, $to]);
        if ($extra) {
            $extra($q);
        }
        return (int) $q->count();
    }

    private function cogs(int $companyId, ?int $branchId, Carbon $from, Carbon $to): float
    {
        if (!Schema::hasTable('mauzos') || !Schema::hasColumn('mauzos', 'branch_id')) {
            return 0.0;
        }
        $q = DB::table('mauzos')
            ->join('bidhaas', 'mauzos.bidhaa_id', '=', 'bidhaas.id')
            ->where('mauzos.company_id', $companyId)
            ->whereBetween('mauzos.created_at', [$from, $to]);
        if ($branchId !== null) {
            $q->where('mauzos.branch_id', $branchId);
        }
        return round((float) $q->sum(DB::raw('mauzos.idadi * COALESCE(bidhaas.bei_nunua,0)')), 2);
    }

    /** FIFO debt-repayment profit — same algorithm as ReportsApiController::fifoProfitTotal, per branch. */
    private function fifoRepaymentProfit(int $companyId, ?int $branchId, Carbon $from, Carbon $to): float
    {
        if (!Schema::hasTable('marejeshos') || !Schema::hasColumn('marejeshos', 'branch_id')) {
            return 0.0;
        }

        $q = DB::table('marejeshos')
            ->join('madenis', 'marejeshos.madeni_id', '=', 'madenis.id')
            ->join('bidhaas', 'madenis.bidhaa_id', '=', 'bidhaas.id')
            ->where('marejeshos.company_id', $companyId)
            ->whereBetween('marejeshos.created_at', [$from, $to])
            ->orderBy('marejeshos.tarehe')
            ->selectRaw('madenis.id as debt_id, bidhaas.bei_nunua as buy_price, madenis.idadi as qty, marejeshos.kiasi as amount');
        if ($branchId !== null) {
            $q->where('marejeshos.branch_id', $branchId);
        }

        $progress = [];
        $total = 0.0;
        foreach ($q->get() as $r) {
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
        return round($total, 2);
    }

    private function otherIncome(int $companyId, ?int $branchId, Carbon $from, Carbon $to): float
    {
        return $this->sumWindow('mengineyo', $companyId, $branchId, 'kiasi', $from, $to, function ($q) {
            if (Schema::hasColumn('mengineyo', 'aina')) {
                $q->where('aina', 'mapato');
            }
        });
    }

    private function stockSnapshot(int $companyId, ?int $branchId): array
    {
        $empty = [
            'count' => 0, 'unique_count' => 0, 'total_quantity' => 0.0,
            'stock_value_cost' => 0.0, 'stock_value_sale' => 0.0,
            'low_stock' => 0, 'out_stock' => 0,
        ];
        if (!Schema::hasTable('bidhaas') || !Schema::hasColumn('bidhaas', 'branch_id')) {
            return $empty;
        }

        $base = $this->baseQuery('bidhaas', $companyId, $branchId);
        if (Schema::hasColumn('bidhaas', 'archived_at')) {
            $base->whereNull('archived_at');
        }

        $agg = (clone $base)->selectRaw(
            'COUNT(*) as cnt, COALESCE(SUM(idadi),0) as qty, COALESCE(SUM(idadi * COALESCE(bei_nunua,0)),0) as cost, COALESCE(SUM(idadi * COALESCE(bei_kuuza,0)),0) as sale'
        )->first();

        return [
            'count'            => (int) ($agg->cnt ?? 0),
            'unique_count'     => $this->distinctProductCount($companyId, $branchId),
            'total_quantity'   => round((float) ($agg->qty ?? 0), 2),
            'stock_value_cost' => round((float) ($agg->cost ?? 0), 2),
            'stock_value_sale' => round((float) ($agg->sale ?? 0), 2),
            'low_stock'        => (int) (clone $base)->where('idadi', '>', 0)->where('idadi', '<', 10)->count(),
            'out_stock'        => (int) (clone $base)->where('idadi', '<=', 0)->count(),
        ];
    }

    /** Distinct products by (jina, aina, kipimo) — same-named rows in different branches count once company-wide. */
    private function distinctProductCount(int $companyId, ?int $branchId): int
    {
        if (!Schema::hasTable('bidhaas')) {
            return 0;
        }
        $q = $this->baseQuery('bidhaas', $companyId, $branchId);
        if (Schema::hasColumn('bidhaas', 'archived_at')) {
            $q->whereNull('archived_at');
        }
        $cols = [];
        foreach (['jina', 'aina', 'kipimo'] as $col) {
            if (Schema::hasColumn('bidhaas', $col)) {
                $cols[] = $col;
            }
        }
        if ($cols === []) {
            return 0;
        }
        return (int) $q->select($cols)->groupBy($cols)->get()->count();
    }
}
