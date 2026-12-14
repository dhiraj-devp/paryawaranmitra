<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->boolean('follow_up_agent')->default(false)->after('official_person_email');
            $table->boolean('follow_up_official_person')->default(false)->after('follow_up_agent');
            $table->boolean('follow_up_client')->default(true)->after('follow_up_official_person');
        });

        // Convert legacy follow_up_contact_preference values into independent booleans.
        DB::table('enquiries')
            ->select([
                'id',
                'agent_involved',
                'agent_id',
                'official_person_involved',
                'follow_up_contact_preference',
            ])
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $pref = (string) ($row->follow_up_contact_preference ?? 'client_only');

                    $agent = in_array($pref, [
                        'agent_only',
                        'agent_and_official',
                        'agent_and_client',
                        'agent_official_and_client',
                    ], true) && (bool) $row->agent_involved && $row->agent_id !== null;

                    $official = in_array($pref, [
                        'official_only',
                        'agent_and_official',
                        'official_and_client',
                        'agent_official_and_client',
                    ], true) && (bool) $row->official_person_involved;

                    $client = in_array($pref, [
                        'client_only',
                        'agent_and_client',
                        'official_and_client',
                        'agent_official_and_client',
                    ], true);

                    if (! $agent && ! $official && ! $client) {
                        $client = true;
                    }

                    DB::table('enquiries')
                        ->where('id', $row->id)
                        ->update([
                            'follow_up_agent' => $agent,
                            'follow_up_official_person' => $official,
                            'follow_up_client' => $client,
                        ]);
                }
            });

        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropIndex(['application_type']);
            $table->dropIndex(['follow_up_contact_preference']);
            $table->dropColumn([
                'application_type',
                'follow_up_contact_preference',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('application_type', 40)->nullable()->after('service_id')->index();
            $table->string('follow_up_contact_preference', 40)->default('client_only')->after('official_person_email')->index();
        });

        DB::table('enquiries')
            ->select(['id', 'follow_up_agent', 'follow_up_official_person', 'follow_up_client'])
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $a = (bool) $row->follow_up_agent;
                    $o = (bool) $row->follow_up_official_person;
                    $c = (bool) $row->follow_up_client;

                    $pref = match (true) {
                        $a && $o && $c => 'agent_official_and_client',
                        $a && $o => 'agent_and_official',
                        $a && $c => 'agent_and_client',
                        $o && $c => 'official_and_client',
                        $a => 'agent_only',
                        $o => 'official_only',
                        default => 'client_only',
                    };

                    DB::table('enquiries')
                        ->where('id', $row->id)
                        ->update(['follow_up_contact_preference' => $pref]);
                }
            });

        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropColumn([
                'follow_up_agent',
                'follow_up_official_person',
                'follow_up_client',
            ]);
        });
    }
};
