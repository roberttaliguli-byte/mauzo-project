<?php

namespace Tests\Feature;

use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\Manunuzi;
use App\Models\StockTakeItem;
use App\Services\StockTakeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Minimal tables only: the project's historical migrations use MySQL-only ALTER ...
 * MODIFY statements and cannot be replayed on the in-memory SQLite test database.
 */
class StockTakeCalculationTest extends TestCase
{
    private StockTakeService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(StockTakeService::class);

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name');
            $t->string('owner_name');
            $t->timestamps();
        });

        Schema::create('bidhaas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('jina');
            $t->string('aina')->nullable();
            $t->string('kipimo')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei_nunua', 10, 2)->default(0);
            $t->decimal('bei_kuuza', 10, 2)->default(0);
            $t->decimal('bei_uzo_jumla', 15, 2)->nullable();
            $t->string('barcode')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->string('archived_by')->nullable();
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

        Schema::create('manunuzis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->string('risiti_number')->nullable();
            $t->boolean('is_auto_generated')->default(false);
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('mauzos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('stock_take_id')->nullable();
            $t->unsignedBigInteger('stock_take_item_id')->nullable();
            $t->string('type')->nullable();
            $t->boolean('affects_expected')->default(false);
            $t->decimal('old_qty', 14, 2)->default(0);
            $t->decimal('new_qty', 14, 2)->default(0);
            $t->decimal('difference', 14, 2)->default(0);
            $t->text('reason')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_guard')->nullable();
            $t->string('user_name')->nullable();
            $t->timestamps();
        });

        Schema::create('stock_takes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('reference')->index();
            $t->string('title')->nullable();
            $t->string('status', 20)->default('counting');
            $t->unsignedBigInteger('previous_take_id')->nullable();
            $t->unsignedBigInteger('started_by_id')->nullable();
            $t->string('started_by_guard')->nullable();
            $t->string('started_by_name')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->string('closed_by_name')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->string('applied_by_name')->nullable();
            $t->text('notes')->nullable();
            $t->json('summary')->nullable();
            $t->timestamps();
        });

        Schema::create('stock_take_unmatched', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('stock_take_id');
            $t->unsignedBigInteger('company_id');
            $t->string('name');
            $t->string('unit')->nullable();
            $t->string('category')->nullable();
            $t->string('barcode')->nullable();
            $t->decimal('quantity', 14, 2)->default(0);
            $t->text('notes')->nullable();
            $t->string('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('stock_take_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('stock_take_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('bidhaa_id');
            $t->string('product_name');
            $t->string('unit')->nullable();
            $t->string('category')->nullable();
            $t->string('barcode')->nullable();
            $t->decimal('purchase_price', 12, 2)->default(0);
            $t->decimal('sell_price', 12, 2)->default(0);
            $t->decimal('system_qty', 14, 2)->default(0);
            $t->decimal('physical_qty', 14, 2)->nullable();
            $t->boolean('is_unavailable')->default(false);
            $t->decimal('previous_qty', 14, 2)->nullable();
            $t->timestamp('previous_counted_at')->nullable();
            $t->decimal('received_qty', 14, 2)->nullable();
            $t->decimal('sold_qty', 14, 2)->nullable();
            $t->decimal('returns_in_qty', 14, 2)->nullable();
            $t->decimal('returns_out_qty', 14, 2)->nullable();
            $t->decimal('adjustments_qty', 14, 2)->nullable();
            $t->decimal('expected_qty', 14, 2)->nullable();
            $t->decimal('diff_system', 14, 2)->nullable();
            $t->decimal('diff_expected', 14, 2)->nullable();
            $t->decimal('variance', 14, 2)->nullable();
            $t->string('status', 30)->default('NOT_COUNTED')->index();
            $t->timestamp('counted_at')->nullable();
            $t->string('counted_by')->nullable();
            $t->string('resolution')->nullable();
            $t->text('resolution_note')->nullable();
            $t->string('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedBigInteger('adjustment_id')->nullable();
            $t->timestamps();
        });
    }

    private function company(): Company
    {
        return Company::create(['company_name' => 'Duka Test', 'owner_name' => 'Mmiliki']);
    }

    private function product(Company $c, float $qty): Bidhaa
    {
        return Bidhaa::create([
            'company_id' => $c->id, 'jina' => 'Sabuni', 'aina' => 'Nyumba',
            'idadi' => $qty, 'bei_nunua' => 1000, 'bei_kuuza' => 1500,
        ]);
    }

    private function actor(Company $c, string $name = 'Ali'): array
    {
        return ['id' => 1, 'company_id' => $c->id, 'guard' => 'web', 'name' => $name, 'is_boss' => true];
    }

    public function test_counting_uses_live_idadi_and_never_changes_the_live_stock(): void
    {
        $company = $this->company();
        $product = $this->product($company, 40);
        $actor = $this->actor($company);

        $take = $this->svc->start($actor, null, null);
        $item = $take->items()->firstOrFail();
        $this->assertEquals(40, (float) $item->system_qty);

        // Another device records a sale after the take started. The "Mfumo" shown
        // in stock taking must follow the live Orodha quantity, not the old snapshot.
        $product->update(['idadi' => 39]);

        $saved = $this->svc->saveCount($item->id, 39.0, false, $actor);

        $this->assertEquals(39, (float) $saved->system_qty, 'Mfumo must match live idadi');
        $this->assertEquals(39, (float) $product->fresh()->idadi, 'counting must not write bidhaas.idadi');
        $this->assertEquals(39, (float) $saved->physical_qty);
        $this->assertEquals(0, (float) $saved->diff_system);
        $this->assertSame('MATCHED', $saved->status);
    }

    public function test_refresh_keeps_open_take_in_step_with_orodha_and_recomputes_counts(): void
    {
        $company = $this->company();
        $product = $this->product($company, 40);
        $actor = $this->actor($company);

        $take = $this->svc->start($actor, null, null);
        $item = $take->items()->firstOrFail();
        $this->svc->saveCount($item->id, 40.0, false, $actor);
        $this->assertSame('MATCHED', $item->fresh()->status);

        // A quick update in the Bidhaa page changes the live stock after counting.
        $product->update(['idadi' => 38]);

        $changed = $this->svc->refreshSystemQuantities($take->fresh());
        $fresh = $item->fresh();

        $this->assertSame(1, $changed);
        $this->assertEquals(38, (float) $fresh->system_qty);
        $this->assertEquals(2, (float) $fresh->diff_system);
        $this->assertSame('EXCESS', $fresh->status);
        $this->assertEquals(38, (float) $product->fresh()->idadi);

        // A closed take is a historical record and must not be rewritten.
        $this->svc->close($take->fresh(), $actor, true);
        $product->update(['idadi' => 10]);
        $this->svc->refreshSystemQuantities($take->fresh());
        $this->assertEquals(38, (float) $item->fresh()->system_qty);
    }

    public function test_counts_reports_who_counted_last_and_when(): void
    {
        $company = $this->company();
        $this->product($company, 10);
        $this->product($company, 20);

        $take = $this->svc->start($this->actor($company), null, null);
        $items = $take->items()->orderBy('id')->get();

        $this->svc->saveCount($items[0]->id, 10.0, false, $this->actor($company, 'Ali'));
        $this->svc->saveCount($items[1]->id, 20.0, false, $this->actor($company, 'Bibi'));

        // Deterministic ordering for the "last" query.
        StockTakeItem::whereKey($items[0]->id)->update(['counted_at' => now()->subMinutes(10)]);
        StockTakeItem::whereKey($items[1]->id)->update(['counted_at' => now()]);

        $counts = $this->svc->counts($take->fresh());

        $this->assertEquals(2, $counts['counted']);
        $this->assertNotNull($counts['last']);
        $this->assertSame('Bibi', $counts['last']['counted_by']);
        $this->assertSame($items[1]->product_name, $counts['last']['name']);
        $this->assertNotEmpty($counts['last']['counted_at']);
    }

    public function test_difference_is_zero_when_system_and_physical_are_both_twenty(): void
    {
        $company = $this->company();
        $product = $this->product($company, 18);
        $actor = $this->actor($company);

        // Previous closed session verified 18 on the shelf.
        $previous = $this->svc->start($actor, null, null);
        $this->svc->saveCount($previous->items()->firstOrFail()->id, 18.0, false, $actor);
        $this->svc->close($previous, $actor, false);

        // An unrecorded manual edit adds 2, so the ledger now shows 20.
        $product->update(['idadi' => 20]);

        $take = $this->svc->start($actor, null, null);
        $item = $take->items()->firstOrFail();
        $saved = $this->svc->saveCount($item->id, 20.0, false, $actor);

        // Tofauti must be Halisi - Mfumo = 0, whatever "expected" says.
        $this->assertEquals(20, (float) $saved->system_qty);
        $this->assertEquals(20, (float) $saved->physical_qty);
        $this->assertEquals(0, (float) $saved->diff_system);
        $this->assertEquals(0, (float) $saved->variance);
        $this->assertSame('MATCHED', $saved->status);

        // The expected quantity is diagnostic only - it still explains the drift.
        $this->assertEquals(18, (float) $saved->expected_qty);
        $this->assertEquals(2, (float) $saved->diff_expected);
        $this->assertSame('system_drift', $this->svc->group($saved));

        $row = $this->svc->itemRow($saved);
        $this->assertEquals(0, (float) $row['diff_system']);
        $this->assertEquals(0, (float) $row['variance']);
    }

    public function test_cost_only_and_draft_purchases_are_not_counted_as_received_stock(): void
    {
        $company = $this->company();
        $product = $this->product($company, 20);
        $from = now()->subDay();

        // Cost record created with the product: never changes stock.
        Manunuzi::create([
            'company_id' => $company->id, 'bidhaa_id' => $product->id,
            'idadi' => 20, 'is_auto_generated' => true, 'status' => 'final',
        ]);
        // Unsaved draft purchase: does not change stock until finalised.
        Manunuzi::create([
            'company_id' => $company->id, 'bidhaa_id' => $product->id,
            'idadi' => 2, 'is_auto_generated' => false, 'status' => 'draft',
        ]);

        $this->assertEquals(0, $this->svc->movements($company->id, $product->id, $from, now())['received']);

        // A real, final purchase does count as received stock.
        Manunuzi::create([
            'company_id' => $company->id, 'bidhaa_id' => $product->id,
            'idadi' => 3, 'is_auto_generated' => false, 'status' => 'final',
        ]);

        $this->assertEquals(3, $this->svc->movements($company->id, $product->id, $from, now())['received']);
    }

    public function test_stock_take_loads_all_products_including_archived_and_new(): void
    {
        $company = $this->company();
        $this->product($company, 5);
        // An archived product must still be part of a stock taking.
        Bidhaa::create([
            'company_id' => $company->id, 'jina' => 'Zilizoharibika', 'idadi' => 2,
            'archived_at' => now(), 'archived_by' => 'Ali',
        ]);

        $take = $this->svc->start($this->actor($company), null, null);
        $this->assertCount(2, $take->items()->get(), 'take must list every bidhaa, archived included');

        // A product added after the take started is picked up by the next sync.
        Bidhaa::create([
            'company_id' => $company->id, 'jina' => 'Mpya', 'idadi' => 7,
            'bei_nunua' => 100, 'bei_kuuza' => 150,
        ]);

        $this->assertEquals(1, $this->svc->syncProducts($take->fresh()));
        $this->assertCount(3, $take->fresh()->items()->get(), 'take must pick up newly added bidhaa');
    }
}
