<?php

use App\Services\Access\AccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('alternate_mobile', 20)->nullable()->after('mobile');
        });

        Schema::table('industry_units', function (Blueprint $table) {
            $table->string('product_name')->nullable()->after('activity');
            $table->string('owner_name', 160)->nullable()->after('site_contact_phone');
        });

        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('application_type', 40)->nullable()->after('service_id')->index();
            $table->string('product_name')->nullable()->after('application_type');
            $table->boolean('agent_involved')->default(false)->after('product_name');
            $table->foreignId('agent_id')->nullable()->after('agent_involved')->constrained('agents')->restrictOnDelete();
            $table->boolean('official_person_involved')->default(false)->after('agent_id');
            $table->string('official_person_name', 160)->nullable()->after('official_person_involved');
            $table->string('official_person_mobile', 20)->nullable()->after('official_person_name');
            $table->string('official_person_address', 500)->nullable()->after('official_person_mobile');
            $table->string('official_person_designation', 120)->nullable()->after('official_person_address');
            $table->string('official_person_email')->nullable()->after('official_person_designation');
            $table->string('follow_up_contact_preference', 40)->default('client_only')->after('official_person_email')->index();
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('roles') && DB::table('roles')->exists()) {
            app(AccessCatalog::class)->sync();
        }
    }

    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_id');
            $table->dropIndex(['application_type']);
            $table->dropIndex(['follow_up_contact_preference']);
            $table->dropColumn([
                'application_type',
                'product_name',
                'agent_involved',
                'official_person_involved',
                'official_person_name',
                'official_person_mobile',
                'official_person_address',
                'official_person_designation',
                'official_person_email',
                'follow_up_contact_preference',
            ]);
        });

        Schema::table('industry_units', function (Blueprint $table) {
            $table->dropColumn(['product_name', 'owner_name']);
        });

        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('alternate_mobile');
        });
    }
};
