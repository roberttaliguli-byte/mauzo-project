<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bidhaa;
use App\Models\BidhaaHistory;
use App\Models\Manunuzi;
use App\Services\ProductPurchaseRecorder;
use App\Models\Mauzo;
use App\Models\Madeni;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

class ProductsApiController extends Controller
{
    public function __construct(private ProductPurchaseRecorder $purchaseRecorder)
    {
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/bidhaa
     | List + search + filter + summary.
     ───────────────────────────────────────────────────── */
    public function index(Request $request)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $perPage = max(1, (int) $request->input('per_page', 20));
        $search  = trim((string) $request->input('search', ''));
        $filter  = $request->input('filter');

        $query = Bidhaa::where('company_id', $companyId);

        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $query->where(function ($q) use ($term) {
                $pattern = "%{$term}%";
                $q->where('jina', 'like', $pattern)
                  ->orWhere('aina', 'like', $pattern)
                  ->orWhere('kipimo', 'like', $pattern)
                  ->orWhere('barcode', 'like', $pattern);
            });
        }

        if ($filter === 'available') {
            $query->where('idadi', '>', 0);
        } elseif ($filter === 'low_stock') {
            $query->where('idadi', '>', 0)->where('idadi', '<', 10);
        } elseif ($filter === 'out_of_stock') {
            $query->where('idadi', '<=', 0);
        } elseif ($filter === 'expired') {
            $query->whereNotNull('expiry')->where('expiry', '<', now());
        }

        $paginator = $query->orderBy('jina')->orderBy('id')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => collect($paginator->items())
                ->map(fn ($p) => $this->payload($p))
                ->values(),
            'summary' => $this->summary($companyId),
            'meta'    => $this->meta($paginator),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/bidhaa/{id}
     | Single product + history (for the Taarifa tab).
     ───────────────────────────────────────────────────── */
    public function show(Request $request, $id)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $product = Bidhaa::where('company_id', $companyId)->find($id);
        if (!$product) return $this->err('Bidhaa haipatikani.', 404);

