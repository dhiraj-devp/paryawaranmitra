@php
    $user = auth()->user();
    $portal = $user->portal->value;
    $converted = $enquiry->status === \App\Enums\EnquiryStatus::Converted;

    $submittedForm = old('_form');
    $openConvert = $submittedForm === 'convert_enquiry'
        || $errors->hasAny(['client_id', 'industry_unit_id', 'service_id', 'work_description', 'start_date', 'target_completion_date', 'internal_notes', 'confirm_conversion', 'enquiry']);
    $openStatus = $submittedForm === 'change_status'
        || $errors->hasAny(['status', 'confirm_status']);
    $openAssign = $submittedForm === 'assign_staff'
        || $errors->has('confirm_assignment')
        || ($errors->has('assigned_to') && $submittedForm !== 'convert_enquiry');
    $openAgent = $submittedForm === 'change_agent'
        || $errors->hasAny(['confirm_agent_change', 'agent_id', 'agent_involved']);
    $openClientInfo = $submittedForm === 'client_info_pdf'
        || $errors->hasAny(['capital_investment_lakhs', 'document_list_title', 'document_list_label', 'document_items', 'fee_bands', 'sections']);

    $initialTab = $openAgent ? 'agents' : ($openAssign ? 'history' : ($openClientInfo ? 'client_info_pdf' : $activeTab));

    $serviceLabel = $enquiry->service ? $enquiry->service->code.' — '.$enquiry->service->name : null;
    $staffNames = $staff->pluck('name', 'id');
    $dash = fn ($value) => filled($value) ? $value : '—';
    $workOrder = $enquiry->workOrder;
    $currentStage = $workOrder?->currentStage();

    // Permissions used to avoid exposing unauthorized links or financial/document blocks.
    $canViewClient = $user->hasPermission('clients.view');
    $canViewAgent = $user->hasPermission('agents.view');
    $canViewService = $user->hasPermission('services.view');
    $canViewDocuments = $user->hasPermission('documents.view');
    $canViewWorkOrder = $user->hasPermission('work-orders.view');
    $canViewFees = $user->hasPermission('fees.view');
    $canViewInvoices = $user->hasPermission('invoices.view');
    $hasAnyFinancePermission = $canViewFees || $canViewInvoices;

    $docsTotal = $documents->count();
    $docsCollected = $documents->where('collected', true)->count();

    $summaryCols = 4
        + (($canViewDocuments || $canViewService) ? 1 : 0)
        + ($hasAnyFinancePermission ? 1 : 0);
    $summaryGridClass = match ($summaryCols) {
        4 => 'grid-cols-2 lg:grid-cols-4',
        5 => 'grid-cols-2 sm:grid-cols-3 2xl:grid-cols-5',
        default => 'grid-cols-2 sm:grid-cols-3 2xl:grid-cols-6',
    };
    $headerBtnClass = 'h-8 px-3 py-1.5 text-xs whitespace-nowrap shrink-0';

    $activityNote = function ($log) use ($staffNames): ?string {
        $new = $log->new_values ?? [];
        $old = $log->old_values ?? [];

        if ($log->action === 'enquiry.assignment_changed') {
            $label = function ($id) use ($staffNames) {
                if ($id === null || $id === '') {
                    return __('ui.enquiries.unassigned');
                }

                return $staffNames[(int) $id] ?? null;
            };
            $from = $label($old['assigned_to'] ?? null);
            $to = $label($new['assigned_to'] ?? null);
            $summary = ($from && $to) ? $from.' → '.$to : $to;
            if (filled($new['reason'] ?? null)) {
                $summary = ($summary ? $summary.' · ' : '').$new['reason'];
            }

            return $summary;
        }

        if (in_array($log->action, ['enquiry.agent_changed', 'enquiry.agent_removed'], true)) {
            $parts = [];
            if (filled($old['agent_name'] ?? null) || filled($new['agent_name'] ?? null)) {
                $parts[] = ($old['agent_name'] ?? __('ui.common.none')).' → '.($new['agent_name'] ?? __('ui.common.none'));
            }
            if (filled($new['reason'] ?? null)) {
                $parts[] = (string) $new['reason'];
            }

            return $parts === [] ? null : implode(' · ', $parts);
        }

        $parts = [];

        if (isset($new['status'])) {
            $from = \App\Enums\EnquiryStatus::tryFrom((string) ($old['status'] ?? ''));
            $to = \App\Enums\EnquiryStatus::tryFrom((string) $new['status']);
            if ($from && $to) {
                $parts[] = $from->label().' → '.$to->label();
            } elseif ($to) {
                $parts[] = $to->label();
            }
        }

        if (array_key_exists('agent_involved', $new)) {
            $parts[] = __('ui.enquiries.agent').': '.(($new['agent_involved'] ?? false) ? __('ui.enquiries.yes') : __('ui.enquiries.no'));
        }

        if (isset($new['follow_up_agent']) || isset($new['follow_up_official_person']) || isset($new['follow_up_client'])) {
            $roles = [];
            if (($new['follow_up_agent'] ?? false) === true) {
                $roles[] = __('ui.enquiries.recipient_roles.agent');
            }
            if (($new['follow_up_official_person'] ?? false) === true) {
                $roles[] = __('ui.enquiries.recipient_roles.official_person');
            }
            if (($new['follow_up_client'] ?? false) === true) {
                $roles[] = __('ui.enquiries.recipient_roles.client');
            }
            if ($roles !== []) {
                $parts[] = implode(', ', $roles);
            }
        }

        if (isset($new['method'])) {
            $method = \App\Enums\FollowUpMethod::tryFrom((string) $new['method']);
            if ($method) {
                $parts[] = $method->label();
            }
        }

        if (filled($new['outcome'] ?? null)) {
            $parts[] = (string) $new['outcome'];
        }

        if (filled($new['next_follow_up_on'] ?? null)) {
            $parts[] = __('ui.enquiries.next_follow_up').' '.\Illuminate\Support\Carbon::parse($new['next_follow_up_on'])->format('d-m-Y');
        }

        if (filled($new['work_order_number'] ?? null)) {
            $parts[] = (string) $new['work_order_number'];
        }

        return $parts === [] ? null : implode(' · ', $parts);
    };
@endphp

@extends('layouts.app')

@section('title', $enquiry->displayIdentifier())

