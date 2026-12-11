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

        // Use PhpSpreadsheet (or Laravel Excel) to parse; simplified here.
        $rows = $this->parseExcel($request->file('file'));

        $created = 0;
        $updated = 0;
        $failed  = 0;
        $errors  = [];
        $purchaseLines = [];

        DB::beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                $nama = trim((string) ($row['jina'] ?? ''));
                $aina = trim((string) ($row['aina'] ?? ''));
                if ($nama === '' || $aina === '') {
                    $failed++;
                    $errors[] = 'Mstari ' . ($i + 2) . ': jina au aina missing';
                    continue;
                }
                $existing = Bidhaa::where('company_id', $companyId)
                    ->where('jina', $nama)
                    ->where('aina', $aina)
                    ->first();

                $data = [
                    'company_id' => $companyId,
                    'jina'       => $nama,
                    'aina'       => $aina,
                    'kipimo'     => $row['kipimo'] ?? null,
                    'idadi'      => (float) ($row['idadi'] ?? 0),
                    'bei_nunua'  => (float) ($row['bei_nunua'] ?? 0),
                    'bei_kuuza'  => (float) ($row['bei_kuuza'] ?? 0),
                    'bei_uzo_jumla' => isset($row['bei_uzo_jumla']) && $row['bei_uzo_jumla'] !== ''
                        ? (float) $row['bei_uzo_jumla'] : null,
                    'expiry'     => $row['expiry'] ?? null,
                    'barcode'    => $row['barcode'] ?? null,
                ];

                if ($existing) {
                    $oldIdadi = (float) $existing->idadi;
                    $existing->update($data);
                    $updated++;

                    // Only a stock increase counts as a new purchase/cost.
                    $increase = round((float) ($data['idadi'] ?? 0) - $oldIdadi, 2);
                    if ($increase > 0) {
                        $purchaseLines[] = [
                            'bidhaa_id' => $existing->id,
                            'jina' => $existing->jina,
                            'aina' => $existing->aina,
                            'kipimo' => $existing->kipimo,
                            'idadi' => $increase,
                            'bei_nunua' => (float) $data['bei_nunua'],
                            'bei_kuuza' => (float) $data['bei_kuuza'],
                            'expiry' => $data['expiry'] ?? null,
                            'hali' => 'iliyopo',
                        ];
                    }
                } else {
                    $product = Bidhaa::create($data);
                    $created++;

                    $purchaseLines[] = [
                        'bidhaa_id' => $product->id,
                        'jina' => $product->jina,
                        'aina' => $product->aina,
                        'kipimo' => $product->kipimo,
                        'idadi' => (float) $data['idadi'],
                        'bei_nunua' => (float) $data['bei_nunua'],
                        'bei_kuuza' => (float) $data['bei_kuuza'],
                        'expiry' => $data['expiry'] ?? null,
                        'hali' => 'mpya',
                    ];
                }
            }

            // The whole upload is recorded as ONE manunuzi row.
            $manunuzi = $this->purchaseRecorder->recordExcelImport(
                $purchaseLines,
                $companyId,
                $request->user()?->id
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->err('Hitilafu katika upakiaji: ' . $e->getMessage(), 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Imepakiwa: $created mpya, $updated zilizosasishwa, $failed zilizoshindikana",
            'created' => $created,
            'updated' => $updated,
            'failed'  => $failed,
            'manunuzi' => [
                'risiti_number' => $manunuzi?->risiti_number,
                'id' => $manunuzi?->id,
                'bei' => $manunuzi?->bei,
                'bidhaa_count' => $manunuzi ? count($manunuzi->new_bidhaa ?? []) : 0,
            ],
            'errors'  => array_slice($errors, 0, 20),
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
     * Parse an Excel/CSV file into rows.
     * Requires `maatwebsite/excel` or `phpoffice/phpspreadsheet`.
     * Adjust to whatever you already have installed.
     */
    private function parseExcel($file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'csv') {
            $rows = [];
            $handle = fopen($file->getRealPath(), 'r');
            $header = fgetcsv($handle);
            if (!$header) return [];
            while (($data = fgetcsv($handle)) !== false) {
                $row = [];
                foreach ($header as $i => $key) {
                    $row[strtolower(str_replace(' ', '_', $key))] = $data[$i] ?? null;
                }
                $rows[] = $row;
            }
            fclose($handle);
            return $rows;
        }
        // Excel handled by maatwebsite/excel if installed — placeholder
        abort(422, 'CSV pekee kwa sasa. Sakinisha maatwebsite/excel kwa XLSX.');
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