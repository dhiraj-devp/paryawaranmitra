@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', __('ui.nav.items.client_info_templates'))

@section('content')
    <x-ui.page-header :title="__('ui.nav.items.client_info_templates')" description="Reusable versioned templates for automated Client Information PDFs by service, application type, and activity.">
        <x-slot:actions>
            @if (auth()->user()->hasPermission('services.manage'))
                <x-ui.button :href="route($portal.'.client-info-templates.create')">New Template</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.card class="mb-4 p-4">
        <form method="get" class="grid gap-3 md:grid-cols-[minmax(0,1fr)_14rem_10rem_auto] md:items-end">
            <x-ui.input id="tpl-search" :label="__('ui.header.search')" type="search" name="q" :value="$search" placeholder="Code, template name, application type or activity" />
            <x-ui.select id="tpl-service" name="service_id" :label="__('ui.enquiries.service')">
                <option value="">{{ __('ui.enquiries.all_services') }}</option>
                @foreach ($services as $srv)
                    <option value="{{ $srv->id }}" @selected((string) $serviceId === (string) $srv->id)>{{ $srv->code }} — {{ $srv->name }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select id="tpl-status" name="status" :label="__('ui.status.label')">
                <option value="">{{ __('ui.status.all') }}</option>
                @foreach (\App\Enums\RecordStatus::cases() as $opt)
                    <option value="{{ $opt->value }}" @selected($status === $opt->value)>{{ $opt->label() }}</option>
                @endforeach
            </x-ui.select>
            <div class="flex gap-2">
                <x-ui.button variant="secondary">{{ __('ui.enquiries.filter') }}</x-ui.button>
                <a href="{{ route($portal.'.client-info-templates.index') }}" class="inline-flex items-center rounded-md border border-line px-3 py-2 text-sm text-muted hover:bg-canvas hover:text-ink">{{ __('ui.common.clear') }}</a>
            </div>
        </form>
    </x-ui.card>

    <x-ui.card>
        @if ($templates->isEmpty())
            <x-ui.empty-state title="No Client Information templates found." />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">Code</th>
                    <th class="px-4 py-3 font-medium">Template Name</th>
                    <th class="px-4 py-3 font-medium">Service &amp; Applicability</th>
                    <th class="px-4 py-3 font-medium">Current Revision</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($templates as $tpl)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 font-mono text-xs font-semibold text-ink">
                            <a href="{{ route($portal.'.client-info-templates.show', $tpl) }}" class="text-forest-800 hover:underline">{{ $tpl->code }}</a>
                        </td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.client-info-templates.show', $tpl) }}" class="font-medium text-ink hover:underline">{{ $tpl->name }}</a>
                            @if ($tpl->is_default)
                                <span class="ml-1.5 inline-block rounded bg-forest-100 px-1.5 py-0.5 text-[10px] font-semibold text-forest-800">Default</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs text-muted">{{ $tpl->applicabilityLabel() }}</td>
                        <td class="px-4 py-3 font-mono text-xs">
                            {{ $tpl->currentRevision?->label() ?? '—' }}
                            <span class="text-muted">({{ $tpl->revisions_count }} rev)</span>
                        </td>
                        <td class="px-4 py-3"><x-ui.badge :tone="$tpl->status->tone()">{{ $tpl->status->label() }}</x-ui.badge></td>
                        <td class="px-4 py-3 text-right">
                            <x-ui.row-actions :view="route($portal.'.client-info-templates.show', $tpl)" :edit="auth()->user()->hasPermission('services.manage') ? route($portal.'.client-info-templates.edit', $tpl) : null" />
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            @if ($templates->hasPages())
                <div class="border-t border-line px-4 py-3">{{ $templates->links() }}</div>
            @endif
        @endif
    </x-ui.card>
@endsection
