<?php

namespace Tests\Feature;

use App\Enums\ClientConstitution;
use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use App\Models\Service;
use App\Models\WorkOrder;
use App\Services\Enquiries\EnquiryFollowUpRecipients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class EnquiryPhaseOneTest extends TestCase
{
    use InteractsWithAccess;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 14:00:00');
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_application_type_is_removed_and_requested_service_is_preserved(): void
    {
        $manager = $this->makeUser('office-manager');
        $consultant = $this->makeUser('consultant');
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create(['name' => 'Consent to Establish']);
        $service->industries()->create(['industry_category' => 'chemical']);

        $this->assertFalse(Schema::hasColumn('enquiries', 'application_type'));
        $this->assertFalse(Schema::hasColumn('enquiries', 'follow_up_contact_preference'));
        $this->assertTrue(Schema::hasColumns('enquiries', [
            'follow_up_agent',
            'follow_up_official_person',
            'follow_up_client',
        ]));

        $this->assertSame(['chemical'], app(\App\Services\Enquiries\EnquiryOptions::class)->services()->firstWhere('id', $service->id)?->categorySlugs());

        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.create'))
            ->assertOk()
            ->assertSee(__('ui.enquiries.service'))
            ->assertSee('Consent to Establish')
            ->assertSee('filteredServices()', false)
            ->assertDontSee('name="application_type"', false);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Ravi Kulkarni',
                'mobile' => '9876543210',
                'source' => 'phone',
                'service_id' => $service->id,
                'product_name' => 'Industrial Solvents',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Need CTE consultancy.',
            ])
            ->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame($service->id, $enquiry->service_id);

        $this->actingAs($consultant, 'staff')
            ->get(route('staff.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee('Consent to Establish')
            ->assertSee('Industrial Solvents');
    }

    public function test_client_search_inline_creation_duplicate_protection_and_authorization(): void
    {
        $executive = $this->makeUser('office-executive');
        $consultant = $this->makeUser('consultant');

        $existing = Client::factory()->create([
            'legal_name' => 'Sahyadri Organics Private Limited',
            'pan' => 'ABCDE1234F',
            'gstin' => '27ABCDE1234F1Z5',
            'phone' => '9822001122',
        ]);

        // Search by GSTIN and Mobile
        $this->actingAs($executive, 'staff')
            ->getJson(route('staff.clients.search', ['q' => '27ABCDE1234F1Z5']))
            ->assertOk()
            ->assertJsonFragment(['id' => $existing->id, 'legal_name' => 'Sahyadri Organics Private Limited']);

        $this->actingAs($executive, 'staff')
            ->getJson(route('staff.clients.search', ['q' => '9822001122']))
            ->assertOk()
            ->assertJsonFragment(['id' => $existing->id]);

        // Unauthorized user cannot create client inline
        $this->actingAs($consultant, 'staff')
            ->postJson(route('staff.clients.store'), [
                'legal_name' => 'Unauthorized Inline Client',
                'constitution' => ClientConstitution::PrivateLimited->value,
                'state' => 'Maharashtra',
            ])
            ->assertForbidden();

        // Duplicate legal name rejected via JSON without acknowledgement
        $this->actingAs($executive, 'staff')
            ->postJson(route('staff.clients.store'), [
                'legal_name' => 'sahyadri organics private limited',
                'constitution' => ClientConstitution::PrivateLimited->value,
                'state' => 'Maharashtra',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('duplicate_name');

        // Succeeds when unique
        $this->actingAs($executive, 'staff')
            ->postJson(route('staff.clients.store'), [
                'legal_name' => 'Deccan Bio Pharma LLP',
                'trade_name' => 'Deccan Bio',
                'constitution' => ClientConstitution::Llp->value,
                'contact_name' => 'Meera Joshi',
                'phone' => '9823004455',
                'district' => 'Pune',
                'state' => 'Maharashtra',
            ])
            ->assertCreated()
            ->assertJsonPath('client.legal_name', 'Deccan Bio Pharma LLP');
    }

    public function test_dependent_unit_options_inline_unit_creation_and_cross_client_guard(): void
    {
        $executive = $this->makeUser('office-executive');
        $clientA = Client::factory()->create(['legal_name' => 'Alpha Chem']);
        $clientB = Client::factory()->create(['legal_name' => 'Beta Steel']);

        $unitA = IndustryUnit::factory()->for($clientA)->create(['name' => 'Alpha Unit 1']);
        $unitB = IndustryUnit::factory()->for($clientB)->create(['name' => 'Beta Unit 1', 'industry_category' => 'chemical']);

        $this->actingAs($executive, 'staff')
            ->getJson(route('staff.clients.units.options', $clientA))
            ->assertOk()
            ->assertJsonFragment(['id' => $unitA->id, 'name' => 'Alpha Unit 1'])
            ->assertJsonMissing(['id' => $unitB->id, 'name' => 'Beta Unit 1']);

        $this->actingAs($executive, 'staff')
            ->postJson(route('staff.clients.units.store', $clientA), [
                'name' => 'Alpha Hospital Wing',
                'industry_category' => 'healthcare',
                'activity' => 'Multi-specialty hospital',
                'product_name' => '30 Bedded Hospital',
                'site_address_line' => 'Survey 45, Baner Road',
                'site_village' => 'Baner',
                'site_taluka' => 'Haveli',
                'site_district' => 'Pune',
                'site_state' => 'Maharashtra',
                'site_pincode' => '411045',
                'site_contact_name' => 'Dr. Kulkarni',
                'site_contact_phone' => '9890112233',
                'owner_name' => 'Dr. A. V. Kulkarni',
            ])
            ->assertCreated()
            ->assertJsonPath('unit.product_name', '30 Bedded Hospital')
            ->assertJsonPath('unit.owner_name', 'Dr. A. V. Kulkarni');

        // Unit belonging to Client B cannot be submitted under Client A
        $this->actingAs($executive, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $clientA->id,
                'industry_unit_id' => $unitB->id,
                'contact_name' => 'Cross Client Test',
                'mobile' => '9876543210',
                'source' => 'phone',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Invalid unit ownership test.',
            ])
            ->assertSessionHasErrors('industry_unit_id');
    }

    public function test_agent_isolation_across_client_master_and_multiple_enquiries(): void
    {
        $manager = $this->makeUser('office-manager');
        $agentA = Agent::create([
            'name' => 'Agent A Consultants',
            'mobile' => '9800000001',
            'status' => RecordStatus::Active,
        ]);
        $agentB = Agent::create([
            'name' => 'Agent B Liaison',
            'mobile' => '9800000002',
            'status' => RecordStatus::Active,
        ]);

        // Client ABC has Agent A associated at the Client Master level
        $client = Client::factory()->create([
            'legal_name' => 'Client ABC Industries',
            'agent_id' => $agentA->id,
        ]);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);

        // Enquiry 1: Agent Involved = NO (must NOT inherit Agent A!)
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Direct Owner',
                'mobile' => '9876543210',
                'source' => 'phone',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Direct client enquiry without agent.',
            ])
            ->assertRedirect();

        $enquiryOne = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertFalse($enquiryOne->agent_involved);
        $this->assertNull($enquiryOne->agent_id);
        $this->assertTrue($enquiryOne->follow_up_client);
        $this->assertFalse($enquiryOne->follow_up_agent);

        $recipients = app(EnquiryFollowUpRecipients::class);
        $this->assertSame(['client'], $recipients->eligibleRoles($enquiryOne));
        $this->assertSame(['client'], $recipients->selectedRoles($enquiryOne));

        // Enquiry 2: Same client, Agent Involved = YES and Agent B
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Direct Owner',
                'mobile' => '9876543210',
                'source' => 'referral',
                'agent_involved' => '1',
                'agent_id' => $agentB->id,
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Second enquiry via Agent B.',
            ])
            ->assertRedirect();

        $enquiryTwo = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame($agentB->id, $enquiryTwo->agent_id);

        // First enquiry and Client Master remain untouched
        $this->assertNull($enquiryOne->fresh()->agent_id);
        $this->assertSame($agentA->id, $client->fresh()->agent_id);
    }

    public function test_all_seven_follow_up_recipient_combinations_and_validation_rules(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create(['contact_name' => 'Owner Rao', 'phone' => '9810000001']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $agent = Agent::create([
            'name' => 'Sahyadri Liaison',
            'contact_name' => 'Amit Desai',
            'mobile' => '9820000002',
            'email' => 'amit@sahyadri.test',
            'status' => RecordStatus::Active,
        ]);

        // 1. At least one recipient is mandatory
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Owner Rao',
                'mobile' => '9810000001',
                'source' => 'phone',
                'agent_involved' => '1',
                'agent_id' => $agent->id,
                'official_person_involved' => '1',
                'official_person_name' => 'Suresh EHS',
                'official_person_mobile' => '9830000003',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '0',
                'follow_up_official_person' => '0',
                'follow_up_client' => '0',
                'requirement' => 'Zero recipients selected.',
            ])
            ->assertSessionHasErrors('follow_up_recipients');

        // 2. Reject follow_up_agent when agent_involved = 0
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'contact_name' => 'Owner Rao',
                'mobile' => '9810000001',
                'source' => 'phone',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Ineligible agent recipient.',
            ])
            ->assertSessionHasErrors('follow_up_agent');

        // 3. Reject follow_up_official_person when official_person_involved = 0
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'contact_name' => 'Owner Rao',
                'mobile' => '9810000001',
                'source' => 'phone',
                'agent_involved' => '1',
                'agent_id' => $agent->id,
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_official_person' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Ineligible official recipient.',
            ])
            ->assertSessionHasErrors('follow_up_official_person');

        // 4. Test all 7 combinations end-to-end and verify resolved recipients
        $combinations = [
            ['agent' => false, 'official' => false, 'client' => true, 'expected' => ['client']],
            ['agent' => true, 'official' => false, 'client' => false, 'expected' => ['agent']],
            ['agent' => false, 'official' => true, 'client' => false, 'expected' => ['official_person']],
            ['agent' => true, 'official' => false, 'client' => true, 'expected' => ['agent', 'client']],
            ['agent' => false, 'official' => true, 'client' => true, 'expected' => ['official_person', 'client']],
            ['agent' => true, 'official' => true, 'client' => false, 'expected' => ['agent', 'official_person']],
            ['agent' => true, 'official' => true, 'client' => true, 'expected' => ['agent', 'official_person', 'client']],
        ];

        $resolver = app(EnquiryFollowUpRecipients::class);

        foreach ($combinations as $combo) {
            $this->actingAs($manager, 'staff')
                ->post(route('staff.enquiries.store'), [
                    'enquiry_date' => '2026-12-13',
                    'client_id' => $client->id,
                    'industry_unit_id' => $unit->id,
                    'contact_name' => 'Owner Rao',
                    'mobile' => '9810000001',
                    'source' => 'phone',
                    'agent_involved' => '1',
                    'agent_id' => $agent->id,
                    'official_person_involved' => '1',
                    'official_person_name' => 'Suresh EHS',
                    'official_person_mobile' => '9830000003',
                    'official_person_designation' => 'EHS Officer',
                    'official_person_email' => 'ehs@client.test',
                    'official_person_address' => 'Plot 12, MIDC',
                    'follow_up_recipients_submitted' => '1',
                    'follow_up_agent' => $combo['agent'] ? '1' : '0',
                    'follow_up_official_person' => $combo['official'] ? '1' : '0',
                    'follow_up_client' => $combo['client'] ? '1' : '0',
                    'requirement' => 'Testing combination.',
                ])
                ->assertRedirect();

            $created = Enquiry::query()->with(['agent', 'client'])->latest('id')->firstOrFail();
            $this->assertSame($combo['agent'], $created->follow_up_agent);
            $this->assertSame($combo['official'], $created->follow_up_official_person);
            $this->assertSame($combo['client'], $created->follow_up_client);
            $this->assertSame($combo['expected'], $resolver->selectedRoles($created));
            $this->assertSame($combo['expected'], array_column($resolver->resolve($created), 'role'));
        }

        // 5. Editing restores saved selections & clearing agent removes agent from recipients
        $latest = Enquiry::query()->latest('id')->firstOrFail();
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.edit', $latest))
            ->assertOk()
            ->assertSee('initialFollowUpAgent: true', false)
            ->assertSee('initialFollowUpOfficial: true', false)
            ->assertSee('initialFollowUpClient: true', false);

        // Remove agent & official person during update -> only Client remains eligible & resolved
        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.update', $latest), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Owner Rao',
                'mobile' => '9810000001',
                'source' => 'phone',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '0',
                'follow_up_official_person' => '0',
                'follow_up_client' => '1',
                'requirement' => 'Removed agent and official person.',
            ])
            ->assertRedirect(route('staff.enquiries.show', $latest));

        $latest->refresh()->load(['agent', 'client']);
        $this->assertNull($latest->agent_id);
        $this->assertNull($latest->official_person_name);
        $this->assertFalse($latest->follow_up_agent);
        $this->assertFalse($latest->follow_up_official_person);
        $this->assertTrue($latest->follow_up_client);
        $this->assertSame(['client'], $resolver->selectedRoles($latest));

        // 6. Follow-up communication logging records resolved recipients
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.follow-ups.store', $latest), [
                'followed_up_at' => '2026-12-13T10:00',
                'method' => 'phone',
                'notes' => 'Followed up with client.',
                'outcome' => 'Confirmed',
            ])
            ->assertRedirect();

        $log = AuditLog::query()->where('action', 'enquiry.follow_up_created')->latest('id')->firstOrFail();
        $this->assertSame(['client'], $log->new_values['recipients']);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.follow-ups.store'), [
                'followable_type' => 'enquiry',
                'followable_id' => $latest->id,
                'type' => 'call',
                'scheduled_at' => '2026-12-14T11:00',
                'notes' => 'Scheduled follow-up call.',
                'follow_up_status' => 'pending',
                'return_to' => 'parent',
            ])
            ->assertRedirect();

        $followUpLog = AuditLog::query()->where('action', 'follow_up.created')->latest('id')->firstOrFail();
        $this->assertSame(['client'], $followUpLog->new_values['recipients']);
    }

    public function test_inactive_agent_is_excluded_from_selection_search_and_follow_up_recipients(): void
    {
        $manager = $this->makeUser('office-manager');
        $activeAgent = Agent::create([
            'name' => 'Active Consultants',
            'mobile' => '9811111111',
            'status' => RecordStatus::Active,
        ]);
        $inactiveAgent = Agent::create([
            'name' => 'Retired Consultants',
            'mobile' => '9822222222',
            'status' => RecordStatus::Inactive,
        ]);

        $this->actingAs($manager, 'staff')
            ->getJson(route('staff.agents.search', ['q' => 'Consultants']))
            ->assertOk()
            ->assertJsonFragment(['id' => $activeAgent->id])
            ->assertJsonMissing(['id' => $inactiveAgent->id]);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'contact_name' => 'Test Caller',
                'mobile' => '9876543210',
                'source' => 'phone',
                'agent_involved' => '1',
                'agent_id' => $inactiveAgent->id,
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '1',
                'requirement' => 'Trying inactive agent.',
            ])
            ->assertSessionHasErrors('agent_id');

        // Existing enquiry whose agent is later deactivated excludes that agent from follow-up recipients
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'contact_name' => 'Direct Contact',
                'mobile' => '9876543210',
                'source' => 'phone',
                'agent_involved' => '1',
                'agent_id' => $activeAgent->id,
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_agent' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Active agent at creation.',
            ])
            ->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();

        $activeAgent->status = RecordStatus::Inactive;
        $activeAgent->save();

        $enquiry->refresh()->load(['agent', 'client']);
        $resolver = app(EnquiryFollowUpRecipients::class);
        $this->assertTrue($resolver->hasExcludedInactiveAgent($enquiry));
        $this->assertSame(['client'], $resolver->selectedRoles($enquiry));

        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee(__('ui.enquiries.recipient_inactive_agent_excluded'));
    }

    public function test_agent_inline_creation_tab_permissions_status_and_safe_deletion(): void
    {
        $executive = $this->makeUser('office-executive');
        $consultant = $this->makeUser('consultant');
        $admin = $this->makeUser('super-admin');

        // Inline creation
        $response = $this->actingAs($executive, 'staff')
            ->postJson(route('staff.agents.store'), [
                'name' => 'Vidarbha Agents',
                'contact_name' => 'Nitin Gadge',
                'mobile' => '9850011223',
                'alternate_mobile' => '9850011224',
                'email' => 'nitin@vidarbha.test',
                'office_address' => 'Dharampeth, Nagpur',
            ])
            ->assertCreated()
            ->assertJsonPath('agent.name', 'Vidarbha Agents');

        $referencedAgent = Agent::query()->findOrFail($response->json('agent.id'));

        $freeAgent = Agent::create([
            'name' => 'Unused Agent',
            'mobile' => '9850099999',
            'status' => RecordStatus::Active,
        ]);

        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);

        $openEnquiry = Enquiry::factory()->create([
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'agent_involved' => true,
            'agent_id' => $referencedAgent->id,
            'status' => EnquiryStatus::New,
        ]);

        // Unauthorized user cannot create or change agent status
        $this->actingAs($consultant, 'staff')
            ->get(route('staff.agents.index'))
            ->assertOk()
            ->assertSee('Vidarbha Agents')
            ->assertSee('9850011224');

        $this->actingAs($consultant, 'staff')
            ->postJson(route('staff.agents.store'), ['name' => 'Blocked', 'mobile' => '9800001111'])
            ->assertForbidden();

        $this->actingAs($consultant, 'staff')
            ->post(route('staff.agents.status', $referencedAgent), [
                'status' => RecordStatus::Inactive->value,
                'confirm_status' => '1',
            ])
            ->assertForbidden();

        // Referenced agent cannot be deleted -> deactivated instead
        $this->actingAs($executive, 'staff')
            ->delete(route('staff.agents.destroy', $referencedAgent))
            ->assertRedirect(route('staff.agents.index'));

        $this->assertSame(RecordStatus::Inactive, $referencedAgent->fresh()->status);
        $this->assertSame($referencedAgent->id, $openEnquiry->fresh()->agent_id);

        // Admin status change works and audits
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.agents.status', $referencedAgent), [
                'status' => RecordStatus::Active->value,
                'confirm_status' => '1',
            ])
            ->assertRedirect(route('admin.agents.show', $referencedAgent));

        $this->assertSame(RecordStatus::Active, $referencedAgent->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'agent.status_changed')->exists());

        // Unreferenced agent deletes cleanly
        $this->app['auth']->forgetGuards();
        $this->actingAs($executive, 'staff')
            ->delete(route('staff.agents.destroy', $freeAgent))
            ->assertRedirect(route('staff.agents.index'));

        $this->assertDatabaseMissing('agents', ['id' => $freeAgent->id]);
    }

    public function test_enquiry_creation_and_work_order_conversion_flow_end_to_end(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.store'), [
                'enquiry_date' => '2026-12-13',
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'contact_name' => 'Anil Deshpande',
                'mobile' => '9812345678',
                'source' => 'walk_in',
                'service_id' => $service->id,
                'product_name' => 'Bio Polymers',
                'agent_involved' => '0',
                'official_person_involved' => '0',
                'follow_up_recipients_submitted' => '1',
                'follow_up_client' => '1',
                'requirement' => 'Expansion application for Chakan plant.',
            ])
            ->assertRedirect();

        $enquiry = Enquiry::query()->latest('id')->firstOrFail();

        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.convert', $enquiry), [
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'service_id' => $service->id,
                'assigned_to' => $manager->id,
                'work_description' => 'Prepare expansion application.',
                'start_date' => '2026-12-13',
                'confirm_conversion' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(EnquiryStatus::Converted, $enquiry->fresh()->status);
        $this->assertSame(1, WorkOrder::query()->where('enquiry_id', $enquiry->id)->count());
    }

    public function test_legacy_follow_up_preference_migration_converts_all_seven_combinations_and_rolls_back(): void
    {
        $migration = require database_path('migrations/2026_12_13_000002_remove_application_type_and_replace_contact_preference_on_enquiries.php');

        // Roll back 2026_12_13_000002 to simulate pre-correction legacy schema
        $migration->down();
        $this->assertTrue(Schema::hasColumn('enquiries', 'follow_up_contact_preference'));
        $this->assertTrue(Schema::hasColumn('enquiries', 'application_type'));

        $agent = Agent::create([
            'name' => 'Legacy Migration Agent',
            'mobile' => '9800011223',
            'status' => RecordStatus::Active,
        ]);

        $cases = [
            ['pref' => 'agent_only', 'agent' => true, 'official' => false, 'client' => false],
            ['pref' => 'official_only', 'agent' => false, 'official' => true, 'client' => false],
            ['pref' => 'client_only', 'agent' => false, 'official' => false, 'client' => true],
            ['pref' => 'agent_and_official', 'agent' => true, 'official' => true, 'client' => false],
            ['pref' => 'agent_and_client', 'agent' => true, 'official' => false, 'client' => true],
            ['pref' => 'official_and_client', 'agent' => false, 'official' => true, 'client' => true],
            ['pref' => 'agent_official_and_client', 'agent' => true, 'official' => true, 'client' => true],
        ];

        $ids = [];
        foreach ($cases as $index => $case) {
            $ids[$case['pref']] = DB::table('enquiries')->insertGetId([
                'number' => 'ENQ-LEGACY-000'.($index + 1),
                'enquiry_date' => '2026-12-01',
                'contact_name' => 'Legacy Contact '.($index + 1),
                'mobile' => '987654321'.$index,
                'source' => 'phone',
                'application_type' => 'c_to_e',
                'agent_involved' => 1,
                'agent_id' => $agent->id,
                'official_person_involved' => 1,
                'official_person_name' => 'Legacy Official',
                'official_person_mobile' => '981111111'.$index,
                'follow_up_contact_preference' => $case['pref'],
                'requirement' => 'Legacy enquiry record.',
                'status' => 'new',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Apply migration up(): converts all 7 preference values into 3 booleans and drops obsolete columns
        $migration->up();

        $this->assertFalse(Schema::hasColumn('enquiries', 'application_type'));
        $this->assertFalse(Schema::hasColumn('enquiries', 'follow_up_contact_preference'));
        $this->assertTrue(Schema::hasColumns('enquiries', [
            'follow_up_agent',
            'follow_up_official_person',
            'follow_up_client',
        ]));

        foreach ($cases as $case) {
            $row = DB::table('enquiries')->where('id', $ids[$case['pref']])->first();
            $this->assertNotNull($row);
            $this->assertSame($case['agent'], (bool) $row->follow_up_agent, "Mismatch follow_up_agent for {$case['pref']}");
            $this->assertSame($case['official'], (bool) $row->follow_up_official_person, "Mismatch follow_up_official_person for {$case['pref']}");
            $this->assertSame($case['client'], (bool) $row->follow_up_client, "Mismatch follow_up_client for {$case['pref']}");
        }

        // Rollback restores all 7 original string values without losing data
        $migration->down();

        foreach ($cases as $case) {
            $row = DB::table('enquiries')->where('id', $ids[$case['pref']])->first();
            $this->assertNotNull($row);
            $this->assertSame($case['pref'], $row->follow_up_contact_preference);
        }

        // Reapply cleanly so RefreshDatabase finishes in final migrated state
        $migration->up();
    }

    public function test_agent_isolation_and_removal_scenarios_a_b_and_c(): void
    {
        $manager = $this->makeUser('office-manager');
        $agentA = Agent::create([
            'name' => 'Agent Alpha',
            'mobile' => '9800000010',
            'status' => RecordStatus::Active,
        ]);
        $agentB = Agent::create([
            'name' => 'Agent Beta',
            'mobile' => '9800000020',
            'status' => RecordStatus::Active,
        ]);

        $client = Client::factory()->create(['legal_name' => 'Client ABC Ltd']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);

        // Old enquiry 1 & old enquiry 2 both linked to Agent A
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => 'Client Contact',
            'mobile' => '9876543210',
            'source' => 'referral',
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_agent' => '1',
            'follow_up_client' => '1',
            'requirement' => 'Old enquiry 1 with Agent A.',
        ])->assertRedirect();
        $oldEnquiry1 = Enquiry::query()->latest('id')->firstOrFail();

        // Record a communication/follow-up while Agent A is attached
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.follow-ups.store', $oldEnquiry1), [
            'followed_up_at' => '2026-12-10T11:00',
            'method' => 'phone',
            'notes' => 'Initial call with Agent A and Client.',
            'outcome' => 'Documents requested',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-11',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => 'Client Contact',
            'mobile' => '9876543210',
            'source' => 'referral',
            'agent_involved' => '1',
            'agent_id' => $agentA->id,
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_agent' => '1',
            'requirement' => 'Old enquiry 2 with Agent A.',
        ])->assertRedirect();
        $oldEnquiry2 = Enquiry::query()->latest('id')->firstOrFail();

        // Scenario A: New enquiry with Agent Involved = NO does not inherit Agent A
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => 'Client Contact',
            'mobile' => '9876543210',
            'source' => 'phone',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_client' => '1',
            'requirement' => 'Scenario A direct enquiry.',
        ])->assertRedirect();
        $scenarioA = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertNull($scenarioA->agent_id);
        $this->assertFalse($scenarioA->agent_involved);

        // Scenario B: New enquiry with Agent B leaves old enquiries with Agent A untouched
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => 'Client Contact',
            'mobile' => '9876543210',
            'source' => 'referral',
            'agent_involved' => '1',
            'agent_id' => $agentB->id,
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_agent' => '1',
            'requirement' => 'Scenario B enquiry with Agent B.',
        ])->assertRedirect();
        $scenarioB = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame($agentB->id, $scenarioB->agent_id);
        $this->assertSame($agentA->id, $oldEnquiry1->fresh()->agent_id);
        $this->assertSame($agentA->id, $oldEnquiry2->fresh()->agent_id);

        // Scenario C: Remove Agent A from oldEnquiry1 only
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $oldEnquiry1), [
            'enquiry_date' => '2026-12-10',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => 'Client Contact',
            'mobile' => '9876543210',
            'source' => 'referral',
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_client' => '1',
            'requirement' => 'Old enquiry 1 with Agent A removed.',
        ])->assertRedirect(route('staff.enquiries.show', $oldEnquiry1));

        $oldEnquiry1->refresh()->load(['agent', 'client']);
        $this->assertFalse($oldEnquiry1->agent_involved);
        $this->assertNull($oldEnquiry1->agent_id);
        $this->assertFalse($oldEnquiry1->follow_up_agent);
        $this->assertSame(['client'], app(EnquiryFollowUpRecipients::class)->eligibleRoles($oldEnquiry1));
        $this->assertSame(['client'], app(EnquiryFollowUpRecipients::class)->selectedRoles($oldEnquiry1));

        // Other enquiry with Agent A remains intact, and Agent A stays Active globally
        $this->assertSame($agentA->id, $oldEnquiry2->fresh()->agent_id);
        $this->assertSame(RecordStatus::Active, $agentA->fresh()->status);

        // Historical Agent association & previous follow-up communication record remain preserved in audit/DB
        $updateLog = AuditLog::query()
            ->where('action', 'enquiry.updated')
            ->where('subject_id', $oldEnquiry1->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($agentA->id, $updateLog->old_values['agent_id']);
        $this->assertNull($updateLog->new_values['agent_id']);

        $priorFollowUpLog = AuditLog::query()
            ->where('action', 'enquiry.follow_up_created')
            ->where('subject_id', $oldEnquiry1->id)
            ->firstOrFail();
        $this->assertSame(['agent', 'client'], $priorFollowUpLog->new_values['recipients']);
        $this->assertDatabaseHas('enquiry_follow_ups', [
            'enquiry_id' => $oldEnquiry1->id,
            'notes' => 'Initial call with Agent A and Client.',
        ]);
    }

    public function test_complete_phase_one_permissions_matrix_across_admin_and_staff_roles(): void
    {
        $admin = $this->makeUser('super-admin');
        $executive = $this->makeUser('office-executive');
        $consultant = $this->makeUser('consultant');
        $accounts = $this->makeUser('accounts');

        $agent = Agent::create([
            'name' => 'Matrix Agent',
            'mobile' => '9810010010',
            'status' => RecordStatus::Active,
        ]);
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $enquiry = Enquiry::factory()->create([
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'agent_involved' => true,
            'agent_id' => $agent->id,
            'follow_up_agent' => true,
            'follow_up_client' => true,
        ]);

        // Accounts: can view Agents & Enquiries, CANNOT create/edit/toggle Agents, Clients, Units, or Enquiries/recipients
        $this->actingAs($accounts, 'staff')->get(route('staff.agents.index'))->assertOk();
        $this->actingAs($accounts, 'staff')->get(route('staff.agents.show', $agent))->assertOk();
        $this->actingAs($accounts, 'staff')->get(route('staff.agents.create'))->assertForbidden();
        $this->actingAs($accounts, 'staff')->get(route('staff.agents.edit', $agent))->assertForbidden();
        $this->actingAs($accounts, 'staff')->put(route('staff.agents.update', $agent), ['name' => 'X', 'mobile' => '9810010010'])->assertForbidden();
        $this->actingAs($accounts, 'staff')->post(route('staff.agents.status', $agent), ['status' => 'inactive', 'confirm_status' => '1'])->assertForbidden();
        $this->actingAs($accounts, 'staff')->postJson(route('staff.clients.store'), ['legal_name' => 'Blocked', 'constitution' => 'private_limited', 'state' => 'Maharashtra'])->assertForbidden();
        $this->actingAs($accounts, 'staff')->postJson(route('staff.clients.units.store', $client), ['name' => 'Blocked Unit'])->assertForbidden();
        $this->actingAs($accounts, 'staff')->post(route('staff.enquiries.store'), ['enquiry_date' => '2026-12-13'])->assertForbidden();
        $this->actingAs($accounts, 'staff')->put(route('staff.enquiries.update', $enquiry), ['enquiry_date' => '2026-12-13'])->assertForbidden();

        // Consultant: can view Agents, manage Enquiries & change recipients; CANNOT manage Agents, Clients, or Units
        $this->actingAs($consultant, 'staff')->get(route('staff.agents.index'))->assertOk();
        $this->actingAs($consultant, 'staff')->get(route('staff.agents.edit', $agent))->assertForbidden();
        $this->actingAs($consultant, 'staff')->postJson(route('staff.clients.units.store', $client), ['name' => 'Blocked Unit'])->assertForbidden();
        $this->actingAs($consultant, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'contact_name' => $enquiry->contact_name,
            'mobile' => $enquiry->mobile,
            'source' => 'phone',
            'agent_involved' => '1',
            'agent_id' => $agent->id,
            'official_person_involved' => '0',
            'follow_up_recipients_submitted' => '1',
            'follow_up_agent' => '1',
            'follow_up_client' => '0',
            'requirement' => 'Consultant updated recipients.',
        ])->assertRedirect(route('staff.enquiries.show', $enquiry));
        $this->assertFalse($enquiry->fresh()->follow_up_client);
        $this->assertTrue($enquiry->fresh()->follow_up_agent);

        // Office Executive: can view/create/edit/toggle Agents, create Clients/Units inline, and create Enquiries
        $this->actingAs($executive, 'staff')->get(route('staff.agents.edit', $agent))->assertOk();
        $this->actingAs($executive, 'staff')->put(route('staff.agents.update', $agent), [
            'name' => 'Matrix Agent Edited',
            'mobile' => '9810010010',
            'is_active' => '1',
        ])->assertRedirect(route('staff.agents.show', $agent));
        $this->assertSame('Matrix Agent Edited', $agent->fresh()->name);

        // Super Admin on Admin portal: full access
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'admin')->get(route('admin.agents.create'))->assertOk();
        $this->actingAs($admin, 'admin')->post(route('admin.agents.status', $agent), [
            'status' => RecordStatus::Inactive->value,
            'confirm_status' => '1',
        ])->assertRedirect(route('admin.agents.show', $agent));
        $this->assertSame(RecordStatus::Inactive, $agent->fresh()->status);
    }
}
