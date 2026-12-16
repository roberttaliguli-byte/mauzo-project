<?php

namespace App\Services;

use App\Models\Bidhaa;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Madeni;
use App\Models\Marejesho;
use App\Models\Matumizi;
use App\Models\Mauzo;
use App\Models\ShiftSession;
use App\Models\User;
use App\Models\Wafanyakazi;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled business notifications (Phase 2): the daily boss digest,
 * debt due/overdue reminders, expiring-product alerts and long-open
 * shift warnings. All sends go through NotificationService, so the
 * actor-exclusion/queue/logging rules are identical to immediate
 * event pushes; when Firebase is unconfigured they are recorded as
 * skipped push_logs and nothing here ever throws to the scheduler.
 */
class BusinessNotificationService
{
    /** Hours an open shift may run before the owner/boss is warned. */
    public const LONG_OPEN_SHIFT_HOURS = 12;

    public function __construct(
        private NotificationService $notify,
        private BranchService $branches,
    ) {
    }

    /** Yesterday's sales/expenses/repayments/new debts + current stock alerts. */
    public function dailyDigest(): int
    {
        $yesterday = Carbon::yesterday();
        $sent = 0;

        foreach (Company::query()->get(['id']) as $company) {
            $companyId = (int) $company->id;
            $totals = $this->dayTotals($companyId, null, $yesterday);
            $stock = $this->stockCounts($companyId, null);

            if ($this->isAllZero($totals) && $this->isAllZero($stock)) {
                continue;
            }

            $this->notify->send(
                $companyId,
                null,
                ['boss'],
                'digest.daily',
                'Muhtasari wa jana',
                $this->digestBody($totals, $stock),
                ['route' => '/home/dashboard', 'digest_date' => $yesterday->toDateString()],
                null,
                'info'
            );
            $sent++;

            // Managers (mkubwa) get their own branch's numbers only.
            $branchIds = Schema::hasTable('branches')
                ? Branch::query()->where('company_id', $companyId)->pluck('id')
                : collect();

            foreach ($branchIds as $branchId) {
                $branchTotals = $this->dayTotals($companyId, (int) $branchId, $yesterday);
                $branchStock = $this->stockCounts($companyId, (int) $branchId);
                if ($this->isAllZero($branchTotals) && $this->isAllZero($branchStock)) {
                    continue;
                }

                $this->notify->send(
                    $companyId,
                    (int) $branchId,
                    ['mkubwa'],
                    'digest.daily',
                    'Muhtasari wa jana',
                    $this->digestBody($branchTotals, $branchStock),
                    ['route' => '/home/dashboard', 'digest_date' => $yesterday->toDateString()],
                    null,
                    'info'
                );
                $sent++;
            }
        }

        return $sent;
    }

    /** Debts due tomorrow and overdue debts, grouped per company/branch. */
    public function debtReminders(): int
    {
        $today = Carbon::today();
        $tomorrow = Carbon::tomorrow();

        $debts = Madeni::query()
            ->where('baki', '>', 0)
            ->whereNotNull('tarehe_malipo')
            ->whereDate('tarehe_malipo', '<=', $tomorrow->toDateString())
            ->get(['id', 'company_id', 'branch_id', 'baki', 'tarehe_malipo']);

        if ($debts->isEmpty()) {
            return 0;
        }

        $sent = 0;
        $classify = function ($debt) use ($today) {
            return Carbon::parse($debt->tarehe_malipo)->lt($today) ? 'overdue' : 'due';
        };

        // Bosses: one consolidated notice per company.
        foreach ($debts->groupBy('company_id') as $companyId => $rows) {
            $sent += $this->sendDebtNotices(
                (int) $companyId,
                null,
                ['boss'],
                $rows,
                $classify
            );
        }

        // Mkubwa: per-branch notices.
        foreach ($debts->groupBy(['company_id', 'branch_id']) as $companyId => $branches) {
            foreach ($branches as $branchId => $rows) {
                $sent += $this->sendDebtNotices(
                    (int) $companyId,
                    $branchId ? (int) $branchId : null,
                    ['mkubwa'],
                    $rows,
                    $classify
                );
            }
        }

        return $sent;
    }

