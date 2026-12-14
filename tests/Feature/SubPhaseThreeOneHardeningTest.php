<?php

namespace Tests\Feature;

use App\Enums\DocumentCollectionStatus;
use App\Enums\DocumentReuseScope;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMode;
use App\Enums\RecordStatus;
use App\Enums\StageState;
use App\Enums\WorkOrderStatus;
use App\Models\Client;
use App\Models\DocumentCategory;
use App\Models\DocumentCollection;
use App\Models\DocumentCollectionVersion;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use App\Models\Invoice;
use App\Models\MasterDocument;
use App\Models\Receipt;
use App\Models\Service;
use App\Models\ServiceDocument;
use App\Models\ServiceWorkflow;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderStage;
use App\Models\WorkOrderStageHistory;
use App\Models\WorkflowTemplate;
use App\Services\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class SubPhaseThreeOneHardeningTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_stage_names_render_correctly_across_views_and_exports(): void
    {
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service, $enquiry, $order] = $this->createConvertedWorkOrder($manager);

        $template = new WorkflowTemplate(['name' => 'Consent Filing Flow']);
        $template->status = RecordStatus::Active;
        $template->save();
        $template->stages()->create([
            'sequence' => 1,
            'name' => 'Initial Technical Scrutiny',
            'is_optional' => false,
            'is_terminal' => false,
        ]);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.workflow.initialize', $order), [
                'workflow_template_id' => $template->id,
                'confirm_initialize' => '1',
            ])
            ->assertRedirect();

        // 1. Enquiries index
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.index'))
            ->assertOk()
            ->assertSee('Initial Technical Scrutiny');

        // 2. Enquiries show (overview + services tab)
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', ['enquiry' => $enquiry, 'tab' => 'services']))
            ->assertOk()
            ->assertSee('Initial Technical Scrutiny');

        // 3. Enquiries CSV export
        $csvResponse = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.export.excel'))
            ->assertOk();
        $this->assertStringContainsString('Initial Technical Scrutiny', $csvResponse->streamedContent());

        // 4. Enquiries PDF endpoint & Blade template rendering
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.export.pdf'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $pdfHtml = view('enquiries.report_pdf', [
            'enquiries' => Enquiry::query()->with(['client', 'industryUnit', 'originalAgent', 'agent', 'assignee', 'service', 'workOrder.stages'])->get(),
            'filters' => [],
            'generatedAt' => now(),
            'generatedBy' => $manager->name,
            'company' => config('company', []),
        ])->render();
        $this->assertStringContainsString('Initial Technical Scrutiny', $pdfHtml);

        // 5. Industry unit detail page
        $this->actingAs($manager, 'staff')
            ->get(route('staff.clients.units.show', [$client, $unit]))
            ->assertOk()
            ->assertSee('Initial Technical Scrutiny');
    }

    public function test_stage_management_controls_history_and_validation_rules(): void
    {
        $manager = $this->makeUser('office-manager');
        $consultant = $this->makeUser('consultant');
        $accounts = $this->makeUser('accounts');
        [$client, $unit, $service, $enquiry, $order] = $this->createConvertedWorkOrder($manager);

        $template = new WorkflowTemplate(['name' => 'Detailed MPCB Workflow']);
        $template->status = RecordStatus::Active;
        $template->save();
        $template->stages()->create(['sequence' => 1, 'name' => 'Mandatory Intake', 'is_optional' => false, 'is_terminal' => false]);
        $template->stages()->create(['sequence' => 2, 'name' => 'Optional Site Visit', 'is_optional' => true, 'is_terminal' => false]);
        $template->stages()->create(['sequence' => 3, 'name' => 'Final Approval', 'is_optional' => false, 'is_terminal' => true]);

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.workflow.initialize', $order), [
                'workflow_template_id' => $template->id,
                'confirm_initialize' => '1',
            ])
            ->assertRedirect();

        $stages = $order->fresh()->stages()->orderBy('sequence')->get();
        $stage1 = $stages[0];
        $stage2 = $stages[1];

        // Initial snapshot creates history event for Stage 1
        $this->assertDatabaseHas('work_order_stage_histories', [
            'work_order_stage_id' => $stage1->id,
            'from_state' => null,
            'to_state' => StageState::InProgress->value,
        ]);

        // Unauthorized staff cannot update stage assignment or status
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::InProgress->value,
                'assigned_to' => $consultant->id,
            ])
            ->assertForbidden();

        // Assign staff & notes to Stage 1
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::InProgress->value,
                'assigned_to' => $consultant->id,
                'notes' => 'Waiting for lab test certificate',
            ])
            ->assertRedirect();

        $stage1->refresh();
        $this->assertSame($consultant->id, $stage1->assigned_to);
        $this->assertSame('Waiting for lab test certificate', $stage1->notes);

        // Blocking requires a meaningful reason in notes
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::Blocked->value,
                'notes' => '   ',
            ])
            ->assertSessionHasErrors('notes');

        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::Blocked->value,
                'notes' => 'MPCB portal down for maintenance',
            ])
            ->assertRedirect();

        $stage1->refresh();
        $this->assertSame(StageState::Blocked, $stage1->state);
        $this->assertNull($stage1->completed_at);

        // Skipping non-optional stage fails backend validation even with reason
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::Skipped->value,
                'skip_reason' => 'Trying to bypass mandatory step',
            ])
            ->assertSessionHasErrors('skip_reason');

        // Skipping optional stage without reason fails
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage2]), [
                'state' => StageState::Skipped->value,
                'skip_reason' => ' ',
            ])
            ->assertSessionHasErrors('skip_reason');

        // Skipping optional stage with reason succeeds
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage2]), [
                'state' => StageState::Skipped->value,
                'skip_reason' => 'Already inspected last quarter',
            ])
            ->assertRedirect();

        $stage2->refresh();
        $this->assertSame(StageState::Skipped, $stage2->state);
        $this->assertSame('Already inspected last quarter', $stage2->skip_reason);
        $this->assertNotNull($stage2->completed_at);

        // Unassigning staff works cleanly
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.update', [$order, $stage1]), [
                'state' => StageState::Completed->value,
                'assigned_to' => '',
                'notes' => 'Completed after portal recovery',
            ])
            ->assertRedirect();

        $this->assertNull($stage1->fresh()->assigned_to);

        // Stage history is retained chronologically & visible in Work Order view
        $this->assertGreaterThanOrEqual(4, $stage1->history()->count());
        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.show', $order))
            ->assertOk()
            ->assertSee('Completed after portal recovery')
            ->assertSee('Already inspected last quarter')
            ->assertSee($consultant->name);

        // Adding an active stage & deleting a stage both preserve/record automatic history transitions
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.stages.store', $order), [
                'name' => 'Site Clarification',
                'activate_now' => '1',
            ])
            ->assertRedirect();

        $addedStage = $order->fresh()->stages()->where('name', 'Site Clarification')->firstOrFail();
        $this->assertDatabaseHas('work_order_stage_histories', [
            'work_order_stage_id' => $addedStage->id,
            'to_state' => StageState::InProgress->value,
        ]);

        // Deleting active added stage auto-promotes Stage 3 (Pending -> InProgress) and logs history
        $stage3 = $order->fresh()->stages()->where('name', 'Final Approval')->firstOrFail();
        $this->actingAs($manager, 'staff')
            ->delete(route('staff.work-orders.stages.destroy', [$order, $addedStage]))
            ->assertRedirect();

        $this->assertSame(StageState::InProgress, $stage3->fresh()->state);
        $this->assertDatabaseHas('work_order_stage_histories', [
            'work_order_stage_id' => $stage3->id,
            'from_state' => StageState::Pending->value,
            'to_state' => StageState::InProgress->value,
        ]);
    }

    public function test_document_version_history_and_download_authorization(): void
    {
        Storage::fake(config('security.documents_disk'));

        $manager = $this->makeUser('office-manager');
        $executive = $this->makeUser('office-executive');
        $accounts = $this->makeUser('accounts');

        $category = DocumentCategory::query()->firstOrFail();
        $master = new MasterDocument([
            'document_category_id' => $category->id,
            'name' => 'Factory Layout Plan',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Active,
            'tracks_expiry' => false,
            'display_order' => 1,
        ]);
        $master->save();

        [$clientA, $unitA, $serviceA, $enquiryA, $orderA] = $this->createConvertedWorkOrder($manager);
        $linkA = new ServiceDocument;
        $linkA->service_id = $serviceA->id;
        $linkA->master_document_id = $master->id;
        $linkA->is_required = true;
        $linkA->display_order = 1;
        $linkA->save();
        app(\App\Actions\Filing\InitializeWorkOrderFiling::class)->execute($orderA, $manager);
        $docRowA = $orderA->checklist()->where('master_document_id', $master->id)->firstOrFail();

        // Second independent client & work order
        [$clientB, $unitB, $serviceB, $enquiryB, $orderB] = $this->createConvertedWorkOrder($manager);
        $linkB = new ServiceDocument;
        $linkB->service_id = $serviceB->id;
        $linkB->master_document_id = $master->id;
        $linkB->is_required = true;
        $linkB->display_order = 1;
        $linkB->save();
        app(\App\Actions\Filing\InitializeWorkOrderFiling::class)->execute($orderB, $manager);
        $docRowB = $orderB->checklist()->where('master_document_id', $master->id)->firstOrFail();

        // Upload v1 and v2 for Work Order A
        $file1 = UploadedFile::fake()->createWithContent('layout-v1.pdf', 'version-1-bytes');
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$orderA, $docRowA]), [
                'collected' => '1',
                'valid_until' => '2027-06-30',
                'notes' => 'Initial draft upload',
                'file' => $file1,
            ])
            ->assertRedirect();

        $file2 = UploadedFile::fake()->createWithContent('layout-v2.pdf', 'version-2-bytes');
        $this->actingAs($manager, 'staff')
            ->post(route('staff.work-orders.documents.collect', [$orderA, $docRowA]), [
                'collected' => '1',
                'valid_until' => '2028-06-30',
                'notes' => 'Revised signed upload',
                'file' => $file2,
            ])
            ->assertRedirect();

        $collectionA = $docRowA->fresh('collection.versions')->collection;
        $this->assertCount(2, $collectionA->versions);
        $v1 = $collectionA->versions->firstWhere('version_number', 1);
        $v2 = $collectionA->versions->firstWhere('version_number', 2);
        $this->assertNotNull($v1);
        $this->assertNotNull($v2);
        $this->assertSame($v2->id, $collectionA->current_version_id);

        // Version history shows both versions descending with Current badge on work order view
        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.show', $orderA))
            ->assertOk()
            ->assertSee('v2')
            ->assertSee('v1')
            ->assertSee('layout-v1.pdf')
            ->assertSee('layout-v2.pdf')
            ->assertSee(__('filing.current_version'));

        // Authorized user can download historical v1 AND current v2
        $this->actingAs($executive, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderA, $docRowA, $v1]))
            ->assertOk();

        $this->actingAs($executive, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderA, $docRowA, $v2]))
            ->assertOk();

        // Unauthorized user (accounts has work-orders.view but NOT documents.view) is denied
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderA, $docRowA, $v2]))
            ->assertForbidden();

        $this->actingAs($accounts, 'staff')
            ->get(route('staff.documents.download', $v2))
            ->assertForbidden();

        // Cross-Work-Order scoped route attempt is denied (404)
        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderB, $docRowA, $v2]))
            ->assertNotFound();

        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderB, $docRowB, $v2]))
            ->assertNotFound();

        // Cross-Work-Order & Cross-client query context tampering on documents.download is denied (403)
        $this->actingAs($manager, 'staff')
            ->get(route('staff.documents.download', ['version' => $v2, 'work_order_id' => $orderB->id]))
            ->assertForbidden();

        $this->actingAs($manager, 'staff')
            ->get(route('staff.documents.download', ['version' => $v2, 'client_id' => $clientB->id]))
            ->assertForbidden();

        // Non-existent version returns 404
        $this->actingAs($manager, 'staff')
            ->get('/staff/document-files/999999')
            ->assertNotFound();

        // Missing physical file on private disk returns safe 404 (not 500)
        Storage::disk(config('security.documents_disk'))->delete($v1->path);
        $this->actingAs($manager, 'staff')
            ->get(route('staff.work-orders.documents.versions.download', [$orderA, $docRowA, $v1]))
            ->assertNotFound();
    }

    public function test_invoice_store_calculates_partial_percentage_and_multi_line_precision(): void
    {
        $accounts = $this->makeUser('accounts');
        $manager = $this->makeUser('office-manager');
        [$client, $unit, $service, $enquiry, $workOrder] = $this->createConvertedWorkOrder($manager);

        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.store'), [
                'work_order_id' => $workOrder->id,
                'invoice_date' => '2026-12-01',
                'invoice_type' => InvoiceType::Partial->value,
                'partial_percentage' => 40,
                'lines' => [
                    [
                        'description' => 'CTE Application Consultancy',
                        'quantity' => 1,
                        'rate' => 25000,
                        'tax_amount' => 4500,
                    ],
                    [
                        'description' => 'Ambient Monitoring',
                        'quantity' => 2,
                        'rate' => 5000,
                        'tax_amount' => 1800,
                    ],
                ],
            ])
            ->assertRedirect();

        $invoice = Invoice::query()->firstOrFail();
        $this->assertEquals(14000, (float) $invoice->subtotal);
        $this->assertEquals(2520, (float) $invoice->tax_amount);
        $this->assertEquals(16520, (float) $invoice->grand_total);
        $this->assertCount(2, $invoice->lines);
        $this->assertStringContainsString('40% payment', $invoice->lines->first()->description);
    }

    public function test_receipt_locking_decimal_validation_transaction_safety_and_authorization(): void
    {
        $accounts = $this->makeUser('accounts');
        $manager = $this->makeUser('office-manager');
        $executive = $this->makeUser('office-executive');
        $admin = $this->makeUser('super-admin');
        [$client, $unit, $service, $enquiry, $workOrder] = $this->createConvertedWorkOrder($manager);

        $invoice = new Invoice([
            'invoice_number' => 'INV-2026-0100',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-12-01',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => '1000.00',
            'tax_amount' => '0.00',
            'grand_total' => '1000.00',
            'paid_amount' => '0.00',
            'balance_due' => '1000.00',
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $invoice->save();

        // Authorization boundaries: view-only manager & unrelated executive cannot store receipts
        $this->actingAs($manager, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-12-02',
                'amount' => '100.00',
                'payment_mode' => PaymentMode::Cash->value,
            ])
            ->assertForbidden();

        $this->actingAs($executive, 'staff')
            ->get(route('staff.receipts.index'))
            ->assertForbidden();

        // Overpayment by even 0.01 is strictly rejected (old + 0.01 tolerance removed)
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-12-02',
                'amount' => '1000.01',
                'payment_mode' => PaymentMode::UPI->value,
            ])
            ->assertSessionHasErrors('amount');

        $this->assertCount(0, $invoice->fresh()->receipts);

        // Partial payment 400.25 succeeds
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-12-02',
                'amount' => '400.25',
                'payment_mode' => PaymentMode::NEFT_RTGS->value,
                'reference_number' => 'UTR-1001',
            ])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('400.25', $invoice->paid_amount);
        $this->assertSame('599.75', $invoice->balance_due);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $invoice->status);

        // If another concurrent transaction already inserted a receipt behind stale balance_due,
        // ReceiptController::store re-validates under lockForUpdate against live receipts sum
        $staleSnapshot = Invoice::query()->findOrFail($invoice->id);
        Receipt::query()->create([
            'receipt_number' => 'REC-2026-9991',
            'invoice_id' => $invoice->id,
            'client_id' => $client->id,
            'work_order_id' => $workOrder->id,
            'receipt_date' => '2026-12-03',
            'amount' => '300.00',
            'payment_mode' => PaymentMode::BankTransfer,
            'received_by' => $accounts->id,
            'created_by' => $accounts->id,
        ]);
        // Suppose invoice->balance_due hadn't even updated yet on $invoice (599.75), attempting 300.00 succeeds? No, remaining is 299.75 -> 300.00 must be rejected!
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $staleSnapshot), [
                'receipt_date' => '2026-12-03',
                'amount' => '300.00',
                'payment_mode' => PaymentMode::BankTransfer->value,
            ])
            ->assertSessionHasErrors('amount');

        // Exact remaining 299.75 succeeds cleanly & marks Paid
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-12-03',
                'amount' => '299.75',
                'payment_mode' => PaymentMode::BankTransfer->value,
            ])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('1000.00', $invoice->paid_amount);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);

        // Transaction safety: failed audit rolls back both receipt and invoice balance
        $secondInvoice = new Invoice([
            'invoice_number' => 'INV-2026-0101',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-12-03',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => '500.00',
            'tax_amount' => '0.00',
            'grand_total' => '500.00',
            'paid_amount' => '0.00',
            'balance_due' => '500.00',
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $secondInvoice->save();

        $failingAudit = new class extends AuditLogger
        {
            public function log(...$args): \App\Models\AuditLog
            {
                throw new RuntimeException('Simulated audit failure');
            }
        };
        $this->app->instance(AuditLogger::class, $failingAudit);

        try {
            $this->actingAs($accounts, 'staff')
                ->post(route('staff.invoices.receipts.store', $secondInvoice), [
                    'receipt_date' => '2026-12-04',
                    'amount' => '250.00',
                    'payment_mode' => PaymentMode::Cash->value,
                ])
                ->assertStatus(500);
        } finally {
            $this->app->forgetInstance(AuditLogger::class);
        }

        $secondInvoice->refresh();
        $this->assertSame('0.00', $secondInvoice->paid_amount);
        $this->assertSame('500.00', $secondInvoice->balance_due);
        $this->assertCount(0, $secondInvoice->receipts);

        // Hard deletion is forbidden server-side even for Super Admin
        $existingReceipt = $invoice->receipts()->firstOrFail();
        $this->actingAs($admin, 'admin')
            ->delete(route('admin.receipts.destroy', $existingReceipt))
            ->assertForbidden();
        $this->assertDatabaseHas('receipts', ['id' => $existingReceipt->id]);
    }

    /**
     * @return array{0: Client, 1: IndustryUnit, 2: Service, 3: Enquiry, 4: WorkOrder}
     */
    private function createConvertedWorkOrder(User $actor): array
    {
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        $enquiry = Enquiry::factory()->create([
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'status' => 'new',
        ]);

        $this->actingAs($actor, 'staff')
            ->post(route('staff.enquiries.convert', $enquiry), [
                'client_id' => $client->id,
                'industry_unit_id' => $unit->id,
                'service_id' => $service->id,
                'assigned_to' => '',
                'work_description' => 'Sub-Phase 3.1 test work order.',
                'start_date' => '2026-12-01',
                'target_completion_date' => '2026-12-31',
                'internal_notes' => '',
                'confirm_conversion' => '1',
            ])
            ->assertRedirect();

        $workOrder = WorkOrder::query()->where('enquiry_id', $enquiry->id)->firstOrFail();

        return [$client, $unit, $service, $enquiry->fresh(), $workOrder];
    }
}
