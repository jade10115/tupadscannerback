<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * location_scope controls where a project's beneficiaries may live:
     *   lgu      = one municipality/city (default, same as before)
     *   province = any LGU inside the project's province
     *   region   = any LGU in Region VIII
     */
    public function up(): void
    {
        if (!Schema::hasColumn('tupad_projects', 'location_scope')) {
            Schema::table('tupad_projects', function (Blueprint $table) {
                $table->string('location_scope', 20)->default('lgu')->after('location');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tupad_projects', 'location_scope')) {
            Schema::table('tupad_projects', function (Blueprint $table) {
                $table->dropColumn('location_scope');
            });
        }
    }
};
