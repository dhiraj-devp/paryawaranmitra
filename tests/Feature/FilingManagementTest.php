<?php

namespace Tests\Feature;

use App\Enums\DocumentCollectionStatus;
use App\Enums\DocumentReuseScope;
use App\Enums\RecordStatus;
use App\Enums\StageState;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\DocumentCategory;
use App\Models\DocumentCollection;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use App\Models\MasterDocument;
use App\Models\Service;
use App\Models\ServiceDocument;
use App\Models\ServiceWorkflow;
use App\Models\WorkOrder;
use App\Models\WorkflowStage;
use App\Models\WorkflowTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class FilingManagementTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_documents_are_reused_only_inside_their_scope_and_stay_snapshotted(): void
    {
        $manager = $this->makeUser('office-manager');
        $category = DocumentCategory::query()->firstOrFail();
        $client = Client::factory()->create();
        $unitOne = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical', 'name' => 'Unit 1']);
        $unitTwo = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical', 'name' => 'Unit 2']);
        $otherClient = Client::factory()->create();
        $otherUnit = IndustryUnit::factory()->for($otherClient)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        $pan = $this->document($category, 'PAN Card', DocumentReuseScope::Client);
        $layout = $this->document($category, 'Layout Plan', DocumentReuseScope::IndustryUnit);
        $undertaking = $this->document($category, 'Undertaking', DocumentReuseScope::WorkOrder);
        $this->require($service, $pan, 1);
        $this->require($service, $layout, 2);
        $this->require($service, $undertaking, 3);

        $first = $this->convert($manager, $client, $unitOne, $service);
        $panRow = $first->checklist()->where('master_document_id', $pan->id)->firstOrFail();

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$first, $panRow]), [
                'collected' => '1',
                'valid_until' => '2027-01-01',
            ])
            ->assertRedirect();

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$first, $first->checklist()->where('master_document_id', $layout->id)->first()]), [
                'collected' => '1',
            ])
            ->assertRedirect();

        $second = $this->convert($manager, $client, $unitTwo, $service);
        $this->assertTrue($second->checklist()->where('master_document_id', $pan->id)->firstOrFail()->isCollected());
        $this->assertFalse($second->checklist()->where('master_document_id', $layout->id)->firstOrFail()->isCollected());
        $this->assertFalse($second->checklist()->where('master_document_id', $undertaking->id)->firstOrFail()->isCollected());

        $third = $this->convert($manager, $otherClient, $otherUnit, $service);
        $this->assertFalse($third->checklist()->where('master_document_id', $pan->id)->firstOrFail()->isCollected());

        $collection = DocumentCollection::query()->where('master_document_id', $pan->id)->firstOrFail();
        $collection->status = DocumentCollectionStatus::Rejected;
        $collection->save();

        $fourth = $this->convert($manager, $client, $unitOne, $service);
        $this->assertFalse($fourth->checklist()->where('master_document_id', $pan->id)->firstOrFail()->isCollected());

        $this->require($service, $pan, 1, false);
        $this->assertSame(3, $first->fresh()->checklist()->count());
        $this->assertTrue($first->checklist()->where('master_document_id', $pan->id)->firstOrFail()->is_required);
    }

    public function test_a_workflow_snapshot_does_not_follow_later_template_edits(): void
    {
        $manager = $this->makeUser('office-manager');
        $accounts = $this->makeUser('accounts');
        [$client, $unit, $service] = $this->eligible();
        $template = WorkflowTemplate::query()->where('is_starter', true)->firstOrFail();
        $assignment = new ServiceWorkflow;
        $assignment->service_id = $service->id;
        $assignment->workflow_template_id = $template->id;
        $assignment->save();

        $order = $this->convert($manager, $client, $unit, $service);
        $original = $order->stages()->orderBy('sequence')->pluck('name')->all();
        $this->assertSame('Document Collection', $original[0]);

        WorkflowStage::query()->where('workflow_template_id', $template->id)->where('sequence', 1)->update(['name' => 'Renamed collection']);

        $this->assertSame($original, $order->fresh()->stages()->orderBy('sequence')->pluck('name')->all());

        $stage = $order->stages()->orderBy('sequence')->firstOrFail();
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage]), [
                'state' => StageState::Completed->value,
            ])
            ->assertRedirect();

        $this->assertSame(StageState::Completed, $stage->fresh()->state);
        $this->assertDatabaseHas('work_order_stage_histories', [
            'work_order_stage_id' => $stage->id,
            'to_state' => StageState::Completed->value,
        ]);

        $this->actingAs($accounts, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage]), [
                'state' => StageState::Pending->value,
            ])
            ->assertForbidden();
    }

    public function test_tasks_follow_ups_and_agents_follow_the_access_rules(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $order = $this->convert($manager, $client, $unit, $service);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.tasks.store', $order), [
                'title' => 'Collect the GST certificate',
                'priority' => 'high',
                'status' => 'todo',
            ])
            ->assertRedirect();

        $task = $order->tasks()->firstOrFail();

        $this->actingAs($manager, 'staff')
            ->put(route('staff.work-orders.tasks.update', [$order, $task]), [
                'title' => 'Collect the GST certificate',
                'priority' => 'urgent',
                'status' => 'completed',
            ])
            ->assertRedirect();

        $this->assertNotNull($task->fresh()->completed_at);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.follow-ups.store'), [
                'followable_type' => 'work_order',
                'followable_id' => $order->id,
                'type' => 'call',
                'scheduled_at' => '2026-11-01 10:00:00',
                'notes' => 'The call already happened.',
                'follow_up_status' => 'completed',
                'return_to' => 'parent',
            ])
            ->assertRedirect();

        $this->actingAs($manager, 'staff')
            ->post(route('staff.follow-ups.store'), [
                'followable_type' => 'work_order',
                'followable_id' => $order->id,
                'type' => 'email',
                'scheduled_at' => now()->subDay()->format('Y-m-d H:i:s'),
                'notes' => 'This reminder is overdue.',
                'follow_up_status' => 'pending',
                'return_to' => 'parent',
            ])
            ->assertRedirect();

        $this->assertTrue($order->followUpRecords()->where('status', 'pending')->firstOrFail()->isOverdue());

        $this->actingAs($manager, 'staff')
            ->post(route('staff.clients.store'), [
                'legal_name' => 'Agent Managed Chemicals',
                'constitution' => 'private_limited',
                'state' => 'Maharashtra',
                'managed_by_agent' => '1',
                'agent_choice' => 'new',
                'agent_name' => 'Western Liaison',
                'agent_mobile' => '9876500000',
            ])
            ->assertRedirect();

        $created = Client::query()->where('legal_name', 'Agent Managed Chemicals')->firstOrFail();
        $this->assertNotNull($created->agent_id);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.clients.store'), [
                'legal_name' => 'Second Agent Client',
                'constitution' => 'private_limited',
                'state' => 'Maharashtra',
                'managed_by_agent' => '1',
                'agent_choice' => 'existing',
                'agent_id' => $created->agent_id,
            ])
            ->assertRedirect();

        $agent = $created->agent;
        $agent->status = RecordStatus::Inactive;
        $agent->save();

        $this->assertSame($agent->id, $created->fresh()->agent_id);
        $this->assertTrue(AuditLog::query()->where('action', 'agent.created')->exists());
    }

    public function test_the_new_document_and_category_forms_open(): void
    {
        $admin = $this->makeUser('super-admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.documents.create'))
            ->assertOk()
            ->assertSee(__('filing.document'));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.documents.categories.create'))
            ->assertOk()
            ->assertSee(__('filing.category'));
    }

    public function test_an_extra_document_can_be_added_without_changing_the_service(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $category = DocumentCategory::query()->firstOrFail();
        $extra = $this->document($category, 'Authorization Letter', DocumentReuseScope::WorkOrder);
        $order = $this->convert($manager, $client, $unit, $service);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.store', $order), [
                'master_document_id' => $extra->id,
                'is_required' => '1',
            ])
            ->assertRedirect();

        $this->assertTrue($order->checklist()->where('master_document_id', $extra->id)->exists());
        $this->assertFalse(ServiceDocument::query()->where('service_id', $service->id)->where('master_document_id', $extra->id)->exists());

        // Test that the same document can be added again (e.g. repeated instances/copies)
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.store', $order), [
                'master_document_id' => $extra->id,
                'is_required' => '0',
            ])
            ->assertRedirect();

        $this->assertSame(2, $order->checklist()->where('master_document_id', $extra->id)->count());

        // Test that viewing the work order details page does not throw LazyLoadingViolationException
        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.show', $order))
            ->assertOk();
    }

    private function document(DocumentCategory $category, string $name, DocumentReuseScope $scope): MasterDocument
    {
        $document = new MasterDocument;
        $document->document_category_id = $category->id;
        $document->name = $name;
        $document->reuse_scope = $scope;
        $document->status = RecordStatus::Active;
        $document->tracks_expiry = false;
        $document->display_order = 1;
        $document->save();

        return $document;
    }

    private function require(Service $service, MasterDocument $document, int $order, bool $required = true): void
    {
        $link = ServiceDocument::query()->where('service_id', $service->id)->where('master_document_id', $document->id)->first() ?? new ServiceDocument;
        $link->service_id = $service->id;
        $link->master_document_id = $document->id;
        $link->is_required = $required;
        $link->display_order = $order;
        $link->save();
    }

    private function convert($user, Client $client, IndustryUnit $unit, Service $service): WorkOrder
    {
        $enquiry = Enquiry::factory()->create([
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'status' => 'new',
        ]);

        $this->actingAs($user, 'staff')
            ->post(route('staff.enquiries.convert', $enquiry), [
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'service_id' => $service->id,
                'assigned_to' => '',
                'work_description' => 'Prepare the application.',
                'start_date' => '2026-11-18',
                'target_completion_date' => '2026-12-31',
                'internal_notes' => '',
                'confirm_conversion' => '1',
            ])
            ->assertRedirect();

        return WorkOrder::query()->where('enquiry_id', $enquiry->id)->firstOrFail();
    }

    /**
     * @return array{0: Client, 1: IndustryUnit, 2: Service}
     */
    private function eligible(): array
    {
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        return [$client, $unit, $service];
    }

    public function test_document_code_is_generated_automatically_when_not_provided(): void
    {
        $manager = $this->makeUser('office-manager');
        $category = new DocumentCategory(['name' => 'Legal']);
        $category->status = RecordStatus::Active;
        $category->save();

        $this->actingAs($manager, 'staff')
            ->post(route('staff.documents.store'), [
                'document_category_id' => $category->id,
                'name' => 'Consent to Establish Document',
                'reuse_scope' => 'client',
            ])
            ->assertRedirect();

        $document = MasterDocument::where('name', 'Consent to Establish Document')->firstOrFail();
        $this->assertNotNull($document->code);
        $this->assertStringStartsWith('DOC-', $document->code);
    }

    public function test_documents_index_supports_search_and_filtering_and_shows_serial(): void
    {
        $manager = $this->makeUser('office-manager');
        $cat1 = new DocumentCategory(['name' => 'Statutory']);
        $cat1->status = RecordStatus::Active;
        $cat1->save();

        $cat2 = new DocumentCategory(['name' => 'Technical']);
        $cat2->status = RecordStatus::Active;
        $cat2->save();

        $doc1 = new MasterDocument([
            'name' => 'Water Test Report',
            'code' => 'DOC-WATER',
        ]);
        $doc1->document_category_id = $cat1->id;
        $doc1->reuse_scope = DocumentReuseScope::IndustryUnit;
        $doc1->status = RecordStatus::Active;
        $doc1->save();

        $doc2 = new MasterDocument([
            'name' => 'Air Stack Monitoring',
            'code' => 'DOC-AIR',
        ]);
        $doc2->document_category_id = $cat2->id;
        $doc2->reuse_scope = DocumentReuseScope::WorkOrder;
        $doc2->status = RecordStatus::Active;
        $doc2->save();

        // Search test
        $response = $this->actingAs($manager, 'staff')
            ->get(route('staff.documents.index', ['q' => 'Water']));
        $response->assertOk();
        $response->assertSee('Water Test Report');
        $response->assertDontSee('Air Stack Monitoring');

        // Category filter test
        $response = $this->actingAs($manager, 'staff')
            ->get(route('staff.documents.index', ['category_id' => $cat2->id]));
        $response->assertOk();
        $response->assertSee('Air Stack Monitoring');
        $response->assertDontSee('Water Test Report');

        // Reuse scope filter test
        $response = $this->actingAs($manager, 'staff')
            ->get(route('staff.documents.index', ['reuse_scope' => 'work_order']));
        $response->assertOk();
        $response->assertSee('Air Stack Monitoring');
        $response->assertDontSee('Water Test Report');
    }

    public function test_workflow_stages_can_be_repeated_multiple_times(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $order = $this->convert($manager, $client, $unit, $service);

        $template = new WorkflowTemplate(['name' => 'MPCB Filing']);
        $template->status = RecordStatus::Active;
        $template->save();

        $template->stages()->create(['name' => 'Document Verification', 'sequence' => 1]);
        $template->stages()->create(['name' => 'Scrutiny', 'sequence' => 2]);
        $template->stages()->create(['name' => 'Final Grant', 'sequence' => 3, 'is_terminal' => true]);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.workflow.initialize', $order), [
                'workflow_template_id' => $template->id,
                'confirm_initialize' => '1',
            ])
            ->assertRedirect();

        $this->assertCount(3, $order->fresh()->stages);

        // Advance through Stage 1
        $stage1 = $order->stages()->where('sequence', 1)->firstOrFail();
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'advance' => '1',
                'state' => 'completed',
            ]);

        // Stage 2 (Scrutiny) is now in progress
        $stage2 = $order->stages()->where('sequence', 2)->firstOrFail();
        $this->assertSame(StageState::InProgress, $stage2->fresh()->state);
        $this->assertSame('Scrutiny', $stage2->name);

        // Complete Stage 2
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage2]), [
                'advance' => '1',
                'state' => 'completed',
            ]);

        // Department sends query: Scrutiny needs to happen again! Repeat Scrutiny
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.repeat', [$order, $stage2]), [
                'notes' => 'Second scrutiny after replying to department query',
            ])
            ->assertRedirect();

        // Work order now has 4 stages total!
        $stages = $order->fresh()->stages()->orderBy('sequence')->get();
        $this->assertCount(4, $stages);

        // Check stages sequence and names:
        // 1: Document Verification (Completed)
        // 2: Scrutiny (Completed)
        // 3: Scrutiny (InProgress - repeated!)
        // 4: Final Grant (Pending - shifted up from 3)
        $this->assertSame('Document Verification', $stages[0]->name);
        $this->assertSame(StageState::Completed, $stages[0]->state);

        $this->assertSame('Scrutiny', $stages[1]->name);
        $this->assertSame(StageState::Completed, $stages[1]->state);

        $this->assertSame('Scrutiny', $stages[2]->name);
        $this->assertSame(StageState::InProgress, $stages[2]->state);
        $this->assertSame(3, $stages[2]->sequence);
        $this->assertSame('Second scrutiny after replying to department query', $stages[2]->notes);

        $this->assertSame('Final Grant', $stages[3]->name);
        $this->assertSame(4, $stages[3]->sequence);
        $this->assertSame(StageState::Pending, $stages[3]->state);

        // Stage history verifies the repeat event
        $this->assertDatabaseHas('work_order_stage_histories', [
            'work_order_stage_id' => $stages[2]->id,
            'to_state' => StageState::InProgress->value,
        ]);
    }

    public function test_documents_can_be_marked_collected_with_checkbox_only(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $order = $this->convert($manager, $client, $unit, $service);

        $category = new DocumentCategory(['name' => 'General']);
        $category->status = RecordStatus::Active;
        $category->save();

        $master = $this->document($category, 'PAN Card', DocumentReuseScope::Client);
        $this->require($service, $master, 1, true);

        // Re-snapshot service documents
        app(\App\Actions\Filing\InitializeWorkOrderFiling::class)->execute($order, $manager);

        $row = $order->fresh()->checklist()->where('master_document_id', $master->id)->firstOrFail();
        $this->assertFalse($row->isCollected());

        // Collect using tick mark only (no file)
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$order, $row]), [
                'collected' => '1',
                'notes' => 'Physical copy verified in office',
            ])
            ->assertRedirect();

        $this->assertTrue($row->fresh()->isCollected());
        $this->assertNull($row->fresh()->collection?->current_version_id);

        // Untick mark
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$order, $row]), [
                'collected' => '0',
            ])
            ->assertRedirect();

        $this->assertFalse($row->fresh()->isCollected());
    }

    public function test_stages_can_be_deleted_and_marked_done_or_undone(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $order = $this->convert($manager, $client, $unit, $service);

        $template = new WorkflowTemplate(['name' => 'Testing Template']);
        $template->status = RecordStatus::Active;
        $template->save();

        $template->stages()->create(['sequence' => 1, 'name' => 'Stage 1', 'is_optional' => false, 'is_terminal' => false]);
        $template->stages()->create(['sequence' => 2, 'name' => 'Stage 2', 'is_optional' => false, 'is_terminal' => false]);
        $template->stages()->create(['sequence' => 3, 'name' => 'Stage 3', 'is_optional' => false, 'is_terminal' => true]);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.workflow.initialize', $order), [
                'workflow_template_id' => $template->id,
                'confirm_initialize' => '1',
            ])
            ->assertRedirect();

        $stages = $order->fresh()->stages;
        $this->assertCount(3, $stages);
        $stageOne = $stages[0];
        $stageTwo = $stages[1];

        // Mark Stage 1 as Done
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stageOne]), [
                'state' => StageState::Completed->value,
            ])
            ->assertRedirect();

        $this->assertSame(StageState::Completed, $stageOne->fresh()->state);
        $this->assertNotNull($stageOne->fresh()->completed_at);

        // Mark Stage 1 as Undone
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stageOne]), [
                'state' => StageState::InProgress->value,
            ])
            ->assertRedirect();

        $this->assertSame(StageState::InProgress, $stageOne->fresh()->state);
        $this->assertNull($stageOne->fresh()->completed_at);

        // Delete Stage 2
        $this->actingAs($manager, 'staff')
            ->delete(route('staff.work-orders.stages.destroy', [$order, $stageTwo]))
            ->assertRedirect();

        $remaining = $order->fresh()->stages;
        $this->assertCount(2, $remaining);
        $this->assertSame('Stage 1', $remaining[0]->name);
        $this->assertSame(1, $remaining[0]->sequence);
        $this->assertSame('Stage 3', $remaining[1]->name);
        $this->assertSame(2, $remaining[1]->sequence);
    }

    public function test_tasks_can_be_created_without_due_date_or_status_and_completed_and_deleted(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service] = $this->eligible();
        $order = $this->convert($manager, $client, $unit, $service);

        // 1. Create task with only title and priority (no status, no due_at)
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.tasks.store', $order), [
                'title' => 'Follow up on PCB query',
                'priority' => 'high',
            ])
            ->assertRedirect();

        $task = $order->fresh()->tasks->firstOrFail();
        $this->assertSame('Follow up on PCB query', $task->title);
        $this->assertSame(\App\Enums\TaskStatus::Todo, $task->status);
        $this->assertNull($task->due_at);

        // 2. Mark task done (toggle status to completed)
        $this->actingAs($manager, 'staff')
            ->put(route('staff.work-orders.tasks.update', [$order, $task]), [
                'status' => 'completed',
            ])
            ->assertRedirect();

        $this->assertSame(\App\Enums\TaskStatus::Completed, $task->fresh()->status);
        $this->assertNotNull($task->fresh()->completed_at);

        // 3. Mark task undone (reopen to in_progress)
        $this->actingAs($manager, 'staff')
            ->put(route('staff.work-orders.tasks.update', [$order, $task]), [
                'status' => 'in_progress',
            ])
            ->assertRedirect();

        $this->assertSame(\App\Enums\TaskStatus::InProgress, $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_at);

        // 4. Delete task
        $this->actingAs($manager, 'staff')
            ->delete(route('staff.work-orders.tasks.destroy', [$order, $task]), [
                'confirm_delete' => '1',
            ])
            ->assertRedirect();

        $this->assertCount(0, $order->fresh()->tasks);
    }
}
