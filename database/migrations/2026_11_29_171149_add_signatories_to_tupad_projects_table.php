<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tupad_projects', function (Blueprint $table) {
            $table->json('signatories')->nullable()->after('approved_by_designation');
        });
    }

    public function down(): void
    {
        Schema::table('tupad_projects', function (Blueprint $table) {
            $table->dropColumn('signatories');
        });
    }
};