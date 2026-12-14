@php
    $portal = auth()->user()->portal->value;
    $rev = $template->currentRevision;
@endphp

@extends('layouts.app')

@section('title', $template->name)

@section('content')
    <nav class="mb-3 text-sm text-muted">
        <a href="{{ route($portal.'.client-info-templates.index') }}" class="text-forest-800 hover:underline">{{ __('ui.nav.items.client_info_templates') }}</a>
        <span class="px-1">/</span>
        <span>{{ $template->code }}</span>
    </nav>

    <x-ui.page-header :title="$template->name" :description="$template->applicabilityLabel()">
        <x-slot:actions>
            <x-ui.badge :tone="$template->status->tone()">{{ $template->status->label() }}</x-ui.badge>
            @if ($rev)
                <x-ui.button variant="secondary" :href="route($portal.'.client-info-templates.preview-saved', $template)" target="_blank">
                    {{ __('ui.client_info_templates.preview_pdf') }}
                </x-ui.button>
            @endif
            @if (auth()->user()->hasPermission('services.manage'))
                <x-ui.button variant="secondary" :href="route($portal.'.client-info-templates.edit', $template)">Edit (New Revision)</x-ui.button>
                <form method="post" action="{{ route($portal.'.client-info-templates.status', $template) }}" class="inline">
                    @csrf
                    <input type="hidden" name="status" value="{{ $template->status === \App\Enums\RecordStatus::Active ? 'inactive' : 'active' }}">
                    <x-ui.button variant="secondary" type="submit">
                        {{ $template->status === \App\Enums\RecordStatus::Active ? 'Deactivate' : 'Activate' }}
                    </x-ui.button>
                </form>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-5 lg:grid-cols-3">
        <div class="space-y-5 lg:col-span-2">
            @if ($rev)
                <x-ui.card class="p-4 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-3">
                        <div>
                            <h2 class="text-sm font-semibold text-ink">Current Revision: {{ $rev->label() }}</h2>
                            @if ($rev->header_subtitle)
                                <p class="text-xs text-muted mt-0.5">{{ $rev->header_subtitle }}</p>
                            @endif
                        </div>
                        <span class="text-xs text-muted">{{ $rev->created_at?->format('d-m-Y H:i') }} @if ($rev->creator)· {{ $rev->creator->name }}@endif</span>
                    </div>

                    @if ($rev->feeBands->isNotEmpty())
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wide text-muted mb-2">{{ $rev->fee_structure_title }} {{ $rev->fee_structure_subtitle }}</h3>
                            <x-ui.table>
                                <x-slot:head>
                                    <th class="px-3 py-2 font-medium">Type</th>
                                    <th class="px-3 py-2 font-medium">Label</th>
                                    <th class="px-3 py-2 font-medium">Investment Range (Lakhs)</th>
                                    <th class="px-3 py-2 font-medium">Term</th>
                                    <th class="px-3 py-2 font-medium text-right">Amount</th>
                                </x-slot:head>
                                @foreach ($rev->feeBands as $band)
                                    <tr>
                                        <td class="px-3 py-2 text-xs text-muted">{{ $band->band_type }}</td>
                                        <td class="px-3 py-2 text-sm font-medium">{{ $band->label }}</td>
                                        <td class="px-3 py-2 text-xs text-muted">
                                            @if ($band->band_type === 'investment_slab')
                                                {{ $band->min_inclusive ? '[' : '(' }}{{ $band->min_investment_lakhs }} - {{ $band->max_investment_lakhs ?? '∞' }}{{ $band->max_inclusive ? ']' : ')' }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="px-3 py-2 text-xs text-muted">{{ $band->term_label ?: '—' }}</td>
                                        <td class="px-3 py-2 text-right font-semibold">{{ \App\Support\Money::inr($band->amount) }}</td>
                                    </tr>
                                @endforeach
                            </x-ui.table>
                            @if ($rev->fee_structure_note)
                                <p class="mt-2 text-xs text-muted">{{ $rev->fee_structure_note }}</p>
                            @endif
                        </div>
                    @endif

                    <div class="space-y-3 border-t border-line pt-3">
                        @foreach ($rev->sections as $section)
                            <div class="rounded border border-line bg-canvas/40 p-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="font-semibold text-sm text-ink">
                                        @if ($section->annexure_label)
                                            <span class="mr-1.5 rounded bg-forest-100 px-1.5 py-0.5 text-[11px] text-forest-900">{{ $section->annexure_label }}</span>
                                        @endif
                                        {{ $section->heading }}
                                    </div>
                                    <div class="flex gap-1.5 text-[11px]">
                                        @if ($section->is_optional)
                                            <span class="rounded bg-stone-100 px-1.5 py-0.5 text-stone-700">Optional</span>
                                        @endif
                                        <span class="rounded px-1.5 py-0.5 {{ $section->is_visible ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700' }}">
                                            {{ $section->is_visible ? 'Visible' : 'Hidden' }}
                                        </span>
                                    </div>
                                </div>
                                @php $content = $section->content_json ?? []; @endphp
                                @if ($section->subheading)
                                    <p class="mt-1 text-xs font-medium text-muted">{{ $section->subheading }}</p>
                                @endif
                                @if (! empty($content['document_items']))
                                    <ol class="mt-2 space-y-1 text-xs text-ink">
                                        @foreach ($content['document_items'] as $docIdx => $doc)
                                            <li class="grid grid-cols-[1.6rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                <span class="font-mono font-semibold text-muted tabular-nums text-right">{{ $docIdx + 1 }}.</span>
                                                <div>
                                                    <span class="font-medium">{{ $doc['title'] }}</span>
                                                    @if (! empty($doc['note']))
                                                        <div class="text-muted mt-0.5">{{ $doc['note'] }}</div>
                                                    @endif
                                                </div>
                                            </li>
                                        @endforeach
                                    </ol>
                                @endif
                                @if (! empty($content['blocks']))
                                    <div class="mt-2 space-y-2 text-xs text-ink">
                                        @foreach ($content['blocks'] as $blk)
                                            @php $bt = $blk['type'] ?? ''; @endphp
                                            @if ($bt === 'heading')
                                                <div class="font-semibold {{ ($blk['level'] ?? 'subheading') === 'heading' ? 'text-sm text-ink' : 'text-xs text-forest-900 border-b border-line pb-0.5' }}">{{ $blk['text'] ?? '' }}</div>
                                            @elseif ($bt === 'paragraph')
                                                <p class="whitespace-pre-line">{{ $blk['text'] ?? '' }}</p>
                                            @elseif ($bt === 'notes')
                                                <div class="rounded border border-amber-200 bg-amber-50/70 p-2">
                                                    @if (! empty($blk['title']))<div class="font-semibold text-amber-900">{{ $blk['title'] }}</div>@endif
                                                    @if (! empty($blk['text']))<p class="whitespace-pre-line text-amber-950">{{ $blk['text'] }}</p>@endif
                                                </div>
                                            @elseif ($bt === 'bullet_list' && ! empty($blk['items']))
                                                <ul class="space-y-0.5">
                                                    @foreach ($blk['items'] as $it)
                                                        <li class="grid grid-cols-[1rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                            <span class="text-center text-muted">&bull;</span>
                                                            <span class="whitespace-pre-line">{{ $it }}</span>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @elseif ($bt === 'numbered_list' && ! empty($blk['items']))
                                                <ol class="space-y-0.5">
                                                    @foreach ($blk['items'] as $itIdx => $it)
                                                        <li class="grid grid-cols-[1.6rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                            <span class="font-mono text-muted tabular-nums text-right">{{ $itIdx + 1 }}.</span>
                                                            <span class="whitespace-pre-line">{{ $it }}</span>
                                                        </li>
                                                    @endforeach
                                                </ol>
                                            @elseif ($bt === 'table')
                                                <div class="overflow-x-auto rounded border border-line bg-white">
                                                    @if (! empty($blk['title']))<div class="px-2 py-1 font-semibold border-b border-line bg-canvas">{{ $blk['title'] }}</div>@endif
                                                    <table class="w-full text-left text-xs">
                                                        @if (! empty($blk['columns']))
                                                            <thead class="bg-canvas border-b border-line"><tr>@foreach ($blk['columns'] as $c)<th class="px-2 py-1 font-semibold">{{ $c }}</th>@endforeach</tr></thead>
                                                        @endif
                                                        <tbody class="divide-y divide-line">
                                                            @foreach ($blk['rows'] ?? [] as $r)
                                                                <tr>@foreach ($r as $cell)<td class="px-2 py-1">{{ $cell }}</td>@endforeach</tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @elseif ($bt === 'fee_structure')
                                                <div class="rounded border border-forest-200 bg-white p-2 space-y-1.5">
                                                    @if (! empty($blk['title']))<div class="font-semibold text-forest-900">{{ $blk['title'] }}</div>@endif
                                                    @if (! empty($blk['subtitle']))<div class="text-[11px] text-muted">{{ $blk['subtitle'] }}</div>@endif
                                                    @if (($blk['format'] ?? '') === 'text' && ! empty($blk['text']))
                                                        <p class="whitespace-pre-line">{{ $blk['text'] }}</p>
                                                    @elseif (($blk['format'] ?? '') === 'table')
                                                        <table class="w-full text-left text-xs border border-line">
                                                            @if (! empty($blk['columns']))<thead class="bg-canvas border-b border-line"><tr>@foreach ($blk['columns'] as $c)<th class="px-2 py-1 font-semibold">{{ $c }}</th>@endforeach</tr></thead>@endif
                                                            <tbody class="divide-y divide-line">@foreach ($blk['rows'] ?? [] as $r)<tr>@foreach ($r as $cell)<td class="px-2 py-1">{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
                                                        </table>
                                                    @elseif (! empty($blk['fee_rows']))
                                                        <table class="w-full text-left text-xs border border-line">
                                                            <tbody class="divide-y divide-line">@foreach ($blk['fee_rows'] as $fr)<tr><td class="px-2 py-1 font-medium">{{ $fr['label'] ?? '' }}</td><td class="px-2 py-1 text-muted">{{ $fr['note'] ?? '' }}</td><td class="px-2 py-1 text-right font-semibold">{{ $fr['amount'] ?? '' }}</td></tr>@endforeach</tbody>
                                                        </table>
                                                    @endif
                                                    @if (! empty($blk['note']))<p class="text-[11px] text-muted">{{ $blk['note'] }}</p>@endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @else
                                    @foreach ($content['paragraphs'] ?? [] as $para)
                                        <p class="mt-1.5 text-xs text-ink">{{ $para }}</p>
                                    @endforeach
                                    @if (! empty($content['bullets']))
                                        <ul class="mt-1.5 space-y-1 text-xs text-ink">
                                            @foreach ($content['bullets'] as $b)
                                                <li class="grid grid-cols-[1rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                    <span class="text-center text-muted">&bull;</span>
                                                    <span class="whitespace-pre-line">{{ $b }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @if (! empty($content['numbered_points']))
                                        <ol class="mt-1.5 space-y-1 text-xs text-ink">
                                            @foreach ($content['numbered_points'] as $nIdx => $n)
                                                <li class="grid grid-cols-[1.6rem_minmax(0,1fr)] items-baseline gap-x-1.5">
                                                    <span class="font-mono text-muted tabular-nums text-right">{{ $nIdx + 1 }}.</span>
                                                    <span class="whitespace-pre-line">{{ $n }}</span>
                                                </li>
                                            @endforeach
                                        </ol>
                                    @endif
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif
        </div>

        <div class="space-y-4">
            <x-ui.card class="p-4">
                <h2 class="text-sm font-semibold text-ink border-b border-line pb-2 mb-3">Immutable Revision History</h2>
                <div class="space-y-2.5 text-xs">
                    @foreach ($template->revisions as $revision)
                        <div class="rounded border p-2.5 {{ (int) $template->current_revision_id === (int) $revision->id ? 'border-forest-700 bg-forest-50/50' : 'border-line bg-white' }}">
                            <div class="flex items-center justify-between">
                                <span class="font-mono font-bold text-ink">{{ $revision->label() }}</span>
                                @if ((int) $template->current_revision_id === (int) $revision->id)
                                    <x-ui.badge tone="success">Current</x-ui.badge>
                                @endif
                            </div>
                            <div class="mt-1 text-muted">{{ $revision->created_at?->format('d-m-Y H:i') }} · {{ $revision->creator?->name ?? 'System' }}</div>
                            @if ($revision->change_notes)
                                <p class="mt-1 text-ink">{{ $revision->change_notes }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        </div>
    </div>
@endsection
