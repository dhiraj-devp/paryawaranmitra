<?php

use App\Enums\OriginalAgentStatus;
use App\Models\Enquiry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('original_agent_status', 30)
                ->default(OriginalAgentStatus::Unknown->value)
                ->after('original_agent_recorded_at')
                ->index();
        });

        DB::table('enquiries')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                $ids = $rows->pluck('id')->all();

                $createdAudits = DB::table('audit_logs')
                    ->where('subject_type', Enquiry::class)
                    ->where('action', 'enquiry.created')
                    ->whereIn('subject_id', $ids)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('subject_id');

                foreach ($rows as $row) {
                    $audit = $createdAudits->get($row->id);
                    $newValues = null;

                    if ($audit && is_string($audit->new_values)) {
                        $decoded = json_decode($audit->new_values, true);
                        if (is_array($decoded)) {
                            $newValues = $decoded;
                        }
                    }

                    $hasPhaseTwoAudit = is_array($newValues) && array_key_exists('original_agent_id', $newValues);

                    if ($hasPhaseTwoAudit) {
                        $auditedOriginalId = $newValues['original_agent_id'];

                        if ($row->original_agent_id !== null && $auditedOriginalId !== null && (int) $row->original_agent_id === (int) $auditedOriginalId) {
                            DB::table('enquiries')->where('id', $row->id)->update([
                                'original_agent_status' => OriginalAgentStatus::Confirmed->value,
                            ]);

                            continue;
                        }

                        if ($row->original_agent_id === null && $auditedOriginalId === null && ! ($row->agent_involved && $row->agent_id !== null)) {
                            DB::table('enquiries')->where('id', $row->id)->update([
                                'original_agent_status' => OriginalAgentStatus::Direct->value,
                            ]);

                            continue;
                        }
                    }

                    // Pre-Phase-2 or unverified attribution: never infer Original Agent from Current Agent.
                    // Preserve agent_id / agent_involved and assignment history; clear unverified original_agent_id.
                    $hasCurrentAgent = (bool) $row->agent_involved && $row->agent_id !== null;

                    DB::table('enquiries')->where('id', $row->id)->update([
                        'original_agent_id' => null,
                        'original_agent_recorded_at' => null,
                        'original_agent_status' => $hasCurrentAgent
                            ? OriginalAgentStatus::MigratedUnverified->value
                            : OriginalAgentStatus::Unknown->value,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropIndex(['original_agent_status']);
            $table->dropColumn('original_agent_status');
        });
    }
};
