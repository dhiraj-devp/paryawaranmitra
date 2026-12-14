@php
    $portal = auth()->user()->portal->value;

    $required = $workOrder->checklist->where('is_required', true);
    $collected = $required->filter(fn ($row) => $row->isCollected())->count();
    $totalRequired = $required->count();
    $pending = $totalRequired - $collected;
    $awaiting = $workOrder->checklist->filter(fn ($row) => $row->collection && $row->collection->status === \App\Enums\DocumentCollectionStatus::Collected && $row->isCollected())->count();
    $verified = $workOrder->checklist->filter(fn ($row) => $row->collection && $row->collection->status === \App\Enums\DocumentCollectionStatus::Verified)->count();
    $rejected = $workOrder->checklist->filter(fn ($row) => $row->collection && in_array($row->collection->status, [\App\Enums\DocumentCollectionStatus::Rejected, \App\Enums\DocumentCollectionStatus::Invalid], true))->count();
    $percent = $totalRequired === 0 ? 100 : (int) round(($collected / $totalRequired) * 100);

    $stages = $workOrder->stages;
    $stageTotal = max($stages->count(), 1);
    $stageDone = $stages->filter(fn ($stage) => in_array($stage->state, [\App\Enums\StageState::Completed, \App\Enums\StageState::Skipped], true))->count();
    $stagePercent = $stages->isEmpty() ? 0 : (int) round(($stageDone / $stageTotal) * 100);
    $current = $workOrder->currentStage();
    $groups = $workOrder->checklist->groupBy('category_name');

    $openStatus = $errors->hasAny(['status', 'confirm_status']);
    $openAssign = $errors->has('confirm_assignment') || ($errors->has('assigned_to') && filled(old('confirm_assignment')));
    $openTask = $errors->hasAny(['title', 'priority', 'status', 'assigned_to', 'due_at']);

    $dash = fn ($value) => filled($value) ? $value : '—';
@endphp

@extends('layouts.app')

@section('title', $workOrder->number . ' — ' . ($workOrder->client?->legal_name ?? ''))

