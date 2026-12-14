@php $portal = auth()->user()->portal->value; @endphp
@extends('layouts.app')
@section('title', __('filing.workflow'))
@section('content')
    <x-ui.page-header :title="__('filing.workflow')">
        <x-slot:actions>
            @if (auth()->user()->hasPermission('workflows.manage'))
                <x-ui.button :href="route($portal.'.workflows.create')">{{ __('filing.create_workflow') }}</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>
    <x-ui.card>
        <x-ui.table>
            <x-slot:head>
                <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                <th class="px-4 py-3">{{ __('filing.name') }}</th>
                <th class="px-4 py-3">{{ __('filing.stage') }}</th>
                <th class="px-4 py-3">{{ __('ui.status.label') }}</th>
            </x-slot:head>
            @foreach ($templates as $template)
                <tr>
                    <td class="px-4 py-3 text-muted">{{ $loop->iteration }}</td>
                    <td class="px-4 py-3"><a class="font-medium text-forest-800" href="{{ route($portal.'.workflows.show', $template) }}">{{ $template->name }}</a></td>
                    <td class="px-4 py-3">{{ $template->stages_count }}</td>
                    <td class="px-4 py-3">{{ $template->status->label() }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.card>
@endsection
