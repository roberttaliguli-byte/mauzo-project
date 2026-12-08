<?php

namespace Tests\Feature;

use App\Http\Controllers\BidhaaController;
use App\Models\Bidhaa;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BidhaaHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_name');
            $t->string('owner_name');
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

        $company = Company::create(['company_name' => 'Duka', 'owner_name' => 'Mmiliki']);
        $user = User::create([
            'company_id' => $company->id,
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'password' => bcrypt('secret'),
        ]);
        Auth::guard('web')->login($user);
    }

    public function test_history_records_every_change_with_the_actor_name(): void
    {
        $product = Bidhaa::create([
            'company_id' => 1, 'jina' => 'Sabuni', 'idadi' => 10,
            'bei_nunua' => 1000, 'bei_kuuza' => 1500,
        ]);

        $created = $product->histories()->orderByDesc('id')->first();
        $this->assertSame('ingizo', $created->aina_ya_shughuli);
        $this->assertSame('Ali', $created->mtumiaji_jina);
        $this->assertSame('web', $created->mtumiaji_guard);

        // A price-only edit must also be observed.
        $product->update(['bei_kuuza' => 1800]);
        $edit = $product->histories()->orderByDesc('id')->first();
        $this->assertSame('marekebisho', $edit->aina_ya_shughuli);
        $this->assertStringContainsString('bei ya kuuza', $edit->maelezo);
        $this->assertSame('Ali', $edit->mtumiaji_jina);

        // A stock taking supplies its own actor/source context.
        Bidhaa::setHistoryContext([
            'source' => 'Stoku',
            'actor' => ['id' => 2, 'name' => 'Bibi', 'guard' => 'mfanyakazi'],
        ]);
        try {
            $product->update(['idadi' => 8]);
        } finally {
            Bidhaa::clearHistoryContext();
        }
        $count = $product->histories()->orderByDesc('id')->first();
        $this->assertSame('mauzo', $count->aina_ya_shughuli);
        $this->assertSame('Bibi', $count->mtumiaji_jina);
        $this->assertSame('Stoku', $count->chanzo);
        $this->assertSame(8.0, (float) $count->idadi_iliyobaki);
    }

    public function test_taarifa_returns_ledger_rows_with_actor_and_honours_date_filter(): void
    {
        $product = Bidhaa::create([
            'company_id' => 1, 'jina' => 'Sabuni', 'idadi' => 10,
            'bei_nunua' => 1000, 'bei_kuuza' => 1500,
        ]);
        $product->update(['jina' => 'Sabuni Premium']);

        $response = app(BidhaaController::class)->taarifa(
            Request::create('/bidhaa/taarifa', 'GET', ['bidhaa_id' => $product->id])
        );
        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertSame(2, $data['data']['total_transactions']);
        $this->assertSame('marekebisho', $data['data']['histories'][0]['aina']);
        $this->assertSame('Ali', $data['data']['histories'][0]['mtumiaji']);
        $this->assertNotEmpty($data['data']['histories'][0]['chanzo']);

        $filtered = app(BidhaaController::class)->taarifa(
            Request::create('/bidhaa/taarifa', 'GET', [
                'bidhaa_id' => $product->id,
                'start_date' => now()->addDay()->toDateString(),
            ])
        );
        $filteredData = json_decode($filtered->getContent(), true);
        $this->assertSame(0, $filteredData['data']['total_transactions']);
    }
}