    /** Products expired or expiring within 30 days (with stock on hand). */
    public function expiryAlerts(): int
    {
        $today = Carbon::today();
        $limit = Carbon::today()->addDays(30);

        $products = Bidhaa::query()
            ->whereNotNull('expiry')
            ->whereDate('expiry', '<=', $limit->toDateString())
            ->where('idadi', '>', 0)
            ->get(['id', 'company_id', 'branch_id', 'expiry']);

        if ($products->isEmpty()) {
            return 0;
        }

        $classify = fn ($p) => Carbon::parse($p->expiry)->lt($today) ? 'expired' : 'soon';

        $sent = 0;
        $send = function (?int $branchId, array $audiences, $rows) use ($classify, &$sent) {
            $expired = $rows->filter(fn ($p) => $classify($p) === 'expired')->count();
            $soon = $rows->count() - $expired;
            $parts = [];
            if ($expired > 0) {
                $parts[] = "{$expired} zimeisha muda";
            }
            if ($soon > 0) {
                $parts[] = "{$soon} zinaisha ndani ya siku 30";
            }

            $companyId = (int) $rows->first()->company_id;
            $this->notify->send(
                $companyId,
                $branchId,
                $audiences,
                'stock.expiring',
                'Bidhaa zinazoisha muda',
                'Bidhaa ' . implode(', ', $parts) . '. Angalia stoo yako.',
                ['route' => '/home/products'],
                null,
                'important'
            );
            $sent++;
        };

        foreach ($products->groupBy('company_id') as $rows) {
            $send(null, ['boss'], $rows);
        }
        foreach ($products->groupBy(['company_id', 'branch_id']) as $companyId => $branches) {
            foreach ($branches as $branchId => $rows) {
                $send($branchId ? (int) $branchId : null, ['mkubwa'], $rows);
            }
        }

        return $sent;
    }

    /** Warn owner + boss/mkubwa about shifts left open beyond the threshold (once/day/shift). */
    public function longOpenShifts(): int
    {
        $cutoff = Carbon::now()->subHours(self::LONG_OPEN_SHIFT_HOURS);

        $sessions = ShiftSession::query()
            ->where('status', 'open')
            ->where('started_at', '<=', $cutoff)
            ->get();

        $sent = 0;
        foreach ($sessions as $session) {
            $key = 'long-open-shift-alert-' . $session->id;
            if (Cache::has($key)) {
                continue;
            }
            Cache::put($key, true, now()->addHours(24));

            $audiences = ['boss', 'mkubwa'];
            if ($session->mfanyakazi_id) {
                $audiences[] = 'employee:' . $session->mfanyakazi_id;
            } elseif ($session->user_id) {
                $audiences[] = 'user:' . $session->user_id;
            }

            $this->notify->send(
                $session->company_id ? (int) $session->company_id : null,
                isset($session->branch_id) && $session->branch_id ? (int) $session->branch_id : null,
                $audiences,
                'shift.long_open',
                'Shift bado iko wazi',
                "Shift ya {$session->owner_name} bado iko wazi tangu "
                    . Carbon::parse($session->started_at)->format('d/m/Y H:i') . '.',
                ['route' => '/home/shift', 'shift_session_id' => $session->id],
                null,
                'important'
            );
            $sent++;
        }

        return $sent;
    }

    /* ── Scheduled sales reports (8:00 morning + intraday slots) ──
     *
     * Per-branch reports with real figures from `mauzos`: total sales,
     * transaction count (distinct receipt_no), items sold and the payment
     * breakdown (lipa_kwa / lipa_kwa_type). Recipients are resolved per
     * branch via BranchService so a person only ever receives reports
     * for branches they are authorized to access (primary boss: all
     * company branches; restricted boss / mkubwa employee: assigned
     * branches only). Each (slot, company, branch, date) combination is
     * claimed atomically in the cache before dispatch, so a re-run of
     * the scheduler can never duplicate a report. Zero-sale branches
     * still get an explicit zero report instead of being skipped.
     */

    /** 08:00 — yesterday's complete report + today's progress so far. */
    public function morningSalesReport(bool $force = false): int
    {
        $yesterday = Carbon::yesterday();
        $today = Carbon::today();
        $sent = 0;

        foreach (Company::query()->get(['id', 'company_name']) as $company) {
            $companyId = (int) $company->id;
            foreach ($this->reportBranches($companyId) as $branch) {
                $branchId = $branch['id'];
                $claim = $this->claimReportSlot('morning', $companyId, $branchId, $yesterday, $force);
                if (!$claim) {
                    continue;
                }

                $y = $this->branchSalesTotals($companyId, $branchId, $yesterday);
                $t = $this->branchSalesTotals($companyId, $branchId, $today);
                $extra = $this->dayTotals($companyId, $branchId, $yesterday);

                $body = 'Jana (' . $yesterday->format('d/m/Y') . '): '
                    . $this->salesLine($y)
                    . '. Leo hadi sasa: Tsh ' . number_format($t['sales_total'], 0)
                    . ' (miamala ' . $t['transactions'] . ').';
                if ($extra['expenses_total'] > 0) {
                    $body .= ' Matumizi ya jana Tsh ' . number_format($extra['expenses_total'], 0) . '.';
                }
                if ($extra['repaid_total'] > 0) {
                    $body .= ' Marejesho ya jana Tsh ' . number_format($extra['repaid_total'], 0) . '.';
                }

                $sent += $this->sendBranchReport(
                    $companyId,
                    $branch,
                    $claim,
                    'sales.morning_report',
                    'Ripoti ya jana — ' . $branch['label'],
                    $body,
                    $yesterday
                );
            }
        }

        return $sent;
    }

