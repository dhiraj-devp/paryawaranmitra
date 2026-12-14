@php $portal = auth()->user()->portal->value; @endphp
@extends('layouts.app')
@section('title', $template->name)
@section('content')
    <x-ui.page-header :title="$template->name" :description="$template->description" />
    @if (auth()->user()->hasPermission('workflows.manage'))
        <x-ui.card class="mb-4 p-5">
            <form method="post" action="{{ route($portal.'.workflows.update', $template) }}" class="grid gap-3 sm:grid-cols-2">
                @csrf @method('PUT')
                <x-ui.input name="name" id="workflow-edit-name" :label="__('filing.name')" :value="$template->name" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" @checked($template->status->value === 'active')> {{ __('filing.active') }}</label>
                <x-ui.button>{{ __('filing.save') }}</x-ui.button>
            </form>
        </x-ui.card>
        <x-ui.card class="mb-4 p-5">
            <h2 class="text-sm font-semibold">{{ __('filing.create_stage') }}</h2>
            <form method="post" action="{{ route($portal.'.workflows.stages.store', $template) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf
                <x-ui.input name="name" id="stage-name" :label="__('filing.name')" required />
                <x-ui.input name="description" id="stage-description" :label="__('filing.description')" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_optional" value="1"> {{ __('filing.optional_stage') }}</label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_terminal" value="1"> {{ __('filing.terminal') }}</label>
                <x-ui.button>{{ __('filing.create_stage') }}</x-ui.button>
            </form>
        </x-ui.card>
    @endif
    <x-ui.card>
        <ol class="divide-y divide-line">
            @foreach ($template->stages as $stage)
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                    <span><span class="text-muted">{{ $stage->sequence }}.</span> {{ $stage->name }} @if($stage->status !== 'active')<x-ui.badge>{{ $stage->status }}</x-ui.badge>@endif</span>
                    @if (auth()->user()->hasPermission('workflows.manage'))
                        <form method="post" action="{{ route($portal.'.workflows.stages.destroy', [$template, $stage]) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))">
                            @csrf
                            @method('DELETE')
                            <button type="submit" onclick="return confirm(@js(__('ui.table.confirm_delete')))" class="text-xs text-red-700 hover:text-red-900 font-medium px-2 py-1 rounded hover:bg-red-50">{{ __('ui.table.delete') }}</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ol>
    </x-ui.card>
@endsection
