<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Wafanyakazi;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Multi-branch: runs the REAL migration against a pre-branch schema seeded
 * with "legacy" rows, then exercises the HTTP API end to end.
 */
class BranchMultiTenancyTest extends TestCase
{
    protected Company $company;
    protected User $boss;
    protected Wafanyakazi $employee;
    protected Branch $defaultBranch;
    protected string $bossToken;
    protected string $employeeToken;
    protected $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createBaseTables();

        $this->company = Company::create([
            'company_name' => 'Duka Kuu',
            'owner_name'   => 'Mmiliki',
        ]);
        DB::table('companies')->where('id', $this->company->id)->update([
            'package_end'      => Carbon::now()->addDays(30),
            'package'          => '30 days',
            'is_user_approved' => 1,
        ]);

        $this->boss = User::create([
            'company_id' => $this->company->id,
            'username'   => 'boss1',
            'name'       => 'Boss One',
            'email'      => 'boss@example.com',
            'password'   => Hash::make('secret'),
            'role'       => 'boss',
            'is_approved' => 1,
        ]);

        $this->employee = Wafanyakazi::create([
            'company_id' => $this->company->id,
            'jina'       => 'Mfanyakazi One',
            'username'   => 'mf1',
            'password'   => Hash::make('secret'),
            'role'       => 'mfanyakazi',
            'uwezo'      => 'mdogo',
            'getini'     => 'ingia',
            'salary'     => 0,
        ]);

        // Legacy (pre-branch) business rows: branch_id does not exist yet.
        $now = now()->format('Y-m-d H:i:s');
        DB::table('bidhaas')->insert([
            'company_id' => $this->company->id, 'jina' => 'Legacy Sabuni', 'aina' => 'Usafi',
            'idadi' => 20, 'bei_nunua' => 1000, 'bei_kuuza' => 1500, 'barcode' => 'LEG1',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('mauzos')->insert([
            'company_id' => $this->company->id, 'bidhaa_id' => 1, 'idadi' => 2,
            'bei' => 1500, 'jumla' => 3000, 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Run the real migration.
        $this->migration = require database_path('migrations/2026_12_09_000001_create_branches_and_add_branch_id.php');
        $this->migration->up();
        (require database_path('migrations/2026_12_09_000005_add_deleted_at_to_branches_table.php'))->up();

        $this->defaultBranch = Branch::where('company_id', $this->company->id)->firstOrFail();
        $this->bossToken = $this->boss->createToken('test')->plainTextToken;
        $this->employeeToken = $this->employee->createToken('test')->plainTextToken;

        $this->createMobileModuleTables();
    }

    /* ─────────────────── helpers ─────────────────── */

    private function withBranch(?string $token, $branchId)
    {
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        // Reset (not merge) so a previous call's X-Branch-Id cannot leak in.
        $this->defaultHeaders = $headers;
        // Sanctum's guard caches the resolved user across calls within one
        // test app instance; forget it so the new Bearer token is honoured.
        // BranchContext is likewise per-request in production (fresh process
        // per request under PHP-FPM): reset it so the previous call's branch
        // cannot leak into this call's tokenable lookup.
        if ($this->app) {
            $this->app['auth']->forgetGuards();
            $this->app[\App\Services\BranchContext::class]->clear();
        }
        return $this;
    }

    private function createBranchB(): Branch
    {
        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches', ['name' => 'Tawi Dar', 'code' => 'DAR']);
        $res->assertCreated();
        return Branch::where('code', 'DAR')->firstOrFail();
    }

    private function createProduct(string $token, $branchId, string $name, float $stock, ?string $barcode = null): int
    {
        $res = $this->withBranch($token, $branchId)->postJson('/api/bidhaa', [
            'jina'       => $name,
            'aina'       => 'Usafi',
            'idadi'      => $stock,
            'bei_nunua'  => 1000,
            'bei_kuuza'  => 1500,
            'barcode'    => $barcode,
        ]);
        $res->assertCreated();
        return (int) $res->json('data.id');
    }

    /* ─────────────────── tests ─────────────────── */

    public function test_supplier_crud_uses_branch_and_company_context(): void
    {
        Schema::create('histories', function (Blueprint $table) {
            $table->id();
            $table->string('user');
            $table->string('action');
            $table->text('details')->nullable();
            $table->timestamps();
        });
        $other = $this->createBranchB();
        $branch = $this->defaultBranch->id;
        $this->withBranch($this->bossToken, $branch)->postJson('/api/masaplaya', [
            'jina' => 'Supplier A', 'company_id' => 999,
        ])->assertCreated();
        $id = $this->withBranch($this->bossToken, $branch)
            ->getJson('/api/masaplaya?search=Supplier')->assertOk()
            ->assertJsonPath('total', 1)->json('data.0.id');
        $this->withBranch($this->bossToken, $other->id)
            ->getJson('/api/masaplaya')->assertOk()->assertJsonPath('total', 0);
        $this->withBranch($this->bossToken, $branch)
            ->putJson("/api/masaplaya/{$id}", ['jina' => 'Supplier B'])->assertOk();
        $this->assertDatabaseHas('masaplayas', ['id' => $id, 'jina' => 'Supplier B', 'company_id' => $this->company->id]);
        $this->withBranch($this->bossToken, $branch)
            ->deleteJson("/api/masaplaya/{$id}")->assertOk();
        $this->assertDatabaseMissing('masaplayas', ['id' => $id]);
        $this->assertDatabaseCount('histories', 3);
    }

    public function test_product_search_matches_terms_across_fields_within_the_branch(): void
    {
        $branchB = $this->createBranchB();
        $this->createProduct($this->bossToken, $branchB->id, 'Sukari', 10);
        $item = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sukari', 20);
        DB::table('bidhaas')->where('jina', 'Sukari')->update(['kipimo' => '1kg']);

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->getJson('/api/bidhaa?search=SUKA%20%20%201kg&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $item);
    }

    public function test_migration_backfills_default_branch_and_existing_employee(): void
    {
        $this->assertTrue($this->defaultBranch->is_default);
        $this->assertSame('Duka Kuu', $this->defaultBranch->name);

        // Legacy rows landed on the default branch, nothing was lost.
        $this->assertSame((int) $this->defaultBranch->id, (int) DB::table('bidhaas')->where('barcode', 'LEG1')->value('branch_id'));
        $this->assertSame((int) $this->defaultBranch->id, (int) DB::table('mauzos')->value('branch_id'));

        // Existing employee keeps access to the default branch as primary.
        $this->assertSame((int) $this->defaultBranch->id, (int) DB::table('wafanyakazis')->value('branch_id'));
        $this->assertDatabaseHas('branch_mfanyakazi', [
            'branch_id'     => $this->defaultBranch->id,
            'mfanyakazi_id' => $this->employee->id,
            'is_primary'    => 1,
        ]);
        $this->assertSame(
            (int) $this->defaultBranch->id,
            (int) DB::table('users')->where('id', $this->boss->id)->value('preferred_branch_id')
        );
    }

    public function test_migration_down_removes_branch_structure(): void
    {
        $this->migration->down();
        $this->assertFalse(Schema::hasTable('branches'));
        $this->assertFalse(Schema::hasTable('branch_mfanyakazi'));
        $this->assertFalse(Schema::hasColumn('bidhaas', 'branch_id'));
        $this->assertTrue(Schema::hasColumn('bidhaas', 'barcode'));
        // Legacy data survives a rollback.
        $this->assertSame(1, DB::table('bidhaas')->count());
    }

    public function test_no_branch_header_keeps_legacy_single_branch_behaviour(): void
    {
        $res = $this->withBranch($this->bossToken, null)->getJson('/api/bidhaa');
        $res->assertOk();
        $names = collect($res->json('data'))->pluck('name')->all();
        $this->assertContains('Legacy Sabuni', $names);
    }

    public function test_products_and_stock_are_independent_per_branch(): void
    {
        $branchB = $this->createBranchB();

        $aId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 10, 'X1');
        $bId = $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3, 'X1');
        $this->assertNotSame($aId, $bId);

        $listA = $this->withBranch($this->bossToken, $this->defaultBranch->id)->getJson('/api/bidhaa')->assertOk();
        $namesA = collect($listA->json('data'))->pluck('name')->all();
        $this->assertContains('Sabuni A', $namesA);
        $this->assertNotContains('Sabuni B', $namesA);

        $listB = $this->withBranch($this->bossToken, $branchB->id)->getJson('/api/bidhaa')->assertOk();
        $namesB = collect($listB->json('data'))->pluck('name')->all();
        $this->assertContains('Sabuni B', $namesB);
        $this->assertNotContains('Sabuni A', $namesB);
        $this->assertNotContains('Legacy Sabuni', $namesB);

        // Sale in branch A only moves branch A stock.
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $aId, 'idadi' => 2, 'bei' => 1500])
            ->assertOk();

        $this->assertEqualsWithDelta(8.0, (float) DB::table('bidhaas')->where('id', $aId)->value('idadi'), 0.001);
        $this->assertEqualsWithDelta(3.0, (float) DB::table('bidhaas')->where('id', $bId)->value('idadi'), 0.001);

        // Sale/History rows are stamped with branch A.
        $this->assertSame((int) $this->defaultBranch->id, (int) DB::table('mauzos')->where('bidhaa_id', $aId)->value('branch_id'));
        $this->assertGreaterThan(0, DB::table('bidhaa_histories')->where('bidhaa_id', $aId)->where('branch_id', $this->defaultBranch->id)->count());
        $this->assertSame(0, DB::table('bidhaa_histories')->where('bidhaa_id', $aId)->where('branch_id', $branchB->id)->count());
    }