    /**
     * Today's running sales report for one scheduled slot
     * (09:00, 12:00, 15:00, 18:00, 21:00 and the 23:59 final report).
     */
    public function todaySalesReport(string $slot, bool $force = false): int
    {
        $today = Carbon::today();
        $isFinal = $slot === '2359';
        $slotLabel = $isFinal ? '2359' : $slot;
        $sent = 0;

        foreach (Company::query()->get(['id', 'company_name']) as $company) {
            $companyId = (int) $company->id;
            foreach ($this->reportBranches($companyId) as $branch) {
                $branchId = $branch['id'];
                $claim = $this->claimReportSlot($slotLabel, $companyId, $branchId, $today, $force);
                if (!$claim) {
                    continue;
                }

                $t = $this->branchSalesTotals($companyId, $branchId, $today);
                $title = ($isFinal ? 'Ripoti ya mwisho ya leo — ' : 'Mauzo ya leo — ') . $branch['label'];
                $when = $isFinal ? 'Mwisho wa siku' : 'Hadi sasa (' . Carbon::now()->format('H:i') . ')';
                $body = $when . ': ' . $this->salesLine($t) . '.';

                $sent += $this->sendBranchReport(
                    $companyId,
                    $branch,
                    $claim,
                    $isFinal ? 'sales.final_report' : 'sales.today_report',
                    $title,
                    $body,
                    $today
                );
            }
        }

        return $sent;
    }

    /**
     * @return array<int,array{id:?int,label:string}>
     * Branches to report on for a company; a single null-branch entry
     * when the company has no branch rows (legacy fallback).
     */
    private function reportBranches(int $companyId): array
    {
        if (!Schema::hasTable('branches')) {
            return [['id' => null, 'label' => 'Biashara yote']];
        }

        $query = Branch::query()->where('company_id', $companyId);
        if (Schema::hasColumn('branches', 'is_active')) {
            $query->where('is_active', true);
        }
        $branches = $query->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($b) => ['id' => (int) $b->id, 'label' => (string) ($b->name ?: ('Tawi #' . $b->id))])
            ->all();

