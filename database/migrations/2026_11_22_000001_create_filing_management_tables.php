<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('contact_name')->nullable();
            $table->string('mobile', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('office_address')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->foreignId('agent_id')->nullable()->after('notes')->constrained('agents')->restrictOnDelete();
        });

        Schema::create('document_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->index();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('master_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_category_id')->constrained('document_categories')->restrictOnDelete();
            $table->string('code', 40)->nullable()->unique();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->string('reuse_scope', 30)->index();
            $table->boolean('tracks_expiry')->default(false);
            $table->string('status', 20)->index();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('master_document_industries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_document_id')->constrained('master_documents')->cascadeOnDelete();
            $table->string('industry_category', 40);
            $table->unique(['master_document_id', 'industry_category'], 'document_industry_unique');
        });

        Schema::create('service_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('master_document_id')->constrained('master_documents')->restrictOnDelete();
            $table->boolean('is_required')->default(true);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->string('instructions', 500)->nullable();
            $table->timestamps();
            $table->unique(['service_id', 'master_document_id']);
        });

        Schema::create('document_collections', function (Blueprint $table) {
            $table->id();
            $table->string('scope_key', 80)->unique();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('industry_unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('master_document_id')->constrained('master_documents')->restrictOnDelete();
            $table->string('reuse_scope', 30);
            $table->string('status', 20)->index();
            $table->dateTime('collected_at')->nullable();
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('valid_until')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'master_document_id']);
        });

        Schema::create('document_collection_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_collection_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version_number');
            $table->string('disk', 40)->nullable();
            $table->string('path')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->text('notes')->nullable();
            $table->date('valid_until')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['document_collection_id', 'version_number'], 'collection_version_unique');
        });

        Schema::table('document_collections', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('document_collection_versions')->nullOnDelete();
        });

        Schema::create('work_order_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('master_document_id')->constrained('master_documents')->restrictOnDelete();
            $table->string('category_name');
            $table->string('document_name');
            $table->string('document_code', 40)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('reuse_scope', 30);
            $table->boolean('is_required')->default(true);
            $table->string('source', 20);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->string('instructions', 500)->nullable();
            $table->foreignId('document_collection_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['work_order_id', 'master_document_id'], 'work_order_document_unique');
        });

        Schema::create('workflow_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->index();
            $table->boolean('is_starter')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('workflow_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_template_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('sequence')->default(1);
            $table->string('status', 20)->default('active')->index();
            $table->boolean('is_optional')->default(false);
            $table->string('color', 20)->default('forest');
            $table->boolean('is_terminal')->default(false);
            $table->timestamps();
            $table->index(['workflow_template_id', 'sequence']);
        });

        Schema::create('service_workflows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('workflow_template_id')->constrained()->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('work_order_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workflow_stage_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('sequence');
            $table->boolean('is_optional')->default(false);
            $table->string('color', 20)->default('forest');
            $table->boolean('is_terminal')->default(false);
            $table->string('state', 20)->index();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('skip_reason', 500)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['work_order_id', 'sequence']);
        });

        Schema::create('work_order_stage_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_order_stage_id')->constrained()->cascadeOnDelete();
            $table->string('from_state', 20)->nullable();
            $table->string('to_state', 20);
            $table->text('notes')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('work_order_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_order_stage_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at')->nullable()->index();
            $table->string('priority', 20)->index();
            $table->string('status', 20)->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
        });

        $now = now();
        $categories = [
            ['Company Documents', 'Identity and incorporation papers.', 1],
            ['Factory / Industry Documents', 'Papers that belong to one industry unit.', 2],
            ['Authorization Documents', 'Permissions and authorisations.', 3],
            ['Financial Documents', 'Fees, bills and financial proofs.', 4],
            ['Technical Documents', 'Drawings and technical submissions.', 5],
            ['Environmental Documents', 'Consents, monitoring and environment papers.', 6],
            ['Other', 'Documents that do not fit another category.', 7],
        ];

        foreach ($categories as [$name, $description, $order]) {
            DB::table('document_categories')->insert([
                'name' => $name,
                'description' => $description,
                'status' => 'active',
                'display_order' => $order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $templateId = DB::table('workflow_templates')->insertGetId([
            'name' => 'Application filing',
            'description' => 'A starter filing process. Rename, reorder or replace these stages for each service.',
            'status' => 'active',
            'is_starter' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stages = [
            ['Document Collection', 'Collect the papers required for this application.', false, false],
            ['Application Preparation', 'Prepare the application from the collected papers.', false, false],
            ['Application Filing', 'File the application with the authority. This stage does not by itself prove the filing happened.', false, false],
            ['Government Fee / Payment Collection', 'Record that the fee step is being handled. Completing this stage does not record a payment.', false, false],
            ['Scrutiny', 'The application is under scrutiny.', false, false],
            ['Query / Clarification', 'Answer a query when one is raised.', true, false],
            ['Final Approval / Success', 'The authority has granted the approval.', false, true],
        ];

        foreach ($stages as $index => [$name, $description, $optional, $terminal]) {
            DB::table('workflow_stages')->insert([
                'workflow_template_id' => $templateId,
                'name' => $name,
                'description' => $description,
                'sequence' => $index + 1,
                'status' => 'active',
                'is_optional' => $optional,
                'color' => 'forest',
                'is_terminal' => $terminal,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_tasks');
        Schema::dropIfExists('work_order_stage_histories');
        Schema::dropIfExists('work_order_stages');
        Schema::dropIfExists('service_workflows');
        Schema::dropIfExists('workflow_stages');
        Schema::dropIfExists('workflow_templates');
        Schema::dropIfExists('work_order_documents');
        Schema::table('document_collections', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']);
        });
        Schema::dropIfExists('document_collection_versions');
        Schema::dropIfExists('document_collections');
        Schema::dropIfExists('service_documents');
        Schema::dropIfExists('master_document_industries');
        Schema::dropIfExists('master_documents');
        Schema::dropIfExists('document_categories');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_id');
        });
        Schema::dropIfExists('agents');
    }
};
