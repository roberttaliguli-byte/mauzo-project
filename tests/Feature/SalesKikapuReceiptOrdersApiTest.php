<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OrdersApiController;
use App\Http\Controllers\Api\SalesApiController;
use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\Madeni;
use App\Models\Mauzo;
use App\Models\Mteja;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesKikapuReceiptOrdersApiTest extends TestCase
{
    private User $user;
    private Bidhaa $sabuni;
    private Bidhaa $maji;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name');
            $t->string('owner_name')->nullable();
            $t->string('location')->nullable();
            $t->string('region')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('username')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->timestamps();
        });

        Schema::create('bidhaas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('jina');
            $t->string('aina')->nullable();
            $t->string('kipimo')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei_nunua', 10, 2)->default(0);
            $t->decimal('bei_kuuza', 10, 2)->default(0);
            $t->decimal('bei_uzo_jumla', 15, 2)->nullable();
            $t->string('bei_kiasi_cha_chaguo')->nullable();
            $t->date('expiry')->nullable();
            $t->string('barcode')->nullable();
            $t->string('image_path')->nullable();
            $t->string('image_mime_type')->nullable();
            $t->integer('image_size')->nullable();
            $t->binary('image')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('bidhaa_histories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->decimal('idadi_iliyoingizwa', 10, 2)->default(0);
            $t->decimal('idadi_iliyouzwa', 10, 2)->default(0);
            $t->decimal('idadi_iliyobaki', 10, 2)->default(0);
            $t->decimal('bei_nunua', 10, 2)->nullable();
            $t->decimal('bei_kuuza', 10, 2)->nullable();
            $t->decimal('bei_uzo_jumla', 15, 2)->nullable();
            $t->string('aina_ya_shughuli')->nullable();
            $t->text('maelezo')->nullable();
            $t->unsignedBigInteger('mtumiaji_id')->nullable();
            $t->string('mtumiaji_jina')->nullable();
            $t->string('mtumiaji_guard')->nullable();
            $t->string('chanzo')->nullable();
            $t->timestamps();
        });

        Schema::create('mauzos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('receipt_no')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei', 15, 2)->default(0);
            $t->string('bei_type_used')->nullable();
            $t->decimal('punguzo', 15, 2)->default(0);
            $t->string('punguzo_aina')->nullable();
            $t->decimal('jumla', 15, 2)->default(0);
            $t->string('lipa_kwa')->nullable();
            $t->string('lipa_kwa_type')->nullable();
            $t->unsignedBigInteger('mteja_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->unsignedBigInteger('shift_session_id')->nullable();
            $t->dateTime('sale_date')->nullable();
            $t->integer('reprint_count')->default(0);
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('order_number')->nullable();
            $t->timestamps();
        });

        Schema::create('mtejas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('jina');
            $t->string('simu')->nullable();
            $t->string('barua_pepe')->nullable();
            $t->string('anapoishi')->nullable();
            $t->string('maelezo')->nullable();
            $t->string('customer_code')->nullable();
            $t->string('registered_from')->nullable();
            $t->timestamps();
        });

        Schema::create('madenis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('mteja_id')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei', 15, 2)->default(0);
            $t->decimal('jumla', 15, 2)->default(0);
            $t->decimal('punguzo', 15, 2)->default(0);
            $t->string('punguzo_aina')->nullable();
            $t->decimal('baki', 15, 2)->default(0);
            $t->string('jina_mkopaji')->nullable();
            $t->string('simu')->nullable();
            $t->date('tarehe_malipo')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('order_number')->unique();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('customer_email')->nullable();
            $t->text('customer_address')->nullable();
            $t->text('delivery_address')->nullable();
            $t->json('items');
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount', 15, 2)->default(0);
            $t->string('discount_type')->nullable();
            $t->decimal('delivery_fee', 15, 2)->default(0);
            $t->decimal('tax', 15, 2)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->string('status')->default('saved');
            $t->string('order_type')->nullable();
            $t->string('table_number')->nullable();
            $t->text('special_instructions')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
        });

        $company = Company::create([
            'company_name' => 'Duka la Mtoto',
            'owner_name'   => 'Ali',
            'location'     => 'Mwanza',
            'phone'        => '0755000000',
        ]);
        $this->user = User::create([
            'company_id' => $company->id,
            'name'       => 'Ali',
            'email'      => 'ali@example.com',
            'password'   => bcrypt('secret'),
        ]);

        $this->sabuni = Bidhaa::create([
            'company_id' => $company->id, 'jina' => 'Sabuni', 'aina' => 'Usafi',
            'kipimo' => 'pc', 'idadi' => 10, 'bei_nunua' => 1000,
            'bei_kuuza' => 1500, 'bei_uzo_jumla' => 1200,
        ]);
        $this->maji = Bidhaa::create([
            'company_id' => $company->id, 'jina' => 'Maji', 'aina' => 'Vinywaji',
            'kipimo' => 'lita', 'idadi' => 5, 'bei_nunua' => 500,
            'bei_kuuza' => 800, 'bei_uzo_jumla' => 650,
        ]);
    }

    private function req(array $payload = []): Request
    {
        $request = Request::create('/api/test', 'POST', $payload);
        $request->setUserResolver(fn () => $this->user);

        return $request;
    }

    private function body($response): array
    {
        return json_decode($response->getContent(), true);
    }

    private function kikapuPayload(): array
    {
        return [
            'items' => [
                [
                    'bidhaa_id' => $this->sabuni->id, 'idadi' => 2, 'bei' => 1500,
                    'bei_type' => 'rejareja', 'punguzo' => 100,
                    'punguzo_aina' => 'bidhaa', 'jumla' => 2800,
                ],
                [
                    'bidhaa_id' => $this->maji->id, 'idadi' => 3, 'bei' => 800,
                    'bei_type' => 'rejareja', 'punguzo' => 0,
                    'punguzo_aina' => 'bidhaa', 'jumla' => 2400,
                ],
            ],
            'lipa_kwa' => 'cash',
        ];
    }

    public function test_kikapu_paid_sale_writes_one_shared_receipt_and_decrements_stock(): void
    {
        $response = app(SalesApiController::class)->storeKikapu($this->req($this->kikapuPayload()));
        $data = $this->body($response);

        $this->assertTrue($data['success']);
        $this->assertSame(5200.0, (float) $data['data']['total']);
        $this->assertSame(5400.0, (float) $data['data']['subtotal']);
        $this->assertSame(200.0, (float) $data['data']['discount']);
        $this->assertSame(2, $data['data']['item_count']);
        $this->assertNotEmpty($data['receipt_no']);
        $this->assertStringStartsWith('MS-', $data['receipt_no']);

        $this->assertSame(2, Mauzo::count());
        $this->assertSame(
            [$data['receipt_no'], $data['receipt_no']],
            Mauzo::orderBy('id')->pluck('receipt_no')->all()
        );
        $this->assertSame(8.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(2.0, (float) $this->maji->fresh()->idadi);
    }

    public function test_kikapu_is_atomic_when_one_line_has_insufficient_stock(): void
    {
        $payload = $this->kikapuPayload();
        $payload['items'][1]['idadi'] = 99;
        unset($payload['items'][1]['jumla']);

        $response = app(SalesApiController::class)->storeKikapu($this->req($payload));
        $data = $this->body($response);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($data['success']);
        $this->assertArrayHasKey('items.1.idadi', $data['errors']);
        $this->assertSame(0, Mauzo::count());
        $this->assertSame(10.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(5.0, (float) $this->maji->fresh()->idadi);
    }

    public function test_kikapu_loan_creates_one_debt_per_item_and_no_sales(): void
    {
        $payload = $this->kikapuPayload();
        unset($payload['lipa_kwa']);
        $payload['items'][0] = [
            'bidhaa_id' => $this->sabuni->id, 'idadi' => 2, 'bei' => 1500,
            'bei_type' => 'rejareja', 'punguzo' => 0, 'punguzo_aina' => 'bidhaa',
            'jumla' => 3000,
        ];
        $payload['items'][1]['idadi'] = 1;
        $payload['items'][1]['jumla'] = 800;
        $payload['jina_mkopaji'] = 'Juma';
        $payload['simu'] = '0712345678';

        $response = app(SalesApiController::class)->storeKikapuLoan($this->req($payload));
        $data = $this->body($response);

        $this->assertTrue($data['success']);
        $this->assertSame(3800.0, (float) $data['data']['total']);
        $this->assertSame(2, Madeni::count());
        $this->assertSame(0, Mauzo::count());
        $this->assertSame(1, Mteja::count());
        $this->assertSame(
            $data['data']['mteja_id'],
            (int) Madeni::first()->mteja_id
        );
        $this->assertSame(8.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(4.0, (float) $this->maji->fresh()->idadi);
    }

    public function test_receipt_groups_basket_and_counts_reprints(): void
    {
        $created = $this->body(
            app(SalesApiController::class)->storeKikapu($this->req($this->kikapuPayload()))
        );
        $receiptNo = $created['receipt_no'];

        $first = $this->body(
            app(SalesApiController::class)->receipt($this->req(), $receiptNo)
        );
        $second = $this->body(
            app(SalesApiController::class)->receipt($this->req(), $receiptNo)
        );

        $this->assertTrue($first['success']);
        $this->assertSame($receiptNo, $first['data']['receipt_no']);
        $this->assertSame(2, $first['data']['item_count']);
        $this->assertSame(5400.0, (float) $first['data']['subtotal']);
        $this->assertSame(200.0, (float) $first['data']['discount']);
        $this->assertSame(5200.0, (float) $first['data']['total']);
        $this->assertSame('Duka la Mtoto', $first['data']['company']['company_name']);
        $this->assertSame('Cash', $first['data']['lipa_kwa_name']);
        $this->assertSame(1, $first['data']['reprint_count']);
        $this->assertSame(2, $second['data']['reprint_count']);
    }

    public function test_order_lifecycle_saved_paid_cancelled_and_receipt(): void
    {
        $response = app(OrdersApiController::class)->store($this->req([
            'items' => [[
                'bidhaa_id' => $this->sabuni->id, 'idadi' => 2, 'bei' => 1500,
                'jumla' => 3000,
            ]],
            'status'           => 'saved',
            'customer_name'    => 'Amina',
            'customer_phone'   => '0755000111',
            'order_type'       => 'delivery',
            'delivery_address' => 'Mwanza',
            'discount'         => 500,
            'delivery_fee'     => 1000,
        ]));
        $created = $this->body($response);

        $this->assertTrue($created['success']);
        $this->assertSame(3000.0, (float) $created['data']['subtotal']);
        $this->assertSame(3500.0, (float) $created['data']['total']);
        $this->assertStringStartsWith('ORD-', $created['order_number']);
        $this->assertSame(10.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(0, Mauzo::count());

        $orderId = $created['data']['id'];

        $paid = $this->body(app(OrdersApiController::class)->updateStatus(
            $this->req(['status' => 'paid']),
            $orderId
        ));
        $this->assertTrue($paid['success']);
        $this->assertSame('paid', $paid['data']['status']);
        $this->assertSame(8.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(1, Mauzo::count());
        $this->assertSame($created['order_number'], Mauzo::first()->receipt_no);
        // Order-level discount is distributed onto the line.
        $this->assertSame(2500.0, (float) Mauzo::first()->jumla);

        $receipt = $this->body(app(SalesApiController::class)->receipt(
            $this->req(),
            $created['order_number']
        ));
        $this->assertSame(2500.0, (float) $receipt['data']['total']);

        // Paying again is a no-op — stock must not be charged twice.
        $again = $this->body(app(OrdersApiController::class)->updateStatus(
            $this->req(['status' => 'paid']),
            $orderId
        ));
        $this->assertTrue($again['success']);
        $this->assertSame(8.0, (float) $this->sabuni->fresh()->idadi);
        $this->assertSame(1, Mauzo::count());

        // Paid orders can only be cancelled (which restocks).
        $backToSaved = app(OrdersApiController::class)->updateStatus(
            $this->req(['status' => 'saved']),
            $orderId
        );
        $this->assertSame(422, $backToSaved->getStatusCode());

        $cancelled = $this->body(app(OrdersApiController::class)->updateStatus(
            $this->req(['status' => 'cancelled']),
            $orderId
        ));
        $this->assertTrue($cancelled['success']);
        $this->assertSame(10.0, (float) $this->sabuni->fresh()->idadi);

        // Cancelled is final.
        $repay = app(OrdersApiController::class)->updateStatus(
            $this->req(['status' => 'paid']),
            $orderId
        );
        $this->assertSame(422, $repay->getStatusCode());
        $this->assertSame(1, Order::count());
    }
}
