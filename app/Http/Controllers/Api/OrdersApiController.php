<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ActivityHelper;
use App\Http\Controllers\Controller;
use App\Models\Bidhaa;
use App\Models\Mauzo;
use App\Models\Order;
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
 * Orders (Oda) endpoints for the mobile app — the API mirror of the
 * web OrderController, without touching any web route or blade.
 *
 * One table serves both entry points:
 *  - INSIDE  (ndani): staff create an order in the app/web with
 *    status saved|confirmed|paid. `paid` immediately decrements
 *    stock and writes Mauzo rows carrying receipt_no = order_number.
 *  - OUTSIDE (nje): customers order through the public showcase
 *    (POST /{companyId}/order). Those rows land in the same list
 *    here (order_type delivery|pickup|dine_in) and staff confirm /
 *    pay / cancel them from the app.
 *
 * Totals are always recomputed on the server from the product rows;
 * client-supplied subtotal/total are ignored. A line `bei` is
 * accepted (staff may custom-price, like the web) but a supplied
 * line `jumla` must match bei × idadi or the order is rejected.
 */
class OrdersApiController extends Controller
{
    private const STATUSES = ['saved', 'confirmed', 'paid', 'cancelled'];

    private const STATUS_LABELS = [
        'saved'     => 'Imehifadhiwa',
        'confirmed' => 'Imethibitishiwa',
        'paid'      => 'Imelipiwa',
        'cancelled' => 'Imeghairiwa',
    ];

    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $data = $request->validate([
            'search'   => 'nullable|string|max:100',
            'status'   => 'nullable|in:' . implode(',', self::STATUSES),
            'per_page' => 'nullable|integer|min:1|max:100',
            'page'     => 'nullable|integer|min:1',
        ]);

        $query = Order::where('company_id', $companyId)->with('creator');

