<?php

namespace App\Http\Controllers;

use App\Models\Bidhaa;
use App\Models\BidhaaHistory;
use App\Models\Manunuzi;
use App\Services\ProductPurchaseRecorder;
use App\Models\Mauzo;
use App\Models\Madeni;
use App\Models\Marejesho;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class BidhaaController extends Controller
{
    public function __construct(private ProductPurchaseRecorder $purchaseRecorder)
    {
    }

    private function getCurrentUser()
    {
        $user = Auth::guard('web')->user();
        if (!$user) {
            $user = Auth::guard('mfanyakazi')->user();
        }
        return $user;
    }
    
    private function getCompanyId()
    {
        $user = $this->getCurrentUser();
        if (!$user) {
            abort(403, 'Unauthorized - Please login');
        }
        return $user->company_id;
    }
    
    private function isBoss()
    {
        return Auth::guard('web')->check();
    }

    private function canViewPurchasePrice()
    {
        if (Auth::guard('web')->check()) {
            return true;
        }

        $employee = Auth::guard('mfanyakazi')->user();

        if (!$employee) {
            return false;
        }

        $uwezo = strtolower(trim($employee->uwezo ?? ''));
        
        return in_array($uwezo, ['mkubwa']);
    }

    private function canEditDelete()
    {
        if (Auth::guard('web')->check()) {
            return true;
        }

        $employee = Auth::guard('mfanyakazi')->user();

        if (!$employee) {
            return false;
        }

        $uwezo = strtolower(trim($employee->uwezo ?? ''));
        
        return in_array($uwezo, ['mkubwa']);
    }

private function processAndStoreImage($image)
{
    $validator = Validator::make(['image' => $image], [
        'image' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:10240'
    ]);

    if ($validator->fails()) {
        throw new \Exception('Picha si sahihi: ' . $validator->errors()->first());
    }

    try {
        $originalSize = $image->getSize();
        $needCompression = $originalSize > 2 * 1024 * 1024;
        
        // Create image instance
        $manager = new ImageManager(new Driver());
        $img = $manager->read($image->getPathname());
        
        $quality = 85;
        $maxWidth = 1200;
        $maxHeight = 1200;
        
        if ($needCompression) {
            if ($originalSize > 5 * 1024 * 1024) {
                $quality = 60;
                $maxWidth = 800;
                $maxHeight = 800;
            } elseif ($originalSize > 3 * 1024 * 1024) {
                $quality = 70;
                $maxWidth = 1000;
                $maxHeight = 1000;
            }
        }
        
        if ($img->width() > $maxWidth || $img->height() > $maxHeight) {
            $img->scaleDown($maxWidth, $maxHeight);
        }
        
        $extension = $image->getClientOriginalExtension();
        $filename = 'products/' . uniqid() . '_' . time() . '.' . $extension;
        
        // Save with compression
        $img->toJpeg($quality)->save(storage_path('app/public/' . $filename));
        
        $finalSize = Storage::disk('public')->size($filename);
        
        return [
            'path' => $filename,
            'mime_type' => $image->getMimeType(),
            'size' => $finalSize,
            'original_size' => $originalSize,
            'compressed' => $needCompression
        ];
        
    } catch (\Exception $e) {
        \Log::error('Image error: ' . $e->getMessage());
        // Fallback: store original
        $filename = 'products/' . uniqid() . '_' . time() . '.' . $image->getClientOriginalExtension();
        Storage::disk('public')->putFileAs('products', $image, basename($filename));
        
        return [
            'path' => $filename,
            'mime_type' => $image->getMimeType(),
            'size' => $image->getSize(),
            'original_size' => $image->getSize(),
            'compressed' => false
        ];
    }
}

    public function index(Request $request)
    {
        $companyId = $this->getCompanyId();
        $perPage = (int) $request->input('per_page', 25);
        if ($perPage < 1) {
            $perPage = 25;
        }
        $isBoss = $this->isBoss();
        $sort = $request->input('sort', '');

        $query = Bidhaa::active()->where('company_id', $companyId);

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('jina', 'LIKE', "%{$search}%")
                  ->orWhere('aina', 'LIKE', "%{$search}%")
                  ->orWhere('barcode', 'LIKE', "%{$search}%")
                  ->orWhere('kipimo', 'LIKE', "%{$search}%");
            });
        }

        if ($request->has('filter')) {
            switch ($request->filter) {
                case 'available':
                    $query->where('idadi', '>', 0);
                    break;
                case 'low_stock':
                    $query->where('idadi', '<', 10)->where('idadi', '>', 0);
                    break;
                case 'expired':
                    $query->where('expiry', '<', now());
                    break;
                case 'out_of_stock':
                    $query->where('idadi', 0);
                    break;
            }
        }

        // Handle PDF Export
        if ($request->has('export') && $request->export === 'pdf') {
            $exportQuery = Bidhaa::active()->where('company_id', $companyId);

            if ($request->has('search') && !empty($request->search)) {
                $search = $request->search;
                $exportQuery->where(function($q) use ($search) {
                    $q->where('jina', 'LIKE', "%{$search}%")
                      ->orWhere('aina', 'LIKE', "%{$search}%")
                      ->orWhere('barcode', 'LIKE', "%{$search}%")
                      ->orWhere('kipimo', 'LIKE', "%{$search}%");
                });
            }

            if ($request->has('filter')) {
                switch ($request->filter) {
                    case 'available':
                        $exportQuery->where('idadi', '>', 0);
                        break;
                    case 'low_stock':
                        $exportQuery->where('idadi', '<', 10)->where('idadi', '>', 0);
                        break;
                    case 'expired':
                        $exportQuery->where('expiry', '<', now());
                        break;
                    case 'out_of_stock':
                        $exportQuery->where('idadi', 0);
                        break;
                }
            }

            $productsForPdf = $exportQuery->orderBy('jina')->get();

            $outOfStockCount = $productsForPdf->where('idadi', 0)->count();
            $inStockCount = $productsForPdf->where('idadi', '>', 0)->count();
            $lowStockCount = $productsForPdf->where('idadi', '<', 10)->where('idadi', '>', 0)->count();
            $expiredCount = $productsForPdf->filter(function($product) {
                if (!$product->expiry) return false;
                return \Carbon\Carbon::parse($product->expiry) < now();
            })->count();

            $data = [
                'bidhaa' => $productsForPdf,
                'title' => 'Orodha ya Bidhaa',
                'date' => now()->format('d/m/Y'),
                'company' => $this->getCurrentUser()->company,
                'total_count' => $productsForPdf->count(),
                'outOfStockCount' => $outOfStockCount,
                'inStockCount' => $inStockCount,
                'lowStockCount' => $lowStockCount,
                'expiredCount' => $expiredCount,
                'filter' => $request->filter,
                'search' => $request->search
            ];

            $pdf = Pdf::loadView('bidhaa.pdf', $data)
                ->setPaper('a4', 'portrait');

            $filename = "bidhaa_zote_" . date('Y-m-d') . ".pdf";
            if ($request->filter) {
                $filename = "bidhaa_" . $request->filter . "_" . date('Y-m-d') . ".pdf";
            }
            if ($request->search) {
                $filename = "bidhaa_search_" . date('Y-m-d') . ".pdf";
            }

            return $pdf->download($filename);
        }

        // Handle Excel Export
        if ($request->has('export') && $request->export === 'excel') {
            return $this->exportExcel($request);
        }

        // Sorting: alphabetical by name or by last modification date.
        // Default behaviour (latest created first) is preserved when no sort is chosen.
        switch ($sort) {
            case 'name':
                $query->orderBy('jina', 'asc');
                break;
            case 'date_modified':
                $query->orderBy('updated_at', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $bidhaa = $query->paginate($perPage)
                       ->appends($request->except('page'));

        // Taarifa tab shows every bidhaa (not paginated) so it can be filtered client side.
        $taarifaBidhaa = Bidhaa::active()
            ->where('company_id', $companyId)
            ->orderBy('jina', 'asc')
            ->get(['id', 'jina', 'aina', 'kipimo', 'idadi', 'barcode']);

        $totalProducts = Bidhaa::active()->where('company_id', $companyId)->count();
        $availableProducts = Bidhaa::active()->where('company_id', $companyId)->where('idadi', '>', 0)->count();
        $lowStockProducts = Bidhaa::active()->where('company_id', $companyId)->where('idadi', '<', 10)->where('idadi', '>', 0)->count();
        $expiredProducts = Bidhaa::active()->where('company_id', $companyId)->where('expiry', '<', now())->count();
        $outOfStockProducts = Bidhaa::active()->where('company_id', $companyId)->where('idadi', 0)->count();

        if ($request->ajax() && !$request->has('export')) {
            return response()->json([
                'success' => true,
                'html' => view('bidhaa.partials.table', compact('bidhaa'))->render()
            ]);
        }

        return view('bidhaa.index', compact(
            'bidhaa', 
            'totalProducts', 
            'availableProducts', 
            'lowStockProducts', 
            'expiredProducts',
            'outOfStockProducts',
            'isBoss',
            'sort',
            'taarifaBidhaa'
        ) + [
            'canViewPurchasePrice' => $this->canViewPurchasePrice(),
            'canEditProduct' => $this->canViewPurchasePrice(),
            'canEditDelete' => $this->canEditDelete()
        ]);
    }

    public function searchAll(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $search = trim($request->input('search', ''));
        $sort = $request->input('sort', '');
        
        if (empty($search) || strlen($search) < 2) {
            return response()->json([
                'success' => false,
                'message' => 'Tafadhali ingiza angalau herufi 2',
                'data' => []
            ]);
        }
        
        try {
            $bidhaa = Bidhaa::active()
                ->where('company_id', $companyId)
                ->where(function($query) use ($search) {
                    $query->where('jina', 'LIKE', "%{$search}%")
                          ->orWhere('aina', 'LIKE', "%{$search}%")
                          ->orWhere('barcode', 'LIKE', "%{$search}%")
                          ->orWhere('kipimo', 'LIKE', "%{$search}%");
                })
                ->when($sort === 'date_modified', function ($q) {
                    $q->orderBy('updated_at', 'desc');
                }, function ($q) {
                    $q->orderBy('jina', 'asc');
                })
                ->get();
            
            $mappedResults = $bidhaa->map(function($item) {
                $stockStatus = 'in-stock';
                if ($item->idadi == 0) {
                    $stockStatus = 'out-of-stock';
                } elseif ($item->idadi < 10) {
                    $stockStatus = 'low-stock';
                }
                
                $expiryDate = null;
                if ($item->expiry) {
                    if ($item->expiry instanceof \Carbon\Carbon) {
                        $expiryDate = $item->expiry->format('Y-m-d');
                    } else {
                        try {
                            $expiryDate = \Carbon\Carbon::parse($item->expiry)->format('Y-m-d');
                        } catch (\Exception $e) {
                            $expiryDate = $item->expiry;
                        }
                    }
                }
                
                return [
                    'id' => $item->id,
                    'jina' => $item->jina,
                    'aina' => $item->aina,
                    'kipimo' => $item->kipimo,
                    'idadi' => $item->idadi,
                    'bei_nunua' => $item->bei_nunua,
                    'bei_kuuza' => $item->bei_kuuza,
                    'bei_uzo_jumla' => $item->bei_uzo_jumla,
                    'bei_kiasi_cha_chaguo' => $item->bei_kiasi_cha_chaguo,
                    'expiry' => $expiryDate,
                    'barcode' => $item->barcode,
                    'stock_status' => $stockStatus,
                    'has_image' => $item->hasImage(),
                    'image_url' => $item->image_url,
                    'image_base64' => $item->image_base64,
                    'image_mime_type' => $item->image_mime_type,
                    'image_size' => $item->image_size,
                    'formatted_image_size' => $item->formatted_image_size
                ];
            });
            
            return response()->json([
                'success' => true,
                'message' => 'Utafutaji umekamilika',
                'data' => $mappedResults,
                'count' => $mappedResults->count(),
                'search_term' => $search
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Hitilafu katika utafutaji',
                'data' => []
            ], 500);
        }
    }

    public function editProduct($id)
    {
        if (!$this->canViewPurchasePrice()) {
            return response()->json([
                'success' => false,
                'message' => 'Huna ruhusa ya kurekebisha bidhaa.'
            ], 403);
        }

        try {
            $companyId = $this->getCompanyId();
            $product = Bidhaa::where('id', $id)
                            ->where('company_id', $companyId)
                            ->first();

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bidhaa haijapatikana'
                ], 404);
            }

            $expiryDate = null;
            if ($product->expiry) {
                if ($product->expiry instanceof \Carbon\Carbon) {
                    $expiryDate = $product->expiry->format('Y-m-d');
                } else {
                    try {
                        $expiryDate = \Carbon\Carbon::parse($product->expiry)->format('Y-m-d');
                    } catch (\Exception $e) {
                        $expiryDate = $product->expiry;
                    }
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $product->id,
                    'jina' => $product->jina,
                    'aina' => $product->aina,
                    'kipimo' => $product->kipimo,
                    'idadi' => $product->idadi,
                    'bei_nunua' => $product->bei_nunua,
                    'bei_kuuza' => $product->bei_kuuza,
                    'bei_uzo_jumla' => $product->bei_uzo_jumla,
                    'bei_kiasi_cha_chaguo' => $product->bei_kiasi_cha_chaguo,
                    'expiry' => $expiryDate,
                    'barcode' => $product->barcode,
                    'has_image' => $product->hasImage(),
                    'image_url' => $product->image_url,
                    'image_base64' => $product->image_base64,
                    'image_mime_type' => $product->image_mime_type,
                    'image_size' => $product->image_size,
                    'formatted_image_size' => $product->formatted_image_size
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Hitilafu katika kupakua bidhaa'
            ], 500);
        }
    }

    /**
     * Hifadhi / ongeza stock ya bidhaa kwa kutumia barcode.
     */
    public function storeBarcode(Request $request)
    {
        $validated = $request->validate([
            'barcode' => 'required|string|max:255',
            'jina' => 'required|string|max:255',
            'aina' => 'nullable|string|max:255',
            'kipimo' => 'nullable|string|max:100',
            'idadi' => 'required|numeric|min:0.01',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0|gte:bei_nunua',
            'expiry' => 'nullable|date',
        ]);

        $validated['barcode'] = trim($validated['barcode']);
        $companyId = $this->getCompanyId();

        $existing = Bidhaa::where('barcode', $validated['barcode'])
                          ->where('company_id', $companyId)
                          ->first();

        if ($existing) {
            $existing->update([
                'idadi' => $existing->idadi + $validated['idadi'],
                'bei_nunua' => $validated['bei_nunua'],
                'bei_kuuza' => $validated['bei_kuuza'],
                'expiry' => $validated['expiry'] ?? $existing->expiry,
            ]);

            return redirect()->route('bidhaa.index')
                ->with('success', 'Bidhaa imeongezwa kupitia barcode (idadi imeboreshwa).');
        }

        $validated['company_id'] = $companyId;
        $bidhaa = Bidhaa::create($validated);

        // Barcode entry is also a first-time product entry: record its cost.
        $this->purchaseRecorder->recordForNewProduct($bidhaa);

        return redirect()->route('bidhaa.index')
            ->with('success', 'Bidhaa mpya imehifadhiwa kwa barcode.');
    }

    /**
     * Tafuta bidhaa kwa barcode (kwa mauzo / scanning).
     */
    public function tafutaBarcode($barcode)
    {
        $barcode = trim((string) $barcode);
        if ($barcode === '') {
            return response()->json(['message' => 'Bidhaa haijapatikana'], 404);
        }

        $bidhaa = Bidhaa::active()
                        ->where('barcode', $barcode)
                        ->where('company_id', $this->getCompanyId())
                        ->first();

        if (!$bidhaa) {
            return response()->json(['message' => 'Bidhaa haijapatikana'], 404);
        }

        return response()->json($bidhaa);
    }

    public function store(Request $request)
    {
        // Scanners may append spaces/newlines. Normalize the barcode before
        // validation so scans always match exactly what is stored/searched.
        if ($request->exists('barcode')) {
            $barcode = trim((string) $request->input('barcode'));
            $request->merge(['barcode' => $barcode === '' ? null : $barcode]);
        }

        $validator = Validator::make($request->all(), [
            'jina' => 'required|string|max:255',
            'aina' => 'required|string|max:255',
            'kipimo' => 'nullable|string|max:100',
            'idadi' => 'required|numeric|min:0|regex:/^\d+(\.\d{1,2})?$/',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0',
            'bei_uzo_jumla' => 'nullable|numeric|min:0',
            'bei_kiasi_cha_chaguo' => 'sometimes|in:rejareja,jumla',
            'expiry' => 'nullable|date',
            'barcode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('bidhaas', 'barcode')->where(function ($query) {
                    return $query->where('company_id', $this->getCompanyId());
                })
            ],
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240', // 10MB max
        ], [
            'barcode.unique' => 'Barcode hii tayari inatumiwa na bidhaa nyingine kwenye kampuni yako.',
        ]);

        $validator->after(function ($validator) use ($request) {
            if ($request->bei_kuuza < $request->bei_nunua) {
                $validator->errors()->add('bei_kuuza', 'Bei ya kuuza (rejareja) haiwezi kuwa chini ya bei ya kununua');
            }
            
            if ($request->filled('bei_uzo_jumla') && $request->bei_uzo_jumla < $request->bei_nunua) {
                $validator->errors()->add('bei_uzo_jumla', 'Bei ya jumla haiwezi kuwa chini ya bei ya kununua');
            }
        });

        if ($validator->fails()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hitilafu katika uthibitishaji',
                    'errors' => $validator->errors()
                ], 422);
            }
            return back()->withErrors($validator)->withInput();
        }

        $validated = $validator->validated();
        $validated['company_id'] = $this->getCompanyId();
        
        if (!isset($validated['bei_kiasi_cha_chaguo'])) {
            $validated['bei_kiasi_cha_chaguo'] = 'rejareja';
        }
        
        $validated['bei_uzo_jumla'] = !empty($validated['bei_uzo_jumla']) && $validated['bei_uzo_jumla'] > 0 
            ? $validated['bei_uzo_jumla'] 
            : null;

        // Handle image upload - store in filesystem with compression
        if ($request->hasFile('image')) {
            try {
                $imageData = $this->processAndStoreImage($request->file('image'));
                $validated['image_path'] = $imageData['path'];
                $validated['image_mime_type'] = $imageData['mime_type'];
                $validated['image_size'] = $imageData['size'];
                $validated['image'] = null; // Clear BLOB field
                
                // Log compression if needed
                if ($imageData['compressed']) {
                    \Log::info("Image compressed: Original: " . number_format($imageData['original_size'] / 1024, 2) . "KB, Compressed: " . number_format($imageData['size'] / 1024, 2) . "KB");
                }
                
            } catch (\Exception $e) {
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage()
                    ], 422);
                }
                return back()->with('error', $e->getMessage())->withInput();
            }
        }

        $bidhaa = Bidhaa::create($validated);

        // First-time entry is also a purchase, so its cost is visible in manunuzi.
        $manunuzi = $this->purchaseRecorder->recordForNewProduct($bidhaa);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Bidhaa imeongezwa kikamilifu!',
                'manunuzi' => [
                    'risiti_number' => $manunuzi?->risiti_number,
                    'bei' => $manunuzi?->bei,
                ]
            ]);
        }

        return redirect()->route('bidhaa.index')
            ->with('success', 'Bidhaa imeongezwa kikamilifu!');
    }

    public function update(Request $request, $id)
    {
        if (!$this->canViewPurchasePrice()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Huna ruhusa ya kurekebisha bidhaa.'
                ], 403);
            }
            return redirect()->route('bidhaa.index')
                ->with('error', 'Huna ruhusa ya kurekebisha bidhaa.');
        }

        $companyId = $this->getCompanyId();
        $bidhaa = Bidhaa::where('id', $id)
                        ->where('company_id', $companyId)
                        ->firstOrFail();

        // Scanners may append spaces/newlines. Normalize the barcode before
        // validation so scans always match exactly what is stored/searched.
        if ($request->exists('barcode')) {
            $barcode = trim((string) $request->input('barcode'));
            $request->merge(['barcode' => $barcode === '' ? null : $barcode]);
        }

        $validator = Validator::make($request->all(), [
            'jina' => 'required|string|max:255',
            'aina' => 'required|string|max:255',
            'kipimo' => 'nullable|string|max:100',
            'idadi' => 'sometimes|required|numeric|min:0|regex:/^\d+(\.\d{1,2})?$/',
            'bei_nunua' => 'required|numeric|min:0',
            'bei_kuuza' => 'required|numeric|min:0',
            'bei_uzo_jumla' => 'nullable|numeric|min:0',
            'bei_kiasi_cha_chaguo' => 'sometimes|in:rejareja,jumla',
            'expiry' => 'nullable|date',
            'barcode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('bidhaas', 'barcode')
                    ->where(function ($query) use ($companyId) {
                        return $query->where('company_id', $companyId);
                    })
                    ->ignore($bidhaa->id)
            ],
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ], [
            'barcode.unique' => 'Barcode hii tayari inatumiwa na bidhaa nyingine kwenye kampuni yako.',
        ]);

        $validator->after(function ($validator) use ($request) {
            if ($request->bei_kuuza < $request->bei_nunua) {
                $validator->errors()->add('bei_kuuza', 'Bei ya kuuza (rejareja) haiwezi kuwa chini ya bei ya kununua');
            }
            
            if ($request->filled('bei_uzo_jumla') && $request->bei_uzo_jumla < $request->bei_nunua) {
                $validator->errors()->add('bei_uzo_jumla', 'Bei ya jumla haiwezi kuwa chini ya bei ya kununua');
            }
        });

        if ($validator->fails()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hitilafu katika uthibitishaji',
                    'errors' => $validator->errors()
                ], 422);
            }
            return back()->withErrors($validator)->withInput();
        }

        $validated = $validator->validated();
        
        // Handle image upload
        if ($request->hasFile('image')) {
            try {
                // Delete old image if exists
                if ($bidhaa->image_path) {
                    Storage::disk('public')->delete($bidhaa->image_path);
                }
                
                $imageData = $this->processAndStoreImage($request->file('image'));
                $validated['image_path'] = $imageData['path'];
                $validated['image_mime_type'] = $imageData['mime_type'];
                $validated['image_size'] = $imageData['size'];
                $validated['image'] = null; // Clear BLOB field
                
            } catch (\Exception $e) {
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage()
                    ], 422);
                }
                return back()->with('error', $e->getMessage())->withInput();
            }
        }
        
        $updateData = [];
        
        if ($request->has('jina')) $updateData['jina'] = $validated['jina'];
        if ($request->has('aina')) $updateData['aina'] = $validated['aina'];
        if ($request->has('kipimo')) $updateData['kipimo'] = $validated['kipimo'];
        if ($request->has('idadi')) $updateData['idadi'] = $validated['idadi'];
        if ($request->has('bei_nunua')) $updateData['bei_nunua'] = $validated['bei_nunua'];
        if ($request->has('bei_kuuza')) $updateData['bei_kuuza'] = $validated['bei_kuuza'];
        
        if ($request->has('bei_uzo_jumla')) {
            $updateData['bei_uzo_jumla'] = !empty($validated['bei_uzo_jumla']) && $validated['bei_uzo_jumla'] > 0 ? $validated['bei_uzo_jumla'] : null;
        }
        
        if ($request->has('bei_kiasi_cha_chaguo')) {
            $updateData['bei_kiasi_cha_chaguo'] = $validated['bei_kiasi_cha_chaguo'];
        }
        
        if ($request->has('expiry')) $updateData['expiry'] = $validated['expiry'];
        if ($request->has('barcode')) $updateData['barcode'] = $validated['barcode'];
        
        // Add image data if new image uploaded
        if ($request->hasFile('image')) {
            $updateData['image_path'] = $validated['image_path'];
            $updateData['image_mime_type'] = $validated['image_mime_type'];
            $updateData['image_size'] = $validated['image_size'];
            $updateData['image'] = null;
        }
        
        $bidhaa->update($updateData);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Bidhaa imerekebishwa kikamilifu!'
            ]);
        }

        return redirect()->route('bidhaa.index')
            ->with('success', 'Bidhaa imerekebishwa kikamilifu!');
    }

    public function salesSummary(Request $request, $id)
    {
        $companyId = $this->getCompanyId();
        $bidhaa = Bidhaa::where('id', $id)
                        ->where('company_id', $companyId)
                        ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $bidhaa->id,
                'name' => $bidhaa->jina,
                'sales_count' => (int) $bidhaa->salesCount(),
                'sales_total' => (float) $bidhaa->totalSales(),
            ],
        ]);
    }

    public function archive($id, Request $request)
    {
        $companyId = $this->getCompanyId();
        $bidhaa = Bidhaa::where('id', $id)
                        ->where('company_id', $companyId)
                        ->firstOrFail();

        $isAllowed = $this->isBoss() || $this->canViewPurchasePrice();

        if (!$isAllowed) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Huna ruhusa ya kuweka bidhaa kando.'
                ], 403);
            }
            return redirect()->route('bidhaa.index')->with('error', 'Huna ruhusa ya kuweka bidhaa kando.');
        }

        $user = $this->getCurrentUser();
        $actorName = $user->name ?? $user->username ?? $user->email ?? 'Boss';

        Bidhaa::where('id', $bidhaa->id)
            ->where('company_id', $companyId)
            ->update([
                'archived_at' => now(),
                'archived_by' => $actorName,
                'archive_reason' => 'Weka kando',
            ]);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Bidhaa imewekwa kando!',
            ]);
        }

        return redirect()->route('bidhaa.index')
            ->with('success', 'Bidhaa imewekwa kando!');
    }

    public function destroy($id, Request $request)
    {
        $companyId = $this->getCompanyId();
        $bidhaa = Bidhaa::where('id', $id)
                        ->where('company_id', $companyId)
                        ->firstOrFail();

        $isAllowed = $this->isBoss() || $this->canViewPurchasePrice();

        if (!$isAllowed) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Huna ruhusa ya kufuta bidhaa.'
                ], 403);
            }
            return redirect()->route('bidhaa.index')
                ->with('error', 'Huna ruhusa ya kufuta bidhaa.');
        }

        // Permanently delete the product (even if it has sales history).
        // The product list now offers two options: "Weka kando" (archive) or "Futa kabisa" (permanent delete).
        // This action performs the permanent delete regardless of transaction history.
        $user = $this->getCurrentUser();
        $actorName = $user->name ?? $user->username ?? $user->email ?? 'Boss';

        // Delete associated history first (automatic "created" row only, per existing behavior)
        if (class_exists(BidhaaHistory::class)) {
            DB::table((new BidhaaHistory)->getTable())->where('bidhaa_id', $bidhaa->id)->delete();
        }

        // Delete image file
        if ($bidhaa->image_path) {
            Storage::disk('public')->delete($bidhaa->image_path);
        }

        $bidhaa->delete();

        $salesTotal = (float) $bidhaa->totalSales();
        $salesCount = (int) $bidhaa->salesCount();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Bidhaa imefutwa kikamilifu!',
                'sales' => [
                    'count' => $salesCount,
                    'total' => $salesTotal,
                ],
            ]);
        }

        return redirect()->route('bidhaa.index')
            ->with('success', 'Bidhaa imefutwa kikamilifu!');
    }

    public function deleteImage($id, Request $request)
    {
        $companyId = $this->getCompanyId();
        $bidhaa = Bidhaa::where('id', $id)
                        ->where('company_id', $companyId)
                        ->firstOrFail();
        
        if (!$this->canViewPurchasePrice()) {
            return response()->json([
                'success' => false,
                'message' => 'Huna ruhusa ya kufuta picha'
            ], 403);
        }
        
        try {
            // Delete file from storage
            if ($bidhaa->image_path) {
                Storage::disk('public')->delete($bidhaa->image_path);
            }
            
            // Clear image fields
            $bidhaa->update([
                'image_path' => null,
                'image_mime_type' => null,
                'image_size' => null,
                'image' => null // Clear BLOB too
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Picha imefutwa kikamilifu'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Hitilafu katika kufuta picha: ' . $e->getMessage()
            ], 500);
        }
    }

    public function exportExcel(Request $request)
    {
        $companyId = $this->getCompanyId();
        $company = $this->getCurrentUser()->company->name ?? 'Kampuni';
        
        $query = Bidhaa::active()->where('company_id', $companyId);

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('jina', 'LIKE', "%{$search}%")
                  ->orWhere('aina', 'LIKE', "%{$search}%")
                  ->orWhere('barcode', 'LIKE', "%{$search}%")
                  ->orWhere('kipimo', 'LIKE', "%{$search}%");
            });
        }

        if ($request->has('filter')) {
            switch ($request->filter) {
                case 'available':
                    $query->where('idadi', '>', 0);
                    break;
                case 'low_stock':
                    $query->where('idadi', '<', 10)->where('idadi', '>', 0);
                    break;
                case 'expired':
                    $query->where('expiry', '<', now());
                    break;
                case 'out_of_stock':
                    $query->where('idadi', 0);
                    break;
            }
        }

        $products = $query->orderBy('jina')->get();
        
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        
        $sheet->setTitle('Bidhaa Zote');
        
        $headers = [
            'A1' => 'Jina la Bidhaa',
            'B1' => 'Aina',
            'C1' => 'Kipimo',
            'D1' => 'Idadi',
            'E1' => 'Bei Nunua (TZS)',
            'F1' => 'Bei Rejareja (TZS)',
            'G1' => 'Bei Jumla (TZS)',
            'H1' => 'Aina ya Bei Chaguo',
            'I1' => 'Expiry Date',
            'J1' => 'Barcode',
            'K1' => 'Faida (Rejareja)',
            'L1' => 'Faida (Jumla)',
            'M1' => 'Hali ya Hisa'
        ];
        
        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }
        
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '047857'],
                'size' => 12
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'D1FAE5']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '10B981']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        
        $sheet->getStyle('A1:M1')->applyFromArray($headerStyle);
        
        $sheet->getStyle('D2:D' . ($products->count() + 1))
              ->getNumberFormat()
              ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        
        $sheet->getStyle('E2:H' . ($products->count() + 1))
              ->getNumberFormat()
              ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        
        $row = 2;
        foreach ($products as $product) {
            $faidaRejareja = $product->bei_kuuza - $product->bei_nunua;
            $faidaJumla = $product->bei_uzo_jumla ? $product->bei_uzo_jumla - $product->bei_nunua : 0;
            
            $hali = 'Inapatikana';
            if ($product->idadi == 0) {
                $hali = 'Imeisha';
            } elseif ($product->idadi < 10) {
                $hali = 'Inakaribia kuisha';
            }
            
            $priceTypeLabel = $product->bei_kiasi_cha_chaguo === 'jumla' ? 'Jumla' : 'Rejareja';
            
            $sheet->setCellValue('A' . $row, $product->jina);
            $sheet->setCellValue('B' . $row, $product->aina);
            $sheet->setCellValue('C' . $row, $product->kipimo ?? '');
            $sheet->setCellValue('D' . $row, $product->idadi);
            $sheet->setCellValue('E' . $row, $product->bei_nunua);
            $sheet->setCellValue('F' . $row, $product->bei_kuuza);
            $sheet->setCellValue('G' . $row, $product->bei_uzo_jumla ?? '');
            $sheet->setCellValue('H' . $row, $priceTypeLabel);
            $sheet->setCellValue('I' . $row, $product->expiry ? \Carbon\Carbon::parse($product->expiry)->format('Y-m-d') : '');
            $sheet->setCellValue('J' . $row, $product->barcode ?? '');
            $sheet->setCellValue('K' . $row, $faidaRejareja . ' TZS');
            $sheet->setCellValue('L' . $row, ($product->bei_uzo_jumla ? $faidaJumla . ' TZS' : '-'));
            $sheet->setCellValue('M' . $row, $hali);
            
            $row++;
        }
        
        foreach (range('A', 'M') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        
        $writer = new Xlsx($spreadsheet);
        
        $filename = "bidhaa_zote_" . date('Y-m-d_His') . ".xlsx";
        if ($request->filter) {
            $filename = "bidhaa_" . $request->filter . "_" . date('Y-m-d') . ".xlsx";
        }
        if ($request->search) {
            $filename = "bidhaa_search_" . date('Y-m-d') . ".xlsx";
        }
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    public function downloadSample()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        
        $sheet->setTitle('Sampuli');
        
        $headers = [
            'A1' => 'Jina la Bidhaa',
            'B1' => 'Aina',
            'C1' => 'Kipimo',
            'D1' => 'Idadi',
            'E1' => 'Bei Nunua (TZS)',
            'F1' => 'Bei Rejareja (TZS)',
            'G1' => 'Bei Jumla (TZS)',
            'H1' => 'Expiry Date',
            'I1' => 'Barcode'
        ];
        
        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }
        
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '047857'],
                'size' => 12
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'D1FAE5']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '10B981']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        
        $sheet->getStyle('A1:I1')->applyFromArray($headerStyle);
        
        $sheet->getStyle('D2:D3')
              ->getNumberFormat()
              ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        
        $sheet->getStyle('E2:G3')
              ->getNumberFormat()
              ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        
        $sampleData = [
            ['Soda', 'Vinywaji', '500ml', 100, 600, 1000, 800, '2025-12-31', '123456789'],
            ['Unga', 'Chakula', '2kg', 50.5, 2500, 3500, 3000, '2026-06-30', ''],
            ['Maziwa', 'Vinywaji', '1L', 75, 1800, 2200, 1900, '2025-10-15', '987654321']
        ];
        
        $row = 2;
        foreach ($sampleData as $data) {
            $sheet->setCellValue('A' . $row, $data[0]);
            $sheet->setCellValue('B' . $row, $data[1]);
            $sheet->setCellValue('C' . $row, $data[2]);
            $sheet->setCellValue('D' . $row, $data[3]);
            $sheet->setCellValue('E' . $row, $data[4]);
            $sheet->setCellValue('F' . $row, $data[5]);
            $sheet->setCellValue('G' . $row, $data[6]);
            $sheet->setCellValue('H' . $row, $data[7]);
            $sheet->setCellValue('I' . $row, $data[8]);
            $row++;
        }
        
        $dataStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D1D5DB']
                ]
            ]
        ];
        
        $lastRow = $row - 1;
        $sheet->getStyle('A2:I' . $lastRow)->applyFromArray($dataStyle);
        
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        
        $writer = new Xlsx($spreadsheet);
        $filename = "sampuli_bidhaa_" . date('Y-m-d') . ".xlsx";
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    public function uploadExcel(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'excel_file' => 'required|file|mimes:csv,txt,xls,xlsx|max:10240',
        ], [
            'excel_file.required' => 'Tafadhali chagua faili',
            'excel_file.mimes' => 'Aina ya faili hairuhusiwi. Tumia: CSV, TXT, XLS, XLSX',
            'excel_file.max' => 'Faili ni kubwa sana. Ukubwa upeo ni 10MB',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Hitilafu katika faili',
                'errors' => $validator->errors()
            ], 422);
        }

        $companyId = $this->getCompanyId();
        $errors = [];
        $successCount = 0;
        $updatedCount = 0;
        $createdCount = 0;
        $skippedRows = 0;
        $totalRows = 0;
        $purchaseLines = [];

        try {
            $file = $request->file('excel_file');
            
            $rows = $this->processExcelFile($file);
            
            if (empty($rows)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Faili liko tupu au halina data.',
                    'data' => [
                        'successCount' => 0,
                        'errorCount' => 1,
                        'skippedRows' => 0,
                        'totalRows' => 0,
                        'updatedCount' => 0,
                        'createdCount' => 0,
                        'errors' => ['Faili halina data']
                    ]
                ]);
            }
            
            $totalRows = count($rows);
            
            DB::beginTransaction();
            
            foreach ($rows as $index => $rowData) {
                $lineNumber = $index + 2;
                
                $isEmpty = true;
                foreach ($rowData as $value) {
                    if ($value !== null && trim($value) !== '') {
                        $isEmpty = false;
                        break;
                    }
                }
                
                if ($isEmpty) {
                    $skippedRows++;
                    continue;
                }
                
                $jina = $this->getExcelValue($rowData, ['Jina la Bidhaa', 'jina la bidhaa', 'Jina', 'jina']);
                $aina = $this->getExcelValue($rowData, ['Aina', 'aina']);
                $kipimo = $this->getExcelValue($rowData, ['Kipimo', 'kipimo']);
                $idadi = $this->getExcelValue($rowData, ['Idadi', 'idadi']);
                $beiNunua = $this->getExcelValue($rowData, ['Bei Nunua (TZS)', 'Bei Nunua', 'bei nunua', 'Bei', 'bei']);
                $beiRejareja = $this->getExcelValue($rowData, ['Bei Rejareja (TZS)', 'Bei Kuuza', 'bei kuuza', 'Bei Rejareja']);
                $beiJumla = $this->getExcelValue($rowData, ['Bei Jumla (TZS)', 'Bei Jumla', 'bei jumla']);
                $expiry = $this->getExcelValue($rowData, ['Expiry Date', 'expiry date', 'Expiry', 'expiry']);
                $barcode = $this->getExcelValue($rowData, ['Barcode', 'barcode']);
                
                if (empty($jina)) {
                    $errors[] = "Mstari {$lineNumber}: Jina la bidhaa linakosekana";
                    continue;
                }
                
                if (empty($aina)) {
                    $errors[] = "Mstari {$lineNumber}: Aina ya bidhaa inakosekana";
                    continue;
                }
                
                if ($idadi === '' || $idadi === null) {
                    $idadi = 0;
                }
                
                if ($beiNunua === '' || $beiNunua === null) {
                    $errors[] = "Mstari {$lineNumber}: Bei ya kununua inakosekana";
                    continue;
                }
                
                if ($beiRejareja === '' || $beiRejareja === null) {
                    $errors[] = "Mstari {$lineNumber}: Bei ya rejareja inakosekana";
                    continue;
                }
                
                if (!is_numeric($idadi) || (float)$idadi < 0) {
                    $errors[] = "Mstari {$lineNumber}: Idadi '{$idadi}' si sahihi";
                    continue;
                }
                
                if (!is_numeric($beiNunua) || (float)$beiNunua < 0) {
                    $errors[] = "Mstari {$lineNumber}: Bei ya kununua '{$beiNunua}' si sahihi";
                    continue;
                }
                
                if (!is_numeric($beiRejareja) || (float)$beiRejareja < 0) {
                    $errors[] = "Mstari {$lineNumber}: Bei ya rejareja '{$beiRejareja}' si sahihi";
                    continue;
                }
                
                if ((float)$beiRejareja < (float)$beiNunua) {
                    $errors[] = "Mstari {$lineNumber}: Bei rejareja haiwezi kuwa chini ya bei nunua";
                    continue;
                }
                
                $beiJumlaValue = null;
                if (!empty($beiJumla) && is_numeric($beiJumla)) {
                    if ((float)$beiJumla < (float)$beiNunua) {
                        $errors[] = "Mstari {$lineNumber}: Bei jumla haiwezi kuwa chini ya bei nunua";
                        continue;
                    }
                    if ((float)$beiJumla >= (float)$beiRejareja) {
                        $errors[] = "Mstari {$lineNumber}: Bei jumla inapaswa kuwa chini ya bei rejareja";
                        continue;
                    }
                    $beiJumlaValue = (float)$beiJumla;
                }
                
                $expiryDate = null;
                if (!empty($expiry) && strtolower($expiry) !== 'n/a' && strtolower($expiry) !== 'na') {
                    $parsedDate = $this->parseDate($expiry);
                    if (!$parsedDate) {
                        $errors[] = "Mstari {$lineNumber}: Tarehe ya expiry '{$expiry}' si sahihi";
                        continue;
                    }
                    $expiryDate = $parsedDate;
                }
                
                $query = Bidhaa::where('company_id', $companyId)
                              ->where('jina', $jina)
                              ->where('aina', $aina);
                
                if (!empty($kipimo)) {
                    $query->where('kipimo', $kipimo);
                } else {
                    $query->where(function($q) {
                        $q->whereNull('kipimo')
                          ->orWhere('kipimo', '');
                    });
                }
                
                $existingProduct = $query->first();
                
                try {
                    if ($existingProduct) {
                        $oldIdadi = (float) $existingProduct->idadi;
                        $updateData = [
                            'idadi' => (float)$idadi,
                            'bei_nunua' => (float)$beiNunua,
                            'bei_kuuza' => (float)$beiRejareja,
                            'bei_uzo_jumla' => $beiJumlaValue,
                        ];
                        
                        if ($expiryDate) {
                            $updateData['expiry'] = $expiryDate;
                        }
                        
                        if (!empty($barcode)) {
                            $barcodeExists = Bidhaa::where('barcode', $barcode)
                                                  ->where('company_id', $companyId)
                                                  ->where('id', '!=', $existingProduct->id)
                                                  ->exists();
                            
                            if (!$barcodeExists) {
                                $updateData['barcode'] = $barcode;
                            } else {
                                $errors[] = "Mstari {$lineNumber}: Barcode '{$barcode}' tayari ipo";
                                continue;
                            }
                        }
                        
                        $existingProduct->update($updateData);
                        $updatedCount++;

                        // The file replaces the stock level: only the increase
                        // is a newly purchased amount (and therefore a cost).
                        $increase = round((float) $idadi - $oldIdadi, 2);
                        if ($increase > 0) {
                            $purchaseLines[] = [
                                'bidhaa_id' => $existingProduct->id,
                                'jina' => $existingProduct->jina,
                                'aina' => $existingProduct->aina,
                                'kipimo' => $existingProduct->kipimo,
                                'idadi' => $increase,
                                'bei_nunua' => (float) $beiNunua,
                                'bei_kuuza' => (float) $beiRejareja,
                                'expiry' => $expiryDate,
                                'hali' => 'iliyopo',
                            ];
                        }

                    } else {
                        $createData = [
                            'company_id' => $companyId,
                            'jina' => $jina,
                            'aina' => $aina,
                            'kipimo' => !empty($kipimo) ? $kipimo : null,
                            'idadi' => (float)$idadi,
                            'bei_nunua' => (float)$beiNunua,
                            'bei_kuuza' => (float)$beiRejareja,
                            'bei_uzo_jumla' => $beiJumlaValue,
                            'bei_kiasi_cha_chaguo' => 'rejareja',
                            'expiry' => $expiryDate,
                        ];
                        
                        if (!empty($barcode)) {
                            $barcodeExists = Bidhaa::where('barcode', $barcode)
                                                  ->where('company_id', $companyId)
                                                  ->exists();
                            
                            if (!$barcodeExists) {
                                $createData['barcode'] = $barcode;
                            } else {
                                $errors[] = "Mstari {$lineNumber}: Barcode '{$barcode}' tayari ipo";
                                continue;
                            }
                        }
                        
                        $newBidhaa = Bidhaa::create($createData);
                        $createdCount++;

                        $purchaseLines[] = [
                            'bidhaa_id' => $newBidhaa->id,
                            'jina' => $newBidhaa->jina,
                            'aina' => $newBidhaa->aina,
                            'kipimo' => $newBidhaa->kipimo,
                            'idadi' => (float) $idadi,
                            'bei_nunua' => (float) $beiNunua,
                            'bei_kuuza' => (float) $beiRejareja,
                            'expiry' => $expiryDate,
                            'hali' => 'mpya',
                        ];
                    }
                    
                    $successCount++;
                    
                } catch (\Exception $e) {
                    $errors[] = "Mstari {$lineNumber}: Hitilafu - " . $e->getMessage();
                }
            }
            
            // Every product in the upload is captured in ONE manunuzi row.
            $manunuzi = $this->purchaseRecorder->recordExcelImport($purchaseLines, $companyId);

            DB::commit();

            $response = [
                'success' => true,
                'message' => "Upakiaji umekamilika!",
                'data' => [
                    'successCount' => $successCount,
                    'errorCount' => count($errors),
                    'skippedRows' => $skippedRows,
                    'totalRows' => $totalRows,
                    'updatedCount' => $updatedCount,
                    'createdCount' => $createdCount,
                    'manunuzi' => [
                        'risiti_number' => $manunuzi?->risiti_number,
                        'id' => $manunuzi?->id,
                        'bei' => $manunuzi?->bei,
                        'bidhaa_count' => $manunuzi ? count($manunuzi->new_bidhaa ?? []) : 0,
                    ],
                    'errors' => array_slice($errors, 0, 50)
                ]
            ];
            
            if (count($errors) > 0 && $successCount === 0) {
                $response['success'] = false;
                $response['message'] = "Upakiaji umeshindwa";
            } elseif (count($errors) > 0) {
                $response['message'] = "Upakiaji umekamilika kwa hitilafu " . count($errors);
            }
            
            return response()->json($response);
            
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Excel upload error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Hitilafu katika usindikaji: ' . $e->getMessage(),
                'data' => [
                    'successCount' => 0,
                    'errorCount' => 1,
                    'skippedRows' => 0,
                    'totalRows' => 0,
                    'updatedCount' => 0,
                    'createdCount' => 0,
                    'errors' => ['Hitilafu: ' . $e->getMessage()]
                ]
            ], 500);
        }
    }

    private function getExcelValue($row, $possibleKeys)
    {
        foreach ($possibleKeys as $key) {
            $key = strtolower(trim($key));
            foreach ($row as $rowKey => $value) {
                $rowKeyLower = strtolower(trim($rowKey));
                $rowKeyClean = preg_replace('/[^a-z0-9]/', '', $rowKeyLower);
                $keyClean = preg_replace('/[^a-z0-9]/', '', $key);
                
                if ($rowKeyLower == $key || $rowKeyClean == $keyClean) {
                    return $value;
                }
            }
        }
        return '';
    }

    private function processExcelFile($file)
    {
        $rows = [];
        
        try {
            if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
                throw new \Exception('PhpSpreadsheet library haijapatikana');
            }
            
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            
            $worksheet = $spreadsheet->getActiveSheet();
            $highestRow = $worksheet->getHighestRow();
            $highestColumn = $worksheet->getHighestColumn();
            $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);
            
            $headers = [];
            for ($col = 1; $col <= $highestColumnIndex; $col++) {
                $columnLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
                $cellValue = $worksheet->getCell($columnLetter . '1')->getValue();
                if ($cellValue instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                    $cellValue = $cellValue->getPlainText();
                }
                $headers[$col] = trim($cellValue ?? '');
            }
            
            for ($row = 2; $row <= $highestRow; $row++) {
                $rowData = [];
                
                for ($col = 1; $col <= $highestColumnIndex; $col++) {
                    $columnLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
                    $cellValue = $worksheet->getCell($columnLetter . $row)->getValue();
                    
                    if ($cellValue instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                        $cellValue = $cellValue->getPlainText();
                    }
                    
                    $header = $headers[$col] ?? 'Column' . $col;
                    if (!empty($header)) {
                        $rowData[$header] = trim($cellValue ?? '');
                    }
                }
                
                $hasData = false;
                foreach ($rowData as $value) {
                    if (!empty($value)) {
                        $hasData = true;
                        break;
                    }
                }
                
                if ($hasData) {
                    $rows[] = $rowData;
                }
            }
            
        } catch (\Exception $e) {
            \Log::error('Excel processing error: ' . $e->getMessage());
            throw new \Exception('Hitilafu katika kusoma faili: ' . $e->getMessage());
        }
        
        return $rows;
    }
    
    private function parseDate($dateString)
    {
        if (empty($dateString)) {
            return null;
        }
        
        $dateString = trim($dateString);
        
        if (is_numeric($dateString) && $dateString > 0) {
            $unix = ($dateString - 25569) * 86400;
            return date('Y-m-d', $unix);
        }
        
        $dateString = preg_split('/[\s,]+/', $dateString)[0];
        
        $formats = [
            'Y-m-d', 'Y/m/d', 'd/m/Y', 'd-m-Y', 'm/d/Y', 'm-d-Y',
            'Y.m.d', 'd.m.Y', 'Ymd', 'd.m.y', 'd/m/y',
        ];
        
        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $dateString);
            if ($date && $date->format($format) === $dateString) {
                return $date->format('Y-m-d');
            }
        }
        
        $timestamp = strtotime($dateString);
        if ($timestamp !== false && $timestamp > 0) {
            return date('Y-m-d', $timestamp);
        }
        
        \Log::warning("Could not parse date: {$dateString}");
        return null;
    }

    public function taarifa(Request $request)
    {
        $companyId = $this->getCompanyId();
        
        $validator = Validator::make($request->all(), [
            'bidhaa_id' => 'required|exists:bidhaas,id,company_id,' . $companyId,
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Bidhaa haijachaguliwa',
                'errors' => $validator->errors()
            ], 422);
        }

        $bidhaa = Bidhaa::where('id', $request->bidhaa_id)
            ->where('company_id', $companyId)
            ->first();

        if (!$bidhaa) {
            return response()->json([
                'success' => false,
                'message' => 'Bidhaa haijapatikana'
            ], 404);
        }

        $currentStock = (float) $bidhaa->idadi;
        $startDate = $request->start_date ? \Carbon\Carbon::parse($request->start_date)->startOfDay() : null;
        $endDate = $request->end_date ? \Carbon\Carbon::parse($request->end_date)->endOfDay() : null;

        // bidhaa_histories is the one ledger: every change (edit, quick update,
        // mauzo, madeni, manunuzi, stock taking, deletion) writes one row there,
        // together with the name of the user who made it.
        $query = BidhaaHistory::where('bidhaa_id', $bidhaa->id)
            ->where('company_id', $companyId);
        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('created_at', '<=', $endDate);
        }
        $records = $query->orderBy('created_at', 'asc')->orderBy('id', 'asc')->get();

        $histories = [];
        $totalIngizo = 0.0;
        $totalMauzoCash = 0.0;
        $totalMauzoCredit = 0.0;

        foreach ($records as $h) {
            $type = $h->aina_ya_shughuli ?: 'marekebisho';
            $in = (float) $h->idadi_iliyoingizwa;
            $out = (float) $h->idadi_iliyouzwa;
            $totalIngizo += $in;
            if ($type === 'kopesha') {
                $totalMauzoCredit += $out;
            } elseif ($type === 'mauzo') {
                $totalMauzoCash += $out;
            }

            $histories[] = [
                'id' => $h->id,
                'tarehe' => $h->created_at->format('d/m/Y H:i'),
                'aina' => $type,
                'idadi_iliyoingizwa' => $in,
                'idadi_iliyouzwa' => $out,
                'idadi_iliyobaki' => (float) $h->idadi_iliyobaki,
                'kiasi_cha_fedha' => 0,
                'maelezo' => $h->maelezo,
                'mtumiaji' => $h->mtumiaji_jina ?: 'Mfumo',
                'chanzo' => $h->chanzo ?: 'Mfumo',
                'timestamp' => $h->created_at->timestamp,
            ];
        }

        usort($histories, function ($a, $b) {
            return ($b['timestamp'] <=> $a['timestamp']) ?: ($b['id'] <=> $a['id']);
        });
        $totalMauzoJumla = $totalMauzoCash + $totalMauzoCredit;

        $data = [
            'bidhaa' => [
                'id' => $bidhaa->id,
                'jina' => $bidhaa->jina,
                'aina' => $bidhaa->aina,
                'kipimo' => $bidhaa->kipimo,
                'barcode' => $bidhaa->barcode,
                'idadi_sasa' => $currentStock,
                'idadi_format' => number_format($currentStock, 2),
                'bei_kuuza' => $bidhaa->bei_kuuza,
                'bei_uzo_jumla' => $bidhaa->bei_uzo_jumla,
                'bei_kiasi_cha_chaguo' => $bidhaa->bei_kiasi_cha_chaguo,
                'expiry' => $bidhaa->expiry ? $bidhaa->expiry->format('Y-m-d') : null,
                'imeundwa' => $bidhaa->created_at->format('d/m/Y H:i'),
                'has_image' => $bidhaa->hasImage(),
                'image_url' => $bidhaa->image_url,
            ],
            'statistics' => [
                'tarehe_ya_kwanza' => $bidhaa->created_at->format('d/m/Y'),
                'jumlah_iliyoingizwa' => $totalIngizo,
                'jumlah_mauzo_cash' => $totalMauzoCash,
                'jumlah_kopesha' => $totalMauzoCredit,
                'jumlah_mauzo_jumla' => $totalMauzoJumla,
            ],
            'histories' => $histories,
            'total_transactions' => count($histories),
        ];

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }

    public function searchProducts(Request $request)
    {
        $companyId = $this->getCompanyId();
        $search = $request->get('q', '');
        $id = $request->get('id', null);
        
        $query = Bidhaa::active()->where('company_id', $companyId);
        
        if ($id) {
            $query->where('id', $id);
        }
        else if (strlen($search) >= 1) {
            $query->where(function($q) use ($search) {
                $q->where('jina', 'LIKE', "%{$search}%")
                  ->orWhere('aina', 'LIKE', "%{$search}%")
                  ->orWhere('barcode', 'LIKE', "%{$search}%");
            });
        } else {
            return response()->json([
                'success' => true,
                'data' => []
            ]);
        }
        
        $products = $query->orderBy('jina')->get(['id', 'jina', 'aina', 'barcode', 'idadi', 'bei_kuuza', 'bei_uzo_jumla', 'bei_kiasi_cha_chaguo', 'image', 'image_path', 'image_mime_type', 'image_size']);
        
        // Convert images to base64 for response
        $products = $products->map(function($product) {
            return [
                'id' => $product->id,
                'jina' => $product->jina,
                'aina' => $product->aina,
                'barcode' => $product->barcode,
                'idadi' => $product->idadi,
                'bei_kuuza' => $product->bei_kuuza,
                'bei_uzo_jumla' => $product->bei_uzo_jumla,
                'bei_kiasi_cha_chaguo' => $product->bei_kiasi_cha_chaguo,
                'has_image' => $product->hasImage(),
                'image_url' => $product->image_url,
                'image_base64' => $product->image_base64,
                'image_mime_type' => $product->image_mime_type,
                'image_size' => $product->image_size,
                'formatted_image_size' => $product->formatted_image_size
            ];
        });
        
        return response()->json([
            'success' => true,
            'data' => $products
        ]);
    }

    // ============================================
