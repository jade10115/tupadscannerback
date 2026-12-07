<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tupad_form_scan_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('status', 20)->default('uploading')->index();
            $table->unsignedInteger('total_pages');
            $table->unsignedInteger('total_batches');
            $table->unsignedInteger('uploaded_batches')->default(0);
            $table->unsignedInteger('completed_batches')->default(0);
            $table->unsignedInteger('failed_batches')->default(0);
            $table->unsignedInteger('processed_pages')->default(0);
            $table->unsignedInteger('failed_pages')->default(0);
            $table->unsignedInteger('blank_pages')->default(0);
            $table->boolean('uploads_completed')->default(false);
            $table->timestamps();
        });

        Schema::create('tupad_form_scan_batch_pages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('scan_batch_id');
            $table->string('client_key', 80);
            $table->string('source_name', 255);
            $table->string('storage_path', 500)->nullable();
            $table->string('mime_type', 100);
            $table->unsignedInteger('page_offset')->default(0);
            $table->unsignedSmallInteger('page_count')->default(1);
            $table->unsignedSmallInteger('blank_pages')->default(0);
            $table->string('status', 20)->default('queued')->index();
            $table->longText('result_json')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->foreign('scan_batch_id')
                ->references('id')
                ->on('tupad_form_scan_batches')
                ->cascadeOnDelete();

            $table->unique(['scan_batch_id', 'client_key']);
            $table->index(['scan_batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tupad_form_scan_batch_pages');
        Schema::dropIfExists('tupad_form_scan_batches');
    }
};
