<?php

namespace Tests\Feature;

use App\Models\Advertisement;
use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdvertisementTest extends TestCase
{
    protected User $admin;
    protected User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->createBaseTables();

        $company = Company::create([
            'company_name' => 'Kampuni ya Mteja',
            'owner_name'   => 'Mteja',
            'email'        => 'mteja@company.com',
        ]);
        DB::table('companies')->where('id', $company->id)->update([
            'package_end'      => Carbon::now()->addDays(30),
            'package'          => '30 days',
            'is_user_approved' => 1,
        ]);

        $this->boss = User::create([
            'company_id'  => $company->id,
            'username'    => 'boss1',
            'name'        => 'Boss Mteja',
            'email'       => 'mteja@company.com',
            'password'    => Hash::make('secret'),
            'role'        => 'boss',
            'is_approved' => 1,
        ]);

        $this->admin = User::create([
            'company_id'  => null,
            'username'    => 'admin1',
            'name'        => 'Platform Admin',
            'email'       => 'admin@platform.com',
            'password'    => Hash::make('secret'),
            'role'        => 'admin',
            'is_approved' => 1,
        ]);

        (require database_path('migrations/2026_12_09_000003_create_advertisements_table.php'))->up();
        (require database_path('migrations/2026_12_09_000004_create_advertisement_impressions_table.php'))->up();
    }

    private function makeAdvertisement(array $overrides = []): Advertisement
    {
        $path = 'advertisements/test-poster.jpg';
        Storage::disk('public')->put($path, 'fake-image-bytes');

        return Advertisement::create(array_merge([
            'title'      => 'Habari Mpya',
            'caption'    => 'Tuna kipengele kipya cha mauzo ya haraka!',
            'image_path' => $path,
            'is_active'  => true,
            'show_popup' => true,
            'created_by' => $this->admin->id,
        ], $overrides));
    }

    public function test_admin_can_post_advertisement_with_1080_poster(): void
    {
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.advertisements.store'), [
                'title'      => 'Tangazo la Sikukuu',
                'caption'    => 'Tunakutakia heri ya mwaka mpya!',
                'image'      => UploadedFile::fake()->image('poster.jpg', 1080, 1080),
                'is_active'  => '1',
                'show_popup' => '1',
            ])
            ->assertRedirect(route('admin.advertisements.index'))
            ->assertSessionHas('success');

        $ad = Advertisement::where('caption', 'Tunakutakia heri ya mwaka mpya!')->firstOrFail();
        $this->assertTrue($ad->show_popup);
        Storage::disk('public')->assertExists($ad->image_path);

        $this->actingAs($this->admin, 'web')
            ->get(route('admin.advertisements.index'))
            ->assertOk()
            ->assertSee('Tunakutakia heri ya mwaka mpya!');
    }

    public function test_smaller_poster_is_rejected(): void
    {
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.advertisements.store'), [
                'caption' => 'Picha ndogo',
                'image'   => UploadedFile::fake()->image('small.jpg', 640, 640),
            ])
            ->assertSessionHasErrors('image');

        $this->assertSame(0, Advertisement::count());
    }

    public function test_customer_sees_login_popup_once_and_news_page(): void
    {
        $ad = $this->makeAdvertisement();
        $this->makeAdvertisement(['caption' => 'Tangazo la siri lililofichwa', 'is_active' => false]);

        // First page after login: popup present, hidden advert absent.
        $page = $this->actingAs($this->boss, 'web')->get(route('advertisements.index'));
        $page->assertOk()
            ->assertSee('ad-popup-overlay')
            ->assertSee('Tuna kipengele kipya cha mauzo ya haraka!')
            ->assertDontSee('Tangazo la siri lililofichwa');

        // Mark seen (what the popup JS does on close/timeout).
        $this->actingAs($this->boss, 'web')
            ->postJson(route('advertisements.seen', $ad->id))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertTrue((bool) session('advertisement_seen_' . $ad->id));

        // Next page load in the same session: no popup.
        $this->actingAs($this->boss, 'web')
            ->get(route('advertisements.index'))
            ->assertOk()
            ->assertDontSee('ad-popup-overlay');

        // Fresh login (new session): popup appears a second (final) time.
        session()->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->boss, 'web')
            ->get(route('advertisements.index'))
            ->assertOk()
            ->assertSee('ad-popup-overlay');

        $this->actingAs($this->boss, 'web')
            ->postJson(route('advertisements.seen', $ad->id))
            ->assertOk();
        $this->assertSame(2, \App\Models\AdvertisementImpression::countFor('user', $this->boss->id, $ad->id));

        // Third login: cap reached — never pops again (news list still shows it).
        session()->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->boss, 'web')
            ->get(route('advertisements.index'))
            ->assertOk()
            ->assertDontSee('ad-popup-overlay')
            ->assertSee('Tuna kipengele kipya cha mauzo ya haraka!');
    }

    public function test_seen_endpoint_requires_login(): void
    {
        $ad = $this->makeAdvertisement();
        $this->post(route('advertisements.seen', $ad->id))->assertRedirect(route('login'));
    }

    public function test_future_scheduled_advert_is_not_live(): void
    {
        $this->makeAdvertisement([
            'caption'   => 'Tangazo la baadaye',
            'starts_at' => now()->addWeek(),
        ]);

        $this->actingAs($this->boss, 'web')
            ->get(route('advertisements.index'))
            ->assertOk()
            ->assertDontSee('Tangazo la baadaye');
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
            $t->string('username')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->default('mfanyakazi');
            $t->string('uwezo')->default('mdogo');
            $t->string('getini')->nullable();
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('last_activity_at')->nullable();
            $t->unsignedInteger('login_count')->default(0);
            $t->rememberToken()->nullable();
            $t->timestamps();
        });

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
    }
}
