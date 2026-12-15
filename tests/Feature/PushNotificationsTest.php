<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DevicesApiController;
use App\Http\Controllers\Api\OrdersApiController;
use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\DeviceToken;
use App\Models\Madeni;
use App\Models\PushLog;
use App\Models\User;
use App\Models\Wafanyakazi;
use App\Services\NotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushNotificationsTest extends TestCase
{
    private Company $company;
    private User $bossActor;
    private const int BRANCH = 1;

    protected function setUp(): void
    {
        parent::setUp();

        // Pushes must run inline in tests; FCM is unconfigured here, so
        // every send is recorded in push_logs as "skipped".
        config(['queue.default' => 'sync', 'firebase.credentials' => null]);

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name');
            $t->string('owner_name')->nullable();
            $t->string('location')->nullable();
            $t->string('region')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('package')->nullable();
            $t->timestamp('package_end')->nullable();
            $t->timestamp('last_package_notification_sent')->nullable();
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('code')->nullable();
            $t->string('location')->nullable();
            $t->string('region')->nullable();
            $t->boolean('is_default')->default(false);
            $t->integer('sort_order')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('preferred_branch_id')->nullable();
            $t->string('name')->nullable();
            $t->string('username')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->nullable();
            $t->timestamps();
        });

        Schema::create('wafanyakazis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('preferred_branch_id')->nullable();
            $t->string('jina')->nullable();
            $t->string('username')->nullable();
            $t->string('simu')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->nullable();
            $t->string('uwezo')->nullable();
            $t->string('getini')->nullable();
            $t->boolean('active')->default(true);
            $t->boolean('allow_counter_access')->default(false);
            $t->decimal('salary', 15, 2)->nullable();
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

        Schema::create('matumizis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('aina')->nullable();
            $t->string('maelezo')->nullable();
            $t->decimal('gharama', 15, 2)->default(0);
            $t->unsignedBigInteger('shift_session_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->timestamps();
        });

        Schema::create('marejeshos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('madeni_id')->nullable();
            $t->decimal('kiasi', 15, 2)->default(0);
            $t->date('tarehe')->nullable();
            $t->string('lipa_kwa')->nullable();
            $t->string('lipa_kwa_type')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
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

        Schema::create('shift_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->string('status')->default('open');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->decimal('opening_balance', 15, 2)->default(0);
            $t->decimal('closing_cash', 15, 2)->nullable();
            $t->decimal('expected_cash', 15, 2)->nullable();
            $t->decimal('cash_difference', 15, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('device_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->text('token');
            $t->char('token_hash', 64)->unique();
            $t->string('platform')->nullable();
            $t->string('app_version')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
        });

        Schema::create('push_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('recipient_type')->nullable();
            $t->unsignedBigInteger('recipient_id')->nullable();
            $t->string('type');
            $t->string('title');
            $t->text('body');
            $t->json('data')->nullable();
            $t->string('status')->default('skipped');
            $t->unsignedInteger('token_count')->default(0);
            $t->text('error')->nullable();
            $t->timestamps();
        });

        $this->company = Company::create([
            'company_name' => 'Duka la Mtoto',
            'owner_name'   => 'Ali',
            'email'        => 'boss@example.com',
            'package'      => 'Gold',
            'package_end'  => now()->addDays(3),
        ]);

        DB::table('branches')->insert([
            'id' => self::BRANCH, 'company_id' => $this->company->id,
            'name' => 'Mwanza', 'code' => 'MWZ', 'is_default' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->bossActor = User::create([
            'company_id' => $this->company->id, 'preferred_branch_id' => self::BRANCH,
            'name' => 'Ali Boss', 'email' => 'boss@example.com',
            'password' => bcrypt('secret'), 'role' => 'boss',
        ]);

        Auth::guard('web')->login($this->bossActor);
    }

    private function req($user, array $payload = []): Request
    {
        $request = Request::create('/api/test', 'POST', $payload);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function boss(string $name): User
    {
        return User::create([
            'company_id' => $this->company->id, 'preferred_branch_id' => self::BRANCH,
            'name' => $name, 'email' => str_replace(' ', '.', strtolower($name)) . '@example.com',
            'password' => bcrypt('secret'), 'role' => 'boss',
        ]);
    }

    private function employee(string $jina, string $uwezo): Wafanyakazi
    {
        $id = DB::table('wafanyakazis')->insertGetId([
            'company_id' => $this->company->id, 'branch_id' => self::BRANCH,
            'preferred_branch_id' => self::BRANCH, 'jina' => $jina,
            'simu' => '0755000000', 'password' => bcrypt('secret'),
            'role' => 'mfanyakazi', 'uwezo' => $uwezo, 'getini' => 'ingia',
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Wafanyakazi::findOrFail($id);
    }

    private function tokenFor($actor, string $token): DeviceToken
    {
        return DeviceToken::create([
            'tokenable_type' => get_class($actor),
            'tokenable_id'   => $actor->id,
            'company_id'     => $this->company->id,
            'branch_id'      => self::BRANCH,
            'token'          => $token,
            'platform'       => 'android',
            'app_version'    => '1.0.15',
            'last_seen_at'   => now(),
        ]);
    }

    public function test_device_registration_and_unregistration(): void
    {
        $controller = app(DevicesApiController::class);

        $register = $controller->register($this->req($this->bossActor, [
            'token' => 'fcm-token-aaa', 'platform' => 'android',
            'app_version' => '1.0.15', 'branch_id' => self::BRANCH,
        ]));
        $data = json_decode($register->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertSame(1, DeviceToken::count());
        $this->assert_same_device_fields();

        // Re-registering the same token updates instead of duplicating.
        $controller->register($this->req($this->bossActor, [
            'token' => 'fcm-token-aaa', 'platform' => 'android', 'app_version' => '1.0.16',
        ]));
        $this->assertSame(1, DeviceToken::count());
        $this->assertSame('1.0.16', DeviceToken::first()->app_version);

        $controller->unregister($this->req($this->bossActor, ['token' => 'fcm-token-aaa']));
        $this->assertSame(0, DeviceToken::count());
    }

    private function assert_same_device_fields(): void
    {
        $device = DeviceToken::first();
        $this->assertSame(User::class, $device->tokenable_type);
        $this->assertSame($this->bossActor->id, (int) $device->tokenable_id);
        $this->assertSame($this->company->id, (int) $device->company_id);
        $this->assertSame(self::BRANCH, (int) $device->branch_id);
    }

    public function test_notification_service_excludes_actor_and_logs_each_recipient(): void
    {
        $bossB = $this->boss('Bibi Boss');
        $mkubwa = $this->employee('Mkubwa Mmoja', 'mkubwa');
        $this->tokenFor($this->bossActor, 'tok-actor');
        $this->tokenFor($bossB, 'tok-bossb');
        $this->tokenFor($mkubwa, 'tok-mkubwa');

        $service = app(NotificationService::class);
        $service->send(
            $this->company->id,
            self::BRANCH,
            ['boss', 'mkubwa'],
            'debt.created',
            'Deni jipya',
            'Mkopaji: Juma — Tsh 5,000',
            ['route' => '/home/debts'],
            $service->actorRef($this->bossActor),
            'important'
        );

        // Actor excluded; the other boss and the mkubwa each logged once.
        // (Ids collide across morph types, so match type+id pairs.)
        $this->assertSame(2, PushLog::count());
        $this->assertSame(
            1,
            PushLog::where('recipient_type', User::class)
                ->where('recipient_id', $bossB->id)
                ->count()
        );
        $this->assertSame(
            1,
            PushLog::where('recipient_type', Wafanyakazi::class)
                ->where('recipient_id', $mkubwa->id)
                ->count()
        );
        $this->assertSame(
            0,
            PushLog::where('recipient_type', User::class)
                ->where('recipient_id', $this->bossActor->id)
                ->count()
        );
        $this->assertSame('skipped', PushLog::first()->status); // Firebase unconfigured in tests
        $this->assertSame('debt.created', PushLog::first()->type);
    }

    public function test_low_stock_crossing_alerts_once_per_crossing(): void
    {
        $this->tokenFor($this->bossActor, 'tok-boss');

        $product = Bidhaa::create([
            'company_id' => $this->company->id, 'branch_id' => self::BRANCH,
            'jina' => 'Sabuni', 'aina' => 'Usafi', 'kipimo' => 'pc',
            'idadi' => 12, 'bei_nunua' => 1000, 'bei_kuuza' => 1500,
        ]);

        $product->update(['idadi' => 9]);  // crosses below 10
        $product->update(['idadi' => 8]);  // still low: no new alert
        $product->update(['idadi' => 20]); // restock re-arms
        $product->update(['idadi' => 0]);  // crosses to zero

        $this->assertSame(1, PushLog::where('type', 'stock.low')->count());
        $this->assertSame(1, PushLog::where('type', 'stock.out')->count());
    }

    public function test_debt_reminder_command_groups_due_and_overdue(): void
    {
        $this->tokenFor($this->bossActor, 'tok-boss');

        $make = fn (string $date, float $baki) => Madeni::create([
            'company_id' => $this->company->id, 'branch_id' => self::BRANCH,
            'idadi' => 1, 'bei' => $baki, 'jumla' => $baki, 'baki' => $baki,
            'jina_mkopaji' => 'Juma', 'simu' => '0712345678',
            'tarehe_malipo' => $date,
        ]);
        $make(now()->addDay()->toDateString(), 5000);          // due tomorrow
        $make(now()->subDay()->toDateString(), 2000);          // overdue
        $make(now()->addDays(10)->toDateString(), 9999);       // not yet due

        $this->assertSame(0, Artisan::call('push:debt-reminders'));

        $this->assertSame(1, PushLog::where('type', 'debt.due')->count());
        $this->assertSame(1, PushLog::where('type', 'debt.overdue')->count());
        $this->assertStringContainsString('5,000', PushLog::where('type', 'debt.due')->first()->body);
    }

    public function test_package_expiry_command_also_pushes_to_boss(): void
    {
        $this->tokenFor($this->bossActor, 'tok-boss');

        $this->assertSame(0, Artisan::call('emails:package-expiry'));

        $log = PushLog::where('type', 'package.expiry')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->bossActor->id, (int) $log->recipient_id);
        $this->assertStringContainsString('siku 3', $log->body);
    }

    public function test_employee_created_order_notifies_boss(): void
    {
        $this->tokenFor($this->bossActor, 'tok-boss');
        $cashier = $this->employee('Cashier Mdogo', 'mdogo');

        $product = Bidhaa::create([
            'company_id' => $this->company->id, 'branch_id' => self::BRANCH,
            'jina' => 'Maji', 'aina' => 'Vinywaji', 'kipimo' => 'lita',
            'idadi' => 10, 'bei_nunua' => 500, 'bei_kuuza' => 800,
        ]);

        $response = app(OrdersApiController::class)->store($this->req($cashier, [
            'items' => [[
                'bidhaa_id' => $product->id, 'idadi' => 2, 'bei' => 800, 'jumla' => 1600,
            ]],
            'status' => 'saved',
            'customer_name' => 'Amina',
            'order_type' => 'counter',
        ]));
        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success'], $response->getContent());
        $log = PushLog::where('type', 'order.created')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->bossActor->id, (int) $log->recipient_id);
        $this->assertStringContainsString($data['order_number'], $log->body);
    }
}
