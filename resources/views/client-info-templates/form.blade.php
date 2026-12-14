@php
    $portal = auth()->user()->portal->value;
    $editing = $template->exists;

    $docSection = collect($sections)->firstWhere('section_key', 'annexure_a_documents');
    $legacyDocItems = collect($docSection['content_json']['document_items'] ?? [])
        ->filter(fn ($item) => is_array($item) && ($item['source_type'] ?? 'legacy') !== 'service_document' && trim((string) ($item['title'] ?? '')) !== '')
        ->values()
        ->map(fn ($item, $idx) => [
            '_uid' => 'ldoc-'.$idx,
            'title' => (string) ($item['title'] ?? ''),
            'note' => (string) ($item['note'] ?? ''),
            'is_required' => (bool) ($item['is_required'] ?? true),
        ])
        ->all();

    $normalizer = app(\App\Services\ClientInfo\ClientInfoBlockNormalizer::class);

    $otherSectionsSource = collect($sections)
        ->reject(fn ($s) => ($s['section_key'] ?? '') === 'annexure_a_documents')
        ->values();

    $initialSections = old('sections');
    if ($initialSections === null) {
        $initialSections = $otherSectionsSource->map(function ($s, $idx) use ($normalizer) {
            $content = $s['content_json'] ?? [];
            $blocks = $content['blocks'] ?? $normalizer->blocksFromSectionContent($content, $s['subheading'] ?? null);

            return [
                '_uid' => 'sec-'.$idx,
                'section_key' => (string) ($s['section_key'] ?? 'annexure_'.($idx + 1)),
                'annexure_label' => (string) ($s['annexure_label'] ?? ''),
                'section_type' => (string) ($s['section_type'] ?? 'flexible_annexure'),
                'heading' => (string) ($s['heading'] ?? ''),
                'subheading' => (string) ($s['subheading'] ?? ''),
                'blocks' => $normalizer->wrapBlocksForUi($blocks, 's'.$idx),
                'is_optional' => (bool) ($s['is_optional'] ?? false),
                'is_custom' => (bool) ($s['is_custom'] ?? (($s['section_type'] ?? '') === 'custom')),
                'is_visible' => (bool) ($s['is_visible'] ?? true),
                'display_order' => (int) ($s['display_order'] ?? ($idx + 2)),
            ];
        })->all();
    } else {
        $initialSections = collect($initialSections)->values()->map(function ($s, $idx) use ($normalizer) {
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
                '_uid' => 'sec-'.$idx,
                'section_key' => (string) ($s['section_key'] ?? 'annexure_'.($idx + 1)),
                'annexure_label' => (string) ($s['annexure_label'] ?? ''),
                'section_type' => (string) ($s['section_type'] ?? 'flexible_annexure'),
                'heading' => (string) ($s['heading'] ?? ''),
                'subheading' => (string) ($s['subheading'] ?? ''),
                'blocks' => $normalizer->wrapBlocksForUi($blocks, 's'.$idx),
                'is_optional' => filter_var($s['is_optional'] ?? false, FILTER_VALIDATE_BOOL),
                'is_custom' => filter_var($s['is_custom'] ?? false, FILTER_VALIDATE_BOOL),
                'is_visible' => filter_var($s['is_visible'] ?? true, FILTER_VALIDATE_BOOL),
                'display_order' => (int) ($s['display_order'] ?? ($idx + 2)),
            ];
        })->all();
    }

    $initialStep = 'basic';
    if ($errors->any()) {
        foreach ($errors->keys() as $k) {
            if (str_starts_with($k, 'document_')) {
                $initialStep = 'documents';
                break;
            }
            if (str_starts_with($k, 'sections')) {
                $initialStep = 'sections';
                break;
            }
        }
    }

    $servicesLookup = $services->mapWithKeys(fn ($s) => [(string) $s->id => $s->code.' — '.$s->name])->all();
    $companyPreview = config('company', []);

    $defaultDocLabel = ($docSection && array_key_exists('annexure_label', $docSection))
        ? ($docSection['annexure_label'] ?? '')
        : 'Annexure - A';

    $manageServiceUrlTemplate = auth()->user()->hasPermission('services.manage')
        ? str_replace('999999', '__SERVICE_ID__', route($portal.'.services.edit', ['service' => 999999]))
        : '';

    $builderConfig = [
        'editing' => $editing,
        'initialStep' => $initialStep,
        'steps' => [
            ['key' => 'basic', 'label' => __('ui.client_info_templates.steps.basic')],
            ['key' => 'documents', 'label' => __('ui.client_info_templates.steps.documents')],
            ['key' => 'sections', 'label' => __('ui.client_info_templates.steps.sections')],
            ['key' => 'preview', 'label' => __('ui.client_info_templates.steps.preview')],
        ],
        'dirty' => (bool) old('_token'),
        'showAdvanced' => filled(old('header_subtitle', $revision?->header_subtitle))
            || filled(old('fee_schedule_id', $revision?->fee_schedule_id))
            || filled(old('change_notes')),
        'previewUrl' => route($portal.'.client-info-templates.preview'),
        'basic' => [
            'code' => (string) old('code', $template->code ?? ''),
            'name' => (string) old('name', $template->name ?? ''),
            'service_id' => (string) old('service_id', $template->service_id ?? ''),
            'application_type' => (string) old('application_type', $template->application_type ?? ''),
            'project_activity' => (string) old('project_activity', $template->project_activity ?? ''),
            'location_type' => (string) old('location_type', $template->location_type ?? ''),
            'header_subtitle' => (string) old('header_subtitle', $revision?->header_subtitle ?? ''),
        ],
        'servicesMap' => $servicesLookup,
        'serviceDocumentsMap' => $serviceDocumentsMap ?? [],
        'initialServiceId' => $template->service_id ? (string) $template->service_id : '',
        'manageServiceUrlTemplate' => $manageServiceUrlTemplate,
        'docListLabel' => (string) old('document_list_label', $defaultDocLabel),
        'docListTitle' => (string) old('document_list_title', $revision?->document_list_title ?? '*MPCB INDUSTRY DOCUMENT LIST*'),
        'docListNote' => (string) old('document_list_note', $revision?->document_list_note ?? ''),
        'legacyDocItems' => $legacyDocItems,
        'sections' => $initialSections,
    ];