// QUICK UPDATE METHODS - ADD TO BidhaaController
// ============================================

/**
 * Quick Update page - Accessible by Boss and Mkubwa employees
 */
public function quickUpdate(Request $request)
{
    $companyId = $this->getCompanyId();
    $isBoss = $this->isBoss();
    $canEditDelete = $this->canEditDelete();

    if (!$canEditDelete) {
        return redirect()->route('bidhaa.index')
            ->with('error', 'Huna ruhusa ya kutumia Haraka. Inahitaji uwezo mkubwa.');
    }

    // Get stats for the page
    $totalProducts = Bidhaa::active()->where('company_id', $companyId)->count();
    $lowStockProducts = Bidhaa::active()->where('company_id', $companyId)
        ->where('idadi', '<', 10)
        ->where('idadi', '>', 0)
        ->count();

    $updatedToday = Bidhaa::active()->where('company_id', $companyId)
        ->whereDate('updated_at', today())
        ->count();

    return view('bidhaa.quick-update', compact(
        'isBoss',
        'canEditDelete',
        'totalProducts',
        'lowStockProducts',
        'updatedToday'
    ));
}

/**
 * Search products for Quick Update
 */
public function searchQuickUpdate(Request $request)
{
    $companyId = $this->getCompanyId();
    $search = trim($request->get('q', ''));
    
    if (strlen($search) < 1) {
        return response()->json(['success' => false, 'data' => []]);
    }

    $products = Bidhaa::active()->where('company_id', $companyId)
        ->where(function($query) use ($search) {
            $query->where('jina', 'LIKE', "%{$search}%")
                  ->orWhere('barcode', 'LIKE', "%{$search}%")
                  ->orWhere('aina', 'LIKE', "%{$search}%");
        })
        ->orderByRaw("CASE 
            WHEN jina LIKE '{$search}%' THEN 1 
            WHEN jina LIKE '%{$search}%' THEN 2 
            ELSE 3 
        END")
        ->limit(15)
        ->get();

    $products = $products->map(function($product) {
        return [
            'id' => $product->id,
            'jina' => $product->jina,
            'aina' => $product->aina,
            'kipimo' => $product->kipimo,
            'barcode' => $product->barcode,
            'idadi' => (float) $product->idadi,
            'bei_nunua' => (float) $product->bei_nunua,
            'bei_kuuza' => (float) $product->bei_kuuza,
            'expiry' => $product->expiry ? $product->expiry->format('Y-m-d') : null,
            'image_url' => $product->image_url,
            'image_base64' => $product->image_base64,
            'updated_at' => $product->updated_at ? $product->updated_at->toISOString() : null,
            'updated_by' => $product->updated_by,
        ];
    });

    return response()->json([
        'success' => true,
        'data' => $products,
        'count' => $products->count()
    ]);
}

/**
 * Quick Update Product via AJAX
 */
public function quickUpdateProduct(Request $request, $id)
{
    $companyId = $this->getCompanyId();
    
    if (!$this->canEditDelete()) {
        return response()->json([
            'success' => false,
            'message' => 'Huna ruhusa ya kurekebisha bidhaa'
        ], 403);
    }

    $bidhaa = Bidhaa::where('id', $id)
        ->where('company_id', $companyId)
        ->firstOrFail();

    $validator = Validator::make($request->all(), [
        'jina' => 'required|string|max:255',
        'aina' => 'nullable|string|max:255',
        'idadi' => 'nullable|numeric|min:0',
        'bei_nunua' => 'required|numeric|min:0',
        'bei_kuuza' => 'required|numeric|min:0',
        'expiry' => 'nullable|date',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'errors' => $validator->errors()
        ], 422);
    }

    $validated = $validator->validated();

    // Validate price logic
    if ((float) $validated['bei_kuuza'] < (float) $validated['bei_nunua']) {
        return response()->json([
            'success' => false,
            'message' => 'Bei ya kuuza haiwezi kuwa chini ya bei ya kununua'
        ], 422);
    }

    // Get user name for updated_by
    $updatedBy = 'System';
    if (Auth::check()) {
        $user = Auth::user();
        $updatedBy = $user->name ?? $user->username ?? $user->email ?? 'Boss';
    } elseif (Auth::guard('mfanyakazi')->check()) {
        $employee = Auth::guard('mfanyakazi')->user();
        $updatedBy = $employee->jina ?? $employee->name ?? $employee->email ?? 'Mfanyakazi';
    }

    $updateData = [
        'jina' => $validated['jina'],
        'aina' => $validated['aina'] ?? $bidhaa->aina,
        'bei_nunua' => $validated['bei_nunua'],
        'bei_kuuza' => $validated['bei_kuuza'],
        'updated_by' => $updatedBy,
    ];

    // Update stock if provided (the model hook records exactly one history row)
    if ($request->has('idadi') && $validated['idadi'] !== null) {
        $updateData['idadi'] = $validated['idadi'];
    }

    // Update expiry if provided
    if ($request->has('expiry')) {
        $updateData['expiry'] = $validated['expiry'];
    }

    Bidhaa::setHistoryContext([
        'source' => 'Quick Update',
        'actor' => [
            'id' => Auth::id() ?? Auth::guard('mfanyakazi')->id(),
            'name' => $updatedBy,
            'guard' => Auth::check() ? 'web' : 'mfanyakazi',
        ],
    ]);
    try {
        $bidhaa->update($updateData);
    } finally {
        Bidhaa::clearHistoryContext();
    }
    $bidhaa->refresh();

    return response()->json([
        'success' => true,
        'message' => 'Bidhaa imehifadhiwa kikamilifu!',
        'data' => [
            'id' => $bidhaa->id,
            'jina' => $bidhaa->jina,
            'aina' => $bidhaa->aina,
            'idadi' => (float) $bidhaa->idadi,
            'bei_nunua' => (float) $bidhaa->bei_nunua,
            'bei_kuuza' => (float) $bidhaa->bei_kuuza,
            'expiry' => $bidhaa->expiry ? $bidhaa->expiry->format('Y-m-d') : null,
            'updated_at' => $bidhaa->updated_at ? $bidhaa->updated_at->toISOString() : null,
            'updated_by' => $bidhaa->updated_by,
        ]
    ]);
}

/**
 * Get recently updated products (Optional)
 */
public function getRecentlyUpdated(Request $request)
{
    $companyId = $this->getCompanyId();
    $limit = $request->input('limit', 10);

    $products = Bidhaa::active()->where('company_id', $companyId)
        ->whereNotNull('updated_at')
        ->orderBy('updated_at', 'desc')
        ->limit($limit)
        ->get();

    $products = $products->map(function($product) {
        return [
            'id' => $product->id,
            'jina' => $product->jina,
            'aina' => $product->aina,
            'idadi' => (float) $product->idadi,
            'bei_kuuza' => (float) $product->bei_kuuza,
            'updated_at' => $product->updated_at ? $product->updated_at->toISOString() : null,
        ];
    });

    return response()->json([
        'success' => true,
        'data' => $products
    ]);
}
}