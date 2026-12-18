<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PurchasesApiController;
use App\Http\Controllers\ManunuziController;
use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\Manunuzi;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Bulk delete for manunuzi (main list + batch drafts) and the 25-per-page
 * default. Minimal schemas like ProductPurchaseRecorderTest (the project's
 * historical migrations use MySQL-only ALTER ... MODIFY, so RefreshDatabase
 * cannot run on SQLite).
 */
class ManunuziBulkDeleteTest extends TestCase
{
    private Company $company;
    private User $boss;
    private Bidhaa $bidhaa;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            $table->string('owner_name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('role')->nullable();
            $table->boolean('is_approved')->default(1);
            $table->timestamps();
        });

        Schema::create('bidhaas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('jina');
            $table->string('aina');
            $table->string('kipimo')->nullable();
            $table->decimal('idadi', 10, 2)->default(0);
            $table->decimal('bei_nunua', 10, 2)->default(0);
            $table->decimal('bei_kuuza', 10, 2)->default(0);
            $table->decimal('bei_uzo_jumla', 15, 2)->nullable();
            $table->string('bei_kiasi_cha_chaguo')->nullable();
            $table->date('expiry')->nullable();
            $table->string('barcode')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bidhaa_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bidhaa_id')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->decimal('idadi_iliyoingizwa', 10, 2)->default(0);
            $table->decimal('idadi_iliyouzwa', 10, 2)->default(0);
            $table->decimal('idadi_iliyobaki', 10, 2)->default(0);
            $table->decimal('bei_nunua', 10, 2)->nullable();
            $table->decimal('bei_kuuza', 10, 2)->nullable();
            $table->decimal('bei_uzo_jumla', 15, 2)->nullable();
            $table->string('aina_ya_shughuli')->nullable();
            $table->text('maelezo')->nullable();
            $table->unsignedBigInteger('mtumiaji_id')->nullable();
            $table->string('mtumiaji_jina')->nullable();
            $table->string('mtumiaji_guard')->nullable();
            $table->string('chanzo')->nullable();
            $table->timestamps();
        });

        Schema::create('manunuzis', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('batch_id')->nullable();
            $table->string('risiti_number')->nullable();
            $table->unsignedBigInteger('bidhaa_id')->nullable();
            $table->text('new_bidhaa')->nullable();
            $table->decimal('idadi', 10, 2)->default(0);
            $table->decimal('bei', 12, 2)->default(0);
            $table->decimal('bei_ya_awali', 15, 2)->nullable();
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->decimal('bei_kuuza_draft', 15, 2)->nullable();
            $table->date('expiry')->nullable();
            $table->string('saplaya')->nullable();
            $table->string('simu')->nullable();
            $table->string('chanzo')->nullable();
            $table->text('mengineyo')->nullable();
            $table->string('hali_ya_malipo')->nullable();
            $table->decimal('kiasi_kilicholipwa', 15, 2)->default(0);
            $table->decimal('deni_lililobaki', 15, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->boolean('is_auto_generated')->default(false);
            $table->string('status')->nullable();
            $table->string('draft_token')->nullable();
            $table->unsignedBigInteger('draft_owner_id')->nullable();
            $table->timestamp('draft_updated_at')->nullable();
            $table->timestamps();
        });

        $this->company = Company::create(['company_name' => 'Duka Test', 'owner_name' => 'Mmiliki']);
        $this->boss = User::create([
            'company_id' => $this->company->id,
            'username'   => 'boss',
            'name'       => 'Boss',
            'email'      => 'boss@test.local',
            'password'   => Hash::make('secret'),
            'role'       => 'boss',
            'is_approved' => 1,
        ]);
        Auth::guard('web')->login($this->boss);

        $this->bidhaa = Bidhaa::create([
            'company_id' => $this->company->id,
            'jina'       => 'Sabuni',
            'aina'       => 'Usafi',
            'idadi'      => 100,
            'bei_nunua'  => 1000,
            'bei_kuuza'  => 1500,
        ]);
    }

    private function manunuzi(array $overrides = []): Manunuzi
    {
        return Manunuzi::create(array_merge([
            'company_id' => $this->company->id,
            'bidhaa_id'  => $this->bidhaa->id,
            'idadi'      => 10,
            'bei'        => 10000,
            'unit_cost'  => 1000,
            'status'     => 'final',
            'created_by' => $this->boss->id,
        ], $overrides));
    }

    private function bulkRequest(array $payload): Request
    {
        $request = Request::create('/', 'DELETE');
        $request->merge($payload);
        return $request;
    }

    public function test_bulk_delete_reverses_stock_and_skips_auto_generated_and_foreign_rows(): void
    {
        $a = $this->manunuzi(['idadi' => 10]);
        $b = $this->manunuzi(['idadi' => 5]);
        $auto = $this->manunuzi(['idadi' => 99, 'is_auto_generated' => true]);
        $foreign = $this->manunuzi(['company_id' => 999, 'idadi' => 7]);

        $response = (new ManunuziController)->bulkDestroy(
            $this->bulkRequest(['ids' => [$a->id, $b->id, $auto->id, $foreign->id, 424242]])
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame(2, $data['deleted']);
        $this->assertSame(3, $data['skipped']); // auto-generated + foreign-company + nonexistent

        $this->assertDatabaseMissing('manunuzis', ['id' => $a->id]);
        $this->assertDatabaseMissing('manunuzis', ['id' => $b->id]);
        $this->assertDatabaseHas('manunuzis', ['id' => $auto->id]);
        $this->assertDatabaseHas('manunuzis', ['id' => $foreign->id]);

        // Stock reversed once per product, aggregated: 100 - 10 - 5.
        $this->assertEquals(85, (float) $this->bidhaa->fresh()->idadi);
    }

    public function test_bulk_delete_with_only_auto_generated_rows_fails_and_keeps_stock(): void
    {
        $auto = $this->manunuzi(['idadi' => 99, 'is_auto_generated' => true]);

        $response = (new ManunuziController)->bulkDestroy($this->bulkRequest(['ids' => [$auto->id]]));

        $this->assertSame(422, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertDatabaseHas('manunuzis', ['id' => $auto->id]);
        $this->assertEquals(100, (float) $this->bidhaa->fresh()->idadi);
    }

    public function test_bulk_delete_without_ids_fails_validation(): void
    {
        $row = $this->manunuzi();

        $response = (new ManunuziController)->bulkDestroy($this->bulkRequest(['ids' => []]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertDatabaseHas('manunuzis', ['id' => $row->id]);
    }

    public function test_bulk_delete_drafts_deletes_only_own_drafts(): void
    {
        $t1a = $this->manunuzi(['status' => 'draft', 'draft_token' => 'T1', 'draft_owner_id' => $this->boss->id, 'bidhaa_id' => null]);
        $this->manunuzi(['status' => 'draft', 'draft_token' => 'T1', 'draft_owner_id' => $this->boss->id, 'bidhaa_id' => null]);
        $t2 = $this->manunuzi(['status' => 'draft', 'draft_token' => 'T2', 'draft_owner_id' => $this->boss->id, 'bidhaa_id' => null]);
        $foreign = $this->manunuzi(['status' => 'draft', 'draft_token' => 'T3', 'draft_owner_id' => 777, 'bidhaa_id' => null]);
        $finalSameToken = $this->manunuzi(['status' => 'final', 'draft_token' => 'T1', 'draft_owner_id' => $this->boss->id]);

        $response = (new ManunuziController)->bulkDeleteDrafts(
            $this->bulkRequest(['draft_tokens' => ['T1', 'T2', 'T3', 'MISSING']])
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame(2, $data['deleted_drafts']);
        $this->assertSame(3, $data['deleted_rows']);

        $this->assertDatabaseMissing('manunuzis', ['id' => $t1a->id]);
        $this->assertDatabaseMissing('manunuzis', ['id' => $t2->id]);
        $this->assertDatabaseHas('manunuzis', ['id' => $foreign->id]);
        $this->assertDatabaseHas('manunuzis', ['id' => $finalSameToken->id]);
    }

    public function test_api_manunuzi_index_defaults_to_25_per_page(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->manunuzi();
        }

        $request = Request::create('/api/manunuzi', 'GET');
        $request->setUserResolver(fn () => $this->boss);

        $response = (new PurchasesApiController)->index($request);
        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertSame(25, $data['meta']['per_page']);
        $this->assertSame(25, count($data['data']));
        $this->assertSame(30, $data['meta']['total']);
    }
}
