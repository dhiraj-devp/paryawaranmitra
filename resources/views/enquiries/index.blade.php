@php
    $portal = auth()->user()->portal->value;
    $activeQuery = request()->query();
@endphp

@extends('layouts.app')

@section('title', __('ui.enquiries.master_dashboard'))

@section('content')
    <x-ui.page-header :title="__('ui.enquiries.master_dashboard')" :description="__('ui.enquiries.intro')">
        <x-slot:actions>
            @can('export', App\Models\Enquiry::class)
                <x-ui.button variant="secondary" :href="route($portal.'.enquiries.export.excel', $activeQuery)">{{ __('ui.enquiries.export_excel') }}</x-ui.button>
                <x-ui.button variant="secondary" :href="route($portal.'.enquiries.export.pdf', $activeQuery)">{{ __('ui.enquiries.export_pdf') }}</x-ui.button>
            @endcan
            @can('create', App\Models\Enquiry::class)
                <x-ui.button :href="route($portal.'.enquiries.create')">{{ __('ui.enquiries.create') }}</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Summary Cards --}}
    <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7">
        <a href="{{ route($portal.'.enquiries.index') }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_total') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $summary['total'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['status' => \App\Enums\EnquiryStatus::New->value]) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_new') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $summary['new'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['file_state' => 'active']) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_active') }}</p>
            <p class="mt-1 text-xl font-semibold text-forest-800">{{ $summary['active'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['follow_up' => 'today']) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_due_today') }}</p>
            <p class="mt-1 text-xl font-semibold text-amber-700">{{ $summary['due_today'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['follow_up' => 'overdue']) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-red-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_overdue') }}</p>
            <p class="mt-1 text-xl font-semibold text-red-700">{{ $summary['overdue'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['file_state' => 'completed']) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_completed') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $summary['completed'] }}</p>
        </a>
        <a href="{{ route($portal.'.enquiries.index', ['assigned_to' => 'unassigned']) }}" class="rounded-lg border border-line bg-white p-3 transition hover:border-forest-700">
            <p class="text-xs text-muted">{{ __('ui.enquiries.summary_unassigned') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $summary['unassigned'] }}</p>
        </a>
    </div>

    {{-- Compact Essential Filters --}}
    <x-ui.card class="mb-3 p-3">
        <form method="get">
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-12 xl:items-end">
                <div class="min-w-0 sm:col-span-2 lg:col-span-1 xl:col-span-4">
                    <label for="enquiry-search" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.header.search') }}</label>
                    <input id="enquiry-search" type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('ui.enquiries.search_placeholder') }}" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink placeholder:text-muted focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                </div>
                <div class="min-w-0 xl:col-span-2">
                    <label for="enquiry-filter-status" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.status.label') }}</label>
                    <select id="enquiry-filter-status" name="status" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                        <option value="">{{ __('ui.status.all') }}</option>
                        @foreach (\App\Enums\EnquiryStatus::cases() as $option)
                            <option value="{{ $option->value }}" @selected($filters['status'] === $option->value)>{{ $option->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 xl:col-span-3">
                    <label for="enquiry-filter-service" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.enquiries.service') }}</label>
                    <select id="enquiry-filter-service" name="service_id" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                        <option value="">{{ __('ui.enquiries.all_services') }}</option>
                        @foreach ($filterServices as $serviceOption)
                            <option value="{{ $serviceOption->id }}" @selected($filters['service_id'] === (string) $serviceOption->id)>{{ $serviceOption->code }} — {{ $serviceOption->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 xl:col-span-3">
                    <label for="enquiry-filter-staff" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.enquiries.assignee') }}</label>
                    <select id="enquiry-filter-staff" name="assigned_to" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                        <option value="">{{ __('ui.enquiries.all_staff') }}</option>
                        <option value="unassigned" @selected($filters['assigned_to'] === 'unassigned')>{{ __('ui.enquiries.unassigned') }}</option>
                        @foreach ($filterStaff as $staffOption)
                            <option value="{{ $staffOption->id }}" @selected($filters['assigned_to'] === (string) $staffOption->id)>{{ $staffOption->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 xl:col-span-3">
                    <label for="enquiry-filter-from" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.enquiries.from_date') }}</label>
                    <input id="enquiry-filter-from" type="date" name="from_date" value="{{ $filters['from_date'] }}" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                </div>
                <div class="min-w-0 xl:col-span-3">
                    <label for="enquiry-filter-to" class="mb-1 block text-xs font-medium text-muted">{{ __('ui.enquiries.to_date') }}</label>
                    <input id="enquiry-filter-to" type="date" name="to_date" value="{{ $filters['to_date'] }}" class="block h-8 w-full min-w-0 rounded-md border border-line bg-white px-2.5 text-xs text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20">
                </div>
                <div class="flex min-w-0 items-center justify-end gap-2 sm:col-span-2 lg:col-span-3 xl:col-span-6">
                    <x-ui.button variant="secondary" size="sm" class="h-8 px-3">{{ __('ui.enquiries.filter') }}</x-ui.button>
                    <a href="{{ route($portal.'.enquiries.index') }}" class="inline-flex h-8 items-center rounded-md border border-line bg-white px-3 text-xs font-medium text-muted hover:bg-canvas hover:text-ink">{{ __('ui.common.clear') }}</a>
                </div>
            </div>
        </form>
    </x-ui.card>

    <x-ui.card class="w-full overflow-hidden">
        @if ($enquiries->isEmpty())
            <x-ui.empty-state :title="__('ui.enquiries.empty')" />
        @else
            @php
                $canManageEnquiries = auth()->user()->hasPermission('enquiries.manage');
            @endphp
            <x-ui.selectable :action="$canManageEnquiries ? route($portal.'.enquiries.destroy-many') : null">
            <x-ui.table>
                <x-slot:head>
                    <th class="py-2.5 pl-4 pr-2" x-show="picking" x-cloak></th>
                    <th class="py-2.5 pl-4 pr-2 font-medium whitespace-nowrap">{{ __('ui.enquiries.file_id') }}</th>
                    <th class="px-2 py-2.5 font-medium whitespace-nowrap">{{ __('ui.enquiries.date') }}</th>
                    <th class="px-2.5 py-2.5 font-medium">{{ __('ui.enquiries.client_unit') }}</th>
                    <th class="px-2.5 py-2.5 font-medium">{{ __('ui.enquiries.primary_contact') }}</th>
                    <th class="px-2.5 py-2.5 font-medium">{{ __('ui.enquiries.requested_service') }}</th>
                    <th class="px-2.5 py-2.5 font-medium">{{ __('ui.enquiries.assignee') }}</th>
                    <th class="px-2.5 py-2.5 font-medium">{{ __('ui.enquiries.status_follow_up') }}</th>
                    <th class="py-2.5 pl-2 pr-4 text-right font-medium whitespace-nowrap">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($enquiries as $enquiry)
                    @php
                        $wo = $enquiry->workOrder;
                        $currentStage = $wo?->currentStage();
                    @endphp
                    <tr class="hover:bg-forest-50">
                        <td class="py-2.5 pl-4 pr-2 align-middle" x-show="picking" x-cloak>
                            @can('delete', $enquiry)
                                <input type="checkbox" value="{{ $enquiry->id }}" x-on:change="toggle($event)" class="rounded border-line text-forest-700 focus:ring-forest-700/30" aria-label="{{ $enquiry->displayIdentifier() }}">
                            @endcan
                        </td>
                        <td class="py-2.5 pl-4 pr-2 align-top whitespace-nowrap">
                            <a href="{{ route($portal.'.enquiries.show', $enquiry) }}" class="font-mono text-xs font-semibold text-forest-800 hover:underline">
                                {{ $enquiry->displayIdentifier() }}
                            </a>
                        </td>
                        <td class="px-2 py-2.5 align-top whitespace-nowrap text-xs text-muted">
                            {{ $enquiry->enquiry_date?->format('d-m-Y') ?: '—' }}
                        </td>
                        <td class="max-w-[14rem] px-2.5 py-2.5 align-top">
                            <div class="break-words text-[13px] font-medium leading-snug text-ink">
                                @if ($enquiry->client)
                                    <a href="{{ route($portal.'.clients.show', $enquiry->client) }}" class="text-forest-800 hover:underline">{{ $enquiry->client->legal_name }}</a>
                                @else
                                    {{ $enquiry->contact_name }}
                                @endif
                            </div>
                            @if ($enquiry->industryUnit)
                                <p class="mt-0.5 break-words text-xs leading-snug text-muted">
                                    {{ $enquiry->industryUnit->name }}@if ($enquiry->industryUnit->locationLabel()) · {{ $enquiry->industryUnit->locationLabel() }}@endif
                                </p>
                            @endif
                        </td>
                        <td class="max-w-[10rem] px-2.5 py-2.5 align-top text-xs">
                            <div class="break-words font-medium leading-snug text-ink">{{ $enquiry->contact_name ?: ($enquiry->industryUnit?->owner_name ?: '—') }}</div>
                            <div class="mt-0.5 whitespace-nowrap font-mono text-[11px] text-muted">{{ $enquiry->mobile ?: '—' }}</div>
                        </td>
                        <td class="max-w-[13rem] px-2.5 py-2.5 align-top">
                            <div class="break-words text-[13px] leading-snug text-ink">{{ $enquiry->service?->name ?: '—' }}</div>
                            @if (filled($enquiry->product_name))
                                <p class="mt-0.5 break-words text-xs leading-snug text-muted">{{ $enquiry->product_name }}</p>
                            @endif
                        </td>
                        <td class="max-w-[8.5rem] px-2.5 py-2.5 align-top break-words text-xs leading-snug text-ink">
                            {{ $enquiry->assignee?->name ?: __('ui.enquiries.unassigned') }}
                        </td>
                        <td class="min-w-[9.5rem] max-w-[13rem] px-2.5 py-2.5 align-top">
                            <div class="flex flex-wrap items-center gap-1">
                                <x-ui.badge :tone="$enquiry->status->tone()">{{ $enquiry->status->label() }}</x-ui.badge>
                                @if ($enquiry->followUpIsOverdue())
                                    <x-ui.badge tone="danger">{{ __('ui.enquiries.overdue') }}</x-ui.badge>
                                @endif
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-xs leading-snug text-muted">
                                <span class="whitespace-nowrap">{{ $enquiry->next_follow_up_on?->format('d-m-Y') ?: '—' }}</span>
                                @if ($wo)
                                    <span class="break-words">· <a href="{{ route($portal.'.work-orders.show', $wo) }}" class="text-forest-800 hover:underline">{{ $wo->number }}</a>@if ($currentStage) ({{ $currentStage->name }})@endif</span>
                                @endif
                            </div>
                        </td>
                        <td class="py-2.5 pl-2 pr-4 text-right align-middle whitespace-nowrap">
                            <x-ui.row-actions :view="route($portal.'.enquiries.show', $enquiry)" :edit="auth()->user()->can('update', $enquiry) ? route($portal.'.enquiries.edit', $enquiry) : null">
                                @if ($canManageEnquiries)
                                    @can('delete', $enquiry)
                                        <form method="post" action="{{ route($portal.'.enquiries.destroy', $enquiry) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))" class="m-0 inline-flex shrink-0">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="confirm_delete" value="1">
                                            <button type="submit" title="{{ __('ui.table.delete') }}" aria-label="{{ __('ui.table.delete') }}" class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-red-700 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-700">
                                                <x-ui.icon name="trash" class="h-4 w-4" />
                                            </button>
                                        </form>
                                    @else
                                        <span class="inline-block h-8 w-8 shrink-0" aria-hidden="true"></span>
                                    @endcan
                                @endif
                            </x-ui.row-actions>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            </x-ui.selectable>
            @if ($enquiries->hasPages())
                <div class="border-t border-line px-4 py-3">{{ $enquiries->links() }}</div>
            @endif
        @endif
    </x-ui.card>
@endsection
