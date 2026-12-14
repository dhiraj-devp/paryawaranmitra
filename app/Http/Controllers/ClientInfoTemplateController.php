<?php

namespace App\Http\Controllers;

use App\Actions\ClientInfo\BuildEnquiryClientInfoPayload;
use App\Actions\ClientInfo\SaveClientInfoTemplate;
use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\Enquiry;
use App\Models\EnquiryClientInfoDocument;
use App\Models\FeeSchedule;
use App\Models\Service;
use App\Services\ClientInfo\ClientInfoBlockNormalizer;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use App\Services\Fees\ApplicableFee;
use App\Support\LikeTerm;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClientInfoTemplateController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->hasPermission('services.view'), 403);

        $search = trim((string) $request->query('q', ''));
        $serviceId = $request->integer('service_id');
        $status = RecordStatus::tryFrom((string) $request->query('status', ''));

        $templates = ClientInfoTemplate::query()
            ->with(['service', 'currentRevision'])
            ->withCount('revisions')
            ->when($serviceId > 0, fn ($q) => $q->where('service_id', $serviceId))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search) {
                $like = LikeTerm::contains($search);
                $q->where(function ($inner) use ($like) {
                    $inner->where('code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('application_type', 'like', $like)
                        ->orWhere('project_activity', 'like', $like);
                });
            })
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view('client-info-templates.index', [
            'templates' => $templates,
            'services' => Service::query()->orderBy('name')->get(['id', 'code', 'name']),
            'search' => $search,
            'serviceId' => $serviceId > 0 ? $serviceId : '',
            'status' => $status?->value ?? '',
        ]);
    }

    public function create(Request $request, ServiceDocumentChecklistResolver $checklistResolver): View
    {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        $template = new ClientInfoTemplate([
            'status' => RecordStatus::Active,
            'is_default' => false,
        ]);

        $services = Service::query()->where('status', RecordStatus::Active)->orderBy('name')->get(['id', 'code', 'name']);

        return view('client-info-templates.form', [
            'template' => $template,
            'revision' => null,
            'services' => $services,
            'serviceDocumentsMap' => $checklistResolver->mapForServiceIds($services->pluck('id')),
            'feeSchedules' => FeeSchedule::query()->with('service:id,code,name')->where('status', RecordStatus::Active)->orderByDesc('effective_from')->get(),
            'categories' => config('industries.categories', []),
            'feeBands' => [],
            'sections' => $this->defaultSkeletonSections(),
        ]);
    }

    public function store(Request $request, SaveClientInfoTemplate $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        [$attributes, $feeBands, $sections] = $this->validatedPayload($request);
        $template = $action->execute($attributes, $feeBands, $sections, $request->user());

        return redirect()
            ->to($this->portalRoute('client-info-templates.show', $template))
            ->with('status', 'Client Information template created (R1).');
    }

    public function show(Request $request, ClientInfoTemplate $clientInfoTemplate): View
    {
        abort_unless($request->user()?->hasPermission('services.view'), 403);

        $clientInfoTemplate->load([
            'service',
            'currentRevision.feeBands',
            'currentRevision.sections',
            'currentRevision.creator',
            'revisions.creator',
            'revisions.feeBands',
            'revisions.sections',
        ]);

        return view('client-info-templates.show', [
            'template' => $clientInfoTemplate,
        ]);
    }

    public function edit(
        Request $request,
        ClientInfoTemplate $clientInfoTemplate,
        ClientInfoBlockNormalizer $blockNormalizer,
        ServiceDocumentChecklistResolver $checklistResolver,
    ): View {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        $clientInfoTemplate->load([
            'currentRevision.feeBands',
            'currentRevision.sections',
        ]);

        $rev = $clientInfoTemplate->currentRevision;

        $feeBands = $rev ? $rev->feeBands->map(fn ($b) => [
            'band_type' => $b->band_type,
            'label' => $b->label,
            'min_investment_lakhs' => $b->min_investment_lakhs,
            'min_inclusive' => $b->min_inclusive,
            'max_investment_lakhs' => $b->max_investment_lakhs,
            'max_inclusive' => $b->max_inclusive,
            'term_label' => $b->term_label,
            'amount' => $b->amount,
        ])->all() : [];

        $sections = $rev ? $rev->sections->map(function ($s) use ($blockNormalizer): array {
            $content = $s->content_json ?? [];
            if (($s->section_key ?? '') !== 'annexure_a_documents') {
                $content['blocks'] = $blockNormalizer->blocksFromSectionContent($content, $s->subheading);
            }

            return [
                'section_key' => $s->section_key,
                'annexure_label' => $s->annexure_label,
                'section_type' => $s->section_type,
                'heading' => $s->heading,
                'subheading' => $s->subheading,
                'content_json' => $content,
                'is_optional' => $s->is_optional,
                'is_visible' => $s->is_visible,
                'display_order' => $s->display_order,
            ];
        })->all() : $this->defaultSkeletonSections();

        if ($rev !== null && $feeBands !== []) {
            $hasFeeBlock = collect($sections)->contains(function (array $sec): bool {
                foreach ($sec['content_json']['blocks'] ?? [] as $blk) {
                    if (($blk['type'] ?? '') === 'fee_structure') {
                        return true;
                    }
                }

                return false;
            });

            if (! $hasFeeBlock) {
                $feeBlock = $blockNormalizer->legacyBandsToFeeBlock(
                    $feeBands,
                    $rev->fee_structure_title,
                    $rev->fee_structure_subtitle,
                    $rev->fee_structure_note,
                );

                if ($feeBlock !== null) {
                    $docs = collect($sections)->filter(fn ($s) => ($s['section_key'] ?? '') === 'annexure_a_documents')->values();
                    $rest = collect($sections)->reject(fn ($s) => ($s['section_key'] ?? '') === 'annexure_a_documents')->values();

                    $legacyFeeSection = [
                        'section_key' => 'legacy_fee_structure',
                        'annexure_label' => 'Annexure - B',
                        'section_type' => 'flexible_annexure',
                        'heading' => $rev->fee_structure_title ?: 'Fee Structure',
                        'subheading' => $rev->fee_structure_subtitle,
                        'content_json' => ['blocks' => [$feeBlock]],
                        'is_optional' => true,
                        'is_visible' => true,
                        'display_order' => 2,
                    ];

                    $sections = $docs->concat([$legacyFeeSection])->concat($rest)->values()->all();
                }
            }
        }

        $services = Service::query()->where('status', RecordStatus::Active)->orderBy('name')->get(['id', 'code', 'name']);
        $serviceIds = $services->pluck('id')->all();
        if ($clientInfoTemplate->service_id) {
            $serviceIds[] = $clientInfoTemplate->service_id;
        }

        return view('client-info-templates.form', [
            'template' => $clientInfoTemplate,
            'revision' => $rev,
            'services' => $services,
            'serviceDocumentsMap' => $checklistResolver->mapForServiceIds($serviceIds),
            'feeSchedules' => FeeSchedule::query()->with('service:id,code,name')->where('status', RecordStatus::Active)->orderByDesc('effective_from')->get(),
            'categories' => config('industries.categories', []),
            'feeBands' => $feeBands,
            'sections' => $sections,
        ]);
    }

    public function update(Request $request, ClientInfoTemplate $clientInfoTemplate, SaveClientInfoTemplate $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        [$attributes, $feeBands, $sections] = $this->validatedPayload($request, $clientInfoTemplate);
        $updated = $action->execute($attributes, $feeBands, $sections, $request->user(), $clientInfoTemplate);

        return redirect()
            ->to($this->portalRoute('client-info-templates.show', $updated))
            ->with('status', 'Saved new immutable template revision R'.$updated->currentRevision->revision_number.'.');
    }

    public function status(Request $request, ClientInfoTemplate $clientInfoTemplate, SaveClientInfoTemplate $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        $data = $request->validate([
            'status' => ['required', Rule::enum(RecordStatus::class)],
        ]);

        $action->setStatus($clientInfoTemplate, RecordStatus::from($data['status']), $request->user());

        return back()->with('status', 'Template status updated.');
    }

    public function previewSaved(
        Request $request,
        ClientInfoTemplate $clientInfoTemplate,
        BuildEnquiryClientInfoPayload $builder,
    ): Response {
        abort_unless($request->user()?->hasPermission('services.view'), 403);

        $clientInfoTemplate->loadMissing([
            'service',
            'currentRevision.feeBands',
            'currentRevision.sections',
        ]);

        abort_unless($clientInfoTemplate->currentRevision !== null, 404);

        $enquiry = $this->makeTransientPreviewEnquiry(
            'TEMPLATE-'.$clientInfoTemplate->code,
            'Template Preview',
            $clientInfoTemplate->service,
        );

        $built = $builder->build($enquiry, $clientInfoTemplate->currentRevision);

        $doc = new EnquiryClientInfoDocument;
        $doc->application_type = $clientInfoTemplate->application_type;
        $doc->project_activity = $clientInfoTemplate->project_activity;
        $doc->location_type = $clientInfoTemplate->location_type;
        $doc->header_subtitle = $clientInfoTemplate->currentRevision->header_subtitle;
        $doc->payload_json = $built['payload'];

        $bytes = Pdf::loadView('enquiries.client_info_pdf', [
            'enquiry' => $enquiry,
            'fileCode' => 'TEMPLATE-'.$clientInfoTemplate->code,
            'document' => $doc,
            'payload' => $built['payload'],
            'investmentResolution' => ['status' => 'investment_missing', 'matched_band' => null, 'amount' => null],
            'company' => config('company', []),
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait')->output();

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$clientInfoTemplate->code.'-Preview.pdf"',
        ]);
    }

    /**
     * Render a transient DomPDF preview directly from unsaved builder form inputs without publishing a revision.
     */
    public function previewDraft(
        Request $request,
        InvestmentFeeBandValidator $feeValidator,
        ApplicableFee $applicableFee,
        ClientInfoBlockNormalizer $blockNormalizer,
    ): Response {
        abort_unless($request->user()?->hasPermission('services.manage'), 403);

        [$attributes, $feeBands, $sections] = $this->validatedPayload($request, allowDraftPreview: true);
        $normalizedBands = $feeBands !== [] ? $feeValidator->validateAndNormalize($feeBands) : [];

        $service = ! empty($attributes['service_id'])
            ? Service::query()->find((int) $attributes['service_id'])
            : null;

        $schedule = ! empty($attributes['fee_schedule_id'])
            ? FeeSchedule::query()->find((int) $attributes['fee_schedule_id'])
            : ($normalizedBands !== [] && $service ? $applicableFee->on($service, today()) : null);

        $docSection = collect($sections)->firstWhere('section_key', 'annexure_a_documents');
        $otherSections = collect($sections)
            ->reject(fn (array $s): bool => ($s['section_key'] ?? '') === 'annexure_a_documents')
            ->values()
            ->map(function (array $s) use ($blockNormalizer): array {
                $content = $s['content_json'] ?? [];
                $blocks = $blockNormalizer->blocksFromSectionContent($content, $s['subheading'] ?? null);

                return [
                    'section_key' => $s['section_key'],
                    'annexure_label' => $s['annexure_label'],
                    'section_type' => $s['section_type'],
                    'heading' => $s['heading'],
                    'subheading' => $s['subheading'],
                    'blocks' => $blocks,
                    'paragraphs' => array_values($content['paragraphs'] ?? []),
                    'bullets' => array_values($content['bullets'] ?? []),
                    'numbered_points' => array_values($content['numbered_points'] ?? []),
                    'is_optional' => (bool) ($s['is_optional'] ?? false),
                    'is_visible' => (bool) ($s['is_visible'] ?? true),
                    'is_custom' => $s['section_type'] === 'custom',
                    'display_order' => (int) ($s['display_order'] ?? 2),
                ];
            })
            ->all();

        $payload = [
            'header_subtitle' => $attributes['header_subtitle'],
            'document_list' => [
                'annexure_label' => ($docSection && array_key_exists('annexure_label', $docSection))
                    ? $docSection['annexure_label']
                    : 'Annexure - A',
                'title' => $attributes['document_list_title'],
                'items' => array_values($docSection['content_json']['document_items'] ?? []),
                'closing_note' => $attributes['document_list_note'],
            ],
            'fee_structure' => [
                'title' => $attributes['fee_structure_title'],
                'subtitle' => $attributes['fee_structure_subtitle'],
                'bands' => $normalizedBands,
                'closing_note' => $attributes['fee_structure_note'],
                'fee_schedule' => [
                    'configured' => $schedule !== null,
                    'id' => $schedule?->id,
                    'government_fee' => $schedule !== null ? (string) $schedule->government_fee : null,
                    'consultancy_fee' => $schedule !== null ? (string) $schedule->consultancy_fee : null,
                ],
            ],
            'sections' => $otherSections,
        ];

        $fileCode = filled($attributes['code'] ?? null)
            ? 'DRAFT-'.strtoupper(trim((string) $attributes['code']))
            : 'DRAFT-PREVIEW';

        $enquiry = $this->makeTransientPreviewEnquiry($fileCode, 'Template Draft Preview', $service);

        $doc = new EnquiryClientInfoDocument;
        $doc->application_type = $attributes['application_type'] ?? null;
        $doc->project_activity = $attributes['project_activity'] ?? null;
        $doc->location_type = $attributes['location_type'] ?? null;
        $doc->header_subtitle = $attributes['header_subtitle'] ?? null;
        $doc->payload_json = $payload;

        $bytes = Pdf::loadView('enquiries.client_info_pdf', [
            'enquiry' => $enquiry,
            'fileCode' => $fileCode,
            'document' => $doc,
            'payload' => $payload,
            'investmentResolution' => ['status' => 'investment_missing', 'matched_band' => null, 'amount' => null],
            'company' => config('company', []),
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait')->output();

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileCode.'.pdf"',
        ]);
    }

    /**
     * Build an unsaved Enquiry instance for preview rendering without mass-assignment or DB persistence.
     */
    private function makeTransientPreviewEnquiry(string $fileCode, string $contactName, ?Service $service): Enquiry
    {
        $enquiry = new Enquiry;
        $enquiry->file_code = $fileCode;
        $enquiry->number = $fileCode;
        $enquiry->enquiry_date = today();
        $enquiry->contact_name = $contactName;

        if ($service !== null) {
            $enquiry->service_id = $service->id;
            $enquiry->setRelation('service', $service);
        }

        return $enquiry;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>}
     */
    private function validatedPayload(
        Request $request,
        ?ClientInfoTemplate $existing = null,
        bool $allowDraftPreview = false,
    ): array {
        $data = $request->validate([
            'code' => [
                ($existing || $allowDraftPreview) ? 'sometimes' : 'required',
                'nullable',
                'string',
                'max:40',
                ...($allowDraftPreview ? [] : [Rule::unique('client_info_templates', 'code')->ignore($existing?->id)]),
            ],
            'name' => [$allowDraftPreview ? 'nullable' : 'required', 'string', 'max:160'],
            'service_id' => [$allowDraftPreview ? 'nullable' : 'required', 'integer', Rule::exists('services', 'id')],
            'fee_schedule_id' => ['nullable', 'integer', Rule::exists('fee_schedules', 'id')],
            'application_type' => ['nullable', 'string', 'max:80'],
            'project_activity' => ['nullable', 'string', 'max:120'],
            'industry_category' => ['nullable', 'string', 'max:80'],
            'location_type' => ['nullable', 'string', 'max:80'],
            'status' => [$allowDraftPreview ? 'nullable' : 'required', Rule::enum(RecordStatus::class)],
            'is_default' => ['sometimes', 'boolean'],
            'header_subtitle' => ['nullable', 'string', 'max:255'],
            'change_notes' => ['nullable', 'string', 'max:500'],
            ...ClientInfoBlockNormalizer::contentValidationRules(),
        ]);

        $normalizer = app(ClientInfoBlockNormalizer::class);
        $checklistResolver = app(ServiceDocumentChecklistResolver::class);

        $submittedDocs = collect($data['document_items'] ?? [])
            ->map(fn (array $item): array => [
                'title' => trim((string) ($item['title'] ?? '')),
                'note' => trim((string) ($item['note'] ?? '')) ?: null,
            ])
            ->filter(fn (array $item): bool => $item['title'] !== '')
            ->values()
            ->all();

        $selectedServiceId = isset($data['service_id']) && $data['service_id'] !== ''
            ? (int) $data['service_id']
            : $existing?->service_id;

        $serviceChangedOnTemplate = $existing !== null
            && $selectedServiceId !== null
            && (int) ($existing->service_id ?? 0) !== (int) $selectedServiceId;

        $existingDocItems = [];
        if ($existing !== null) {
            $existingDocItems = $existing->currentRevision?->sections
                ->firstWhere('section_key', 'annexure_a_documents')
                ?->content_json['document_items'] ?? [];
        }

        $docItems = $checklistResolver->resolveChecklistItems(
            $selectedServiceId,
            $submittedDocs !== [] ? $submittedDocs : $existingDocItems,
            $serviceChangedOnTemplate,
        );

        $docTitle = trim((string) ($data['document_list_title'] ?? '')) ?: '*MPCB INDUSTRY DOCUMENT LIST*';
        $docLabel = array_key_exists('document_list_label', $data)
            ? (trim((string) ($data['document_list_label'] ?? '')) ?: null)
            : 'Annexure - A';

        $sections = [
            [
                'section_key' => 'annexure_a_documents',
                'annexure_label' => $docLabel,
                'section_type' => 'documents',
                'heading' => $docTitle,
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 1,
                'content_json' => [
                    'document_items' => $docItems,
                    'paragraphs' => [],
                    'bullets' => [],
                    'numbered_points' => [],
                ],
            ],
        ];

        $order = 2;
        foreach (array_values($data['sections'] ?? []) as $idx => $sec) {
            if (array_key_exists('blocks', $sec)) {
                $blocks = $normalizer->normalizeBlocks($sec['blocks'] ?? []);
                $legacy = $normalizer->legacyArraysFromBlocks($blocks);
                $contentJson = [
                    'blocks' => $blocks,
                    'paragraphs' => $legacy['paragraphs'],
                    'bullets' => $legacy['bullets'],
                    'numbered_points' => $legacy['numbered_points'],
                ];
            } else {
                $paragraphs = array_key_exists('paragraphs', $sec)
                    ? $this->cleanRepeater($sec['paragraphs'])
                    : $this->splitLines($sec['paragraphs_text'] ?? null);
                $bullets = array_key_exists('bullets', $sec)
                    ? $this->cleanRepeater($sec['bullets'])
                    : $this->splitLines($sec['bullets_text'] ?? null);
                $numbered = array_key_exists('numbered_points', $sec)
                    ? $this->cleanRepeater($sec['numbered_points'])
                    : $this->splitLines($sec['numbered_text'] ?? null);

                $contentJson = [
                    'paragraphs' => $paragraphs,
                    'bullets' => $bullets,
                    'numbered_points' => $numbered,
                ];
            }

            $sections[] = [
                'section_key' => trim((string) ($sec['section_key'] ?? '')) ?: 'annexure_'.($idx + 1),
                'annexure_label' => trim((string) ($sec['annexure_label'] ?? '')) ?: null,
                'section_type' => (string) $sec['section_type'],
                'heading' => trim((string) $sec['heading']),
                'subheading' => trim((string) ($sec['subheading'] ?? '')) ?: null,
                'is_optional' => filter_var($sec['is_optional'] ?? false, FILTER_VALIDATE_BOOL),
                'is_visible' => filter_var($sec['is_visible'] ?? true, FILTER_VALIDATE_BOOL),
                'display_order' => (int) ($sec['display_order'] ?? $order),
                'content_json' => $contentJson,
            ];
            $order++;
        }

        $attributes = [
            'code' => $existing ? $existing->code : ($data['code'] ?? 'DRAFT'),
            'name' => $data['name'] ?? 'Draft Template',
            'service_id' => $data['service_id'] ?? null,
            'fee_schedule_id' => $data['fee_schedule_id'] ?? null,
            'application_type' => $data['application_type'] ?? null,
            'project_activity' => $data['project_activity'] ?? null,
            'industry_category' => $data['industry_category'] ?? null,
            'location_type' => $data['location_type'] ?? null,
            'status' => $data['status'] ?? RecordStatus::Active->value,
            'is_default' => $request->boolean('is_default'),
            'header_subtitle' => $data['header_subtitle'] ?? null,
            'document_list_title' => $docTitle,
            'document_list_note' => $data['document_list_note'] ?? null,
            'fee_structure_title' => trim((string) ($data['fee_structure_title'] ?? '')) ?: 'MPCB INDUSTRIES FEE STRUCTURE',
            'fee_structure_subtitle' => $data['fee_structure_subtitle'] ?? null,
            'fee_structure_note' => $data['fee_structure_note'] ?? null,
            'change_notes' => $data['change_notes'] ?? null,
        ];

        return [$attributes, $data['fee_bands'] ?? [], $sections];
    }

    /**
     * @param  array<int, mixed>|null  $items
     * @return list<string>
     */
    private function cleanRepeater(?array $items): array
    {
        if ($items === null) {
            return [];
        }

        return collect($items)
            ->map(fn ($line) => trim((string) ($line ?? '')))
            ->filter(fn ($line) => $line !== '')
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function splitLines(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        return collect(preg_split('/\r\n|\r|\n/', $text) ?: [])
            ->map(fn ($line) => trim((string) $line))
            ->filter(fn ($line) => $line !== '')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultSkeletonSections(): array
    {
        return [
            [
                'section_key' => 'annexure_a_documents',
                'annexure_label' => 'Annexure - A',
                'section_type' => 'documents',
                'heading' => '*MPCB INDUSTRY DOCUMENT LIST*',
                'subheading' => null,
                'content_json' => ['document_items' => []],
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 1,
            ],
            [
                'section_key' => 'annexure_general_info',
                'annexure_label' => 'Annexure - B',
                'section_type' => 'flexible_annexure',
                'heading' => 'General Information & Notes',
                'subheading' => null,
                'content_json' => ['blocks' => []],
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 2,
            ],
        ];
    }
}