        return $branches !== [] ? $branches : [['id' => null, 'label' => 'Biashara yote']];
    }

    /**
     * Atomically claim one report slot. Returns the claim key when the
     * slot was free (or forced), null when it was already sent.
     */
    private function claimReportSlot(string $slot, int $companyId, ?int $branchId, Carbon $date, bool $force): ?string
    {
        $key = "sales-report:{$slot}:{$companyId}:" . ($branchId ?? 'all') . ':' . $date->toDateString();
        if ($force) {
            Cache::put($key, true, now()->addHours(40));
            return $key;
        }

        return Cache::add($key, true, now()->addHours(40)) ? $key : null;
    }

    /**
     * Explicit per-person audiences for one branch: bosses authorized
     * for the branch (primary boss = all; restricted boss = assigned
     * only) plus mkubwa employees assigned to the branch. Never uses
     * the broad 'boss'/'mkubwa' audiences, which would leak reports
     * across branches the recipient cannot access.
     *
     * @return string[]
     */
    private function reportRecipientAudiences(int $companyId, ?int $branchId): array
    {
        $audiences = [];
        $authorizedCache = [];

        $canAccess = function ($actor) use ($branchId, &$authorizedCache) {
            if ($branchId === null) {
                return true;
            }
            $cacheKey = get_class($actor) . ':' . $actor->id;
            if (!array_key_exists($cacheKey, $authorizedCache)) {
                $authorizedCache[$cacheKey] = $this->branches->authorizedBranchIds($actor);
            }
            return in_array($branchId, $authorizedCache[$cacheKey], true);
        };

        User::query()
            ->where('company_id', $companyId)
            ->whereRaw('LOWER(role) = ?', ['boss'])
            ->get(['id', 'role', 'company_id', 'is_branch_restricted', 'preferred_branch_id'])
            ->each(function ($boss) use (&$audiences, $canAccess) {
                if ($canAccess($boss)) {
                    $audiences[] = 'user:' . $boss->id;
                }
            });

        Wafanyakazi::query()
            ->where('company_id', $companyId)
            ->whereRaw('LOWER(uwezo) = ?', ['mkubwa'])
            ->get(['id', 'uwezo', 'company_id', 'branch_id', 'preferred_branch_id'])
            ->each(function ($emp) use (&$audiences, $canAccess) {
                if ($canAccess($emp)) {
                    $audiences[] = 'employee:' . $emp->id;
                }
            });

        return array_values(array_unique($audiences));
    }

    private function sendBranchReport(int $companyId, array $branch, string $claimKey, string $type, string $title, string $body, Carbon $date): int
    {
        $audiences = $this->reportRecipientAudiences($companyId, $branch['id']);
        if ($audiences === []) {
            return 0;
        }

        $this->notify->send(
            $companyId,
            $branch['id'],
            $audiences,
            $type,
            $title,
            $body,
            [
                'route'         => '/home/reports',
                'branch_id'     => $branch['id'],
                'branch_name'   => $branch['label'],
                'report_date'   => $date->toDateString(),
                'report_slot'   => $claimKey,
            ],
            null,
            'info'
        );

        return 1;
    }

    /**
     * Real sales figures for one company/branch/date from `mauzos`.
     * Transactions = distinct receipt numbers (kikapu rows share one
     * receipt); rows without a receipt fall back to the row count.
     */
    private function branchSalesTotals(int $companyId, ?int $branchId, Carbon $date): array
    {
        $query = Mauzo::query()
            ->withoutGlobalScope('branch')
            ->where('company_id', $companyId)
            ->whereDate('created_at', $date->toDateString());
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $row = (clone $query)
            ->selectRaw('COUNT(*) as c, COUNT(DISTINCT NULLIF(receipt_no, ?)) as receipts, COALESCE(SUM(jumla),0) as s, COALESCE(SUM(idadi),0) as q', [''])
            ->first();

        $rows = (int) ($row->c ?? 0);
        $receipts = (int) ($row->receipts ?? 0);

        $payments = [];
        if ($rows > 0 && Schema::hasColumn('mauzos', 'lipa_kwa')) {
            $typeCol = Schema::hasColumn('mauzos', 'lipa_kwa_type');
            $payQuery = (clone $query)->selectRaw(
                'lipa_kwa as m' . ($typeCol ? ', lipa_kwa_type as mt' : '') . ', COALESCE(SUM(jumla),0) as s'
            );
            $payQuery->groupBy($typeCol ? ['lipa_kwa', 'lipa_kwa_type'] : ['lipa_kwa']);
            foreach ($payQuery->get() as $p) {
                $payments[] = [
                    'label'  => $this->paymentLabel($p->m ?? null, $typeCol ? ($p->mt ?? null) : null),
                    'amount' => (float) $p->s,
                ];
            }
            usort($payments, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        }

        return [
            'sales_total'  => (float) ($row->s ?? 0),
            'sales_count'  => $rows,
            'transactions' => $receipts > 0 ? $receipts : $rows,
            'items'        => (float) ($row->q ?? 0),
            'payments'     => $payments,
        ];
    }

    private function paymentLabel($method, $type): string
    {
        $method = ($method === null || $method === '') ? Mauzo::DEFAULT_PAYMENT_METHOD : (string) $method;
        $name = Mauzo::PAYMENT_METHODS[$method] ?? $method;
        if ($type) {
            if ($method === 'lipa_namba') {
                $name = Mauzo::LIPA_NAMBA_TYPES[$type] ?? $name;
            } elseif ($method === 'bank') {
                $name = Mauzo::BANK_TYPES[$type] ?? $name;
            }
        }
        return $name;
    }

    private function salesLine(array $totals): string
    {
        $items = rtrim(rtrim(number_format($totals['items'], 2, '.', ''), '0'), '.');
        $line = 'Mauzo Tsh ' . number_format($totals['sales_total'], 0)
            . ' • Miamala ' . $totals['transactions']
            . ' • Bidhaa ' . $items;
        if (!empty($totals['payments'])) {
            $parts = array_map(
                fn ($p) => $p['label'] . ' Tsh ' . number_format($p['amount'], 0),
                $totals['payments']
            );
            $line .= '. Malipo: ' . implode(' • ', $parts);
        }
        return $line;
    }

    /* ── helpers ─────────────────────────────────────────── */

    private function sendDebtNotices(int $companyId, ?int $branchId, array $audiences, $rows, callable $classify): int
    {
        $sent = 0;
        foreach (['due', 'overdue'] as $kind) {
            $subset = $rows->filter(fn ($d) => $classify($d) === $kind);
            if ($subset->isEmpty()) {
                continue;
            }
            $amount = (float) $subset->sum('baki');
            $isOverdue = $kind === 'overdue';

            $this->notify->send(
                $companyId,
                $branchId,
                $audiences,
                $isOverdue ? 'debt.overdue' : 'debt.due',
                $isOverdue ? 'Madeni yaliyochelewa' : 'Madeni yanayodaiwa kesho',
                $subset->count() . ($isOverdue ? ' deni lililochelewa' : ' deni linalodaiwa kesho')
                    . ' — jumla Tsh ' . number_format($amount, 0) . '.',
                ['route' => '/home/debts'],
                null,
                'important'
            );
            $sent++;
        }

        return $sent;
    }

    private function dayTotals(int $companyId, ?int $branchId, Carbon $date): array
    {
        $applyBranch = function ($query) use ($branchId) {
            if ($branchId) {
                $query->where('branch_id', $branchId);
            }

            return $query;
        };

        $sales = $applyBranch(Mauzo::query()->where('company_id', $companyId))
            ->whereDate('created_at', $date->toDateString())
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(jumla),0) as s')
            ->first();
        $expenses = $applyBranch(Matumizi::query()->where('company_id', $companyId))
            ->whereDate('created_at', $date->toDateString())
            ->selectRaw('COALESCE(SUM(gharama),0) as s')
            ->first();
        $repayments = $applyBranch(Marejesho::query()->where('company_id', $companyId))
            ->whereDate('created_at', $date->toDateString())
            ->selectRaw('COALESCE(SUM(kiasi),0) as s')
            ->first();
        $debts = $applyBranch(Madeni::query()->where('company_id', $companyId))
            ->whereDate('created_at', $date->toDateString())
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(jumla),0) as s')
            ->first();

        return [
            'sales_count'    => (int) ($sales->c ?? 0),
            'sales_total'    => (float) ($sales->s ?? 0),
            'expenses_total' => (float) ($expenses->s ?? 0),
            'repaid_total'   => (float) ($repayments->s ?? 0),
            'new_debts'      => (float) ($debts->s ?? 0),
        ];
    }

    private function stockCounts(int $companyId, ?int $branchId): array
    {
        $query = Bidhaa::query()->where('company_id', $companyId);
        if (Schema::hasColumn('bidhaas', 'archived_at')) {
            $query->whereNull('archived_at');
        }
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $low = (clone $query)->where('idadi', '>', 0)->where('idadi', '<', 10)->count();
        $out = (clone $query)->where('idadi', '<=', 0)->count();
        $expiring = (clone $query)
            ->whereNotNull('expiry')
            ->whereDate('expiry', '<=', Carbon::today()->addDays(30)->toDateString())
            ->where('idadi', '>', 0)
            ->count();

        return ['low' => $low, 'out' => $out, 'expiring' => $expiring];
    }

    private function digestBody(array $totals, array $stock): string
    {
        $parts = [];
        if ($totals['sales_total'] > 0 || $totals['sales_count'] > 0) {
            $parts[] = "Mauzo Tsh " . number_format($totals['sales_total'], 0)
                . " ({$totals['sales_count']})";
        }
        if ($totals['expenses_total'] > 0) {
            $parts[] = 'Matumizi Tsh ' . number_format($totals['expenses_total'], 0);
        }
        if ($totals['repaid_total'] > 0) {
            $parts[] = 'Marejesho Tsh ' . number_format($totals['repaid_total'], 0);
        }
        if ($totals['new_debts'] > 0) {
            $parts[] = 'Madeni mapya Tsh ' . number_format($totals['new_debts'], 0);
        }
        if ($stock['out'] > 0) {
            $parts[] = "Bidhaa {$stock['out']} zimeisha";
        }
        if ($stock['low'] > 0) {
            $parts[] = "Bidhaa {$stock['low']} stock ndogo";
        }
        if ($stock['expiring'] > 0) {
            $parts[] = "Bidhaa {$stock['expiring']} zinaisha muda hivi karibuni";
        }

        return 'Jana: ' . implode(' • ', $parts) . '.';
    }

    private function isAllZero(array $values): bool
    {
        foreach ($values as $value) {
            if ((float) $value !== 0.0) {
                return false;
            }
        }

        return true;
    }
}
