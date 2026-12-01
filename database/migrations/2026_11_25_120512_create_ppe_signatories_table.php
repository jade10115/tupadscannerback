<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppe_signatories', function (Blueprint $table) {
            $table->id();$table->string('prepared_by_name')->nullable();
            $table->string('prepared_by_designation')->default('TUPAD COORDINATOR');$table->string('reviewed_by_name')->default('GEMMA D. DE LA CRUZ');
            $table->string('reviewed_by_designation')->default('SENIOR LEO / DILEEP Regional Focal');$table->string('noted_by_name')->default('VIRGILIO A. DOROJA JR.');
            $table->string('noted_by_designation')->default('Chief LEO / Head, TSSD');$table->timestamps();
        });

        DB::table('ppe_signatories')->insert([
            'prepared_by_name'        => '',
            'prepared_by_designation' => 'TUPAD COORDINATOR',
            'reviewed_by_name'        => 'GEMMA D. DE LA CRUZ',
            'reviewed_by_designation' => 'SENIOR LEO / DILEEP Regional Focal',
            'noted_by_name'           => 'VIRGILIO A. DOROJA JR.',
            'noted_by_designation'    => 'Chief LEO / Head, TSSD',
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ppe_signatories');
    }
};