    public function test_purchase_in_branch_b_does_not_change_branch_a_stock(): void
    {
        $branchB = $this->createBranchB();
        $aId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 10);
        $bId = $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);

        $this->withBranch($this->bossToken, $branchB->id)
            ->postJson('/api/manunuzi', [
                'bidhaa_id' => $bId, 'idadi' => 5, 'bei_nunua' => 1000,
                'bei_kuuza' => 1500, 'bei_type' => 'rejareja',
            ])
            ->assertOk();

        $this->assertEqualsWithDelta(8.0, (float) DB::table('bidhaas')->where('id', $bId)->value('idadi'), 0.001);
        $this->assertEqualsWithDelta(10.0, (float) DB::table('bidhaas')->where('id', $aId)->value('idadi'), 0.001);
        $this->assertSame((int) $branchB->id, (int) DB::table('manunuzis')->where('bidhaa_id', $bId)->value('branch_id'));
    }

    public function test_employee_cannot_access_unassigned_branch(): void
    {
        $branchB = $this->createBranchB();

        // Employee is only assigned to the default branch (migration backfill).
        $this->withBranch($this->employeeToken, $branchB->id)
            ->getJson('/api/bidhaa')
            ->assertStatus(403);

        $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->getJson('/api/bidhaa')
            ->assertOk();

        // Employees cannot create branches or use combined mode.
        $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->postJson('/api/branches', ['name' => 'Haramu'])
            ->assertStatus(403);

        $this->withBranch($this->employeeToken, 'all')
            ->getJson('/api/branches/combined')
            ->assertStatus(403);
    }

    public function test_assigning_employee_to_branch_grants_access(): void
    {
        $branchB = $this->createBranchB();

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->putJson('/api/wafanyakazi/' . $this->employee->id . '/branches', [
                'branch_ids'        => [$branchB->id],
                'primary_branch_id' => $branchB->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.branch_ids.0', $branchB->id);

        $this->withBranch($this->employeeToken, $branchB->id)
            ->getJson('/api/bidhaa')
            ->assertOk();
    }

    public function test_new_employee_can_be_created_with_branch_assignment(): void
    {
        $branchB = $this->createBranchB();

        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/wafanyakazi', [
                'jina'       => 'Mfanyakazi Mpya',
                'jinsia'     => 'Mwanamke',
                'username'   => 'mf2',
                'password'   => 'secret1',
                'simu'       => '0712000002',
                'branch_ids' => [$branchB->id],
            ]);
        $res->assertCreated();
        // NOTE: create goes through the branch scope, so the new mf2 (assigned
        // to B only) is not visible from branch A. Check the pivot directly.
        $newId = (int) DB::table('wafanyakazis')->where('username', 'mf2')->value('id');
        $this->assertDatabaseHas('branch_mfanyakazi', [
            'branch_id'     => $branchB->id,
            'mfanyakazi_id' => $newId,
        ]);
    }

    public function test_switch_remembers_preferred_branch(): void
    {
        $branchB = $this->createBranchB();
        $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $branchB->id . '/switch')
            ->assertOk();

        $this->assertSame(
            (int) $branchB->id,
            (int) DB::table('users')->where('id', $this->boss->id)->value('preferred_branch_id')
        );

        // No header now resolves to the remembered branch B.
        $res = $this->withBranch($this->bossToken, null)->getJson('/api/bidhaa')->assertOk();
        $names = collect($res->json('data'))->pluck('name')->all();
        $this->assertContains('Sabuni B', $names);
        $this->assertNotContains('Legacy Sabuni', $names);
    }

    public function test_combined_report_totals_across_branches_boss_only(): void
    {
        $branchB = $this->createBranchB();
        $aId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 10);
        $bId = $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 10);

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $aId, 'idadi' => 2, 'bei' => 1500])->assertOk();
        $this->withBranch($this->bossToken, $branchB->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $bId, 'idadi' => 1, 'bei' => 1500])->assertOk();

        $today = Carbon::today()->format('Y-m-d');
        $res = $this->withBranch($this->bossToken, 'all')
            ->getJson('/api/branches/combined?from=' . $today . '&to=' . $today)
            ->assertOk();

        // Legacy sale (3000, default branch) + A sale 3000 + B sale 1500.
        $this->assertEqualsWithDelta(7500.0, (float) $res->json('data.totals.sales'), 0.001);
        $byBranch = collect($res->json('data.branches'))->keyBy('id');
        $this->assertEqualsWithDelta(6000.0, (float) $byBranch[$this->defaultBranch->id]['sales'], 0.001);
        $this->assertEqualsWithDelta(1500.0, (float) $byBranch[$branchB->id]['sales'], 0.001);

        // Writes are blocked in combined mode.
        $this->withBranch($this->bossToken, 'all')
            ->postJson('/api/bidhaa', [
                'jina' => 'Haramu', 'aina' => 'Usafi', 'idadi' => 1,
                'bei_nunua' => 100, 'bei_kuuza' => 200,
            ])
            ->assertStatus(403);
    }

    public function test_default_branch_cannot_be_deactivated_or_deleted_and_nonempty_branch_cannot_be_deleted(): void
    {
        $branchB = $this->createBranchB();

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $this->defaultBranch->id . '/deactivate')
            ->assertStatus(422);

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $this->defaultBranch->id)
            ->assertStatus(422);

        $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $branchB->id)
            ->assertStatus(422);
    }

    public function test_branch_delete_requires_correct_password(): void
    {
        $branchB = $this->createBranchB(); // empty branch

        // No password: refused, branch untouched.
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $branchB->id)
            ->assertStatus(422);
        $this->assertDatabaseHas('branches', ['id' => $branchB->id]);

        // Wrong password: refused.
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $branchB->id, ['password' => 'wrong-password'])
            ->assertStatus(403);
        $this->assertDatabaseHas('branches', ['id' => $branchB->id]);

        // Correct password (boss password is "secret" in fixtures): deleted
        // (soft-deleted — it can still be retrieved).
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $branchB->id, ['password' => 'secret'])
            ->assertOk();
        $this->assertSoftDeleted('branches', ['id' => $branchB->id]);
    }

    public function test_deleted_branch_can_be_retrieved_and_main_branch_is_protected(): void
    {
        $branchB = $this->createBranchB();
        $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);

        // Main (default) branch cannot be turned off, deactivated or deleted —
        // even with the correct password.
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->putJson('/api/branches/' . $this->defaultBranch->id, ['name' => 'Main', 'is_active' => false])
            ->assertStatus(422);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $this->defaultBranch->id . '/deactivate')
            ->assertStatus(422);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $this->defaultBranch->id, ['password' => 'secret'])
            ->assertStatus(422);
        $this->assertTrue((bool) $this->defaultBranch->fresh()->is_active);
        $this->assertNotSoftDeleted('branches', ['id' => $this->defaultBranch->id]);

        // Product-bearing branch B cannot be deleted even with password...
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $branchB->id, ['password' => 'secret'])
            ->assertStatus(422);

        // ...so use an empty branch for the delete/restore cycle.
        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches', ['name' => 'Tawi la Muda', 'code' => 'TMP']);
        $res->assertCreated();
        $tmpId = (int) $res->json('data.id');

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->deleteJson('/api/branches/' . $tmpId, ['password' => 'secret'])
            ->assertOk();
        $this->assertSoftDeleted('branches', ['id' => $tmpId]);

        // Gone from the active list, visible in the trashed list.
        $list = $this->withBranch($this->bossToken, $this->defaultBranch->id)->getJson('/api/branches')->assertOk();
        $this->assertNotContains('Tawi la Muda', collect($list->json('data'))->pluck('name')->all());
        $trashed = $this->withBranch($this->bossToken, $this->defaultBranch->id)->getJson('/api/branches/trashed')->assertOk();
        $this->assertContains('Tawi la Muda', collect($trashed->json('data'))->pluck('name')->all());

        // Employees cannot restore; the boss can.
        $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $tmpId . '/restore')
            ->assertStatus(403);

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $tmpId . '/restore')
            ->assertOk()
            ->assertJsonPath('data.name', 'Tawi la Muda');
        $this->assertNotSoftDeleted('branches', ['id' => $tmpId]);

        // Restoring a branch that is not deleted is a conflict.
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches/' . $tmpId . '/restore')
            ->assertStatus(404);
    }

    public function test_web_switch_sets_session_branch(): void
    {
        $branchB = $this->createBranchB();
        $this->defaultHeaders = [];
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();

        $this->actingAs($this->boss, 'web')
            ->post(route('branches.switch'), ['branch_id' => $branchB->id])
            ->assertRedirect();

        $this->assertSame($branchB->id, (int) session('active_branch_id'));
        $this->assertSame(
            (int) $branchB->id,
            (int) DB::table('users')->where('id', $this->boss->id)->value('preferred_branch_id')
        );
    }

    public function test_web_boss_can_create_branch_via_form(): void
    {
        $this->defaultHeaders = [];
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();

        $this->actingAs($this->boss, 'web')
            ->post(route('branches.store'), ['name' => 'Tawi la Web', 'code' => 'WEB1'])
            ->assertRedirect(route('branches.index'));

        $this->assertDatabaseHas('branches', [
            'company_id' => $this->company->id,
            'name'       => 'Tawi la Web',
            'code'       => 'WEB1',
            'is_default' => 0,
        ]);
    }

    public function test_web_employee_registration_assigns_selected_branch_and_lands_there(): void
    {
        $branchB = $this->createBranchB();
        $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);
        $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 5);

        $this->defaultHeaders = [];
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();

        // Boss is working in branch A but registers the employee to branch B.
        $this->actingAs($this->boss, 'web')
            ->withSession(['active_branch_id' => $this->defaultBranch->id])
            ->from(route('wafanyakazi.index'))
            ->post(route('wafanyakazi.store'), [
                'jina'      => 'Mfanyakazi wa B',
                'jinsia'    => 'Mwanaume',
                'username'  => 'mfb',
                'password'  => 'secret1',
                'simu'      => '0712000003',
                'branch_id' => $branchB->id,
                'getini'    => 'ingia',
            ])
            ->assertRedirect(route('wafanyakazi.index'));

        $new = Wafanyakazi::withoutGlobalScope('branch')->where('username', 'mfb')->firstOrFail();
        $this->assertSame((int) $branchB->id, (int) $new->branch_id);
        $this->assertSame((int) $branchB->id, (int) $new->preferred_branch_id);
        $this->assertDatabaseHas('branch_mfanyakazi', [
            'branch_id'     => $branchB->id,
            'mfanyakazi_id' => $new->id,
            'is_primary'    => 1,
        ]);

        $token = $new->createToken('test')->plainTextToken;

        // Lands in branch B by default (no header)...
        $res = $this->withBranch($token, null)->getJson('/api/bidhaa')->assertOk();
        $names = collect($res->json('data'))->pluck('name')->all();
        $this->assertContains('Sabuni B', $names);
        $this->assertNotContains('Sabuni A', $names);
        $this->assertNotContains('Legacy Sabuni', $names);

        // ...and branch A is forbidden.
        $this->withBranch($token, $this->defaultBranch->id)
            ->getJson('/api/bidhaa')
            ->assertStatus(403);
    }

    public function test_api_employee_registration_with_singular_branch_id(): void
    {
        $branchB = $this->createBranchB();

        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/wafanyakazi', [
                'jina'      => 'Mfanyakazi wa API',
                'jinsia'    => 'Mwanamke',
                'username'  => 'mfapi',
                'password'  => 'secret1',
                'simu'      => '0712000004',
                'branch_id' => $branchB->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.branch_ids.0', $branchB->id);

        $new = Wafanyakazi::withoutGlobalScope('branch')->where('username', 'mfapi')->firstOrFail();
        $this->assertSame((int) $branchB->id, (int) $new->preferred_branch_id);
    }

    public function test_employee_without_pivot_uses_primary_branch(): void
    {
        $branchB = $this->createBranchB();
        $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 3);

        // Simulate a legacy web registration: no pivot rows, primary = B.
        DB::table('branch_mfanyakazi')->where('mfanyakazi_id', $this->employee->id)->delete();
        DB::table('wafanyakazis')->where('id', $this->employee->id)->update([
            'branch_id'           => $branchB->id,
            'preferred_branch_id' => $branchB->id,
        ]);

        $this->withBranch($this->employeeToken, $branchB->id)
            ->getJson('/api/bidhaa')
            ->assertOk();

        $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->getJson('/api/bidhaa')
            ->assertStatus(403);

        $res = $this->withBranch($this->employeeToken, null)->getJson('/api/bidhaa')->assertOk();
        $names = collect($res->json('data'))->pluck('name')->all();
        $this->assertContains('Sabuni B', $names);
        $this->assertNotContains('Legacy Sabuni', $names);
    }

    public function test_sales_receipt_numbers_follow_branch(): void
    {
        $branchB = $this->createBranchB(); // code DAR
        $today = now()->format('Ymd');

        $aId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 20);
        $bId = $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 20);

        $sale = fn ($token, $branch, $bidhaa) => $this->withBranch($token, $branch)
            ->postJson('/api/mauzo', ['bidhaa_id' => $bidhaa, 'idadi' => 1, 'bei' => 1500])
            ->assertOk()->json('receipt_no');

        // Default branch keeps the legacy format and sequence.
        $this->assertSame("MS-{$today}-0001", $sale($this->bossToken, $this->defaultBranch->id, $aId));
        $this->assertSame("MS-{$today}-0002", $sale($this->bossToken, $this->defaultBranch->id, $aId));

        // Branch B has its own sequence, identified by its code.
        $this->assertSame("MS-DAR-{$today}-0001", $sale($this->bossToken, $branchB->id, $bId));
        $this->assertSame("MS-DAR-{$today}-0002", $sale($this->bossToken, $branchB->id, $bId));

        // A branch without a code falls back to B{id}.
        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/branches', ['name' => 'Tawi C']);
        $res->assertCreated();
        $branchC = Branch::where('name', 'Tawi C')->firstOrFail();
        $cId = $this->createProduct($this->bossToken, $branchC->id, 'Sabuni C', 5);
        $this->assertSame("MS-B{$branchC->id}-{$today}-0001", $sale($this->bossToken, $branchC->id, $cId));

        // Order numbers (which become sale receipts for order sales) follow the branch too.
        $service = app(\App\Services\BranchService::class);
        $this->assertSame("ORD-{$today}-0001", $service->nextOrderNumber($this->company->id, $this->defaultBranch->id));
        $orderNo = $service->nextOrderNumber($this->company->id, $branchB->id);
        $this->assertSame("ORD-DAR-{$today}-0001", $orderNo);
        DB::table('orders')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id,
            'order_number' => $orderNo, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame("ORD-DAR-{$today}-0002", $service->nextOrderNumber($this->company->id, $branchB->id));
    }

    public function test_matawi_yote_consolidated_sections_profit_debts_and_stock(): void
    {
        $branchB = $this->createBranchB();
        $now = now()->format('Y-m-d H:i:s');
        $yesterday = now()->subDay()->format('Y-m-d H:i:s');
        $mk = function (string $name, int $branchId, float $qty) use ($now) {
            return (int) DB::table('bidhaas')->insertGetId([
                'company_id' => $this->company->id, 'branch_id' => $branchId,
                'jina' => $name, 'aina' => 'Usafi', 'idadi' => $qty,
                'bei_nunua' => 1000, 'bei_kuuza' => 1500,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        };

        $aId = $mk('Sabuni A', $this->defaultBranch->id, 20);
        $bId = $mk('Sabuni B', $branchB->id, 20);
        $mk('Sabuni', $this->defaultBranch->id, 5);
        $mk('Sabuni', $branchB->id, 5);
        $mk('Low', $branchB->id, 5);
        $mk('Out', $branchB->id, 0);

        // Sales via API today: A qty2, B qty1 (+ legacy 3000 seeded in setUp).
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $aId, 'idadi' => 2, 'bei' => 1500])->assertOk();
        $this->withBranch($this->bossToken, $branchB->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $bId, 'idadi' => 1, 'bei' => 1500])->assertOk();

        // Backdated B sale: excluded from today's period, included in yesterday..today.
        DB::table('mauzos')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id, 'bidhaa_id' => $bId,
            'idadi' => 2, 'bei' => 2000, 'jumla' => 4000,
            'created_at' => $yesterday, 'updated_at' => $yesterday,
        ]);

        // Expense in A today.
        DB::table('matumizis')->insert([
            'company_id' => $this->company->id, 'branch_id' => $this->defaultBranch->id,
            'aina' => 'Usafiri', 'gharama' => 200,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Customer debts outstanding + one repayment in B.
        $debtA = (int) DB::table('madenis')->insertGetId([
            'company_id' => $this->company->id, 'branch_id' => $this->defaultBranch->id,
            'bidhaa_id' => 1, 'idadi' => 4, 'bei' => 1500, 'jumla' => 6000, 'baki' => 4000,
            'jina_mkopaji' => 'A', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $debtB = (int) DB::table('madenis')->insertGetId([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id,
            'bidhaa_id' => $bId, 'idadi' => 10, 'bei' => 1500, 'jumla' => 15000, 'baki' => 14500,
            'jina_mkopaji' => 'B', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('marejeshos')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id, 'madeni_id' => $debtB,
            'kiasi' => 500, 'tarehe' => now()->toDateString(),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Purchases in B: paid 5000 + supplier debt 7000 outstanding.
        DB::table('manunuzis')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id, 'bidhaa_id' => $bId,
            'idadi' => 5, 'bei' => 5000, 'status' => 'final', 'deni_lililobaki' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('manunuzis')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchB->id, 'bidhaa_id' => $bId,
            'idadi' => 7, 'bei' => 7000, 'status' => 'final', 'deni_lililobaki' => 7000,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $today = now()->format('Y-m-d');
        $yday = now()->subDay()->format('Y-m-d');
        $res = $this->withBranch($this->bossToken, 'all')
            ->getJson("/api/branches/combined?from={$today}&to={$today}")
            ->assertOk();

        $s = $res->json('data.totals.sections');

        // Sales: legacy 3000 + A 3000 + B 1500 = 7500 (backdated excluded).
        $this->assertEqualsWithDelta(7500, $s['mauzo']['period'], 0.001);
        $this->assertEqualsWithDelta(7500, $s['mauzo']['today'], 0.001);

        // Profit (existing formula): A (6000-4000-200)=1800, B (1500-1000)=500.
        $this->assertEqualsWithDelta(2300, $s['faida']['period'], 0.001);
        $this->assertEqualsWithDelta(200, $s['matumizi']['period'], 0.001);

        // Debts: outstanding is current baki, repayments are period cash in.
        $this->assertEqualsWithDelta(18500, $s['madeni']['customer_outstanding'], 0.001); // 4000 + 14500
        $this->assertEqualsWithDelta(7000, $s['madeni']['supplier_outstanding'], 0.001);
        $this->assertEqualsWithDelta(500, $s['madeni']['repayments']['period'], 0.001);

        // Purchases include both B rows; supplier outstanding tracked separately.
        $this->assertEqualsWithDelta(12000, $s['manunuzi']['period'], 0.001);
        $this->assertEqualsWithDelta(7000, $s['manunuzi']['supplier_outstanding'], 0.001);

        // Stock: 7 rows, 6 distinct products, qty 72 after sales, cost value 72×1000.
        $this->assertSame(7, $s['bidhaa']['count']);
        $this->assertSame(6, $s['bidhaa']['unique_count']);
        $this->assertEqualsWithDelta(72, $s['bidhaa']['total_quantity'], 0.001);
        $this->assertEqualsWithDelta(72000, $s['bidhaa']['stock_value_cost'], 0.001);
        $this->assertEqualsWithDelta(72000, $s['capital']['total'], 0.001);
        $this->assertSame(3, $s['bidhaa']['low_stock']);
        $this->assertSame(1, $s['bidhaa']['out_stock']);

        // Date filter widened to yesterday includes the backdated B sale.
        $res2 = $this->withBranch($this->bossToken, 'all')
            ->getJson("/api/branches/combined?from={$yday}&to={$today}")
            ->assertOk();
        $this->assertEqualsWithDelta(11500, $res2->json('data.totals.sections.mauzo.period'), 0.001);

        // Per-branch rows sum to the totals (no double-counting).
        $byId = collect($res->json('data.branches'))->keyBy('id');
        $this->assertEqualsWithDelta(6000, $byId[$this->defaultBranch->id]['sales'], 0.001);
        $this->assertEqualsWithDelta(1500, $byId[$branchB->id]['sales'], 0.001);
        $this->assertEqualsWithDelta(1800, $byId[$this->defaultBranch->id]['profit_period'], 0.001);
        $this->assertEqualsWithDelta(500, $byId[$branchB->id]['profit_period'], 0.001);
    }

    public function test_matawi_yote_web_page_boss_only(): void
    {
        $branchB = $this->createBranchB();
        $aId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Sabuni A', 10);
        $bId = $this->createProduct($this->bossToken, $branchB->id, 'Sabuni B', 10);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $aId, 'idadi' => 2, 'bei' => 1500])->assertOk();
        $this->withBranch($this->bossToken, $branchB->id)
            ->postJson('/api/mauzo', ['bidhaa_id' => $bId, 'idadi' => 1, 'bei' => 1500])->assertOk();

        $this->defaultHeaders = [];
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();

        $today = now()->format('Y-m-d');
        $this->actingAs($this->boss, 'web')
            ->get(route('matawi-yote') . "?from={$today}&to={$today}")
            ->assertOk()
            ->assertSee('Matawi Yote')
            ->assertSee('Muhtasari wa Biashara')
            ->assertSee('7,500'); // legacy 3000 + A 3000 + B 1500

        // Employees are redirected back to their branches page.
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();
        $this->actingAs($this->employee, 'mfanyakazi')
            ->get(route('matawi-yote'))
            ->assertRedirect(route('branches.index'));
    }

    public function test_login_response_includes_authorized_branches(): void
    {
        $res = $this->postJson('/api/login', [
            'username' => 'boss1',
            'password' => 'secret',
            'guard'    => 'auto',
        ]);
        $res->assertOk()
            ->assertJsonPath('user.branch_id', $this->defaultBranch->id)
            ->assertJsonPath('user.branches.0.name', 'Duka Kuu')
            ->assertJsonPath('user.can_view_all_branches', true);
    }

    public function test_other_company_branch_is_never_accessible(): void
    {
        $other = Company::create(['company_name' => 'Kampuni Nyingine', 'owner_name' => 'X']);
        // Company boot created its default branch automatically.
        $otherBranch = Branch::where('company_id', $other->id)->first();
        $this->assertNotNull($otherBranch, 'New company must get a default branch automatically');

        // Another company's branch is indistinguishable from nonexistent (404).
        $this->withBranch($this->bossToken, $otherBranch->id)
            ->getJson('/api/bidhaa')
            ->assertStatus(404);
    }

    /* ─────────────────── schema ─────────────────── */

    /**
     * Full production columns for uzalishajis / stock-take tables
     * (+ branch_id), used by the mobile API module tests below.
     */
private function kopeshaPayload(int $productId, array $extra = []): array
    {
        return array_merge([
            'bidhaa_id' => $productId,
            'idadi' => 1.0,
            'bei' => 1500,
            'bei_type' => 'rejareja',
            'punguzo' => 0,
            'punguzo_aina' => 'bidhaa',
            'jumla' => 1500,
            'jina_mkopaji' => 'Mkopaji Mpya',
            'simu' => '0712345678',
            'tarehe_malipo' => '2026-12-18',
        ], $extra);
    }

    public function test_kopesha_new_borrower(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K1', 10);
        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId));
        $res->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, (int) DB::table('madenis')->where('bidhaa_id', $productId)->count());
        $this->assertEqualsWithDelta(9, (float) DB::table('bidhaas')->where('id', $productId)->value('idadi'), 0.001);
    }

    public function test_kopesha_existing_customer(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K2', 10);
        $cust = $this->withBranch($this->bossToken, $this->defaultBranch->id)->postJson('/api/wateja', [
            'jina' => 'Mteja Aliyeopo', 'simu' => '0712987654',
        ]);
        $cust->assertCreated();
        $customerId = (int) $cust->json('data.id');

        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId, [
            'jina_mkopaji' => 'Mteja Aliyeopo',
            'simu' => '0712987654',
            'mteja_id' => $customerId,
        ]));
        $res->assertOk()->assertJsonPath('success', true);
    }

    public function test_kopesha_as_employee(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K4', 10);
        $res = $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId));
        $res->assertOk()->assertJsonPath('success', true);
    }

    public function test_kopesha_combined_mode_blocked(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K5', 10);
        $res = $this->withBranch($this->bossToken, 'all')
            ->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId));
        // Combined mode is read-only: expect a clean 403, not a 500.
        $this->assertContains($res->status(), [403, 422]);
    }

    public function test_kopesha_backdated(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K3', 10);
        $res = $this->withBranch($this->bossToken, $this->defaultBranch->id)->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId, [
            'is_backdate' => 1,
            'backdate' => '2026-12-01',
        ]));
        $res->assertOk()->assertJsonPath('success', true);
    }

    public function test_kopesha_works_without_madenis_branch_column(): void
    {
        // Schema-drift safety: if a deployment lacks madenis.branch_id,
        // kopesha must still succeed (trait stamps what it can).
        if (\Illuminate\Support\Facades\Schema::hasColumn('madenis', 'branch_id')) {
            try {
                \Illuminate\Support\Facades\Schema::table('madenis', function (Blueprint $t) {
                    $t->dropIndex('madenis_branch_id_index');
                });
            } catch (\Throwable $e) {
            }
            \Illuminate\Support\Facades\Schema::table('madenis', function (Blueprint $t) {
                $t->dropColumn('branch_id');
            });
        }
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K6', 10);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(1, (int) DB::table('madenis')->where('bidhaa_id', $productId)->count());
    }

    public function test_business_report_sales_and_manunuzi_types(): void
    {
        $sales = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/uchambuzi/business-report', [
                'report_type' => 'sales',
                'date_range' => 'custom',
                'from' => '2020-01-01',
                'to' => '2030-01-01',
            ]);
        $sales->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reportType', 'sales');
        $this->assertGreaterThanOrEqual(3000, (float) $sales->json('data.totalSales'));

        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Ripoti Bidhaa', 5);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/manunuzi', [
                'bidhaa_id' => $productId, 'idadi' => 2, 'bei_nunua' => 1000,
                'bei_kuuza' => 1500, 'bei_type' => 'rejareja',
            ])->assertOk();

        $purchases = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/uchambuzi/business-report', [
                'report_type' => 'manunuzi',
                'date_range' => 'custom',
                'from' => '2020-01-01',
                'to' => '2030-01-01',
            ]);
        $purchases->assertOk()
            ->assertJsonPath('data.reportType', 'manunuzi');
        $this->assertGreaterThan(0, (float) $purchases->json('data.totalCost'));
    }

    public function test_kopesha_without_actor_columns_on_madenis(): void
    {
        // Production madenis predates user_id/mfanyakazi_id (the web POS
        // kopesha path never writes them). Simulate that schema: drop
        // both columns, then a credit sale must still succeed.
        foreach (['user_id', 'mfanyakazi_id'] as $col) {
            if (Schema::hasColumn('madenis', $col)) {
                Schema::table('madenis', function (Blueprint $t) use ($col) {
                    $t->dropColumn($col);
                });
            }
        }
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa K7', 10);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo/kopesha', $this->kopeshaPayload($productId))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(1, (int) DB::table('madenis')->where('bidhaa_id', $productId)->count());
    }

    public function test_sales_summary_includes_today_profit_for_boss_only(): void
    {
        $productId = $this->createProduct($this->bossToken, $this->defaultBranch->id, 'Dawa Faida', 10);
        $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->postJson('/api/mauzo', [
                'bidhaa_id' => $productId, 'idadi' => 2, 'bei' => 1500,
                'jumla' => 3000, 'lipa_kwa' => 'cash',
            ])->assertOk();

        $boss = $this->withBranch($this->bossToken, $this->defaultBranch->id)
            ->getJson('/api/mauzo?range=today');
        $boss->assertOk();
        // 1000 from this sale + 1000 from the seeded legacy sale (also today).
        $this->assertEqualsWithDelta(2000, (float) $boss->json('summary.today_profit'), 0.001);

        $employee = $this->withBranch($this->employeeToken, $this->defaultBranch->id)
            ->getJson('/api/mauzo?range=today');
        $employee->assertOk();
        $this->assertNull($employee->json('summary.today_profit'));
    }

    private function createMobileModuleTables(): void
    {
        // The base fixtures only stub uzalishajis/stock tables; recreate
        // them with the production columns (+ branch_id from the trait).
        Schema::dropIfExists('uzalishaji_gharama');
        Schema::dropIfExists('uzalishajis');
        Schema::create('uzalishajis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('mtumiaji_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->date('tarehe')->nullable();
            $t->string('jina')->nullable();
            $t->string('aina_bidhaa')->nullable();
            $t->text('maelezo')->nullable();
            $t->decimal('jumla_gharama', 12, 2)->default(0);
            $t->decimal('idadi_iliyozalishwa', 12, 2)->default(0);
            $t->string('kipimo')->nullable();
            $t->decimal('gharama_kwa_moja', 12, 2)->default(0);
            $t->decimal('bei_kununua_ilipendekezwa', 12, 2)->default(0);
            $t->decimal('bei_kuuza_ilichaguliwa', 12, 2)->nullable();
            $t->decimal('faida_kwa_moja', 12, 2)->nullable();
            $t->decimal('asilimia_faida', 12, 2)->nullable();
            $t->decimal('faida_ya_jumla', 12, 2)->nullable();
            $t->string('status')->nullable();
            $t->boolean('imekamilika')->default(false);
            $t->timestamps();
        });
        Schema::create('uzalishaji_gharama', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('uzalishaji_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('jina')->nullable();
            $t->string('kundi')->nullable();
            $t->decimal('kiasi', 12, 2)->default(1);
            $t->decimal('gharama', 12, 2)->default(0);
            $t->timestamps();
        });

        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_take_unmatched');
        Schema::dropIfExists('stock_take_items');
        Schema::dropIfExists('stock_takes');
        Schema::create('stock_takes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('reference')->nullable();
            $t->string('title')->nullable();
            $t->string('status', 20)->default('counting');
            $t->unsignedBigInteger('previous_take_id')->nullable();
            $t->unsignedBigInteger('started_by_id')->nullable();
            $t->string('started_by_guard', 20)->nullable();
            $t->string('started_by_name')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->string('closed_by_name')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->text('notes')->nullable();
            $t->json('summary')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->string('applied_by_name')->nullable();
            $t->timestamps();
        });
        Schema::create('stock_take_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('stock_take_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->string('product_name')->nullable();
            $t->string('unit')->nullable();
            $t->string('category')->nullable();
            $t->string('barcode')->nullable();
            $t->decimal('purchase_price', 14, 2)->default(0);
            $t->decimal('sell_price', 14, 2)->default(0);
            $t->decimal('system_qty', 14, 2)->default(0);
            $t->decimal('physical_qty', 14, 2)->nullable();
            $t->boolean('is_unavailable')->default(false);
            $t->decimal('previous_qty', 14, 2)->nullable();
            $t->timestamp('previous_counted_at')->nullable();
            $t->decimal('received_qty', 14, 2)->default(0);
            $t->decimal('sold_qty', 14, 2)->default(0);
            $t->decimal('returns_in_qty', 14, 2)->default(0);
            $t->decimal('returns_out_qty', 14, 2)->default(0);
            $t->decimal('adjustments_qty', 14, 2)->default(0);
            $t->decimal('expected_qty', 14, 2)->nullable();
            $t->decimal('diff_system', 14, 2)->nullable();
            $t->decimal('diff_expected', 14, 2)->nullable();
            $t->decimal('variance', 14, 2)->nullable();
            $t->string('status', 30)->default('NOT_COUNTED');
            $t->timestamp('counted_at')->nullable();
            $t->string('counted_by')->nullable();
            $t->string('resolution', 30)->nullable();
            $t->text('resolution_note')->nullable();
            $t->string('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedBigInteger('adjustment_id')->nullable();
            $t->timestamps();
        });
        Schema::create('stock_take_unmatched', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('stock_take_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('name');
            $t->string('unit')->nullable();
            $t->string('category')->nullable();
            $t->string('barcode')->nullable();
            $t->decimal('quantity', 14, 2)->default(0);
            $t->text('notes')->nullable();
            $t->string('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('stock_take_id')->nullable();
            $t->unsignedBigInteger('stock_take_item_id')->nullable();
            $t->string('type', 30);
            $t->boolean('affects_expected')->default(false);
            $t->decimal('old_qty', 14, 2);
            $t->decimal('new_qty', 14, 2);
            $t->decimal('difference', 14, 2);
            $t->text('reason');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_guard', 20)->nullable();
            $t->string('user_name')->nullable();
            $t->timestamps();
        });
    }

    /* ─────────────────── helpers ─────────────────── */

    private function apiAs(?string $token, $branchId)
    {
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        $this->defaultHeaders = $headers;
        if ($this->app) {
            $this->app['auth']->forgetGuards();
            $this->app[\App\Services\BranchContext::class]->clear();
        }
        return $this;
    }

    private function boss()
    {
        return $this->apiAs($this->bossToken, $this->defaultBranch->id);
    }

    private function makeProduct(string $name, float $stock = 10, float $buy = 1000, float $sell = 1500): int
    {
        $res = $this->boss()->postJson('/api/bidhaa', [
            'jina' => $name, 'aina' => 'Usafi', 'kipimo' => '1kg',
            'idadi' => $stock, 'bei_nunua' => $buy, 'bei_kuuza' => $sell,
        ]);
        $res->assertCreated();
        return (int) $res->json('data.id');
    }

    /* ─────────────────── app version ─────────────────── */

    public function test_app_version_endpoint_is_public_and_reports_update(): void
    {
        $res = $this->getJson('/api/app/version?build=1');
        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.update_available', true)
            ->assertJsonPath('data.arm64_url', fn ($v) => is_string($v) && $v !== '');
        $this->assertNotEmpty($res->json('data.latest_version'));
        $this->assertNotEmpty($res->json('version')); // legacy top-level alias
    }

    public function test_app_version_publish_is_boss_only_and_prevents_downgrade(): void
    {
        $manifest = public_path('downloads/mauzosheet-update.json');
        $existedBefore = is_file($manifest);
        $original = $existedBefore ? file_get_contents($manifest) : null;

        try {
            $this->apiAs($this->employeeToken, $this->defaultBranch->id)
                ->postJson('/api/app/version/publish', [
                    'version' => '9.9.9', 'build_number' => 999,
                ])
                ->assertStatus(403);

            $this->boss()->postJson('/api/app/version/publish', [
                'version' => '1.0.4', 'build_number' => 4,
                'notes' => 'Toleo jipya', 'mandatory' => false,
            ])->assertOk()->assertJsonPath('data.version', '1.0.4');

            $this->getJson('/api/app/version?build=3')
                ->assertOk()
                ->assertJsonPath('data.latest_version', '1.0.4')
                ->assertJsonPath('data.latest_build_number', 4)
                ->assertJsonPath('data.update_available', true);

            // Downgrade publishing is refused.
            $this->boss()->postJson('/api/app/version/publish', [
                'version' => '1.0.3', 'build_number' => 3,
            ])->assertStatus(422);
        } finally {
            if ($original !== null) {
                file_put_contents($manifest, $original);
            } elseif (is_file($manifest)) {
                unlink($manifest);
            }
        }
    }

    /* ─────────────────── mengineyo ─────────────────── */

    public function test_mengineyo_crud_and_summary(): void
    {
        $this->boss()->postJson('/api/mengineyo', [
            'chanzo' => 'Huduma ya usafiri', 'kiasi' => 5000,
            'tarehe' => '2026-12-01', 'maelezo' => 'Test',
        ])->assertCreated()->assertJsonPath('success', true);
        $id = (int) DB::table('mengineyo')->where('chanzo', 'Huduma ya usafiri')->value('id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame(
            (int) $this->defaultBranch->id,
            (int) DB::table('mengineyo')->where('id', $id)->value('branch_id')
        );

        $this->boss()->postJson('/api/mengineyo/banking', [
            'benki' => 'CRDB', 'kiasi' => 20000, 'tarehe' => '2026-12-02',
        ])->assertCreated();

        $res = $this->boss()->getJson('/api/mengineyo?start_date=2026-12-01&end_date=2026-12-31');
        $res->assertOk()
            ->assertJsonPath('summary.mapato_mengineyo', 5000)
            ->assertJsonPath('summary.total_banked', 20000)
            ->assertJsonPath('mapato.data.0.chanzo', 'Huduma ya usafiri');
        $this->assertContains('CRDB', $res->json('banks'));

        $this->boss()->putJson('/api/mengineyo/' . $id, [
            'chanzo' => 'Huduma ya usafiri', 'kiasi' => 6000,
            'tarehe' => '2026-12-01',
        ])->assertOk();
        $this->assertEqualsWithDelta(6000, (float) DB::table('mengineyo')->where('id', $id)->value('kiasi'), 0.001);

        $bankId = (int) DB::table('banking')->where('benki', 'CRDB')->value('id');
        $this->boss()->deleteJson('/api/mengineyo/banking/' . $bankId)->assertOk();
        $this->assertDatabaseMissing('banking', ['id' => $bankId]);
    }

    /* ─────────────────── uzalishaji ─────────────────── */

    public function test_uzalishaji_is_boss_only_and_completion_adds_stock(): void
    {
        $payload = [
            'tarehe' => '2026-12-05', 'jina' => 'Batch ya Sabuni',
            'aina_bidhaa' => 'Sabuni', 'idadi' => 50, 'kipimo' => 'pcs',
            'gharama' => [
                ['jina' => 'Mafuta', 'kundi' => 'malighafi', 'kiasi' => 10, 'gharama' => 20000],
                ['jina' => 'Kazi', 'kundi' => 'mishahara', 'kiasi' => 1, 'gharama' => 10000],
            ],
        ];

        $this->apiAs($this->employeeToken, $this->defaultBranch->id)
            ->postJson('/api/uzalishaji', $payload)
            ->assertStatus(403);

        $res = $this->boss()->postJson('/api/uzalishaji', $payload);
        $res->assertOk()->assertJsonPath('success', true);
        $runId = (int) $res->json('data.id');
        $this->assertEqualsWithDelta(30000, (float) DB::table('uzalishajis')->where('id', $runId)->value('jumla_gharama'), 0.001);
        $this->assertEqualsWithDelta(600, (float) DB::table('uzalishajis')->where('id', $runId)->value('gharama_kwa_moja'), 0.001);

        $this->boss()->getJson('/api/uzalishaji?status=pending')
            ->assertOk()
            ->assertJsonPath('statistics.pending', 1)
            ->assertJsonPath('data.0.id', $runId);

        $this->boss()->postJson('/api/uzalishaji/' . $runId . '/complete', [
            'jina_bidhaa' => 'Sabuni ya Uzalishaji', 'kipimo' => 'pcs',
            'idadi' => 50, 'bei_nunua' => 600, 'bei_kuuza' => 1000,
        ])->assertOk()->assertJsonPath('success', true);

        $product = DB::table('bidhaas')->where('jina', 'Sabuni ya Uzalishaji')->first();
        $this->assertNotNull($product);
        $this->assertEqualsWithDelta(50, (float) $product->idadi, 0.001);
        $this->assertSame((int) $this->defaultBranch->id, (int) $product->branch_id);
        $this->assertSame((int) $product->id, (int) DB::table('uzalishajis')->where('id', $runId)->value('bidhaa_id'));

        $this->boss()->getJson('/api/uzalishaji/reports?period=monthly')
            ->assertOk()
            ->assertJsonPath('data.total_productions', 1)
            ->assertJsonPath('data.total_quantity', 50);
    }

    /* ─────────────────── stock taking ─────────────────── */

    public function test_stocktake_count_resolve_close_flow(): void
    {
        $this->apiAs($this->employeeToken, $this->defaultBranch->id)
            ->getJson('/api/stocktake')
            ->assertStatus(403);

        $res = $this->boss()->postJson('/api/stocktake', ['title' => 'Ukaguzi wa majaribio']);
        $res->assertCreated();
        $takeId = (int) $res->json('data.id');

        // Starting again while one is open is refused.
        $this->boss()->postJson('/api/stocktake')->assertStatus(422);

        $items = $this->boss()->getJson('/api/stocktake/' . $takeId . '/items')->assertOk();
        $legacy = collect($items->json('data'))->firstWhere('name', 'Legacy Sabuni');
        $this->assertNotNull($legacy, 'Stock taking must list ALL products');
        $itemId = (int) $legacy['id'];

        // Physical 15 vs system 20 = shortage.
        $this->boss()->postJson('/api/stocktake/' . $takeId . '/items/' . $itemId . '/count', [
            'physical_qty' => 15,
        ])->assertOk()->assertJsonPath('item.status', 'SHORTAGE');

        // Reconcile with a reason: stock is adjusted to the count.
        $this->boss()->postJson('/api/stocktake/' . $takeId . '/resolve', [
            'item_ids' => [$itemId], 'action' => 'adjusted',
            'note' => 'Sabuni iliharibika dukani',
        ])->assertOk();
        $this->assertEqualsWithDelta(15, (float) DB::table('bidhaas')->where('jina', 'Legacy Sabuni')->value('idadi'), 0.001);

        $this->boss()->postJson('/api/stocktake/' . $takeId . '/close')->assertOk();

        $index = $this->boss()->getJson('/api/stocktake')->assertOk();
        $this->assertNull($index->json('open'));
        $this->assertContains($takeId, collect($index->json('history'))->pluck('id')->all());
    }

    /* ─────────────────── purchases credit + payment ─────────────────── */

    public function test_purchase_credit_partial_payment_and_settlement(): void
    {
        $productId = $this->makeProduct('Dawa A', 10);

        $res = $this->boss()->postJson('/api/manunuzi', [
            'bidhaa_id' => $productId, 'idadi' => 2, 'bei_nunua' => 1000,
            'bei_kuuza' => 1500, 'bei_type' => 'rejareja',
            'saplaya' => 'SupplierZ', 'kiasi_kilicholipwa' => 400,
        ]);
        $res->assertOk()
            ->assertJsonPath('data.paymentStatus', 'nusu')
            ->assertJsonPath('data.paidAmount', 400)
            ->assertJsonPath('data.remainingDebt', 1600);
        $purchaseId = (int) $res->json('data.id');
        $this->assertEqualsWithDelta(12, (float) DB::table('bidhaas')->where('id', $productId)->value('idadi'), 0.001);

        // Overpayment is refused.
        $this->boss()->postJson('/api/manunuzi/' . $purchaseId . '/payment', [
            'amount' => 999999,
        ])->assertStatus(422);

        $this->boss()->postJson('/api/manunuzi/' . $purchaseId . '/payment', [
            'amount' => 1600,
        ])->assertOk()
            ->assertJsonPath('data.paymentStatus', 'imekamilika')
            ->assertJsonPath('data.remainingDebt', 0);

        // Batch purchase with partial payment: debt = total - paid.
        $res2 = $this->boss()->postJson('/api/manunuzi', [
            'saplaya' => 'SupplierZ', 'kiasi_kilicholipwa' => 1000,
            'items' => [
                ['bidhaa_id' => $productId, 'idadi' => 1, 'bei_nunua' => 1000, 'bei_kuuza' => 1500],
                ['bidhaa_id' => $productId, 'idadi' => 2, 'bei_nunua' => 2000, 'bei_kuuza' => 1500],
            ],
        ]);
        $res2->assertOk();
        $firstId = (int) $res2->json('data.id');
        $detail = $this->boss()->getJson('/api/manunuzi/' . $firstId)->assertOk();
        $remaining = collect($detail->json('batch'))->sum('remainingDebt');
        $this->assertEqualsWithDelta(2000, (float) $remaining, 0.001);

        // Payment-status filter sees only open purchases now.
        $open = $this->boss()->getJson('/api/manunuzi?payment_status=deni');
        $open->assertOk();
        $this->assertGreaterThan(0, $open->json('meta.total'));
    }

    /* ─────────────────── quick update + excel ─────────────────── */

    public function test_quick_update_partial_and_permission(): void
    {
        $productId = $this->makeProduct('Dawa B', 10);

        $this->boss()->patchJson('/api/bidhaa/' . $productId . '/quick-update', [
            'bei_kuuza' => 1800,
        ])->assertOk()->assertJsonPath('data.sellingPrice', 1800);

        // Untouched fields survive a partial update.
        $row = DB::table('bidhaas')->where('id', $productId)->first();
        $this->assertEqualsWithDelta(1000, (float) $row->bei_nunua, 0.001);
        $this->assertEqualsWithDelta(10, (float) $row->idadi, 0.001);

        // Selling below buying price is refused.
        $this->boss()->patchJson('/api/bidhaa/' . $productId . '/quick-update', [
            'bei_kuuza' => 500,
        ])->assertStatus(422);

        // mdogo employees may not quick-update.
        $this->apiAs($this->employeeToken, $this->defaultBranch->id)
            ->patchJson('/api/bidhaa/' . $productId . '/quick-update', [
                'bei_kuuza' => 1900,
            ])
            ->assertStatus(403);
    }

    public function test_excel_import_dry_run_template_and_idempotent_reupload(): void
    {
        $csv = "Jina la Bidhaa,Aina,Kipimo,Idadi,Bei Nunua (TZS),Bei Rejareja (TZS),Bei Jumla (TZS),Expiry Date,Barcode\n"
            . "Sukari Mfuko,Vyakula,1kg,25,1500,2000,1800,2027-01-01,EXL001\n"
            . "Chumvi,Vyakula,500g,10,300,500,,,\n";
        $path = tempnam(sys_get_temp_dir(), 'mauzo_excel_') . '.csv';
        file_put_contents($path, $csv);
        $file = new UploadedFile($path, 'bidhaa.csv', 'text/csv', null, true);

        try {
            $this->assertSame(0, (int) DB::table('bidhaas')->where('jina', 'Sukari Mfuko')->count());

            $dry = $this->boss()->post('/api/bidhaa/upload-excel', [
                'file' => $file, 'dry_run' => '1',
            ]);
            $dry->assertOk()
                ->assertJsonPath('dry_run', true)
                ->assertJsonPath('created', 2)
                ->assertJsonPath('failed', 0);
            $this->assertNotEmpty($dry->json('preview'));
            // Dry run must not write anything.
            $this->assertSame(0, (int) DB::table('bidhaas')->where('jina', 'Sukari Mfuko')->count());

            $file2 = new UploadedFile($path, 'bidhaa.csv', 'text/csv', null, true);
            $this->boss()->post('/api/bidhaa/upload-excel', ['file' => $file2])
                ->assertOk()
                ->assertJsonPath('created', 2)
                ->assertJsonPath('failed', 0);
            $this->assertSame(1, (int) DB::table('bidhaas')->where('jina', 'Sukari Mfuko')->count());

            // Re-uploading the same file updates instead of duplicating.
            $file3 = new UploadedFile($path, 'bidhaa.csv', 'text/csv', null, true);
            $this->boss()->post('/api/bidhaa/upload-excel', ['file' => $file3])
                ->assertOk()
                ->assertJsonPath('created', 0)
                ->assertJsonPath('updated', 2);
            $this->assertSame(1, (int) DB::table('bidhaas')->where('jina', 'Sukari Mfuko')->count());
        } finally {
            @unlink($path);
        }

        $template = $this->boss()->get('/api/bidhaa/import-template');
        $template->assertOk();
        $this->assertStringContainsString('spreadsheet', (string) $template->headers->get('content-type'));
    }

    public function test_excel_xlsx_import_is_accepted(): void
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $headers = ['Jina la Bidhaa', 'Aina', 'Kipimo', 'Idadi', 'Bei Nunua (TZS)', 'Bei Rejareja (TZS)', 'Bei Jumla (TZS)', 'Expiry Date', 'Barcode'];
        foreach ($headers as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $h);
        }
        $sheet->fromArray([['Unga Mfuko', 'Vyakula', '2kg', 40, 2500, 3200, 2900, '2027-06-30', 'XLSX001']], null, 'A2');
        $path = tempnam(sys_get_temp_dir(), 'mauzo_xlsx_') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

        try {
            $file = new UploadedFile(
                $path,
                'bidhaa.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );
            $this->boss()->post('/api/bidhaa/upload-excel', ['file' => $file])
                ->assertOk()
                ->assertJsonPath('created', 1)
                ->assertJsonPath('failed', 0);
            $this->assertDatabaseHas('bidhaas', [
                'jina' => 'Unga Mfuko', 'aina' => 'Vyakula', 'kipimo' => '2kg', 'barcode' => 'XLSX001',
            ]);
        } finally {
            @unlink($path);
        }
    }

    /* ─────────────────── customer balance + supplier detail ─────────────────── */

    public function test_customer_payload_includes_outstanding_balance(): void
    {
        $res = $this->boss()->postJson('/api/wateja', [
            'jina' => 'Mteja wa Deni', 'simu' => '0712999888',
        ]);
        $res->assertCreated();
        $customerId = (int) $res->json('data.id');

        DB::table('madenis')->insert([
            'company_id' => $this->company->id,
            'branch_id' => $this->defaultBranch->id,
            'mteja_id' => $customerId,
            'idadi' => 2, 'bei' => 1500, 'jumla' => 3000, 'baki' => 2500,
            'jina_mkopaji' => 'Mteja wa Deni', 'simu' => '0712999888',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->boss()->getJson('/api/wateja/' . $customerId)
            ->assertOk()
            ->assertJsonPath('data.outstandingBalance', 2500)
            ->assertJsonPath('data.hasOutstandingDebt', true);
    }

    public function test_supplier_detail_shows_balance_and_purchases(): void
    {
        if (!Schema::hasTable('histories')) {
            Schema::create('histories', function (Blueprint $table) {
                $table->id();
                $table->string('user');
                $table->string('action');
                $table->text('details')->nullable();
                $table->timestamps();
            });
        }
        $res = $this->boss()->postJson('/api/masaplaya', [
            'jina' => 'SupplierZ', 'simu' => '0712000111',
        ]);
        $res->assertCreated();
        $supplierId = (int) $res->json('data.id');
        $this->assertGreaterThan(0, $supplierId);

        $productId = $this->makeProduct('Dawa C', 5);
        $this->boss()->postJson('/api/manunuzi', [
            'bidhaa_id' => $productId, 'idadi' => 1, 'bei_nunua' => 1000,
            'bei_kuuza' => 1500, 'bei_type' => 'rejareja',
            'saplaya' => 'SupplierZ', 'kiasi_kilicholipwa' => 400,
        ])->assertOk();

        $detail = $this->boss()->getJson('/api/masaplaya/' . $supplierId);
        $detail->assertOk()
            ->assertJsonPath('data.outstanding_balance', 600)
            ->assertJsonPath('data.purchase_count', 1)
            ->assertJsonPath('data.purchases.0.remainingDebt', 600);

        $list = $this->boss()->getJson('/api/masaplaya?search=SupplierZ')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $supplierId);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(600, (float) $row['outstanding_balance'], 0.001);
    }

    private function createBaseTables(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name')->nullable();
            $t->string('owner_name')->nullable();
            $t->string('package')->nullable();
            $t->dateTime('package_start')->nullable();
            $t->dateTime('package_end')->nullable();
            $t->boolean('is_verified')->default(false);
            $t->boolean('is_user_approved')->default(false);
            $t->string('logo')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('username')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->default('boss');
            $t->boolean('is_approved')->default(true);
            $t->string('email_verification_token')->nullable();
            $t->dateTime('email_verified_at')->nullable();
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('last_activity_at')->nullable();
            $t->unsignedInteger('login_count')->default(0);
            $t->rememberToken()->nullable();
            $t->timestamps();
        });

        Schema::create('wafanyakazis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('jina')->nullable();
            $t->string('simu')->nullable();
            $t->string('jinsia')->nullable();
            $t->string('anuani')->nullable();
            $t->string('barua_pepe')->nullable();
            $t->string('ndugu')->nullable();
            $t->string('simu_ndugu')->nullable();
            $t->string('username')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->default('mfanyakazi');
            $t->string('uwezo')->default('mdogo');
            $t->string('getini')->nullable();
            $t->date('tarehe_kuzaliwa')->nullable();
            $t->decimal('salary', 12, 2)->default(0);
            $t->string('salary_currency')->default('TZS');
            $t->string('salary_frequency')->default('monthly');
            $t->boolean('allow_counter_access')->default(false);
            $t->string('remarks')->nullable();
            $t->boolean('active')->default(true);
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('last_activity_at')->nullable();
            $t->unsignedInteger('login_count')->default(0);
            $t->rememberToken()->nullable();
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
            $t->string('bei_kiasi_cha_chaguo')->nullable();
            $t->date('expiry')->nullable();
            $t->string('barcode')->nullable();
            $t->binary('image')->nullable();
            $t->string('image_path')->nullable();
            $t->string('image_mime_type')->nullable();
            $t->integer('image_size')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by')->nullable();
            $t->string('archive_reason')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'barcode']);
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
            $t->string('batch_id')->nullable();
            $t->string('risiti_number')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->text('new_bidhaa')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei', 12, 2)->default(0);
            $t->decimal('bei_ya_awali', 12, 2)->nullable();
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->decimal('bei_kuuza_draft', 12, 2)->nullable();
            $t->date('expiry')->nullable();
            $t->string('saplaya')->nullable();
            $t->string('simu')->nullable();
            $t->string('chanzo')->nullable();
            $t->text('mengineyo')->nullable();
            $t->string('hali_ya_malipo')->nullable();
            $t->decimal('kiasi_kilicholipwa', 12, 2)->default(0);
            $t->decimal('deni_lililobaki', 12, 2)->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->boolean('is_auto_generated')->default(false);
            $t->string('status')->nullable();
            $t->string('draft_token')->nullable();
            $t->unsignedBigInteger('draft_owner_id')->nullable();
            $t->dateTime('draft_updated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('mauzos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('madeni_id')->nullable();
            $t->string('receipt_no')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei', 12, 2)->default(0);
            $t->string('bei_type_used')->nullable();
            $t->decimal('punguzo', 12, 2)->default(0);
            $t->string('punguzo_aina')->nullable();
            $t->decimal('jumla', 12, 2)->default(0);
            $t->boolean('is_debt_repayment')->default(false);
            $t->unsignedInteger('reprint_count')->default(0);
            $t->string('lipa_kwa')->nullable();
            $t->string('lipa_kwa_type')->nullable();
            $t->unsignedBigInteger('mteja_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->unsignedBigInteger('shift_session_id')->nullable();
            $t->dateTime('sale_date')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('order_number')->nullable();
            $t->timestamps();
        });

        Schema::create('matumizis', function (Blueprint $t) {
            $t->id();
            $t->string('aina')->nullable();
            $t->text('maelezo')->nullable();
            $t->decimal('gharama', 12, 2)->default(0);
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('shift_session_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->timestamps();
        });

        Schema::create('aina_za_matumizi', function (Blueprint $t) {
            $t->id();
            $t->string('jina')->nullable();
            $t->string('maelezo')->nullable();
            $t->string('rangi')->nullable();
            $t->string('kategoria')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->timestamps();
            $t->unique(['jina', 'company_id']);
        });

        Schema::create('mtejas', function (Blueprint $t) {
            $t->id();
            $t->string('jina')->nullable();
            $t->string('simu')->nullable();
            $t->string('barua_pepe')->nullable();
            $t->string('anapoishi')->nullable();
            $t->text('maelezo')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('customer_code')->nullable();
            $t->string('registered_from')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'customer_code']);
        });

        Schema::create('masaplayas', function (Blueprint $t) {
            $t->id();
            $t->string('jina')->nullable();
            $t->string('simu')->nullable();
            $t->string('barua_pepe')->nullable();
            $t->string('anaopoishi')->nullable();
            $t->string('ofisi')->nullable();
            $t->text('maelezo')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->timestamps();
        });

        Schema::create('madenis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('mteja_id')->nullable();
            $t->decimal('idadi', 10, 2)->default(0);
            $t->decimal('bei', 12, 2)->default(0);
            $t->decimal('jumla', 12, 2)->default(0);
            $t->decimal('punguzo', 12, 2)->default(0);
            $t->string('punguzo_aina')->nullable();
            $t->decimal('baki', 12, 2)->default(0);
            $t->string('jina_mkopaji')->nullable();
            $t->string('simu')->nullable();
            $t->date('tarehe_malipo')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->timestamps();
        });

        Schema::create('marejeshos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('madeni_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->decimal('kiasi', 12, 2)->default(0);
            $t->date('tarehe')->nullable();
            $t->string('lipa_kwa')->nullable();
            $t->string('lipa_kwa_type')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('order_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('customer_email')->nullable();
            $t->string('customer_address')->nullable();
            $t->string('delivery_address')->nullable();
            $t->text('items')->nullable();
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->decimal('discount', 12, 2)->default(0);
            $t->string('discount_type')->nullable();
            $t->decimal('delivery_fee', 12, 2)->default(0);
            $t->decimal('tax', 12, 2)->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->string('status')->nullable();
            $t->string('order_type')->nullable();
            $t->string('table_number')->nullable();
            $t->text('special_instructions')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('paid_at')->nullable();
            $t->dateTime('confirmed_at')->nullable();
            $t->dateTime('processing_at')->nullable();
            $t->dateTime('ready_at')->nullable();
            $t->dateTime('shipped_at')->nullable();
            $t->dateTime('delivered_at')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->boolean('transferred_to_cart')->default(false);
            $t->dateTime('transferred_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'order_number']);
        });

        Schema::create('shift_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->string('status')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->decimal('opening_balance', 12, 2)->nullable();
            $t->decimal('closing_cash', 12, 2)->nullable();
            $t->decimal('expected_cash', 12, 2)->nullable();
            $t->decimal('cash_difference', 12, 2)->nullable();
            $t->decimal('total_sales', 12, 2)->nullable();
            $t->decimal('total_items', 12, 2)->nullable();
            $t->decimal('total_cost', 12, 2)->nullable();
            $t->decimal('total_profit', 12, 2)->nullable();
            $t->decimal('total_expenses', 12, 2)->nullable();
            $t->decimal('cash_sales', 12, 2)->nullable();
            $t->decimal('total_returns', 12, 2)->nullable();
            $t->text('notes')->nullable();
            $t->text('report_snapshot')->nullable();
            $t->dateTime('report_sent_at')->nullable();
            $t->string('report_sent_to')->nullable();
            $t->timestamps();
        });

        foreach (['stock_takes', 'stock_take_items', 'stock_take_unmatched', 'stock_adjustments'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
                $t->unsignedBigInteger('stock_take_id')->nullable();
                $t->unsignedBigInteger('bidhaa_id')->nullable();
                $t->string('status')->nullable();
                $t->timestamps();
            });
        }

        Schema::create('uzalishajis', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bidhaa_id')->nullable();
            $t->unsignedBigInteger('mtumiaji_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->date('tarehe')->nullable();
            $t->string('jina')->nullable();
            $t->string('status')->nullable();
            $t->boolean('imekamilika')->default(false);
            $t->timestamps();
        });

        Schema::create('uzalishaji_gharama', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('uzalishaji_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('jina')->nullable();
            $t->decimal('kiasi', 12, 2)->default(1);
            $t->decimal('gharama', 12, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('banking', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->string('benki')->nullable();
            $t->decimal('kiasi', 12, 2)->default(0);
            $t->decimal('saldo_baada_ya_banking', 12, 2)->nullable();
            $t->text('maelezo')->nullable();
            $t->date('tarehe')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('mengineyo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->string('chanzo')->nullable();
            $t->decimal('kiasi', 12, 2)->default(0);
            $t->text('maelezo')->nullable();
            $t->date('tarehe')->nullable();
            $t->string('aina')->nullable();
            $t->timestamps();
        });

        Schema::create('employee_salaries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->decimal('salary_amount', 12, 2)->default(0);
            $t->string('currency')->nullable();
            $t->string('frequency')->nullable();
            $t->date('effective_date')->nullable();
            $t->text('remarks')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('employee_salary_deductions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->decimal('amount', 12, 2)->default(0);
            $t->string('reason')->nullable();
            $t->string('status')->nullable();
            $t->text('remarks')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('product_cleanup_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action')->nullable();
            $t->text('criteria')->nullable();
            $t->unsignedInteger('product_count')->default(0);
            $t->text('products')->nullable();
            $t->string('ip_address')->nullable();
            $t->timestamps();
        });

        Schema::create('activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->string('user_name')->nullable();
            $t->string('user_role')->nullable();
            $t->string('activity_type')->nullable();
            $t->text('description')->nullable();
            $t->string('model_type')->nullable();
            $t->unsignedBigInteger('model_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('ip_address')->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('login_histories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('mfanyakazi_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->dateTime('login_at')->nullable();
            $t->dateTime('logout_at')->nullable();
            $t->string('ip_address')->nullable();
            $t->timestamps();
        });

        Schema::create('sms_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('recipient')->nullable();
            $t->text('message')->nullable();
            $t->string('status')->nullable();
            $t->string('status_description')->nullable();
            $t->unsignedInteger('sms_count')->default(1);
            $t->string('reference')->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->timestamps();
            $t->index(['tokenable_type', 'tokenable_id']);
        });
    }
}
