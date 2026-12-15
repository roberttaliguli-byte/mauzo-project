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

    public function __construct(private NotificationService $notify)
    {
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
