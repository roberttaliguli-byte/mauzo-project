<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('login_histories', function (Blueprint $table) {
            if (!Schema::hasColumn('login_histories', 'source')) {
                $table->string('source', 20)->default('web')->after('ip_address');
            }
            if (!Schema::hasColumn('login_histories', 'app_version')) {
                $table->string('app_version', 30)->nullable()->after('source');
            }
            if (!Schema::hasColumn('login_histories', 'device_name')) {
                $table->string('device_name', 120)->nullable()->after('app_version');
            }
        });
    }

    public function down()
    {
        Schema::table('login_histories', function (Blueprint $table) {
            foreach (['device_name', 'app_version', 'source'] as $column) {
                if (Schema::hasColumn('login_histories', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
