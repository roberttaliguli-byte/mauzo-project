<?php

namespace Tests\Feature;

use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\Manunuzi;
use App\Services\ProductPurchaseRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * This project's historical migrations use MySQL-only ALTER TABLE ... MODIFY,
 * so RefreshDatabase cannot run them on the configured in-memory SQLite DB.
 * These tests therefore create just the tables they need.
 */
class ProductPurchaseRecorderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            $table->string('owner_name');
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
    }

    private function company(): Company
    {
        return Company::create([
            'company_name' => 'Duka Test',
            'owner_name'   => 'Mmiliki',
        ]);
    }

    public function test_first_time_product_entry_creates_one_manunuzi_for_its_cost(): void
    {
        $company = $this->company();

        $bidhaa = Bidhaa::create([
            'company_id' => $company->id,
            'jina'       => 'Sabuni',
            'aina'       => 'Nyumba',
            'idadi'      => 10,
            'bei_nunua'  => 1500,
            'bei_kuuza'  => 2000,
        ]);

        $manunuzi = app(ProductPurchaseRecorder::class)->recordForNewProduct($bidhaa);

        $this->assertNotNull($manunuzi);
        $this->assertSame($bidhaa->id, (int) $manunuzi->bidhaa_id);
        $this->assertEquals(10, $manunuzi->idadi);
        $this->assertEquals(1500, $manunuzi->unit_cost);
        $this->assertEquals(15000, $manunuzi->bei);
        $this->assertSame('final', $manunuzi->status);
        $this->assertTrue((bool) $manunuzi->is_auto_generated);
        $this->assertSame(1, Manunuzi::where('company_id', $company->id)->count());

        // The manunuzi is a cost record only: it must not touch stock.
        $this->assertEquals(10, $bidhaa->fresh()->idadi);
    }

    public function test_excel_import_is_recorded_as_a_single_manunuzi(): void
    {
        $company = $this->company();

        $lines = [
            [
                'bidhaa_id' => 1, 'jina' => 'Sabuni', 'aina' => 'Nyumba',
                'kipimo' => 'kipande', 'idadi' => 4, 'bei_nunua' => 1000,
                'bei_kuuza' => 1500, 'expiry' => null, 'hali' => 'iliyopo',
            ],
            [
                'bidhaa_id' => 2, 'jina' => 'Mafuta', 'aina' => 'Chakula',
                'kipimo' => 'lita', 'idadi' => 2, 'bei_nunua' => 2500,
                'bei_kuuza' => 3000, 'expiry' => null, 'hali' => 'mpya',
            ],
        ];

        $manunuzi = app(ProductPurchaseRecorder::class)->recordExcelImport($lines, $company->id);

        $this->assertNotNull($manunuzi);
        $this->assertNull($manunuzi->bidhaa_id);
        $this->assertCount(2, $manunuzi->new_bidhaa);
        $this->assertEquals(6, $manunuzi->idadi);
        $this->assertEquals(9000, $manunuzi->bei);
        $this->assertTrue((bool) $manunuzi->is_auto_generated);
        $this->assertSame(1, Manunuzi::where('company_id', $company->id)->count());
    }

    public function test_excel_import_with_no_purchased_quantity_creates_no_manunuzi(): void
    {
        $company = $this->company();

        $manunuzi = app(ProductPurchaseRecorder::class)->recordExcelImport([], $company->id);

        $this->assertNull($manunuzi);
        $this->assertSame(0, Manunuzi::count());
    }
}