@section('content')
    {{-- 1. Thin Header (Dvmsoft CRM style) --}}
    <div id="header-bar" class="mb-5 flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0">
            <a href="{{ route($portal.'.work-orders.index') }}" class="inline-flex items-center gap-1 text-xs font-medium text-forest-800 hover:underline">
                <x-ui.icon name="chevron-left" class="h-3.5 w-3.5" />
                {{ __('ui.work_orders.title') }}
            </a>
            <nav class="mb-1 mt-1.5 text-xs text-muted" aria-label="Breadcrumb">
                <a href="{{ route($portal.'.work-orders.index') }}" class="text-forest-800 hover:underline">{{ __('ui.work_orders.title') }}</a>
                <span aria-hidden="true" class="mx-1">/</span>
                <span class="text-ink font-mono font-medium">{{ $workOrder->number }}</span>
            </nav>
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 class="text-2xl font-bold tracking-tight text-ink">{{ $workOrder->number }}</h1>
                <x-ui.badge :tone="$workOrder->status->tone()" class="px-2.5 py-0.5 text-xs font-semibold">
                    {{ $workOrder->status->label() }}
                </x-ui.badge>
            </div>
            <p class="mt-1 text-sm font-semibold text-forest-950">{{ $workOrder->client?->legal_name }}</p>
            <div class="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
                @if ($workOrder->industryUnit)
                    <span class="inline-flex items-center gap-1">
                        <x-ui.icon name="building" class="h-3.5 w-3.5 text-muted" />
                        {{ $workOrder->industryUnit->name }}
                        @if ($workOrder->industryUnit->site_district)
                            <span class="text-muted/70">({{ $workOrder->industryUnit->site_district }})</span>
                        @endif
                    </span>
                @endif
                @if ($workOrder->service)
                    <span class="inline-flex items-center gap-1">
                        <x-ui.icon name="layers" class="h-3.5 w-3.5 text-muted" />
                        {{ $workOrder->service->code }} — {{ $workOrder->service->name }}
                    </span>
                @endif
                <span class="inline-flex items-center gap-1">
                    <x-ui.icon name="users" class="h-3.5 w-3.5 text-muted" />
                    <span class="text-muted">{{ __('ui.work_orders.assignee') }}:</span>
                    <span class="font-medium text-ink">{{ $workOrder->assignee?->name ?: __('ui.enquiries.unassigned') }}</span>
                </span>
            </div>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
            @can('update', $workOrder)
                <x-ui.button type="button" variant="secondary" size="sm" x-on:click="$dispatch('open-panel', 'change-status')">
                    <x-ui.icon name="refresh" class="h-3.5 w-3.5 mr-1" />
                    {{ __('ui.status.change') }}
                </x-ui.button>
                <x-ui.button type="button" variant="secondary" size="sm" x-on:click="$dispatch('open-panel', 'assign-staff')">
                    <x-ui.icon name="users" class="h-3.5 w-3.5 mr-1" />
                    {{ __('ui.enquiries.assign') }}
                </x-ui.button>
                <x-ui.button variant="secondary" size="sm" :href="route($portal.'.work-orders.edit', $workOrder)">
                    <x-ui.icon name="pencil" class="h-3.5 w-3.5 mr-1" />
                    {{ __('ui.work_orders.edit') }}
                </x-ui.button>
            @endcan
        </div>
    </div>

    {{-- 2. Application Process (Full Width, Compact Vertical List) --}}
    <x-ui.card id="process-tracker-card" class="mb-5 shadow-xs bg-white">
        {{-- Card Header --}}
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3.5 bg-canvas/30">
            <div class="flex items-center gap-3">
                <span class="inline-flex h-8 w-8 items-center justify-center rounded-md bg-forest-100 text-forest-800">
                    <x-ui.icon name="clipboard" class="h-4.5 w-4.5" />
                </span>
                <div>
                    <h2 class="text-sm font-bold text-ink">{{ __('filing.process') }}</h2>
                    <p class="text-xs text-muted">
                        {{ $stageDone }} of {{ $stageTotal }} completed ({{ $stagePercent }}%)
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-2.5">
                <div class="hidden sm:block w-32 h-2 overflow-hidden rounded-full bg-stone-200">
                    <div class="h-full bg-forest-700 rounded-full transition-all duration-300" style="width: {{ $stagePercent }}%"></div>
                </div>

                @if ($current && auth()->user()->hasPermission('work-orders.manage'))
                    <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $current]) }}" class="inline" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated'))); }">
                        @csrf
                        <input type="hidden" name="state" value="completed">
                        <input type="hidden" name="advance" value="1">
                        <x-ui.button size="sm">
                            {{ __('filing.advance') }} ({{ $current->name }}) &rarr;
                        </x-ui.button>
                    </form>
                @endif

                @if (auth()->user()->hasPermission('work-orders.manage'))
                    <x-ui.button type="button" variant="secondary" size="sm" x-on:click="$dispatch('open-panel', 'add-stage')">
                        <x-ui.icon name="plus" class="h-3.5 w-3.5 mr-1" />
                        {{ __('filing.add_repeat_stage') }}
                    </x-ui.button>
                @endif
            </div>
        </div>

        @if ($stages->isEmpty())
            <div class="p-8 text-center">
                <p class="text-sm text-muted">{{ __('filing.no_workflow') }}</p>
                @can('update', $workOrder)
                    <form method="post" action="{{ route($portal.'.work-orders.workflow.initialize', $workOrder) }}" class="mt-4 mx-auto max-w-lg grid gap-3 sm:grid-cols-[1fr_auto] items-end text-left bg-canvas p-4 rounded-lg border border-line">
                        @csrf
                        <x-ui.select name="workflow_template_id" id="apply-workflow" :label="__('filing.workflow')">
                            @foreach ($workflows as $workflow)
                                <option value="{{ $workflow->id }}">{{ $workflow->name }}</option>
                            @endforeach
                        </x-ui.select>
                        <div class="sm:col-span-2 flex items-center justify-between gap-3 pt-2">
                            <label class="flex items-center gap-2 text-xs text-ink cursor-pointer">
                                <input type="checkbox" name="confirm_initialize" value="1" required class="rounded border-line text-forest-700">
                                {{ __('filing.confirm_apply') }}
                            </label>
                            <x-ui.button size="sm">{{ __('filing.apply_workflow') }}</x-ui.button>
                        </div>
                    </form>
                @endcan
            </div>
        @else
            {{-- Compact Vertical List: All Stages Visible --}}
            <div class="divide-y divide-line/60">
                @foreach ($stages as $stage)
                    @php
                        $isCompleted = in_array($stage->state, [\App\Enums\StageState::Completed, \App\Enums\StageState::Skipped], true);
                        $isCurrent = $current && $current->id === $stage->id;
                        $isInProgress = $stage->state === \App\Enums\StageState::InProgress;
                    @endphp
                    <div class="flex items-center justify-between gap-3 px-5 py-3 transition-colors {{ $isCurrent ? 'bg-forest-50/80 border-l-4 border-l-forest-700' : ($isCompleted ? 'bg-white hover:bg-stone-50/60' : 'bg-white hover:bg-stone-50/40 text-muted') }}">
                        {{-- Sequence + Name + Metadata --}}
                        <div class="flex items-center gap-3.5 min-w-0 flex-1">
                            {{-- Step Indicator --}}
                            <span class="inline-flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold shrink-0 {{ $isCompleted ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-forest-800 text-white ring-2 ring-forest-200' : 'bg-stone-200 text-stone-700') }}">
                                @if ($isCompleted)
                                    &#10003;
                                @else
                                    {{ $stage->sequence }}
                                @endif
                            </span>

                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-sm font-semibold {{ $isCurrent ? 'text-forest-950 font-bold' : ($isCompleted ? 'text-stone-900' : 'text-stone-700') }}">
                                        {{ $stage->name }}
                                    </span>
                                    @if ($stage->is_optional)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-stone-100 text-stone-600">
                                            {{ __('filing.optional') }}
                                        </span>
                                    @endif
                                    @if ($isCurrent)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-forest-100 text-forest-900">
                                            Current
                                        </span>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-x-3 text-xs text-muted">
                                    @if ($stage->completed_at)
                                        <span class="text-emerald-700 font-medium">Completed {{ $stage->completed_at->format('d-m-Y') }}</span>
                                    @elseif ($stage->started_at)
                                        <span class="text-amber-800 font-medium">Started {{ $stage->started_at->format('d-m-Y') }}</span>
                                    @else
                                        <span>Pending</span>
                                    @endif
                                    <span>· {{ __('filing.assigned_staff') }}: {{ $stage->assignee?->name ?: __('ui.enquiries.unassigned') }}</span>
                                    @if ($stage->skip_reason)
                                        <span class="truncate max-w-sm text-stone-600">· {{ __('filing.skip_reason_label') }}: {{ $stage->skip_reason }}</span>
                                    @elseif ($stage->notes)
                                        <span class="truncate max-w-sm text-stone-500">· {{ $stage->notes }}</span>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- Status Badge + Manage Action --}}
                        <div class="flex items-center gap-3 shrink-0">
                            <x-ui.badge :tone="$stage->state->tone()" class="text-xs">
                                {{ $stage->state->label() }}
                            </x-ui.badge>

                            @if (auth()->user()->hasPermission('work-orders.manage'))
                                <button
                                    type="button"
                                    x-on:click="$dispatch('open-panel', 'stage-{{ $stage->id }}')"
                                    class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-md border border-line bg-white text-xs font-medium text-forest-800 hover:bg-forest-50 hover:border-forest-300 transition-colors"
                                    title="Manage {{ $stage->name }}"
                                >
                                    <span>{{ __('ui.actions.manage') }}</span>
                                    <span class="text-muted">&rarr;</span>
                                </button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-ui.card>

    {{-- 3. Two-Column Workspace (2/3 Left, 1/3 Right) --}}
    <div class="grid items-start gap-5 xl:grid-cols-3">
        {{-- Left 2/3 Column --}}
        <div class="space-y-5 xl:col-span-2">

            {{-- Document Collection Card (Highest Visual Priority) --}}
            <x-ui.card id="documents-card" class="shadow-xs bg-white">
                {{-- Card Header --}}
                <div class="border-b border-line p-4 sm:p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2.5">
                            <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-forest-100 text-forest-800">
                                <x-ui.icon name="folder" class="h-4.5 w-4.5" />
                            </span>
                            <div>
                                <h2 class="text-base font-bold text-ink">{{ __('filing.required_documents') }}</h2>
                                <p class="text-xs text-muted">
                                    {{ $collected }} of {{ $totalRequired }} collected ({{ $percent }}%)
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-3">
                            <div class="hidden sm:block w-32">
                                <div class="h-2 w-full overflow-hidden rounded-full bg-stone-100 border border-stone-200/50">
                                    <div class="h-full bg-forest-700 rounded-full transition-all duration-300" style="width: {{ $percent }}%"></div>
                                </div>
                            </div>
                            @if (auth()->user()->hasPermission('documents.collect'))
                                <x-ui.button size="sm" type="button" x-on:click="$dispatch('open-panel', 'add-document')">
                                    <x-ui.icon name="plus" class="h-3.5 w-3.5 mr-1" />
                                    {{ __('filing.add_document') }}
                                </x-ui.button>
                            @endif
                        </div>
                    </div>
                    <div class="sm:hidden mt-3 h-2 w-full overflow-hidden rounded-full bg-stone-100 border border-stone-200/50">
                        <div class="h-full bg-forest-700 rounded-full transition-all duration-300" style="width: {{ $percent }}%"></div>
                    </div>
                </div>

                {{-- Category Groups & Checklist Items --}}
                @forelse ($groups as $category => $rows)
                    <div class="border-b border-line last:border-b-0">
                        {{-- Simple Category Heading --}}
                        <div class="px-4 py-2 bg-stone-50/70 border-b border-line/40">
                            <h3 class="text-xs font-bold uppercase tracking-wider text-stone-700">{{ $category ?: __('filing.category') }}</h3>
                        </div>

                        {{-- Category Document List --}}
                        <div class="divide-y divide-line/40 px-3 py-1 bg-white">
                            @foreach ($rows as $row)
                                @php
                                    $versions = $row->collection
                                        ? $row->collection->versions->sortByDesc('version_number')
                                        : collect();
                                    $canViewDocuments = auth()->user()->hasPermission('documents.view');
                                @endphp
                                <div class="py-2 px-2.5 rounded hover:bg-forest-50/40 transition-colors">
                                    <div class="flex items-center justify-between gap-3">
                                        {{-- Checkbox + Title --}}
                                        <div class="flex items-center gap-2.5 min-w-0 flex-1">
                                            @if (auth()->user()->hasPermission('documents.collect'))
                                                <form method="post" action="{{ route($portal.'.work-orders.documents.collect', [$workOrder, $row]) }}" class="inline-flex items-center m-0">
                                                    @csrf
                                                    <input type="hidden" name="collected" value="{{ $row->isCollected() ? 0 : 1 }}">
                                                    <input
                                                        type="checkbox"
                                                        name="collected_toggle"
                                                        value="1"
                                                        @checked($row->isCollected())
                                                        onchange="if (window.asyncSwapCards) { const cb=this; const prev=!cb.checked; cb.disabled=true; window.asyncSwapCards(this.form, ['documents-card', 'timeline-card'], @js(__('filing.collected'))); setTimeout(()=>{ if(cb.isConnected) cb.disabled=false; }, 3000); } else { this.form.submit(); }"
                                                        class="h-4.5 w-4.5 rounded border-stone-300 text-forest-700 focus:ring-forest-700/30 cursor-pointer"
                                                        title="{{ $row->isCollected() ? __('filing.mark_uncollected', ['default' => 'Mark Uncollected']) : __('filing.mark_collected') }}"
                                                    >
                                                </form>
                                            @else
                                                <span class="inline-block h-4.5 w-4.5 text-center text-xs {{ $row->isCollected() ? 'text-forest-700 font-bold' : 'text-stone-300' }}">
                                                    {{ $row->isCollected() ? '✓' : '○' }}
                                                </span>
                                            @endif

                                            <div class="min-w-0 flex-1 flex flex-wrap items-center gap-2">
                                                <span class="text-sm font-medium {{ $row->isCollected() ? 'text-stone-900 font-semibold' : 'text-stone-700' }}">
                                                    {{ $row->document_name }}
                                                </span>

                                                @if ($row->document_code || $row->masterDocument?->code)
                                                    <span class="font-mono text-[11px] text-stone-500 bg-stone-100 px-1.5 py-0.5 rounded">
                                                        {{ $row->document_code ?: $row->masterDocument?->code }}
                                                    </span>
                                                @endif

                                                @unless ($row->is_required)
                                                    <span class="text-xs text-muted italic">
                                                        ({{ __('filing.optional') }})
                                                    </span>
                                                @endunless

                                                @if ($row->collection && $row->collection->work_order_id && $row->collection->work_order_id !== $workOrder->id)
                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-blue-50 text-blue-700 border border-blue-200">
                                                        {{ __('filing.reused') }}
                                                    </span>
                                                @endif
                                            </div>
                                        </div>

                                        {{-- Badges & Options Dropdown --}}
                                        <div class="flex items-center gap-2 shrink-0">
                                            @if ($row->collection)
                                                <x-ui.badge :tone="$row->collection->status->tone()" class="text-xs">
                                                    {{ $row->collection->status->label() }}
                                                </x-ui.badge>
                                            @else
                                                <span class="text-xs text-muted italic">
                                                    {{ __('filing.pending') }}
                                                </span>
                                            @endif

                                            {{-- Details / Actions Dropdown --}}
                                            <details class="relative">
                                                <summary class="cursor-pointer list-none px-2 py-1 text-xs font-semibold rounded border border-line bg-canvas text-forest-800 hover:bg-forest-100 select-none" title="{{ __('ui.header.actions') }}">
                                                    ⚙
                                                </summary>
                                                <div class="absolute right-0 z-30 mt-1 w-80 rounded-lg border border-line bg-white p-3.5 shadow-lg text-xs">
                                                    <div class="mb-2 font-bold text-stone-800 border-b border-line pb-1.5 flex justify-between items-center">
                                                        <span class="truncate">{{ $row->document_name }}</span>
                                                        <span class="text-xs text-muted">{{ $row->reuse_scope->label() }}</span>
                                                    </div>

                                                    {{-- Upload & Validity Form --}}
                                                    @if (auth()->user()->hasPermission('documents.collect'))
                                                        <form method="post" action="{{ route($portal.'.work-orders.documents.collect', [$workOrder, $row]) }}" enctype="multipart/form-data" class="grid gap-2 border-t border-line/60 pt-2" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['documents-card', 'timeline-card'], @js(__('filing.collected'))); }">
                                                            @csrf
                                                            <input type="hidden" name="collected" value="1">
                                                            <div>
                                                                <label class="block text-muted font-medium mb-0.5">{{ __('filing.file') }}</label>
                                                                <input type="file" name="file" class="w-full text-xs">
                                                            </div>
                                                            <div>
                                                                <label class="block text-muted font-medium mb-0.5">{{ __('filing.valid_until') }}</label>
                                                                <input type="date" name="valid_until" class="w-full rounded border border-line px-2 py-1 text-xs" value="{{ $row->collection?->valid_until?->format('Y-m-d') }}">
                                                            </div>
                                                            <div>
                                                                <label class="block text-muted font-medium mb-0.5">{{ __('filing.notes') }}</label>
                                                                <input type="text" name="notes" value="{{ $row->collection?->notes }}" placeholder="{{ __('filing.notes') }}" class="w-full rounded border border-line px-2 py-1 text-xs">
                                                            </div>
                                                            <x-ui.button size="sm" variant="secondary">{{ __('filing.save') }}</x-ui.button>
                                                        </form>
                                                    @endif

                                                    @if ($row->collection?->currentVersion && $canViewDocuments)
                                                        <div class="mt-2 border-t border-line/60 pt-2">
                                                            <a class="inline-flex items-center gap-1 text-forest-800 hover:underline font-medium" href="{{ route($portal.'.work-orders.documents.versions.download', [$workOrder, $row, $row->collection->currentVersion]) }}">
                                                                <x-ui.icon name="file" class="h-3.5 w-3.5" />
                                                                {{ $row->collection->currentVersion->original_name }}
                                                            </a>
                                                        </div>
                                                    @endif

                                                    @if ($row->collection && auth()->user()->hasPermission('documents.verify'))
                                                        <form method="post" action="{{ route($portal.'.work-orders.documents.review', [$workOrder, $row]) }}" class="mt-2.5 border-t border-line/60 pt-2.5 flex flex-wrap gap-1.5" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['documents-card', 'timeline-card'], @js(__('filing.reviewed')), event.submitter); }">
                                                            @csrf
                                                            <button name="status" value="verified" class="px-2 py-1 text-xs rounded bg-forest-100 text-forest-800 hover:bg-forest-200 font-medium">{{ __('filing.verify') }}</button>
                                                            <button name="status" value="rejected" class="px-2 py-1 text-xs rounded bg-red-100 text-red-800 hover:bg-red-200 font-medium">{{ __('filing.reject') }}</button>
                                                            <button name="status" value="invalid" class="px-2 py-1 text-xs rounded bg-amber-100 text-amber-800 hover:bg-amber-200 font-medium">{{ __('filing.invalid') }}</button>
                                                        </form>
                                                    @endif

                                                    @if ($row->source === \App\Enums\ChecklistSource::Additional && auth()->user()->hasPermission('work-orders.manage'))
                                                        <form method="post" action="{{ route($portal.'.work-orders.documents.remove', [$workOrder, $row]) }}" class="mt-2.5 border-t border-line/60 pt-2 text-right" onsubmit="if (!confirm(@js(__('ui.table.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['documents-card', 'timeline-card'], @js(__('filing.document_removed'))); }">
                                                            @csrf
                                                            @method('delete')
                                                            <button type="submit" class="text-xs text-red-700 hover:underline font-medium">{{ __('ui.actions.delete') }}</button>
                                                        </form>
                                                    @endif
                                                </div>
                                            </details>
                                        </div>
                                    </div>

                                    @if ($versions->isNotEmpty() && $canViewDocuments)
                                        <details class="mt-1.5 pl-7 text-xs">
                                            <summary class="cursor-pointer select-none text-forest-800 hover:underline font-medium inline-flex items-center gap-1">
                                                {{ __('filing.version_history') }} ({{ $versions->count() }})
                                            </summary>
                                            <div class="mt-2 overflow-x-auto rounded border border-line/70 bg-canvas/40">
                                                <table class="w-full text-left text-xs">
                                                    <thead class="bg-canvas text-[11px] uppercase tracking-wide text-muted border-b border-line/60">
                                                        <tr>
                                                            <th class="px-2.5 py-1.5">Ver</th>
                                                            <th class="px-2.5 py-1.5">{{ __('filing.file') }}</th>
                                                            <th class="px-2.5 py-1.5">{{ __('filing.uploaded_by') }}</th>
                                                            <th class="px-2.5 py-1.5">{{ __('filing.valid_until') }}</th>
                                                            <th class="px-2.5 py-1.5">{{ __('ui.status.label') }}</th>
                                                            <th class="px-2.5 py-1.5 text-right">{{ __('ui.table.actions') }}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-line/40 bg-white">
                                                        @foreach ($versions as $ver)
                                                            @php
                                                                $isCurrentVersion = (int) $row->collection->current_version_id === (int) $ver->id;
                                                            @endphp
                                                            <tr class="{{ $isCurrentVersion ? 'bg-forest-50/40' : '' }}">
                                                                <td class="px-2.5 py-1.5 font-mono font-semibold text-ink whitespace-nowrap">
                                                                    v{{ $ver->version_number }}
                                                                    @if ($isCurrentVersion)
                                                                        <span class="ml-1 inline-block rounded bg-forest-100 px-1.5 py-0.5 text-[10px] font-bold text-forest-900">
                                                                            {{ __('filing.current_version') }}
                                                                        </span>
                                                                    @endif
                                                                </td>
                                                                <td class="px-2.5 py-1.5">
                                                                    <span class="font-medium text-ink">{{ $ver->original_name ?: 'document' }}</span>
                                                                    <span class="block text-[11px] text-muted">{{ $ver->created_at?->format('d-m-Y H:i') }}</span>
                                                                </td>
                                                                <td class="px-2.5 py-1.5 text-muted">{{ $ver->uploader?->name ?? '—' }}</td>
                                                                <td class="px-2.5 py-1.5 text-muted whitespace-nowrap">{{ $ver->valid_until?->format('d-m-Y') ?? '—' }}</td>
                                                                <td class="px-2.5 py-1.5">
                                                                    @if ($isCurrentVersion)
                                                                        <x-ui.badge :tone="$row->collection->status->tone()" class="text-[10px]">
                                                                            {{ $row->collection->status->label() }}
                                                                        </x-ui.badge>
                                                                    @else
                                                                        <span class="text-[11px] text-muted">Historical</span>
                                                                    @endif
                                                                </td>
                                                                <td class="px-2.5 py-1.5 text-right whitespace-nowrap">
                                                                    <a href="{{ route($portal.'.work-orders.documents.versions.download', [$workOrder, $row, $ver]) }}" class="font-medium text-forest-800 hover:underline">
                                                                        {{ __('filing.download') }}
                                                                    </a>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </details>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <p class="p-5 text-sm text-muted text-center">{{ __('filing.no_documents') }}</p>
                @endforelse
            </x-ui.card>

            {{-- Work Order Tasks Card --}}
            <x-ui.card id="tasks-card" class="p-4 sm:p-5 shadow-xs bg-white">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-3">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-7 w-7 items-center justify-center rounded-md bg-forest-100 text-forest-800">
                            <x-ui.icon name="check" class="h-4 w-4" />
                        </span>
                        <h2 class="text-sm font-bold text-ink">{{ __('filing.tasks') }}</h2>
                        <span class="rounded-full bg-stone-100 px-2 py-0.5 text-xs font-semibold text-stone-700">{{ $workOrder->tasks->count() }}</span>
                    </div>

                    @if (auth()->user()->hasPermission('tasks.manage'))
                        <x-ui.button size="sm" type="button" x-on:click="$dispatch('open-panel', 'create-task')">
                            <x-ui.icon name="plus" class="h-3.5 w-3.5 mr-1" />
                            {{ __('filing.task') }}
                        </x-ui.button>
                    @endif
                </div>

                @if ($workOrder->tasks->isEmpty())
                    <div class="py-8 text-center">
                        <div class="mx-auto inline-flex h-9 w-9 items-center justify-center rounded-full bg-forest-50 text-forest-700 mb-2">
                            <x-ui.icon name="check" class="h-4.5 w-4.5" />
                        </div>
                        <p class="text-sm font-medium text-ink">{{ __('filing.no_tasks') }}</p>
                    </div>
                @else
                    <ul class="mt-3 divide-y divide-line/60">
                        @foreach ($workOrder->tasks as $task)
                            <li class="flex flex-wrap items-center justify-between gap-3 py-2.5 text-sm hover:bg-stone-50/50 px-2 rounded">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span class="font-medium text-ink">{{ $task->title }}</span>
                                        <x-ui.badge :tone="$task->priority->tone()" class="text-xs">
                                            {{ $task->priority->label() }}
                                        </x-ui.badge>
                                    </div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-x-3 text-xs text-muted">
                                        <span>{{ $task->assignee?->name ?: __('ui.enquiries.unassigned') }}</span>
                                    </div>
                                </div>

                                <div class="flex items-center gap-2 shrink-0">
                                    <x-ui.badge :tone="$task->status->tone()" class="text-xs">
                                        {{ $task->status->label() }}
                                    </x-ui.badge>

                                    @if (auth()->user()->hasPermission('tasks.manage'))
                                        {{-- Toggle completion --}}
                                        <form method="post" action="{{ route($portal.'.work-orders.tasks.update', [$workOrder, $task]) }}" class="inline" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['tasks-card', 'timeline-card'], @js(__('filing.task_saved'))); }">
                                            @csrf
                                            @method('put')
                                            <input type="hidden" name="title" value="{{ $task->title }}">
                                            <input type="hidden" name="priority" value="{{ $task->priority->value }}">
                                            @if ($task->status === \App\Enums\TaskStatus::Completed)
                                                <input type="hidden" name="status" value="in_progress">
                                                <button type="submit" class="inline-flex h-7 w-7 items-center justify-center rounded border border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100 transition-colors" title="Reopen task (Undone)" aria-label="Reopen task">
                                                    <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                                                </button>
                                            @else
                                                <input type="hidden" name="status" value="completed">
                                                <button type="submit" class="inline-flex h-7 w-7 items-center justify-center rounded border border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100 hover:text-emerald-800 transition-colors" title="Complete task (Done)" aria-label="Complete task">
                                                    <x-ui.icon name="check" class="h-4 w-4" />
                                                </button>
                                            @endif
                                        </form>

                                        {{-- Delete task --}}
                                        <form method="post" action="{{ route($portal.'.work-orders.tasks.destroy', [$workOrder, $task]) }}" class="inline" onsubmit="if (!confirm(@js(__('ui.table.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['tasks-card', 'timeline-card'], @js(__('filing.task_deleted'))); }">
                                            @csrf
                                            @method('delete')
                                            <input type="hidden" name="confirm_delete" value="1">
                                            <button type="submit" class="inline-flex h-7 w-7 items-center justify-center rounded text-red-600 hover:bg-red-50 hover:text-red-800 transition-colors" title="{{ __('ui.actions.delete') }}" aria-label="{{ __('ui.actions.delete') }}">
                                                <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>

            {{-- Follow-ups Card (Established Dvmsoft style) --}}
            @include('follow-ups._card', ['parent' => $workOrder, 'records' => $workOrder->followUpRecords, 'staff' => $staff, 'returnTo' => 'parent'])
        </div>

        {{-- Right 1/3 Sidebar --}}
        <div class="space-y-5 xl:col-span-1">

            {{-- Work Order Summary Card --}}
            <x-ui.card id="summary-card" class="p-4 sm:p-5 shadow-xs bg-white">
                <div class="flex items-center justify-between border-b border-line pb-3 mb-3">
                    <h2 class="text-sm font-bold text-ink">{{ __('filing.summary') }}</h2>
                    <x-ui.badge :tone="$workOrder->status->tone()" class="text-xs">
                        {{ $workOrder->status->label() }}
                    </x-ui.badge>
                </div>

                <dl class="space-y-3 text-xs">
                    <div>
                        <dt class="text-muted font-medium">{{ __('ui.work_orders.enquiry') }}</dt>
                        <dd class="mt-0.5 text-sm font-medium">
                            @if ($workOrder->enquiry)
                                <a href="{{ route($portal.'.enquiries.show', $workOrder->enquiry) }}" class="text-forest-800 hover:underline font-mono">
                                    {{ $workOrder->enquiry->displayIdentifier() }}
                                </a>
                            @else
                                <span class="text-stone-500">—</span>
                            @endif
                        </dd>
                    </div>

                    <div>
                        <dt class="text-muted font-medium">{{ __('ui.work_orders.client') }}</dt>
                        <dd class="mt-0.5 text-sm font-semibold text-ink">
                            @if ($workOrder->client)
                                <a href="{{ route($portal.'.clients.show', $workOrder->client) }}" class="text-forest-800 hover:underline">
                                    {{ $workOrder->client->legal_name }}
                                </a>
                            @else
                                <span class="text-stone-500">—</span>
                            @endif
                        </dd>
                    </div>

                    <div>
                        <dt class="text-muted font-medium">{{ __('ui.work_orders.unit') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $dash($workOrder->industryUnit?->name) }}</dd>
                    </div>

                    <div>
                        <dt class="text-muted font-medium">{{ __('ui.work_orders.service') }}</dt>
                        <dd class="mt-0.5 text-sm text-ink">{{ $workOrder->service?->code }} — {{ $dash($workOrder->service?->name) }}</dd>
                    </div>

                    <div class="grid grid-cols-2 gap-2 pt-1 border-t border-line/60">
                        <div>
                            <dt class="text-muted font-medium">{{ __('ui.work_orders.start_date') }}</dt>
                            <dd class="mt-0.5 text-xs font-semibold text-ink">{{ $workOrder->start_date?->format('d-m-Y') ?: '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted font-medium">{{ __('ui.work_orders.target_date') }}</dt>
                            <dd class="mt-0.5 text-xs font-semibold text-ink">{{ $workOrder->target_completion_date?->format('d-m-Y') ?: '—' }}</dd>
                        </div>
                    </div>

                    <div class="pt-1 border-t border-line/60 flex items-center justify-between">
                        <div>
                            <dt class="text-muted font-medium">{{ __('ui.work_orders.assignee') }}</dt>
                            <dd class="mt-0.5 text-xs font-semibold text-ink">{{ $workOrder->assignee?->name ?: __('ui.enquiries.unassigned') }}</dd>
                        </div>
                        @can('update', $workOrder)
                            <button type="button" @click="$dispatch('open-panel', 'assign-staff')" class="text-xs text-forest-800 hover:underline font-medium">
                                Reassign
                            </button>
                        @endcan
                    </div>

                    @if (filled($workOrder->internal_notes))
                        <div class="mt-2 rounded-md border border-line bg-canvas p-2.5">
                            <dt class="text-xs font-semibold text-muted uppercase tracking-wider">{{ __('ui.work_orders.notes') }}</dt>
                            <dd class="mt-1 text-xs text-ink whitespace-pre-line">{{ $workOrder->internal_notes }}</dd>
                        </div>
                    @endif
                </dl>
            </x-ui.card>

            {{-- Activity Timeline Card --}}
            <x-ui.card id="timeline-card" class="p-4 sm:p-5 shadow-xs bg-white" x-data="{ showAll: false }">
                <div class="flex items-center justify-between border-b border-line pb-3 mb-3">
                    <h2 class="text-sm font-bold text-ink">{{ __('ui.work_orders.timeline') }}</h2>
                    @if ($history->count() > 3)
                        <button type="button" @click="showAll = !showAll" class="text-xs font-semibold text-forest-800 hover:underline">
                            <span x-show="!showAll">{{ __('ui.work_orders.view_all_history', ['default' => 'View All']) }} ({{ $history->count() }})</span>
                            <span x-show="showAll" x-cloak>{{ __('ui.work_orders.show_recent', ['default' => 'Show Less']) }}</span>
                        </button>
                    @endif
                </div>

                @if ($history->isEmpty())
                    <p class="py-4 text-xs text-muted text-center">{{ __('ui.work_orders.no_timeline') }}</p>
                @else
                    <ol class="space-y-3.5">
                        @foreach ($history as $index => $log)
                            <li class="relative border-l-2 border-line pl-3.5 last:border-l-0"
                                @if ($index >= 3) x-show="showAll" x-cloak @endif>
                                <span class="absolute -left-1.5 top-1 h-2.5 w-2.5 rounded-full bg-forest-700 ring-2 ring-white"></span>
                                <p class="text-xs font-semibold text-ink leading-tight">{{ $log->label() }}</p>
                                @if (! empty($log->new_values['reason']))
                                    <p class="mt-0.5 text-xs text-muted italic">"{{ $log->new_values['reason'] }}"</p>
                                @endif
                                <p class="mt-1 text-xs text-muted">
                                    {{ $log->actor?->name ?? __('ui.audit.system') }} · {{ $log->created_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}
                                </p>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>
        </div>
    </div>

    {{-- 4. Bottom Section: Billing/Invoices --}}
    <div class="mt-6 grid gap-5">
        {{-- Invoices & Billing Table Card --}}
        @if (auth()->user()->hasPermission('invoices.view'))
            <x-ui.card id="invoices-card" class="p-4 sm:p-5 shadow-xs bg-white">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-3 mb-3">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-7 w-7 items-center justify-center rounded-md bg-forest-100 text-forest-800">
                            <x-ui.icon name="receipt" class="h-4 w-4" />
                        </span>
                        <h2 class="text-sm font-bold text-ink">{{ __('ui.invoices.title') }}</h2>
                        <span class="rounded-full bg-stone-100 px-2 py-0.5 text-xs font-semibold text-stone-700">{{ $invoices->count() }}</span>
                    </div>

                    @can('create', \App\Models\Invoice::class)
                        <x-ui.button size="sm" variant="secondary" :href="route($portal.'.invoices.create', ['work_order_id' => $workOrder->id])">
                            <x-ui.icon name="plus" class="h-3.5 w-3.5 mr-1" />
                            {{ __('ui.invoices.create') }}
                        </x-ui.button>
                    @endcan
                </div>

                @if ($invoices->isEmpty())
                    <p class="py-6 text-xs text-muted text-center">{{ __('ui.invoices.empty') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-xs text-left">
                            <thead class="border-b border-line text-muted uppercase font-semibold">
                                <tr>
                                    <th class="py-2 px-2">{{ __('ui.table.serial') }}</th>
                                    <th class="py-2 px-2">{{ __('ui.invoices.number') }}</th>
                                    <th class="py-2 px-2">{{ __('ui.invoices.invoice_date') }}</th>
                                    <th class="py-2 px-2 text-right">{{ __('ui.invoices.total') }}</th>
                                    <th class="py-2 px-2 text-right">{{ __('ui.invoices.balance') }}</th>
                                    <th class="py-2 px-2 text-center">{{ __('ui.status.label') }}</th>
                                    <th class="py-2 px-2 text-right">{{ __('ui.table.actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line/60">
                                @foreach ($invoices as $invoice)
                                    <tr class="hover:bg-forest-50/40">
                                        <td class="py-2 px-2 text-muted">{{ $loop->iteration }}</td>
                                        <td class="py-2 px-2 font-mono font-medium">
                                            <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="text-forest-800 hover:underline">
                                                {{ $invoice->invoice_number }}
                                            </a>
                                        </td>
                                        <td class="py-2 px-2">{{ $invoice->invoice_date?->format('d-m-Y') }}</td>
                                        <td class="py-2 px-2 text-right font-medium text-ink">{{ \App\Support\Money::inr($invoice->grand_total) }}</td>
                                        <td class="py-2 px-2 text-right font-semibold text-red-700">{{ \App\Support\Money::inr($invoice->balance_due) }}</td>
                                        <td class="py-2 px-2 text-center">
                                            <span class="inline-block rounded px-2 py-0.5 text-xs font-semibold {{ $invoice->status === \App\Enums\InvoiceStatus::Paid ? 'bg-emerald-100 text-emerald-800' : ($invoice->status === \App\Enums\InvoiceStatus::PartiallyPaid ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800') }}">
                                                {{ $invoice->status->label() }}
                                            </span>
                                        </td>
                                        <td class="py-2 px-2 text-right">
                                            <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="font-medium text-forest-800 hover:underline">
                                                {{ __('ui.actions.view') }}
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.card>
        @endif
    </div>

    {{-- ================= SLIDE-OVER PANELS & DRAWERS ================= --}}

    {{-- Panel 1: Change Status --}}
    @can('update', $workOrder)
        <x-ui.panel name="change-status" :title="__('ui.status.change')" variant="drawer" :open="$openStatus">
            <form method="post" action="{{ route($portal.'.work-orders.status', $workOrder) }}" class="grid gap-4" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['header-bar', 'summary-card', 'timeline-card'], @js(__('ui.work_orders.status_saved')), null, 'change-status'); }">
                @csrf
                <x-ui.select id="work-order-status-change" name="status" :label="__('ui.status.label')">
                    @foreach (\App\Enums\WorkOrderStatus::cases() as $option)
                        <option value="{{ $option->value }}" @selected($workOrder->status === $option)>{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
                <label class="flex items-start gap-2 text-sm text-ink cursor-pointer">
                    <input type="checkbox" name="confirm_status" value="1" class="mt-0.5 rounded border-line text-forest-700" @checked(old('confirm_status'))>
                    <span>{{ __('ui.status.confirm') }}</span>
                </label>
                @error('confirm_status')
                    <p class="text-xs text-red-700">{{ $message }}</p>
                @enderror
                <x-ui.button class="w-full">{{ __('ui.status.change') }}</x-ui.button>
            </form>
        </x-ui.panel>

        {{-- Panel 2: Assign Staff --}}
        <x-ui.panel name="assign-staff" :title="__('ui.enquiries.assign')" variant="drawer" :open="$openAssign">
            <form method="post" action="{{ route($portal.'.work-orders.assign', $workOrder) }}" class="grid gap-4" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['header-bar', 'summary-card', 'timeline-card'], @js(__('ui.work_orders.assignment_saved')), null, 'assign-staff'); }">
                @csrf
                <x-ui.select id="work-order-assign" name="assigned_to" :label="__('ui.work_orders.assignee')">
                    <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}" @selected((string) old('assigned_to', $workOrder->assigned_to) === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-ui.select>
                <label class="flex items-start gap-2 text-sm text-ink cursor-pointer">
                    <input type="checkbox" name="confirm_assignment" value="1" class="mt-0.5 rounded border-line text-forest-700" @checked(old('confirm_assignment'))>
                    <span>{{ __('ui.enquiries.confirm_assignment') }}</span>
                </label>
                @error('confirm_assignment')
                    <p class="text-xs text-red-700">{{ $message }}</p>
                @enderror
                <x-ui.button class="w-full">{{ __('ui.enquiries.assign') }}</x-ui.button>
            </form>
        </x-ui.panel>
    @endcan

    {{-- Panel 3: Add Master Document to Checklist --}}
    @if (auth()->user()->hasPermission('documents.collect'))
        <x-ui.panel name="add-document" :title="__('filing.add_document')" variant="drawer" :wide="true">
            <form
                method="post"
                action="{{ route($portal.'.work-orders.documents.store', $workOrder) }}"
                class="grid gap-4"
                x-data="{ submitting: false }"
                @submit.prevent="
                    if (!navigator.onLine) {
                        $dispatch('notify', { message: 'No internet connection. Please check your network and try again.' });
                        return;
                    }
                    if (submitting) return;
                    submitting = true;
                    fetch($el.action, {
                        method: 'POST',
                        body: new FormData($el),
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html, application/json' }
                    })
                    .then(async res => {
                        if (!res.ok) {
                            let errMessage = 'Failed to add document.';
                            try {
                                const errData = await res.json();
                                if (errData.message) errMessage = errData.message;
                                if (errData.errors) {
                                    const firstErr = Object.values(errData.errors)[0];
                                    if (firstErr && firstErr[0]) errMessage = firstErr[0];
                                }
                            } catch (_) {}
                            throw new Error(errMessage);
                        }
                        return res.text();
                    })
                    .then(html => {
                        const doc = new DOMParser().parseFromString(html, 'text/html');
                        const newDocs = doc.getElementById('documents-card');
                        const currentDocs = document.getElementById('documents-card');
                        if (newDocs && currentDocs) {
                            currentDocs.replaceWith(newDocs);
                            if (window.Alpine) { window.Alpine.initTree(newDocs); }
                        }
                        const newTimeline = doc.getElementById('timeline-card');
                        const currentTimeline = document.getElementById('timeline-card');
                        if (newTimeline && currentTimeline) {
                            currentTimeline.replaceWith(newTimeline);
                            if (window.Alpine) { window.Alpine.initTree(newTimeline); }
                        }
                        $dispatch('close-panel', 'add-document');
                        $el.reset();
                        $dispatch('notify', { message: '{{ __('filing.document_added') }}' });
                    })
                    .catch(err => {
                        console.error('Document addition failed:', err);
                        let userMessage = err.message || 'Failed to add document.';
                        if (err instanceof TypeError) {
                            userMessage = 'No internet connection. Please check your network and try again.';
                        }
                        $dispatch('notify', { message: userMessage });
                    })
                    .finally(() => { submitting = false; });
                "
            >
                @csrf
                <p class="text-xs text-muted">Select an approved master document to append to this work order checklist.</p>
                <x-ui.select name="master_document_id" id="add-master-document" :label="__('filing.add_document')">
                    <option value="">{{ __('filing.select_document', ['default' => 'Select a document...']) }}</option>
                    @foreach ($catalogue->groupBy(fn ($d) => $d->category?->name ?: __('filing.category')) as $categoryName => $docs)
                        <optgroup label="{{ $categoryName }}">
                            @foreach ($docs as $master)
                                <option value="{{ $master->id }}">{{ $master->name }} [{{ $master->code }}]</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </x-ui.select>
                <label class="flex items-center gap-2 text-sm text-ink cursor-pointer">
                    <input type="checkbox" name="is_required" value="1" checked class="rounded border-line text-forest-700">
                    {{ __('filing.required') }}
                </label>
                <x-ui.button class="w-full" ::disabled="submitting">
                    <span x-show="!submitting">{{ __('filing.add_document') }}</span>
                    <span x-show="submitting" x-cloak>Adding...</span>
                </x-ui.button>
            </form>
        </x-ui.panel>
    @endif

    {{-- Panel 4: Create Task --}}
    @if (auth()->user()->hasPermission('tasks.manage'))
        <x-ui.panel name="create-task" :title="__('filing.task')" variant="drawer" :open="$openTask">
            <form
                method="post"
                action="{{ route($portal.'.work-orders.tasks.store', $workOrder) }}"
                class="grid gap-3.5"
                x-data="{ submitting: false }"
                @submit.prevent="
                    if (!navigator.onLine) {
                        $dispatch('notify', { message: 'No internet connection. Please check your network and try again.' });
                        return;
                    }
                    if (submitting) return;
                    submitting = true;
                    fetch($el.action, {
                        method: 'POST',
                        body: new FormData($el),
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html, application/json' }
                    })
                    .then(async res => {
                        if (!res.ok) {
                            let errMessage = 'Failed to create task.';
                            try {
                                const errData = await res.json();
                                if (errData.message) errMessage = errData.message;
                                if (errData.errors) {
                                    const firstErr = Object.values(errData.errors)[0];
                                    if (firstErr && firstErr[0]) errMessage = firstErr[0];
                                }
                            } catch (_) {}
                            throw new Error(errMessage);
                        }
                        return res.text();
                    })
                    .then(html => {
                        const doc = new DOMParser().parseFromString(html, 'text/html');
                        const newTasks = doc.getElementById('tasks-card');
                        const currentTasks = document.getElementById('tasks-card');
                        if (newTasks && currentTasks) {
                            currentTasks.replaceWith(newTasks);
                            if (window.Alpine) { window.Alpine.initTree(newTasks); }
                        }
                        const newTimeline = doc.getElementById('timeline-card');
                        const currentTimeline = document.getElementById('timeline-card');
                        if (newTimeline && currentTimeline) {
                            currentTimeline.replaceWith(newTimeline);
                            if (window.Alpine) { window.Alpine.initTree(newTimeline); }
                        }
                        $dispatch('close-panel', 'create-task');
                        $el.reset();
                        $dispatch('notify', { message: '{{ __('filing.task_saved') }}' });
                    })
                    .catch(err => {
                        console.error('Task creation failed:', err);
                        let userMessage = err.message || 'Failed to create task.';
                        if (err instanceof TypeError) {
                            userMessage = 'No internet connection. Please check your network and try again.';
                        }
                        $dispatch('notify', { message: userMessage });
                    })
                    .finally(() => { submitting = false; });
                "
            >
                @csrf
                <input type="hidden" name="status" value="todo">
                <x-ui.input name="title" id="task-title" :label="__('filing.task')" required placeholder="Enter task title" />
                <x-ui.select name="priority" id="task-priority" :label="__('filing.priority')">
                    @foreach (\App\Enums\TaskPriority::cases() as $priority)
                        <option value="{{ $priority->value }}">{{ $priority->label() }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select name="assigned_to" id="task-owner" :label="__('ui.work_orders.assignee')">
                    <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.button class="w-full mt-2" ::disabled="submitting">
                    <span x-show="!submitting">{{ __('filing.save') }}</span>
                    <span x-show="submitting" x-cloak>Saving...</span>
                </x-ui.button>
            </form>
        </x-ui.panel>
    @endif

    {{-- Panel 5: Add / Repeat Stage --}}
    @if (auth()->user()->hasPermission('work-orders.manage'))
        <x-ui.panel name="add-stage" :title="__('filing.add_repeat_stage')" variant="drawer">
            <form method="post" action="{{ route($portal.'.work-orders.stages.store', $workOrder) }}" class="grid gap-4" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_added')), null, 'add-stage'); }">
                @csrf
                <p class="text-xs text-muted">Repeat a previous stage (e.g. Scrutiny) or introduce a new stage into this work order process.</p>
                <div>
                    <label class="block text-xs font-semibold text-ink mb-1">{{ __('filing.stage_select') }}</label>
                    <select name="existing_stage_id" class="w-full rounded-md border border-line px-3 py-2 text-sm text-ink" onchange="if(this.value){document.getElementById('drawer-custom-stage-name').value=''}">
                        <option value="">{{ __('filing.custom_or_select') }}</option>
                        @foreach ($stages->unique('name') as $s)
                            <option value="{{ $s->id }}">{{ $s->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-ink mb-1">{{ __('filing.or_custom_name') }}</label>
                    <input type="text" name="name" id="drawer-custom-stage-name" placeholder="{{ __('filing.stage_name_placeholder') }}" class="w-full rounded-md border border-line px-3 py-2 text-sm text-ink">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-ink mb-1">{{ __('filing.reason_optional') }}</label>
                    <input type="text" name="notes" placeholder="Reason / notes (e.g. query from board)" class="w-full rounded-md border border-line px-3 py-2 text-sm text-ink">
                </div>
                <x-ui.button class="w-full mt-2">{{ __('filing.add_stage_btn') }}</x-ui.button>
            </form>
        </x-ui.panel>

        <div id="stage-drawers">
            {{-- Panel 6: View All Stages Full List --}}
            <x-ui.panel name="all-stages" :title="__('filing.process') . ' — All Stages (' . $stages->count() . ')'" variant="drawer" :wide="true">
                <div class="space-y-3">
                    @foreach ($stages as $stage)
                        @php
                            $isCompleted = in_array($stage->state, [\App\Enums\StageState::Completed, \App\Enums\StageState::Skipped], true);
                            $isCurrent = $current && $current->id === $stage->id;
                        @endphp
                        <div class="p-3.5 rounded-lg border {{ $isCurrent ? 'border-forest-700 bg-forest-50/70' : ($isCompleted ? 'border-emerald-200 bg-emerald-50/30' : 'border-line bg-white') }}">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="inline-flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold {{ $isCompleted ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-forest-800 text-white' : 'bg-stone-200 text-stone-700') }}">
                                        {{ $stage->sequence }}
                                    </span>
                                    <div>
                                        <h4 class="text-sm font-bold text-ink">{{ $stage->name }}</h4>
                                        <p class="text-xs text-muted">
                                            {{ $stage->state->label() }}
                                            @if ($stage->completed_at)
                                                · Completed {{ $stage->completed_at->format('d-m-Y H:i') }}
                                            @elseif ($stage->started_at)
                                                · Started {{ $stage->started_at->format('d-m-Y H:i') }}
                                            @endif
                                            @if ($stage->notes)
                                                · Note: {{ $stage->notes }}
                                            @endif
                                        </p>
                                    </div>
                                </div>
                                <x-ui.badge :tone="$stage->state === \App\Enums\StageState::Completed ? 'success' : ($stage->state === \App\Enums\StageState::InProgress ? 'warning' : 'neutral')">
                                    {{ $stage->state->label() }}
                                </x-ui.badge>
                            </div>

                            {{-- Operations --}}
                            <div class="mt-3 flex flex-wrap items-center gap-2 pt-2 border-t border-line/60">
                                @if ($stage->state === \App\Enums\StageState::Completed)
                                    <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated'))); }">
                                        @csrf
                                        <input type="hidden" name="state" value="in_progress">
                                        <x-ui.button size="sm" variant="secondary" class="text-amber-800">{{ __('filing.mark_undone') }}</x-ui.button>
                                    </form>
                                @else
                                    <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated'))); }">
                                        @csrf
                                        <input type="hidden" name="state" value="completed">
                                        <x-ui.button size="sm">{{ __('filing.mark_done') }}</x-ui.button>
                                    </form>
                                @endif

                                <form method="post" action="{{ route($portal.'.work-orders.stages.repeat', [$workOrder, $stage]) }}" class="inline" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_repeated'))); }">
                                    @csrf
                                    <x-ui.button size="sm" variant="secondary">{{ __('filing.repeat') }}</x-ui.button>
                                </form>

                                <form method="post" action="{{ route($portal.'.work-orders.stages.destroy', [$workOrder, $stage]) }}" class="inline ml-auto" onsubmit="if (!confirm(@js(__('ui.table.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_deleted'))); }">
                                    @csrf
                                    @method('delete')
                                    <x-ui.button size="sm" variant="danger">{{ __('ui.actions.delete') }}</x-ui.button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-ui.panel>

            {{-- Individual Stage Details Drawers --}}
            @foreach ($stages as $stage)
                @php
                    $isCompleted = in_array($stage->state, [\App\Enums\StageState::Completed, \App\Enums\StageState::Skipped], true);
                    $isCurrent = $current && $current->id === $stage->id;
                @endphp
                <x-ui.panel name="stage-{{ $stage->id }}" :title="$stage->sequence . '. ' . $stage->name" variant="drawer">
                    <div class="space-y-4 text-xs">
                        <div class="rounded-lg border border-line bg-canvas p-3 space-y-2">
                            <div class="flex justify-between items-center">
                                <span class="text-muted">{{ __('ui.status.label') }}:</span>
                                <x-ui.badge :tone="$stage->state->tone()">
                                    {{ $stage->state->label() }}
                                </x-ui.badge>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-muted">Sequence:</span>
                                <span class="font-bold text-ink">#{{ $stage->sequence }}@if ($stage->is_optional) · {{ __('filing.optional') }}@endif</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-muted">{{ __('filing.assigned_staff') }}:</span>
                                <span class="font-medium text-ink">{{ $stage->assignee?->name ?: __('ui.enquiries.unassigned') }}</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-muted">Started:</span>
                                <span class="font-medium text-ink">{{ $stage->started_at?->format('d-m-Y H:i') ?: '—' }}</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-muted">Completed:</span>
                                <span class="font-medium text-ink">{{ $stage->completed_at?->format('d-m-Y H:i') ?: '—' }}</span>
                            </div>
                            @if ($stage->skip_reason)
                                <div class="border-t border-line/60 pt-2">
                                    <span class="text-muted block mb-0.5">{{ __('filing.skip_reason_label') }}:</span>
                                    <span class="font-medium text-ink whitespace-pre-line">{{ $stage->skip_reason }}</span>
                                </div>
                            @endif
                            @if ($stage->notes)
                                <div class="border-t border-line/60 pt-2">
                                    <span class="text-muted block mb-0.5">Notes / Query:</span>
                                    <span class="font-medium text-ink whitespace-pre-line">{{ $stage->notes }}</span>
                                </div>
                            @endif
                        </div>

                        {{-- Actions --}}
                        <div class="space-y-2 pt-2">
                            <h4 class="font-semibold text-stone-700 uppercase tracking-wider text-xs">Stage Actions</h4>

                            @if ($stage->state === \App\Enums\StageState::Completed)
                                <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated')), null, 'stage-{{ $stage->id }}'); }">
                                    @csrf
                                    <input type="hidden" name="state" value="in_progress">
                                    <x-ui.button variant="secondary" class="w-full text-amber-800">
                                        {{ __('filing.mark_undone') }}
                                    </x-ui.button>
                                </form>
                            @else
                                <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated')), null, 'stage-{{ $stage->id }}'); }">
                                    @csrf
                                    <input type="hidden" name="state" value="completed">
                                    <x-ui.button class="w-full">
                                        {{ __('filing.mark_done') }}
                                    </x-ui.button>
                                </form>

                                <form method="post" action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}" class="mt-2" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated')), null, 'stage-{{ $stage->id }}'); }">
                                    @csrf
                                    <input type="hidden" name="state" value="completed">
                                    <input type="hidden" name="advance" value="1">
                                    <x-ui.button variant="secondary" class="w-full">
                                        {{ __('filing.advance') }} &rarr;
                                    </x-ui.button>
                                </form>
                            @endif

                            {{-- Full Stage Update: State, Assigned Staff, Notes, Block / Skip Reasons --}}
                            <form
                                method="post"
                                action="{{ route($portal.'.work-orders.stages.update', [$workOrder, $stage]) }}"
                                class="mt-4 border-t border-line pt-3 space-y-2.5"
                                x-data="{ state: '{{ $stage->state->value }}' }"
                                onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_updated')), null, 'stage-{{ $stage->id }}'); }"
                            >
                                @csrf
                                <div>
                                    <label class="block text-muted font-medium mb-1">{{ __('ui.status.label') }}</label>
                                    <select name="state" x-model="state" class="w-full rounded border border-line px-2.5 py-1.5 text-xs text-ink bg-white">
                                        @foreach (\App\Enums\StageState::cases() as $option)
                                            @if ($option !== \App\Enums\StageState::Skipped || $stage->is_optional)
                                                <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                </div>

                                <div>
                                    <label class="block text-muted font-medium mb-1">{{ __('filing.assigned_staff') }}</label>
                                    <select name="assigned_to" class="w-full rounded border border-line px-2.5 py-1.5 text-xs text-ink bg-white">
                                        <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                                        @if ($stage->assignee && ! $staff->contains('id', $stage->assigned_to))
                                            <option value="{{ $stage->assignee->id }}" selected>{{ $stage->assignee->name }}</option>
                                        @endif
                                        @foreach ($staff as $person)
                                            <option value="{{ $person->id }}" @selected((int) $stage->assigned_to === (int) $person->id)>{{ $person->name }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                @if ($stage->is_optional)
                                    <div x-show="state === 'skipped'" x-cloak>
                                        <label class="block text-muted font-medium mb-1">{{ __('filing.skip_reason_label') }} *</label>
                                        <input
                                            type="text"
                                            name="skip_reason"
                                            value="{{ $stage->skip_reason }}"
                                            x-bind:required="state === 'skipped'"
                                            placeholder="{{ __('filing.skip_reason') }}"
                                            class="w-full rounded border border-line px-2.5 py-1.5 text-xs text-ink"
                                        >
                                    </div>
                                @endif

                                <div>
                                    <label class="block text-muted font-medium mb-1">
                                        {{ __('filing.notes') }}
                                        <span x-show="state === 'blocked'" x-cloak class="text-red-700 font-semibold">*</span>
                                    </label>
                                    <textarea
                                        name="notes"
                                        rows="2"
                                        x-bind:required="state === 'blocked'"
                                        placeholder="Stage notes or blocking reason"
                                        class="w-full rounded border border-line px-2.5 py-1.5 text-xs text-ink"
                                    >{{ $stage->notes }}</textarea>
                                    <p x-show="state === 'blocked'" x-cloak class="mt-0.5 text-[11px] text-red-700">{{ __('filing.block_reason') }}</p>
                                </div>

                                <x-ui.button variant="secondary" size="sm" class="w-full">
                                    {{ __('filing.update_stage') }}
                                </x-ui.button>
                            </form>

                            {{-- Repeat this stage --}}
                            <form method="post" action="{{ route($portal.'.work-orders.stages.repeat', [$workOrder, $stage]) }}" class="mt-4 border-t border-line pt-3" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_repeated')), null, 'stage-{{ $stage->id }}'); }">
                                @csrf
                                <label class="block text-muted font-medium mb-1">{{ __('filing.repeat_stage') }} ({{ __('filing.reason_optional') }}):</label>
                                <input type="text" name="notes" placeholder="e.g. Scrutiny query raised by board" class="w-full rounded border border-line px-2.5 py-1.5 text-xs mb-2 text-ink">
                                <x-ui.button variant="secondary" size="sm" class="w-full">
                                    {{ __('filing.repeat_stage') }}
                                </x-ui.button>
                            </form>

                            {{-- Delete stage --}}
                            <form method="post" action="{{ route($portal.'.work-orders.stages.destroy', [$workOrder, $stage]) }}" class="mt-4 border-t border-line pt-3 text-right" onsubmit="if (!confirm(@js(__('ui.table.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['process-tracker-card', 'stage-drawers', 'timeline-card'], @js(__('filing.stage_deleted')), null, 'stage-{{ $stage->id }}'); }">
                                @csrf
                                @method('delete')
                                <x-ui.button variant="danger" size="sm" class="w-full">
                                    {{ __('ui.actions.delete') }} {{ __('filing.stage') }}
                                </x-ui.button>
                            </form>
                        </div>

                        {{-- Stage History Timeline --}}
                        <div class="border-t border-line pt-3 space-y-2">
                            <h4 class="font-semibold text-stone-700 uppercase tracking-wider text-xs">{{ __('filing.stage_history') }}</h4>
                            @if ($stage->history->isEmpty())
                                <p class="text-xs text-muted">{{ __('filing.no_stage_history') }}</p>
                            @else
                                <div class="space-y-2">
                                    @foreach ($stage->history->sortByDesc('id') as $entry)
                                        <div class="rounded border border-line/70 bg-canvas/50 p-2.5 space-y-1">
                                            <div class="flex flex-wrap items-center justify-between gap-1">
                                                <span class="font-semibold text-ink">
                                                    {{ $entry->from_state ? $entry->from_state->label() : 'Initial' }}
                                                    &rarr;
                                                    {{ $entry->to_state->label() }}
                                                </span>
                                                <span class="text-[11px] text-muted">{{ $entry->created_at?->format('d-m-Y H:i') }}</span>
                                            </div>
                                            <div class="text-[11px] text-muted">
                                                {{ $entry->actor?->name ?? 'System' }}
                                            </div>
                                            @if ($entry->notes)
                                                <p class="text-xs text-stone-700 whitespace-pre-line">{{ $entry->notes }}</p>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </x-ui.panel>
            @endforeach
        </div>
    @endif

    {{-- Helper Script for Instant Asynchronous Page Swaps --}}
    <script>
        /**
         * Shared network-aware async form submit helper.
         * On network failure (offline), shows an error toast and reverts UI — never silently passes.
         * On server error (4xx/5xx), shows the server's error message.
         * On success, swaps the given card sections in-place without a page reload.
         */
        window.asyncSwapCards = function(form, cardIds, successMessage, submitter = null, closePanelName = null) {
            if (!navigator.onLine) {
                if (window.dispatchEvent) {
                    window.dispatchEvent(new CustomEvent('notify', { detail: { message: 'No internet connection. Please check your network and try again.' } }));
                }
                return;
            }
            if (!form || !form.action) return;
            if (form._submitting) return;
            form._submitting = true;

            const ids = Array.isArray(cardIds) ? cardIds : [cardIds];
            const elementsToDim = ids.map(id => document.getElementById(id)).filter(Boolean);
            elementsToDim.forEach(el => {
                el.style.transition = 'opacity 0.15s ease';
                el.style.opacity = '0.55';
            });

            const formData = submitter ? new FormData(form, submitter) : new FormData(form);
            if (submitter && submitter.name && !formData.has(submitter.name)) {
                formData.append(submitter.name, submitter.value);
            }

            // Capture the current state of any checkboxes in the form so we can revert on failure
            const checkboxStates = [];
            form.querySelectorAll('input[type="checkbox"]').forEach(cb => {
                checkboxStates.push({ el: cb, checked: cb.checked });
            });

            fetch(form.action, {
                method: form.method || 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html, application/json' }
            })
            .then(async res => {
                if (!res.ok) {
                    let errMessage = 'Action could not be completed.';
                    try {
                        const errData = await res.json();
                        if (errData.message) errMessage = errData.message;
                        if (errData.errors) {
                            const firstErr = Object.values(errData.errors)[0];
                            if (firstErr && firstErr[0]) errMessage = firstErr[0];
                        }
                    } catch (_) {}
                    throw new Error(errMessage);
                }
                return res.text();
            })
            .then(html => {
                const doc = new DOMParser().parseFromString(html, 'text/html');
                ids.forEach(id => {
                    const newEl = doc.getElementById(id);
                    const curEl = document.getElementById(id);
                    if (newEl && curEl) {
                        curEl.replaceWith(newEl);
                        if (window.Alpine) { window.Alpine.initTree(newEl); }
                    }
                });
                if (closePanelName) {
                    window.dispatchEvent(new CustomEvent('close-panel', { detail: closePanelName }));
                    window.dispatchEvent(new CustomEvent('close-panel'));
                }
                if (successMessage && window.dispatchEvent) {
                    window.dispatchEvent(new CustomEvent('notify', { detail: { message: successMessage } }));
                }
            })
            .catch(err => {
                // Revert checkbox visual state on any failure (network or server error)
                checkboxStates.forEach(({ el, checked }) => {
                    if (el && el.isConnected) { el.checked = checked; }
                });

                let userMessage = err.message || 'Action could not be completed.';
                // Detect network failure (offline) explicitly
                if (err instanceof TypeError && (err.message.includes('fetch') || err.message.includes('network') || err.message.includes('NetworkError'))) {
                    userMessage = 'No internet connection. Please check your network and try again.';
                }
                console.error('Async submit failed:', err);
                if (window.dispatchEvent) {
                    window.dispatchEvent(new CustomEvent('notify', { detail: { message: userMessage } }));
                }
            })
            .finally(() => {
                form._submitting = false;
                elementsToDim.forEach(el => {
                    if (el && el.isConnected) {
                        el.style.opacity = '';
                    }
                });
            });
        };

        window.addEventListener('offline', () => {
            if (window.dispatchEvent) {
                window.dispatchEvent(new CustomEvent('notify', { detail: { message: 'You are currently offline. An active connection is required to make changes.' } }));
            }
        });

        window.addEventListener('online', () => {
            if (window.dispatchEvent) {
                window.dispatchEvent(new CustomEvent('notify', { detail: { message: 'Connection restored. You are back online.' } }));
            }
        });
    </script>
@endsection
