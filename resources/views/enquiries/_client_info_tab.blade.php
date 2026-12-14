@php
    $doc = $clientInfoDocument;
    $payload = $doc->payload_json ?? [];
    $docList = $payload['document_list'] ?? ['annexure_label' => 'Annexure - A', 'title' => '*MPCB INDUSTRY DOCUMENT LIST*', 'items' => [], 'closing_note' => null];
    $feeStructure = $payload['fee_structure'] ?? ['title' => 'MPCB INDUSTRIES FEE STRUCTURE', 'subtitle' => null, 'bands' => [], 'closing_note' => null, 'fee_schedule' => ['configured' => false]];
    $canEdit = $user->can('update', $enquiry);
    $serviceDocs = $clientInfoServiceDocuments ?? [];
    $pendingServiceSync = $payload['service_checklist_sync'] ?? null;
    $hasPendingChecklistSync = is_array($pendingServiceSync) && (($pendingServiceSync['pending'] ?? false) === true);

    $normalizer = app(\App\Services\ClientInfo\ClientInfoBlockNormalizer::class);
    $checklistResolver = app(\App\Services\ClientInfo\ServiceDocumentChecklistResolver::class);

    $hydratedStoredDocs = $checklistResolver->hydrateForUi($docList['items'] ?? [], $enquiry->service_id);
    $storedByUid = collect($hydratedStoredDocs)->keyBy('item_uid')->all();

    $rawDocItems = old('document_items');
    if ($rawDocItems === null) {
        $initialDocumentItems = collect($hydratedStoredDocs)
            ->values()
            ->map(fn ($item, $idx) => [
                '_uid' => 'edoc-'.$idx.'-'.substr(md5((string) ($item['item_uid'] ?? $idx)), 0, 6),
                'item_uid' => (string) ($item['item_uid'] ?? 'item-'.$idx),
                'source_type' => (string) ($item['source_type'] ?? 'custom'),
                'service_document_id' => $item['service_document_id'] ?? null,
                'master_document_id' => $item['master_document_id'] ?? null,
                'document_code' => (string) ($item['document_code'] ?? ''),
                'title' => (string) ($item['title'] ?? ''),
                'note' => (string) ($item['note'] ?? ''),
                'original_title' => (string) ($item['original_title'] ?? ''),
                'original_note' => (string) ($item['original_note'] ?? ''),
                'is_required' => array_key_exists('is_required', $item) ? (bool) $item['is_required'] : true,
            ])
            ->all();
    } else {
        $serviceByLinkId = collect($serviceDocs)->keyBy('service_document_id')->all();
        $initialDocumentItems = collect($rawDocItems)
            ->values()
            ->map(function ($item, $idx) use ($serviceByLinkId, $storedByUid) {
                $sourceId = ! empty($item['service_document_id']) ? (int) $item['service_document_id'] : null;
                $itemUid = (string) ($item['item_uid'] ?? 'edoc-'.$idx);
                $baseline = ($sourceId !== null ? ($serviceByLinkId[$sourceId] ?? null) : null)
                    ?? ($storedByUid[$itemUid] ?? null);

                return [
                    '_uid' => 'edoc-'.$idx.'-old',
                    'item_uid' => $itemUid,
                    'source_type' => (string) ($item['source_type'] ?? ($sourceId ? 'service_document' : 'custom')),
                    'service_document_id' => $sourceId,
                    'master_document_id' => $baseline['master_document_id'] ?? null,
                    'document_code' => (string) ($baseline['document_code'] ?? ''),
                    'title' => (string) ($item['title'] ?? ''),
                    'note' => (string) ($item['note'] ?? ''),
                    'original_title' => (string) ($baseline['original_title'] ?? ''),
                    'original_note' => (string) ($baseline['original_note'] ?? ''),
                    'is_required' => filter_var($item['is_required'] ?? true, FILTER_VALIDATE_BOOL),
                ];
            })
            ->all();
    }

    $canRenderPdf = ! (in_array($doc->template_status, ['missing_template', 'ambiguous', 'no_service'], true) && ! $doc->has_manual_edits && $serviceDocs === [] && $initialDocumentItems === []);

    $rawSections = old('sections');
    if ($rawSections === null) {
        $initialSections = collect($payload['sections'] ?? [])
            ->sortBy('display_order')
            ->values()
            ->map(function ($s, $idx) use ($normalizer): array {
                $blocks = $s['blocks'] ?? $normalizer->blocksFromSectionContent([
                    'paragraphs' => $s['paragraphs'] ?? [],
                    'bullets' => $s['bullets'] ?? [],
                    'numbered_points' => $s['numbered_points'] ?? [],
                ], $s['subheading'] ?? null);

                return [
                    '_uid' => 'esec-'.$idx,
                    'section_key' => (string) ($s['section_key'] ?? 'annexure_'.($idx + 1)),
                    'annexure_label' => (string) ($s['annexure_label'] ?? ''),
                    'section_type' => (string) ($s['section_type'] ?? 'flexible_annexure'),
                    'heading' => (string) ($s['heading'] ?? ''),
                    'subheading' => (string) ($s['subheading'] ?? ''),
                    'blocks' => $normalizer->wrapBlocksForUi($blocks, 'es'.$idx),
                    'is_optional' => (bool) ($s['is_optional'] ?? false),
                    'is_custom' => (bool) ($s['is_custom'] ?? (($s['section_type'] ?? '') === 'custom')),
                    'is_visible' => (bool) ($s['is_visible'] ?? true),
                    'display_order' => (int) ($s['display_order'] ?? ($idx + 2)),
                ];
            })
            ->all();
    } else {
        $initialSections = collect($rawSections)
            ->values()
            ->map(function ($s, $idx) use ($normalizer): array {
                if (array_key_exists('blocks', $s)) {
                    $blocks = $normalizer->normalizeBlocks($s['blocks'] ?? []);
                } else {
                    $blocks = $normalizer->blocksFromSectionContent([
                        'paragraphs' => $s['paragraphs'] ?? [],
                        'bullets' => $s['bullets'] ?? [],
                        'numbered_points' => $s['numbered_points'] ?? [],
                    ], $s['subheading'] ?? null);
                }

                return [
                    '_uid' => 'esec-'.$idx,
                    'section_key' => (string) ($s['section_key'] ?? 'annexure_'.($idx + 1)),
                    'annexure_label' => (string) ($s['annexure_label'] ?? ''),
                    'section_type' => (string) ($s['section_type'] ?? 'flexible_annexure'),
                    'heading' => (string) ($s['heading'] ?? ''),
                    'subheading' => (string) ($s['subheading'] ?? ''),
                    'blocks' => $normalizer->wrapBlocksForUi($blocks, 'es'.$idx),
                    'is_optional' => filter_var($s['is_optional'] ?? false, FILTER_VALIDATE_BOOL),
                    'is_custom' => filter_var($s['is_custom'] ?? false, FILTER_VALIDATE_BOOL),
                    'is_visible' => filter_var($s['is_visible'] ?? true, FILTER_VALIDATE_BOOL),
                    'display_order' => (int) ($s['display_order'] ?? ($idx + 2)),
                ];
            })
            ->all();
    }

    $initialBands = collect(old('fee_bands', $feeStructure['bands'] ?? []))
        ->values()
        ->map(fn ($b, $idx) => [
            '_uid' => 'eband-'.$idx,
            'band_type' => (string) ($b['band_type'] ?? 'investment_slab'),
            'label' => (string) ($b['label'] ?? ''),
            'min_investment_lakhs' => (string) ($b['min_investment_lakhs'] ?? ''),
            'min_inclusive' => filter_var($b['min_inclusive'] ?? false, FILTER_VALIDATE_BOOL),
            'max_investment_lakhs' => (string) ($b['max_investment_lakhs'] ?? ''),
            'max_inclusive' => array_key_exists('max_inclusive', $b) ? filter_var($b['max_inclusive'], FILTER_VALIDATE_BOOL) : true,
            'term_label' => (string) ($b['term_label'] ?? ''),
            'amount' => (string) ($b['amount'] ?? ''),
        ])
        ->all();

    $defaultDocLabel = array_key_exists('annexure_label', $docList)
        ? ($docList['annexure_label'] ?? '')
        : 'Annexure - A';

    $manageServiceUrlTemplate = ($user->hasPermission('services.manage') && $enquiry->service_id)
        ? str_replace('999999', '__SERVICE_ID__', route($portal.'.services.edit', ['service' => 999999]))
        : '';

    $enquiryBuilderConfig = [
        'dirty' => old('_form') === 'client_info_pdf',
        'previewDraftUrl' => route($portal.'.enquiries.client-info-pdf.preview-draft', $enquiry),
        'editableChecklist' => true,
        'docListLabel' => (string) old('document_list_label', $defaultDocLabel),
        'docListTitle' => (string) old('document_list_title', $docList['title'] ?? '*MPCB INDUSTRY DOCUMENT LIST*'),
        'docListNote' => (string) old('document_list_note', $docList['closing_note'] ?? ''),
        'documentItems' => $initialDocumentItems,
        'serviceDocuments' => array_values($serviceDocs),
        'initialServiceId' => $enquiry->service_id ? (string) $enquiry->service_id : '',
        'manageServiceUrlTemplate' => $manageServiceUrlTemplate,
        'legacyDocItems' => [],
        'sections' => $initialSections,
        'feeBands' => $initialBands,
    ];
