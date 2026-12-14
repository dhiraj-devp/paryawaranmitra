<?php

namespace Tests\Feature;

use App\Actions\ClientInfo\GenerateEnquiryClientInfoPdf;
use App\Actions\ClientInfo\SaveClientInfoTemplate;
use App\Enums\DocumentReuseScope;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\Client;
use App\Models\ClientInfoTemplate;
use App\Models\ClientInfoTemplateRevision;
use App\Models\DocumentCategory;
use App\Models\Enquiry;
use App\Models\EnquiryClientInfoDocument;
use App\Models\EnquiryClientInfoPdfVersion;
use App\Models\IndustryUnit;
use App\Models\MasterDocument;
use App\Models\Service;
use App\Models\ServiceDocument;
use App\Services\ClientInfo\ClientInfoTemplateMatcher;
use App\Services\ClientInfo\DefaultClientInfoTemplateSetup;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class EnquiryDashboardAndClientInfoPdfTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_single_file_identifier_is_generated_and_historical_enq_is_hidden_in_ui_and_exports(): void
    {
        $manager = $this->makeUser('office-manager');
        $client = Client::factory()->create(['legal_name' => 'Sahyadri Castings']);
        $unit = IndustryUnit::factory()->for($client)->create(['name' => 'MIDC Plot 4', 'industry_category' => 'metal']);
        $service = $this->cteService();

        // Create new enquiry through UI endpoint -> single FILE-2026-0001 allocated cleanly
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Vikram Joshi',
            'mobile' => '9876543210',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'New Consent to Establish',
        ])->assertRedirect();

        $created = Enquiry::query()->latest('id')->firstOrFail();
        $this->assertSame('FILE-2026-0001', $created->file_code);
        $this->assertSame('FILE-2026-0001', $created->number);

        // Historical enquiry having legacy ENQ-1999-0088 in `number` and FILE-2026-0088 in `file_code`
        $historical = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'number' => 'ENQ-1999-0088',
            'file_code' => 'FILE-2026-0088',
            'contact_name' => 'Legacy Contact',
        ]);

        // Dashboard, details, edit, and CSV export display FILE ID only (no ENQ- exposed)
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.index'))
            ->assertOk()
            ->assertSee('FILE-2026-0001')
            ->assertSee('FILE-2026-0088')
            ->assertDontSee('ENQ-1999-0088')
            ->assertDontSee(__('ui.enquiries.original_agent').':');

        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', $historical))
            ->assertOk()
            ->assertSee('FILE-2026-0088')
            ->assertDontSee('ENQ-1999-0088');

        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.edit', $historical))
            ->assertOk()
            ->assertSee('FILE-2026-0088')
            ->assertDontSee('ENQ-1999-0088');

        $csv = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.export.excel'))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('FILE-2026-0088', $csv);
        $this->assertStringNotContainsString('ENQ-1999-0088', $csv);

        // Essential filters (search by File ID, service_id, status, assigned_to, date range) & advanced filters still work
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.index', ['q' => 'FILE-2026-0088']))
            ->assertOk()
            ->assertSee('FILE-2026-0088')
            ->assertDontSee('FILE-2026-0001');
    }

    public function test_reference_seeder_is_idempotent_and_preserves_full_source_pdf_content(): void
    {
        $this->cteService();

        $setup = app(DefaultClientInfoTemplateSetup::class);
        $first = $setup->ensureReferenceTemplates();
        $second = $setup->ensureReferenceTemplates();

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ClientInfoTemplate::query()->where('code', DefaultClientInfoTemplateSetup::REFERENCE_TEMPLATE_CODE)->count());
        $this->assertSame(1, ClientInfoTemplateRevision::query()->where('client_info_template_id', $first->id)->count());

        $rev = $first->currentRevision()->with(['feeBands', 'sections'])->firstOrFail();
        $docSection = $rev->sections->firstWhere('section_key', 'annexure_a_documents');
        $this->assertCount(15, $docSection->content_json['document_items']);
        $this->assertSame('CA Certificate (Format Attached)', $docSection->content_json['document_items'][0]['title']);
        $this->assertStringContainsString('Furniture & Fixtures', $docSection->content_json['document_items'][0]['note']);

        // Fee bands: 4 investment slabs + 1 process fee
        $this->assertCount(5, $rev->feeBands);
    }

    public function test_investment_fee_band_validation_boundaries_gaps_and_no_overlaps(): void
    {
        $validator = app(InvestmentFeeBandValidator::class);

        // Overlapping range rejected
        try {
            $validator->validateAndNormalize([
                [
                    'band_type' => 'investment_slab',
                    'label' => 'Up to 60L',
                    'min_investment_lakhs' => '0.00',
                    'min_inclusive' => true,
                    'max_investment_lakhs' => '60.00',
                    'max_inclusive' => true,
                    'amount' => '1500.00',
                ],
                [
                    'band_type' => 'investment_slab',
                    'label' => 'Overlapping 60L-1Cr',
                    'min_investment_lakhs' => '60.00',
                    'min_inclusive' => true, // overlaps at 60.00!
                    'max_investment_lakhs' => '100.00',
                    'max_inclusive' => true,
                    'amount' => '5000.00',
                ],
            ]);
            $this->fail('Expected ValidationException for overlapping investment slabs.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fee_bands.1.min_investment_lakhs', $e->errors());
        }

        // Non-overlapping clean slabs with gap above 1000 Lakhs
        $clean = $validator->validateAndNormalize([
            [
                'band_type' => 'investment_slab',
                'label' => 'Up to 60L',
                'min_investment_lakhs' => '0.00',
                'min_inclusive' => true,
                'max_investment_lakhs' => '60.00',
                'max_inclusive' => true,
                'amount' => '1500.00',
            ],
            [
                'band_type' => 'investment_slab',
                'label' => '60L to 1Cr',
                'min_investment_lakhs' => '60.00',
                'min_inclusive' => false,
                'max_investment_lakhs' => '100.00',
                'max_inclusive' => true,
                'amount' => '5000.00',
            ],
        ]);

        // Exact boundary 60.00 resolves to 1500.00
        $at60 = $validator->resolveForInvestment($clean, '60.00');
        $this->assertSame('matched', $at60['status']);
        $this->assertSame('1500.00', $at60['amount']);

        // 60.01 resolves to 5000.00
        $at6001 = $validator->resolveForInvestment($clean, '60.01');
        $this->assertSame('matched', $at6001['status']);
        $this->assertSame('5000.00', $at6001['amount']);

        // Gap (150.00 > 100.00) never invents a fee
        $gap = $validator->resolveForInvestment($clean, '150.00');
        $this->assertSame('gap_unconfigured', $gap['status']);
        $this->assertNull($gap['amount']);

        // Missing investment never invents a fee
        $missing = $validator->resolveForInvestment($clean, null);
        $this->assertSame('investment_missing', $missing['status']);
        $this->assertNull($missing['amount']);
    }

    public function test_deterministic_template_matching_ambiguity_and_missing_template_rules(): void
    {
        $admin = $this->makeUser('super-admin');
        $serviceCte = $this->cteService();
        $serviceCto = Service::factory()->create(['code' => 'CTO', 'name' => 'Consent to Operate']);
        $serviceCto->industries()->create(['industry_category' => 'chemical']);

        $saver = app(SaveClientInfoTemplate::class);
        $saver->execute([
            'code' => 'TPL-1',
            'name' => 'Exact MIDC Casting',
            'service_id' => $serviceCte->id,
            'application_type' => 'C to E',
            'project_activity' => 'CI Casting',
            'industry_category' => 'metal',
            'location_type' => 'MIDC Plot',
            'status' => RecordStatus::Active,
            'is_default' => false,
            'document_list_title' => 'Docs 1',
            'fee_structure_title' => 'Fees 1',
        ], [], [], $admin);

        $saver->execute([
            'code' => 'TPL-DEFAULT',
            'name' => 'Default CTE',
            'service_id' => $serviceCte->id,
            'application_type' => 'C to E',
            'status' => RecordStatus::Active,
            'is_default' => true,
            'document_list_title' => 'Docs Default',
            'fee_structure_title' => 'Fees Default',
        ], [], [], $admin);

        $client = Client::factory()->create();
        $metalUnit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal', 'activity' => 'CI Casting']);
        $chemicalUnit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical', 'activity' => 'Solvents']);

        $enqExact = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $metalUnit->id,
            'service_id' => $serviceCte->id,
        ]);

        $matcher = app(ClientInfoTemplateMatcher::class);

        // Tier 1 exact match wins over default
        $t1 = $matcher->match($enqExact, 'C to E', 'CI Casting', 'MIDC Plot');
        $this->assertSame('matched', $t1['status']);
        $this->assertSame(1, $t1['tier']);
        $this->assertSame('TPL-1', $t1['template']->code);

        // Tier 4 default matches for same service when criteria not narrowed
        $enqDefault = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $chemicalUnit->id,
            'service_id' => $serviceCte->id,
        ]);
        $t4 = $matcher->match($enqDefault);
        $this->assertSame('matched', $t4['status']);
        $this->assertSame(4, $t4['tier']);
        $this->assertSame('TPL-DEFAULT', $t4['template']->code);

        // No fallback to unrelated service when CTO has no template
        $enqCto = Enquiry::factory()->for($client)->create([
            'industry_unit_id' => $chemicalUnit->id,
            'service_id' => $serviceCto->id,
        ]);
        $missing = $matcher->match($enqCto);
        $this->assertSame('missing_template', $missing['status']);
        $this->assertNull($missing['template']);

        // Adding a second default for CTE produces deterministic ambiguity instead of arbitrary pick
        $saver->execute([
            'code' => 'TPL-DEFAULT-2',
            'name' => 'Second Default CTE',
            'service_id' => $serviceCte->id,
            'application_type' => 'C to E',
            'status' => RecordStatus::Active,
            'is_default' => true,
            'document_list_title' => 'Docs Default 2',
            'fee_structure_title' => 'Fees Default 2',
        ], [], [], $admin);

        $ambiguous = $matcher->match($enqDefault);
        $this->assertSame('ambiguous', $ambiguous['status']);
        $this->assertNull($ambiguous['template']);
        $this->assertCount(2, $ambiguous['candidates']);
    }

    public function test_working_copy_isolation_revisions_and_database_deletion_protections(): void
    {
        Storage::fake(config('security.documents_disk'));

        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');
        $accounts = $this->makeUser('accounts');

        $cte = $this->cteService();
        $cto = Service::factory()->create(['code' => 'CTO-NEW', 'name' => 'Consent to Operate']);
        $cto->industries()->create(['industry_category' => 'metal']);

        $template = app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates($admin);
        $this->assertNotNull($template);

        $client = Client::factory()->create();
        $otherClient = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);
        $otherUnit = IndustryUnit::factory()->for($otherClient)->create(['industry_category' => 'metal']);

        // Create Enquiry A and Enquiry B via HTTP so working copies initialize on R1
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry A',
            'mobile' => '9800000001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Casting Unit A',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-11',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry B',
            'mobile' => '9800000002',
            'client_id' => $otherClient->id,
            'industry_unit_id' => $otherUnit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Casting Unit B',
        ])->assertRedirect();

        $enquiryA = Enquiry::query()->where('contact_name', 'Enquiry A')->firstOrFail();
        $enquiryB = Enquiry::query()->where('contact_name', 'Enquiry B')->firstOrFail();

        $docA = $enquiryA->clientInfoDocument;
        $docB = $enquiryB->clientInfoDocument;
        $this->assertSame(1, $docA->template_revision_number);
        $this->assertSame(1, $docB->template_revision_number);

        // Publish R2 on Master Template via UI
        $rev1 = $template->currentRevision;
        $this->actingAs($admin, 'admin')->put(route('admin.client-info-templates.update', $template), [
            'name' => $template->name,
            'service_id' => $cte->id,
            'application_type' => 'C to E',
            'project_activity' => 'CI Casting',
            'location_type' => 'MIDC Plot',
            'status' => RecordStatus::Active->value,
            'is_default' => '1',
            'header_subtitle' => 'UPDATED SUBTITLE IN R2',
            'document_list_title' => 'R2 DOC LIST',
            'document_list_note' => 'R2 Doc Note',
            'fee_structure_title' => 'R2 FEE STRUCTURE',
            'fee_structure_subtitle' => 'R2 Subtitle',
            'fee_structure_note' => 'R2 Fee Note',
            'change_notes' => 'Updated to R2',
            'document_items' => [
                ['title' => 'R2 Custom Item', 'note' => null],
            ],
            'fee_bands' => [],
            'sections' => [],
        ])->assertRedirect();

        $template->refresh();
        $this->assertSame(2, $template->currentRevision->revision_number);

        // Master template management pages (index, create, show, edit) render cleanly
        $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.index'))
            ->assertOk()
            ->assertSee($template->code);
        $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.create'))
            ->assertOk();
        $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.show', $template))
            ->assertOk()
            ->assertSee($template->name);
        $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.edit', $template))
            ->assertOk();
        $this->assertSame(2, $template->revisions()->count());
        // R1 immutable and unchanged
        $this->assertSame('*MPCB INDUSTRY DOCUMENT LIST*', $rev1->fresh()->document_list_title);
        // Existing working copies stay on R1!
        $this->assertSame(1, $docA->fresh()->template_revision_number);
        $this->assertSame('*MPCB INDUSTRY DOCUMENT LIST*', $docA->fresh()->payload_json['document_list']['title']);

        // Customize Enquiry A with custom note and capital investment 60.00 -> never affects Enquiry B or master template
        $payloadA = $docA->payload_json;
        $sectionsPayload = collect($payloadA['sections'])->map(fn ($s) => [
            'section_key' => $s['section_key'],
            'annexure_label' => $s['annexure_label'],
            'section_type' => $s['section_type'],
            'heading' => $s['heading'],
            'subheading' => $s['subheading'],
            'paragraphs_text' => implode("\n", $s['paragraphs'] ?? []),
            'bullets_text' => implode("\n", $s['bullets'] ?? []),
            'numbered_text' => implode("\n", $s['numbered_points'] ?? []),
            'is_optional' => $s['is_optional'] ? '1' : '0',
            'is_visible' => $s['is_visible'] ? '1' : '0',
            'is_custom' => ($s['is_custom'] ?? false) ? '1' : '0',
            'display_order' => $s['display_order'],
        ])->all();
        $sectionsPayload[] = [
            'section_key' => 'custom_enquiry_a_note',
            'annexure_label' => 'Annexure - D',
            'section_type' => 'custom',
            'heading' => 'CUSTOM ENQUIRY A INSTRUCTION',
            'paragraphs_text' => 'Custom furnace stack height check for Enquiry A only.',
            'bullets_text' => '',
            'numbered_text' => '',
            'is_optional' => '1',
            'is_visible' => '1',
            'is_custom' => '1',
            'display_order' => 99,
        ];

        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.client-info-pdf.update', $enquiryA), [
            'application_type' => 'C to E',
            'project_activity' => 'CI Casting',
            'location_type' => 'MIDC Plot',
            'capital_investment_lakhs' => '60.00',
            'header_subtitle' => $payloadA['header_subtitle'],
            'document_list_title' => $payloadA['document_list']['title'],
            'document_list_note' => $payloadA['document_list']['closing_note'],
            'document_items' => $payloadA['document_list']['items'],
            'fee_structure_title' => $payloadA['fee_structure']['title'],
            'fee_structure_subtitle' => $payloadA['fee_structure']['subtitle'],
            'fee_structure_note' => $payloadA['fee_structure']['closing_note'],
            'fee_bands' => $payloadA['fee_structure']['bands'],
            'sections' => $sectionsPayload,
        ])->assertRedirect();

        $this->assertTrue($docA->fresh()->has_manual_edits);
        $this->assertStringNotContainsString('CUSTOM ENQUIRY A INSTRUCTION', json_encode($docB->fresh()->payload_json));

        // Changing requested service on Enquiry A does NOT silently overwrite customized working copy
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiryA), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry A',
            'mobile' => '9800000001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cto->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Service updated',
        ])->assertRedirect();

        $docA->refresh();
        $this->assertTrue($docA->pending_template_review);
        $this->assertStringContainsString('CUSTOM ENQUIRY A INSTRUCTION', json_encode($docA->payload_json));

        // Explicit reapply back under CTE preserves custom notes while bringing in R2 template sections
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiryA), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry A',
            'mobile' => '9800000001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Service restored to CTE',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.client-info-pdf.apply', $enquiryA), [
            'template_id' => $template->id,
            'confirm_reapply' => '1',
            'preserve_custom_notes' => '1',
        ])->assertRedirect();

        $docA->refresh();
        $this->assertSame(2, $docA->template_revision_number);
        $this->assertSame('R2 DOC LIST', $docA->payload_json['document_list']['title']);
        $this->assertStringContainsString('CUSTOM ENQUIRY A INSTRUCTION', json_encode($docA->payload_json));

        // Generate PDF for Enquiry B (still untouched R1 CI Casting full 2-page source content!)
        $pdfResp = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enquiryB))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfResp->streamedContent());

        $versionB = $enquiryB->clientInfoPdfVersions()->firstOrFail();
        $this->assertSame(1, $versionB->version_number);
        $this->assertSame($enquiryB->displayIdentifier(), $versionB->file_code);
        Storage::disk(config('security.documents_disk'))->assertExists($versionB->path);

        // Verify source HTML for Enquiry B contains all reference PDF sections & File ID only
        $htmlB = view('enquiries.client_info_pdf', [
            'enquiry' => $enquiryB->fresh(['client', 'industryUnit', 'service']),
            'fileCode' => $enquiryB->displayIdentifier(),
            'document' => $docB->fresh(),
            'payload' => $docB->fresh()->payload_json,
            'investmentResolution' => ['status' => 'investment_missing', 'matched_band' => null, 'amount' => null],
            'company' => config('company', []),
            'generatedAt' => now(),
        ])->render();
        $this->assertStringContainsString('PARYAVARN MITRA', $htmlB);
        $this->assertStringContainsString('CA Certificate (Format Attached)', $htmlB);
        $this->assertStringContainsString('List Of Finished Products (Monthly Data Approx)', $htmlB);
        $this->assertStringContainsString('10 Up to - 60 Lac (Under)', $htmlB);
        $this->assertStringContainsString('C TO E APPLICATION PROCESS FEE', $htmlB);
        $this->assertStringContainsString('Govt. FEE &amp; Penal Charges RELATED NOTE', $htmlB);
        $this->assertStringContainsString('INSTALLATION OF POLLUTION CONTROL SYSTEMS', $htmlB);
        $this->assertStringContainsString('FILE REJECTION &amp; FEE RELATED', $htmlB);
        $this->assertStringContainsString($enquiryB->displayIdentifier(), $htmlB);
        $this->assertStringNotContainsString('ENQ-', $htmlB);

        // Preview & Download Authorization + Cross-Enquiry isolation
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.preview', $enquiryB))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Cross-enquiry version download attempt returns 404
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.versions.download', [$enquiryA, $versionB]))
            ->assertNotFound();

        // Authorized download of Enquiry B's version succeeds
        $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.versions.download', [$enquiryB, $versionB]))
            ->assertOk();

        // Accounts lacks enquiries.manage -> forbidden from editing or generating
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enquiryB))
            ->assertForbidden();

        // Database-level deletion protection:
        // 1. Enquiry B with generated PDF version cannot be deleted via DeleteEnquiry/policy OR direct DB delete
        $this->assertFalse($enquiryB->fresh()->isDeletable());
        $this->actingAs($admin, 'admin')
            ->delete(route('admin.enquiries.destroy', $enquiryB), ['confirm_delete' => '1'])
            ->assertForbidden();

        $dbRestrictBlockedEnquiry = false;
        try {
            DB::table('enquiries')->where('id', $enquiryB->id)->delete();
        } catch (QueryException) {
            $dbRestrictBlockedEnquiry = true;
        }
        $this->assertTrue($dbRestrictBlockedEnquiry);

        // 2. Direct DB delete of master template blocked by restrictive FK on revisions
        $dbRestrictBlockedTemplate = false;
        try {
            DB::table('client_info_templates')->where('id', $template->id)->delete();
        } catch (QueryException) {
            $dbRestrictBlockedTemplate = true;
        }
        $this->assertTrue($dbRestrictBlockedTemplate);

        // 3. Model guard prevents deleting immutable PDF versions & revisions
        $pdfVersionDeleteBlocked = false;
        try {
            $versionB->delete();
        } catch (RuntimeException) {
            $pdfVersionDeleteBlocked = true;
        }
        $this->assertTrue($pdfVersionDeleteBlocked);

        // 4. Long dynamic checklist + custom notes generate valid multi-page PDF without clipping errors
        $manyDocs = [];
        for ($i = 1; $i <= 30; $i++) {
            $manyDocs[] = ['title' => "Dynamic Document Item #{$i} — Compliance Report", 'note' => "Subnote details for item {$i}"];
        }
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.client-info-pdf.update', $enquiryB), [
            'application_type' => 'C to E',
            'project_activity' => 'CI Casting',
            'location_type' => 'MIDC Plot',
            'header_subtitle' => 'LONG MULTI-PAGE TEST',
            'document_list_title' => 'EXTENDED DOCUMENT CHECKLIST',
            'document_list_note' => 'Extended note check',
            'document_items' => $manyDocs,
            'fee_structure_title' => 'MPCB FEE STRUCTURE',
            'fee_structure_subtitle' => '5 Years',
            'fee_structure_note' => 'Consultancy fee applicable.',
            'fee_bands' => $docB->payload_json['fee_structure']['bands'],
            'sections' => $sectionsPayload,
        ])->assertRedirect();

        $longPdf = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enquiryB))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $longPdf->streamedContent());
        $this->assertSame(2, $enquiryB->clientInfoPdfVersions()->count());
        // Historical snapshot v1 remains intact alongside v2
        $v1 = $enquiryB->clientInfoPdfVersions()->where('version_number', 1)->firstOrFail();
        $this->assertCount(15, $v1->content_snapshot_json['payload']['document_list']['items']);
    }

    public function test_template_builder_redesign_steps_repeaters_draft_preview_and_immutable_publish(): void
    {
        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');
        $executive = $this->makeUser('office-executive');
        $accounts = $this->makeUser('accounts');

        $cte = $this->cteService();
        $template = app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates($admin);
        $this->assertNotNull($template);

        // Existing enquiry working copy anchored on R1
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Template Builder Working Copy',
            'mobile' => '9800000099',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Verify R1 working copy isolation',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->where('contact_name', 'Template Builder Working Copy')->firstOrFail();
        $workingCopy = EnquiryClientInfoDocument::query()->where('enquiry_id', $enquiry->id)->firstOrFail();
        $this->assertSame(1, $workingCopy->template_revision_number);

        // 1. Edit & Create pages load the 5-step guided Template Builder with prefilled R1 data
        $editResponse = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.edit', $template))
            ->assertOk();

        $editResponse->assertSee('Basic Details')
            ->assertSee('Document Checklist')
            ->assertSee('Annexures & Content')
            ->assertSee('PDF Preview')
            ->assertSee('Publish New Revision')
            ->assertSee('Preview PDF')
            ->assertSee($template->code)
            ->assertSee('CA Certificate (Format Attached)');

        // Verify no raw JavaScript leaks outside <script> tags and active portal named routes are used
        $editHtml = $editResponse->getContent();
        $visibleText = strip_tags((string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $editHtml));
        $this->assertStringContainsString('x-data="clientInfoTemplateBuilder()"', $editHtml);
        $this->assertStringContainsString(route('admin.client-info-templates.preview'), $editHtml);
        $this->assertStringNotContainsString('://localhost', $editHtml);
        foreach (['addBlock(', 'triggerPdfPreview(', 'Remove annexure', 'querySelector(', 'submitPublish(', 'nextUid('] as $leakedToken) {
            $this->assertStringNotContainsString($leakedToken, $visibleText);
        }

        // Staff portal edit respects active staff portal URLs
        $staffEditHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.client-info-templates.edit', $template))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString(route('staff.client-info-templates.preview'), $staffEditHtml);
        $this->assertStringNotContainsString('/admin/client-info-templates/', $staffEditHtml);

        $createHtml = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.create'))
            ->assertOk()
            ->assertSee('Basic Details')
            ->assertSee('Document Checklist')
            ->assertSee('Annexures & Content')
            ->getContent();
        $createVisibleText = strip_tags((string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $createHtml));
        $this->assertStringContainsString('x-data="clientInfoTemplateBuilder()"', $createHtml);
        $this->assertStringNotContainsString('://localhost', $createHtml);
        $this->assertStringNotContainsString('addBlock(', $createVisibleText);

        // Marathi locale renders translated builder step titles cleanly
        $this->actingAs($admin, 'admin')
            ->withSession(['locale' => 'mr'])
            ->get(route('admin.client-info-templates.edit', $template))
            ->assertOk()
            ->assertSee(__('ui.client_info_templates.steps.basic', [], 'mr'));

        // 2. Saved PDF preview enforces services.view (executive allowed, accounts forbidden)
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.client-info-templates.preview-saved', $template))
            ->assertForbidden();

        $savedPdf = $this->actingAs($executive, 'staff')
            ->get(route('staff.client-info-templates.preview-saved', $template))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $savedPdf->getContent());

        // 3. Draft PDF preview enforces services.manage and creates ZERO revisions
        $rev1 = $template->currentRevision->fresh(['sections', 'feeBands']);
        $r1DocSection = $rev1->sections->firstWhere('section_key', 'annexure_a_documents');
        $r1DocItems = $r1DocSection?->content_json['document_items'] ?? [];
        $r1FeeBands = $rev1->feeBands->map(fn ($b) => [
            'band_type' => $b->band_type,
            'label' => $b->label,
            'min_investment_lakhs' => $b->min_investment_lakhs,
            'min_inclusive' => $b->min_inclusive ? '1' : '0',
            'max_investment_lakhs' => $b->max_investment_lakhs,
            'max_inclusive' => $b->max_inclusive ? '1' : '0',
            'term_label' => $b->term_label,
            'amount' => $b->amount,
        ])->all();
        $r1Sections = $rev1->sections
            ->reject(fn ($s) => $s->section_key === 'annexure_a_documents')
            ->values()
            ->map(fn ($s) => [
                'section_key' => $s->section_key,
                'annexure_label' => $s->annexure_label,
                'section_type' => $s->section_type,
                'heading' => $s->heading,
                'subheading' => $s->subheading,
                'paragraphs' => $s->content_json['paragraphs'] ?? [],
                'bullets' => $s->content_json['bullets'] ?? [],
                'numbered_points' => $s->content_json['numbered_points'] ?? [],
                'is_optional' => $s->is_optional ? '1' : '0',
                'is_visible' => $s->is_visible ? '1' : '0',
                'display_order' => $s->display_order,
            ])->all();

        $this->actingAs($executive, 'staff')
            ->post(route('staff.client-info-templates.preview'), [
                'name' => 'Unauthorized Draft',
                'service_id' => $cte->id,
                'status' => RecordStatus::Active->value,
            ])->assertForbidden();

        $draftPdf = $this->actingAs($manager, 'staff')
            ->post(route('staff.client-info-templates.preview'), [
                'name' => $template->name,
                'service_id' => $cte->id,
                'application_type' => 'C to E',
                'project_activity' => 'CI Casting',
                'location_type' => 'MIDC Plot',
                'status' => RecordStatus::Active->value,
                'header_subtitle' => 'DRAFT SUBTITLE CHECK',
                'document_list_title' => $rev1->document_list_title,
                'document_list_note' => $rev1->document_list_note,
                'document_items' => $r1DocItems,
                'fee_structure_title' => $rev1->fee_structure_title,
                'fee_structure_subtitle' => $rev1->fee_structure_subtitle,
                'fee_structure_note' => $rev1->fee_structure_note,
                'fee_bands' => $r1FeeBands,
                'sections' => $r1Sections,
            ])->assertOk();
        $this->assertStringStartsWith('%PDF-', $draftPdf->getContent());
        $this->assertSame(1, $template->revisions()->count());

        // 4. Overlapping fee bands fail validation without creating a revision
        $overlappingBands = [
            [
                'band_type' => 'investment_slab',
                'label' => 'Slab A',
                'min_investment_lakhs' => '0.00',
                'min_inclusive' => '1',
                'max_investment_lakhs' => '100.00',
                'max_inclusive' => '1',
                'term_label' => '1 Term',
                'amount' => '5000.00',
            ],
            [
                'band_type' => 'investment_slab',
                'label' => 'Slab B Overlap',
                'min_investment_lakhs' => '50.00',
                'min_inclusive' => '1',
                'max_investment_lakhs' => '200.00',
                'max_inclusive' => '1',
                'term_label' => '1 Term',
                'amount' => '10000.00',
            ],
        ];

        $this->actingAs($admin, 'admin')
            ->put(route('admin.client-info-templates.update', $template), [
                'name' => $template->name,
                'service_id' => $cte->id,
                'application_type' => 'C to E',
                'project_activity' => 'CI Casting',
                'location_type' => 'MIDC Plot',
                'status' => RecordStatus::Active->value,
                'header_subtitle' => $rev1->header_subtitle,
                'document_list_title' => $rev1->document_list_title,
                'document_list_note' => $rev1->document_list_note,
                'document_items' => $r1DocItems,
                'fee_structure_title' => $rev1->fee_structure_title,
                'fee_structure_subtitle' => $rev1->fee_structure_subtitle,
                'fee_structure_note' => $rev1->fee_structure_note,
                'fee_bands' => $overlappingBands,
                'sections' => $r1Sections,
            ])->assertSessionHasErrors('fee_bands.1.min_investment_lakhs');
        $this->assertSame(1, $template->revisions()->count());

        // 5. Reorder docs, keep notes, add custom repeater section arrays & publish -> single R2 revision, R1 & working copy preserved
        $reorderedDocs = $r1DocItems;
        $first = array_shift($reorderedDocs);
        $reorderedDocs[] = $first;
        $reorderedDocs[] = ['title' => 'New Builder Checklist Doc', 'note' => 'Added via builder modal/row'];

        $updatedSections = $r1Sections;
        $updatedSections[] = [
            'section_key' => 'builder_repeater_section',
            'annexure_label' => 'Annexure - D',
            'section_type' => 'notes_list',
            'heading' => 'REPEATER NOTES SECTION',
            'subheading' => 'Structured repeater check',
            'paragraphs' => ['First structured paragraph.', 'Second structured paragraph.'],
            'bullets' => ['First repeater bullet', 'Second repeater bullet'],
            'numbered_points' => ['First numbered instruction', 'Second numbered instruction'],
            'is_optional' => '1',
            'is_visible' => '1',
            'display_order' => 99,
        ];

        $this->actingAs($admin, 'admin')
            ->put(route('admin.client-info-templates.update', $template), [
                'name' => $template->name,
                'service_id' => $cte->id,
                'application_type' => 'C to E',
                'project_activity' => 'CI Casting',
                'location_type' => 'MIDC Plot',
                'status' => RecordStatus::Active->value,
                'is_default' => '1',
                'header_subtitle' => 'PUBLISHED R2 VIA BUILDER',
                'change_notes' => 'Reordered checklist & added repeater section',
                'document_list_title' => $rev1->document_list_title,
                'document_list_note' => $rev1->document_list_note,
                'document_items' => $reorderedDocs,
                'fee_structure_title' => $rev1->fee_structure_title,
                'fee_structure_subtitle' => $rev1->fee_structure_subtitle,
                'fee_structure_note' => $rev1->fee_structure_note,
                'fee_bands' => $r1FeeBands,
                'sections' => $updatedSections,
            ])->assertRedirect(route('admin.client-info-templates.show', $template));

        $template->refresh();
        $this->assertSame(2, $template->revisions()->count());
        $rev2 = $template->currentRevision->fresh(['sections', 'feeBands']);
        $this->assertSame(2, $rev2->revision_number);
        $rev2Docs = $rev2->sections->firstWhere('section_key', 'annexure_a_documents')->content_json['document_items'];
        $this->assertCount(16, $rev2Docs);
        $this->assertSame('New Builder Checklist Doc', $rev2Docs[15]['title']);
        $this->assertSame('Added via builder modal/row', $rev2Docs[15]['note']);
        $this->assertSame('CA Certificate (Format Attached)', $rev2Docs[14]['title']);

        $customSection = $rev2->sections->firstWhere('section_key', 'builder_repeater_section');
        $this->assertNotNull($customSection);
        $this->assertSame(['First structured paragraph.', 'Second structured paragraph.'], $customSection->content_json['paragraphs']);
        $this->assertSame(['First repeater bullet', 'Second repeater bullet'], $customSection->content_json['bullets']);
        $this->assertSame(['First numbered instruction', 'Second numbered instruction'], $customSection->content_json['numbered_points']);

        // R1 and Enquiry working copy stay untouched on R1
        $r1DocsFresh = $rev1->fresh(['sections'])->sections->firstWhere('section_key', 'annexure_a_documents')->content_json['document_items'];
        $this->assertCount(15, $r1DocsFresh);
        $this->assertSame(1, $workingCopy->fresh()->template_revision_number);
        $this->assertCount(15, $workingCopy->fresh()->payload_json['document_list']['items']);
    }

    public function test_flexible_annexure_builder_all_block_types_multipage_pdf_and_backward_compatibility(): void
    {
        Storage::fake(config('security.documents_disk'));

        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');

        $cte = $this->cteService();
        $legacyTemplate = app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates($admin);
        $this->assertNotNull($legacyTemplate);

        // Anchor an existing enquiry & generated historical PDF version on legacy R1 BEFORE flexible template changes
        $client = Client::factory()->create(['legal_name' => 'Legacy Metallurgy Pvt Ltd']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-10',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Legacy Owner',
            'mobile' => '9811111111',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Legacy R1 baseline',
        ])->assertRedirect();

        $legacyEnquiry = Enquiry::query()->where('contact_name', 'Legacy Owner')->firstOrFail();
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $legacyEnquiry))
            ->assertOk();
        $legacyPdfVer = $legacyEnquiry->clientInfoPdfVersions()->firstOrFail();

        // Create a brand new template WITHOUT fee_bands — purely custom Annexures & all 7 content block types
        $customService = Service::factory()->create(['code' => 'HW-AUTH', 'name' => 'Hazardous Waste Authorization']);
        $customService->industries()->create(['industry_category' => 'chemical']);

        $longParagraph = str_repeat('Detailed environmental compliance requirement and statutory filing guidance. ', 35);
        $manyRows = [];
        for ($r = 1; $r <= 28; $r++) {
            $manyRows[] = ["Parameter #{$r}", "Limit Value {$r} mg/Nm3", "Monthly Sampling #{$r}"];
        }

        $storePayload = [
            'code' => 'FLEX-HW-01',
            'name' => 'Flexible Hazardous Waste Template',
            'service_id' => $customService->id,
            'application_type' => 'Fresh Auth',
            'status' => RecordStatus::Active->value,
            'is_default' => '1',
            'document_list_label' => 'Checklist - 1',
            'document_list_title' => 'HAZARDOUS WASTE CHECKLIST',
            'document_list_note' => 'Keep signed copies ready prior to site inspection.',
            'document_items' => [
                ['title' => 'Form 1 Application', 'note' => 'Signed by occupier'],
                ['title' => 'TSDF Membership Letter', 'note' => null],
            ],
            'sections' => [
                [
                    'section_key' => 'custom_commercial_terms',
                    'annexure_label' => 'Special Terms & Commercials',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'ALL BLOCK TYPES & CUSTOM FEE OPTIONS',
                    'subheading' => 'Supports plain text fees, tables, notes, lists, and subheadings',
                    'is_optional' => '0',
                    'is_visible' => '1',
                    'display_order' => 2,
                    'blocks' => [
                        ['type' => 'heading', 'level' => 'heading', 'text' => 'Section Overview Heading'],
                        ['type' => 'paragraph', 'text' => $longParagraph],
                        ['type' => 'notes', 'title' => 'Important Advisory Note', 'text' => 'Manifest Form-10 must be preserved for 3 years.'],
                        ['type' => 'bullet_list', 'items' => ['First flexible bullet point', 'Second flexible bullet point']],
                        ['type' => 'numbered_list', 'items' => ['Register on MPCB portal', 'Submit annual return Form-4']],
                        [
                            'type' => 'table',
                            'title' => 'Monitoring Schedule Matrix',
                            'columns' => ['Parameter', 'Standard Limit', 'Frequency'],
                            'rows' => $manyRows,
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'text',
                            'title' => 'Simple Text Consultancy Note',
                            'subtitle' => 'No rigid investment slabs required',
                            'text' => 'Lump-sum consultancy fee ₹12,500/- payable 50% on filing and 50% on grant.',
                            'note' => 'Excluding statutory portal charges.',
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'table',
                            'title' => 'Custom Commercial Fee Table',
                            'columns' => ['Stage', 'Deliverable', 'Charges (INR)'],
                            'rows' => [
                                ['Stage 1', 'Document Scrutiny & Online Filing', '₹7,500'],
                                ['Stage 2', 'MPCB Query Reply & Hearing', '₹5,000'],
                            ],
                            'note' => 'Custom column format table note.',
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'rows',
                            'title' => 'Itemized Fee Rows',
                            'fee_rows' => [
                                ['label' => 'TSDF Liaison Charges', 'amount' => '₹3,000', 'note' => 'One-time coordination'],
                            ],
                        ],
                    ],
                ],
                [
                    'section_key' => 'custom_technical_notes',
                    'annexure_label' => 'Schedule - II',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'STORAGE ROOM SPECIFICATIONS',
                    'subheading' => null,
                    'is_optional' => '1',
                    'is_visible' => '1',
                    'display_order' => 3,
                    'blocks' => [
                        ['type' => 'heading', 'level' => 'subheading', 'text' => 'Impervious Flooring & Labeling'],
                        ['type' => 'paragraph', 'text' => 'Provide covered shed with leachate collection sump.'],
                    ],
                ],
            ],
        ];

        $this->actingAs($admin, 'admin')
            ->post(route('admin.client-info-templates.store'), $storePayload)
            ->assertRedirect();

        $flexTemplate = ClientInfoTemplate::query()->where('code', 'FLEX-HW-01')->firstOrFail();
        $r1 = $flexTemplate->currentRevision->fresh(['feeBands', 'sections']);
        $this->assertSame(1, $r1->revision_number);
        $this->assertCount(0, $r1->feeBands);

        // Reopen builder (edit) and confirm every block & custom label survived without loss inside builder JSON config
        $editPage = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.edit', $flexTemplate))
            ->assertOk();
        $editHtml = $editPage->getContent();
        preg_match('/<script type="application\/json" id="client-info-template-builder-config">(.*?)<\/script>/s', $editHtml, $jsonMatch);
        $this->assertArrayHasKey(1, $jsonMatch);
        $decodedConfig = json_decode($jsonMatch[1], true);
        $this->assertSame('Special Terms & Commercials', $decodedConfig['sections'][0]['annexure_label']);
        $this->assertSame('ALL BLOCK TYPES & CUSTOM FEE OPTIONS', $decodedConfig['sections'][0]['heading']);
        $this->assertSame('Monitoring Schedule Matrix', $decodedConfig['sections'][0]['blocks'][5]['title']);
        $this->assertStringContainsString('Lump-sum consultancy fee', $decodedConfig['sections'][0]['blocks'][6]['text']);

        // Also check template show page renders flexible blocks cleanly
        $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.show', $flexTemplate))
            ->assertOk()
            ->assertSee('Simple Text Consultancy Note')
            ->assertSee('Custom Commercial Fee Table')
            ->assertSee('Itemized Fee Rows');

        // Generate Draft Preview PDF -> valid multi-page PDF without creating R2
        $draftResp = $this->actingAs($admin, 'admin')
            ->post(route('admin.client-info-templates.preview'), $storePayload)
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $draftResp->getContent());
        $this->assertSame(1, $flexTemplate->revisions()->count());

        // Reorder annexures & reorder blocks inside R2 publish -> preserves R1 immutability
        $reorderedSections = array_reverse($storePayload['sections']);
        $reorderedSections[0]['display_order'] = 2;
        $reorderedSections[1]['display_order'] = 3;
        $reorderedSections[1]['blocks'] = array_reverse($reorderedSections[1]['blocks']);

        $this->actingAs($admin, 'admin')->put(route('admin.client-info-templates.update', $flexTemplate), [
            ...$storePayload,
            'sections' => $reorderedSections,
            'change_notes' => 'Reordered annexures and blocks in R2',
        ])->assertRedirect();

        $flexTemplate->refresh();
        $this->assertSame(2, $flexTemplate->revisions()->count());
        $r2 = $flexTemplate->currentRevision->fresh('sections');
        $this->assertSame(2, $r2->revision_number);
        $nonDocR2 = $r2->sections->reject(fn ($s) => $s->section_key === 'annexure_a_documents')->values();
        $this->assertSame('Schedule - II', $nonDocR2[0]->annexure_label);
        $this->assertSame('Special Terms & Commercials', $nonDocR2[1]->annexure_label);
        $this->assertSame('fee_structure', $nonDocR2[1]->content_json['blocks'][0]['type']);
        // R1 immutable check
        $this->assertSame(1, $r1->fresh()->revision_number);
        $nonDocR1 = $r1->fresh('sections')->sections->reject(fn ($s) => $s->section_key === 'annexure_a_documents')->values();
        $this->assertSame('Special Terms & Commercials', $nonDocR1[0]->annexure_label);

        // Enquiry using flexible template renders & generates multi-page PDF cleanly
        $chemUnit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Flex Owner',
            'mobile' => '9822222222',
            'client_id' => $client->id,
            'industry_unit_id' => $chemUnit->id,
            'service_id' => $customService->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Hazardous waste filing',
        ])->assertRedirect();

        $flexEnquiry = Enquiry::query()->where('contact_name', 'Flex Owner')->firstOrFail();
        $flexPdf = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $flexEnquiry))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $flexPdf->streamedContent());

        // Verify legacy R1 template, legacy enquiry working copy, and historical PDF download remain completely intact!
        $this->assertCount(5, $legacyTemplate->fresh('currentRevision.feeBands')->currentRevision->feeBands);
        $this->assertSame(1, $legacyEnquiry->clientInfoDocument->fresh()->template_revision_number);
        $dl = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.versions.download', [$legacyEnquiry, $legacyPdfVer]))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $dl->streamedContent());

        // Legacy template opens cleanly in the updated flexible builder without losing fee structure or notes
        $legacyEditHtml = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.edit', $legacyTemplate))
            ->assertOk()
            ->getContent();
        preg_match('/<script type="application\/json" id="client-info-template-builder-config">(.*?)<\/script>/s', $legacyEditHtml, $legacyMatch);
        $this->assertArrayHasKey(1, $legacyMatch);
        $legacyConfig = json_decode($legacyMatch[1], true);
        $headings = collect($legacyConfig['sections'])->pluck('heading')->all();
        $this->assertContains('MPCB INDUSTRIES FEE STRUCTURE', $headings);
        $this->assertContains('Govt. FEE & Penal Charges RELATED NOTE –', $headings);
    }

    public function test_enquiry_flexible_editor_persists_all_blocks_metadata_draft_preview_and_reapply(): void
    {
        Storage::fake(config('security.documents_disk'));

        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');
        $accounts = $this->makeUser('accounts');

        $service = Service::factory()->create(['code' => 'FLEX-ENQ', 'name' => 'Flexible Consent']);
        $service->industries()->create(['industry_category' => 'metal']);

        $masterTemplate = app(SaveClientInfoTemplate::class)->execute([
            'code' => 'M-FLEX-ENQ',
            'name' => 'Flexible Master Template',
            'service_id' => $service->id,
            'status' => RecordStatus::Active,
            'is_default' => true,
            'document_list_label' => 'Checklist - Master',
            'document_list_title' => 'MASTER CHECKLIST',
            'document_list_note' => 'Original note.',
        ], [], [
            [
                'section_key' => 'annexure_a_documents',
                'annexure_label' => 'Checklist - Master',
                'section_type' => 'documents',
                'heading' => 'MASTER CHECKLIST',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 1,
                'content_json' => [
                    'document_items' => [
                        ['title' => 'First Master Doc', 'note' => 'Note 1'],
                        ['title' => 'Second Master Doc', 'note' => 'Note 2'],
                    ],
                ],
            ],
            [
                'section_key' => 'master_sec_1',
                'annexure_label' => 'Annexure - X',
                'section_type' => 'flexible_annexure',
                'heading' => 'MASTER FLEX SECTION',
                'subheading' => 'Initial master subtitle',
                'is_optional' => true,
                'is_visible' => true,
                'display_order' => 2,
                'content_json' => [
                    'blocks' => [
                        ['type' => 'paragraph', 'text' => 'Initial master paragraph'],
                    ],
                ],
            ],
        ], $admin);

        $client = Client::factory()->create(['legal_name' => 'Apex Foundries Pvt Ltd']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry One',
            'mobile' => '9811110001',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Enquiry 1',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry Two',
            'mobile' => '9811110002',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Enquiry 2',
        ])->assertRedirect();

        $enq1 = Enquiry::query()->where('contact_name', 'Enquiry One')->firstOrFail();
        $enq2 = Enquiry::query()->where('contact_name', 'Enquiry Two')->firstOrFail();

        // 1. Open Enquiry Details -> Client Information tab and verify shared UI renders with zero leaked JS
        $tabHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$enq1, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        $visibleText = strip_tags((string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $tabHtml));
        $this->assertStringContainsString('x-data="enquiryClientInfoEditor()"', $tabHtml);
        $this->assertStringContainsString(route('staff.enquiries.client-info-pdf.preview-draft', $enq1), $tabHtml);
        foreach (['addBlock(', 'submitDraftToTarget(', 'Remove annexure', 'nextUid('] as $token) {
            $this->assertStringNotContainsString($token, $visibleText);
        }

        // Baseline historical PDF v1 before flexible edits
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enq1))
            ->assertOk();
        $v1 = $enq1->clientInfoPdfVersions()->where('version_number', 1)->firstOrFail();

        // 2. Unsaved draft preview renders new draft content without mutating DB or creating PDF versions
        $longPara = str_repeat('Statutory environmental scrutiny note and compliance condition for multi-page check. ', 28);
        $manyTableRows = [];
        for ($r = 1; $r <= 24; $r++) {
            $manyTableRows[] = ["Stack #{$r}", "SPM Limit {$r}", "Quarterly {$r}"];
        }

        $draftPayload = [
            'application_type' => 'Expansion',
            'project_activity' => 'Steel Melting',
            'location_type' => 'MIDC',
            'header_subtitle' => 'DRAFT HEADER CHECK',
            'document_list_label' => 'Checklist - Custom',
            'document_list_title' => 'ENQUIRY CUSTOM CHECKLIST',
            'document_list_note' => 'Updated checklist closing note.',
            'document_items' => [
                ['title' => 'Second Master Doc', 'note' => 'Reordered first'],
                ['title' => 'First Master Doc', 'note' => 'Reordered second'],
            ],
            'sections' => [
                [
                    'section_key' => 'master_sec_1',
                    'annexure_label' => '', // intentional blank label!
                    'section_type' => 'flexible_annexure',
                    'heading' => 'UPDATED FLEXIBLE SECTION HEADING',
                    'subheading' => 'Preserved Custom Subtitle',
                    'is_optional' => '1',
                    'is_visible' => '1',
                    'is_custom' => '0',
                    'display_order' => 2,
                    'blocks' => [
                        ['type' => 'heading', 'level' => 'heading', 'text' => 'Enquiry Overview Heading'],
                        ['type' => 'heading', 'level' => 'subheading', 'text' => 'Enquiry Subheading Block'],
                        ['type' => 'paragraph', 'text' => 'Enquiry updated paragraph text. '.$longPara],
                        ['type' => 'notes', 'title' => 'Site Visit Advisory', 'text' => 'Keep baseline test reports ready.'],
                        ['type' => 'bullet_list', 'items' => ['Bullet A edited on enquiry', 'Bullet B edited on enquiry']],
                        ['type' => 'numbered_list', 'items' => ['Step 1 edited', 'Step 2 edited']],
                        [
                            'type' => 'table',
                            'title' => 'Emission Parameters Matrix',
                            'columns' => ['Source', 'Limit', 'Frequency'],
                            'rows' => $manyTableRows,
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'text',
                            'title' => 'Plain Text Fee Note',
                            'text' => 'Flat consultancy retainer INR 18,000/-.',
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'table',
                            'title' => 'Custom Fee Table',
                            'columns' => ['Stage', 'Fee'],
                            'rows' => [['Application Prep', '₹9,000'], ['Liaison', '₹9,000']],
                        ],
                        [
                            'type' => 'fee_structure',
                            'format' => 'rows',
                            'title' => 'Structured Fee Rows',
                            'fee_rows' => [['label' => 'Testing Lab Fee', 'amount' => '₹4,500', 'note' => 'NABL lab']],
                        ],
                    ],
                ],
                [
                    'section_key' => 'enq_custom_flex',
                    'annexure_label' => 'Custom Annex - E',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'ENQUIRY CUSTOM FLEXIBLE ANNEXURE',
                    'subheading' => 'Custom enquiry subtitle',
                    'is_optional' => '1',
                    'is_visible' => '1',
                    'is_custom' => '1',
                    'display_order' => 3,
                    'blocks' => [
                        ['type' => 'paragraph', 'text' => 'Enquiry-only custom compliance note preserved across reapply.'],
                        ['type' => 'fee_structure', 'format' => 'rows', 'title' => 'Additional Inspection Fee', 'fee_rows' => [['label' => 'Inspection', 'amount' => '₹2,500', 'note' => 'Optional']]],
                    ],
                ],
                [
                    'section_key' => 'hidden_annexure',
                    'annexure_label' => 'Hidden Annex',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'SECRET HIDDEN SECTION',
                    'is_optional' => '1',
                    'is_visible' => '0',
                    'is_custom' => '0',
                    'display_order' => 4,
                    'blocks' => [
                        ['type' => 'paragraph', 'text' => 'Should never print in PDF output.'],
                    ],
                ],
            ],
        ];

        // Unauthorized accounts role cannot preview-draft or update
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.preview-draft', $enq1), $draftPayload)
            ->assertForbidden();

        // Authorized staff draft preview streams valid PDF without persisting DB changes or new PDF version
        $draftResp = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.preview-draft', $enq1), $draftPayload)
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $draftResp->getContent());
        $this->assertSame(1, $enq1->clientInfoPdfVersions()->count());
        $this->assertFalse($enq1->clientInfoDocument->fresh()->has_manual_edits);

        // 3. Save working copy and verify every metadata field & block persists cleanly on DB & reload
        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enq1), $draftPayload)
            ->assertRedirect(route('staff.enquiries.show', [$enq1, 'tab' => 'client_info_pdf']));

        $savedDoc = $enq1->clientInfoDocument->fresh();
        $this->assertSame('Checklist - Custom', $savedDoc->payload_json['document_list']['annexure_label']);
        $this->assertSame('Second Master Doc', $savedDoc->payload_json['document_list']['items'][0]['title']);
        $sec0 = $savedDoc->payload_json['sections'][0];
        $this->assertNull($sec0['annexure_label']);
        $this->assertSame('Preserved Custom Subtitle', $sec0['subheading']);
        $this->assertTrue($sec0['is_optional']);
        $this->assertFalse($sec0['is_custom']);
        $this->assertCount(10, $sec0['blocks']);
        $this->assertSame('ENQUIRY CUSTOM FLEXIBLE ANNEXURE', $savedDoc->payload_json['sections'][1]['heading']);
        $this->assertTrue($savedDoc->payload_json['sections'][1]['is_custom']);

        // Reload enquiry tab JSON config and confirm zero loss
        $reloadedHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$enq1, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        preg_match('/<script type="application\/json" id="enquiry-client-info-config">(.*?)<\/script>/s', $reloadedHtml, $cfgMatch);
        $this->assertArrayHasKey(1, $cfgMatch);
        $reloadedCfg = json_decode($cfgMatch[1], true);
        $this->assertSame('Checklist - Custom', $reloadedCfg['docListLabel']);
        $this->assertSame('Second Master Doc', $reloadedCfg['documentItems'][0]['title']);
        $this->assertSame('', $reloadedCfg['sections'][0]['annexure_label']);
        $this->assertSame('Preserved Custom Subtitle', $reloadedCfg['sections'][0]['subheading']);

        // 4. Verify rendered PDF HTML contains every block type, blank label omits badge, hidden section excluded
        $pdfViewHtml = view('enquiries.client_info_pdf', [
            'enquiry' => $enq1->fresh(['client', 'industryUnit', 'service']),
            'fileCode' => $enq1->displayIdentifier(),
            'document' => $savedDoc,
            'payload' => $savedDoc->payload_json,
            'investmentResolution' => ['status' => 'no_slabs_configured', 'matched_band' => null, 'amount' => null],
            'company' => config('company', []),
            'generatedAt' => now(),
        ])->render();
        $this->assertStringContainsString('Checklist - Custom', $pdfViewHtml);
        $this->assertStringContainsString('Enquiry Overview Heading', $pdfViewHtml);
        $this->assertStringContainsString('Enquiry Subheading Block', $pdfViewHtml);
        $this->assertStringContainsString('Enquiry updated paragraph text.', $pdfViewHtml);
        $this->assertStringContainsString('Site Visit Advisory', $pdfViewHtml);
        $this->assertStringContainsString('Bullet A edited on enquiry', $pdfViewHtml);
        $this->assertStringContainsString('Step 1 edited', $pdfViewHtml);
        $this->assertStringContainsString('Emission Parameters Matrix', $pdfViewHtml);
        $this->assertStringContainsString('Plain Text Fee Note', $pdfViewHtml);
        $this->assertStringContainsString('Custom Fee Table', $pdfViewHtml);
        $this->assertStringContainsString('Structured Fee Rows', $pdfViewHtml);
        $this->assertStringNotContainsString('SECRET HIDDEN SECTION', $pdfViewHtml);
        $this->assertStringNotContainsString('Should never print in PDF output.', $pdfViewHtml);

        // Generate final PDF v2 and confirm multi-page output & immutable v1 preserved
        $genV2 = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enq1))
            ->assertOk();
        $v2Bytes = $genV2->streamedContent();
        $this->assertStringStartsWith('%PDF-', $v2Bytes);
        preg_match_all('/\/Type\s*\/Page[^s]/', $v2Bytes, $pageMatches);
        $this->assertGreaterThan(1, count($pageMatches[0]));
        $this->assertSame(2, $enq1->clientInfoPdfVersions()->count());

        // Master template & Enquiry 2 stay untouched
        $this->assertSame(1, $masterTemplate->revisions()->count());
        $this->assertSame('MASTER CHECKLIST', $enq2->clientInfoDocument->fresh()->payload_json['document_list']['title']);

        // Historical v1 remains untouched and downloadable
        $this->assertSame('MASTER CHECKLIST', $v1->fresh()->content_snapshot_json['payload']['document_list']['title']);
        $dlV1 = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.versions.download', [$enq1, $v1]))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $dlV1->streamedContent());

        // 5. Publish R2 on Master Template, reapply onto Enquiry 1 with preserve_custom_notes=1 -> custom flexible annexure preserved!
        $this->actingAs($admin, 'admin')->put(route('admin.client-info-templates.update', $masterTemplate), [
            'name' => $masterTemplate->name,
            'service_id' => $service->id,
            'status' => RecordStatus::Active->value,
            'is_default' => '1',
            'document_list_label' => 'Checklist - R2',
            'document_list_title' => 'R2 MASTER CHECKLIST',
            'document_items' => [['title' => 'R2 New Doc', 'note' => null]],
            'sections' => [
                [
                    'section_key' => 'master_sec_1',
                    'annexure_label' => 'Annexure - R2',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'MASTER SECTION R2',
                    'is_optional' => '0',
                    'is_visible' => '1',
                    'display_order' => 2,
                    'blocks' => [['type' => 'paragraph', 'text' => 'Updated master R2 content']],
                ],
            ],
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.client-info-pdf.apply', $enq1), [
            'template_id' => $masterTemplate->id,
            'confirm_reapply' => '1',
            'preserve_custom_notes' => '1',
        ])->assertRedirect();

        $afterReapply = $enq1->clientInfoDocument->fresh();
        $this->assertSame(2, $afterReapply->template_revision_number);
        $this->assertSame('R2 MASTER CHECKLIST', $afterReapply->payload_json['document_list']['title']);
        $reappliedHeadings = collect($afterReapply->payload_json['sections'])->pluck('heading')->all();
        $this->assertContains('MASTER SECTION R2', $reappliedHeadings);
        $this->assertContains('ENQUIRY CUSTOM FLEXIBLE ANNEXURE', $reappliedHeadings);
        $customPreserved = collect($afterReapply->payload_json['sections'])->firstWhere('heading', 'ENQUIRY CUSTOM FLEXIBLE ANNEXURE');
        $this->assertSame('Additional Inspection Fee', $customPreserved['blocks'][1]['title']);
    }

    public function test_enquiry_editor_legacy_r1_fee_bands_and_legacy_textareas_remain_compatible(): void
    {
        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');

        $cte = $this->cteService();
        $template = app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates($admin);
        $this->assertNotNull($template);

        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-12',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Legacy Compatibility Check',
            'mobile' => '9811110099',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $cte->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Legacy R1 working copy check',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->where('contact_name', 'Legacy Compatibility Check')->firstOrFail();
        $doc = $enquiry->clientInfoDocument;

        // Submit legacy textarea-only + fee_bands payload (no `blocks` field)
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.client-info-pdf.update', $enquiry), [
            'application_type' => 'C to E',
            'project_activity' => 'CI Casting',
            'location_type' => 'MIDC Plot',
            'capital_investment_lakhs' => '60.00',
            'document_list_title' => $doc->payload_json['document_list']['title'],
            'document_items' => $doc->payload_json['document_list']['items'],
            'fee_structure_title' => $doc->payload_json['fee_structure']['title'],
            'fee_bands' => $doc->payload_json['fee_structure']['bands'],
            'sections' => [
                [
                    'section_key' => 'legacy_note',
                    'annexure_label' => 'Annexure - C',
                    'section_type' => 'notes_list',
                    'heading' => 'LEGACY NOTES SECTION',
                    'paragraphs_text' => "Line one para\nLine two para",
                    'bullets_text' => "Legacy bullet 1\nLegacy bullet 2",
                    'numbered_text' => 'Legacy step 1',
                    'is_visible' => '1',
                    'display_order' => 2,
                ],
            ],
        ])->assertRedirect();

        $freshDoc = $doc->fresh();
        $this->assertSame('60.00', (string) $freshDoc->capital_investment_lakhs);
        $this->assertSame(['Line one para', 'Line two para'], $freshDoc->payload_json['sections'][0]['paragraphs']);
        $this->assertSame(['Legacy bullet 1', 'Legacy bullet 2'], $freshDoc->payload_json['sections'][0]['bullets']);
        $this->assertSame(['Legacy step 1'], $freshDoc->payload_json['sections'][0]['numbered_points']);

        $resolved = app(InvestmentFeeBandValidator::class)->resolveForInvestment(
            $freshDoc->payload_json['fee_structure']['bands'],
            $freshDoc->capital_investment_lakhs,
        );
        $this->assertSame('matched', $resolved['status']);
        $this->assertSame('1500.00', $resolved['amount']);
    }

    public function test_dynamic_service_based_document_checklist_and_service_change_lifecycle(): void
    {
        Storage::fake(config('security.documents_disk'));

        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');
        $accounts = $this->makeUser('accounts');

        $category = DocumentCategory::query()->create([
            'name' => 'Statutory',
            'status' => RecordStatus::Active,
            'display_order' => 1,
        ]);

        $docAlpha = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-9001',
            'name' => 'Consent Application Form',
            'description' => 'Default master description for Form',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Active,
            'display_order' => 1,
        ]);
        $docBeta = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-9002',
            'name' => 'CA Capital Certificate',
            'description' => 'Must separate Land, Building & Machinery.',
            'reuse_scope' => DocumentReuseScope::Client,
            'status' => RecordStatus::Active,
            'display_order' => 2,
        ]);
        $docInactive = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-9003',
            'name' => 'Retired Legacy Form',
            'description' => 'Should be excluded when inactive.',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Inactive,
            'display_order' => 3,
        ]);
        $docGamma = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-9004',
            'name' => 'Hazardous Waste Manifest Copy',
            'description' => 'Form-10 signed copy.',
            'reuse_scope' => DocumentReuseScope::IndustryUnit,
            'status' => RecordStatus::Active,
            'display_order' => 4,
        ]);

        $serviceOne = Service::factory()->create(['code' => 'DYN-S1', 'name' => 'Dynamic Service One', 'status' => RecordStatus::Active]);
        $serviceOne->industries()->create(['industry_category' => 'metal']);

        $serviceTwo = Service::factory()->create(['code' => 'DYN-S2', 'name' => 'Dynamic Service Two', 'status' => RecordStatus::Active]);
        $serviceTwo->industries()->create(['industry_category' => 'metal']);

        $serviceEmpty = Service::factory()->create(['code' => 'DYN-EMPTY', 'name' => 'Service Without Docs', 'status' => RecordStatus::Active]);
        $serviceEmpty->industries()->create(['industry_category' => 'metal']);

        // Configure Service One with Beta at display_order=1 (with custom instructions), Alpha at display_order=2 (uses master description), and Inactive at display_order=3
        $linkBeta = new ServiceDocument(['is_required' => true, 'display_order' => 1, 'instructions' => 'Signed by Chartered Accountant only.']);
        $linkBeta->service_id = $serviceOne->id;
        $linkBeta->master_document_id = $docBeta->id;
        $linkBeta->save();

        $linkAlpha = new ServiceDocument(['is_required' => false, 'display_order' => 2, 'instructions' => null]);
        $linkAlpha->service_id = $serviceOne->id;
        $linkAlpha->master_document_id = $docAlpha->id;
        $linkAlpha->save();

        $linkInactive = new ServiceDocument(['is_required' => true, 'display_order' => 3, 'instructions' => 'Inactive doc']);
        $linkInactive->service_id = $serviceOne->id;
        $linkInactive->master_document_id = $docInactive->id;
        $linkInactive->save();

        // Configure Service Two with Gamma
        $linkGamma = new ServiceDocument(['is_required' => true, 'display_order' => 1, 'instructions' => 'Submit 3 years manifest.']);
        $linkGamma->service_id = $serviceTwo->id;
        $linkGamma->master_document_id = $docGamma->id;
        $linkGamma->save();

        // 1, 3, 4, 9. Master Builder create screen auto-loads active ServiceDocuments in display_order with notes; excludes inactive docs & omits manual Add Document button
        $createHtml = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.create'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('addDoc()', $createHtml);
        preg_match('/<script type="application\/json" id="client-info-template-builder-config">(.*?)<\/script>/s', $createHtml, $tplMatch);
        $this->assertArrayHasKey(1, $tplMatch);
        $tplConfig = json_decode($tplMatch[1], true);

        $s1Docs = $tplConfig['serviceDocumentsMap'][(string) $serviceOne->id] ?? [];
        $this->assertCount(2, $s1Docs);
        $this->assertSame('CA Capital Certificate', $s1Docs[0]['title']);
        $this->assertSame('Signed by Chartered Accountant only.', $s1Docs[0]['note']);
        $this->assertSame(1, $s1Docs[0]['display_order']);
        $this->assertSame('Consent Application Form', $s1Docs[1]['title']);
        $this->assertSame('Default master description for Form', $s1Docs[1]['note']);
        $this->assertSame(2, $s1Docs[1]['display_order']);
        $this->assertSame([], $tplConfig['serviceDocumentsMap'][(string) $serviceEmpty->id] ?? []);

        // Saving master template uses authoritative ServiceDocuments (even if spoofed document_items submitted)
        $this->actingAs($admin, 'admin')->post(route('admin.client-info-templates.store'), [
            'code' => 'DYN-TPL-1',
            'name' => 'Dynamic Service One Template',
            'service_id' => $serviceOne->id,
            'status' => RecordStatus::Active->value,
            'is_default' => '1',
            'document_list_label' => 'Docs - S1',
            'document_list_title' => 'SERVICE ONE CHECKLIST',
            'document_list_note' => 'Checklist closing note.',
            'document_items' => [['title' => 'Spoofed Manual Document', 'note' => null]],
            'sections' => [
                [
                    'section_key' => 'custom_s1_notes',
                    'annexure_label' => 'Annexure - Notes',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'SERVICE ONE NOTES',
                    'is_visible' => '1',
                    'display_order' => 2,
                    'blocks' => [['type' => 'paragraph', 'text' => 'Template master paragraph']],
                ],
            ],
        ])->assertRedirect();

        $tplOne = ClientInfoTemplate::query()->where('code', 'DYN-TPL-1')->firstOrFail();
        $savedTplDocs = $tplOne->currentRevision->sections->firstWhere('section_key', 'annexure_a_documents')->content_json['document_items'];
        $this->assertCount(2, $savedTplDocs);
        $this->assertSame('CA Capital Certificate', $savedTplDocs[0]['title']);

        // Create enquiry on Service One
        $client = Client::factory()->create(['legal_name' => 'Dynamic Steel Works']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Dynamic Owner',
            'mobile' => '9811223344',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $serviceOne->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Dynamic checklist test',
        ])->assertRedirect();

        $enquiry = Enquiry::query()->where('contact_name', 'Dynamic Owner')->firstOrFail();

        // 2, 12. Unauthorized users cannot access template builder or mutate/preview-draft enquiry checklist; Manager sees authoritative ServiceDocuments
        $executive = $this->makeUser('office-executive');
        $this->actingAs($executive, 'staff')
            ->get(route('staff.client-info-templates.create'))
            ->assertForbidden();
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.client-info-templates.index'))
            ->assertForbidden();
        $this->actingAs($accounts, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enquiry), ['document_list_title' => 'Hacked'])
            ->assertForbidden();
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.preview-draft', $enquiry), ['document_list_title' => 'Hacked'])
            ->assertForbidden();
        $accountsTabHtml = $this->actingAs($accounts, 'staff')
            ->get(route('staff.enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('Manage Service Documents', $accountsTabHtml);
        $this->assertStringNotContainsString('Save Working Copy', $accountsTabHtml);

        $enqHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        preg_match('/<script type="application\/json" id="enquiry-client-info-config">(.*?)<\/script>/s', $enqHtml, $enqMatch);
        $this->assertArrayHasKey(1, $enqMatch);
        $enqConfig = json_decode($enqMatch[1], true);
        $this->assertCount(2, $enqConfig['documentItems']);
        $this->assertSame('CA Capital Certificate', $enqConfig['documentItems'][0]['title']);
        $this->assertSame('Consent Application Form', $enqConfig['documentItems'][1]['title']);

        // Customize enquiry's own annexures & closing note (unrelated to master documents)
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.client-info-pdf.update', $enquiry), [
            'document_list_label' => 'Checklist - S1',
            'document_list_title' => 'ENQUIRY DYNAMIC CHECKLIST',
            'document_list_note' => 'Custom closing note kept across service change.',
            'sections' => [
                [
                    'section_key' => 'custom_enquiry_annex',
                    'annexure_label' => 'Special Note',
                    'section_type' => 'flexible_annexure',
                    'heading' => 'ENQUIRY CUSTOM ANNEXURE',
                    'is_visible' => '1',
                    'is_custom' => '1',
                    'display_order' => 2,
                    'blocks' => [['type' => 'paragraph', 'text' => 'Custom enquiry instruction that must survive service change.']],
                ],
            ],
        ])->assertRedirect();

        // Generate historical PDF v1 with Service One docs
        $v1PdfResp = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enquiry))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $v1PdfResp->streamedContent());
        $v1 = $enquiry->clientInfoPdfVersions()->where('version_number', 1)->firstOrFail();
        $this->assertSame('CA Capital Certificate', $v1->content_snapshot_json['payload']['document_list']['items'][0]['title']);
        $v1OriginalBytes = Storage::disk(config('security.documents_disk'))->get($v1->path);

        // 10. Later admin edits Service One Document name & instructions -> historical v1 snapshot & PDF file remain untouched!
        $docBeta->update(['name' => 'Renamed CA Capital Certificate V2']);
        $linkBeta->update(['instructions' => 'Updated instructions V2']);

        $v1Fresh = $v1->fresh();
        $this->assertSame('CA Capital Certificate', $v1Fresh->content_snapshot_json['payload']['document_list']['items'][0]['title']);
        $this->assertSame('Signed by Chartered Accountant only.', $v1Fresh->content_snapshot_json['payload']['document_list']['items'][0]['note']);
        $dlV1 = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.client-info-pdf.versions.download', [$enquiry, $v1]))
            ->assertOk();
        $this->assertSame($v1OriginalBytes, $dlV1->streamedContent());

        // 5, 6, 7. Change Requested Service to Service Two -> checklist refreshes to Service Two docs, old S1 docs removed, custom annexures preserved!
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Dynamic Owner',
            'mobile' => '9811223344',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $serviceTwo->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched to Service Two',
        ])->assertRedirect();

        $afterSwitch = $enquiry->fresh()->clientInfoDocument;
        $this->assertTrue($afterSwitch->pending_template_review);
        $this->assertSame($serviceTwo->id, (int) $afterSwitch->service_id_snapshot);
        $this->assertCount(1, $afterSwitch->payload_json['document_list']['items']);
        $this->assertSame('Hazardous Waste Manifest Copy', $afterSwitch->payload_json['document_list']['items'][0]['title']);
        $this->assertSame('Submit 3 years manifest.', $afterSwitch->payload_json['document_list']['items'][0]['note']);
        // Unrelated closing note & custom annexure preserved intact!
        $this->assertSame('Custom closing note kept across service change.', $afterSwitch->payload_json['document_list']['closing_note']);
        $this->assertSame('ENQUIRY CUSTOM ANNEXURE', $afterSwitch->payload_json['sections'][0]['heading']);
        $this->assertSame('Custom enquiry instruction that must survive service change.', $afterSwitch->payload_json['sections'][0]['blocks'][0]['text']);

        // 8. Switch Requested Service to Empty Service -> previous S2 document is cleared cleanly & UI shows empty state
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enquiry), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Dynamic Owner',
            'mobile' => '9811223344',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $serviceEmpty->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched to Empty Service',
        ])->assertRedirect();

        $afterEmpty = $enquiry->fresh()->clientInfoDocument;
        $this->assertSame([], $afterEmpty->payload_json['document_list']['items']);
        $this->assertSame('ENQUIRY CUSTOM ANNEXURE', $afterEmpty->payload_json['sections'][0]['heading']);

        $emptyTabHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('No documents in this enquiry checklist yet.', $emptyTabHtml);

        // Generate PDF v2 under empty service -> v1 unchanged, v2 renders cleanly without old docs
        $v2PdfResp = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enquiry))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $v2PdfResp->streamedContent());
        $v2 = $enquiry->clientInfoPdfVersions()->where('version_number', 2)->firstOrFail();
        $this->assertSame([], $v2->content_snapshot_json['payload']['document_list']['items']);
        $this->assertSame('CA Capital Certificate', $v1->fresh()->content_snapshot_json['payload']['document_list']['items'][0]['title']);

        // 11. Legacy compatibility: legacy R1 template (0 ServiceDocuments on CTE) preserves all 15 manual items untouched
        $cte = $this->cteService();
        $legacyTemplate = app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates($admin);
        $this->assertNotNull($legacyTemplate);
        $this->assertCount(15, $legacyTemplate->currentRevision->sections->firstWhere('section_key', 'annexure_a_documents')->content_json['document_items']);
        $resolvedLegacy = app(ServiceDocumentChecklistResolver::class)->resolveChecklistItems(
            $cte->id,
            $legacyTemplate->currentRevision->sections->firstWhere('section_key', 'annexure_a_documents')->content_json['document_items'],
        );
        $this->assertCount(15, $resolvedLegacy);
    }

    public function test_enquiry_level_checklist_customization_security_reconciliation_and_immutability(): void
    {
        Storage::fake(config('security.documents_disk'));

        $admin = $this->makeUser('super-admin');
        $manager = $this->makeUser('office-manager');
        $accounts = $this->makeUser('accounts');

        $category = DocumentCategory::query()->create([
            'name' => 'Pollution Control',
            'status' => RecordStatus::Active,
            'display_order' => 1,
        ]);

        $docShared = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-7101',
            'name' => 'Shared Industry Layout Plan',
            'description' => 'Master layout plan with setback distances.',
            'reuse_scope' => DocumentReuseScope::IndustryUnit,
            'status' => RecordStatus::Active,
            'display_order' => 1,
        ]);
        $docOnlyS1 = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-7102',
            'name' => 'S1 Process Flow Sheet',
            'description' => 'Default S1 process flow instructions.',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Active,
            'display_order' => 2,
        ]);
        $docOnlyS1Drop = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-7103',
            'name' => 'S1 Water Balance Chart',
            'description' => 'Default water balance instructions.',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Active,
            'display_order' => 3,
        ]);
        $docOnlyS2 = MasterDocument::query()->create([
            'document_category_id' => $category->id,
            'code' => 'DOC-7104',
            'name' => 'S2 Stack Monitoring Report',
            'description' => 'S2 accredited laboratory report.',
            'reuse_scope' => DocumentReuseScope::WorkOrder,
            'status' => RecordStatus::Active,
            'display_order' => 4,
        ]);

        $service1 = Service::factory()->create(['code' => 'EC-S1', 'name' => 'Consent Service One', 'status' => RecordStatus::Active]);
        $service1->industries()->create(['industry_category' => 'metal']);

        $service2 = Service::factory()->create(['code' => 'EC-S2', 'name' => 'Consent Service Two', 'status' => RecordStatus::Active]);
        $service2->industries()->create(['industry_category' => 'metal']);

        $s1SharedLink = new ServiceDocument(['is_required' => true, 'display_order' => 1, 'instructions' => 'Signed layout by Architect']);
        $s1SharedLink->service_id = $service1->id;
        $s1SharedLink->master_document_id = $docShared->id;
        $s1SharedLink->save();

        $s1ProcessLink = new ServiceDocument(['is_required' => true, 'display_order' => 2, 'instructions' => 'Detailed chemical balance']);
        $s1ProcessLink->service_id = $service1->id;
        $s1ProcessLink->master_document_id = $docOnlyS1->id;
        $s1ProcessLink->save();

        $s1DropLink = new ServiceDocument(['is_required' => false, 'display_order' => 3, 'instructions' => 'Water reuse summary']);
        $s1DropLink->service_id = $service1->id;
        $s1DropLink->master_document_id = $docOnlyS1Drop->id;
        $s1DropLink->save();

        // Service 2 shares $docShared (with different S2 instructions) plus $docOnlyS2
        $s2SharedLink = new ServiceDocument(['is_required' => true, 'display_order' => 1, 'instructions' => 'Updated S2 architect sign-off']);
        $s2SharedLink->service_id = $service2->id;
        $s2SharedLink->master_document_id = $docShared->id;
        $s2SharedLink->save();

        $s2NewLink = new ServiceDocument(['is_required' => true, 'display_order' => 2, 'instructions' => 'Submit NABL lab sheet.']);
        $s2NewLink->service_id = $service2->id;
        $s2NewLink->master_document_id = $docOnlyS2->id;
        $s2NewLink->save();

        $client = Client::factory()->create(['legal_name' => 'Precision Castings Pvt Ltd']);
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'metal']);

        // Create two independent enquiries on Service 1 (Enquiry A & Enquiry B)
        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry Alpha Owner',
            'mobile' => '9822001122',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service1->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Alpha S1 enquiry',
        ])->assertRedirect();

        $this->actingAs($manager, 'staff')->post(route('staff.enquiries.store'), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry Beta Owner',
            'mobile' => '9822003344',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service1->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Beta S1 enquiry',
        ])->assertRedirect();

        $enqA = Enquiry::query()->where('contact_name', 'Enquiry Alpha Owner')->firstOrFail();
        $enqB = Enquiry::query()->where('contact_name', 'Enquiry Beta Owner')->firstOrFail();

        // 1. Service defaults populate new enquiry checklist with source traceability & original snapshots
        $initItemsA = $enqA->clientInfoDocument->payload_json['document_list']['items'];
        $this->assertCount(3, $initItemsA);
        $this->assertSame('service_document', $initItemsA[0]['source_type']);
        $this->assertSame($s1SharedLink->id, $initItemsA[0]['service_document_id']);
        $this->assertSame('Shared Industry Layout Plan', $initItemsA[0]['title']);
        $this->assertSame('Shared Industry Layout Plan', $initItemsA[0]['original_title']);
        $this->assertSame('Signed layout by Architect', $initItemsA[0]['original_note']);
        $this->assertFalse($initItemsA[0]['is_customized']);

        // Generate historical PDF v1 for Enquiry A using defaults
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enqA))
            ->assertOk();
        $v1 = $enqA->clientInfoPdfVersions()->where('version_number', 1)->firstOrFail();
        $v1Bytes = Storage::disk(config('security.documents_disk'))->get($v1->path);
        $this->assertCount(3, $v1->content_snapshot_json['payload']['document_list']['items']);

        // 2, 3, 4, 5, 6, 8. Customize default title & instructions on shared doc + process doc,
        // add a custom doc, remove $docOnlyS1Drop ($s1DropLink), and reorder custom doc first!
        $customChecklistSubmission = [
            [
                'item_uid' => 'custom-survey-1',
                'source_type' => 'custom',
                'title' => 'Customer Specific MIDC Possession Letter',
                'note' => 'Must show plot area in sq.mtrs.',
                'is_required' => '1',
            ],
            [
                'item_uid' => 'svc-'.$s1SharedLink->id,
                'source_type' => 'service_document',
                'service_document_id' => $s1SharedLink->id,
                'title' => 'Foundry Shed CAD Layout Plan (Edited)',
                'note' => 'Edited instruction: Show cupola scrubber location.',
                'is_required' => '1',
            ],
            [
                'item_uid' => 'svc-'.$s1ProcessLink->id,
                'source_type' => 'service_document',
                'service_document_id' => $s1ProcessLink->id,
                'title' => 'Customized Casting Process Sheet',
                'note' => 'Include monthly scrap charge calculation.',
                'is_required' => '1',
            ],
        ];

        // 13. Security checks: accounts forbidden (403); foreign service_document_id ($s2NewLink), bogus ID, and source ID on custom rejected (422)
        $this->actingAs($accounts, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_items_submitted' => '1',
                'document_items' => $customChecklistSubmission,
            ])
            ->assertForbidden();

        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_items_submitted' => '1',
                'document_items' => [
                    [
                        'source_type' => 'service_document',
                        'service_document_id' => $s2NewLink->id,
                        'title' => 'Unauthorized Foreign Service Doc',
                    ],
                ],
            ])
            ->assertSessionHasErrors('document_items.0.service_document_id');

        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_items_submitted' => '1',
                'document_items' => [
                    [
                        'source_type' => 'service_document',
                        'service_document_id' => 999999,
                        'title' => 'Nonexistent Doc Link',
                    ],
                ],
            ])
            ->assertSessionHasErrors('document_items.0.service_document_id');

        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_items_submitted' => '1',
                'document_items' => [
                    [
                        'source_type' => 'custom',
                        'service_document_id' => $s1SharedLink->id,
                        'title' => 'Spoofed Custom With Source ID',
                    ],
                ],
            ])
            ->assertSessionHasErrors('document_items.0.service_document_id');

        // Save valid customized checklist on Enquiry A
        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_list_label' => 'Annexure - A (Edited)',
                'document_list_title' => 'CUSTOMIZED ENQUIRY CHECKLIST',
                'document_list_note' => 'Enquiry-specific closing note.',
                'document_items_submitted' => '1',
                'document_items' => $customChecklistSubmission,
                'sections' => [
                    [
                        'section_key' => 'custom_annex_1',
                        'annexure_label' => 'Note - X',
                        'section_type' => 'flexible_annexure',
                        'heading' => 'PRESERVED FLEXIBLE ANNEXURE',
                        'is_visible' => '1',
                        'is_custom' => '1',
                        'display_order' => 2,
                        'blocks' => [['type' => 'paragraph', 'text' => 'Independent annexure content kept safely.']],
                    ],
                ],
            ])
            ->assertRedirect();

        $savedDocA = $enqA->clientInfoDocument->fresh();
        $savedItemsA = $savedDocA->payload_json['document_list']['items'];
        $this->assertCount(3, $savedItemsA);
        // Custom document is first & has null source IDs
        $this->assertSame('custom', $savedItemsA[0]['source_type']);
        $this->assertNull($savedItemsA[0]['service_document_id']);
        $this->assertNull($savedItemsA[0]['master_document_id']);
        $this->assertSame('Customer Specific MIDC Possession Letter', $savedItemsA[0]['title']);
        $this->assertSame(1, $savedItemsA[0]['display_order']);
        // Edited service default keeps traceability & original snapshot
        $this->assertSame('service_document', $savedItemsA[1]['source_type']);
        $this->assertSame($s1SharedLink->id, $savedItemsA[1]['service_document_id']);
        $this->assertSame('Foundry Shed CAD Layout Plan (Edited)', $savedItemsA[1]['title']);
        $this->assertSame('Shared Industry Layout Plan', $savedItemsA[1]['original_title']);
        $this->assertSame('Signed layout by Architect', $savedItemsA[1]['original_note']);
        $this->assertTrue($savedItemsA[1]['is_customized']);
        $this->assertSame(2, $savedItemsA[1]['display_order']);

        // 9. Master ServiceDocument & MasterDocument records untouched
        $this->assertSame('Shared Industry Layout Plan', $docShared->fresh()->name);
        $this->assertSame('Signed layout by Architect', $s1SharedLink->fresh()->instructions);

        // 10. Enquiry B (same Service 1) untouched
        $itemsB = $enqB->clientInfoDocument->fresh()->payload_json['document_list']['items'];
        $this->assertCount(3, $itemsB);
        $this->assertSame('Shared Industry Layout Plan', $itemsB[0]['title']);
        $this->assertFalse($itemsB[0]['is_customized']);
        $this->assertStringNotContainsString('MIDC Possession Letter', json_encode($itemsB));

        // 7. Staff can restore original service defaults back on $s1SharedLink
        $restoredSubmission = $savedItemsA;
        $restoredSubmission[1]['title'] = $restoredSubmission[1]['original_title'];
        $restoredSubmission[1]['note'] = $restoredSubmission[1]['original_note'];
        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_items_submitted' => '1',
                'document_items' => $restoredSubmission,
                'sections' => $savedDocA->payload_json['sections'],
            ])
            ->assertRedirect();
        $this->assertFalse($enqA->clientInfoDocument->fresh()->payload_json['document_list']['items'][1]['is_customized']);

        // Re-apply edit on $s1SharedLink so both shared doc AND S1-only doc are customized before service change test
        $this->actingAs($manager, 'staff')
            ->put(route('staff.enquiries.client-info-pdf.update', $enqA), [
                'document_list_note' => 'Enquiry-specific closing note.',
                'document_items_submitted' => '1',
                'document_items' => $customChecklistSubmission,
                'sections' => $savedDocA->payload_json['sections'],
            ])
            ->assertRedirect();

        // 14. Generate PDF v2 and confirm customized titles, instructions, custom doc, order & exclusion of removed default
        $v2Resp = $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.generate', $enqA))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $v2Resp->streamedContent());
        $v2 = $enqA->clientInfoPdfVersions()->where('version_number', 2)->firstOrFail();

        $pdfHtmlV2 = view('enquiries.client_info_pdf', [
            'enquiry' => $enqA->fresh(['client', 'industryUnit', 'service']),
            'fileCode' => $enqA->displayIdentifier(),
            'document' => $enqA->clientInfoDocument->fresh(),
            'payload' => $v2->content_snapshot_json['payload'],
            'investmentResolution' => ['status' => 'no_slabs_configured', 'matched_band' => null, 'amount' => null],
            'company' => config('company', []),
            'generatedAt' => now(),
        ])->render();
        $this->assertStringContainsString('Customer Specific MIDC Possession Letter', $pdfHtmlV2);
        $this->assertStringContainsString('Foundry Shed CAD Layout Plan (Edited)', $pdfHtmlV2);
        $this->assertStringContainsString('Edited instruction: Show cupola scrubber location.', $pdfHtmlV2);
        $this->assertStringContainsString('Customized Casting Process Sheet', $pdfHtmlV2);
        $this->assertStringNotContainsString('S1 Water Balance Chart', $pdfHtmlV2);
        $this->assertTrue(
            strpos($pdfHtmlV2, 'Customer Specific MIDC Possession Letter') < strpos($pdfHtmlV2, 'Foundry Shed CAD Layout Plan (Edited)')
        );

        // 11, 12. Change Enquiry A's Requested Service from Service 1 -> Service 2:
        // Because $s1ProcessLink ("Customized Casting Process Sheet") was customized & does NOT exist on Service 2,
        // service switch MUST NOT silently overwrite or delete it; instead it enters pending reconciliation requiring confirmation!
        $this->actingAs($manager, 'staff')->put(route('staff.enquiries.update', $enqA), [
            'enquiry_date' => '2026-12-13',
            'source' => EnquirySource::Phone->value,
            'contact_name' => 'Enquiry Alpha Owner',
            'mobile' => '9822001122',
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service2->id,
            'agent_involved' => '0',
            'official_person_involved' => '0',
            'follow_up_client' => '1',
            'requirement' => 'Switched to Service Two',
        ])->assertRedirect();

        $pendingDoc = $enqA->clientInfoDocument->fresh();
        $this->assertTrue($pendingDoc->pending_template_review);
        $this->assertTrue($pendingDoc->payload_json['service_checklist_sync']['pending'] ?? false);
        // Customized & custom items were NOT silently lost
        $this->assertCount(3, $pendingDoc->payload_json['document_list']['items']);
        $this->assertSame('Customized Casting Process Sheet', $pendingDoc->payload_json['document_list']['items'][2]['title']);

        // UI shows reconciliation details
        $reconcileBannerHtml = $this->actingAs($manager, 'staff')
            ->get(route('staff.enquiries.show', [$enqA, 'tab' => 'client_info_pdf']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Service Changed — Document Checklist Reconciliation Required', $reconcileBannerHtml);
        $this->assertStringContainsString('Customized Casting Process Sheet', $reconcileBannerHtml);
        $this->assertStringContainsString('S2 Stack Monitoring Report', $reconcileBannerHtml);

        // Reconciling without confirm_reconcile is rejected (422)
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.reconcile', $enqA), [
                'at_risk_strategy' => 'keep_as_custom',
            ])
            ->assertSessionHasErrors('confirm_reconcile');

        // Confirm reconciliation keeping at-risk customized entry explicitly as Enquiry Custom
        $this->actingAs($manager, 'staff')
            ->post(route('staff.enquiries.client-info-pdf.reconcile', $enqA), [
                'confirm_reconcile' => '1',
                'at_risk_strategy' => 'keep_as_custom',
            ])
            ->assertRedirect();

        $reconciledDoc = $enqA->clientInfoDocument->fresh();
        $this->assertSame($service2->id, (int) $reconciledDoc->service_id_snapshot);
        $this->assertFalse(isset($reconciledDoc->payload_json['service_checklist_sync']));
        $reconciledItems = $reconciledDoc->payload_json['document_list']['items'];
        $this->assertCount(4, $reconciledItems);
        // 0: Original custom doc preserved
        $this->assertSame('custom', $reconciledItems[0]['source_type']);
        $this->assertSame('Customer Specific MIDC Possession Letter', $reconciledItems[0]['title']);
        $this->assertNull($reconciledItems[0]['service_document_id']);
        // 1: Shared doc rebound to Service 2 link WITHOUT overwriting customized title & instructions
        $this->assertSame('service_document', $reconciledItems[1]['source_type']);
        $this->assertSame($s2SharedLink->id, $reconciledItems[1]['service_document_id']);
        $this->assertSame('Foundry Shed CAD Layout Plan (Edited)', $reconciledItems[1]['title']);
        $this->assertSame('Edited instruction: Show cupola scrubber location.', $reconciledItems[1]['note']);
        $this->assertSame('Updated S2 architect sign-off', $reconciledItems[1]['original_note']);
        // 2: Customized old-S1 item converted to Enquiry Custom (never retained as false S2 ServiceDocument!)
        $this->assertSame('custom', $reconciledItems[2]['source_type']);
        $this->assertNull($reconciledItems[2]['service_document_id']);
        $this->assertSame('Customized Casting Process Sheet', $reconciledItems[2]['title']);
        // 3: New Service 2 doc appended automatically
        $this->assertSame('service_document', $reconciledItems[3]['source_type']);
        $this->assertSame($s2NewLink->id, $reconciledItems[3]['service_document_id']);
        $this->assertSame('S2 Stack Monitoring Report', $reconciledItems[3]['title']);
        // Unrelated custom annexure & closing note stayed intact
        $this->assertSame('Enquiry-specific closing note.', $reconciledDoc->payload_json['document_list']['closing_note']);
        $this->assertSame('PRESERVED FLEXIBLE ANNEXURE', $reconciledDoc->payload_json['sections'][0]['heading']);

        // 15. Verify historical PDF v1 & bytes remain 100% immutable after all customizations & service changes
        $this->assertSame(1, $enqA->clientInfoPdfVersions()->where('version_number', 1)->count());
        $v1Fresh = $v1->fresh();
        $this->assertCount(3, $v1Fresh->content_snapshot_json['payload']['document_list']['items']);
        $this->assertSame('Shared Industry Layout Plan', $v1Fresh->content_snapshot_json['payload']['document_list']['items'][0]['title']);
        $this->assertSame($v1Bytes, Storage::disk(config('security.documents_disk'))->get($v1Fresh->path));

        // 16. Verify Master Template Builder does NOT expose manual document-editing controls (remains service default preview + labels/heading/closing note)
        $masterCreateHtml = $this->actingAs($admin, 'admin')
            ->get(route('admin.client-info-templates.create'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('+ Add Custom Document', $masterCreateHtml);
        $this->assertStringNotContainsString('document_items_submitted', $masterCreateHtml);
        $this->assertStringContainsString('Read-Only from Service', $masterCreateHtml);
    }

    private function cteService(): Service
    {
        $service = Service::query()->where('code', 'CTE')->first();
        if ($service === null) {
            $service = Service::factory()->create([
                'code' => 'CTE',
                'name' => 'Consent to Establish',
                'category' => 'Consent',
                'status' => RecordStatus::Active,
            ]);
            foreach (['metal', 'chemical'] as $cat) {
                $service->industries()->create(['industry_category' => $cat]);
            }
        }

        return $service;
    }
}