        return response()->json([
            'success' => true,
            'data'    => $this->payload($product),
            'history' => $this->history($companyId, $id),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/bidhaa
     | Create product (with optional image upload).
     ───────────────────────────────────────────────────── */
    public function store(Request $request)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $v = validator($request->all(), [
            'jina'           => 'required|string|max:255',
            'aina'           => 'required|string|max:255',
            'kipimo'         => 'nullable|string|max:100',
            'idadi'          => 'required|numeric|min:0',
            'bei_nunua'      => 'required|numeric|min:0',
            'bei_kuuza'      => 'required|numeric|min:0',
            'bei_uzo_jumla'  => 'nullable|numeric|min:0',
            'bei_kiasi_cha_chaguo' => 'nullable|in:rejareja,jumla',
            'expiry'         => 'nullable|date',
            'barcode'        => 'nullable|string|max:100',
            'image'          => 'nullable|image|max:10240',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        if ((float) $request->bei_nunua > (float) $request->bei_kuuza) {
            return $this->err('Bei ya kununua haiwezi kuwa kubwa kuliko bei ya kuuza.', 422);
        }

        $path = null;
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
        }

        $product = Bidhaa::create([
            'company_id'   => $companyId,
            'jina'         => $request->jina,
            'aina'         => $request->aina,
            'kipimo'       => $request->kipimo,
            'idadi'        => $request->idadi,
            'bei_nunua'    => $request->bei_nunua,
            'bei_kuuza'    => $request->bei_kuuza,
            'bei_uzo_jumla'=> $request->bei_uzo_jumla,
            'bei_kiasi_cha_chaguo' => $request->bei_kiasi_cha_chaguo ?? 'rejareja',
            'expiry'       => $request->expiry,
            'barcode'      => $request->barcode,
            'image_path'   => $path,
        ]);

        // First-time entry is also a purchase, so its cost is visible in manunuzi.
        $this->purchaseRecorder->recordForNewProduct($product, $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => 'Bidhaa imehifadhiwa!',
            'data'    => $this->payload($product),
        ], 201);
    }

    /* ─────────────────────────────────────────────────────
     | PUT /api/bidhaa/{id}
     ───────────────────────────────────────────────────── */
    public function update(Request $request, $id)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();
        if (!$this->canManageProducts($request)) {
            return $this->err('Huna ruhusa ya kubadiliza bidhaa.', 403);
        }

        $product = Bidhaa::where('company_id', $companyId)->find($id);
        if (!$product) return $this->err('Bidhaa haipatikani.', 404);

        $v = validator($request->all(), [
            'jina'      => 'required|string|max:255',
            'aina'      => 'required|string|max:255',
            'idadi'     => 'required|numeric|min:0',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0',
            'image'     => 'nullable|image|max:10240',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        if ($request->hasFile('image')) {
            if ($product->image_path) {
                Storage::disk('public')->delete($product->image_path);
            }
            $product->image_path = $request->file('image')->store('products', 'public');
        }

        $product->fill($request->only([
            'jina', 'aina', 'kipimo', 'idadi', 'bei_nunua', 'bei_kuuza',
            'bei_uzo_jumla', 'bei_kiasi_cha_chaguo', 'expiry', 'barcode',
        ]));
        $product->save();

        return response()->json([
            'success' => true,
            'message' => 'Bidhaa imebadilishwa!',
            'data'    => $this->payload($product),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/bidhaa/{id}/sales-summary
     | Total amount of sales (jumla) recorded for a product.
     ───────────────────────────────────────────────────── */
    public function salesSummary(Request $request, $id)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $product = Bidhaa::where('company_id', $companyId)->find($id);
        if (!$product) return $this->err('Bidhaa haipatikani.', 404);

        $salesCount = (int) $product->salesCount();
        $salesTotal = (float) $product->totalSales();

        return response()->json([
            'success' => true,
            'data'    => [
                'id'          => (int) $product->id,
                'name'        => $product->jina,
                'sales_count' => $salesCount,
                'sales_total' => $salesTotal,
                'total_sales' => $salesTotal,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | DELETE /api/bidhaa/{id}
     ───────────────────────────────────────────────────── */
    public function destroy(Request $request, $id)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();
        if (!$this->canManageProducts($request)) {
            return $this->err('Huna ruhusa ya kufuta bidhaa.', 403);
        }

        $product = Bidhaa::where('company_id', $companyId)->find($id);
        if (!$product) return $this->err('Bidhaa haipatikani.', 404);

        // Before deleting, resolve the total amount of sales recorded for this product.
        $salesCount = (int) $product->salesCount();
        $salesTotal = (float) $product->totalSales();

        if ($product->image_path) {
            Storage::disk('public')->delete($product->image_path);
        }
        $product->delete();

        return response()->json([
            'success' => true,
            'message' => 'Bidhaa imefutwa!',
            'sales' => [
                'count' => $salesCount,
                'total' => $salesTotal,
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/bidhaa/upload-excel
     | CSV/Excel batch upsert.
     ───────────────────────────────────────────────────── */
public function uploadExcel(Request $request)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        $dryRun = $request->boolean('dry_run', false);
        $rows = $this->parseExcel($request->file('file'));

        $created = 0;
        $updated = 0;
        $failed  = 0;
        $skipped = 0;
        $errors  = [];
        $preview = [];
        $purchaseLines = [];
        $seenKeys = [];
        $seenBarcodes = [];

        $fail = function (int $line, string $msg, array $row = []) use (&$failed, &$errors, &$preview, $dryRun) {
            $failed++;
            $errors[] = "Mstari {$line}: {$msg}";
            if ($dryRun && count($preview) < 200) {
                $preview[] = [
                    'line' => $line, 'status' => 'error', 'message' => $msg,
                    'jina' => $row['jina'] ?? '', 'aina' => $row['aina'] ?? '',
                    'kipimo' => $row['kipimo'] ?? '', 'idadi' => $row['idadi'] ?? '',
                    'bei_nunua' => $row['bei_nunua'] ?? '', 'bei_kuuza' => $row['bei_kuuza'] ?? '',
                ];
            }
        };

        $process = function () use ($rows, $companyId, $dryRun, &$created, &$updated, &$skipped, &$purchaseLines, &$preview, &$seenKeys, &$seenBarcodes, $fail) {
            foreach ($rows as $i => $row) {
                $line = $i + 2;

                $allEmpty = true;
                foreach ($row as $v) {
                    if ($v !== null && trim((string) $v) !== '') { $allEmpty = false; break; }
                }
                if ($allEmpty) { $skipped++; continue; }

                $nama   = trim((string) ($row['jina'] ?? ''));
                $aina   = trim((string) ($row['aina'] ?? ''));
                $kipimo = trim((string) ($row['kipimo'] ?? ''));
                $idadiRaw = $row['idadi'] ?? '';
                $idadi  = ($idadiRaw === '' || $idadiRaw === null) ? 0.0 : (float) $idadiRaw;
                $buyRaw  = $row['bei_nunua'] ?? '';
                $sellRaw = $row['bei_kuuza'] ?? '';
                $jumlaRaw = $row['bei_uzo_jumla'] ?? '';
                $barcode = trim((string) ($row['barcode'] ?? ''));

                if ($nama === '') { $fail($line, 'Jina la bidhaa linakosekana', $row); continue; }
                if ($aina === '') { $fail($line, 'Aina ya bidhaa inakosekana', $row); continue; }
                if (!is_numeric($idadiRaw === '' ? 0 : $idadiRaw) || $idadi < 0) {
                    $fail($line, "Idadi '{$idadiRaw}' si sahihi", $row); continue;
                }
                if ($buyRaw === '' || $buyRaw === null || !is_numeric($buyRaw) || (float) $buyRaw < 0) {
                    $fail($line, 'Bei ya kununua inakosekana au si sahihi', $row); continue;
                }
                if ($sellRaw === '' || $sellRaw === null || !is_numeric($sellRaw) || (float) $sellRaw < 0) {
                    $fail($line, 'Bei ya rejareja inakosekana au si sahihi', $row); continue;
                }
                $buy = (float) $buyRaw;
                $sell = (float) $sellRaw;
                if ($sell < $buy) {
                    $fail($line, 'Bei rejareja haiwezi kuwa chini ya bei nunua', $row); continue;
                }
                $jumla = null;
                if ($jumlaRaw !== '' && $jumlaRaw !== null && is_numeric($jumlaRaw)) {
                    if ((float) $jumlaRaw < $buy) {
                        $fail($line, 'Bei jumla haiwezi kuwa chini ya bei nunua', $row); continue;
                    }
                    if ((float) $jumlaRaw >= $sell) {
                        $fail($line, 'Bei jumla inapaswa kuwa chini ya bei rejareja', $row); continue;
                    }
                    $jumla = (float) $jumlaRaw;
                }

                $expiryRaw = $row['expiry'] ?? '';
                $expiry = null;
                if ($expiryRaw !== '' && $expiryRaw !== null
                    && !in_array(strtolower(trim((string) $expiryRaw)), ['n/a', 'na'], true)) {
                    $expiry = $this->parseExcelDate($expiryRaw);
                    if ($expiry === null) {
                        $fail($line, "Tarehe ya expiry '{$expiryRaw}' si sahihi", $row); continue;
                    }
                }

                if ($barcode !== '' && isset($seenBarcodes[$barcode])) {
                    $fail($line, "Barcode '{$barcode}' inarudiwa kwenye faili hili", $row); continue;
                }

                // Upsert key mirrors the web importer: company + jina + aina + kipimo.
                $key = Str::lower($nama) . '|' . Str::lower($aina) . '|' . Str::lower($kipimo);
                $qi = Bidhaa::where('company_id', $companyId)->where('jina', $nama)->where('aina', $aina);
                if ($kipimo !== '') {
                    $qi->where('kipimo', $kipimo);
                } else {
                    $qi->where(fn ($q) => $q->whereNull('kipimo')->orWhere('kipimo', ''));
                }
                $existing = $qi->first();
                $isUpdate = $existing !== null || isset($seenKeys[$key]);

                if ($barcode !== '') {
                    $dup = Bidhaa::where('barcode', $barcode)->where('company_id', $companyId)
                        ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                        ->exists();
                    if ($dup) {
                        $fail($line, "Barcode '{$barcode}' tayari ipo", $row); continue;
                    }
                    $seenBarcodes[$barcode] = true;
                }
                $seenKeys[$key] = true;

                if ($dryRun) {
                    if ($isUpdate) { $updated++; } else { $created++; }
                    if (count($preview) < 200) {
                        $preview[] = [
                            'line' => $line, 'status' => $isUpdate ? 'update' : 'create', 'message' => '',
                            'jina' => $nama, 'aina' => $aina, 'kipimo' => $kipimo,
                            'idadi' => $idadi, 'bei_nunua' => $buy, 'bei_kuuza' => $sell,
                        ];
                    }
                    continue;
                }

                if ($existing) {
                    $oldIdadi = (float) $existing->idadi;
                    $updateData = [
                        'idadi' => $idadi,
                        'bei_nunua' => $buy,
                        'bei_kuuza' => $sell,
                        'bei_uzo_jumla' => $jumla,
                    ];
                    if ($expiry !== null) $updateData['expiry'] = $expiry;
                    if ($barcode !== '') $updateData['barcode'] = $barcode;
                    $existing->update($updateData);
                    $updated++;

                    // The file replaces the stock level: only the increase
                    // counts as a newly purchased amount (web rule).
                    $increase = round($idadi - $oldIdadi, 2);
                    if ($increase > 0) {
                        $purchaseLines[] = [
                            'bidhaa_id' => $existing->id,
                            'jina' => $existing->jina, 'aina' => $existing->aina,
                            'kipimo' => $existing->kipimo, 'idadi' => $increase,
                            'bei_nunua' => $buy, 'bei_kuuza' => $sell,
                            'expiry' => $expiry, 'hali' => 'iliyopo',
                        ];
                    }
                } else {
                    $product = Bidhaa::create([
                        'company_id' => $companyId,
                        'jina' => $nama, 'aina' => $aina,
                        'kipimo' => $kipimo !== '' ? $kipimo : null,
                        'idadi' => $idadi, 'bei_nunua' => $buy, 'bei_kuuza' => $sell,
                        'bei_uzo_jumla' => $jumla,
                        'bei_kiasi_cha_chaguo' => 'rejareja',
                        'expiry' => $expiry,
                        'barcode' => $barcode !== '' ? $barcode : null,
                    ]);
                    $created++;
                    $purchaseLines[] = [
                        'bidhaa_id' => $product->id,
                        'jina' => $product->jina, 'aina' => $product->aina,
                        'kipimo' => $product->kipimo, 'idadi' => $idadi,
                        'bei_nunua' => $buy, 'bei_kuuza' => $sell,
                        'expiry' => $expiry, 'hali' => 'mpya',
                    ];
                }
            }
        };

        if ($dryRun) {
            $process();
            return response()->json([
                'success' => !($failed > 0 && ($created + $updated) === 0),
                'dry_run' => true,
                'message' => "Hakiki: $created mpya, $updated zitaosasishwa, $failed zenye hitilafu",
                'created' => $created, 'updated' => $updated, 'failed' => $failed,
                'skipped' => $skipped, 'total' => count($rows),
                'errors' => array_slice($errors, 0, 50),
                'preview' => $preview,
            ]);
        }

        $manunuzi = null;
        DB::beginTransaction();
        try {
            $process();
            // The whole upload is recorded as ONE manunuzi row (web rule).
            $manunuzi = $this->purchaseRecorder->recordExcelImport(
                $purchaseLines, $companyId, $request->user()?->id
            );
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->err('Hitilafu katika upakiaji: ' . $e->getMessage(), 500);
        }

        return response()->json([
            'success' => !($failed > 0 && ($created + $updated) === 0),
            'message' => "Imepakiwa: $created mpya, $updated zilizosasishwa, $failed zilizoshindikana",
            'created' => $created, 'updated' => $updated, 'failed' => $failed,
            'skipped' => $skipped, 'total' => count($rows),
            'manunuzi' => [
                'risiti_number' => $manunuzi?->risiti_number,
                'id' => $manunuzi?->id,
                'bei' => $manunuzi?->bei,
                'bidhaa_count' => $manunuzi ? count($manunuzi->new_bidhaa ?? []) : 0,
            ],
            'errors' => array_slice($errors, 0, 50),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | PATCH /api/bidhaa/{id}/quick-update
     | Partial update mirroring web BidhaaController@quickUpdateProduct
     | (prices/names/etc.; stock changes are recorded in the history
     | ledger via the model hook with source "Quick Update").
     ───────────────────────────────────────────────────── */
    public function quickUpdate(Request $request, $id)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();
        if (!$this->canManageProducts($request)) {
            return $this->err('Huna ruhusa ya kubadiliza bidhaa.', 403);
        }

        $product = Bidhaa::where('company_id', $companyId)->find($id);
        if (!$product) return $this->err('Bidhaa haipatikani.', 404);

        $v = validator($request->all(), [
            'jina' => 'sometimes|required|string|max:255',
            'aina' => 'sometimes|required|string|max:255',
            'kipimo' => 'sometimes|nullable|string|max:100',
            'idadi' => 'sometimes|nullable|numeric|min:0|max:99999999',
            'bei_nunua' => 'sometimes|numeric|min:0',
            'bei_kuuza' => 'sometimes|numeric|min:0',
            'bei_uzo_jumla' => 'sometimes|nullable|numeric|min:0',
            'barcode' => 'sometimes|nullable|string|max:100',
            'expiry' => 'sometimes|nullable|date',
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $v->errors(),
                'message' => $v->errors()->first(),
            ], 422);
        }

        $buy = $request->exists('bei_nunua') ? (float) $request->bei_nunua : (float) $product->bei_nunua;
        $sell = $request->exists('bei_kuuza') ? (float) $request->bei_kuuza : (float) $product->bei_kuuza;
        if ($sell < $buy) {
            return $this->err('Bei ya kuuza haiwezi kuwa chini ya bei ya kununua.', 422);
        }
        if ($request->exists('bei_uzo_jumla') && $request->bei_uzo_jumla !== null && $request->bei_uzo_jumla !== '') {
            $jumla = (float) $request->bei_uzo_jumla;
            if ($jumla < $buy) return $this->err('Bei jumla haiwezi kuwa chini ya bei nunua.', 422);
            if ($jumla >= $sell) return $this->err('Bei jumla inapaswa kuwa chini ya bei rejareja.', 422);
        }
        $barcode = $request->exists('barcode') ? trim((string) $request->barcode) : null;
        if ($barcode !== null && $barcode !== '') {
            $dup = Bidhaa::where('barcode', $barcode)->where('company_id', $companyId)
                ->where('id', '!=', $product->id)->exists();
            if ($dup) return $this->err("Barcode '{$barcode}' tayari ipo.", 422);
        }

        $update = [];
        foreach (['jina', 'aina', 'kipimo', 'idadi', 'bei_nunua', 'bei_kuuza', 'bei_uzo_jumla', 'expiry'] as $f) {
            if ($request->exists($f)) $update[$f] = $request->input($f);
        }
        if (array_key_exists('kipimo', $update) && trim((string) $update['kipimo']) === '') {
            $update['kipimo'] = null;
        }
        if ($request->exists('barcode')) {
            $update['barcode'] = $barcode === '' ? null : $barcode;
        }

        $user = $request->user();
        $actorName = $user->name ?? $user->jina ?? $user->username ?? $user->email ?? 'System';
        Bidhaa::setHistoryContext([
            'source' => 'Quick Update',
            'actor' => ['id' => $user->id, 'name' => $actorName, 'guard' => 'api'],
        ]);
        try {
            $product->update($update);
        } finally {
            Bidhaa::clearHistoryContext();
        }

        return response()->json([
            'success' => true,
            'message' => 'Bidhaa imebadilishwa!',
            'data' => $this->payload($product->fresh()),
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/bidhaa/import-template
     | Same columns/samples as the web downloadSample template.
     ───────────────────────────────────────────────────── */
    public function importTemplate(Request $request)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sampuli');
        $headers = ['Jina la Bidhaa', 'Aina', 'Kipimo', 'Idadi', 'Bei Nunua (TZS)', 'Bei Rejareja (TZS)', 'Bei Jumla (TZS)', 'Expiry Date', 'Barcode'];
        foreach ($headers as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $h);
        }
        $samples = [
            ['Soda', 'Vinywaji', '500ml', 100, 600, 1000, 800, '2025-12-31', '123456789'],
            ['Unga', 'Chakula', '2kg', 50.5, 2500, 3500, 3000, '2026-06-30', ''],
            ['Maziwa', 'Vinywaji', '1L', 75, 1800, 2200, 1900, '2025-10-15', '987654321'],
        ];
        foreach ($samples as $r => $row) {
            foreach ($row as $c => $val) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1);
                $sheet->setCellValue($col . ($r + 2), $val);
            }
        }
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mauzo_template_') . '.xlsx';
        (new XlsxWriter($spreadsheet))->save($tmp);

        return response()->download($tmp, 'sampuli_bidhaa_' . date('Y-m-d') . '.xlsx')->deleteFileAfterSend(true);
    }

    /* ─────────────────────────────────────────────────────
     | GET /api/bidhaa/catalogue-link
     | Authorized public showcase link for sharing (QR/link).
     ───────────────────────────────────────────────────── */
    public function catalogueLink(Request $request)
    {
        $companyId = $request->user()?->company_id;
        if (!$companyId) return $this->err403();

        return response()->json([
            'success' => true,
            'data' => [
                'shop_id' => (int) $companyId,
                'shop_url' => url('/shop/' . $companyId),
            ],
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | Helpers
     ───────────────────────────────────────────────────── */
    private function payload(Bidhaa $p): array
    {
        return [
            'id'             => (int) $p->id,
            'name'           => $p->jina,
            'category'       => $p->aina,
            'unit'           => $p->kipimo,
            'stock'          => (float) $p->idadi,
            'sellingPrice'   => (float) $p->bei_kuuza,
            'wholesalePrice' => $p->bei_uzo_jumla !== null ? (float) $p->bei_uzo_jumla : null,
            'priceMode'      => $p->bei_kiasi_cha_chaguo,
            'purchasePrice'  => (float) $p->bei_nunua,
            'expiry'         => $p->expiry,
            'barcode'        => $p->barcode,
            // No separate SKU column exists; barcode is the product code.
            'sku'            => $p->barcode,
            'branch_id'      => $p->branch_id !== null ? (int) $p->branch_id : null,
            'stockStatus'    => $p->idadi <= 0 ? 'out_of_stock'
                              : ($p->idadi < 10 ? 'low_stock' : 'in_stock'),
            'isExpired'      => $p->expiry && strtotime($p->expiry) < time(),
            'hasImage'       => (bool) $p->image_path,
            'imageUrl'       => $p->image_path
                ? Storage::disk('public')->url($p->image_path)
                : null,
        ];
    }

    private function summary(int $companyId): array
    {
        $today = now()->startOfDay();
        $base = Bidhaa::where('company_id', $companyId);

        return [
            'total'      => (clone $base)->count(),
            'inStock'    => (clone $base)->where('idadi', '>', 0)->count(),
            'lowStock'   => (clone $base)->where('idadi', '>', 0)->where('idadi', '<', 10)->count(),
            'outOfStock' => (clone $base)->where('idadi', '<=', 0)->count(),
            'expired'    => (clone $base)->whereNotNull('expiry')->where('expiry', '<', now())->count(),
        ];
    }

    private function history(int $companyId, int $productId): array
    {
        // All product changes are recorded in one ledger by the Bidhaa model hooks,
        // so edits, quick updates, stock taking and deletions are visible here too.
        $types = [
            'ingizo' => 'purchase', 'manunuzi' => 'purchase',
            'mauzo' => 'sale', 'kopesha' => 'debt',
            'marekebisho' => 'edit', 'stoku' => 'stocktake', 'kufutwa' => 'delete',
        ];

        return BidhaaHistory::where('company_id', $companyId)
            ->where('bidhaa_id', $productId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($h) => [
                'type' => $types[$h->aina_ya_shughuli] ?? 'edit',
                'date' => $h->created_at?->toIso8601String(),
                'quantity' => (float) ($h->idadi_iliyoingizwa > 0 ? $h->idadi_iliyoingizwa : $h->idadi_iliyouzwa),
                'balance' => (float) $h->idadi_iliyobaki,
                'amount' => 0,
                'note' => trim(($h->maelezo ?? '') . ' ' . ($h->chanzo ? '(' . $h->chanzo . ')' : '')),
                'user' => $h->mtumiaji_jina ?: 'Mfumo',
            ])
            ->toArray();
    }

/**
     * Parse an Excel/CSV file into canonical rows.
     * Canonical keys: jina, aina, kipimo, idadi, bei_nunua, bei_kuuza,
     * bei_uzo_jumla, expiry, barcode. Header aliases mirror the web
     * importer (BidhaaController::getExcelValue list).
     */
    private function parseExcel($file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());

        if ($ext === 'csv') {
            $rows = [];
            $handle = fopen($file->getRealPath(), 'r');
            if (!$handle) return [];
            $header = fgetcsv($handle);
            if (!$header) { fclose($handle); return []; }
            $keys = array_map(fn ($h) => $this->normalizeImportHeader($h), $header);
            while (($data = fgetcsv($handle)) !== false) {
                $row = [];
                foreach ($keys as $i => $key) {
                    $val = $data[$i] ?? null;
                    $row[$key] = is_string($val) ? trim($val) : $val;
                }
                if (collect($row)->contains(fn ($v) => $v !== null && trim((string) $v) !== '')) {
                    $rows[] = $row;
                }
            }
            fclose($handle);
            return $rows;
        }

        if (in_array($ext, ['xlsx', 'xls'], true)) {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = $sheet->getHighestRow();
            $highestCol = $sheet->getHighestColumn();
            $colCount = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);

            $keys = [];
            for ($c = 1; $c <= $colCount; $c++) {
                $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                $keys[$c] = $this->normalizeImportHeader($sheet->getCell($letter . '1')->getValue());
            }

            $rows = [];
            for ($r = 2; $r <= $highestRow; $r++) {
                $row = [];
                $hasData = false;
                for ($c = 1; $c <= $colCount; $c++) {
                    $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                    $cell = $sheet->getCell($letter . $r);
                    $val = $cell->getValue();
                    if ($val instanceof \DateTimeInterface) {
                        $val = $val->format('Y-m-d');
                    } elseif ($val instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                        $val = $val->getPlainText();
                    }
                    if (is_string($val)) $val = trim($val);
                    if ($val !== null && $val !== '') $hasData = true;
                    $row[$keys[$c]] = $val;
                }
                if ($hasData) $rows[] = $row;
            }
            $spreadsheet->disconnectWorksheets();
            return $rows;
        }

        abort(422, 'Aina ya faili hairuhusiwi. Tumia XLSX, XLS au CSV.');
    }

    private function normalizeImportHeader($header): string
    {
        $key = strtolower(trim((string) $header));
        $clean = preg_replace('/[^a-z0-9]/', '', $key);
        if (str_contains($clean, 'jumla')) return 'bei_uzo_jumla';
        if (str_contains($clean, 'nunua') || $clean === 'bei' || str_contains($clean, 'buy')) return 'bei_nunua';
        if (str_contains($clean, 'rejareja') || str_contains($clean, 'kuuza') || str_contains($clean, 'sell')) return 'bei_kuuza';
        if (str_contains($clean, 'jina')) return 'jina';
        if (str_contains($clean, 'aina')) return 'aina';
        if (str_contains($clean, 'kipimo')) return 'kipimo';
        if (str_contains($clean, 'idadi') || $clean === 'qty' || str_contains($clean, 'quantity')) return 'idadi';
        if (str_contains($clean, 'expiry') || str_contains($clean, 'muda')) return 'expiry';
        if (str_contains($clean, 'barcode')) return 'barcode';
        return str_replace(' ', '_', $key) ?: 'col';
    }

    private function parseExcelDate($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $s = trim((string) $value);
        if ($s === '') return null;
        if (is_numeric($s) && (float) $s >= 10000 && (float) $s <= 90000) {
            // Excel serial date.
            $unix = ((float) $s - 25569) * 86400;
            return gmdate('Y-m-d', (int) $unix);
        }
        $s = preg_split('/[\s,]+/', $s)[0];
        foreach (['Y-m-d', 'Y/m/d', 'd/m/Y', 'd-m-Y', 'm/d/Y', 'm-d-Y', 'Y.m.d', 'd.m.Y', 'Ymd', 'd.m.y', 'd/m/y'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $s);
            if ($dt && $dt->format($fmt) === $s) return $dt->format('Y-m-d');
        }
        $ts = strtotime($s);
        return $ts === false ? null : date('Y-m-d', $ts);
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

    /**
     * Bosses/admins and employees with uwezo 'mkubwa' may add, edit or delete
     * products. An employee with uwezo 'mdogo' is read-only on this endpoint.
     */
    private function canManageProducts(Request $request): bool
    {
        $user = $request->user();
        if (!$user) return false;

        $role = strtolower((string) ($user->role ?? ''));
        if ($role === 'boss' || $role === 'admin') return true;

        // Wafanyakazi carry `uwezo`; a normal User does not.
        return isset($user->uwezo)
            && strtolower((string) $user->uwezo) === 'mkubwa';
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