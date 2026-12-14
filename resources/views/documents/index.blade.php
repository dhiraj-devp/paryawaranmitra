@php $portal = auth()->user()->portal->value; @endphp
@extends('layouts.app')
@section('title', __('ui.nav.items.documents'))
@section('content')
    <x-ui.page-header :title="__('ui.nav.items.documents')" :description="__('filing.documents_intro')">
        <x-slot:actions>
            @if (auth()->user()->hasPermission('documents.manage'))
                <x-ui.button variant="secondary" :href="route($portal.'.documents.categories.create')">{{ __('filing.create_category') }}</x-ui.button>
                <x-ui.button :href="route($portal.'.documents.create')">{{ __('filing.create_document') }}</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <form method="get" class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5 items-end">
        <div class="lg:col-span-2">
            <x-ui.input id="document-search" :label="__('ui.header.search')" type="search" name="q" value="{{ $search }}" placeholder="{{ __('filing.search_documents_placeholder', ['default' => 'Search name, code, description...']) }}" />
        </div>
        <x-ui.select id="document-category-filter" name="category_id" :label="__('filing.category')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}" @selected($selectedCategory === $category->id)>{{ $category->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select id="document-reuse-filter" name="reuse_scope" :label="__('filing.reuse')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach (\App\Enums\DocumentReuseScope::cases() as $scope)
                <option value="{{ $scope->value }}" @selected($selectedScope === $scope->value)>{{ $scope->label() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select id="document-status-filter" name="status" :label="__('ui.status.label')">
            <option value="">{{ __('ui.status.all') }}</option>
            <option value="active" @selected($selectedStatus === 'active')>{{ __('filing.active') }}</option>
            <option value="inactive" @selected($selectedStatus === 'inactive')>{{ __('filing.inactive', ['default' => 'Inactive']) }}</option>
        </x-ui.select>
        <div class="flex gap-2 items-center">
            <x-ui.button variant="secondary">{{ __('ui.work_orders.filter') }}</x-ui.button>
            @if ($search !== '' || $selectedCategory > 0 || $selectedScope !== '' || $selectedStatus !== '')
                <a href="{{ route($portal.'.documents.index') }}" class="inline-flex items-center px-3 py-2 text-sm text-muted hover:text-ink">{{ __('ui.status.reset', ['default' => 'Reset']) }}</a>
            @endif
        </div>
    </form>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card class="lg:col-span-2">
            @if ($documents->isEmpty())
                <x-ui.empty-state :title="__('filing.no_documents')" />
            @else
                <x-ui.table>
                    <x-slot:head>
                        <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('filing.code') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('filing.document') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('filing.category') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('filing.reuse') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                    </x-slot:head>
                    @foreach ($documents as $document)
                        <tr class="hover:bg-forest-50">
                            <td class="px-4 py-3 text-muted">{{ $documents->firstItem() + $loop->index }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-forest-800">{{ $document->code ?: '—' }}</td>
                            <td class="px-4 py-3">
                                @if (auth()->user()->hasPermission('documents.manage'))
                                    <a href="{{ route($portal.'.documents.edit', $document) }}" class="font-medium text-forest-800 hover:underline">{{ $document->name }}</a>
                                @else
                                    {{ $document->name }}
                                @endif
                                @if ($document->description)
                                    <p class="text-xs text-muted">{{ $document->description }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $document->category?->name ?: '—' }}</td>
                            <td class="px-4 py-3">{{ $document->reuse_scope->label() }}</td>
                            <td class="px-4 py-3">
                                <x-ui.badge :tone="$document->status === \App\Enums\RecordStatus::Active ? 'success' : 'neutral'">{{ $document->status->label() }}</x-ui.badge>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
                <div class="border-t border-line px-4 py-3">{{ $documents->links() }}</div>
            @endif
        </x-ui.card>
        <x-ui.card>
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="text-sm font-semibold">{{ __('filing.categories') }}</h2>
                <a href="{{ route($portal.'.documents.index') }}" class="text-xs {{ empty($selectedCategory) ? 'font-semibold text-forest-800' : 'text-muted hover:text-ink' }}">{{ __('ui.status.all') }}</a>
            </div>
            <ul class="divide-y divide-line">
                @foreach ($categories as $category)
                    <li class="flex items-center justify-between gap-3 px-4 py-3 text-sm {{ $selectedCategory === $category->id ? 'bg-forest-50 font-medium' : '' }}">
                        <a href="{{ route($portal.'.documents.index', array_filter(['q' => $search, 'category_id' => $category->id, 'reuse_scope' => $selectedScope, 'status' => $selectedStatus])) }}" class="flex-1 hover:text-forest-800">
                            {{ $category->name }} <span class="text-muted">({{ $category->documents_count }})</span>
                        </a>
                        @if (auth()->user()->hasPermission('documents.manage'))
                            <a href="{{ route($portal.'.documents.categories.edit', $category) }}" class="text-xs text-forest-800">{{ __('ui.table.edit') }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    </div>
@endsection
