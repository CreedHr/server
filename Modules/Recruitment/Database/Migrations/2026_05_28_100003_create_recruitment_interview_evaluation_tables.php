<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evaluation_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('interview_type', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->decimal('passing_score', 5, 2)->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'is_active']);
        });

        Schema::create('evaluation_template_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('evaluation_templates')->cascadeOnDelete();
            $table->string('category_key', 50);
            $table->string('category_label');
            $table->decimal('weight', 5, 2)->default(1);
            $table->unsignedTinyInteger('max_score')->default(5);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'template_id']);
            $table->unique(['template_id', 'category_key']);
        });

        Schema::create('interview_panels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('interview_id')->constrained('interviews')->cascadeOnDelete();
            $table->foreignId('interviewer_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 50)->nullable();
            $table->boolean('is_lead')->default(false);
            $table->boolean('feedback_required')->default(true);
            $table->boolean('feedback_submitted')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['interview_id', 'interviewer_id']);
            $table->index(['company_id', 'interviewer_id']);
        });

        if (Schema::hasColumn('interview_feedback', 'evaluation_template_id')) {
            Schema::table('interview_feedback', function (Blueprint $table) {
                $table->foreign('evaluation_template_id')
                    ->references('id')
                    ->on('evaluation_templates')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('interview_feedback', 'evaluation_template_id')) {
            Schema::table('interview_feedback', function (Blueprint $table) {
                $table->dropForeign(['evaluation_template_id']);
            });
        }

        Schema::dropIfExists('interview_panels');
        Schema::dropIfExists('evaluation_template_categories');
        Schema::dropIfExists('evaluation_templates');
    }
};
