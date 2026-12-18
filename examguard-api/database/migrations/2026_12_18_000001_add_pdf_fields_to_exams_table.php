<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->string('mode', 20)->default('questions');
            $table->string('subject_pdf_path')->nullable();
            $table->string('subject_pdf_name')->nullable();
            $table->unsignedBigInteger('subject_pdf_size')->nullable();
            $table->integer('subject_page_count')->nullable();
            $table->string('answer_key_pdf_path')->nullable();
            $table->string('answer_key_pdf_name')->nullable();
            $table->integer('detected_questions_count')->nullable();
            $table->json('answer_slots_json')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn([
                'mode',
                'subject_pdf_path',
                'subject_pdf_name',
                'subject_pdf_size',
                'subject_page_count',
                'answer_key_pdf_path',
                'answer_key_pdf_name',
                'detected_questions_count',
                'answer_slots_json',
            ]);
        });
    }
};