@endphp

<div x-show="tab === 'client_info_pdf'" x-cloak class="space-y-4">
    {{-- 1. Enquiry Context Strip, Status & Template Actions --}}
    <x-ui.card class="p-4 space-y-3">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line pb-3">
            <div>
                <h2 class="text-base font-semibold text-ink">{{ __('ui.enquiries.tab_client_info_pdf') }}</h2>
                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                    <span>File ID: <strong class="font-mono text-ink">{{ $enquiry->displayIdentifier() }}</strong></span>
                    <span>Client: <strong class="text-ink">{{ $enquiry->client?->legal_name ?? $enquiry->contact_name }}</strong></span>
                    <span>Unit: <strong class="text-ink">{{ $enquiry->industryUnit?->name ?? '—' }}</strong></span>
                    <span>Service: <strong class="text-ink">{{ $serviceLabel ?? '—' }}</strong></span>
                </div>
                <p class="text-xs text-muted mt-1">
                    @if ($doc->template_name_snapshot)
                        Source Template: <span class="font-medium text-ink">{{ $doc->template_name_snapshot }}</span>
                        @if ($doc->template_revision_number)
                            <span class="font-mono text-forest-800">(R{{ $doc->template_revision_number }})</span>
                        @endif
                    @else
                        Custom Working Copy
                    @endif
                    @if ($doc->last_edited_at)
                        · Last edited {{ $doc->last_edited_at->format('d-m-Y H:i') }} ({{ $doc->lastEditor?->name ?? 'System' }})
                    @endif
                    @if ($doc->last_generated_at)
                        · Last PDF {{ $doc->last_generated_at->format('d-m-Y H:i') }} ({{ $doc->lastGenerator?->name ?? 'System' }})
                    @endif
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($canRenderPdf)
                    <x-ui.button size="sm" variant="secondary" :href="route($portal.'.enquiries.client-info-pdf.preview', $enquiry)" target="_blank">
                        Preview Saved PDF
                    </x-ui.button>
                    @if ($canEdit)
                        <form method="post" action="{{ route($portal.'.enquiries.client-info-pdf.generate', $enquiry) }}" class="inline">
                            @csrf
                            <x-ui.button size="sm" type="submit">
                                {{ __('ui.enquiries.download_client_info_pdf') }}
                            </x-ui.button>
                        </form>
                    @endif
                @endif
            </div>
        </div>

        @if ($doc->template_status === 'no_service')
            <div class="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                Select a <strong>Requested Service</strong> on this enquiry so the matching master template can be resolved, or customize this working copy directly below.
            </div>
        @elseif ($doc->template_status === 'missing_template')
            <div class="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                No active Client Information template matches service <strong>{{ $serviceLabel }}</strong>.
                @if ($user->hasPermission('services.manage'))
                    <a href="{{ route($portal.'.client-info-templates.create') }}" class="underline font-semibold">Configure a template</a>
                    or edit this enquiry's custom content below.
                @else
                    Edit this enquiry's custom content below or ask an administrator to configure a master template.
                @endif
            </div>
        @elseif ($doc->template_status === 'ambiguous')
            <div class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-900">
                Multiple active templates matched equally for this enquiry (Tier {{ $clientInfoMatch['tier'] }}). Select the intended template explicitly below before generating the PDF.
            </div>
        @endif

        @if ($doc->pending_template_review && ! $hasPendingChecklistSync)
            <div class="rounded border border-blue-300 bg-blue-50 p-3 text-sm text-blue-900">
                <strong>Service changed on this enquiry:</strong> Your customized Client Information working copy was preserved safely. Keep your edits or explicitly apply a template for the updated service below.
            </div>
        @endif

        @if ($hasPendingChecklistSync)
            <div class="rounded border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-950 space-y-2.5">
                <div>
                    <p class="text-sm font-semibold text-amber-950">Service Changed — Document Checklist Reconciliation Required</p>
                    <p class="mt-0.5 text-amber-900">
                        This enquiry's service changed to <strong>{{ $pendingServiceSync['to_service_name'] ?? ($serviceLabel ?? 'New Service') }}</strong>.
                        Customized checklist entries would be affected, so no customized items were silently overwritten or removed.
                    </p>
                </div>

                <div class="grid gap-2 sm:grid-cols-2">
                    @if (! empty($pendingServiceSync['at_risk_customized']))
                        <div class="rounded border border-amber-200 bg-white p-2.5">
                            <p class="font-semibold text-red-800 mb-1">Customized Previous-Service Items Not in New Service ({{ count($pendingServiceSync['at_risk_customized']) }})</p>
                            <ul class="list-disc pl-4 space-y-0.5 text-ink">
                                @foreach ($pendingServiceSync['at_risk_customized'] as $risk)
                                    <li>
                                        <strong>{{ $risk['title'] ?? '' }}</strong>
                                        @if (! empty($risk['original_title']))
                                            <span class="text-muted">(Default was: {{ $risk['original_title'] }})</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($pendingServiceSync['add_items']))
                        <div class="rounded border border-emerald-200 bg-white p-2.5">
                            <p class="font-semibold text-emerald-800 mb-1">New Service Documents to Add ({{ count($pendingServiceSync['add_items']) }})</p>
                            <ul class="list-disc pl-4 space-y-0.5 text-ink">
                                @foreach ($pendingServiceSync['add_items'] as $add)
                                    <li>{{ $add['title'] ?? '' }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($pendingServiceSync['remove_unmodified']))
                        <div class="rounded border border-line bg-white p-2.5">
                            <p class="font-semibold text-ink mb-1">Unmodified Old Service Items to Remove ({{ count($pendingServiceSync['remove_unmodified']) }})</p>
                            <ul class="list-disc pl-4 space-y-0.5 text-muted">
                                @foreach ($pendingServiceSync['remove_unmodified'] as $rem)
                                    <li>{{ $rem['title'] ?? '' }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($pendingServiceSync['keep_custom']) || ! empty($pendingServiceSync['keep_customized_matched']))
                        <div class="rounded border border-blue-200 bg-white p-2.5">
                            <p class="font-semibold text-blue-900 mb-1">Custom &amp; Applicable Items Preserved Automatically</p>
                            <ul class="list-disc pl-4 space-y-0.5 text-ink">
                                @foreach (($pendingServiceSync['keep_custom'] ?? []) as $kc)
                                    <li>{{ $kc['title'] ?? '' }} <span class="text-muted">(Enquiry Custom)</span></li>
                                @endforeach
                                @foreach (($pendingServiceSync['keep_customized_matched'] ?? []) as $km)
                                    <li>{{ $km['title'] ?? '' }} <span class="text-muted">(Applicable to new service)</span></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                @if ($canEdit)
                    <form method="post" action="{{ route($portal.'.enquiries.client-info-pdf.reconcile', $enquiry) }}" class="rounded border border-amber-200 bg-white p-2.5 flex flex-wrap items-center justify-between gap-3">
                        @csrf
                        <div class="space-y-1.5">
                            <div class="flex flex-wrap items-center gap-4 text-ink">
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" name="at_risk_strategy" value="keep_as_custom" checked class="text-forest-700">
                                    <span>Convert customized previous-service items to <strong>Enquiry Custom</strong></span>
                                </label>
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" name="at_risk_strategy" value="remove_customized" class="text-forest-700">
                                    <span>Remove incompatible customized items</span>
                                </label>
                            </div>
                            <label class="inline-flex items-center gap-1.5 text-ink cursor-pointer">
                                <input type="checkbox" name="confirm_reconcile" value="1" required class="rounded border-line text-forest-700">
                                <span class="font-medium">Confirm checklist reconciliation for the new service</span>
                            </label>
                        </div>
                        <x-ui.button size="sm" type="submit">Reconcile Checklist</x-ui.button>
                    </form>
                @endif
            </div>
        @endif

        {{-- Explicit Master Template Apply / Reapply Control --}}
        @if ($canEdit && $clientInfoTemplates->isNotEmpty())
            <form method="post" action="{{ route($portal.'.enquiries.client-info-pdf.apply', $enquiry) }}" class="rounded border border-line bg-canvas/40 p-3 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center text-xs">
                @csrf
                <div class="flex flex-wrap items-center gap-3">
                    <label for="apply-tpl-id" class="font-medium text-ink">Master Template:</label>
                    <select id="apply-tpl-id" name="template_id" class="rounded border border-line bg-white px-2.5 py-1.5 text-xs text-ink" required>
                        @foreach ($clientInfoTemplates as $tpl)
                            <option value="{{ $tpl->id }}" @selected((int) $doc->client_info_template_id === (int) $tpl->id)>
                                {{ $tpl->name }} ({{ $tpl->currentRevision?->label() }})
                            </option>
                        @endforeach
                    </select>
                    <label class="inline-flex items-center gap-1.5 text-ink cursor-pointer">
                        <input type="checkbox" name="preserve_custom_notes" value="1" checked class="rounded border-line text-forest-700">
                        <span>Preserve custom annexures &amp; notes</span>
                    </label>
                    <label class="inline-flex items-center gap-1.5 text-ink cursor-pointer">
                        <input type="checkbox" name="confirm_reapply" value="1" required class="rounded border-line text-forest-700">
                        <span>Confirm replace template sections</span>
                    </label>
                </div>
                <x-ui.button size="sm" variant="secondary" type="submit">Apply Template</x-ui.button>
            </form>
        @endif
    </x-ui.card>

    {{-- 2. Editable Enquiry Working Copy Form --}}
    @if ($canEdit)
        <script type="application/json" id="enquiry-client-info-config">{!! json_encode($enquiryBuilderConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>

        <form
            id="enquiry-client-info-form"
            method="post"
            action="{{ route($portal.'.enquiries.client-info-pdf.update', $enquiry) }}"
            class="space-y-4"
            x-data="enquiryClientInfoEditor()"
            @input="markDirty()"
            @change="markDirty()"
        >
            @csrf
            @method('PUT')
            <input type="hidden" name="_form" value="client_info_pdf">

            @if ($errors->any() && old('_form') === 'client_info_pdf')
                <x-ui.card class="border-red-300 bg-red-50 p-3.5 text-sm text-red-800">
                    <p class="font-semibold mb-1">Please review the highlighted issues before saving:</p>
                    <ul class="list-disc pl-5 space-y-0.5 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif

            {{-- Context & Capital Investment Card --}}
            <x-ui.card class="p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2">
                    <h3 class="text-sm font-semibold text-ink">Document Context &amp; Capital Investment</h3>
                    <span x-show="dirty" x-cloak class="inline-flex items-center rounded bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 border border-amber-200">
                        {{ __('ui.client_info_templates.unsaved_changes') }}
                    </span>
                    <span x-show="!dirty" class="inline-flex items-center rounded bg-stone-100 px-2 py-0.5 text-xs text-muted">
                        {{ __('ui.client_info_templates.up_to_date') }}
                    </span>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <x-ui.input id="ci-app-type" name="application_type" label="Application Type" :value="old('application_type', $doc->application_type)" placeholder="e.g. C to E" />
                    <x-ui.input id="ci-activity" name="project_activity" label="Project Activity" :value="old('project_activity', $doc->project_activity)" placeholder="e.g. CI Casting" />
                    <x-ui.input id="ci-location" name="location_type" label="Location Type" :value="old('location_type', $doc->location_type)" placeholder="e.g. MIDC Plot" />
                    <x-ui.input id="ci-investment" name="capital_investment_lakhs" type="number" step="0.01" min="0" label="CA Investment (Lakhs)" :value="old('capital_investment_lakhs', $doc->capital_investment_lakhs)" placeholder="Optional" />
                    <x-ui.input id="ci-subtitle" name="header_subtitle" label="Subtitle Banner" :value="old('header_subtitle', $doc->header_subtitle)" placeholder="Optional PDF header banner" />
                </div>

                @if (filled($doc->capital_investment_lakhs) && ! empty($initialBands))
                    <div class="text-xs">
                        @if (($clientInfoInvestmentResolution['status'] ?? '') === 'matched')
                            <span class="font-semibold text-emerald-700">
                                Matched Legacy Govt Fee Slab: {{ $clientInfoInvestmentResolution['matched_band']['label'] }} ({{ \App\Support\Money::inr($clientInfoInvestmentResolution['amount']) }})
                            </span>
                        @else
                            <span class="font-semibold text-amber-800">
                                Investment ₹{{ $doc->capital_investment_lakhs }} Lakhs does not match a single configured legacy slab — fee requires confirmation.
                            </span>
                        @endif
                    </div>
                @endif
            </x-ui.card>

            {{-- 3. Shared Document Checklist Editor --}}
            @include('client-info-templates.partials._document_checklist_editor', [
                'checklistTitle' => 'Document Checklist (Enquiry Working Copy)',
                'editableChecklist' => true,
            ])

            {{-- 4. Shared Flexible Annexures & Content Blocks Editor --}}
            @include('client-info-templates.partials._flexible_annexures_editor', [
                'annexuresTitle' => 'Annexures & Content (Enquiry Working Copy)',
                'isEnquiryMode' => true,
            ])

            {{-- Optional Legacy Fee Bands Panel (Rendered ONLY when existing R1/legacy bands exist) --}}
            @if (! empty($initialBands))
                <x-ui.card class="p-4 space-y-3" x-show="feeBands.length > 0">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2">
                        <div>
                            <button type="button" @click="showLegacyFees = !showLegacyFees" class="inline-flex items-center gap-1.5 text-sm font-semibold text-ink hover:text-forest-800">
                                <span x-text="showLegacyFees ? '▼' : '▶'" class="text-[10px]"></span>
                                <span>Legacy Investment Fee Slabs (Backward Compatibility)</span>
                            </button>
                            <p class="text-xs text-muted">Preserved from earlier revision for automatic CA Investment slab calculation. Expand to edit or clear.</p>
                        </div>
                        <button type="button" @click="addBand()" class="text-xs font-medium text-forest-800 hover:underline">+ Add Legacy Fee Row</button>
                    </div>

                    {{-- Always keep inputs mounted for form save --}}
                    <div x-show="showLegacyFees" x-cloak class="space-y-3">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-ui.input id="ci-fee-title" name="fee_structure_title" label="Legacy Fee Heading" :value="old('fee_structure_title', $feeStructure['title'] ?? 'MPCB INDUSTRIES FEE STRUCTURE')" />
                            <x-ui.input id="ci-fee-subtitle" name="fee_structure_subtitle" label="Legacy Fee Subtitle" :value="old('fee_structure_subtitle', $feeStructure['subtitle'] ?? '')" />
                        </div>
                    </div>

                    <div :class="showLegacyFees ? 'space-y-2' : 'hidden'">
                        <template x-for="(band, i) in feeBands" :key="band._uid">
                            <div class="grid gap-2 md:grid-cols-7 items-end rounded border border-line/70 p-2 bg-canvas/30 text-xs">
                                <div>
                                    <label class="block text-muted mb-1">Type</label>
                                    <select :name="'fee_bands['+i+'][band_type]'" x-model="band.band_type" class="w-full rounded border border-line px-2 py-1.5 bg-white">
                                        <option value="investment_slab">Investment Slab (Govt)</option>
                                        <option value="process_fee">Process Fee</option>
                                        <option value="consultancy_fee">Consultancy Fee</option>
                                    </select>
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-muted mb-1">Label *</label>
                                    <input type="text" :name="'fee_bands['+i+'][label]'" x-model="band.label" class="w-full rounded border border-line px-2 py-1.5">
                                </div>
                                <div x-show="band.band_type === 'investment_slab'">
                                    <label class="block text-muted mb-1">Min Lakhs</label>
                                    <input type="number" step="0.01" min="0" :name="'fee_bands['+i+'][min_investment_lakhs]'" x-model="band.min_investment_lakhs" class="w-full rounded border border-line px-2 py-1.5">
                                    <label class="inline-flex items-center gap-1 mt-1"><input type="checkbox" :name="'fee_bands['+i+'][min_inclusive]'" value="1" x-model="band.min_inclusive"> Inclusive</label>
                                </div>
                                <div x-show="band.band_type === 'investment_slab'">
                                    <label class="block text-muted mb-1">Max Lakhs</label>
                                    <input type="number" step="0.01" min="0" :name="'fee_bands['+i+'][max_investment_lakhs]'" x-model="band.max_investment_lakhs" class="w-full rounded border border-line px-2 py-1.5">
                                    <label class="inline-flex items-center gap-1 mt-1"><input type="checkbox" :name="'fee_bands['+i+'][max_inclusive]'" value="1" x-model="band.max_inclusive"> Inclusive</label>
                                </div>
                                <div>
                                    <label class="block text-muted mb-1">Amount (INR) *</label>
                                    <input type="number" step="0.01" min="0" :name="'fee_bands['+i+'][amount]'" x-model="band.amount" class="w-full rounded border border-line px-2 py-1.5">
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <input type="text" :name="'fee_bands['+i+'][term_label]'" x-model="band.term_label" placeholder="Term" class="w-full rounded border border-line px-2 py-1.5">
                                    <button type="button" @click="removeBand(i)" class="text-red-700 hover:underline shrink-0">Remove</button>
                                </div>
                            </div>
                        </template>

                        <div>
                            <label class="mb-1 block text-xs font-medium text-ink">Legacy Consultancy &amp; Fee Note</label>
                            <textarea name="fee_structure_note" rows="2" class="w-full rounded-md border border-line px-3 py-2 text-xs">{{ old('fee_structure_note', $feeStructure['closing_note'] ?? '') }}</textarea>
                        </div>
                    </div>
                </x-ui.card>
            @endif

            {{-- Embedded Unsaved Draft PDF Preview Container --}}
            <div x-show="previewLoading" x-cloak class="rounded border border-forest-200 bg-forest-50 px-3 py-2 text-xs text-forest-900">
                Rendering DomPDF preview from your current unsaved working copy...
            </div>
            <x-ui.card x-show="pdfLoaded" x-cloak class="overflow-hidden border-line">
                <div class="flex items-center justify-between border-b border-line bg-canvas px-4 py-2 text-xs">
                    <span class="font-semibold text-ink">Unsaved Draft PDF Preview</span>
                    <button type="button" @click="pdfLoaded = false" class="text-muted hover:text-ink">Close Preview</button>
                </div>
                <iframe
                    name="enq-draft-pdf-frame"
                    @load="previewLoading = false"
                    class="w-full h-[620px] bg-white"
                    title="Enquiry Draft Client Information PDF Preview"
                ></iframe>
            </x-ui.card>

            {{-- Form Action Bar --}}
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line bg-white px-4 py-3">
                <div class="text-xs text-muted">
                    <span x-show="dirty" x-cloak class="font-medium text-amber-800">{{ __('ui.client_info_templates.unsaved_changes') }} — preview or save before leaving.</span>
                    <span x-show="!dirty">Edits only affect this enquiry ({{ $enquiry->displayIdentifier() }}), never the master template.</span>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button type="button" size="sm" variant="secondary" @click="triggerDraftPreview(true)">
                        Open Draft PDF in Tab
                    </x-ui.button>
                    <x-ui.button type="button" size="sm" variant="secondary" @click="triggerDraftPreview(false)">
                        Preview Draft PDF
                    </x-ui.button>
                    <x-ui.button type="button" size="sm" @click="submitSave()">
                        Save Working Copy
                    </x-ui.button>
                </div>
            </div>
        </form>

        @include('client-info-templates.partials._builder_scripts')
        <script>
            (function () {
                function registerEnquiryClientInfoEditor() {
                    if (!window.Alpine || window.__pmEnquiryClientInfoRegistered) return;
                    window.__pmEnquiryClientInfoRegistered = true;

                    window.Alpine.data('enquiryClientInfoEditor', function () {
                        const configEl = document.getElementById('enquiry-client-info-config');
                        const cfg = configEl ? JSON.parse(configEl.textContent) : {};
                        const shared = window.createClientInfoContentState(cfg);

                        return Object.assign(shared, {
                            previewDraftUrl: cfg.previewDraftUrl || '',
                            feeBands: cfg.feeBands || [],
                            showLegacyFees: false,
                            pdfLoaded: false,
                            previewLoading: false,

                            init() {
                                this.initBeforeUnload();
                            },
                            addBand() {
                                this.feeBands.push({
                                    _uid: this.nextUid('eband'),
                                    band_type: 'investment_slab',
                                    label: '',
                                    min_investment_lakhs: '',
                                    min_inclusive: false,
                                    max_investment_lakhs: '',
                                    max_inclusive: true,
                                    term_label: '1 Terms for 5 Yrs',
                                    amount: ''
                                });
                                this.showLegacyFees = true;
                                this.dirty = true;
                            },
                            removeBand(i) {
                                this.feeBands.splice(i, 1);
                                this.dirty = true;
                            },
                            triggerDraftPreview(openInNewTab) {
                                if (!openInNewTab) {
                                    this.pdfLoaded = true;
                                    this.previewLoading = true;
                                }
                                this.$nextTick(() => {
                                    this.submitDraftToTarget(
                                        'enquiry-client-info-form',
                                        this.previewDraftUrl,
                                        openInNewTab ? '_blank' : 'enq-draft-pdf-frame'
                                    );
                                });
                            },
                            submitSave() {
                                const form = document.getElementById('enquiry-client-info-form');
                                if (!form) return;
                                this.submitting = true;
                                form.submit();
                            }
                        });
                    });
                }

                if (window.Alpine) {
                    registerEnquiryClientInfoEditor();
                } else {
                    document.addEventListener('alpine:init', registerEnquiryClientInfoEditor);
                }
            })();
        </script>
    @endif

    {{-- 5. Immutable Generated PDF Version History --}}
    <x-ui.card class="p-4">
        <h3 class="text-sm font-semibold text-ink border-b border-line pb-2 mb-3">Generated PDF Versions (Immutable Snapshots)</h3>
        @if ($doc->versions->isEmpty())
            <p class="text-sm text-muted">No Client Information PDF has been downloaded/generated yet.</p>
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-3 py-2 font-medium">Ver</th>
                    <th class="px-3 py-2 font-medium">File ID</th>
                    <th class="px-3 py-2 font-medium">Template Origin</th>
                    <th class="px-3 py-2 font-medium">Generated By</th>
                    <th class="px-3 py-2 font-medium">Generated At</th>
                    <th class="px-3 py-2 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($doc->versions as $ver)
                    <tr>
                        <td class="px-3 py-2 font-mono font-semibold">v{{ $ver->version_number }}</td>
                        <td class="px-3 py-2 font-mono text-xs">{{ $ver->file_code }}</td>
                        <td class="px-3 py-2 text-xs">
                            {{ $ver->template_name ?: 'Custom / Unlinked' }}
                            @if ($ver->template_revision_number)
                                <span class="text-muted">(R{{ $ver->template_revision_number }})</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs">{{ $ver->generator?->name ?? 'System' }}</td>
                        <td class="px-3 py-2 text-xs whitespace-nowrap text-muted">{{ $ver->generated_at?->format('d-m-Y H:i') }}</td>
                        <td class="px-3 py-2 text-right">
                            <a href="{{ route($portal.'.enquiries.client-info-pdf.versions.download', [$enquiry, $ver]) }}" class="text-xs font-medium text-forest-800 hover:underline">
                                {{ __('filing.download') }}
                            </a>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>
</div>