@endphp

@extends('layouts.app')

@section('title', $editing ? __('ui.client_info_templates.builder_title_edit', ['name' => $template->code]) : __('ui.client_info_templates.builder_title_create'))

@section('content')
    <nav class="mb-3 text-sm text-muted">
        <a href="{{ route($portal.'.client-info-templates.index') }}" class="text-forest-800 hover:underline">{{ __('ui.nav.items.client_info_templates') }}</a>
        <span class="px-1">/</span>
        <span>{{ $editing ? $template->code : 'Create' }}</span>
    </nav>

    <x-ui.page-header
        class="!mb-4"
        :title="$editing ? __('ui.client_info_templates.builder_title_edit', ['name' => $template->name]) : __('ui.client_info_templates.builder_title_create')"
        :description="$editing ? __('ui.client_info_templates.builder_desc_edit') : __('ui.client_info_templates.builder_desc_create')"
    >
        <x-slot:actions>
            @if ($editing)
                <span class="rounded border border-line bg-canvas px-2.5 py-1 font-mono text-xs text-ink">
                    {{ __('ui.client_info_templates.template_code') }}: <strong>{{ $template->code }}</strong>
                </span>
                <span class="rounded border border-forest-700/25 bg-forest-50 px-2.5 py-1 font-mono text-xs font-semibold text-forest-900">
                    {{ __('ui.client_info_templates.current_revision') }}: {{ $revision?->label() ?? 'R1' }}
                </span>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <script type="application/json" id="client-info-template-builder-config">{!! json_encode($builderConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>

    <form
        id="template-builder-form"
        method="post"
        action="{{ $editing ? route($portal.'.client-info-templates.update', $template) : route($portal.'.client-info-templates.store') }}"
        class="pb-28 space-y-4"
        x-data="clientInfoTemplateBuilder()"
        @input="markDirty()"
        @change="markDirty()"
    >
        @csrf
        @if ($editing) @method('PUT') @endif

        @if ($errors->any())
            <x-ui.card class="border-red-300 bg-red-50 p-3.5 text-sm text-red-800">
                <p class="font-semibold mb-1">Please review the highlighted validation issues before publishing:</p>
                <ul class="list-disc pl-5 space-y-0.5 text-xs">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif

        {{-- GUIDED 4-STEP HEADER & PROGRESS INDICATOR --}}
        <x-ui.card class="p-3">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5 text-xs">
                <div class="flex items-center gap-2">
                    <span class="font-semibold text-ink" x-text="'Step ' + (stepIndex + 1) + ' of ' + steps.length"></span>
                    <span class="text-muted">·</span>
                    <span x-show="dirty" x-cloak class="inline-flex items-center gap-1 rounded bg-amber-50 px-2 py-0.5 font-medium text-amber-800 border border-amber-200">
                        {{ __('ui.client_info_templates.unsaved_changes') }}
                    </span>
                    <span x-show="!dirty" class="inline-flex items-center gap-1 rounded bg-stone-100 px-2 py-0.5 text-muted">
                        {{ __('ui.client_info_templates.up_to_date') }}
                    </span>
                </div>
                <div class="hidden sm:block w-44 h-1.5 rounded-full bg-stone-200 overflow-hidden">
                    <div class="h-full bg-forest-700 transition-all duration-200" :style="'width: ' + (((stepIndex + 1) / steps.length) * 100) + '%'"></div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-4" role="tablist">
                <template x-for="(s, idx) in steps" :key="s.key">
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="step === s.key ? 'true' : 'false'"
                        @click="goStep(s.key)"
                        class="flex items-center gap-2 rounded-md border px-2.5 py-2 text-left text-xs transition-colors"
                        :class="step === s.key
                            ? 'border-forest-700 bg-forest-50 text-forest-900 font-semibold shadow-2xs ring-1 ring-forest-700/20'
                            : 'border-line bg-white text-muted hover:bg-canvas hover:text-ink'"
                    >
                        <span
                            class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold"
                            :class="step === s.key
                                ? 'bg-forest-800 text-white'
                                : (stepComplete(s.key) ? 'bg-emerald-100 text-emerald-800' : 'bg-stone-200 text-stone-700')"
                            x-text="stepComplete(s.key) && step !== s.key ? '✓' : (idx + 1)"
                        ></span>
                        <span class="truncate" x-text="s.label"></span>
                    </button>
                </template>
            </div>
        </x-ui.card>

        {{-- STEP 1: BASIC DETAILS --}}
        <div x-show="step === 'basic'" class="space-y-4">
            <x-ui.card class="p-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2.5">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">1. {{ __('ui.client_info_templates.steps.basic') }}</h2>
                        <p class="text-xs text-muted">Name the template and specify which MPCB service and unit criteria it applies to.</p>
                    </div>
                    @if ($editing)
                        <div class="flex items-center gap-2 text-xs font-mono">
                            <span class="rounded bg-canvas px-2 py-0.5 border border-line text-ink">{{ $template->code }}</span>
                            <span class="rounded bg-forest-50 px-2 py-0.5 border border-forest-200 text-forest-900">{{ $revision?->label() ?? 'R1' }}</span>
                        </div>
                    @endif
                </div>

                <div class="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-3">
                    @unless ($editing)
                        <x-ui.input
                            id="tpl-code"
                            name="code"
                            :label="__('ui.client_info_templates.template_code')"
                            required
                            x-model="basic.code"
                            placeholder="MPCB-CTE-EXP"
                            hint="Unique short identifier (uppercase letters, numbers, hyphens)."
                            :error="$errors->first('code')"
                            class="font-mono"
                        />
                    @endunless

                    <x-ui.input
                        id="tpl-name"
                        name="name"
                        label="Template Name"
                        required
                        x-model="basic.name"
                        placeholder="e.g. MPCB C to E — CI Casting"
                        hint="Clear title staff will see when selecting a template."
                        :error="$errors->first('name')"
                    />

                    <div>
                        <label for="tpl-service-id" class="mb-1.5 block text-sm font-medium text-ink">
                            {{ __('ui.enquiries.service') }} <span class="text-red-700">*</span>
                        </label>
                        <select id="tpl-service-id" name="service_id" x-model="basic.service_id" class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('service_id') ? 'border-red-700' : 'border-line' }}">
                            <option value="">-- Select Service --</option>
                            @foreach ($services as $srv)
                                <option value="{{ $srv->id }}">{{ $srv->code }} — {{ $srv->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1.5 text-xs text-muted">Enquiries only match templates belonging to their selected service.</p>
                        @error('service_id')
                            <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-ui.input
                        id="tpl-app-type"
                        name="application_type"
                        label="Application Type"
                        x-model="basic.application_type"
                        placeholder="e.g. C to E, C to O, Renewal"
                        hint="Optional. Matches enquiries with the same application stage."
                        :error="$errors->first('application_type')"
                    />

                    <x-ui.input
                        id="tpl-activity"
                        name="project_activity"
                        label="Project Activity"
                        x-model="basic.project_activity"
                        placeholder="e.g. CI Casting, Hospital"
                        hint="Optional. Leave blank to cover all activities under this service."
                        :error="$errors->first('project_activity')"
                    />

                    <x-ui.input
                        id="tpl-location"
                        name="location_type"
                        label="Location Type"
                        x-model="basic.location_type"
                        placeholder="e.g. MIDC Plot, Non-MIDC"
                        hint="Optional. Use when document rules differ by plot location."
                        :error="$errors->first('location_type')"
                    />

                    <x-ui.select id="tpl-category" name="industry_category" label="Industry Category" :error="$errors->first('industry_category')">
                        <option value="">All Categories</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat }}" @selected(old('industry_category', $template->industry_category) === $cat)>{{ __('ui.units.categories.'.$cat) }}</option>
                        @endforeach
                    </x-ui.select>

                    <x-ui.select id="tpl-status" name="status" label="{{ __('ui.status.label') }}" required :error="$errors->first('status')">
                        @foreach (\App\Enums\RecordStatus::cases() as $opt)
                            <option value="{{ $opt->value }}" @selected(old('status', $template->status?->value ?? 'active') === $opt->value)>{{ $opt->label() }}</option>
                        @endforeach
                    </x-ui.select>

                    <div class="flex items-start pt-7">
                        <label class="inline-flex items-start gap-2 text-sm text-ink cursor-pointer">
                            <input type="checkbox" name="is_default" value="1" @checked(old('is_default', $template->is_default)) class="mt-0.5 rounded border-line text-forest-700">
                            <span>
                                <span class="font-medium block">Default template for this service</span>
                                <span class="text-xs text-muted block">Used when no more specific activity/location template matches.</span>
                            </span>
                        </label>
                    </div>
                </div>

                {{-- Collapsible Advanced Settings --}}
                <div class="border-t border-line pt-3">
                    <button type="button" @click="showAdvanced = !showAdvanced" class="inline-flex items-center gap-1.5 text-xs font-semibold text-forest-800 hover:underline">
                        <span x-text="showAdvanced ? '▼' : '▶'" class="text-[10px]"></span>
                        <span>{{ __('ui.client_info_templates.advanced_settings') }}</span>
                    </button>

                    <div x-show="showAdvanced" x-cloak class="mt-3 grid gap-3.5 sm:grid-cols-2 lg:grid-cols-3 rounded-md border border-line bg-canvas/40 p-3.5">
                        <x-ui.input
                            id="tpl-subtitle"
                            name="header_subtitle"
                            label="PDF Header Subtitle Banner"
                            x-model="basic.header_subtitle"
                            placeholder="(PROJECT ACTIVITY – ...) (Application – ...)"
                            hint="Appears directly under the company header in generated PDFs."
                            :error="$errors->first('header_subtitle')"
                        />
                        <x-ui.select id="tpl-fee-schedule" name="fee_schedule_id" label="Linked Service Fee Schedule (Optional)" :error="$errors->first('fee_schedule_id')">
                            <option value="">Auto-resolve active schedule on enquiry date</option>
                            @foreach ($feeSchedules as $fs)
                                <option value="{{ $fs->id }}" @selected((string) old('fee_schedule_id', $revision?->fee_schedule_id) === (string) $fs->id)>
                                    {{ $fs->service?->code }} · Govt ₹{{ $fs->government_fee }} / Cons ₹{{ $fs->consultancy_fee }} ({{ $fs->effective_from?->format('d-m-Y') }})
                                </option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.input
                            id="tpl-change-notes"
                            name="change_notes"
                            label="Revision Change Notes"
                            :value="old('change_notes')"
                            placeholder="Summary of changes for this revision"
                            hint="Recorded in revision history for audit clarity."
                            :error="$errors->first('change_notes')"
                        />
                    </div>
                </div>
            </x-ui.card>
        </div>

        {{-- STEP 2: SHARED DOCUMENT CHECKLIST BUILDER --}}
        <div x-show="step === 'documents'" x-cloak class="space-y-4">
            @include('client-info-templates.partials._document_checklist_editor', [
                'checklistTitle' => '2. '.__('ui.client_info_templates.steps.documents'),
            ])
        </div>

        {{-- STEP 3: SHARED FLEXIBLE ANNEXURES & CONTENT BLOCKS --}}
        <div x-show="step === 'sections'" x-cloak class="space-y-4">
            @include('client-info-templates.partials._flexible_annexures_editor', [
                'annexuresTitle' => '3. '.__('ui.client_info_templates.steps.sections'),
                'isEnquiryMode' => false,
            ])
        </div>

        {{-- STEP 4: LIVE UNSAVED PDF PREVIEW --}}
        <div x-show="step === 'preview'" x-cloak class="space-y-4">
            <x-ui.card class="p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2.5">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">4. {{ __('ui.client_info_templates.steps.preview') }}</h2>
                        <p class="text-xs text-muted">Preview reflects your current unsaved edits without publishing an immutable revision.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <x-ui.button type="button" size="sm" variant="secondary" @click="goStep('sections')">{{ __('ui.client_info_templates.back_to_edit') }}</x-ui.button>
                        <x-ui.button type="button" size="sm" variant="secondary" @click="triggerPdfPreview(false, true)">Open Draft PDF in Tab</x-ui.button>
                        <x-ui.button type="button" size="sm" @click="triggerPdfPreview(false, false)">Render DomPDF Preview</x-ui.button>
                    </div>
                </div>

                <div x-show="previewLoading" x-cloak class="rounded border border-forest-200 bg-forest-50 px-3 py-2 text-xs text-forest-900">
                    Rendering multi-page DomPDF preview from your current edits...
                </div>

                <div x-show="pdfLoaded" x-cloak class="rounded border border-line bg-stone-100 overflow-hidden">
                    <iframe
                        name="tpl-draft-pdf-frame"
                        @load="previewLoading = false"
                        class="w-full h-[640px] bg-white"
                        title="Template PDF Preview"
                    ></iframe>
                </div>

                {{-- Instant Interactive Unsaved State Sheet Preview --}}
                <div class="rounded border border-stone-400 bg-white p-5 space-y-4 text-xs shadow-2xs">
                    <div class="border border-stone-800 p-3 text-center space-y-1">
                        <div class="text-base font-bold text-forest-900">{{ $companyPreview['client_info']['brand_title'] ?? ($companyPreview['legal_name'] ?? 'PARYAVARN MITRA') }}</div>
                        <div class="text-[11px] text-muted">{{ $companyPreview['client_info']['registered_address'] ?? ($companyPreview['address'] ?? '') }}</div>
                        <div class="text-[11px] font-semibold text-forest-800">
                            <span x-text="servicesMap[basic.service_id] || 'Select a Service'"></span>
                            <span x-show="basic.header_subtitle" x-text="' · ' + basic.header_subtitle"></span>
                        </div>
                    </div>

                    <div x-show="displayedChecklistItems().length > 0 || (docListNote || '').trim() !== ''" class="border border-stone-800 p-3 space-y-2">
                        <div class="flex items-center justify-between border-b border-line pb-1">
                            <span class="bg-amber-200 px-1.5 py-0.5 font-bold underline" x-text="docListTitle"></span>
                            <span x-show="docListLabel" class="border border-stone-700 px-1.5 py-0.5 text-[10px] font-bold" x-text="docListLabel"></span>
                        </div>
                        <ol class="space-y-1">
                            <template x-for="(doc, di) in displayedChecklistItems()" :key="doc._uid || ('pv-sdoc-' + (doc.service_document_id || di))">
                                <li class="grid grid-cols-[1.6rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                    <span class="font-mono font-semibold text-muted tabular-nums text-right" x-text="(di + 1) + '.'"></span>
                                    <div>
                                        <span class="font-medium" x-text="doc.title"></span>
                                        <div x-show="doc.note" class="text-muted" x-text="doc.note"></div>
                                    </div>
                                </li>
                            </template>
                        </ol>
                        <p x-show="docListNote" class="border-t border-dashed border-line pt-1.5 text-muted whitespace-pre-line" x-text="docListNote"></p>
                    </div>

                    <template x-for="sec in sections.filter(s => s.is_visible)" :key="sec._uid">
                        <div class="border border-stone-800 p-3 space-y-2">
                            <div class="flex items-center justify-between border-b border-line pb-1">
                                <div>
                                    <span class="bg-amber-200 px-1.5 py-0.5 font-bold" x-text="sec.heading"></span>
                                    <div x-show="sec.subheading" class="text-[11px] text-muted mt-0.5" x-text="sec.subheading"></div>
                                </div>
                                <span x-show="sec.annexure_label" class="border border-stone-700 px-1.5 py-0.5 text-[10px] font-bold" x-text="sec.annexure_label"></span>
                            </div>

                            <template x-for="blk in (sec.blocks || [])" :key="blk._uid">
                                <div>
                                    <template x-if="blk.type === 'heading'">
                                        <div :class="blk.level === 'heading' ? 'font-bold text-sm text-ink' : 'font-semibold text-xs text-forest-900 border-b border-line pb-0.5'" x-text="blk.text"></div>
                                    </template>
                                    <template x-if="blk.type === 'paragraph'">
                                        <p class="whitespace-pre-line" x-text="blk.text"></p>
                                    </template>
                                    <template x-if="blk.type === 'notes'">
                                        <div class="rounded border border-amber-200 bg-amber-50 p-2">
                                            <div x-show="blk.title" class="font-semibold text-amber-900" x-text="blk.title"></div>
                                            <p class="whitespace-pre-line text-amber-950" x-text="blk.text"></p>
                                        </div>
                                    </template>
                                    <template x-if="blk.type === 'bullet_list'">
                                        <ul class="space-y-0.5">
                                            <template x-for="it in (blk.items || []).filter(x => (x.text || '').trim() !== '')" :key="it._uid">
                                                <li class="grid grid-cols-[1rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                    <span class="text-center text-muted">&bull;</span>
                                                    <span class="whitespace-pre-line" x-text="it.text"></span>
                                                </li>
                                            </template>
                                        </ul>
                                    </template>
                                    <template x-if="blk.type === 'numbered_list'">
                                        <ol class="space-y-0.5">
                                            <template x-for="(it, ni) in (blk.items || []).filter(x => (x.text || '').trim() !== '')" :key="it._uid">
                                                <li class="grid grid-cols-[1.6rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                    <span class="font-mono text-muted tabular-nums text-right" x-text="(ni + 1) + '.'"></span>
                                                    <span class="whitespace-pre-line" x-text="it.text"></span>
                                                </li>
                                            </template>
                                        </ol>
                                    </template>
                                    <template x-if="blk.type === 'table'">
                                        <div class="space-y-1">
                                            <div x-show="blk.title" class="font-semibold" x-text="blk.title"></div>
                                            <table class="w-full border-collapse border border-line text-left">
                                                <thead class="bg-canvas">
                                                    <tr>
                                                        <template x-for="col in (blk.columns || [])" :key="col._uid">
                                                            <th class="border border-line px-2 py-1 font-semibold" x-text="col.text"></th>
                                                        </template>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <template x-for="row in (blk.rows || [])" :key="row._uid">
                                                        <tr>
                                                            <template x-for="(cell, ci) in (row.cells || [])" :key="row._uid + '-pv-' + ci">
                                                                <td class="border border-line px-2 py-1" x-text="cell"></td>
                                                            </template>
                                                        </tr>
                                                    </template>
                                                </tbody>
                                            </table>
                                        </div>
                                    </template>
                                    <template x-if="blk.type === 'fee_structure'">
                                        <div class="rounded border border-line bg-canvas/30 p-2 space-y-1.5">
                                            <div x-show="blk.title" class="font-bold text-ink" x-text="blk.title"></div>
                                            <div x-show="blk.subtitle" class="inline-block bg-amber-100 px-1.5 py-0.5 font-semibold" x-text="blk.subtitle"></div>
                                            <template x-if="blk.format === 'text'">
                                                <p class="whitespace-pre-line" x-text="blk.text"></p>
                                            </template>
                                            <template x-if="blk.format === 'table'">
                                                <table class="w-full border-collapse border border-line bg-white text-left">
                                                    <thead class="bg-canvas">
                                                        <tr>
                                                            <template x-for="col in (blk.columns || [])" :key="col._uid">
                                                                <th class="border border-line px-2 py-1 font-semibold" x-text="col.text"></th>
                                                            </template>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <template x-for="row in (blk.rows || [])" :key="row._uid">
                                                            <tr>
                                                                <template x-for="(cell, ci) in (row.cells || [])" :key="row._uid + '-fpv-' + ci">
                                                                    <td class="border border-line px-2 py-1" x-text="cell"></td>
                                                                </template>
                                                            </tr>
                                                        </template>
                                                    </tbody>
                                                </table>
                                            </template>
                                            <template x-if="blk.format === 'rows'">
                                                <table class="w-full border-collapse border border-line bg-white text-left">
                                                    <tbody>
                                                        <template x-for="fr in (blk.fee_rows || [])" :key="fr._uid">
                                                            <tr>
                                                                <td class="border border-line px-2 py-1 font-medium" x-text="fr.label"></td>
                                                                <td class="border border-line px-2 py-1 text-muted" x-text="fr.note || '—'"></td>
                                                                <td class="border border-line px-2 py-1 text-right font-semibold" x-text="fr.amount || '—'"></td>
                                                            </tr>
                                                        </template>
                                                    </tbody>
                                                </table>
                                            </template>
                                            <p x-show="blk.note" class="text-muted whitespace-pre-line" x-text="blk.note"></p>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </x-ui.card>
        </div>

        {{-- STICKY BOTTOM ACTION BAR --}}
        <div class="sticky bottom-0 z-20 -mx-4 border-t border-line bg-white/95 px-4 py-3 shadow-[0_-4px_12px_rgba(0,0,0,0.04)] backdrop-blur-xs sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2 text-xs text-muted">
                    <span class="font-medium text-ink" x-text="'Step ' + (stepIndex + 1) + ' of ' + steps.length"></span>
                    <span x-show="dirty" x-cloak class="text-amber-800 font-medium">· {{ __('ui.client_info_templates.unsaved_changes') }}</span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button type="button" size="sm" variant="secondary" @click="prevStep()" x-bind:disabled="stepIndex === 0">
                        &larr; {{ __('ui.client_info_templates.previous') }}
                    </x-ui.button>
                    <x-ui.button type="button" size="sm" variant="secondary" x-show="stepIndex < steps.length - 1" @click="nextStep()">
                        {{ __('ui.client_info_templates.next') }} &rarr;
                    </x-ui.button>
                    <x-ui.button type="button" size="sm" variant="secondary" @click="triggerPdfPreview(true, false)">
                        {{ __('ui.client_info_templates.preview_pdf') }}
                    </x-ui.button>
                    <x-ui.button type="button" size="sm" @click="submitPublish()">
                        {{ $editing ? __('ui.client_info_templates.publish_revision') : __('ui.client_info_templates.create_template') }}
                    </x-ui.button>
                </div>
            </div>
        </div>
    </form>

    @include('client-info-templates.partials._builder_scripts')
    <script>
        (function () {
            function registerTemplateBuilder() {
                if (!window.Alpine || window.__pmTemplateBuilderRegistered) return;
                window.__pmTemplateBuilderRegistered = true;

                window.Alpine.data('clientInfoTemplateBuilder', function () {
                    const configEl = document.getElementById('client-info-template-builder-config');
                    const cfg = configEl ? JSON.parse(configEl.textContent) : {};
                    const shared = window.createClientInfoContentState(cfg);

                    return Object.assign(shared, {
                        editing: !!cfg.editing,
                        step: cfg.initialStep || 'basic',
                        steps: cfg.steps || [],
                        showAdvanced: !!cfg.showAdvanced,
                        pdfLoaded: false,
                        previewLoading: false,
                        previewUrl: cfg.previewUrl || '',

                        basic: cfg.basic || {
                            code: '',
                            name: '',
                            service_id: '',
                            application_type: '',
                            project_activity: '',
                            location_type: '',
                            header_subtitle: ''
                        },
                        servicesMap: cfg.servicesMap || {},

                        init() {
                            this.initBeforeUnload();
                        },
                        get stepIndex() {
                            return Math.max(0, this.steps.findIndex(s => s.key === this.step));
                        },
                        goStep(key) {
                            this.step = key;
                            const main = document.getElementById('content');
                            if (main) main.scrollTo({ top: 0, behavior: 'smooth' });
                        },
                        prevStep() {
                            if (this.stepIndex > 0) {
                                this.goStep(this.steps[this.stepIndex - 1].key);
                            }
                        },
                        nextStep() {
                            if (this.stepIndex < this.steps.length - 1) {
                                this.goStep(this.steps[this.stepIndex + 1].key);
                            }
                        },
                        stepComplete(key) {
                            if (key === 'basic') {
                                return (this.basic.name || '').trim() !== ''
                                    && (this.basic.service_id || '') !== ''
                                    && (this.editing || (this.basic.code || '').trim() !== '');
                            }
                            if (key === 'documents') {
                                return this.displayedChecklistItems().length > 0;
                            }
                            if (key === 'sections') {
                                return this.sections.length > 0;
                            }
                            return this.pdfLoaded;
                        },
                        triggerPdfPreview(goToPreviewStep, openInNewTab) {
                            if (goToPreviewStep) {
                                this.goStep('preview');
                            }
                            if (!openInNewTab) {
                                this.pdfLoaded = true;
                                this.previewLoading = true;
                            }
                            this.$nextTick(() => {
                                this.submitDraftToTarget(
                                    'template-builder-form',
                                    this.previewUrl,
                                    openInNewTab ? '_blank' : 'tpl-draft-pdf-frame'
                                );
                            });
                        },
                        submitPublish() {
                            const form = document.getElementById('template-builder-form');
                            if (!form) return;
                            this.submitting = true;
                            form.submit();
                        }
                    });
                });
            }

            if (window.Alpine) {
                registerTemplateBuilder();
            } else {
                document.addEventListener('alpine:init', registerTemplateBuilder);
            }
        })();
    </script>
@endsection
