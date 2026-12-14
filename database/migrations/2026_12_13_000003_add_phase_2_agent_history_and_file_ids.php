<?php

use App\Services\Access\AccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('file_code', 30)->nullable()->unique()->after('number');
            $table->foreignId('original_agent_id')->nullable()->after('product_name')->constrained('agents')->restrictOnDelete();
            $table->timestamp('original_agent_recorded_at')->nullable()->after('original_agent_id');
        });

        Schema::create('enquiry_agent_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('enquiries')->cascadeOnDelete();
            $table->string('action', 30)->index();
            $table->foreignId('previous_agent_id')->nullable()->constrained('agents')->restrictOnDelete();
            $table->foreignId('new_agent_id')->nullable()->constrained('agents')->restrictOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('is_current')->default(false)->index();
            $table->timestamps();

            $table->index(['enquiry_id', 'is_current']);
        });

        Schema::create('enquiry_staff_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('enquiries')->cascadeOnDelete();
            $table->foreignId('previous_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('new_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('is_current')->default(false)->index();
            $table->timestamps();

            $table->index(['enquiry_id', 'is_current']);
        });

        $yearCounters = [];

        DB::table('enquiries')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$yearCounters): void {
                foreach ($rows as $row) {
                    $year = $row->enquiry_date
                        ? Carbon::parse($row->enquiry_date)->year
                        : now()->year;
                    $yearCounters[$year] = ($yearCounters[$year] ?? 0) + 1;
                    $fileCode = sprintf('FILE-%d-%04d', $year, $yearCounters[$year]);

                    $timestamp = $row->created_at ?? now();
                    $update = ['file_code' => $fileCode];

                    if ($row->agent_involved && $row->agent_id !== null) {
                        $update['original_agent_id'] = $row->agent_id;
                        $update['original_agent_recorded_at'] = $timestamp;

                        DB::table('enquiry_agent_histories')->insert([
                            'enquiry_id' => $row->id,
                            'action' => 'assigned',
                            'previous_agent_id' => null,
                            'new_agent_id' => $row->agent_id,
                            'changed_by' => $row->created_by,
                            'reason' => null,
                            'assigned_at' => $timestamp,
                            'ended_at' => null,
                            'is_current' => true,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ]);
                    }

                    if ($row->assigned_to !== null) {
                        DB::table('enquiry_staff_histories')->insert([
                            'enquiry_id' => $row->id,
                            'previous_user_id' => null,
                            'new_user_id' => $row->assigned_to,
                            'assigned_by' => $row->created_by,
                            'reason' => null,
                            'assigned_at' => $timestamp,
                            'ended_at' => null,
                            'is_current' => true,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ]);
                    }

                    DB::table('enquiries')->where('id', $row->id)->update($update);
                }
            });

        foreach ($yearCounters as $year => $count) {
            $key = 'file:'.$year;
            $existing = DB::table('number_sequences')->where('key', $key)->first();
            if ($existing) {
                if ((int) $existing->last_number < $count) {
                    DB::table('number_sequences')->where('id', $existing->id)->update([
                        'last_number' => $count,
                        'updated_at' => now(),
                    ]);
                }
            } else {
                DB::table('number_sequences')->insert([
                    'key' => $key,
                    'last_number' => $count,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('permissions') && Schema::hasTable('roles') && DB::table('roles')->exists()) {
            app(AccessCatalog::class)->sync();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_staff_histories');
        Schema::dropIfExists('enquiry_agent_histories');

        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('original_agent_id');
            $table->dropUnique(['file_code']);
            $table->dropColumn([
                'file_code',
                'original_agent_recorded_at',
            ]);
        });
    }
};
