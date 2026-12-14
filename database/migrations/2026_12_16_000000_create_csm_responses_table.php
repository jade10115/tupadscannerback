<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client Satisfaction Measurement (CSM) responses from walk-in clients.
 *
 * Scale used for every SQD column:  5 Strongly Agree, 4 Agree, 3 Neither,
 * 2 Disagree, 1 Strongly Disagree, NULL = N/A (Not Applicable).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('csm_responses')) {
            return;
        }

        Schema::create('csm_responses', function (Blueprint $table) {
            $table->id();
            $table->string('control_no', 30)->unique();

            // filled in by DOLE personnel (or pre-selected by the QR / link)
            $table->string('office');
            $table->string('service');
            $table->string('transaction_number', 50)->nullable();

            // client
            $table->string('client_type', 20);              // citizen | business | government
            $table->date('response_date');
            $table->string('sex', 10);                      // male | female
            $table->unsignedSmallInteger('age');
            $table->string('name')->nullable();
            $table->string('address')->nullable();

            // Citizen's Charter awareness
            $table->unsignedTinyInteger('cc1');             // 1-4
            $table->unsignedTinyInteger('cc2');             // 1-5 (5 = N/A)
            $table->unsignedTinyInteger('cc3');             // 1-4 (4 = N/A)

            // Service quality dimensions (1-5, NULL = N/A)
            for ($i = 0; $i <= 8; $i++) {
                $table->unsignedTinyInteger("sqd{$i}")->nullable();
            }

            $table->text('suggestions')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();

            $table->index('response_date');
            $table->index(['office', 'response_date']);
            $table->index(['service', 'response_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csm_responses');
    }
};