        $search = trim((string) ($data['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        $paginator = $query->orderByDesc('created_at')
            ->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'success' => true,
            'data'    => collect($paginator->items())
                ->map(fn (Order $order) => $this->orderPayload($order))
                ->values(),
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'from'         => $paginator->firstItem(),
                'to'           => $paginator->lastItem(),
            ],
        ]);
    }

    public function stats(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'total'         => Order::where('company_id', $companyId)->count(),
                'saved'         => Order::where('company_id', $companyId)->where('status', 'saved')->count(),
                'confirmed'     => Order::where('company_id', $companyId)->where('status', 'confirmed')->count(),
                'paid'          => Order::where('company_id', $companyId)->where('status', 'paid')->count(),
                'cancelled'     => Order::where('company_id', $companyId)->where('status', 'cancelled')->count(),
                'total_revenue' => round((float) Order::where('company_id', $companyId)->where('status', 'paid')->sum('total'), 2),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $order = Order::where('company_id', $companyId)->with('creator')->find($id);
        if (!$order) {
            return $this->orderNotFound($companyId, $id);
        }

        return response()->json([
            'success' => true,
            'data'    => $this->orderPayload($order),
        ]);
    }

    /**
     * Distinguishes "order does not exist" (404) from "order belongs to
     * another branch of this company" (422, tell the user to switch),
     * so a branch switch never surfaces as a dead ODA API.
     */
    private function orderNotFound(int $companyId, int $id)
    {
        $existsElsewhere = Order::withoutGlobalScope('branch')
            ->where('company_id', $companyId)->whereKey($id)->exists();

        return $existsElsewhere
            ? $this->jsonError('Oda hii ni ya tawi lingine. Badilisha tawi kwenye kichwa cha programu kwanza.', 422)
            : $this->jsonError('Oda haipatikani.', 404);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $data = $request->validate([
            'items'                    => 'required|array|min:1|max:100',
            'items.*.bidhaa_id'        => 'required|integer|exists:bidhaas,id',
            'items.*.idadi'            => 'required|numeric|min:0.01',
            'items.*.bei'              => 'nullable|numeric|min:0',
            'items.*.jumla'            => 'nullable|numeric|min:0',
            'status'                   => 'required|in:saved,confirmed,paid',
            'customer_name'            => 'nullable|string|max:255',
            'customer_phone'           => 'nullable|string|max:20',
            'customer_email'           => 'nullable|email|max:255',
            'customer_id'              => 'nullable|integer|exists:mtejas,id',
            'delivery_address'         => 'nullable|string|max:500',
            'order_type'               => 'nullable|in:delivery,pickup,dine_in,counter',
            'special_instructions'     => 'nullable|string|max:500',
            'notes'                    => 'nullable|string|max:500',
            'discount'                 => 'nullable|numeric|min:0',
            'delivery_fee'             => 'nullable|numeric|min:0',
        ]);

        // The active branch resolved from X-Branch-Id: every product on
        // an order must belong to it. Looking products up through the
        // branch global scope alone produced a bare "Bidhaa haipatikani"
        // 404 whenever the picker held another branch's product (the
        // reported branch-switch ODA failure), so resolve explicitly
        // and explain a branch mismatch instead.
        $branchContext = app(\App\Services\BranchContext::class);
        $activeBranchId = $branchContext->hasSpecificBranch()
            ? (int) $branchContext->branchId()
            : null;

        // Server-side pricing: never trust client totals.
        $lines = [];
        $subtotal = 0.0;
        $orderBranchId = $activeBranchId;
        foreach ($data['items'] as $index => $line) {
            $bidhaa = Bidhaa::withoutGlobalScope('branch')
                ->where('company_id', $companyId)->find($line['bidhaa_id']);
            if (!$bidhaa) {
                return $this->jsonError('Bidhaa haipatikani.', 404);
            }
            $productBranchId = isset($bidhaa->branch_id) && $bidhaa->branch_id ? (int) $bidhaa->branch_id : null;
            if ($activeBranchId !== null && $productBranchId !== null && $productBranchId !== $activeBranchId) {
                return $this->jsonError(
                    "Bidhaa {$bidhaa->jina} ni ya tawi lingine. Badilisha tawi kwenye kichwa cha programu kwanza.",
                    422
                );
            }
            if ($orderBranchId === null) {
                $orderBranchId = $productBranchId;
            } elseif ($productBranchId !== null && $productBranchId !== $orderBranchId) {
                return $this->jsonError('Oda haiwezi kuchanganya bidhaa za matawi tofauti.', 422);
            }

            $qty   = (float) $line['idadi'];
            $price = isset($line['bei']) && $line['bei'] !== null && $line['bei'] !== ''
                ? (float) $line['bei']
                : (float) $bidhaa->bei_kuuza;
            $lineTotal = round($price * $qty, 2);

            if (isset($line['jumla']) && $line['jumla'] !== null &&
                abs($lineTotal - (float) $line['jumla']) > 0.01) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jumla ya mstari wa ' . $bidhaa->jina . ' si sahihi.',
                    'errors'  => ["items.{$index}.jumla" => [
                        'Jumla sahihi ni ' . number_format($lineTotal, 2),
                    ]],
                ], 422);
            }

            if ($data['status'] === 'paid') {
                try {
                    $this->assertSellable($bidhaa, "items.{$index}");
                } catch (ValidationException $e) {
                    return response()->json([
                        'success' => false,
                        'message' => collect($e->errors())->flatten()->first(),
                        'errors'  => $e->errors(),
                    ], 422);
                }
            }

            if ($qty > (float) $bidhaa->idadi) {
                return response()->json([
                    'success' => false,
                    'message' => "Stock haitoshi kwa {$bidhaa->jina}, baki ni {$bidhaa->idadi}",
                    'errors'  => ["items.{$index}.idadi" => [
                        "Stock haijatosha, baki ni {$bidhaa->idadi}.",
                    ]],
                ], 422);
            }

            $lines[] = [
                'bidhaa'    => $bidhaa,
                'qty'       => $qty,
                'price'     => $price,
                'lineTotal' => $lineTotal,
            ];
            $subtotal += $lineTotal;
        }

        $discount    = (float) ($data['discount'] ?? 0);
        $deliveryFee = (float) ($data['delivery_fee'] ?? 0);
        if ($discount > $subtotal + 0.01) {
            return response()->json([
                'success' => false,
                'message' => 'Punguzo haliruhusiwi kuzidi jumla ya oda.',
                'errors'  => ['discount' => ['Punguzo limezidi jumla ya oda.']],
            ], 422);
        }
        $total = round($subtotal - $discount + $deliveryFee, 2);

        $actor = $this->actorColumns($request);
        $orderType = $data['order_type'] ?? 'counter';
        $isPaid = $data['status'] === 'paid';

        try {
            return DB::transaction(function () use (
                $request, $companyId, $data, $lines, $subtotal, $discount, $deliveryFee,
                $total, $actor, $orderType, $isPaid, $orderBranchId
            ) {
                // Lock every product row, then distribute any order-level
                // discount across lines so a paid order's Mauzo rows sum
                // exactly to the order total (the web writer keeps the
                // per-item punguzo at 0 and loses the discount there).
                $locked = [];
                foreach ($lines as $line) {
                    $fresh = Bidhaa::where('company_id', $companyId)
                        ->lockForUpdate()
                        ->find($line['bidhaa']->id);
                    if (!$fresh) {
                        throw new \RuntimeException('Bidhaa haipatikani.');
                    }
                    if ($line['qty'] > (float) $fresh->idadi) {
                        throw ValidationException::withMessages([
                            'items' => ["Stock haitoshi kwa {$fresh->jina}, baki ni {$fresh->idadi}"],
                        ]);
                    }
                    $locked[] = ['bidhaa' => $fresh, 'qty' => $line['qty'],
                                 'price' => $line['price'], 'lineTotal' => $line['lineTotal']];
                }

                $shares = $this->discountShares($locked, $discount);
                $itemsWithDetails = [];
                foreach ($locked as $i => $line) {
                    $itemsWithDetails[] = [
                        'bidhaa_id'    => $line['bidhaa']->id,
                        'jina'         => $line['bidhaa']->jina,
                        'aina'         => $line['bidhaa']->aina ?? '',
                        'kipimo'       => $line['bidhaa']->kipimo ?? '',
                        'idadi'        => $line['qty'],
                        'bei'          => $line['price'],
                        'punguzo'      => $shares[$i],
                        'punguzo_aina' => $discount > 0 ? 'jumla' : 'bidhaa',
                        'subtotal'     => $line['lineTotal'],
                        'total'        => round($line['lineTotal'] - $shares[$i], 2),
                    ];
                }

                // Stamp the order with the ACTIVE branch (validated above
                // against every line), never blindly with the first
                // product's branch.
                $branchId = $orderBranchId ?? ($locked[0]['bidhaa']->branch_id ?? null);
                $orderNumber = app(\App\Services\BranchService::class)
                    ->nextOrderNumber($companyId, $branchId ? (int) $branchId : null);

                $orderData = [
                    'company_id'           => $companyId,
                    'branch_id'            => $branchId,
                    'order_number'         => $orderNumber,
                    'customer_id'          => $data['customer_id'] ?? null,
                    'customer_name'        => $data['customer_name'] ?? 'Walk-in Customer',
                    'customer_phone'       => $data['customer_phone'] ?? '',
                    'customer_email'       => $data['customer_email'] ?? null,
                    'customer_address'     => $data['delivery_address'] ?? null,
                    'delivery_address'     => $data['delivery_address'] ?? null,
                    'items'                => $itemsWithDetails,
                    'subtotal'             => round($subtotal, 2),
                    'discount'             => $discount,
                    'discount_type'        => 'jumla',
                    'delivery_fee'         => $deliveryFee,
                    'tax'                  => 0,
                    'total'                => $total,
                    'status'               => $data['status'],
                    'order_type'           => $orderType,
                    'special_instructions' => $data['special_instructions'] ?? null,
                    'notes'                => $data['notes'] ?? ($data['special_instructions'] ?? null),
                    'created_by'           => $actor['user_id'],
                    'paid_at'              => $isPaid ? now() : null,
                    'confirmed_at'         => $data['status'] === 'confirmed' || $isPaid ? now() : null,
                ];
                $orderData = array_intersect_key(
                    $orderData,
                    array_flip(Schema::getColumnListing('orders'))
                );
                $order = Order::create($orderData);

                if ($isPaid) {
                    $this->applyPaidOrder($order, $locked, $shares, $actor);
                }

                try {
                    ActivityHelper::log(
                        'order_created',
                        "Order {$orderNumber} imeundwa - Jumla: " . number_format($total, 0) . " TZS",
                        $order,
                        $total
                    );
                } catch (\Throwable $e) {
                    \Log::warning('Order activity log failed: ' . $e->getMessage());
                }

                $this->notifyOrder(
                    $companyId,
                    $branchId,
                    ['boss', 'mkubwa', 'staff'],
                    'order.created',
                    'Oda mpya',
                    "Oda {$orderNumber} — {$order->customer_name}, Tsh " . number_format($total, 0),
                    ['route' => '/home/orders', 'order_id' => $order->id, 'order_number' => $orderNumber, 'status' => $order->status],
                    $request->user(),
                    'important'
                );
                if ($isPaid) {
                    $this->notifyOrder(
                        $companyId,
                        $branchId,
                        ['boss', 'mkubwa'],
                        'order.paid',
                        'Oda imelipiwa',
                        "Oda {$orderNumber} imelipiwa Tsh " . number_format($total, 0),
                        ['route' => '/home/orders', 'order_id' => $order->id, 'order_number' => $orderNumber, 'status' => 'paid'],
                        $request->user(),
                        'important'
                    );
                }

                $order->load('creator');

                return response()->json([
                    'success'      => true,
                    'message'      => $isPaid ? 'Order imelipiwa kikamilifu!' : 'Oda imehifadhiwa kikamilifu!',
                    'order_number' => $orderNumber,
                    'data'         => $this->orderPayload($order),
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('API order creation failed', [
                'company_id' => $companyId,
                'trace'      => $e->getTraceAsString(),
                'error'      => $e->getMessage(),
            ]);
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kuhifadhi oda: ' . $reason, 500);
        }
    }

    public function updateStatus(Request $request, int $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $data = $request->validate([
            'status' => 'required|in:' . implode(',', self::STATUSES),
        ]);

        $order = Order::where('company_id', $companyId)->find($id);
        if (!$order) {
            return $this->orderNotFound($companyId, $id);
        }

        $oldStatus = $order->status;
        $newStatus = $data['status'];

        if ($newStatus === $oldStatus) {
            $order->load('creator');

            return response()->json([
                'success' => true,
                'message' => 'Hali ya oda haikubadilika.',
                'data'    => $this->orderPayload($order),
            ]);
        }

        // Guards (stricter than the web writer on purpose): a cancelled
        // order is final, and a paid order can only be cancelled (which
        // restocks). This prevents double-charging stock on re-payment.
        if ($oldStatus === 'cancelled') {
            return $this->jsonError('Oda iliyoghairiwa haiwezi kubadilishwa tena.', 422);
        }
        if ($oldStatus === 'paid' && $newStatus !== 'cancelled') {
            return $this->jsonError('Oda iliyolipiwa inaweza tu kughairiwa.', 422);
        }

        $actor = $this->actorColumns($request);

        try {
            return DB::transaction(function () use ($request, $companyId, $id, $oldStatus, $newStatus, $actor) {
                $order = Order::where('company_id', $companyId)->lockForUpdate()->find($id);
                if (!$order) {
                    throw new \RuntimeException('Oda haipatikani.');
                }
                // Re-check under lock (another device may have paid first).
                if ($order->status !== $oldStatus) {
                    throw ValidationException::withMessages([
                        'status' => ['Hali ya oda imebadilika tayari. Pakia upya.'],
                    ]);
                }

                $items = is_array($order->items) ? $order->items : [];

                if ($newStatus === 'paid') {
                    $locked = [];
                    $shares = [];
                    foreach ($items as $i => $item) {
                        $bidhaa = Bidhaa::where('company_id', $companyId)
                            ->lockForUpdate()
                            ->find($item['bidhaa_id'] ?? null);
                        if (!$bidhaa) {
                            throw ValidationException::withMessages([
                                'items' => ['Bidhaa ya oda haipatikani tena.'],
                            ]);
                        }
                        $this->assertSellable($bidhaa, "items.{$i}");
                        if ((float) $item['idadi'] > (float) $bidhaa->idadi) {
                            throw ValidationException::withMessages([
                                'items' => ["Stock haitoshi kwa {$bidhaa->jina}, baki ni {$bidhaa->idadi}"],
                            ]);
                        }
                        $locked[] = [
                            'bidhaa'    => $bidhaa,
                            'qty'       => (float) $item['idadi'],
                            'price'     => (float) $item['bei'],
                            'lineTotal' => (float) ($item['subtotal'] ?? ($item['total'] ?? 0)),
                        ];
                        $shares[] = (float) ($item['punguzo'] ?? 0);
                    }
                    $this->applyPaidOrder($order, $locked, $shares, $actor);
                    $this->stamp($order, 'paid_at');
                }

                if ($newStatus === 'cancelled' && $oldStatus === 'paid') {
                    foreach ($items as $item) {
                        $bidhaa = Bidhaa::where('company_id', $companyId)
                            ->lockForUpdate()
                            ->find($item['bidhaa_id'] ?? null);
                        if ($bidhaa) {
                            $bidhaa->increment('idadi', (float) $item['idadi']);
                        }
                    }
                    $this->stamp($order, 'cancelled_at');
                }

                if ($newStatus === 'confirmed') {
                    $this->stamp($order, 'confirmed_at');
                }

                $order->status = $newStatus;
                $order->save();
                $order->load('creator');

                try {
                    ActivityHelper::log(
                        'order_status_change',
                        "Order {$order->order_number} imebadilishwa kutoka {$oldStatus} hadi {$newStatus}",
                        $order,
                        $order->total
                    );
                } catch (\Throwable $e) {
                    \Log::warning('Order status activity log failed: ' . $e->getMessage());
                }

                $statusMeta = [
                    'confirmed' => [['mkubwa', 'staff'], 'order.confirmed', 'Oda imethibitishwa', 'info'],
                    'paid'      => [['boss', 'mkubwa'], 'order.paid', 'Oda imelipiwa', 'important'],
                    'cancelled' => [['boss', 'mkubwa', 'staff'], 'order.cancelled', 'Oda imeghairiwa', 'important'],
                ];
                if (isset($statusMeta[$newStatus])) {
                    [$audiences, $type, $title, $priority] = $statusMeta[$newStatus];
                    $this->notifyOrder(
                        $companyId,
                        $order->branch_id ? (int) $order->branch_id : null,
                        $audiences,
                        $type,
                        $title,
                        "Oda {$order->order_number} — Tsh " . number_format((float) $order->total, 0),
                        ['route' => '/home/orders', 'order_id' => $order->id, 'order_number' => $order->order_number, 'status' => $newStatus],
                        $request->user(),
                        $priority
                    );
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Hali ya oda imesasishwa kikamilifu!',
                    'data'    => $this->orderPayload($order),
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('API order status update failed', [
                'company_id' => $companyId,
                'order_id'   => $id,
                'trace'      => $e->getTraceAsString(),
                'error'      => $e->getMessage(),
            ]);
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 160);
            return $this->jsonError('Imeshindikana kusasisha hali ya oda: ' . $reason, 500);
        }
    }

    public function destroy(Request $request, int $id)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return $this->noCompanyResponse();
        }

        $order = Order::where('company_id', $companyId)->find($id);
        if (!$order) {
            return $this->orderNotFound($companyId, $id);
        }

        try {
            return DB::transaction(function () use ($request, $companyId, $id) {
                $order = Order::where('company_id', $companyId)->lockForUpdate()->find($id);
                if (!$order) {
                    throw new \RuntimeException('Oda haipatikani.');
                }

                if ($order->status === 'paid') {
                    $items = is_array($order->items) ? $order->items : [];
                    foreach ($items as $item) {
                        $bidhaa = Bidhaa::where('company_id', $companyId)
                            ->lockForUpdate()
                            ->find($item['bidhaa_id'] ?? null);
                        if ($bidhaa) {
                            $bidhaa->increment('idadi', (float) ($item['idadi'] ?? 0));
                        }
                    }
                }

                try {
                    ActivityHelper::log(
                        'order_deleted',
                        "Order {$order->order_number} imefutwa - Jumla: " . number_format((float) $order->total, 0) . " TZS",
                        $order,
                        $order->total
                    );
                } catch (\Throwable $e) {
                    \Log::warning('Order delete activity log failed: ' . $e->getMessage());
                }

                $this->notifyOrder(
                    $companyId,
                    $order->branch_id ? (int) $order->branch_id : null,
                    ['boss', 'mkubwa'],
                    'order.deleted',
                    'Oda imefutwa',
                    "Oda {$order->order_number} imefutwa — Tsh " . number_format((float) $order->total, 0),
                    ['route' => '/home/orders', 'order_number' => $order->order_number, 'status' => 'deleted'],
                    $request->user(),
                    'info'
                );

                $order->delete();

                return response()->json([
                    'success' => true,
                    'message' => 'Oda imefutwa kikamilifu!',
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('API order deletion failed', [
                'company_id' => $companyId,
                'order_id'   => $id,
                'error'      => $e->getMessage(),
            ]);

            return $this->jsonError('Imeshindikana kufuta oda.', 500);
        }
    }

    /**
     * Decrement locked stock and write one Mauzo per line with
     * receipt_no = order_number (so GET /mauzo/receipt/{order_number}
     * returns the paid order as a normal sales receipt).
     */
    private function applyPaidOrder(Order $order, array $locked, array $shares, array $actor): void
    {
        $hasOrderId = Schema::hasColumn('mauzos', 'order_id');
        $hasOrderNumber = Schema::hasColumn('mauzos', 'order_number');
        $mauzoColumns = array_flip(Schema::getColumnListing('mauzos'));

        foreach ($locked as $i => $line) {
            $bidhaa = $line['bidhaa'];
            $bidhaa->decrement('idadi', $line['qty']);

            $mauzoData = [
                'company_id'   => $order->company_id,
                'branch_id'    => $bidhaa->branch_id,
                'bidhaa_id'    => $bidhaa->id,
                'mteja_id'     => $order->customer_id,
                'idadi'        => $line['qty'],
                'bei'          => $line['price'],
                'punguzo'      => $shares[$i] ?? 0,
                'punguzo_aina' => ($shares[$i] ?? 0) > 0 ? 'jumla' : 'bidhaa',
                'jumla'        => round($line['lineTotal'] - ($shares[$i] ?? 0), 2),
                'lipa_kwa'     => 'cash',
                'receipt_no'   => $order->order_number,
                'sale_date'    => now(),
                'user_id'      => $actor['user_id'],
                'mfanyakazi_id' => $actor['mfanyakazi_id'],
            ];
            if ($hasOrderId) {
                $mauzoData['order_id'] = $order->id;
            }
            if ($hasOrderNumber) {
                $mauzoData['order_number'] = $order->order_number;
            }
            $mauzoData = array_intersect_key($mauzoData, $mauzoColumns);

            $mauzo = Mauzo::create($mauzoData);

            try {
                ActivityHelper::logSale($mauzo, $bidhaa->jina, $mauzo->jumla);
            } catch (\Throwable $e) {
                \Log::warning('Order sale activity log failed: ' . $e->getMessage());
            }
        }
    }

    /** @param array<int,array{lineTotal:float}> $locked */
    private function discountShares(array $locked, float $discount): array
    {
        if ($discount <= 0 || empty($locked)) {
            return array_fill(0, count($locked), 0.0);
        }

        $subtotal = array_sum(array_column($locked, 'lineTotal'));
        if ($subtotal <= 0) {
            return array_fill(0, count($locked), 0.0);
        }

        $shares = [];
        $assigned = 0.0;
        $last = count($locked) - 1;
        foreach ($locked as $i => $line) {
            if ($i === $last) {
                $shares[] = round($discount - $assigned, 2);
            } else {
                $share = round($discount * $line['lineTotal'] / $subtotal, 2);
                $shares[] = $share;
                $assigned += $share;
            }
        }

        return $shares;
    }

    private function assertSellable(Bidhaa $bidhaa, string $key): void
    {
        if ($bidhaa->expiry &&
            Carbon::parse($bidhaa->expiry)->startOfDay()->lt(Carbon::today())) {
            throw ValidationException::withMessages([
                $key => ["{$bidhaa->jina} ime-expire."],
            ]);
        }
    }

    private function stamp(Order $order, string $column): void
    {
        if (Schema::hasColumn('orders', $column)) {
            $order->{$column} = now();
        }
    }

    private function orderPayload(Order $order): array
    {
        $items = is_array($order->items) ? array_values($order->items) : [];
        $creator = $order->relationLoaded('creator') ? $order->creator : null;

        return [
            'id'                 => (int) $order->id,
            'branch_id'          => isset($order->branch_id) && $order->branch_id ? (int) $order->branch_id : null,
            'order_number'       => $order->order_number,
            'customer_id'        => $order->customer_id ? (int) $order->customer_id : null,
            'customer_name'      => $order->customer_name,
            'customer_phone'     => $order->customer_phone,
            'customer_email'     => $order->customer_email,
            'customer_address'   => $order->customer_address,
            'delivery_address'   => $order->delivery_address,
            'items'              => $items,
            'item_count'         => count($items),
            'subtotal'           => round((float) $order->subtotal, 2),
            'discount'           => round((float) $order->discount, 2),
            'discount_type'      => $order->discount_type,
            'delivery_fee'       => round((float) $order->delivery_fee, 2),
            'tax'                => round((float) $order->tax, 2),
            'total'              => round((float) $order->total, 2),
            'status'             => $order->status,
            'status_label'       => self::STATUS_LABELS[$order->status] ?? $order->status,
            'order_type'         => $order->order_type,
            'notes'              => $order->notes,
            'special_instructions' => $order->special_instructions,
            'created_by_name'    => $creator ? ($creator->name ?? $creator->username ?? null) : null,
            'paid_at'            => $order->paid_at?->toIso8601String(),
            'created_at'         => $order->created_at?->toIso8601String(),
            'updated_at'         => $order->updated_at?->toIso8601String(),
        ];
    }

    private function notifyOrder(?int $companyId, ?int $branchId, array $audiences, string $type, string $title, string $body, array $data, $actorUser, string $priority): void
    {
        $service = app(NotificationService::class);
        $service->send(
            $companyId,
            $branchId,
            $audiences,
            $type,
            $title,
            $body,
            $data,
            $service->actorRef($actorUser),
            $priority
        );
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

    private function actorColumns(Request $request): array
    {
        $user = $request->user();
        $isEmployee = $user instanceof Wafanyakazi;

        return [
            'user_id'       => $isEmployee ? null : $user?->id,
            'mfanyakazi_id' => $isEmployee ? $user?->id : null,
        ];
    }

    private function jsonError(string $message, int $status = 422)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}
