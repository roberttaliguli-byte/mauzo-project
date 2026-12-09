<?php

namespace Tests\Feature;

use App\Mail\MergeApprovalMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MergeRequest;
use App\Models\User;
use App\Models\Wafanyakazi;
use App\Services\MergeService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BranchMergeTest extends TestCase
{
    protected Company $main;
    protected Company $secondary;
    protected Company $third;
    protected User $mainBoss;
    protected User $secondaryBoss;
    protected User $thirdBoss;
    protected Wafanyakazi $secondaryEmployee;
    protected string $mainToken;
    protected string $secondaryToken;
    protected string $secondaryEmpToken;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->createBaseTables();

        [$this->main, $this->mainBoss] = $this->makeCompany('Kampuni Kuu', 'main@company.com', 'mainboss');
        [$this->secondary, $this->secondaryBoss] = $this->makeCompany('Dar Biashara', 'dar@company.com', 'darboss');
        [$this->third, $this->thirdBoss] = $this->makeCompany('Arusha Biashara', 'arusha@company.com', 'arushaboss');

        $this->secondaryEmployee = Wafanyakazi::create([
            'company_id' => $this->secondary->id,
            'jina'       => 'Mfanyakazi Dar',
            'username'   => 'mfdar',
            'password'   => Hash::make('secret'),
            'role'       => 'mfanyakazi',
            'uwezo'      => 'mdogo',
            'getini'     => 'ingia',
            'salary'     => 0,
        ]);

        $now = now()->format('Y-m-d H:i:s');
        // Legacy rows (pre-branch): branch_id does not exist yet.
        DB::table('bidhaas')->insert([
            ['company_id' => $this->main->id, 'jina' => 'Bidhaa Kuu', 'aina' => 'A', 'idadi' => 10,
             'bei_nunua' => 1000, 'bei_kuuza' => 1500, 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => $this->secondary->id, 'jina' => 'Bidhaa Dar', 'aina' => 'A', 'idadi' => 8,
             'bei_nunua' => 1000, 'bei_kuuza' => 1500, 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => $this->third->id, 'jina' => 'Bidhaa Arusha', 'aina' => 'A', 'idadi' => 6,
             'bei_nunua' => 1000, 'bei_kuuza' => 1500, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('mauzos')->insert([
            ['company_id' => $this->main->id, 'bidhaa_id' => 1, 'idadi' => 2, 'bei' => 1500, 'jumla' => 10000,
             'created_at' => $now, 'updated_at' => $now],
            ['company_id' => $this->secondary->id, 'bidhaa_id' => 2, 'idadi' => 1, 'bei' => 1500, 'jumla' => 4000,
             'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('madenis')->insert([
            'company_id' => $this->secondary->id, 'bidhaa_id' => 2, 'idadi' => 2, 'bei' => 1500,
            'jumla' => 3000, 'baki' => 2500, 'jina_mkopaji' => 'Mteja Dar',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Real migrations: multi-branch, then merge schema.
        (require database_path('migrations/2026_12_09_000001_create_branches_and_add_branch_id.php'))->up();
        (require database_path('migrations/2026_12_09_000002_create_merge_requests_and_branch_user.php'))->up();
        (require database_path('migrations/2026_12_09_000005_add_deleted_at_to_branches_table.php'))->up();

        $this->mainToken = $this->mainBoss->createToken('test')->plainTextToken;
        $this->secondaryToken = $this->secondaryBoss->createToken('test')->plainTextToken;
        $this->secondaryEmpToken = $this->secondaryEmployee->createToken('test')->plainTextToken;
    }

    /* ─────────────────── helpers ─────────────────── */

    private function makeCompany(string $name, string $email, string $username): array
    {
        $company = Company::create([
            'company_name' => $name,
            'owner_name'   => $name,
            'email'        => $email,
        ]);
        DB::table('companies')->where('id', $company->id)->update([
            'package_end'      => Carbon::now()->addDays(30),
            'package'          => '30 days',
            'is_user_approved' => 1,
        ]);
        $boss = User::create([
            'company_id'  => $company->id,
            'username'    => $username,
            'name'        => $name . ' Boss',
            'email'       => $email,
            'password'    => Hash::make('secret'),
            'role'        => 'boss',
            'is_approved' => 1,
        ]);
        return [$company, $boss];
    }

    private function withBranchToken(string $token, $branchId = null)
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

    private function secondaryBranch(): Branch
    {
        return Branch::where('merged_from_company_id', $this->secondary->id)->first()
            ?? Branch::where('company_id', $this->secondary->id)->firstOrFail();
    }

    private function createRequestViaApi(string $email): \Illuminate\Testing\TestResponse
    {
        return $this->withBranchToken($this->mainToken)->postJson('/api/branches/merge-requests', ['email' => $email]);
    }

    private function createAndApprove(): MergeRequest
    {
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'dar@company.com');
        $service->approve((int) $req->id, $this->secondaryBoss, $req->plain_token, 'test');
        return MergeRequest::findOrFail($req->id);
    }

    /* ─────────────────── tests ─────────────────── */

    public function test_identify_existing_account_by_email(): void
    {
        $this->withBranchToken($this->mainToken)
            ->postJson('/api/branches/merge-requests/identify', ['email' => 'dar@company.com'])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.company_name', 'Dar Biashara')
            ->assertJsonPath('data.company_id', $this->secondary->id);

        // Unknown email: not found, nothing sensitive exposed.
        $this->withBranchToken($this->mainToken)
            ->postJson('/api/branches/merge-requests/identify', ['email' => 'hakuna@x.com'])
            ->assertStatus(404);

        // Own email cannot be merged into itself.
        $this->withBranchToken($this->mainToken)
            ->postJson('/api/branches/merge-requests/identify', ['email' => 'main@company.com'])
            ->assertStatus(422);

        // Employees cannot identify/merge businesses.
        $this->withBranchToken($this->secondaryEmpToken)
            ->postJson('/api/branches/merge-requests/identify', ['email' => 'arusha@company.com'])
            ->assertStatus(403);
    }

    public function test_create_request_sends_approval_email_and_blocks_duplicates(): void
    {
        $res = $this->createRequestViaApi('dar@company.com');
        $res->assertCreated()->assertJsonPath('data.status', 'pending');

        Mail::assertSent(MergeApprovalMail::class, function ($mail) {
            return $mail->hasTo('dar@company.com');
        });

        $this->createRequestViaApi('dar@company.com')->assertStatus(409);
        $this->createRequestViaApi('hakuna@x.com')->assertStatus(404);

        $this->assertSame(1, MergeRequest::where('secondary_company_id', $this->secondary->id)->count());
    }

    public function test_approval_requires_secondary_boss_and_valid_single_use_token(): void
    {
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'dar@company.com');
        $token = $req->plain_token;

        // Wrong token.
        try {
            $service->approve((int) $req->id, $this->secondaryBoss, 'wrong-token');
            $this->fail('Expected MergeException');
        } catch (\App\Exceptions\MergeException $e) {
            $this->assertSame(403, $e->status);
        }

        // Main boss cannot approve their own outgoing request.
        try {
            $service->approve((int) $req->id, $this->mainBoss, $token);
            $this->fail('Expected MergeException');
        } catch (\App\Exceptions\MergeException $e) {
            $this->assertSame(403, $e->status);
        }

        // Correct secondary boss + token.
        $approved = $service->approve((int) $req->id, $this->secondaryBoss, $token);
        $this->assertSame('approved', $approved->status);

        // Replay: token is single-use.
        try {
            $service->approve((int) $req->id, $this->secondaryBoss, $token);
            $this->fail('Expected MergeException');
        } catch (\App\Exceptions\MergeException $e) {
            $this->assertContains($e->status, [409, 410]);
        }
    }

    public function test_confirm_converts_secondary_into_branch_and_preserves_data(): void
    {
        $req = $this->createAndApprove();

        $service = app(MergeService::class);

        // Secondary boss cannot confirm (main boss only).
        try {
            $service->confirm((int) $req->id, $this->secondaryBoss);
            $this->fail('Expected MergeException');
        } catch (\App\Exceptions\MergeException $e) {
            $this->assertSame(403, $e->status);
        }

        $done = $service->confirm((int) $req->id, $this->mainBoss);
        $this->assertSame('completed', $done->status);
        $this->assertNotEmpty($done->branch_ids_converted);

        $converted = $this->secondaryBranch();
        $this->assertSame((int) $this->main->id, (int) $converted->company_id);
        $this->assertFalse((bool) $converted->is_default);
        $this->assertSame((int) $this->main->id, (int) Company::find($this->secondary->id)->merged_into_company_id);

        // All historical data moved with the branch, nothing lost or duplicated.
        $this->assertSame(1, DB::table('bidhaas')->where('company_id', $this->main->id)->where('jina', 'Bidhaa Dar')->count());
        $this->assertSame(0, DB::table('bidhaas')->where('company_id', $this->secondary->id)->count());
        $this->assertEqualsWithDelta(8, (float) DB::table('bidhaas')->where('jina', 'Bidhaa Dar')->value('idadi'), 0.001);
        $this->assertEqualsWithDelta(2500, (float) DB::table('madenis')->where('company_id', $this->main->id)->value('baki'), 0.001);
        $this->assertSame(1, DB::table('branch_mfanyakazi')->where('branch_id', $converted->id)->count());

        // Secondary boss: login preserved, restricted to converted branch.
        $bossNow = User::find($this->secondaryBoss->id);
        $this->assertSame((int) $this->main->id, (int) $bossNow->company_id);
        $this->assertTrue((bool) $bossNow->is_branch_restricted);
        $this->assertSame((int) $converted->id, (int) $bossNow->preferred_branch_id);
        $this->assertDatabaseHas('branch_user', ['user_id' => $bossNow->id, 'branch_id' => $converted->id]);

        $this->withBranchToken($this->secondaryToken, $converted->id)->getJson('/api/bidhaa')->assertOk();
        $this->withBranchToken($this->secondaryToken, Branch::where('company_id', $this->main->id)->where('is_default', true)->value('id'))
            ->getJson('/api/bidhaa')->assertStatus(403);
        $this->withBranchToken($this->secondaryToken, 'all')->getJson('/api/branches/combined')->assertStatus(403);

        // Secondary employee keeps only their branch.
        $this->withBranchToken($this->secondaryEmpToken, $converted->id)->getJson('/api/bidhaa')->assertOk();

        // Matawi Yote now includes the converted branch (10000 + 4000).
        $today = now()->format('Y-m-d');
        $res = $this->withBranchToken($this->mainToken, 'all')
            ->getJson("/api/branches/combined?from={$today}&to={$today}")
            ->assertOk();
        $this->assertEqualsWithDelta(14000, $res->json('data.totals.sections.mauzo.period'), 0.001);
        $this->assertEqualsWithDelta(2500, $res->json('data.totals.sections.madeni.customer_outstanding'), 0.001);

        // Merging again is rejected (already merged into main).
        $this->createRequestViaApi('dar@company.com')->assertStatus(422);
    }

    public function test_reject_leaves_secondary_untouched(): void
    {
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'arusha@company.com');
        $thirdToken = $this->thirdBoss->createToken('test')->plainTextToken;

        $this->withBranchToken($thirdToken)
            ->postJson("/api/branches/merge-requests/{$req->id}/reject", ['token' => $req->plain_token])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertNull(Company::find($this->third->id)->merged_into_company_id);
        $this->assertSame(1, DB::table('bidhaas')->where('company_id', $this->third->id)->count());
    }

    public function test_expired_token_is_rejected_and_marked_expired(): void
    {
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'arusha@company.com');
        DB::table('merge_requests')->where('id', $req->id)
            ->update(['token_expires_at' => now()->subHour()]);

        try {
            $service->approve((int) $req->id, $this->thirdBoss, $req->plain_token);
            $this->fail('Expected MergeException');
        } catch (\App\Exceptions\MergeException $e) {
            $this->assertSame(410, $e->status);
        }
        $this->assertSame('expired', MergeRequest::find($req->id)->status);
    }

    public function test_main_owner_can_cancel_pending_request(): void
    {
        $req = app(MergeService::class)->createRequest($this->mainBoss, 'arusha@company.com');

        $this->withBranchToken($this->mainToken)
            ->postJson("/api/branches/merge-requests/{$req->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->withBranchToken($this->mainToken)
            ->postJson("/api/branches/merge-requests/{$req->id}/confirm")
            ->assertStatus(409);
    }

    public function test_rollback_restores_secondary_company(): void
    {
        $req = $this->createAndApprove();
        app(MergeService::class)->confirm((int) $req->id, $this->mainBoss);

        $this->assertSame(0, (int) Artisan::call('branch-merge:rollback', ['requestId' => $req->id]));

        $restored = Branch::where('company_id', $this->secondary->id)->firstOrFail();
        $this->assertTrue((bool) $restored->is_default);
        $this->assertNull(Company::find($this->secondary->id)->merged_into_company_id);
        $this->assertSame('rolled_back', MergeRequest::find($req->id)->status);
        $this->assertSame(1, DB::table('bidhaas')->where('company_id', $this->secondary->id)->count());
        $this->assertSame(0, DB::table('branch_user')->count());

        $boss = User::find($this->secondaryBoss->id);
        $this->assertSame((int) $this->secondary->id, (int) $boss->company_id);
        $this->assertFalse((bool) $boss->is_branch_restricted);
    }

    public function test_email_landing_page_and_web_approval(): void
    {
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'dar@company.com');

        $this->defaultHeaders = [];
        $this->get('/merge/' . $req->plain_token)
            ->assertOk()
            ->assertSee('Kampuni Kuu')
            ->assertSee('Dar Biashara');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->secondaryBoss, 'web')
            ->post('/merge/' . $req->plain_token . '/approve')
            ->assertRedirect(route('branches.index'));

        $this->assertSame('approved', MergeRequest::find($req->id)->status);
    }

    public function test_three_way_merge_and_matawi_yote(): void
    {
        // Merge Dar (via service), then Arusha through the API flow.
        $req1 = $this->createAndApprove();
        app(MergeService::class)->confirm((int) $req1->id, $this->mainBoss);

        $req2 = app(MergeService::class)->createRequest($this->mainBoss, 'arusha@company.com');
        app(MergeService::class)->approve((int) $req2->id, $this->thirdBoss, $req2->plain_token);
        app(MergeService::class)->confirm((int) $req2->id, $this->mainBoss);

        $mainBranches = Branch::where('company_id', $this->main->id)->count();
        $this->assertSame(3, $mainBranches);

        // Switching to each converted branch works for the main boss.
        foreach (Branch::where('company_id', $this->main->id)->pluck('id') as $branchId) {
            $this->withBranchToken($this->mainToken, $branchId)->getJson('/api/bidhaa')->assertOk();
        }

        // Matawi Yote aggregates all three (main seeded sale 10000 + Dar 4000; Arusha has no sale).
        $today = now()->format('Y-m-d');
        $res = $this->withBranchToken($this->mainToken, 'all')
            ->getJson("/api/branches/combined?from={$today}&to={$today}")
            ->assertOk();
        $this->assertSame(3, count($res->json('data.branches')));
        $this->assertEqualsWithDelta(14000, $res->json('data.totals.sections.mauzo.period'), 0.001);
    }

    private function makeAdmin(): User
    {
        return User::create([
            'company_id'  => null,
            'username'    => 'admin1',
            'name'        => 'Platform Admin',
            'email'       => 'admin@platform.com',
            'password'    => Hash::make('secret'),
            'role'        => 'admin',
            'is_approved' => 1,
        ]);
    }

    public function test_admin_can_approve_expired_request_and_confirm_merge(): void
    {
        $admin = $this->makeAdmin();
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'dar@company.com');

        // Simulate a lost/expired email token: admin can still act.
        DB::table('merge_requests')->where('id', $req->id)
            ->update(['token_expires_at' => now()->subHour()]);

        $approved = $service->approve((int) $req->id, $admin, null, 'admin');
        $this->assertSame('approved', $approved->status);
        $this->assertSame('admin', $approved->approved_via);

        $done = $service->confirm((int) $req->id, $admin);
        $this->assertSame('completed', $done->status);
        $this->assertSame((int) $this->main->id, (int) $this->secondaryBranch()->company_id);
    }

    public function test_admin_panel_lists_requests_and_company_branch_totals(): void
    {
        $admin = $this->makeAdmin();
        $service = app(MergeService::class);
        $req = $service->createRequest($this->mainBoss, 'dar@company.com');

        $this->defaultHeaders = [];
        $this->app['auth']->forgetGuards();
        $this->app[\App\Services\BranchContext::class]->clear();

        // Admin page lists the request and admin can approve from it.
        $this->actingAs($admin, 'web')
            ->from(route('admin.merge-requests.index'))
            ->get(route('admin.merge-requests.index'))
            ->assertOk()
            ->assertSee('Dar Biashara')
            ->assertSee('Kampuni Kuu');

        $this->actingAs($admin, 'web')
            ->from(route('admin.merge-requests.index'))
            ->post(route('admin.merge-requests.approve', $req->id))
            ->assertRedirect(route('admin.merge-requests.index'))
            ->assertSessionHas('success');

        $this->assertSame('approved', MergeRequest::find($req->id)->status);

        // Confirm via admin panel as well.
        $this->actingAs($admin, 'web')
            ->from(route('admin.merge-requests.index'))
            ->post(route('admin.merge-requests.confirm', $req->id))
            ->assertRedirect(route('admin.merge-requests.index'))
            ->assertSessionHas('success');
        $this->assertSame('completed', MergeRequest::find($req->id)->status);

        // Admin companies list shows branch totals per company.
        $this->actingAs($admin, 'web');
        $resp = $this->get(route('admin.makampuni'))->assertOk();
        $companies = $resp->viewData('companies');
        $mainRow = $companies->firstWhere('id', $this->main->id);
        $secondaryRow = $companies->firstWhere('id', $this->secondary->id);
        $this->assertSame(2, (int) ($mainRow->branches_count ?? -1));
        $this->assertSame(0, (int) ($secondaryRow->branches_count ?? -1));
    }

    /* ─────────────────── schema ─────────────────── */

    private function createBaseTables(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name')->nullable();
            $t->string('owner_name')->nullable();
            $t->string('email')->nullable();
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

        $mkSimple = function (string $table, array $extra = []) {
            Schema::create($table, function (Blueprint $t) use ($extra) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
                foreach ($extra as $col => $type) {
                    match ($type) {
                        'decimal' => $t->decimal($col, 12, 2)->nullable(),
                        'int'     => $t->unsignedBigInteger($col)->nullable(),
                        'text'    => $t->text($col)->nullable(),
                        'date'    => $t->date($col)->nullable(),
                        'bool'    => $t->boolean($col)->default(false),
                        default   => $t->string($col)->nullable(),
                    };
                }
                $t->timestamps();
            });
        };

        Schema::create('bidhaas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('jina')->nullable();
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

        $mkSimple('matumizis', ['aina' => 'string', 'maelezo' => 'text', 'gharama' => 'decimal',
            'shift_session_id' => 'int', 'user_id' => 'int', 'mfanyakazi_id' => 'int']);
        $mkSimple('aina_za_matumizi', ['jina' => 'string', 'maelezo' => 'string', 'rangi' => 'string', 'kategoria' => 'string']);
        $mkSimple('mtejas', ['jina' => 'string', 'simu' => 'string', 'barua_pepe' => 'string',
            'anapoishi' => 'string', 'maelezo' => 'text', 'customer_code' => 'string', 'registered_from' => 'string']);
        $mkSimple('masaplayas', ['jina' => 'string', 'simu' => 'string', 'barua_pepe' => 'string',
            'anaopoishi' => 'string', 'ofisi' => 'string', 'maelezo' => 'text']);
        $mkSimple('manunuzis', ['bidhaa_id' => 'int', 'batch_id' => 'string', 'risiti_number' => 'string',
            'new_bidhaa' => 'text', 'idadi' => 'decimal', 'bei' => 'decimal', 'bei_ya_awali' => 'decimal',
            'unit_cost' => 'decimal', 'bei_kuuza_draft' => 'decimal', 'saplaya' => 'string', 'simu' => 'string',
            'chanzo' => 'string', 'mengineyo' => 'text', 'hali_ya_malipo' => 'string',
            'kiasi_kilicholipwa' => 'decimal', 'deni_lililobaki' => 'decimal', 'created_by' => 'int',
            'is_auto_generated' => 'bool', 'status' => 'string', 'draft_token' => 'string',
            'draft_owner_id' => 'int']);
        $mkSimple('orders', ['order_number' => 'string', 'customer_id' => 'int', 'customer_name' => 'string',
            'items' => 'text', 'total' => 'decimal', 'status' => 'string', 'created_by' => 'int']);
        $mkSimple('shift_sessions', ['user_id' => 'int', 'mfanyakazi_id' => 'int', 'status' => 'string']);
        $mkSimple('stock_takes', ['bidhaa_id' => 'int', 'status' => 'string']);
        $mkSimple('stock_take_items', ['bidhaa_id' => 'int', 'stock_take_id' => 'int']);
        $mkSimple('stock_take_unmatched', ['bidhaa_id' => 'int', 'stock_take_id' => 'int']);
        $mkSimple('stock_adjustments', ['bidhaa_id' => 'int', 'stock_take_id' => 'int']);
        $mkSimple('uzalishajis', ['bidhaa_id' => 'int', 'mtumiaji_id' => 'int', 'mfanyakazi_id' => 'int', 'jina' => 'string', 'status' => 'string']);
        $mkSimple('uzalishaji_gharama', ['uzalishaji_id' => 'int', 'jina' => 'string', 'kiasi' => 'decimal', 'gharama' => 'decimal']);
        $mkSimple('banking', ['mfanyakazi_id' => 'int', 'benki' => 'string', 'kiasi' => 'decimal',
            'saldo_baada_ya_banking' => 'decimal', 'maelezo' => 'text', 'tarehe' => 'date', 'status' => 'string']);
        $mkSimple('mengineyo', ['mfanyakazi_id' => 'int', 'chanzo' => 'string', 'kiasi' => 'decimal',
            'maelezo' => 'text', 'tarehe' => 'date', 'aina' => 'string']);
        $mkSimple('employee_salaries', ['mfanyakazi_id' => 'int', 'salary_amount' => 'decimal', 'currency' => 'string',
            'frequency' => 'string', 'remarks' => 'text', 'created_by' => 'int']);
        $mkSimple('employee_salary_deductions', ['mfanyakazi_id' => 'int', 'order_id' => 'int', 'amount' => 'decimal',
            'reason' => 'string', 'status' => 'string', 'remarks' => 'text', 'approved_by' => 'int']);
        $mkSimple('product_cleanup_logs', ['user_id' => 'int', 'action' => 'string', 'criteria' => 'text', 'products' => 'text']);
        $mkSimple('login_histories', ['user_id' => 'int', 'mfanyakazi_id' => 'int', 'ip_address' => 'string']);
        $mkSimple('sms_logs', ['recipient' => 'string', 'message' => 'text', 'status' => 'string', 'reference' => 'string']);
        $mkSimple('payments', ['transaction_reference' => 'string', 'amount' => 'decimal', 'status' => 'string', 'package_type' => 'string']);
        $mkSimple('company_comments', ['user_id' => 'int', 'comment' => 'text']);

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
