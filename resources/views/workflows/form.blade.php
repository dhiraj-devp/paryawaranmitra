@php $portal = auth()->user()->portal->value; @endphp
@extends('layouts.app')
@section('title', __('filing.create_workflow'))
@section('content')
    <x-ui.card class="p-5">
        <form method="post" action="{{ route($portal.'.workflows.store') }}" class="grid max-w-xl gap-4">
            @csrf
            <x-ui.input name="name" id="workflow-name" :label="__('filing.name')" required :error="$errors->first('name')" />
            <x-ui.textarea name="description" id="workflow-description" :label="__('filing.description')"></x-ui.textarea>
            <x-ui.button>{{ __('filing.save') }}</x-ui.button>
        </form>
    </x-ui.card>
@endsection
