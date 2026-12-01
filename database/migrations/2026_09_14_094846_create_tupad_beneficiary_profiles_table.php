<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Tracks remaining stock buckets (Long Sleeves/Old Cap vs Dri-Fit/TUPAD Cap & New IDs)
        Schema::create('ppe_stock_buckets', function (Blueprint $table) {
            $table->id();
            $table->string('category')->unique(); // 'LONG_SLEEVES_OLD_CAP', 'DRIFIT_TUPAD_CAP'
            $table->string('label');
            $table->integer('shirts')->default(0);
            $table->integer('caps')->default(0);
            $table->integer('ids')->default(0);
            $table->timestamps();
        });

        // 2. Delivered PPE (Stock-In Logs)
        Schema::create('ppe_deliveries', function (Blueprint $table) {
            $table->id();
            $table->date('date_added');
            $table->integer('quantity');
            $table->string('ppe_type'); // 'LONG SLEEVES', 'DRI-FIT', 'NEW ID', 'FULL SET (DRI-FIT)'
            $table->string('bucket_category')->default('DRIFIT_TUPAD_CAP');
            $table->integer('shirts_added')->default(0);
            $table->integer('caps_added')->default(0);
            $table->integer('ids_added')->default(0);
            $table->string('remarks')->nullable();
            $table->timestamps();
        });

        // 3. PPE Releases (Stock-Out Logs with auto-deduction breakdown)
        Schema::create('ppe_releases', function (Blueprint $table) {
            $table->id();
            $table->integer('quantity'); // Beneficiary count / PPE sets released
            $table->date('date_released');
            $table->string('division'); // NLFO, WLFO, SLFO, SFO, ESFO, NSFO, Region
            $table->string('adl_number')->nullable();
            $table->string('lgu_division'); // e.g., Dulag, LGU-PALO, Catarman, TSSD
            $table->string('ppe_type'); // 'OLD PPE', 'OLD PPE & New ID', 'DRI-FIT & TUPAD Cap', 'DRI-FIT, TUPAD Cap & New ID', 'New ID Only'
            $table->string('bucket_category')->default('LONG_SLEEVES_OLD_CAP');
            $table->integer('shirts_deducted')->default(0);
            $table->integer('caps_deducted')->default(0);
            $table->integer('ids_deducted')->default(0);
            $table->string('remarks')->nullable();
            $table->timestamps();

            $table->index(['date_released', 'division']);
        });

        // Seed initial balances matching your current 2026 Remaining LOGS ledger
        DB::table('ppe_stock_buckets')->insert([
            [
                'category'   => 'LONG_SLEEVES_OLD_CAP',
                'label'      => 'Long Sleeves & Old Cap',
                'shirts'     => 13089,
                'caps'       => 13089,
                'ids'        => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'category'   => 'DRIFIT_TUPAD_CAP',
                'label'      => 'Dri-Fit & TUPAD Cap / New ID',
                'shirts'     => 8412,
                'caps'       => 8412,
                'ids'        => 1155,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ppe_releases');
        Schema::dropIfExists('ppe_deliveries');
        Schema::dropIfExists('ppe_stock_buckets');
    }
};