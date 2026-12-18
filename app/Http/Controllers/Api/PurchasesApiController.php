<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bidhaa;
use App\Models\Manunuzi;
use App\Helpers\ActivityHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchasesApiController extends Controller
{
    /* ─────────────────────────────────────────────────────
     | GET /api/manunuzi
     | Final purchases, paginated, search + date range.
     ───────────────────────────────────────────────────── */
    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $perPage = max(1, (int) $request->input('per_page', 25));
        $search  = trim((string) $request->input('search', ''));
        $from    = $request->input('start_date');
        $to      = $request->input('end_date');

        $query = Manunuzi::with([
                'bidhaa:id,jina,aina,kipimo,bei_nunua,bei_kuuza',
                'creator:id,name',
            ])
            ->where('company_id', $companyId)
            ->where('status', 'final')
            ->orderByDesc('created_at');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('risiti_number', 'like', "%{$search}%")
                  ->orWhere('batch_id', 'like', "%{$search}%")
                  ->orWhere('saplaya', 'like', "%{$search}%")
                  ->orWhere('simu', 'like', "%{$search}%")
                  ->orWhereHas('bidhaa', fn ($b) =>
                      $b->where('jina', 'like', "%{$search}%")
                        ->orWhere('aina', 'like', "%{$search}%"));
            });
        }

        if ($from && $to) {
            $query->whereBetween('created_at', [
                $from . ' 00:00:00',
                $to   . ' 23:59:59',
            ]);
        }

        if ($request->filled('supplier')) {
            $query->where('saplaya', 'like', '%' . trim((string) $request->input('supplier')) . '%');
        }

        $paymentStatus = $request->input('payment_status');
        if (in_array($paymentStatus, ['deni', 'nusu', 'imekamilika'], true)) {
            $query->where('hali_ya_malipo', $paymentStatus);
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => collect($paginator->items())
                ->map(fn ($m) => $this->payload($m))
                ->values(),
            'summary' => $this->summary($companyId),
            'meta'    => $this->meta($paginator),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/manunuzi/{id}
     | Single purchase + its batch siblings (if any).
     ───────────────────────────────────────────────────── */
    public function show(Request $request, $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $m = Manunuzi::with(['bidhaa', 'creator:id,name'])
            ->where('company_id', $companyId)
            ->where('status', 'final')
            ->find($id);

        if (!$m) return $this->err('Manunuzi haipatikani.', 404);

        $batch = $m->batch_id
            ? Manunuzi::with('bidhaa')
                ->where('company_id', $companyId)
                ->where('batch_id', $m->batch_id)
                ->where('status', 'final')
                ->get()
                ->map(fn ($b) => $this->payload($b))
            : collect([$this->payload($m)]);

        return response()->json([
            'success' => true,
            'data'    => $this->payload($m),
            'batch'   => $batch,
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/manunuzi
     | Single-line create (or batch via `items`).
     ───────────────────────────────────────────────────── */
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        // Batch mode
        if ($request->has('items') && is_array($request->items)) {
            return $this->storeBatch($request, $companyId, $userId);
        }

        // Single mode
        $v = validator($request->all(), [
            'bidhaa_id' => 'required|exists:bidhaas,id',
            'idadi'     => 'required|numeric|min:0.01',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0',
            'bei_type'  => 'required|in:kwa_zote,rejareja',
            'expiry'    => 'nullable|date',
            'saplaya'   => 'nullable|string|max:255',
            'simu'      => 'nullable|string|max:20',
            'mengineyo' => 'nullable|string|max:500',
            // Optional amount paid now. Omit = paid in full (legacy behaviour).
            // 0 = credit purchase (deni); partial = nusu.
            'kiasi_kilicholipwa' => 'nullable|numeric|min:0',
        ]);

        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        $unitCost = $request->bei_type === 'kwa_zote'
            ? ($request->idadi > 0 ? $request->bei_nunua / $request->idadi : 0)
            : $request->bei_nunua;

        if ($request->bei_kuuza < $unitCost) {
            return $this->err('Bei ya kuuza haiwezi kuwa chini ya bei ya kununua.', 422);
        }

        $totalCost = $request->bei_type === 'kwa_zote'
            ? (float) $request->bei_nunua
            : ($unitCost * (float) $request->idadi);
        $paid = $request->exists('kiasi_kilicholipwa') && $request->kiasi_kilicholipwa !== null
            ? (float) $request->kiasi_kilicholipwa
            : $totalCost;
        if ($paid > $totalCost + 0.001) {
            return $this->err('Kiasi kilicholipwa hakiwezi kuzidi jumla ya manunuzi.', 422);
        }
        $paid = min($paid, $totalCost);
        $hali = $paid >= $totalCost ? 'imekamilika' : ($paid > 0 ? 'nusu' : 'deni');

        return DB::transaction(function () use ($request, $companyId, $userId, $unitCost, $totalCost, $paid, $hali) {
            $bidhaa = Bidhaa::where('id', $request->bidhaa_id)
                ->where('company_id', $companyId)
                ->firstOrFail();

            $manunuzi = Manunuzi::create([
                'company_id'         => $companyId,
                'bidhaa_id'          => $bidhaa->id,
                'idadi'              => $request->idadi,
                'bei'                => $totalCost,
                'unit_cost'          => $unitCost,
                'expiry'             => $request->expiry,
                'saplaya'            => $request->saplaya,
                'simu'               => $request->simu,
                'mengineyo'          => $request->mengineyo,
                'hali_ya_malipo'     => $hali,
                'kiasi_kilicholipwa' => $paid,
                'deni_lililobaki'    => max(0, $totalCost - $paid),
                'created_by'         => $userId,
                'status'             => 'final',
            ]);

            ActivityHelper::logPurchase($manunuzi, $bidhaa->jina, $manunuzi->bei);

            $bidhaa->increment('idadi', $request->idadi);
            $bidhaa->bei_nunua = $unitCost;
            $bidhaa->bei_kuuza = $request->bei_kuuza;
            $bidhaa->save();

            $this->notifyPurchaseCredit(
                $request,
                $bidhaa->branch_id,
                $request->saplaya ?: $bidhaa->jina,
                max(0, $totalCost - $paid)
            );

            return response()->json([
                'success' => true,
                'message' => 'Manunuzi yamehifadhiwa!',
                'data'    => $this->payload($manunuzi->fresh(['bidhaa'])),
            ]);
        });
    }

    /* ─────────────────────────────────────────────────────
     | PUT /api/manunuzi/{id}
     ───────────────────────────────────────────────────── */
    public function update(Request $request, $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $m = Manunuzi::where('company_id', $companyId)
            ->where('status', 'final')
            ->find($id);
        if (!$m) return $this->err('Manunuzi haipatikani.', 404);
        if ($m->is_auto_generated) return $this->err('Manunuzi hii imerekodiwa moja kwa moja na haiwezi kuhaririwa.', 422);

        $v = validator($request->all(), [
            'bidhaa_id' => 'required|exists:bidhaas,id',
            'idadi'     => 'required|numeric|min:0.01',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0',
            'bei_type'  => 'required|in:kwa_zote,rejareja',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        return DB::transaction(function () use ($request, $m, $companyId) {
            $oldIdadi = (float) $m->idadi;
            $bidhaa = Bidhaa::where('id', $request->bidhaa_id)
                ->where('company_id', $companyId)
                ->firstOrFail();

            $unitCost = $request->bei_type === 'kwa_zote'
                ? ($request->idadi > 0 ? $request->bei_nunua / $request->idadi : 0)
                : $request->bei_nunua;
            $totalCost = $request->bei_type === 'kwa_zote'
                ? $request->bei_nunua
                : ($unitCost * $request->idadi);

            $m->update([
                'bidhaa_id' => $bidhaa->id,
                'idadi'     => $request->idadi,
                'bei'       => $totalCost,
                'unit_cost' => $unitCost,
                'expiry'    => $request->expiry,
                'saplaya'   => $request->saplaya,
                'simu'      => $request->simu,
                'mengineyo' => $request->mengineyo,
            ]);

            $bidhaa->increment('idadi', $request->idadi - $oldIdadi);
            $bidhaa->bei_nunua = $unitCost;
            $bidhaa->bei_kuuza = $request->bei_kuuza;
            $bidhaa->save();

            return response()->json([
                'success' => true,
                'message' => 'Manunuzi yamebadilishwa!',
                'data'    => $this->payload($m->fresh(['bidhaa'])),
            ]);
        });
    }

    /* ─────────────────────────────────────────────────────
     | DELETE /api/manunuzi/{id}
     ───────────────────────────────────────────────────── */
    public function destroy(Request $request, $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $m = Manunuzi::where('company_id', $companyId)
            ->where('status', 'final')
            ->find($id);
        if (!$m) return $this->err('Manunuzi haipatikani.', 404);
        if ($m->is_auto_generated) return $this->err('Manunuzi hii imerekodiwa moja kwa moja na haiwezi kufutwa.', 422);

        return DB::transaction(function () use ($m) {
            $bidhaa = $m->bidhaa;
            if ($bidhaa) $bidhaa->decrement('idadi', $m->idadi);
            $m->delete();
            return response()->json([
                'success' => true,
                'message' => 'Manunuzi yamefutwa!',
            ]);
        });
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/manunuzi/bulk-delete  { ids: [...] }
     | Same rules as destroy(): stock reversed per product,
     | auto-generated rows skipped, foreign ids ignored.
     ───────────────────────────────────────────────────── */
    public function bulkDestroy(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $request->validate([
            'ids'   => 'required|array|min:1|max:2000',
            'ids.*' => 'integer',
        ]);

        $ids = array_values(array_unique(array_map('intval', $request->input('ids', []))));

        return DB::transaction(function () use ($ids, $companyId) {
            $rows = Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->whereIn('id', $ids)
                ->get();

            $deletableIds = [];
            $stockByBidhaa = [];
            $skippedAuto = 0;
            foreach ($rows as $row) {
                if ($row->is_auto_generated) { $skippedAuto++; continue; }
                $deletableIds[] = $row->id;
                if ($row->bidhaa_id) {
                    $stockByBidhaa[$row->bidhaa_id] = ($stockByBidhaa[$row->bidhaa_id] ?? 0) + (float) $row->idadi;
                }
            }

            foreach ($stockByBidhaa as $bidhaaId => $qty) {
                if ($qty != 0) Bidhaa::where('id', $bidhaaId)->where('company_id', $companyId)->decrement('idadi', $qty);
            }
            if ($deletableIds) Manunuzi::whereIn('id', $deletableIds)->delete();

            $deleted = count($deletableIds);
            $skipped = count($ids) - $deleted;

            if ($deleted === 0) {
                return $this->err($skippedAuto > 0
                    ? 'Hakuna manunuzi yaliyofutwa. Yaliyochaguliwa yaimerekodiwa moja kwa moja na haziwezi kufutwa.'
                    : 'Hakuna manunuzi yaliyopatikana ya kufuta.', 422);
            }

            return response()->json([
                'success' => true,
                'message' => "Manunuzi {$deleted} yamefutwa!" . ($skipped > 0 ? " ({$skipped} hayakufutwa)" : ''),
                'deleted' => $deleted,
                'skipped' => $skipped,
            ]);
        });
    }

    /* ─────────────────────────────────────────────────────
     | DRAFTS
     ───────────────────────────────────────────────────── */

    public function listDrafts(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $drafts = Manunuzi::where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->orderByDesc('draft_updated_at')
            ->get()
            ->groupBy('draft_token');

        $out = [];
        foreach ($drafts as $token => $items) {
            $first = $items->first();
            $out[] = [
                'draftToken' => $token,
                'saplaya'    => $first->saplaya,
                'simu'       => $first->simu,
                'mengineyo'  => $first->mengineyo,
                'itemCount'  => $items->count(),
                'updatedAt'  => $first->draft_updated_at?->toIso8601String(),
            ];
        }

        return response()->json(['success' => true, 'data' => $out]);
    }

    public function saveDraft(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $items      = $request->input('items', []);
        $draftToken = $request->input('draft_token');

        if (empty($items)) {
            return $this->err('Hakuna bidhaa za kuhifadhi.', 422);
        }

        return DB::transaction(function () use ($request, $items, $companyId, $userId, $draftToken) {
            if ($draftToken) {
                Manunuzi::where('company_id', $companyId)
                    ->where('draft_owner_id', $userId)
                    ->where('status', 'draft')
                    ->where('draft_token', $draftToken)
                    ->delete();
            } else {
                $draftToken = 'DRAFT-' . date('Ymd') . '-' . strtoupper(Str::random(8));
            }

            $saved = 0;
            foreach ($items as $item) {
                $isNew = !empty($item['is_new']);
                $bidhaaId = null;
                if (!$isNew) {
                    $bidhaa = Bidhaa::where('id', $item['bidhaa_id'] ?? 0)
                        ->where('company_id', $companyId)
                        ->first();
                    if (!$bidhaa) continue;
                    $bidhaaId = $bidhaa->id;
                }

                $idadi     = (float) ($item['idadi'] ?? 0);
                $totalCost = (float) ($item['bei_nunua'] ?? 0);
                $unitCost  = $idadi > 0 ? $totalCost / $idadi : 0;

                Manunuzi::create([
                    'company_id'      => $companyId,
                    'bidhaa_id'       => $bidhaaId,
                    'new_bidhaa'      => $isNew ? $item['new_bidhaa'] : null,
                    'idadi'           => $idadi,
                    'bei'             => $totalCost,
                    'unit_cost'       => $unitCost,
                    'bei_kuuza_draft' => isset($item['bei_kuuza']) ? (float) $item['bei_kuuza'] : null,
                    'saplaya'         => $request->saplaya,
                    'simu'            => $request->simu,
                    'mengineyo'       => $request->mengineyo,
                    'hali_ya_malipo'  => 'imekamilika',
                    'kiasi_kilicholipwa' => $totalCost,
                    'deni_lililobaki' => 0,
                    'created_by'      => $userId,
                    'status'          => 'draft',
                    'draft_token'     => $draftToken,
                    'draft_owner_id'  => $userId,
                    'draft_updated_at'=> now(),
                ]);
                $saved++;
            }

            return response()->json([
                'success'    => true,
                'message'    => 'Draft imehifadhiwa!',
                'draftToken' => $draftToken,
                'count'      => $saved,
            ]);
        });
    }

    public function loadDraft(Request $request, $token)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $draftItems = Manunuzi::with(['bidhaa:id,jina,aina,kipimo,bei_kuuza,bei_nunua'])
            ->where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->where('draft_token', $token)
            ->get();

        if ($draftItems->isEmpty()) return $this->err('Draft haipatikani.', 404);

        $first = $draftItems->first();

        $items = $draftItems->map(function ($item) {
            $np = $item->new_bidhaa;
            $isNew = empty($item->bidhaa_id) && !empty($np);
            return [
                'id'         => (int) $item->id,
                'bidhaaId'   => $item->bidhaa_id,
                'isNew'      => $isNew,
                'newProduct' => $isNew ? $np : null,
                'name'       => $isNew ? ($np['jina'] ?? '') : ($item->bidhaa->jina ?? ''),
                'type'       => $isNew ? ($np['aina'] ?? '') : ($item->bidhaa->aina ?? ''),
                'unit'       => $isNew ? ($np['kipimo'] ?? '') : ($item->bidhaa->kipimo ?? ''),
                'quantity'   => (float) $item->idadi,
                'buyTotal'   => (float) $item->bei,
                'sellPrice'  => (float) ($item->bei_kuuza_draft ?? ($item->bidhaa->bei_kuuza ?? 0)),
            ];
        });

        return response()->json([
            'success'    => true,
            'draftToken' => $token,
            'saplaya'    => $first->saplaya,
            'simu'       => $first->simu,
            'mengineyo'  => $first->mengineyo,
            'items'      => $items,
            'updatedAt'  => $first->draft_updated_at?->toIso8601String(),
        ]);
    }

    public function deleteDraft(Request $request, $token)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $deleted = Manunuzi::where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->where('draft_token', $token)
            ->delete();

        if (!$deleted) return $this->err('Draft haipatikani.', 404);

        return response()->json(['success' => true, 'message' => 'Draft imefutwa!']);
    }

    /** POST /api/manunuzi/drafts/bulk-delete  { draft_tokens: [...] } */
    public function bulkDeleteDrafts(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $request->validate([
            'draft_tokens'   => 'required|array|min:1|max:200',
            'draft_tokens.*' => 'string|max:255',
        ]);

        $tokens = array_values(array_unique($request->input('draft_tokens', [])));

        $foundTokens = Manunuzi::where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->whereIn('draft_token', $tokens)
            ->distinct()
            ->pluck('draft_token');

        $deletedRows = Manunuzi::where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->whereIn('draft_token', $tokens)
            ->delete();

        if (!$deletedRows) return $this->err('Hakuna drafts zilizopatikana.', 404);

        return response()->json([
            'success' => true,
            'message' => 'Drafts ' . $foundTokens->count() . ' zimefutwa!',
            'deleted_drafts' => $foundTokens->count(),
            'deleted_rows' => $deletedRows,
        ]);
    }

    public function finalizeDraft(Request $request, $token)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();
        $userId = $request->user()->id;

        $draftItems = Manunuzi::with('bidhaa')
            ->where('company_id', $companyId)
            ->where('draft_owner_id', $userId)
            ->where('status', 'draft')
            ->where('draft_token', $token)
            ->get();

        if ($draftItems->isEmpty()) return $this->err('Draft haipatikani.', 404);

        $batchTotal = (float) $draftItems->sum('bei');
        $paidTotal = $request->exists('kiasi_kilicholipwa') && $request->kiasi_kilicholipwa !== null
            ? (float) $request->kiasi_kilicholipwa
            : $batchTotal;
        if ($paidTotal < 0 || $paidTotal > $batchTotal + 0.001) {
            return $this->err('Kiasi kilicholipwa hakiwezi kuzidi jumla ya manunuzi.', 422);
        }
        $paidTotal = min($paidTotal, $batchTotal);

        $response = DB::transaction(function () use ($draftItems, $companyId, $paidTotal) {
            $batchId = 'RIS-' . date('Ymd') . '-' . strtoupper(Str::random(4));
            $first   = null;
            $remainingPaid = $paidTotal;

            foreach ($draftItems as $item) {
                $bidhaa = $item->bidhaa;
                $beiKuuza = $item->bei_kuuza_draft;

                if (!$bidhaa && !empty($item->new_bidhaa)) {
                    $np = $item->new_bidhaa;
                    $bidhaa = Bidhaa::create([
                        'company_id'  => $companyId,
                        'jina'        => $np['jina'],
                        'aina'        => $np['aina'],
                        'kipimo'      => $np['kipimo'] ?? null,
                        'barcode'     => $np['barcode'] ?? null,
                        'idadi'       => 0,
                        'bei_nunua'   => $item->unit_cost,
                        'bei_kuuza'   => $beiKuuza ?? 0,
                        'bei_kiasi_cha_chaguo' => 'rejareja',
                        'expiry'      => $np['expiry'] ?? null,
                    ]);
                }
                if (!$bidhaa) continue;

                $paidItem = min((float) $item->bei, max(0.0, $remainingPaid));
                $remainingPaid -= $paidItem;
                $item->update([
                    'bidhaa_id'       => $bidhaa->id,
                    'new_bidhaa'      => null,
                    'bei_kuuza_draft' => null,
                    'status'          => 'final',
                    'batch_id'        => $batchId,
                    'draft_token'     => null,
                    'draft_owner_id'  => null,
                    'draft_updated_at'=> null,
                    'created_at'      => now(),
                    'hali_ya_malipo'     => $paidItem >= (float) $item->bei ? 'imekamilika' : ($paidItem > 0 ? 'nusu' : 'deni'),
                    'kiasi_kilicholipwa' => $paidItem,
                    'deni_lililobaki'    => max(0, (float) $item->bei - $paidItem),
                ]);

                if (!$first) $first = $item;

                $bidhaa->increment('idadi', $item->idadi);
                $bidhaa->bei_nunua = $item->unit_cost;
                if ($beiKuuza !== null) $bidhaa->bei_kuuza = $beiKuuza;
                $bidhaa->save();

                ActivityHelper::logPurchase($item, $bidhaa->jina, $item->bei);
            }

            return response()->json([
                'success'  => true,
                'message'  => 'Draft imekamilika!',
                'data'     => $first ? $this->payload($first->fresh(['bidhaa'])) : null,
                'batchId'  => $batchId,
            ]);
        });

        $this->notifyPurchaseCredit(
            $request,
            $draftItems->first()?->bidhaa?->branch_id,
            $draftItems->first()?->saplaya ?: 'Manunuzi',
            max(0, $batchTotal - $paidTotal)
        );

        return $response;
    }

    /* ─────────────────────────────────────────────────────
     | Helpers
     ───────────────────────────────────────────────────── */

    private function storeBatch(Request $request, $companyId, $userId)
    {
        $items = $request->input('items', []);
        if (empty($items)) return $this->err('Hakuna bidhaa.', 422);

        foreach ($items as $i => $item) {
            $n     = $i + 1;
            $isNew = !empty($item['is_new']);
            $qty   = (float) ($item['idadi'] ?? 0);
            $total = (float) ($item['bei_nunua'] ?? 0);
            $sell  = (float) ($item['bei_kuuza'] ?? 0);

            if (!$isNew && empty($item['bidhaa_id']))
                return $this->err("Bidhaa #{$n}: bidhaa haijachaguliwa", 422);
            if ($isNew && empty($item['new_bidhaa']['jina']))
                return $this->err("Bidhaa #{$n}: jina la bidhaa mpya linakosekana", 422);
            if ($qty <= 0 || $total <= 0)
                return $this->err("Bidhaa #{$n}: idadi au bei si sahihi", 422);
            if ($sell < $total / $qty)
                return $this->err("Bidhaa #{$n}: bei ya kuuza ni chini ya bei ya kununua", 422);
        }

        // Optional batch-level amount paid now (omit = paid in full).
        // Payments are applied to items in order; any remainder is supplier debt.
        $batchTotal = collect($items)->sum(fn ($item) => (float) ($item['bei_nunua'] ?? 0));
        $paidTotal = $request->exists('kiasi_kilicholipwa') && $request->kiasi_kilicholipwa !== null
            ? (float) $request->kiasi_kilicholipwa
            : $batchTotal;
        if ($paidTotal < 0 || $paidTotal > $batchTotal + 0.001) {
            return $this->err('Kiasi kilicholipwa hakiwezi kuzidi jumla ya manunuzi.', 422);
        }
        $paidTotal = min($paidTotal, $batchTotal);

        return DB::transaction(function () use ($items, $request, $companyId, $userId, $paidTotal, $batchTotal) {
            $remainingPaid = $paidTotal;
            $batchId = 'RIS-' . date('Ymd') . '-' . strtoupper(Str::random(4));
            $first   = null;

            foreach ($items as $item) {
                $isNew     = !empty($item['is_new']);
                $qty       = (float) $item['idadi'];
                $totalCost = (float) $item['bei_nunua'];
                $unitCost  = $qty > 0 ? $totalCost / $qty : 0;
                $sellPrice = (float) $item['bei_kuuza'];

                if ($isNew) {
                    $np = $item['new_bidhaa'];
                    $bidhaa = Bidhaa::where('company_id', $companyId)
                        ->where('jina', $np['jina'])
                        ->where('aina', $np['aina'])
                        ->first();
                    if (!$bidhaa) {
                        $bidhaa = Bidhaa::create([
                            'company_id' => $companyId,
                            'jina'       => $np['jina'],
                            'aina'       => $np['aina'],
                            'kipimo'     => $np['kipimo'] ?? null,
                            'barcode'    => $np['barcode'] ?? null,
                            'idadi'      => 0,
                            'bei_nunua'  => $unitCost,
                            'bei_kuuza'  => $sellPrice,
                            'bei_kiasi_cha_chaguo' => 'rejareja',
                            'expiry'     => $np['expiry'] ?? null,
                        ]);
                    }
                } else {
                    $bidhaa = Bidhaa::where('id', $item['bidhaa_id'])
                        ->where('company_id', $companyId)
                        ->firstOrFail();
                }

                $paidItem = min($totalCost, max(0.0, $remainingPaid));
                $remainingPaid -= $paidItem;
                $haliItem = $paidItem >= $totalCost ? 'imekamilika' : ($paidItem > 0 ? 'nusu' : 'deni');

                $m = Manunuzi::create([
                    'company_id'         => $companyId,
                    'batch_id'           => $batchId,
                    'bidhaa_id'          => $bidhaa->id,
                    'idadi'              => $qty,
                    'bei'                => $totalCost,
                    'unit_cost'          => $unitCost,
                    'expiry'             => $item['new_bidhaa']['expiry'] ?? null,
                    'saplaya'            => $request->saplaya,
                    'simu'               => $request->simu,
                    'mengineyo'          => $request->mengineyo,
                    'hali_ya_malipo'     => $haliItem,
                    'kiasi_kilicholipwa' => $paidItem,
                    'deni_lililobaki'    => max(0, $totalCost - $paidItem),
                    'created_by'         => $userId,
                    'status'             => 'final',
                ]);

                if (!$first) $first = $m;

                $bidhaa->increment('idadi', $qty);
                $bidhaa->bei_nunua = $unitCost;
                $bidhaa->bei_kuuza = $sellPrice;
                $bidhaa->save();

                ActivityHelper::logPurchase($m, $bidhaa->jina, $m->bei);
            }

            if ($request->filled('draft_token')) {
                Manunuzi::where('company_id', $companyId)
                    ->where('draft_owner_id', $userId)
                    ->where('status', 'draft')
                    ->where('draft_token', $request->draft_token)
                    ->delete();
            }

            $this->notifyPurchaseCredit(
                $request,
                $first?->bidhaa?->branch_id,
                $request->saplaya ?: ($first?->bidhaa?->jina ?? 'Manunuzi'),
                max(0, $batchTotal - $paidTotal)
            );

            return response()->json([
                'success' => true,
                'message' => 'Risiti imehifadhiwa!',
                'data'    => $first ? $this->payload($first->fresh(['bidhaa'])) : null,
                'batchId' => $batchId,
            ]);
        });
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/manunuzi/{id}/payment
     | Record a supplier payment against outstanding purchase debt.
     | Uses Manunuzi::recordPayment() — the same rule as the web.
     ───────────────────────────────────────────────────── */
    public function recordPayment(Request $request, $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) return $this->err403();

        $v = validator($request->all(), [
            'amount' => 'required|numeric|min:0.01',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        return DB::transaction(function () use ($request, $id, $companyId) {
            $m = Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->lockForUpdate()
                ->find($id);
            if (!$m) return $this->err('Manunuzi haipatikani.', 404);
            if ((float) $m->deni_lililobaki <= 0) {
                return $this->err('Manunuzi hii haina deni lililobaki.', 422);
            }
            if (!$m->recordPayment((float) $request->amount)) {
                return $this->err('Kiasi hakiwezi kuwa kikubwa kuliko deni lililobaki.', 422);
            }
            return response()->json([
                'success' => true,
                'message' => 'Malipo yamehifadhiwa!',
                'data' => $this->payload($m->fresh(['bidhaa'])),
            ]);
        });
    }

    private function payload(Manunuzi $m): array
    {
        return [
            'id'              => (int) $m->id,
            'batchId'         => $m->batch_id,
            'receiptNumber'   => $m->batch_id ?? $m->risiti_number,
            'productId'       => (int) $m->bidhaa_id,
            'productName'     => $m->bidhaa->jina ?? '',
            'productType'     => $m->bidhaa->aina ?? '',
            'productUnit'     => $m->bidhaa->kipimo ?? null,
            'quantity'        => (float) $m->idadi,
            'buyTotal'        => (float) $m->bei,
            'unitCost'        => (float) $m->unit_cost,
            'sellPrice'       => (float) ($m->bidhaa->bei_kuuza ?? 0),
            'expiry'          => $m->expiry,
            'supplier'        => $m->saplaya,
            'supplierPhone'   => $m->simu,
            'paymentStatus'   => $m->hali_ya_malipo,
            'paidAmount'      => (float) $m->kiasi_kilicholipwa,
            'remainingDebt'   => (float) $m->deni_lililobaki,
            'notes'           => $m->mengineyo,
            'createdBy'       => $m->created_by,
            'createdAt'       => $m->created_at?->toIso8601String(),
        ];
    }

    private function summary(int $companyId): array
    {
        $today = today();
        return [
            'todayPurchases' => (int) Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->whereBetween('created_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
                ->count(),
            'totalItems' => (float) Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->sum('idadi'),
            'totalCost' => (float) Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->sum('bei'),
            'todayCost' => (float) Manunuzi::where('company_id', $companyId)
                ->where('status', 'final')
                ->whereBetween('created_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
                ->sum('bei'),
        ];
    }

    private function meta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
            'from'         => $paginator->firstItem(),
            'to'           => $paginator->lastItem(),
        ];
    }

    private function notifyPurchaseCredit(Request $request, $branchId, ?string $supplierLabel, float $remainingDebt): void
    {
        if ($remainingDebt <= 0.001) {
            return;
        }

        $service = app(\App\Services\NotificationService::class);
        $service->send(
            $this->companyId($request),
            $branchId ? (int) $branchId : null,
            ['boss', 'mkubwa'],
            'purchase.credit',
            'Manunuzi ya mkopo',
            'Manunuzi ya ' . ($supplierLabel ?: 'bidhaa') . ' — deni Tsh ' . number_format($remainingDebt, 0),
            ['route' => '/home/purchases'],
            $service->actorRef($request->user()),
            'important'
        );
    }

    private function companyId(Request $request): ?int
    {
        return $request->user()?->company_id;
    }

    private function err403()
    {
        return response()->json([
            'success' => false,
            'message' => 'Akaunti yako haijaunganishwa na kampuni.',
        ], 403);
    }

    private function err(string $msg, int $code = 422)
    {
        return response()->json(['success' => false, 'message' => $msg], $code);
    }
}