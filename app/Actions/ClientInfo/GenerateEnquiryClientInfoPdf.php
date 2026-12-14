<?php

namespace App\Actions\ClientInfo;

use App\Models\Enquiry;
use App\Models\EnquiryClientInfoDocument;
use App\Models\EnquiryClientInfoPdfVersion;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class GenerateEnquiryClientInfoPdf
{
    public function __construct(
        private AuditLogger $audit,
        private InvestmentFeeBandValidator $feeValidator,
        private InitializeOrSyncEnquiryClientInfo $syncAction,
        private ServiceDocumentChecklistResolver $checklistResolver,
    ) {}

    /**
     * Render PDF bytes for inline preview without creating a new stored PDF version.
     */
    public function previewBytes(Enquiry $enquiry, User $actor): string
    {
        $doc = $this->resolveDocumentForRendering($enquiry, $actor);
        $viewData = $this->viewData($enquiry, $doc);

        $this->audit->log(
            action: 'enquiry.client_info_pdf_previewed',
            subject: $enquiry,
            newValues: [
                'file_code' => $enquiry->displayIdentifier(),
                'template_revision_id' => $doc->client_info_template_revision_id,
            ],
            actor: $actor,
            portal: $actor->portal,
        );

        return Pdf::loadView('enquiries.client_info_pdf', $viewData)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * Render PDF bytes from an unsaved in-memory working copy without touching DB or PDF history.
     *
     * @param  array<string, mixed>  $input
     */
    public function previewUnsavedBytes(
        Enquiry $enquiry,
        array $input,
        User $actor,
        SaveEnquiryClientInfo $saver,
    ): string {
        $existing = $enquiry->clientInfoDocument;
        $transientDoc = $saver->buildTransientDocument($enquiry, $input, $existing);
        $viewData = $this->viewData($enquiry, $transientDoc);

        $this->audit->log(
            action: 'enquiry.client_info_pdf_draft_previewed',
            subject: $enquiry,
            newValues: [
                'file_code' => $enquiry->displayIdentifier(),
                'template_revision_id' => $transientDoc->client_info_template_revision_id,
            ],
            actor: $actor,
            portal: $actor->portal,
        );

        return Pdf::loadView('enquiries.client_info_pdf', $viewData)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * Generate an immutable private PDF version with full snapshot & audit record, then return it for download.
     */
    public function generateAndStore(Enquiry $enquiry, User $actor): EnquiryClientInfoPdfVersion
    {
        $diskName = config('security.documents_disk', 'documents');
        $disk = Storage::disk($diskName);
        $storedPath = null;

        try {
            return DB::transaction(function () use ($enquiry, $actor, $diskName, $disk, &$storedPath) {
                $doc = EnquiryClientInfoDocument::query()
                    ->where('enquiry_id', $enquiry->id)
                    ->lockForUpdate()
                    ->first();

                if ($doc === null) {
                    $doc = $this->syncAction->syncForEnquiry($enquiry, $actor);
                }

                $this->assertRenderable($enquiry, $doc);

                $nextVersion = ((int) $doc->versions()->max('version_number')) + 1;
                $fileCode = $enquiry->displayIdentifier();
                $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', $fileCode) ?: 'file-'.$enquiry->id;

                $viewData = $this->viewData($enquiry, $doc);
                $bytes = Pdf::loadView('enquiries.client_info_pdf', $viewData)
                    ->setPaper('a4', 'portrait')
                    ->output();

                $storedPath = 'client-info-pdfs/'.$enquiry->id.'/v'.$nextVersion.'-'.$safeCode.'.pdf';
                $originalName = $safeCode.'-Client-Information-v'.$nextVersion.'.pdf';
                $disk->put($storedPath, $bytes);

                $now = now();

                $version = new EnquiryClientInfoPdfVersion;
                $version->enquiry_id = $enquiry->id;
                $version->enquiry_client_info_document_id = $doc->id;
                $version->version_number = $nextVersion;
                $version->file_code = $fileCode;
                $version->client_info_template_id = $doc->client_info_template_id;
                $version->client_info_template_revision_id = $doc->client_info_template_revision_id;
                $version->template_revision_number = $doc->template_revision_number;
                $version->template_name = $doc->template_name_snapshot;
                $version->content_snapshot_json = [
                    'file_code' => $fileCode,
                    'company' => $viewData['company'],
                    'application_type' => $doc->application_type,
                    'project_activity' => $doc->project_activity,
                    'location_type' => $doc->location_type,
                    'capital_investment_lakhs' => $doc->capital_investment_lakhs !== null ? (string) $doc->capital_investment_lakhs : null,
                    'investment_resolution' => $viewData['investmentResolution'],
                    'payload' => $viewData['payload'],
                ];
                $version->disk = $diskName;
                $version->path = $storedPath;
                $version->original_name = $originalName;
                $version->size = strlen($bytes);
                $version->generated_by = $actor->id;
                $version->generated_at = $now;
                $version->save();

                $doc->last_generated_by = $actor->id;
                $doc->last_generated_at = $now;
                $doc->save();

                $this->audit->log(
                    action: 'enquiry.client_info_pdf_generated',
                    subject: $enquiry,
                    newValues: [
                        'file_code' => $fileCode,
                        'pdf_version_id' => $version->id,
                        'version_number' => $version->version_number,
                        'template_revision_id' => $doc->client_info_template_revision_id,
                    ],
                    actor: $actor,
                    portal: $actor->portal,
                );

                return $version;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null && $disk->exists($storedPath)) {
                $disk->delete($storedPath);
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Enquiry $enquiry, EnquiryClientInfoDocument $doc): array
    {
        $enquiry->loadMissing(['client', 'industryUnit', 'service']);
        $payload = $doc->payload_json ?? [];
        $serviceId = $enquiry->service_id ?? $enquiry->service?->id;

        $docList = $payload['document_list'] ?? [];
        if (! $doc->exists && ! array_key_exists('document_list', $payload)) {
            $docList['items'] = $this->checklistResolver->forServiceId($serviceId);
        }
        $payload['document_list'] = $docList;

        $bands = $payload['fee_structure']['bands'] ?? [];
        $investmentResolution = $this->feeValidator->resolveForInvestment($bands, $doc->capital_investment_lakhs);

        return [
            'enquiry' => $enquiry,
            'fileCode' => $enquiry->displayIdentifier(),
            'document' => $doc,
            'payload' => $payload,
            'investmentResolution' => $investmentResolution,
            'company' => config('company', []),
            'generatedAt' => now(),
        ];
    }

    private function resolveDocumentForRendering(Enquiry $enquiry, User $actor): EnquiryClientInfoDocument
    {
        $doc = $this->syncAction->syncForEnquiry($enquiry, $actor);
        $this->assertRenderable($enquiry, $doc);

        return $doc;
    }

    private function assertRenderable(Enquiry $enquiry, EnquiryClientInfoDocument $doc): void
    {
        $hasDynamicDocs = $this->checklistResolver->forServiceId($enquiry->service_id) !== [];
        if ($doc->template_status === 'missing_template' && $hasDynamicDocs) {
            return;
        }

        if (in_array($doc->template_status, ['missing_template', 'ambiguous', 'no_service'], true) && ! $doc->has_manual_edits) {
            throw ValidationException::withMessages([
                'client_info_pdf' => match ($doc->template_status) {
                    'no_service' => 'Select a Requested Service on this enquiry before generating a Client Information PDF.',
                    'ambiguous' => 'Multiple active templates matched equally for this enquiry. Choose a specific template first.',
                    default => 'No matching Client Information template is configured for this service. Configure a template first.',
                },
            ]);
        }
    }
}
