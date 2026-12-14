@php
    $portal = auth()->user()->portal->value;
    $editing = $agent->exists;
@endphp

@extends('layouts.app')

@section('title', $editing ? $agent->name : __('filing.agent_new'))

@section('content')
    <p class="mb-4 text-sm">
        <a href="{{ $editing ? route($portal.'.agents.show', $agent) : route($portal.'.agents.index') }}" class="text-forest-800 hover:underline">{{ __('ui.back') }}</a>
    </p>

    <x-ui.page-header :title="$editing ? $agent->name : __('filing.agent_new')" :description="__('filing.agents_intro')" />

    <x-ui.card class="max-w-2xl p-5">
        <form method="post" action="{{ $editing ? route($portal.'.agents.update', $agent) : route($portal.'.agents.store') }}" class="grid gap-4">
            @csrf
            @if ($editing)
                @method('PUT')
            @endif
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input name="name" id="agent-name" :label="__('filing.agent_name')" :value="old('name', $agent->name)" required :error="$errors->first('name')" />
                <x-ui.input name="contact_name" id="agent-contact" :label="__('filing.agent_contact')" :value="old('contact_name', $agent->contact_name)" :error="$errors->first('contact_name')" />
                <x-ui.input name="mobile" id="agent-mobile" :label="__('filing.agent_mobile')" :value="old('mobile', $agent->mobile)" required :error="$errors->first('mobile')" />
                <x-ui.input name="alternate_mobile" id="agent-alternate-mobile" :label="__('filing.agent_alternate_mobile')" :value="old('alternate_mobile', $agent->alternate_mobile)" :error="$errors->first('alternate_mobile')" />
                <x-ui.input name="email" id="agent-email" type="email" :label="__('filing.agent_email')" :value="old('email', $agent->email)" :error="$errors->first('email')" />
                <x-ui.input name="office_address" id="agent-address" :label="__('filing.agent_address')" :value="old('office_address', $agent->office_address)" :error="$errors->first('office_address')" />
            </div>
            <x-ui.textarea name="notes" id="agent-notes" :label="__('filing.agent_notes')" :error="$errors->first('notes')">{{ old('notes', $agent->notes) }}</x-ui.textarea>
            @if ($editing)
                <label class="flex items-center gap-2 text-sm text-ink">
                    <input type="checkbox" name="is_active" value="1" class="rounded border-line text-forest-700 focus:ring-forest-700/30" @checked(old('is_active', $agent->status?->value === 'active'))>
                    <span>{{ __('filing.active') }}</span>
                </label>
            @endif
            <div class="flex items-center gap-3">
                <x-ui.button>{{ __('filing.save') }}</x-ui.button>
                <a href="{{ $editing ? route($portal.'.agents.show', $agent) : route($portal.'.agents.index') }}" class="text-sm text-muted hover:underline">{{ __('ui.clients.cancel') }}</a>
            </div>
        </form>
    </x-ui.card>
@endsection
