<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tupad_projects', function (Blueprint $table) {
            $table->id();
            $table->string('project_name');
            $table->json('nature_of_work'); // Multiple selected nature of work items
            $table->string('location'); // Municipality / Covered Areas
            $table->string('province');
            $table->string('district')->nullable(); // e.g., 1ST, 2ND
            $table->string('division'); // NLFO, WLFO, SLFO, SFO, ESFO, NSFO, Region
            $table->integer('target_beneficiaries')->default(100);
            $table->string('secret_key', 64)->unique();
            $table->boolean('allow_public_encoding')->default(true);

            // Computation & Document Parameters (Image 5, 6, 7)
            $table->integer('days')->default(10);
            $table->decimal('daily_wage', 10, 2)->default(480.00);
            $table->decimal('ppe_rate', 10, 2)->default(350.00);
            $table->decimal('gsis_rate', 10, 2)->default(50.00);
            $table->decimal('acp_percentage', 5, 2)->default(25.00);

            // Optional Document Metadata & Signatories
            $table->string('adl_number')->nullable();
            $table->string('period_coverage')->nullable();
            $table->string('quarter')->default('Q4');
            $table->string('mode_of_implementation')->default('DIRECT ADMINISTRATION');
            $table->string('regional_director')->default('MELDA E. ROMANILLOS, CESO IV');
            $table->string('prepared_by_name')->nullable();
            $table->string('prepared_by_designation')->default('DOLE PO/FO Focal Person');
            $table->string('reviewed_by_name')->default('SHIRLEY ANN B. NEBRIJA');
            $table->string('reviewed_by_designation')->default('Sr. LEO / Caretaker');
            $table->string('approved_by_name')->default('VIRGILIO A. DOROJA JR.');
            $table->string('approved_by_designation')->default('Chief LEO / Head, TSSD');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('project_beneficiaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tupad_project_id')
                ->constrained('tupad_projects')
                ->onDelete('cascade');

            // Annex B (LOB) & Annex A (GSIS) Fields
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('extension_name')->nullable(); // JR, SR, III
            $table->date('birthdate')->nullable();
            $table->integer('age')->default(0);
            $table->string('barangay');
            $table->string('city_municipality');
            $table->string('province');
            $table->string('district')->nullable();
            $table->string('id_type')->nullable();
            $table->string('id_number')->nullable();
            $table->string('contact_number')->nullable();
            $table->string('epayment_account')->nullable();
            $table->string('beneficiary_type')->default('TUPAD');
            $table->string('is_4ps')->default('NO');
            $table->string('exited_4ps')->default('NO');
            $table->string('occupation')->nullable();
            $table->string('sex')->default('MALE'); // MALE / FEMALE
            $table->string('civil_status')->default('SINGLE');
            $table->decimal('avg_monthly_income', 10, 2)->default(3000.00);
            $table->string('dependent_name')->nullable();
            $table->string('interested_wage_employment')->default('YES');
            $table->string('skills_training')->default('NONE');

            // Per-Beneficiary Wage & PPE Inputs (Image 6)
            $table->decimal('wage', 12, 2)->default(4800.00);
            $table->decimal('ppe', 10, 2)->default(350.00);
            $table->string('encoded_by')->default('DOLE Staff');
            $table->timestamps();

            $table->index(['tupad_project_id', 'barangay']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_beneficiaries');
        Schema::dropIfExists('tupad_projects');
    }
};