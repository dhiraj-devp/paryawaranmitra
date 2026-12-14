<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_info_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 160);
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('application_type', 80)->nullable()->index();
            $table->string('project_activity', 120)->nullable()->index();
            $table->string('industry_category', 80)->nullable()->index();
            $table->string('location_type', 80)->nullable()->index();
            $table->string('status', 20)->default('active')->index();
            $table->boolean('is_default')->default(false)->index();
            $table->unsignedBigInteger('current_revision_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('client_info_template_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_info_template_id')->constrained('client_info_templates')->restrictOnDelete();
            $table->unsignedSmallInteger('revision_number');
            $table->string('header_subtitle', 255)->nullable();
            $table->string('document_list_title', 160);
            $table->text('document_list_note')->nullable();
            $table->string('fee_structure_title', 160);
            $table->string('fee_structure_subtitle', 255)->nullable();
            $table->text('fee_structure_note')->nullable();
            $table->foreignId('fee_schedule_id')->nullable()->constrained('fee_schedules')->nullOnDelete();
            $table->string('change_notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_info_template_id', 'revision_number'], 'cit_revision_unique');
        });

        Schema::table('client_info_templates', function (Blueprint $table) {
            $table->foreign('current_revision_id', 'cit_current_revision_fk')
                ->references('id')
                ->on('client_info_template_revisions')
                ->restrictOnDelete();
        });

        Schema::create('client_info_template_fee_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_info_template_revision_id')
                ->constrained('client_info_template_revisions', indexName: 'citfb_revision_fk')
                ->restrictOnDelete();
            $table->string('band_type', 30)->index();
            $table->string('label', 180);
            $table->decimal('min_investment_lakhs', 12, 2)->nullable();
            $table->boolean('min_inclusive')->default(false);
            $table->decimal('max_investment_lakhs', 12, 2)->nullable();
            $table->boolean('max_inclusive')->default(true);
            $table->string('term_label', 80)->nullable();
            $table->decimal('amount', 14, 2);
            $table->unsignedSmallInteger('display_order')->default(1);
            $table->timestamps();

            $table->index(['client_info_template_revision_id', 'display_order'], 'citfb_rev_order_idx');
        });

        Schema::create('client_info_template_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_info_template_revision_id')
                ->constrained('client_info_template_revisions', indexName: 'cits_revision_fk')
                ->restrictOnDelete();
            $table->string('section_key', 80);
            $table->string('annexure_label', 40)->nullable();
            $table->string('section_type', 30)->index();
            $table->string('heading', 200);
            $table->string('subheading', 255)->nullable();
            $table->json('content_json');
            $table->boolean('is_optional')->default(false);
            $table->boolean('is_visible')->default(true);
            $table->unsignedSmallInteger('display_order')->default(1);
            $table->timestamps();

            $table->index(['client_info_template_revision_id', 'display_order'], 'cits_rev_order_idx');
        });

        Schema::create('enquiry_client_info_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->unique()->constrained('enquiries')->restrictOnDelete();
            $table->foreignId('client_info_template_id')
                ->nullable()
                ->constrained('client_info_templates', indexName: 'ecid_template_fk')
                ->restrictOnDelete();
            $table->foreignId('client_info_template_revision_id')
                ->nullable()
                ->constrained('client_info_template_revisions', indexName: 'ecid_revision_fk')
                ->restrictOnDelete();
            $table->unsignedSmallInteger('template_revision_number')->nullable();
            $table->string('template_name_snapshot', 160)->nullable();
            $table->unsignedBigInteger('service_id_snapshot')->nullable();
            $table->foreignId('fee_schedule_id_snapshot')
                ->nullable()
                ->constrained('fee_schedules', indexName: 'ecid_fee_schedule_fk')
                ->nullOnDelete();
            $table->decimal('fee_schedule_government_fee', 14, 2)->nullable();
            $table->decimal('fee_schedule_consultancy_fee', 14, 2)->nullable();
            $table->decimal('capital_investment_lakhs', 12, 2)->nullable();
            $table->string('application_type', 80)->nullable();
            $table->string('project_activity', 120)->nullable();
            $table->string('location_type', 80)->nullable();
            $table->string('header_subtitle', 255)->nullable();
            $table->json('payload_json');
            $table->string('template_status', 30)->default('matched')->index();
            $table->boolean('has_manual_edits')->default(false);
            $table->boolean('pending_template_review')->default(false);
            $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_edited_at')->nullable();
            $table->foreignId('last_generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_generated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('enquiry_client_info_pdf_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('enquiries')->restrictOnDelete();
            $table->foreignId('enquiry_client_info_document_id')
                ->constrained('enquiry_client_info_documents', indexName: 'ecipv_doc_fk')
                ->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('file_code', 30)->index();
            $table->foreignId('client_info_template_id')
                ->nullable()
                ->constrained('client_info_templates', indexName: 'ecipv_template_fk')
                ->restrictOnDelete();
            $table->foreignId('client_info_template_revision_id')
                ->nullable()
                ->constrained('client_info_template_revisions', indexName: 'ecipv_revision_fk')
                ->restrictOnDelete();
            $table->unsignedSmallInteger('template_revision_number')->nullable();
            $table->string('template_name', 160)->nullable();
            $table->json('content_snapshot_json');
            $table->string('disk', 40);
            $table->string('path', 255);
            $table->string('original_name', 255);
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->unique(['enquiry_client_info_document_id', 'version_number'], 'ecipv_doc_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_client_info_pdf_versions');
        Schema::dropIfExists('enquiry_client_info_documents');
        Schema::dropIfExists('client_info_template_sections');
        Schema::dropIfExists('client_info_template_fee_bands');

        if (Schema::hasTable('client_info_templates')) {
            Schema::table('client_info_templates', function (Blueprint $table) {
                $table->dropForeign('cit_current_revision_fk');
            });
        }

        Schema::dropIfExists('client_info_template_revisions');
        Schema::dropIfExists('client_info_templates');
    }
};
