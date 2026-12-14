<?php

namespace App\Http\Controllers;

use App\Actions\ClientInfo\GenerateEnquiryClientInfoPdf;
use App\Actions\ClientInfo\InitializeOrSyncEnquiryClientInfo;
use App\Actions\ClientInfo\SaveEnquiryClientInfo;
use App\Models\ClientInfoTemplate;
use App\Models\Enquiry;
use App\Models\EnquiryClientInfoPdfVersion;
use App\Services\Audit\AuditLogger;
use App\Services\ClientInfo\ClientInfoBlockNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnquiryClientInfoPdfController extends Controller
{
    public function update(Request $request, Enquiry $enquiry, SaveEnquiryClientInfo $action): RedirectResponse
    {
        $this->authorize('update', $enquiry);

        $data = $this->validateWorkingCopy($request);

        $action->execute($enquiry, $data, $request->user());

        return redirect()
            ->to($this->portalRoute('enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->with('status', 'Client Information PDF working copy saved.');
    }

    public function previewDraft(
        Request $request,
        Enquiry $enquiry,
        GenerateEnquiryClientInfoPdf $pdf,
        SaveEnquiryClientInfo $saver,
    ): Response {
        $this->authorize('update', $enquiry);

        $data = $this->validateWorkingCopy($request);
        $bytes = $pdf->previewUnsavedBytes($enquiry, $data, $request->user(), $saver);
        $fileCode = preg_replace('/[^A-Za-z0-9_-]/', '-', $enquiry->displayIdentifier()) ?: 'client-info';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileCode.'-Draft-Preview.pdf"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateWorkingCopy(Request $request): array
    {
        return $request->validate([
            'application_type' => ['nullable', 'string', 'max:80'],
            'project_activity' => ['nullable', 'string', 'max:120'],
            'location_type' => ['nullable', 'string', 'max:80'],
            'header_subtitle' => ['nullable', 'string', 'max:255'],
            'capital_investment_lakhs' => ['nullable', 'numeric', 'min:0'],
            ...ClientInfoBlockNormalizer::contentValidationRules(),
        ]);
    }

    public function applyTemplate(Request $request, Enquiry $enquiry, InitializeOrSyncEnquiryClientInfo $sync): RedirectResponse
    {
        $this->authorize('update', $enquiry);

        $data = $request->validate([
            'template_id' => ['required', 'integer', Rule::exists('client_info_templates', 'id')],
            'confirm_reapply' => ['accepted'],
            'preserve_custom_notes' => ['sometimes', 'boolean'],
        ]);

        $template = ClientInfoTemplate::query()->findOrFail((int) $data['template_id']);
        $sync->reapplyTemplate(
            $enquiry,
            $template,
            $request->user(),
            $request->boolean('preserve_custom_notes', true),
        );

        return redirect()
            ->to($this->portalRoute('enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->with('status', 'Master template applied to this enquiry working copy.');
    }

    public function reconcileChecklist(Request $request, Enquiry $enquiry, InitializeOrSyncEnquiryClientInfo $sync): RedirectResponse
    {
        $this->authorize('update', $enquiry);

        $data = $request->validate([
            'confirm_reconcile' => ['accepted'],
            'at_risk_strategy' => ['nullable', Rule::in(['keep_as_custom', 'remove_customized'])],
        ]);

        $sync->reconcileServiceChecklist(
            $enquiry,
            $request->user(),
            $data['at_risk_strategy'] ?? 'keep_as_custom',
        );

        return redirect()
            ->to($this->portalRoute('enquiries.show', [$enquiry, 'tab' => 'client_info_pdf']))
            ->with('status', 'Service document checklist reconciled with the current Requested Service.');
    }

    public function preview(Request $request, Enquiry $enquiry, GenerateEnquiryClientInfoPdf $pdf): Response
    {
        $this->authorize('view', $enquiry);

        $bytes = $pdf->previewBytes($enquiry, $request->user());
        $fileCode = preg_replace('/[^A-Za-z0-9_-]/', '-', $enquiry->displayIdentifier()) ?: 'client-info';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileCode.'-Client-Information-Preview.pdf"',
        ]);
    }

    public function generate(Request $request, Enquiry $enquiry, GenerateEnquiryClientInfoPdf $pdf): StreamedResponse
    {
        $this->authorize('update', $enquiry);

        $version = $pdf->generateAndStore($enquiry, $request->user());

        abort_unless(
            $version->path && $version->disk && Storage::disk($version->disk)->exists($version->path),
            404,
        );

        return Storage::disk($version->disk)->download($version->path, $version->original_name);
    }

    public function downloadVersion(
        Request $request,
        Enquiry $enquiry,
        EnquiryClientInfoPdfVersion $version,
        AuditLogger $audit,
    ): StreamedResponse {
        $this->authorize('view', $enquiry);
        abort_unless((int) $version->enquiry_id === (int) $enquiry->id, 404);
        abort_unless(
            $version->path && $version->disk && Storage::disk($version->disk)->exists($version->path),
            404,
        );

        $audit->log(
            action: 'enquiry.client_info_pdf_downloaded',
            subject: $enquiry,
            newValues: [
                'file_code' => $enquiry->displayIdentifier(),
                'pdf_version_id' => $version->id,
                'version_number' => $version->version_number,
            ],
            actor: $request->user(),
            portal: $request->user()->portal,
        );

        return Storage::disk($version->disk)->download($version->path, $version->original_name);
    }
}