@section('content')
    <div x-data="{ tab: @js($initialTab) }" class="space-y-4">
        {{-- A. TWO-ROW FILE HEADER & B. ACTION TOOLBAR + C. UNIFORM SUMMARY CARDS --}}
        <div class="overflow-hidden rounded-xl border border-line bg-white shadow-xs">
            {{-- ROW 1: Back navigation, File ID, Client details, Mobile & Status --}}
            <div class="flex flex-col gap-2.5 border-b border-line px-4 py-3.5 sm:px-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-2">
                    <div class="flex items-center gap-2.5 shrink-0">
                        <a href="{{ route($portal.'.enquiries.index') }}" class="inline-flex items-center gap-1 rounded-md border border-line bg-canvas/80 px-2.5 py-1 text-xs font-medium text-forest-800 hover:bg-forest-50 whitespace-nowrap shrink-0">
                            <x-ui.icon name="chevron-left" class="h-3.5 w-3.5 shrink-0" />
                            <span>{{ __('ui.enquiries.title') }}</span>
                        </a>

                        <h1 class="font-mono text-lg font-bold tracking-tight text-ink sm:text-xl whitespace-nowrap shrink-0">{{ $enquiry->displayIdentifier() }}</h1>
                    </div>

                    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1 text-sm text-muted">
                        @if ($enquiry->client)
                            <span class="inline-flex flex-wrap items-baseline gap-1">
                                <span class="text-xs">{{ __('ui.enquiries.client') }}:</span>
                                @if ($canViewClient)
                                    <a href="{{ route($portal.'.clients.show', $enquiry->client) }}" class="font-semibold text-forest-800 hover:underline">{{ $enquiry->client->legal_name }}</a>
                                @else
                                    <span class="font-semibold text-ink">{{ $enquiry->client->legal_name }}</span>
                                @endif
                            </span>
                        @elseif (filled($enquiry->contact_name))
                            <span class="font-semibold text-ink">{{ $enquiry->contact_name }}</span>
                        @endif

                        @if ($enquiry->industryUnit)
                            <span class="inline-flex flex-wrap items-baseline gap-1">
                                <span class="text-xs">{{ __('ui.enquiries.unit') }}:</span>
                                @if ($canViewClient && $enquiry->client)
                                    <a href="{{ route($portal.'.clients.units.show', [$enquiry->client, $enquiry->industryUnit]) }}" class="font-medium text-forest-800 hover:underline">{{ $enquiry->industryUnit->name }}</a>
                                @else
                                    <span class="font-medium text-ink">{{ $enquiry->industryUnit->name }}</span>
                                @endif
                                @if ($enquiry->industryUnit->locationLabel())
                                    <span class="text-xs text-muted">({{ $enquiry->industryUnit->locationLabel() }})</span>
                                @endif
                            </span>
                        @endif

                        <span class="inline-flex items-baseline gap-1 whitespace-nowrap">
                            <span class="text-xs">{{ __('ui.enquiries.mobile') }}:</span>
                            <span class="font-mono font-medium text-ink">{{ $dash($enquiry->mobile) }}</span>
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 sm:shrink-0 sm:justify-end">
                    <x-ui.badge :tone="$enquiry->status->tone()">{{ $enquiry->status->label() }}</x-ui.badge>
                    @if ($enquiry->followUpIsOverdue())
                        <x-ui.badge tone="danger">{{ __('ui.enquiries.overdue') }}</x-ui.badge>
                    @endif
                </div>
            </div>

            {{-- ROW 2: Grouped & Uniformly Aligned Action Buttons --}}
            @if ($user->can('update', $enquiry) || $user->can('convert', $enquiry))
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas/50 px-4 py-2.5 sm:px-5">
                    <div class="flex flex-wrap items-center gap-2">
                        @can('update', $enquiry)
                            <x-ui.button size="sm" variant="secondary" :href="route($portal.'.enquiries.edit', $enquiry)" :class="$headerBtnClass">
                                <x-ui.icon name="pencil" class="h-3.5 w-3.5 shrink-0" />
                                <span>{{ __('ui.enquiries.edit') }}</span>
                            </x-ui.button>
                            @unless ($converted)
                                <x-ui.button type="button" size="sm" variant="secondary" :class="$headerBtnClass" x-on:click="$dispatch('open-panel', 'change-status')">
                                    <x-ui.icon name="refresh" class="h-3.5 w-3.5 shrink-0" />
                                    <span>{{ __('ui.status.change') }}</span>
                                </x-ui.button>
                            @endunless
                            <x-ui.button type="button" size="sm" variant="secondary" :class="$headerBtnClass" x-on:click="$dispatch('open-panel', 'assign-staff')">
                                <x-ui.icon name="user" class="h-3.5 w-3.5 shrink-0" />
                                <span>{{ __('ui.enquiries.assign') }}</span>
                            </x-ui.button>
                            @can('manageAgent', $enquiry)
                                <x-ui.button type="button" size="sm" variant="secondary" :class="$headerBtnClass" x-on:click="$dispatch('open-panel', 'change-agent')">
                                    <x-ui.icon name="users" class="h-3.5 w-3.5 shrink-0" />
                                    <span>{{ __('ui.enquiries.change_agent') }}</span>
                                </x-ui.button>
                            @endcan
                        @endcan

                        @if (! (in_array($clientInfoDocument->template_status, ['missing_template', 'ambiguous', 'no_service'], true) && ! $clientInfoDocument->has_manual_edits && empty($clientInfoServiceDocuments)))
                            @can('update', $enquiry)
                                <form method="post" action="{{ route($portal.'.enquiries.client-info-pdf.generate', $enquiry) }}" class="m-0 inline-flex">
                                    @csrf
                                    <x-ui.button type="submit" size="sm" variant="secondary" :class="$headerBtnClass">
                                        <x-ui.icon name="document" class="h-3.5 w-3.5 shrink-0" />
                                        <span>{{ __('ui.enquiries.download_client_info_pdf') }}</span>
                                    </x-ui.button>
                                </form>
                            @endcan
                        @endif
                    </div>

                    @can('convert', $enquiry)
                        <div class="flex items-center shrink-0">
                            <x-ui.button type="button" size="sm" :class="$headerBtnClass" x-on:click="$dispatch('open-panel', 'convert-enquiry')">
                                <x-ui.icon name="bolt" class="h-3.5 w-3.5 shrink-0" />
                                <span>{{ __('ui.enquiries.convert') }}</span>
                            </x-ui.button>
                        </div>
                    @endcan
                </div>
            @endif

            {{-- ROW 3: Six Compact, Equally Aligned Summary Cards with Readable Values --}}
            <div class="grid gap-2.5 bg-canvas/30 px-4 py-3 sm:px-5 {{ $summaryGridClass }}">
                <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.conversion_status') }}</p>
                    <div class="flex flex-wrap items-baseline gap-1.5 text-xs sm:text-[13px] font-medium leading-snug text-ink">
                        @if ($workOrder)
                            @if ($canViewWorkOrder)
                                <a href="{{ route($portal.'.work-orders.show', $workOrder) }}" class="font-mono font-semibold text-forest-800 hover:underline whitespace-nowrap">{{ $workOrder->number }}</a>
                            @else
                                <span class="font-mono font-semibold whitespace-nowrap">{{ $workOrder->number }}</span>
                            @endif
                            <span class="text-xs font-normal text-muted">{{ $workOrder->status->label() }}</span>
                        @else
                            <span class="text-muted">{{ __('ui.enquiries.not_converted') }}</span>
                        @endif
                    </div>
                </div>

                <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.assignee') }}</p>
                    <p class="text-xs sm:text-[13px] font-semibold leading-snug text-ink break-words">
                        @if ($enquiry->assignee)
                            {{ $enquiry->assignee->name }}
                        @else
                            <span class="text-amber-800">{{ __('ui.enquiries.unassigned') }}</span>
                        @endif
                    </p>
                </div>

                <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.current_agent') }}</p>
                    <p class="text-xs sm:text-[13px] font-semibold leading-snug text-ink break-words">
                        @if ($enquiry->agent_involved && $enquiry->agent)
                            {{ $enquiry->agent->name }}
                        @else
                            <span class="font-normal text-muted">{{ __('ui.enquiries.direct_client') }}</span>
                        @endif
                    </p>
                </div>

                <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.next_follow_up') }}</p>
                    <div class="flex flex-wrap items-center gap-1.5 text-xs sm:text-[13px] font-semibold leading-snug text-ink">
                        <span class="font-mono whitespace-nowrap">{{ $dash($enquiry->next_follow_up_on?->format('d-m-Y')) }}</span>
                        @if ($enquiry->followUpIsOverdue())
                            <x-ui.badge tone="danger">{{ __('ui.enquiries.overdue') }}</x-ui.badge>
                        @endif
                    </div>
                </div>

                @if ($canViewDocuments || $canViewService)
                    <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.documents_progress') }}</p>
                        <p class="text-xs sm:text-[13px] font-medium leading-snug text-ink break-words">
                            @if ($workOrder && $canViewWorkOrder && $canViewDocuments && $docsTotal > 0)
                                {{ __('ui.enquiries.docs_collected_of', ['collected' => $docsCollected, 'total' => $docsTotal]) }}
                            @elseif (! $workOrder && $docsTotal > 0)
                                {{ __('ui.enquiries.docs_expected_service', ['count' => $docsTotal]) }}
                            @else
                                <span class="text-muted">{{ __('ui.enquiries.docs_none_configured') }}</span>
                            @endif
                        </p>
                    </div>
                @endif

                @if ($hasAnyFinancePermission)
                    <div class="flex flex-col justify-between gap-1.5 rounded-lg border border-line bg-white px-3 py-2.5">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted leading-tight">{{ __('ui.enquiries.tab_fees') }}</p>
                        <p class="text-xs sm:text-[13px] font-medium leading-snug text-ink break-words">
                            @if ($canViewInvoices && $invoices->isNotEmpty())
                                <span class="text-muted">{{ __('ui.invoices.balance') }}:</span>
                                <span class="font-semibold text-ink whitespace-nowrap">{{ \App\Support\Money::inr($financialSummary['balance_due']) }}</span>
                            @elseif ($canViewFees && $feeSchedule)
                                <span class="text-muted">{{ __('ui.enquiries.fee_estimate') }}:</span>
                                <span class="font-semibold text-ink whitespace-nowrap">{{ \App\Support\Money::inr($financialSummary['estimated_total']) }}</span>
                            @else
                                <span class="text-muted">{{ __('ui.enquiries.no_fee_configured') }}</span>
                            @endif
                        </p>
                    </div>
                @endif
            </div>
        </div>

        {{-- D. WORKSPACE NAVIGATION (8 TABS MAPPED TO EXISTING QUERY PARAMETERS) --}}
        <div class="overflow-x-auto rounded-lg border border-line bg-white px-2 shadow-xs">
            <nav class="flex min-w-max gap-1" role="tablist" aria-label="Workspace Sections">
                @foreach ([
                    'overview' => __('ui.enquiries.tab_overview'),
                    'agents' => __('ui.enquiries.tab_agents'),
                    'services' => __('ui.enquiries.tab_services'),
                    'documents' => __('ui.enquiries.tab_documents'),
                    'fees' => __('ui.enquiries.tab_fees'),
                    'follow_ups' => __('ui.enquiries.tab_follow_ups'),
                    'history' => __('ui.enquiries.tab_history'),
                    'client_info_pdf' => __('ui.enquiries.tab_client_info_pdf'),
                ] as $tabKey => $tabLabel)
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="tab === '{{ $tabKey }}' ? 'true' : 'false'"
                        x-on:click="tab = '{{ $tabKey }}'"
                        :class="tab === '{{ $tabKey }}'
                            ? 'border-b-2 border-forest-700 text-forest-900 bg-forest-50/70'
                            : 'border-b-2 border-transparent text-muted hover:text-ink hover:bg-canvas'"
                        class="whitespace-nowrap px-3 py-2 text-xs font-medium transition-colors sm:text-sm"
                    >
                        {{ $tabLabel }}
                    </button>
                @endforeach
            </nav>
        </div>

        {{-- SECTION 1: OVERVIEW --}}
        <div x-show="tab === 'overview'" class="grid gap-4 lg:grid-cols-2">
            {{-- Card 1: File Information --}}
            <x-ui.card>
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_file_info') }}</h2>
                    <x-ui.badge :tone="$enquiry->status->tone()">{{ $enquiry->status->label() }}</x-ui.badge>
                </div>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 p-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.file_id') }}</dt>
                        <dd class="mt-0.5 font-mono text-sm font-semibold text-ink">{{ $enquiry->displayIdentifier() }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.date') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $dash($enquiry->enquiry_date?->format('d-m-Y')) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.source') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $enquiry->source->label() }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.service') }}</dt>
                        <dd class="mt-0.5 text-sm font-medium text-ink">{{ $dash($serviceLabel) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.product_name') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $dash($enquiry->product_name) }}</dd>
                    </div>
                    <div class="sm:col-span-2 border-t border-line pt-3">
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.requirement') }}</dt>
                        <dd class="mt-1 whitespace-pre-line text-sm text-ink">{{ $dash($enquiry->requirement) }}</dd>
                    </div>
                </dl>
                @if (filled($enquiry->internal_notes))
                    <div class="mx-4 mb-4 rounded-md border border-line bg-canvas px-3 py-2.5">
                        <h3 class="text-xs font-medium text-muted">{{ __('ui.enquiries.notes') }}</h3>
                        <p class="mt-1 whitespace-pre-line text-sm text-ink">{{ $enquiry->internal_notes }}</p>
                    </div>
                @endif
            </x-ui.card>

            {{-- Card 2: Client & Unit --}}
            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_client_unit') }}</h2>
                </div>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 p-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.client') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">
                            @if ($enquiry->client)
                                @if ($canViewClient)
                                    <a href="{{ route($portal.'.clients.show', $enquiry->client) }}" class="font-medium text-forest-800 hover:underline">{{ $enquiry->client->legal_name }}</a>
                                @else
                                    <span class="font-medium">{{ $enquiry->client->legal_name }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.unit') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">
                            @if ($enquiry->industryUnit)
                                @if ($canViewClient && $enquiry->client)
                                    <a href="{{ route($portal.'.clients.units.show', [$enquiry->client, $enquiry->industryUnit]) }}" class="font-medium text-forest-800 hover:underline">{{ $enquiry->industryUnit->name }}</a>
                                @else
                                    <span class="font-medium">{{ $enquiry->industryUnit->name }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.contact') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">
                            {{ $dash($enquiry->contact_name) }}
                            @if ($enquiry->industryUnit && filled($enquiry->industryUnit->owner_name) && $enquiry->industryUnit->owner_name !== $enquiry->contact_name)
                                <span class="block text-xs text-muted">{{ $enquiry->industryUnit->name }}: {{ $enquiry->industryUnit->owner_name }}</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.unit_location') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $dash($enquiry->industryUnit?->locationLabel()) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.mobile') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $dash($enquiry->mobile) }}</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.email') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">
                            @if (filled($enquiry->email))
                                <a href="mailto:{{ $enquiry->email }}" class="text-forest-800 hover:underline">{{ $enquiry->email }}</a>
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                </dl>
            </x-ui.card>

            {{-- Card 3: Responsibility --}}
            <x-ui.card>
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_responsibility') }}</h2>
                    <button type="button" x-on:click="tab = 'agents'" class="text-xs font-medium text-forest-800 hover:underline">
                        {{ __('ui.enquiries.view_all_contacts') }}
                    </button>
                </div>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 p-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.assignee') }}</dt>
                        <dd class="mt-0.5 text-sm font-medium text-ink">
                            {{ $enquiry->assignee?->name ?? __('ui.enquiries.unassigned') }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.current_agent') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">
                            @if ($enquiry->agent_involved && $enquiry->agent)
                                @if ($canViewAgent)
                                    <a href="{{ route($portal.'.agents.show', $enquiry->agent) }}" class="font-medium text-forest-800 hover:underline">{{ $enquiry->agent->name }}</a>
                                @else
                                    <span class="font-medium">{{ $enquiry->agent->name }}</span>
                                @endif
                            @else
                                {{ __('ui.enquiries.direct_client') }}
                            @endif
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-xs text-muted">{{ __('ui.enquiries.original_agent') }}</dt>
                        <dd class="mt-1 flex flex-wrap items-center gap-2 text-sm text-ink">
                            @if ($enquiry->originalAgent)
                                @if ($canViewAgent)
                                    <a href="{{ route($portal.'.agents.show', $enquiry->originalAgent) }}" class="font-medium text-forest-800 hover:underline">{{ $enquiry->originalAgent->name }}</a>
                                @else
                                    <span class="font-medium">{{ $enquiry->originalAgent->name }}</span>
                                @endif
                            @endif
                            @if ($enquiry->original_agent_status)
                                <x-ui.badge :tone="$enquiry->original_agent_status->tone()">{{ $enquiry->original_agent_status->label() }}</x-ui.badge>
                            @elseif (! $enquiry->originalAgent)
                                <span>{{ __('ui.common.none') }}</span>
                            @endif
                        </dd>
                    </div>
                </dl>
            </x-ui.card>

            {{-- Card 4: Next Action --}}
            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_next_action') }}</h2>
                </div>
                <div class="space-y-3 p-4">
                    <div class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
                        <div>
                            <p class="text-xs text-muted">{{ __('ui.enquiries.next_follow_up') }}</p>
                            <div class="mt-0.5 flex flex-wrap items-center gap-2 text-sm font-medium text-ink">
                                <span>{{ $dash($enquiry->next_follow_up_on?->format('d-m-Y')) }}</span>
                                @if ($enquiry->followUpIsOverdue())
                                    <x-ui.badge tone="danger">{{ __('ui.enquiries.overdue') }}</x-ui.badge>
                                @endif
                            </div>
                        </div>
                        <div>
                            <p class="text-xs text-muted">{{ __('ui.enquiries.work_order_status') }}</p>
                            <p class="mt-0.5 text-sm text-ink">
                                @if ($workOrder)
                                    @if ($canViewWorkOrder)
                                        <a href="{{ route($portal.'.work-orders.show', $workOrder) }}" class="font-medium text-forest-800 hover:underline">{{ $workOrder->number }}</a>
                                    @else
                                        <span class="font-medium">{{ $workOrder->number }}</span>
                                    @endif
                                    <span class="text-xs text-muted">· {{ $workOrder->status->label() }}@if ($currentStage) ({{ $currentStage->name }})@endif</span>
                                @else
                                    <span class="text-muted">{{ __('ui.enquiries.not_converted') }}</span>
                                @endif
                            </p>
                        </div>
                    </div>

                    <div class="border-t border-line pt-3">
                        <p class="text-xs text-muted">{{ __('ui.enquiries.contact_preference') }}</p>
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            @forelse ($resolvedRecipients as $recipient)
                                <x-ui.badge tone="warning">{{ $recipient['label'] }}</x-ui.badge>
                            @empty
                                <x-ui.badge tone="neutral">—</x-ui.badge>
                            @endforelse
                        </div>
                        @if ($hasExcludedInactiveAgent)
                            <div class="mt-2.5">
                                <x-ui.alert tone="warning">{{ __('ui.enquiries.recipient_inactive_agent_excluded') }}</x-ui.alert>
                            </div>
                        @endif
                    </div>
                </div>
            </x-ui.card>
        </div>

        {{-- SECTION 2: CONTACTS --}}
        <div x-show="tab === 'agents'" x-cloak class="space-y-4">
            <x-ui.alert tone="neutral">{{ __('ui.enquiries.contacts_separation_note') }}</x-ui.alert>

            <x-ui.card>
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_agent') }} &amp; {{ __('ui.enquiries.official_person') }}</h2>
                        <p class="text-xs text-muted">{{ __('ui.enquiries.original_agent_locked') }}</p>
                    </div>
                    @can('manageAgent', $enquiry)
                        <x-ui.button type="button" size="sm" variant="secondary" x-on:click="$dispatch('open-panel', 'change-agent')">
                            <x-ui.icon name="users" class="h-3.5 w-3.5" />
                            {{ __('ui.enquiries.change_agent') }}
                        </x-ui.button>
                    @endcan
                </div>

                @if ($hasExcludedInactiveAgent)
                    <div class="mx-4 mt-4">
                        <x-ui.alert tone="warning">{{ __('ui.enquiries.recipient_inactive_agent_excluded') }}</x-ui.alert>
                    </div>
                @endif

                <div class="grid gap-4 p-4 lg:grid-cols-3">
                    {{-- 1. Original Agent --}}
                    <div class="rounded-md border border-line bg-canvas p-3.5">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ __('ui.enquiries.original_agent') }}</h3>
                            <x-ui.badge :tone="$enquiry->original_agent_status?->tone() ?? ($enquiry->originalAgent ? 'success' : 'neutral')">
                                {{ $enquiry->original_agent_status?->label() ?? ($enquiry->originalAgent ? __('ui.enquiries.yes') : __('ui.common.none')) }}
                            </x-ui.badge>
                        </div>
                        @if ($enquiry->originalAgent)
                            <dl class="mt-2.5 grid gap-1.5 text-sm">
                                @if ($canViewAgent)
                                    <a href="{{ route($portal.'.agents.show', $enquiry->originalAgent) }}" class="font-semibold text-forest-800 hover:underline">{{ $enquiry->originalAgent->name }}</a>
                                @else
                                    <span class="font-semibold text-ink">{{ $enquiry->originalAgent->name }}</span>
                                @endif
                                @if (filled($enquiry->originalAgent->contact_name))
                                    <p class="text-xs text-muted">{{ __('filing.agent_contact') }}: <span class="text-ink">{{ $enquiry->originalAgent->contact_name }}</span></p>
                                @endif
                                <p class="text-xs text-muted">{{ __('filing.agent_mobile') }}: <span class="text-ink">{{ $dash($enquiry->originalAgent->mobile) }}</span></p>
                                @if (filled($enquiry->originalAgent->email))
                                    <p class="text-xs text-muted">{{ __('filing.agent_email') }}: <span class="text-ink">{{ $enquiry->originalAgent->email }}</span></p>
                                @endif
                                @if ($enquiry->original_agent_recorded_at)
                                    <p class="text-xs text-muted">{{ __('ui.audit.when') }}: <span class="text-ink">{{ $enquiry->original_agent_recorded_at->format('d-m-Y H:i') }}</span></p>
                                @endif
                            </dl>
                        @elseif ($enquiry->original_agent_status === \App\Enums\OriginalAgentStatus::MigratedUnverified)
                            <p class="mt-2.5 text-xs text-muted">{{ __('ui.enquiries.original_agent_unverified_note') }}</p>
                        @elseif ($enquiry->original_agent_status === \App\Enums\OriginalAgentStatus::Unknown)
                            <p class="mt-2.5 text-xs text-muted">{{ __('ui.enquiries.original_agent_unknown_note') }}</p>
                        @else
                            <p class="mt-2.5 text-xs text-muted">{{ __('ui.enquiries.direct_client_note') }}</p>
                        @endif
                    </div>

                    {{-- 2. Current Agent --}}
                    <div class="rounded-md border border-line bg-canvas p-3.5">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ __('ui.enquiries.current_agent') }}</h3>
                            <x-ui.badge :tone="$enquiry->agent_involved ? 'success' : 'neutral'">
                                {{ $enquiry->agent_involved ? __('ui.enquiries.yes') : __('ui.enquiries.no') }}
                            </x-ui.badge>
                        </div>
                        @if ($enquiry->agent_involved && $enquiry->agent)
                            <dl class="mt-2.5 grid gap-1.5 text-sm">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if ($canViewAgent)
                                        <a href="{{ route($portal.'.agents.show', $enquiry->agent) }}" class="font-semibold text-forest-800 hover:underline">{{ $enquiry->agent->name }}</a>
                                    @else
                                        <span class="font-semibold text-ink">{{ $enquiry->agent->name }}</span>
                                    @endif
                                    <x-ui.badge :tone="$enquiry->agent->status === \App\Enums\RecordStatus::Active ? 'success' : 'neutral'">
                                        {{ $enquiry->agent->status->label() }}
                                    </x-ui.badge>
                                </div>
                                @if (filled($enquiry->agent->contact_name))
                                    <p class="text-xs text-muted">{{ __('filing.agent_contact') }}: <span class="text-ink">{{ $enquiry->agent->contact_name }}</span></p>
                                @endif
                                <p class="text-xs text-muted">{{ __('filing.agent_mobile') }}: <span class="text-ink">{{ $dash($enquiry->agent->mobile) }}</span></p>
                                @if (filled($enquiry->agent->email))
                                    <p class="text-xs text-muted">{{ __('filing.agent_email') }}: <span class="text-ink">{{ $enquiry->agent->email }}</span></p>
                                @endif
                            </dl>
                        @else
                            <p class="mt-2.5 text-xs text-muted">{{ __('ui.enquiries.direct_client_note') }}</p>
                        @endif
                    </div>

                    {{-- 3. Official Person --}}
                    <div class="rounded-md border border-line bg-canvas p-3.5">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ __('ui.enquiries.official_person') }}</h3>
                            <x-ui.badge :tone="$enquiry->official_person_involved ? 'success' : 'neutral'">
                                {{ $enquiry->official_person_involved ? __('ui.enquiries.yes') : __('ui.enquiries.no') }}
                            </x-ui.badge>
                        </div>
                        @if ($enquiry->official_person_involved)
                            <dl class="mt-2.5 grid gap-1.5 text-sm">
                                <p class="font-semibold text-ink">{{ $dash($enquiry->official_person_name) }}</p>
                                @if (filled($enquiry->official_person_designation))
                                    <p class="text-xs text-muted">{{ __('ui.enquiries.official_person_designation') }}: <span class="text-ink">{{ $enquiry->official_person_designation }}</span></p>
                                @endif
                                <p class="text-xs text-muted">{{ __('ui.enquiries.official_person_mobile') }}: <span class="text-ink">{{ $dash($enquiry->official_person_mobile) }}</span></p>
                                @if (filled($enquiry->official_person_email))
                                    <p class="text-xs text-muted">{{ __('ui.enquiries.official_person_email') }}: <span class="text-ink">{{ $enquiry->official_person_email }}</span></p>
                                @endif
                            </dl>
                        @else
                            <p class="mt-2.5 text-xs text-muted">—</p>
                        @endif
                    </div>
                </div>

                <div class="border-t border-line px-4 py-3">
                    <span class="text-xs text-muted">{{ __('ui.enquiries.contact_preference') }}:</span>
                    <span class="ml-2 inline-flex flex-wrap gap-1.5">
                        @forelse ($resolvedRecipients as $recipient)
                            <x-ui.badge tone="warning">{{ $recipient['label'] }}</x-ui.badge>
                        @empty
                            <x-ui.badge tone="neutral">—</x-ui.badge>
                        @endforelse
                    </span>
                </div>
            </x-ui.card>

            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.agent_history') }}</h2>
                </div>
                @if ($enquiry->agentHistories->isEmpty())
                    <p class="px-4 py-4 text-sm text-muted">{{ __('ui.enquiries.no_agent_history') }}</p>
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.audit.when') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.audit.action') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.enquiries.previous_agent') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.enquiries.new_agent') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.enquiries.reason') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.enquiries.changed_by') }}</th>
                        </x-slot:head>
                        @foreach ($enquiry->agentHistories as $agentLog)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2.5 text-muted">{{ $agentLog->assigned_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</td>
                                <td class="px-4 py-2.5">
                                    <x-ui.badge :tone="$agentLog->action === 'removed' ? 'danger' : ($agentLog->action === 'reassigned' ? 'warning' : 'success')">
                                        {{ __('ui.enquiries.agent_action_'.$agentLog->action) }}
                                    </x-ui.badge>
                                </td>
                                <td class="px-4 py-2.5">{{ $agentLog->previousAgent?->name ?? __('ui.common.none') }}</td>
                                <td class="px-4 py-2.5">{{ $agentLog->newAgent?->name ?? __('ui.common.none') }}</td>
                                <td class="px-4 py-2.5 text-muted">{{ $dash($agentLog->reason) }}</td>
                                <td class="px-4 py-2.5">{{ $agentLog->actor?->name ?? __('ui.audit.system') }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        {{-- SECTION 3: SERVICES --}}
        <div x-show="tab === 'services'" x-cloak class="grid gap-4 lg:grid-cols-2">
            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.requested_service') }}</h2>
                </div>
                <dl class="grid gap-3 p-4 text-sm sm:grid-cols-2">
                    <x-ui.definition :label="__('ui.enquiries.service')">{{ $dash($serviceLabel) }}</x-ui.definition>
                    <x-ui.definition :label="__('ui.enquiries.product_name')">{{ $dash($enquiry->product_name) }}</x-ui.definition>
                    <x-ui.definition :label="__('ui.units.category')">{{ $dash($enquiry->industryUnit?->categoryLabel()) }}</x-ui.definition>
                    <x-ui.definition :label="__('ui.enquiries.work_order_status')">
                        @if ($workOrder)
                            @if ($canViewWorkOrder)
                                <a href="{{ route($portal.'.work-orders.show', $workOrder) }}" class="font-medium text-forest-800 hover:underline">{{ $workOrder->number }}</a>
                            @else
                                <span class="font-medium">{{ $workOrder->number }}</span>
                            @endif
                            ({{ $workOrder->status->label() }})
                        @else
                            {{ __('ui.enquiries.not_converted') }}
                        @endif
                    </x-ui.definition>
                </dl>
                @if ($canViewService && $relatedServices->isNotEmpty())
                    <div class="border-t border-line px-4 py-3">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ __('ui.enquiries.related_services') }}</h3>
                        <ul class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ($relatedServices as $relService)
                                <li class="rounded border border-line bg-canvas px-2 py-0.5 text-xs text-ink">{{ $relService->code }} — {{ $relService->name }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card>
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.application_status') }}</h2>
                    @if ($workOrder && $canViewWorkOrder)
                        <a href="{{ route($portal.'.work-orders.show', $workOrder) }}" class="text-xs font-medium text-forest-800 hover:underline">{{ __('ui.enquiries.open_work_order') }}</a>
                    @endif
                </div>
                @if ($workOrder && $canViewWorkOrder && $workOrder->stages->isNotEmpty())
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2 font-medium">#</th>
                            <th class="px-4 py-2 font-medium">{{ __('filing.stage') }}</th>
                            <th class="px-4 py-2 font-medium">{{ __('ui.status.label') }}</th>
                        </x-slot:head>
                        @foreach ($workOrder->stages as $stage)
                            <tr>
                                <td class="px-4 py-2 text-muted">{{ $stage->sequence }}</td>
                                <td class="px-4 py-2">{{ $stage->name }}</td>
                                <td class="px-4 py-2">
                                    <x-ui.badge :tone="$stage->state->tone()">{{ $stage->state->label() }}</x-ui.badge>
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @elseif ($workOrder)
                    <p class="p-4 text-sm text-muted">{{ $workOrder->number }} · {{ $workOrder->status->label() }}</p>
                @else
                    <p class="p-4 text-sm text-muted">{{ __('ui.enquiries.convert_hint') }}</p>
                @endif
            </x-ui.card>
        </div>

        {{-- SECTION 4: DOCUMENTS --}}
        <div x-show="tab === 'documents'" x-cloak>
            <x-ui.card>
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.tab_documents') }}</h2>
                    @if ($workOrder && $canViewWorkOrder)
                        <a href="{{ route($portal.'.work-orders.show', $workOrder) }}" class="text-xs font-medium text-forest-800 hover:underline">{{ __('ui.enquiries.open_work_order') }}</a>
                    @endif
                </div>
                @if (! $canViewDocuments && ! $canViewService)
                    <p class="p-4 text-sm text-muted">{{ __('ui.enquiries.docs_none_configured') }}</p>
                @elseif ($documents->isEmpty())
                    <p class="p-4 text-sm text-muted">{{ __('ui.enquiries.no_documents_yet') }}</p>
                @else
                    @unless ($workOrder)
                        <div class="border-b border-line bg-canvas px-4 py-2.5 text-xs text-muted">{{ __('ui.enquiries.no_documents_yet') }}</div>
                    @endunless
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.table.serial') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('filing.document') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('filing.category') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('filing.required') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.status.label') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('filing.collected_at') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.enquiries.reason') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.table.actions') }}</th>
                        </x-slot:head>
                        @foreach ($documents as $doc)
                            <tr>
                                <td class="px-4 py-2.5 text-muted">{{ $loop->iteration }}</td>
                                <td class="px-4 py-2.5 font-medium text-ink">{{ $doc['name'] ?? '—' }}</td>
                                <td class="px-4 py-2.5 text-muted">{{ $doc['category'] ?? '—' }}</td>
                                <td class="px-4 py-2.5">
                                    <x-ui.badge :tone="$doc['is_required'] ? 'warning' : 'neutral'">
                                        {{ $doc['is_required'] ? __('filing.mandatory') : __('filing.optional') }}
                                    </x-ui.badge>
                                </td>
                                <td class="px-4 py-2.5">
                                    <x-ui.badge :tone="$doc['collected'] ? 'success' : 'neutral'">{{ $doc['status_label'] }}</x-ui.badge>
                                </td>
                                <td class="px-4 py-2.5 text-muted">
                                    {{ $doc['uploaded_at']?->format('d-m-Y') ?? '—' }}
                                    @if ($doc['uploaded_by'])
                                        <span class="block text-xs">{{ $doc['uploaded_by'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-muted">{{ $dash($doc['remarks']) }}</td>
                                <td class="px-4 py-2.5">
                                    @if ($workOrder && $canViewWorkOrder && auth()->user()->hasPermission('documents.view') && $doc['version'] && isset($doc['row']))
                                        <a href="{{ route($portal.'.work-orders.documents.versions.download', [$workOrder, $doc['row'], $doc['version']]) }}" class="text-sm font-medium text-forest-800 hover:underline">{{ __('filing.download') }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        {{-- SECTION 5: FINANCE --}}
        <div x-show="tab === 'fees'" x-cloak class="space-y-4">
            @if (! $hasAnyFinancePermission)
                <x-ui.card class="p-4">
                    <p class="text-sm text-muted">{{ __('ui.enquiries.finance_restricted') }}</p>
                </x-ui.card>
            @endif

            @if ($canViewFees)
                <x-ui.card class="p-4">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.fee_estimate') }}</h2>
                    @if ($feeSchedule)
                        <dl class="mt-3 grid gap-4 sm:grid-cols-3">
                            <x-ui.definition :label="__('ui.enquiries.govt_fee')">{{ \App\Support\Money::inr($financialSummary['estimated_gov']) }}</x-ui.definition>
                            <x-ui.definition :label="__('ui.enquiries.consultancy_fee')">{{ \App\Support\Money::inr($financialSummary['estimated_consultancy']) }}</x-ui.definition>
                            <x-ui.definition :label="__('ui.enquiries.total_fee')">{{ \App\Support\Money::inr($financialSummary['estimated_total']) }}</x-ui.definition>
                        </dl>
                    @else
                        <p class="mt-2 text-sm text-muted">{{ __('ui.enquiries.no_fee_configured') }}</p>
                    @endif
                </x-ui.card>
            @endif

            @if ($canViewInvoices)
                <x-ui.card>
                    <div class="border-b border-line px-4 py-3">
                        <h2 class="text-sm font-semibold text-ink">{{ __('ui.invoices.title') }}</h2>
                    </div>
                    @if ($invoices->isEmpty())
                        <p class="p-4 text-sm text-muted">{{ __('ui.enquiries.no_invoices_yet') }}</p>
                    @else
                        <dl class="grid grid-cols-3 gap-4 border-b border-line bg-canvas px-4 py-3">
                            <x-ui.definition :label="__('ui.invoices.total')">{{ \App\Support\Money::inr($financialSummary['invoiced_total']) }}</x-ui.definition>
                            <x-ui.definition :label="__('ui.invoices.paid')">{{ \App\Support\Money::inr($financialSummary['paid_total']) }}</x-ui.definition>
                            <x-ui.definition :label="__('ui.invoices.balance')">{{ \App\Support\Money::inr($financialSummary['balance_due']) }}</x-ui.definition>
                        </dl>
                        <x-ui.table>
                            <x-slot:head>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.number') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.date') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.total') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.paid') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.balance') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.status.label') }}</th>
                                <th class="px-4 py-2.5 font-medium">{{ __('ui.table.actions') }}</th>
                            </x-slot:head>
                            @foreach ($invoices as $invoice)
                                @php
                                    $paid = $invoice->receipts->sum('amount');
                                @endphp
                                <tr>
                                    <td class="px-4 py-2.5 font-medium text-ink">{{ $invoice->invoice_number }}</td>
                                    <td class="px-4 py-2.5 text-muted">{{ $invoice->invoice_date?->format('d-m-Y') }}</td>
                                    <td class="px-4 py-2.5">{{ \App\Support\Money::inr((string) $invoice->grand_total) }}</td>
                                    <td class="px-4 py-2.5 text-forest-800">{{ \App\Support\Money::inr(number_format((float) $paid, 2, '.', '')) }}</td>
                                    <td class="px-4 py-2.5 font-medium">{{ \App\Support\Money::inr(number_format(max(0, (float) $invoice->grand_total - (float) $paid), 2, '.', '')) }}</td>
                                    <td class="px-4 py-2.5"><x-ui.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-ui.badge></td>
                                    <td class="px-4 py-2.5">
                                        <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="text-sm font-medium text-forest-800 hover:underline">{{ __('ui.enquiries.open_invoice') }}</a>
                                    </td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                    @endif
                </x-ui.card>
            @endif
        </div>

        {{-- SECTION 6: FOLLOW-UPS --}}
        <div x-show="tab === 'follow_ups'" x-cloak class="space-y-4">
            <x-ui.card class="p-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs font-medium text-muted">{{ __('ui.enquiries.contact_preference') }}:</span>
                        @forelse ($resolvedRecipients as $recipient)
                            <x-ui.badge tone="warning">{{ $recipient['label'] }}</x-ui.badge>
                        @empty
                            <x-ui.badge tone="neutral">—</x-ui.badge>
                        @endforelse
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs text-muted">
                        <span>{{ __('ui.enquiries.next_follow_up') }}: <strong class="text-ink">{{ $dash($enquiry->next_follow_up_on?->format('d-m-Y')) }}</strong></span>
                        @if ($enquiry->followUpIsOverdue())
                            <x-ui.badge tone="danger">{{ __('ui.enquiries.overdue') }}</x-ui.badge>
                        @endif
                    </div>
                </div>
            </x-ui.card>

            @include('follow-ups._card', ['parent' => $enquiry, 'records' => $enquiry->followUpRecords, 'staff' => $staff, 'returnTo' => 'parent'])
        </div>

        {{-- SECTION 7: ACTIVITY --}}
        <div x-show="tab === 'history'" x-cloak class="grid items-start gap-4 xl:grid-cols-2">
            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.staff_history') }}</h2>
                </div>
                @if ($enquiry->staffHistories->isEmpty())
                    <p class="px-4 py-3 text-sm text-muted">{{ __('ui.enquiries.no_staff_history') }}</p>
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2 font-medium">{{ __('ui.audit.when') }}</th>
                            <th class="px-4 py-2 font-medium">{{ __('ui.enquiries.assignee') }}</th>
                            <th class="px-4 py-2 font-medium">{{ __('ui.enquiries.reason') }}</th>
                            <th class="px-4 py-2 font-medium">{{ __('ui.enquiries.changed_by') }}</th>
                        </x-slot:head>
                        @foreach ($enquiry->staffHistories as $staffLog)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2 text-muted">{{ $staffLog->assigned_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</td>
                                <td class="px-4 py-2">
                                    {{ $staffLog->previousUser?->name ?? __('ui.enquiries.unassigned') }}
                                    →
                                    <span class="font-medium text-ink">{{ $staffLog->newUser?->name ?? __('ui.enquiries.unassigned') }}</span>
                                </td>
                                <td class="px-4 py-2 text-muted">{{ $dash($staffLog->reason) }}</td>
                                <td class="px-4 py-2">{{ $staffLog->assigner?->name ?? __('ui.audit.system') }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>

            <x-ui.card id="timeline-card">
                <div class="border-b border-line px-4 py-2.5">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.activity') }}</h2>
                </div>
                @if ($history->isEmpty())
                    <p class="px-4 py-3 text-sm text-muted">{{ __('ui.enquiries.no_history') }}</p>
                @else
                    <ol class="px-4 py-3">
                        @foreach ($history as $log)
                            @php
                                $note = $activityNote($log);
                            @endphp
                            <li class="relative border-l border-line pb-4 pl-4 last:pb-0">
                                <span class="absolute -left-1 top-1.5 h-2 w-2 rounded-full bg-forest-700"></span>
                                <p class="text-sm font-medium text-ink">{{ $log->label() }}</p>
                                @if ($note)
                                    <p class="mt-0.5 text-sm text-muted">{{ $note }}</p>
                                @endif
                                <p class="mt-0.5 text-xs text-muted">{{ $log->actor?->name ?? __('ui.audit.system') }} · {{ $log->created_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</p>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>
        </div>

        {{-- SECTION 8: CLIENT INFORMATION PDF --}}
        @include('enquiries._client_info_tab')

        {{-- ACTION DRAWERS --}}
        @can('update', $enquiry)
            @unless ($converted)
                <x-ui.panel name="change-status" variant="drawer" :title="__('ui.status.change')" :open="$openStatus">
                    <p class="mb-3 text-xs text-muted">{{ __('ui.enquiries.drawers.status_hint') }}</p>
                    <form method="post" action="{{ route($portal.'.enquiries.status', $enquiry) }}" class="grid gap-3">
                        @csrf
                        <input type="hidden" name="_form" value="change_status">
                        <x-ui.select id="enquiry-status-change" name="status" :label="__('ui.status.label').' *'" required :error="$errors->first('status')">
                            @foreach (\App\Enums\EnquiryStatus::cases() as $option)
                                @continue($option === \App\Enums\EnquiryStatus::Converted)
                                <option value="{{ $option->value }}" @selected(old('status', $enquiry->status->value) === $option->value)>{{ $option->label() }}</option>
                            @endforeach
                        </x-ui.select>
                        <label class="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" name="confirm_status" value="1" class="mt-0.5" @checked(old('confirm_status'))>
                            <span>{{ __('ui.status.confirm') }} *</span>
                        </label>
                        @error('confirm_status')
                            <p class="text-sm text-red-700">{{ $message }}</p>
                        @enderror
                        <div class="pt-1">
                            <x-ui.button variant="secondary">{{ __('ui.status.change') }}</x-ui.button>
                        </div>
                    </form>
                </x-ui.panel>
            @endunless

            <x-ui.panel name="assign-staff" variant="drawer" :title="__('ui.enquiries.assign')" :open="$openAssign">
                <p class="mb-3 text-xs text-muted">{{ __('ui.enquiries.drawers.assign_hint') }}</p>
                <form method="post" action="{{ route($portal.'.enquiries.assign', $enquiry) }}" class="grid gap-3">
                    @csrf
                    <input type="hidden" name="_form" value="assign_staff">
                    <x-ui.select id="enquiry-assign" name="assigned_to" :label="__('ui.enquiries.assignee')" :error="$errors->first('assigned_to')">
                        <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                        @foreach ($staff as $person)
                            <option value="{{ $person->id }}" @selected((string) old('assigned_to', $enquiry->assigned_to) === (string) $person->id)>{{ $person->name }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.textarea id="enquiry-assign-reason" name="reason" :label="__('ui.enquiries.assignment_reason').' ('.__('ui.enquiries.optional_label').')'" :error="$errors->first('reason')">{{ old('reason') }}</x-ui.textarea>
                    <label class="flex items-start gap-2 text-sm text-ink">
                        <input type="checkbox" name="confirm_assignment" value="1" class="mt-0.5" @checked(old('confirm_assignment'))>
                        <span>{{ __('ui.enquiries.confirm_assignment') }} *</span>
                    </label>
                    @error('confirm_assignment')
                        <p class="text-sm text-red-700">{{ $message }}</p>
                    @enderror
                    <div class="pt-1">
                        <x-ui.button variant="secondary">{{ __('ui.enquiries.assign') }}</x-ui.button>
                    </div>
                </form>
            </x-ui.panel>

            @can('manageAgent', $enquiry)
                <x-ui.panel name="change-agent" variant="drawer" :title="__('ui.enquiries.change_agent')" :open="$openAgent">
                    <p class="mb-3 text-xs text-muted">{{ __('ui.enquiries.original_agent_locked') }}</p>
                    <form
                        method="post"
                        action="{{ route($portal.'.enquiries.agent.update', $enquiry) }}"
                        class="grid gap-3"
                        x-data="{ involved: @js((bool) old('agent_involved', $enquiry->agent_involved)) ? '1' : '0' }"
                    >
                        @csrf
                        <input type="hidden" name="_form" value="change_agent">
                        <div>
                            <label class="block text-sm font-medium text-ink">{{ __('ui.enquiries.agent_involved') }} *</label>
                            <div class="mt-1.5 flex gap-4 text-sm">
                                <label class="inline-flex items-center gap-1.5">
                                    <input type="radio" name="agent_involved" value="1" x-model="involved">
                                    <span>{{ __('ui.enquiries.yes') }}</span>
                                </label>
                                <label class="inline-flex items-center gap-1.5">
                                    <input type="radio" name="agent_involved" value="0" x-model="involved">
                                    <span>{{ __('ui.enquiries.no') }} ({{ __('ui.enquiries.remove_agent') }})</span>
                                </label>
                            </div>
                        </div>
                        <div x-show="involved === '1'">
                            <x-ui.select id="enquiry-current-agent-id" name="agent_id" :label="__('ui.enquiries.current_agent').' *'" :error="$errors->first('agent_id')">
                                <option value="">{{ __('ui.common.none') }}</option>
                                @foreach ($agents as $agentOption)
                                    <option value="{{ $agentOption->id }}" @selected((string) old('agent_id', $enquiry->agent_id) === (string) $agentOption->id)>
                                        {{ $agentOption->name }} @if (filled($agentOption->mobile)) ({{ $agentOption->mobile }}) @endif
                                    </option>
                                @endforeach
                            </x-ui.select>
                        </div>
                        <x-ui.textarea id="enquiry-agent-reason" name="reason" :label="__('ui.enquiries.agent_change_reason').' ('.__('ui.enquiries.optional_label').')'" :error="$errors->first('reason')">{{ old('reason') }}</x-ui.textarea>
                        <label class="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" name="confirm_agent_change" value="1" class="mt-0.5" @checked(old('confirm_agent_change'))>
                            <span>{{ __('ui.enquiries.confirm_agent_change') }} *</span>
                        </label>
                        @error('confirm_agent_change')
                            <p class="text-sm text-red-700">{{ $message }}</p>
                        @enderror
                        <div class="pt-1">
                            <x-ui.button variant="secondary">{{ __('ui.actions.save') }}</x-ui.button>
                        </div>
                    </form>
                </x-ui.panel>
            @endcan
        @endcan

        @can('convert', $enquiry)
            @php
                $convertUnitsJson = $units->map(fn ($u) => [
                    'id' => (string) $u->id,
                    'client_id' => (string) $u->client_id,
                    'category' => (string) $u->industry_category,
                    'label' => $enquiry->client_id ? $u->name : ($u->client?->legal_name.' — '.$u->name),
                ])->values();
                $convertServicesJson = $services->mapWithKeys(fn ($s) => [
                    (string) $s->id => [
                        'name' => $s->code.' — '.$s->name,
                        'active' => $s->status === \App\Enums\RecordStatus::Active,
                        'categories' => $s->industries->pluck('industry_category')->values()->all(),
                    ],
                ]);
            @endphp
            <x-ui.panel name="convert-enquiry" variant="drawer" wide="true" :title="__('ui.enquiries.convert')" :open="$openConvert">
                <p class="mb-3 text-xs text-muted">{{ __('ui.enquiries.drawers.convert_hint') }}</p>

                @if ($openConvert && $errors->any())
                    <div class="mb-3 rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800 space-y-1">
                        <p class="font-semibold">{{ __('ui.enquiries.convert') }} could not be completed:</p>
                        <ul class="list-disc pl-4 space-y-0.5">
                            @foreach ($errors->all() as $err)
                                <li>{{ $err }}</li>
                            @endforeach
                        </ul>
                        @if ($errors->has('service_id') && ($user->can('update', $enquiry) || $user->hasPermission('services.manage')))
                            <div class="pt-1 flex flex-wrap gap-3 font-medium">
                                @can('update', $enquiry)
                                    <a href="{{ route($portal.'.enquiries.edit', $enquiry) }}" class="text-red-900 underline">Edit enquiry service</a>
                                @endcan
                                @if ($enquiry->service && $user->hasPermission('services.manage'))
                                    <a href="{{ route($portal.'.services.edit', $enquiry->service) }}" class="text-red-900 underline">Configure eligible industries for {{ $enquiry->service->code }}</a>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif

                <form
                    method="post"
                    action="{{ route($portal.'.enquiries.convert', $enquiry) }}"
                    class="grid gap-3 md:grid-cols-2"
                    x-data="{
                        clientId: @js((string) old('client_id', $enquiry->client_id ?? '')),
                        unitId: @js((string) old('industry_unit_id', $enquiry->industry_unit_id ?? '')),
                        serviceId: @js((string) old('service_id', $enquiry->service_id ?? '')),
                        units: @js($convertUnitsJson),
                        services: @js($convertServicesJson),
                        get filteredUnits() {
                            if (!this.clientId) return this.units;
                            return this.units.filter(u => u.client_id === String(this.clientId));
                        },
                        get selectedUnitCategory() {
                            const found = this.units.find(u => u.id === String(this.unitId));
                            return found ? found.category : '';
                        },
                        get eligibilityWarning() {
                            if (!this.serviceId || !this.selectedUnitCategory) return '';
                            const svc = this.services[String(this.serviceId)];
                            if (!svc) return '';
                            if (!svc.active) return 'Selected service is inactive.';
                            if (!Array.isArray(svc.categories) || !svc.categories.includes(this.selectedUnitCategory)) {
                                return svc.name + ' is not configured as eligible for this industry unit category (' + this.selectedUnitCategory + ').';
                            }
                            return '';
                        }
                    }"
                    x-effect="
                        if (clientId && unitId && !filteredUnits.some(u => u.id === String(unitId))) { unitId = ''; }
                        $nextTick(() => { const uEl = document.getElementById('convert-unit'); if (uEl) uEl.value = unitId; });
                    "
                >
                    @csrf
                    <input type="hidden" name="_form" value="convert_enquiry">

                    @if ($enquiry->client_id)
                        <div>
                            <input type="hidden" name="client_id" value="{{ $enquiry->client_id }}">
                            <x-ui.definition :label="__('ui.enquiries.client')">{{ $enquiry->client?->legal_name }}</x-ui.definition>
                            @error('client_id')
                                <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <x-ui.select id="convert-client" name="client_id" x-model="clientId" :label="__('ui.enquiries.client').' *'" required :error="$errors->first('client_id')">
                            <option value="">{{ __('ui.enquiries.no_client') }}</option>
                            @foreach ($clients as $client)
                                <option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->legal_name }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif

                    @if ($enquiry->industry_unit_id)
                        <div>
                            <input type="hidden" name="industry_unit_id" value="{{ $enquiry->industry_unit_id }}">
                            <x-ui.definition :label="__('ui.enquiries.unit')">{{ $enquiry->industryUnit?->name }}</x-ui.definition>
                            @error('industry_unit_id')
                                <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <div>
                            <label for="convert-unit" class="mb-1.5 block text-sm font-medium text-ink">
                                {{ __('ui.enquiries.unit') }} <span class="text-red-700">*</span>
                            </label>
                            <select
                                id="convert-unit"
                                name="industry_unit_id"
                                x-model="unitId"
                                required
                                class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('industry_unit_id') ? 'border-red-700' : 'border-line' }}"
                            >
                                <option value="">{{ __('ui.enquiries.no_unit') }}</option>
                                <template x-for="u in filteredUnits" :key="u.id">
                                    <option :value="u.id" :selected="String(unitId) === u.id" x-text="u.label"></option>
                                </template>
                            </select>
                            @error('industry_unit_id')
                                <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    @if ($enquiry->service_id)
                        <div>
                            <input type="hidden" name="service_id" value="{{ $enquiry->service_id }}">
                            <x-ui.definition :label="__('ui.enquiries.service')">{{ $enquiry->service?->code }} — {{ $enquiry->service?->name }}</x-ui.definition>
                            @error('service_id')
                                <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <x-ui.select id="convert-service" name="service_id" x-model="serviceId" :label="__('ui.enquiries.service').' *'" required :error="$errors->first('service_id')">
                            <option value="">{{ __('ui.enquiries.no_service') }}</option>
                            @foreach ($services as $service)
                                <option value="{{ $service->id }}" @selected((string) old('service_id') === (string) $service->id)>{{ $service->code }} — {{ $service->name }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif

                    <x-ui.select id="convert-assignee" name="assigned_to" :label="__('ui.enquiries.assignee').' ('.__('ui.enquiries.optional_label').')'" :error="$errors->first('assigned_to')">
                        <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                        @foreach ($staff as $person)
                            <option value="{{ $person->id }}" @selected((string) old('assigned_to', $enquiry->assigned_to) === (string) $person->id)>{{ $person->name }}</option>
                        @endforeach
                    </x-ui.select>

                    <div x-show="eligibilityWarning !== ''" x-cloak class="md:col-span-2 rounded-md border border-amber-300 bg-amber-50 p-2.5 text-xs text-amber-900">
                        <span x-text="eligibilityWarning"></span>
                        @can('update', $enquiry)
                            <a href="{{ route($portal.'.enquiries.edit', $enquiry) }}" class="ml-1 font-semibold underline">Edit enquiry service</a>
                        @endcan
                    </div>

                    <div class="md:col-span-2">
                        <x-ui.textarea id="convert-description" name="work_description" :label="__('ui.work_orders.description').' *'" required :error="$errors->first('work_description')">{{ old('work_description', $enquiry->requirement) }}</x-ui.textarea>
                    </div>
                    <x-ui.input id="convert-start" type="date" name="start_date" :label="__('ui.work_orders.start_date').' *'" :value="old('start_date', today()->format('Y-m-d'))" required :error="$errors->first('start_date')" />
                    <x-ui.input id="convert-target" type="date" name="target_completion_date" :label="__('ui.work_orders.target_date').' ('.__('ui.enquiries.optional_label').')'" :value="old('target_completion_date')" :error="$errors->first('target_completion_date')" />
                    <div class="md:col-span-2">
                        <x-ui.textarea id="convert-notes" name="internal_notes" :label="__('ui.work_orders.notes').' ('.__('ui.enquiries.optional_label').')'" :error="$errors->first('internal_notes')">{{ old('internal_notes') }}</x-ui.textarea>
                    </div>
                    <div class="md:col-span-2">
                        <label class="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" name="confirm_conversion" value="1" class="mt-0.5" @checked(old('confirm_conversion'))>
                            <span>{{ __('ui.enquiries.confirm_conversion') }} *</span>
                        </label>
                        @error('confirm_conversion')
                            <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="md:col-span-2 pt-1">
                        <x-ui.button type="submit">{{ __('ui.enquiries.convert') }}</x-ui.button>
                    </div>
                </form>
            </x-ui.panel>
        @endcan
    </div>
@endsection
