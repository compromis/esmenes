<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddWithdrawnStatusToAmendmentsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            DB::statement("ALTER TABLE `amendments` CHANGE `status` `status` ENUM('pending','approved','compromise','denied','withdrawn') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending';");

            return;
        }

        // Other drivers (e.g. SQLite in the test suite)
        Schema::table('amendments', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'compromise', 'denied', 'withdrawn'])->default('pending')->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            DB::statement("ALTER TABLE `amendments` CHANGE `status` `status` ENUM('pending','approved','compromise','denied') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending';");

            return;
        }

        Schema::table('amendments', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'compromise', 'denied'])->default('pending')->change();
        });
    }
}
