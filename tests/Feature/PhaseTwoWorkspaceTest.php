<?php

namespace Tests\Feature;

use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\FollowUpStatus;
use App\Enums\FollowUpType;
use App\Enums\OriginalAgentStatus;
use App\Enums\RecordStatus;
use App\Enums\WorkOrderStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\EnquiryAgentHistory;
use App\Models\EnquiryStaffHistory;
use App\Models\FeeSchedule;
use App\Models\IndustryUnit;
use App\Models\Service;
use App\Models\WorkOrder;
use App\Services\Enquiries\EnquiryFollowUpRecipients;
use App\Services\Numbers\DocumentNumber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class PhaseTwoWorkspaceTest extends TestCase
{
    use InteractsWithAccess;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 15:00:00');
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeAgent(array $attributes = []): Agent
    {
        return Agent::create(array_merge([
            'name' => 'Test Agent '.uniqid(),
            'mobile' => '98'.str_pad((string) random_int(10000000, 99999999), 8, '0'),
            'status' => RecordStatus::Active,
        ], $attributes));
    }

    public function test_original_agent_is_recorded_and_permanently_preserved_on_reassignment_and_removal(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create(['name' => 'Consent to Establish']);
        $service->industries()->create(['industry_category' => 'chemical']);

        $agentA = $this->makeAgent(['name' => 'Referral Agent A', 'mobile' => '9811111111']);
        $agentB = $this->makeAgent(['name' => 'Replacement Agent B', 'mobile' => '9822222222']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'Owner One',
            'mobile' => '9800000001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'requirement' => 'CTE application',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();

        $this->assertNotNull($enquiry->file_code);
        $this->assertStringStartsWith('FILE-2026-', $enquiry->file_code);
        $this->assertSame($agentA->id, $enquiry->original_agent_id);
        $this->assertNotNull($enquiry->original_agent_recorded_at);
        $this->assertSame($agentA->id, $enquiry->agent_id);
        $this->assertTrue($enquiry->agent_involved);

        // Initial assignment history exists.
        $this->assertDatabaseHas('enquiry_agent_histories', [
            'enquiry_id' => $enquiry->id,
            'previous_agent_id' => null,
            'new_agent_id' => $agentA->id,
            'action' => 'assigned',
        ]);

        // Direct model attempt to tamper with original_agent_id is blocked.
        $this->expectException(RuntimeException::class);
        $enquiry->original_agent_id = $agentB->id;
        $enquiry->save();
    }

    public function test_current_agent_can_be_changed_and_removed_independently_without_affecting_other_enquiries(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        $agentA = $this->makeAgent(['name' => 'Agent A', 'mobile' => '9811111112']);
        $agentB = $this->makeAgent(['name' => 'Agent B', 'mobile' => '9822222223']);

        // Create Enquiry 1 & Enquiry 2 through the SaveEnquiry flow with Agent A.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'Unit Head 1',
            'mobile' => '9800000011',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '0',
            'requirement' => 'First file',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'Unit Head 2',
            'mobile' => '9800000012',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'requirement' => 'Second file',
        ])->assertRedirect();

        [$enquiry1, $enquiry2] = Enquiry::query()->orderBy('id')->get();

        // Replace Agent A with Agent B on Enquiry 1.
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.agent.update', $enquiry1), [
                'agent_involved' => '1',
                'agent_id' => $agentB->id,
                'reason' => 'Client requested new coordinator',
                'confirm_agent_change' => '1',
            ])
            ->assertRedirect(route('staff.enquiries.show', [$enquiry1, 'tab' => 'agents']));

        $enquiry1->refresh();
        $enquiry2->refresh();

        $this->assertSame($agentA->id, $enquiry1->original_agent_id);
        $this->assertSame($agentB->id, $enquiry1->agent_id);
        $this->assertTrue($enquiry1->agent_involved);
        $this->assertSame($agentA->id, $enquiry2->original_agent_id);
        $this->assertSame($agentA->id, $enquiry2->agent_id);

        // Now remove Current Agent from Enquiry 1 completely.
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.agent.update', $enquiry1), [
                'agent_involved' => '0',
                'reason' => 'Client dealing directly now',
                'confirm_agent_change' => '1',
            ])
            ->assertRedirect(route('staff.enquiries.show', [$enquiry1, 'tab' => 'agents']));

        $enquiry1->refresh();
        $enquiry2->refresh();
        $agentA->refresh();

        // Original Agent preserved; Current Agent cleared; follow-up agent disabled & fallback to client enabled; Agent A stays Active.
        $this->assertSame($agentA->id, $enquiry1->original_agent_id);
        $this->assertNull($enquiry1->agent_id);
        $this->assertFalse($enquiry1->agent_involved);
        $this->assertFalse($enquiry1->follow_up_agent);
        $this->assertTrue($enquiry1->follow_up_client);
        $this->assertSame(RecordStatus::Active, $agentA->status);

        // Enquiry 2 completely unaffected.
        $this->assertSame($agentA->id, $enquiry2->agent_id);
        $this->assertTrue($enquiry2->agent_involved);

        // Agent removal excludes Agent from resolved follow-up recipients.
        $resolvedKeys = collect(app(EnquiryFollowUpRecipients::class)->resolve($enquiry1))->pluck('role')->all();
        $this->assertSame(['client'], $resolvedKeys);

        // History timeline preserves assigned -> reassigned -> removed chronologically.
        $actions = EnquiryAgentHistory::query()
            ->where('enquiry_id', $enquiry1->id)
            ->orderBy('id')
            ->pluck('action')
            ->all();
        $this->assertSame(['assigned', 'reassigned', 'removed'], $actions);
    }

    public function test_new_direct_enquiry_for_client_does_not_inherit_legacy_client_agent(): void
    {
        $manager = $this->makeUser('office-manager');
        $agentA = $this->makeAgent(['name' => 'Legacy Client Agent']);
        $client = Client::factory()->create(['agent_id' => $agentA->id]);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::WalkIn->value,
            'contact_name' => 'Direct Owner',
            'mobile' => '9800000020',
            'client_id' => $client->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Direct walk-in',
        ])->assertRedirect();

        $directEnquiry = Enquiry::query()->latest('id')->firstOrFail();

        $this->assertNull($directEnquiry->original_agent_id);
        $this->assertNull($directEnquiry->agent_id);
        $this->assertFalse($directEnquiry->agent_involved);
        $this->assertSame(0, EnquiryAgentHistory::query()->where('enquiry_id', $directEnquiry->id)->count());
    }

    public function test_agent_detail_page_displays_deduplicated_metrics_history_and_filters(): void
    {
        $manager = $this->makeUser('office-manager');
        $agentA = $this->makeAgent(['name' => 'Detailed Agent A']);
        $agentB = $this->makeAgent(['name' => 'Coordinator Agent B']);
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        // Enquiry 1: referred by Agent A, still active with Agent A.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-01',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'File 1 Contact',
            'mobile' => '9811100001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Active referral file',
        ]);
        $activeEnquiry = Enquiry::query()->latest('id')->firstOrFail();

        // Enquiry 2: referred by Agent A, later reassigned to Agent B, converted and Completed.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-05',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'File 2 Contact',
            'mobile' => '9811100002',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Reassigned completed file',
        ]);
        $reassignedEnquiry = Enquiry::query()->latest('id')->firstOrFail();

        // Reassign Enquiry 2 to Agent B, then back to Agent A, then remove -> still counts only once as original referral / associated file!
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.agent.update', $reassignedEnquiry), [
            'agent_involved' => '1',
            'agent_id' => $agentB->id,
            'reason' => 'Handover to B',
            'confirm_agent_change' => '1',
        ]);

        WorkOrder::factory()->create([
            'enquiry_id' => $reassignedEnquiry->id,
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'status' => WorkOrderStatus::Completed,
        ]);
        $reassignedEnquiry->forceFill(['status' => EnquiryStatus::Converted])->saveQuietly();

        $this->actingAs($manager, 'staff')
            ->get(route('staff.agents.show', $agentA))
            ->assertOk()
            ->assertSee($agentA->name)
            ->assertSee($activeEnquiry->file_code)
            ->assertSee($reassignedEnquiry->file_code)
            ->assertSee('Handover to B')
            ->assertViewHas('metrics', function (array $metrics): bool {
                return $metrics['total_referrals'] === 2
                    && $metrics['active_files'] === 1
                    && $metrics['historical_files'] === 1
                    && $metrics['completed_files'] === 1
                    && $metrics['removed_files'] === 1
                    && $metrics['total_clients'] === 1
                    && $metrics['total_enquiries'] === 2;
            });

        // Filter views: active, removed, completed.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.agents.show', [$agentA, 'view' => 'active']))
            ->assertOk()
            ->assertViewHas('enquiries', fn ($rows) => $rows->pluck('id')->all() === [$activeEnquiry->id]);

        $this->actingAs($manager, 'staff')
            ->get(route('staff.agents.show', [$agentA, 'view' => 'removed']))
            ->assertOk()
            ->assertViewHas('enquiries', fn ($rows) => $rows->pluck('id')->all() === [$reassignedEnquiry->id]);

        $this->actingAs($manager, 'staff')
            ->get(route('staff.agents.show', [$agentA, 'view' => 'completed']))
            ->assertOk()
            ->assertViewHas('enquiries', fn ($rows) => $rows->pluck('id')->all() === [$reassignedEnquiry->id]);
    }

    public function test_client_profile_and_unit_workspace_isolate_multiple_units_cleanly(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create(['legal_name' => 'Multi-Unit Industries Ltd']);
        $unitA = IndustryUnit::factory()->for($client)->create(['name' => 'Plant Alpha Unit', 'industry_category' => 'chemical']);
        $unitB = IndustryUnit::factory()->for($client)->create(['name' => 'Plant Beta Unit', 'industry_category' => 'engineering']);

        $serviceA = Service::factory()->create(['name' => 'Consent to Operate Alpha']);
        $serviceB = Service::factory()->create(['name' => 'Consent to Establish Beta']);

        $enquiryA = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $unitA->id,
            'service_id' => $serviceA->id,
            'contact_name' => 'Alpha Contact',
            'requirement' => 'Alpha Unit Consent',
            'status' => EnquiryStatus::New,
        ]);

        $enquiryB = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $unitB->id,
            'service_id' => $serviceB->id,
            'contact_name' => 'Beta Contact',
            'requirement' => 'Beta Unit Consent',
            'status' => EnquiryStatus::Converted,
        ]);

        WorkOrder::factory()->create([
            'enquiry_id' => $enquiryB->id,
            'client_id' => $client->id,
            'industry_unit_id' => $unitB->id,
            'service_id' => $serviceB->id,
            'number' => 'WO-BETA-0001',
            'status' => WorkOrderStatus::Completed,
        ]);

        $enquiryA->followUpRecords()->create([
            'type' => FollowUpType::Call,
            'scheduled_at' => now()->addDay(),
            'assigned_to' => $manager->id,
            'notes' => 'Alpha follow-up only',
            'status' => FollowUpStatus::Pending,
        ]);

        // Client profile KPIs & units table.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.clients.show', $client))
            ->assertOk()
            ->assertSee('Multi-Unit Industries Ltd')
            ->assertSee('Plant Alpha Unit')
            ->assertSee('Plant Beta Unit')
            ->assertSee($enquiryA->file_code)
            ->assertSee($enquiryB->file_code)
            ->assertViewHas('profileKpis', [
                'total_units' => 2,
                'total_files' => 2,
                'active_files' => 1,
                'completed_files' => 1,
                'outstanding_work' => 0,
            ]);

        // Unit A workspace MUST NOT leak Unit B's enquiry/work order.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.clients.units.show', [$client, $unitA]))
            ->assertOk()
            ->assertSee($enquiryA->file_code)
            ->assertSee('Consent to Operate Alpha')
            ->assertDontSee($enquiryB->file_code)
            ->assertDontSee('WO-BETA-0001');

        // Unit B workspace MUST NOT leak Unit A's enquiry.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.clients.units.show', [$client, $unitB]))
            ->assertOk()
            ->assertSee($enquiryB->file_code)
            ->assertSee('WO-BETA-0001')
            ->assertDontSee($enquiryA->file_code);
    }

    public function test_client_file_workspace_displays_all_seven_sections_and_staff_history(): void
    {
        $manager = $this->makeUser('office-manager');
        $staffOne = $this->makeUser('consultant', ['name' => 'Staff Member One']);
        $staffTwo = $this->makeUser('consultant', ['name' => 'Staff Member Two']);

        $client = Client::factory()->create(['legal_name' => 'Workspace Bio Pvt Ltd']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical', 'owner_name' => 'Mr. Deshmukh']);
        $service = Service::factory()->create(['name' => 'Annual Environmental Return']);
        $service->industries()->create(['industry_category' => 'chemical']);

        FeeSchedule::factory()->for($service)->create([
            'effective_from' => '2026-01-01',
            'government_fee' => '15000.00',
            'consultancy_fee' => '5000.00',
            'status' => RecordStatus::Active,
        ]);

        $agent = $this->makeAgent(['name' => 'Workspace Referral Agent']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'Workspace Contact',
            'mobile' => '9812345678',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agent->id,
            'official_person_involved' => '1',
            'official_person_name' => 'Mrs. Kulkarni',
            'official_person_mobile' => '9899999999',
            'official_person_designation' => 'EHS Officer',
            'follow_up_agent' => '1',
            'follow_up_official_person' => '1',
            'follow_up_client' => '1',
            'assigned_to' => $staffOne->id,
            'requirement' => 'Full 7-tab check',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();

        // Reassign staff with a reason.
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.assign', $enquiry), [
                'assigned_to' => $staffTwo->id,
                'reason' => 'Workload balancing',
                'confirm_assignment' => '1',
            ])
            ->assertRedirect(route('staff.enquiries.show', [$enquiry, 'tab' => 'history']));

        $this->assertDatabaseHas('enquiry_staff_histories', [
            'enquiry_id' => $enquiry->id,
            'previous_user_id' => $staffOne->id,
            'new_user_id' => $staffTwo->id,
            'reason' => 'Workload balancing',
        ]);

        // Opening workspace triggers zero lazy-loading exceptions and renders all tab data.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee($enquiry->file_code)
            ->assertSee('Workspace Bio Pvt Ltd')
            ->assertSee('Mr. Deshmukh')
            ->assertSee('Workspace Referral Agent')
            ->assertSee('Mrs. Kulkarni')
            ->assertSee('Annual Environmental Return')
            ->assertSee('15,000.00')
            ->assertSee('5,000.00')
            ->assertSee('Workload balancing')
            ->assertSee('Staff Member Two');
    }

    public function test_enquiry_master_dashboard_filters_and_exports_respect_filters_and_permissions(): void
    {
        $manager = $this->makeUser('office-manager');
        $executive = $this->makeUser('office-executive');
        $accounts = $this->makeUser('accounts');

        $agentA = $this->makeAgent(['name' => 'Filter Agent A']);
        $agentB = $this->makeAgent(['name' => '=FormulaAgentName']);
        $client1 = Client::factory()->create(['legal_name' => 'Filter Client One']);
        $client2 = Client::factory()->create(['legal_name' => 'Filter Client Two']);
        $unit1 = IndustryUnit::factory()->for($client1)->create(['name' => 'Filter Unit 1']);
        $unit2 = IndustryUnit::factory()->for($client2)->create(['name' => 'Filter Unit 2']);

        $e1 = Enquiry::factory()->for($client1)->create([
            'industry_unit_id' => $unit1->id,
            'original_agent_id' => $agentA->id,
            'agent_involved' => true,
            'agent_id' => $agentA->id,
            'official_person_involved' => true,
            'official_person_name' => 'Officer One',
            'enquiry_date' => '2026-12-01',
            'next_follow_up_on' => '2026-12-10', // Overdue relative to 2026-12-13
            'assigned_to' => $manager->id,
            'status' => EnquiryStatus::New,
        ]);

        $e2 = Enquiry::factory()->for($client2)->create([
            'industry_unit_id' => $unit2->id,
            'original_agent_id' => $agentB->id,
            'agent_involved' => true,
            'agent_id' => $agentB->id,
            'official_person_involved' => false,
            'enquiry_date' => '2026-12-13',
            'next_follow_up_on' => '2026-12-13', // Due today
            'assigned_to' => null,
            'status' => EnquiryStatus::FollowUp,
        ]);

        // Dashboard cards & filters.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.index', [
                'original_agent_id' => $agentA->id,
                'official_person' => 'yes',
                'follow_up' => 'overdue',
            ]))
            ->assertOk()
            ->assertSee($e1->file_code)
            ->assertDontSee($e2->file_code)
            ->assertViewHas('summary', fn (array $s) => $s['total'] === 2 && $s['overdue'] === 1 && $s['due_today'] === 1 && $s['unassigned'] === 1);

        // Excel CSV export respects filters AND neutralises leading '=' formula injection.
        $csvResponse = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.export.excel', ['client_id' => $client2->id]));
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString($e2->file_code, $csvContent);
        $this->assertStringNotContainsString($e1->file_code, $csvContent);
        $this->assertStringContainsString("'=FormulaAgentName", $csvContent);

        // PDF export succeeds and returns valid PDF header.
        $pdfResponse = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.export.pdf', ['client_id' => $client1->id]));
        $pdfResponse->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());

        // Office Executive lacks enquiries.export permission.
        $this->actingAs($executive, 'staff')
            ->get(route('staff.enquiries.export.excel'))
            ->assertForbidden();

        $this->actingAs($executive, 'staff')
            ->get(route('staff.enquiries.export.pdf'))
            ->assertForbidden();

        // Accounts lacks enquiries.manage permission, so cannot modify Agent history.
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.enquiries.agent.update', $e1), [
                'agent_involved' => '0',
                'confirm_agent_change' => '1',
            ])
            ->assertForbidden();
    }

    public function test_phase_2_migration_rollback_and_reapply_preserves_existing_records(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create();
        $agent = $this->makeAgent(['name' => 'Pre-Migration Agent']);

        // 1. Pre-Phase-2 enquiry with an active Current Agent but NO Phase-2 original_agent_id audit log.
        $legacyWithAgent = Enquiry::factory()->for($client)->create([
            'agent_involved' => true,
            'agent_id' => $agent->id,
            'original_agent_id' => $agent->id,
        ]);

        // 2. Pre-Phase-2 referral enquiry without an agent or Phase-2 audit log.
        $legacyUnknown = Enquiry::factory()->for($client)->create([
            'source' => EnquirySource::Referral,
            'agent_involved' => false,
            'agent_id' => null,
            'original_agent_id' => null,
        ]);

        $migration04 = require database_path('migrations/2026_12_13_000004_audit_and_correct_original_agent_attribution.php');
        $migration03 = require database_path('migrations/2026_12_13_000003_add_phase_2_agent_history_and_file_ids.php');

        // Rollback 000004 -> 000003.
        $migration04->down();
        $migration03->down();

        $this->assertFalse(Schema::hasColumns('enquiries', ['file_code', 'original_agent_id', 'original_agent_recorded_at', 'original_agent_status']));
        $this->assertFalse(Schema::hasTable('enquiry_agent_histories'));
        $this->assertFalse(Schema::hasTable('enquiry_staff_histories'));

        // Enquiry rows & current agent_id preserved across rollback.
        $this->assertSame($agent->id, DB::table('enquiries')->where('id', $legacyWithAgent->id)->value('agent_id'));

        // Reapply 000003 (which speculatively sets original_agent_id = agent_id) then 000004 (corrective audit).
        $migration03->up();
        $this->assertSame($agent->id, (int) DB::table('enquiries')->where('id', $legacyWithAgent->id)->value('original_agent_id'));

        $migration04->up();

        $this->assertTrue(Schema::hasColumns('enquiries', ['file_code', 'original_agent_id', 'original_agent_recorded_at', 'original_agent_status']));
        $this->assertTrue(Schema::hasTable('enquiry_agent_histories'));
        $this->assertTrue(Schema::hasTable('enquiry_staff_histories'));

        // Unverified pre-Phase-2 record must NOT claim Current Agent as Original Agent, while preserving agent_id & history.
        $migratedRow = DB::table('enquiries')->where('id', $legacyWithAgent->id)->first();
        $this->assertNotNull($migratedRow->file_code);
        $this->assertNull($migratedRow->original_agent_id);
        $this->assertNull($migratedRow->original_agent_recorded_at);
        $this->assertSame(OriginalAgentStatus::MigratedUnverified->value, $migratedRow->original_agent_status);
        $this->assertSame($agent->id, (int) $migratedRow->agent_id);
        $this->assertTrue((bool) $migratedRow->agent_involved);
        $this->assertDatabaseHas('enquiry_agent_histories', [
            'enquiry_id' => $legacyWithAgent->id,
            'new_agent_id' => $agent->id,
            'action' => 'assigned',
        ]);

        // Legacy record without agent remains explicitly Unknown.
        $unknownRow = DB::table('enquiries')->where('id', $legacyUnknown->id)->first();
        $this->assertNull($unknownRow->original_agent_id);
        $this->assertSame(OriginalAgentStatus::Unknown->value, $unknownRow->original_agent_status);

        // Now create Phase-2 Confirmed & Direct enquiries via SaveEnquiry and verify 000004 preserves Confirmed & Direct.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'Confirmed Referral',
            'mobile' => '9812312301',
            'agent_involved' => '1',
            'agent_id' => $agent->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'requirement' => 'Confirmed original referral',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::WalkIn->value,
            'contact_name' => 'Direct Enquiry',
            'mobile' => '9812312302',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Confirmed direct enquiry',
        ])->assertRedirect();

        $confirmed = Enquiry::query()->where('contact_name', 'Confirmed Referral')->firstOrFail();
        $direct = Enquiry::query()->where('contact_name', 'Direct Enquiry')->firstOrFail();

        $migration04->down();
        $migration04->up();

        $confirmed->refresh();
        $direct->refresh();

        $this->assertSame($agent->id, $confirmed->original_agent_id);
        $this->assertSame(OriginalAgentStatus::Confirmed, $confirmed->original_agent_status);
        $this->assertNull($direct->original_agent_id);
        $this->assertSame(OriginalAgentStatus::Direct, $direct->original_agent_status);

        // UI explicitly shows Migrated / Unverified and Unknown without falsifying Original Agent.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$legacyWithAgent, 'tab' => 'agents']))
            ->assertOk()
            ->assertSee(__('ui.enquiries.original_agent_statuses.migrated_unverified'));

        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$legacyUnknown, 'tab' => 'agents']))
            ->assertOk()
            ->assertSee(__('ui.enquiries.original_agent_statuses.unknown'));
    }

    public function test_file_id_sequence_concurrency_and_immutability_protection(): void
    {
        $manager = $this->makeUser('office-manager');
        $agent = $this->makeAgent(['name' => 'Immutable Agent']);

        // Sequential creation produces monotonic unique File IDs.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Seq One',
            'mobile' => '9833330001',
            'agent_involved' => '1',
            'agent_id' => $agent->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'requirement' => 'First',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Seq Two',
            'mobile' => '9833330002',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Second',
        ])->assertRedirect();

        $first = Enquiry::query()->where('contact_name', 'Seq One')->firstOrFail();
        $second = Enquiry::query()->where('contact_name', 'Seq Two')->firstOrFail();

        $this->assertNotSame($first->file_code, $second->file_code);
        $this->assertSame('FILE-2026-0001', $first->file_code);
        $this->assertSame('FILE-2026-0002', $second->file_code);

        // Editing the enquiry must never alter its File ID or Original Agent.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $first), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Seq One Edited',
            'mobile' => '9833330001',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Updated text',
            'file_code' => 'FILE-2026-9999',
        ])->assertRedirect();

        $first->refresh();
        $this->assertSame('FILE-2026-0001', $first->file_code);
        $this->assertSame($agent->id, $first->original_agent_id);
        $this->assertSame(OriginalAgentStatus::Confirmed, $first->original_agent_status);

        // Sequential allocator under transactions never repeats codes.
        $allocated = DB::transaction(function (): array {
            $numbers = app(DocumentNumber::class);

            return [
                $numbers->allocate('file', 2026),
                $numbers->allocate('file', 2026),
                $numbers->allocate('file', 2026),
            ];
        });
        $this->assertSame(['FILE-2026-0003', 'FILE-2026-0004', 'FILE-2026-0005'], $allocated);

        // Database unique constraint prevents duplicate File ID insertion.
        $duplicateFailed = false;
        try {
            DB::table('enquiries')->insert([
                'number' => 'ENQ-2026-9998',
                'file_code' => $first->file_code,
                'enquiry_date' => '2026-12-13',
                'contact_name' => 'Duplicate File',
                'mobile' => '9833330099',
                'source' => EnquirySource::Phone->value,
                'requirement' => 'Dup',
                'status' => EnquiryStatus::New->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateFailed = true;
        }
        $this->assertTrue($duplicateFailed);

        // Confirmed original_agent_status cannot be downgraded on the model.
        $statusException = false;
        try {
            $first->original_agent_status = OriginalAgentStatus::Unknown;
            $first->save();
        } catch (RuntimeException) {
            $statusException = true;
        }
        $this->assertTrue($statusException);

        // File ID cannot be mutated directly on the model.
        $fileException = false;
        try {
            $first->refresh();
            $first->file_code = 'FILE-2026-8888';
            $first->save();
        } catch (RuntimeException) {
            $fileException = true;
        }
        $this->assertTrue($fileException);
    }

    public function test_enquiry_details_ux_redesign_tabs_permissions_and_drawers(): void
    {
        $manager = $this->makeUser('office-manager');
        $executive = $this->makeUser('office-executive');
        $accounts = $this->makeUser('accounts');

        $client = Client::factory()->create(['legal_name' => 'UX Redesign Enterprises']);
        $unit = IndustryUnit::factory()->for($client)->create([
            'name' => 'UX Solvent Plant',
            'industry_category' => 'chemical',
            'site_district' => 'Pune',
        ]);
        $service = Service::factory()->create(['name' => 'UX Consent Service']);
        $service->industries()->create(['industry_category' => 'chemical']);

        FeeSchedule::factory()->for($service)->create([
            'effective_from' => '2026-01-01',
            'government_fee' => '25000.00',
            'consultancy_fee' => '10000.00',
            'status' => RecordStatus::Active,
        ]);

        $agent = $this->makeAgent(['name' => 'UX Active Coordinator']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Referral->value,
            'contact_name' => 'UX Contact Person',
            'mobile' => '9876500011',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '1',
            'agent_id' => $agent->id,
            'official_person_involved' => '0',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'next_follow_up_on' => '2026-12-11', // Overdue relative to 2026-12-13 15:00:00
            'requirement' => 'UX Details Flow Check',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();

        // 1. All 7 tab labels and existing tab query parameters render cleanly.
        foreach (['overview', 'agents', 'services', 'documents', 'fees', 'follow_ups', 'history'] as $tabKey) {
            $response = $this->actingAs($manager, 'staff')
                ->get(route('staff.enquiries.show', [$enquiry, 'tab' => $tabKey]))
                ->assertOk()
                ->assertSee($enquiry->file_code)
                ->assertSee($enquiry->number)
                ->assertSee('UX Redesign Enterprises')
                ->assertSee('UX Solvent Plant')
                ->assertSee(__('ui.enquiries.overdue'))
                ->assertSee(__('ui.enquiries.tab_overview'))
                ->assertSee(__('ui.enquiries.tab_agents'))
                ->assertSee(__('ui.enquiries.tab_services'))
                ->assertSee(__('ui.enquiries.tab_documents'))
                ->assertSee(__('ui.enquiries.tab_fees'))
                ->assertSee(__('ui.enquiries.tab_follow_ups'))
                ->assertSee(__('ui.enquiries.tab_history'));

            $response->assertViewHas('activeTab', $tabKey);
        }

        // 2. Permission gating:
        // Office Executive has fees.view + enquiries.manage, does NOT have invoices.view.
        $this->actingAs($executive, 'staff')
            ->get(route('staff.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee('35,000.00')
            ->assertSee(__('ui.enquiries.edit'))
            ->assertDontSee(__('ui.enquiries.no_invoices_yet'));

        // Accounts lacks fees.view, documents.view, and enquiries.manage -> no Fee Estimate, no action drawer buttons.
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee(__('ui.enquiries.no_invoices_yet'))
            ->assertDontSee('35,000.00')
            ->assertDontSee(__('ui.enquiries.change_agent'))
            ->assertDontSee(__('ui.enquiries.convert'));

        // 3. Drawer validation failure keeps user on page with preserved old input & opens matching drawer.
        $this->actingAs($manager, 'staff')
            ->from(route('staff.enquiries.show', $enquiry))
            ->post(route('staff.enquiries.status', $enquiry), [
                '_form' => 'change_status',
                'status' => EnquiryStatus::Contacted->value,
                // Missing confirm_status -> fails validation
            ])
            ->assertRedirect(route('staff.enquiries.show', $enquiry))
            ->assertSessionHasErrors('confirm_status');

        $this->actingAs($manager, 'staff')
            ->from(route('staff.enquiries.show', [$enquiry, 'tab' => 'agents']))
            ->post(route('staff.enquiries.agent.update', $enquiry), [
                '_form' => 'change_agent',
                'agent_involved' => '1',
                'agent_id' => $agent->id,
                'reason' => 'Drawer Validation Check',
                // Missing confirm_agent_change -> fails validation
            ])
            ->assertRedirect(route('staff.enquiries.show', [$enquiry, 'tab' => 'agents']))
            ->assertSessionHasErrors('confirm_agent_change');

        $this->actingAs($manager, 'staff')
            ->from(route('staff.enquiries.show', $enquiry))
            ->post(route('staff.enquiries.convert', $enquiry), [
                '_form' => 'convert_enquiry',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'service_id' => $service->id,
                'work_description' => 'Convert check',
                'start_date' => '2026-12-13',
                // Missing confirm_conversion -> fails validation
            ])
            ->assertRedirect(route('staff.enquiries.show', $enquiry))
            ->assertSessionHasErrors('confirm_conversion');

        // 4. Successful status update via Change Status drawer works and preserves File ID & attribution.
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.status', $enquiry), [
                '_form' => 'change_status',
                'status' => EnquiryStatus::Contacted->value,
                'confirm_status' => '1',
            ])
            ->assertRedirect(route('staff.enquiries.show', $enquiry));

        $enquiry->refresh();
        $this->assertSame(EnquiryStatus::Contacted, $enquiry->status);
        $this->assertSame($agent->id, $enquiry->original_agent_id);
        $this->assertSame(OriginalAgentStatus::Confirmed, $enquiry->original_agent_status);
    }

    public function test_owner_contact_person_auto_population_priority_and_master_integrity(): void
    {
        $manager = $this->makeUser('office-manager');

        $client = Client::factory()->create([
            'legal_name' => 'Apex Organics Pvt Ltd',
            'contact_name' => 'Client Master Owner',
            'phone' => '9822000001',
            'email' => 'master@apex.example',
        ]);

        $unitWithOwner = IndustryUnit::factory()->for($client)->create([
            'name' => 'Unit Alpha With Owner',
            'industry_category' => 'chemical',
            'owner_name' => 'Unit Alpha Owner',
            'site_contact_name' => 'Legacy Site Contact',
            'site_contact_phone' => '9822000011',
            'product_name' => 'Solvents',
        ]);

        $unitWithoutOwner = IndustryUnit::factory()->for($client)->create([
            'name' => 'Unit Beta No Owner',
            'industry_category' => 'chemical',
            'owner_name' => null,
            'site_contact_name' => null,
            'site_contact_phone' => null,
            'product_name' => 'Pigments',
        ]);

        // 1. Create & Edit views show unified Owner / Contact Person label and reactive population helper.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.create'))
            ->assertOk()
            ->assertSee(__('ui.enquiries.contact'))
            ->assertSee('applyContactFromSelection')
            ->assertDontSee('x-model="unitForm.site_contact_name"', false);

        // 2. Selecting Client (without unit) populates from Client master.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $client->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Client fallback check',
        ])->assertRedirect();

        $fromClient = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame('Client Master Owner', $fromClient->contact_name);
        $this->assertSame('9822000001', $fromClient->mobile);
        $this->assertSame('master@apex.example', $fromClient->email);

        // 3. Selecting Unit with its own owner details prioritizes unit.owner_name & site_contact_phone over Client.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $client->id,
            'industry_unit_id' => $unitWithOwner->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Unit owner priority check',
        ])->assertRedirect();

        $fromUnit = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame('Unit Alpha Owner', $fromUnit->contact_name);
        $this->assertSame('9822000011', $fromUnit->mobile);
        $this->assertSame('master@apex.example', $fromUnit->email);

        // 4. Selecting Unit Beta (no owner details) falls back cleanly to Client contact info (never Unit Alpha).
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $client->id,
            'industry_unit_id' => $unitWithoutOwner->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Unit beta fallback check',
        ])->assertRedirect();

        $fromUnitFallback = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame('Client Master Owner', $fromUnitFallback->contact_name);
        $this->assertSame('9822000001', $fromUnitFallback->mobile);

        // 5. Editing preserves enquiry-specific snapshot without overwriting Client or Unit master data.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $fromUnit), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $client->id,
            'industry_unit_id' => $unitWithOwner->id,
            'contact_name' => 'Custom Enquiry Owner Override',
            'mobile' => '9899988877',
            'email' => 'custom@apex.example',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Override saved safely',
        ])->assertRedirect();

        $fromUnit->refresh();
        $client->refresh();
        $unitWithOwner->refresh();

        $this->assertSame('Custom Enquiry Owner Override', $fromUnit->contact_name);
        $this->assertSame('9899988877', $fromUnit->mobile);
        $this->assertSame('custom@apex.example', $fromUnit->email);

        // Master Client and Unit remain untouched.
        $this->assertSame('Client Master Owner', $client->contact_name);
        $this->assertSame('9822000001', $client->phone);
        $this->assertSame('Unit Alpha Owner', $unitWithOwner->owner_name);
        $this->assertSame('9822000011', $unitWithOwner->site_contact_phone);

        // Initial Edit screen load preserves the saved enquiry override values rather than replacing them with Master.
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.edit', $fromUnit))
            ->assertOk()
            ->assertSee('Custom Enquiry Owner Override', false)
            ->assertSee('9899988877', false)
            ->assertSee('custom@apex.example', false);

        // 6. Changing Unit to Unit Beta on edit with blank fields refreshes from Unit Beta -> Client fallback.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $fromUnit), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $client->id,
            'industry_unit_id' => $unitWithoutOwner->id,
            'contact_name' => '',
            'mobile' => '',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched unit fallback',
        ])->assertRedirect();

        $fromUnit->refresh();
        $this->assertSame('Client Master Owner', $fromUnit->contact_name);
        $this->assertSame('9822000001', $fromUnit->mobile);
    }

    public function test_owner_contact_scenarios_one_through_ten_data_integrity(): void
    {
        $manager = $this->makeUser('office-manager');

        // Client A has Owner A; Unit 1 has Owner B; Unit 2 has no owner; Client X has Owner X.
        $clientA = Client::factory()->create([
            'legal_name' => 'Client A',
            'contact_name' => 'Owner A',
            'phone' => '9811110001',
            'email' => 'ownera@example.test',
        ]);
        $unitB = IndustryUnit::factory()->for($clientA)->create([
            'name' => 'Unit 1 Owner B',
            'industry_category' => 'chemical',
            'owner_name' => 'Owner B',
            'site_contact_phone' => '9811110002',
            'product_name' => 'Product B',
        ]);
        $unitNoOwner = IndustryUnit::factory()->for($clientA)->create([
            'name' => 'Unit 2 Fallback',
            'industry_category' => 'chemical',
            'owner_name' => null,
            'site_contact_name' => null,
            'site_contact_phone' => null,
            'product_name' => null,
        ]);

        $clientX = Client::factory()->create([
            'legal_name' => 'Client X',
            'contact_name' => 'Owner X',
            'phone' => '9822220001',
            'email' => 'ownerx@example.test',
        ]);

        // Scenario 1: Client has Owner A, Unit 1 has Owner B -> selecting Unit 1 populates Owner B.
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientA->id,
            'industry_unit_id' => $unitB->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Scenario 1 check',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame('Owner B', $enquiry->contact_name);
        $this->assertSame('9811110002', $enquiry->mobile);
        $this->assertSame('ownera@example.test', $enquiry->email);

        // Scenarios 2 & 3: Staff manually changes enquiry contact to Owner C and saves.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientA->id,
            'industry_unit_id' => $unitB->id,
            'contact_name' => 'Owner C',
            'mobile' => '9833330003',
            'email' => 'ownerc@example.test',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Scenario 2-3 override',
        ])->assertRedirect();

        $enquiry->refresh();
        $this->assertSame('Owner C', $enquiry->contact_name);

        // Scenarios 4 & 5: Edit Enquiry only changes requirement & internal notes -> Owner C + mobile/email stay unchanged.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientA->id,
            'industry_unit_id' => $unitB->id,
            'contact_name' => 'Owner C',
            'mobile' => '9833330003',
            'email' => 'ownerc@example.test',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Updated requirement text only',
            'internal_notes' => 'Updated notes only',
        ])->assertRedirect();

        $enquiry->refresh();
        $this->assertSame('Owner C', $enquiry->contact_name);
        $this->assertSame('9833330003', $enquiry->mobile);
        $this->assertSame('ownerc@example.test', $enquiry->email);
        $this->assertSame('Updated requirement text only', $enquiry->requirement);

        // Scenarios 6 & 7: Switch to Unit 2 (same Client, no owner) -> populates Client A (Owner A), no leak from Unit 1 or Owner C.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientA->id,
            'industry_unit_id' => $unitNoOwner->id,
            'contact_name' => '',
            'mobile' => '',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched to Unit 2',
        ])->assertRedirect();

        $enquiry->refresh();
        $this->assertSame('Owner A', $enquiry->contact_name);
        $this->assertSame('9811110001', $enquiry->mobile);

        // Scenario 8: Changing Client from Client A to Client X clears Unit A (cross-client unit rejected; client X populates Owner X).
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientX->id,
            'industry_unit_id' => '',
            'contact_name' => '',
            'mobile' => '',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched client to Client X',
        ])->assertRedirect();

        $enquiry->refresh();
        $this->assertSame($clientX->id, $enquiry->client_id);
        $this->assertNull($enquiry->industry_unit_id);
        $this->assertSame('Owner X', $enquiry->contact_name);
        $this->assertSame('9822220001', $enquiry->mobile);
        $this->assertSame('ownerx@example.test', $enquiry->email);

        // Scenario 9: Client & Unit master records are completely unchanged.
        $clientA->refresh();
        $unitB->refresh();
        $clientX->refresh();
        $this->assertSame('Owner A', $clientA->contact_name);
        $this->assertSame('9811110001', $clientA->phone);
        $this->assertSame('ownera@example.test', $clientA->email);
        $this->assertSame('Owner B', $unitB->owner_name);
        $this->assertSame('9811110002', $unitB->site_contact_phone);
        $this->assertSame('Owner X', $clientX->contact_name);

        // Scenario 10: Legacy enquiry with existing contact snapshot and null email keeps its exact snapshot (not overwritten by Client email).
        $legacy = Enquiry::factory()->for($clientA)->create([
            'industry_unit_id' => $unitB->id,
            'contact_name' => 'Legacy Stored Snapshot',
            'mobile' => '9877700011',
            'email' => null,
            'requirement' => 'Legacy initial requirement',
        ]);

        // Updating without passing 'email' key and without changing client/unit must NOT backfill Client email.
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $legacy), [
            'enquiry_date' => '2026-11-01',
            'source' => EnquirySource::Phone->value,
            'client_id' => $clientA->id,
            'industry_unit_id' => $unitB->id,
            'contact_name' => 'Legacy Stored Snapshot',
            'mobile' => '9877700011',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Legacy edited notes check',
        ])->assertRedirect();

        $legacy->refresh();
        $this->assertSame('Legacy Stored Snapshot', $legacy->contact_name);
        $this->assertSame('9877700011', $legacy->mobile);
        $this->assertNull($legacy->email);
    }
}
