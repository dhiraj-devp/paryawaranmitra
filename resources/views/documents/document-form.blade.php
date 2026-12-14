@php $portal = auth()->user()->portal->value; $editing = $document->exists; @endphp
@extends('layouts.app')
@section('title', __('filing.document'))
@section('content')
    <x-ui.page-header :title="__('filing.document')" />
    <x-ui.card class="p-5">
        <form method="post" action="{{ $editing ? route($portal.'.documents.update', $document) : route($portal.'.documents.store') }}" class="grid max-w-3xl gap-4 sm:grid-cols-2">
            @csrf
            @if ($editing) @method('PUT') @endif
            <x-ui.input name="name" id="document-name" :label="__('filing.name')" :value="old('name', $document->name)" required :error="$errors->first('name')" />
            <div>
                <label class="block text-xs font-medium text-muted mb-1">{{ __('filing.code') }}</label>
                @if ($editing && $document->code)
                    <div class="px-3 py-2 rounded-md border border-line bg-canvas text-sm font-mono font-medium text-ink">{{ $document->code }}</div>
                    <input type="hidden" name="code" value="{{ $document->code }}">
                @else
                    <div class="px-3 py-2 rounded-md border border-line bg-canvas text-sm text-muted italic">{{ __('filing.code_auto_hint', ['default' => 'Auto-generated on save']) }}</div>
                @endif
            </div>
            <x-ui.select name="document_category_id" id="document-category" :label="__('filing.category')" :error="$errors->first('document_category_id')">
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}" @selected((string) old('document_category_id', $document->document_category_id) === (string) $category->id)>{{ $category->name }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select name="reuse_scope" id="document-scope" :label="__('filing.reuse')">
                @foreach (\App\Enums\DocumentReuseScope::cases() as $scope)
                    <option value="{{ $scope->value }}" @selected(old('reuse_scope', $document->reuse_scope?->value) === $scope->value)>{{ $scope->label() }}</option>
                @endforeach
            </x-ui.select>
            <div class="sm:col-span-2">
                <x-ui.textarea name="description" id="document-description" :label="__('filing.description')">{{ old('description', $document->description) }}</x-ui.textarea>
            </div>
            <x-ui.input name="display_order" id="document-order" type="number" :label="__('filing.order')" :value="old('display_order', $document->display_order)" />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="tracks_expiry" value="1" @checked(old('tracks_expiry', $document->tracks_expiry))> {{ __('filing.expiry') }}</label>
            @if ($editing)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $document->status?->value === 'active'))> {{ __('filing.active') }}</label>
            @endif
            <div class="sm:col-span-2">
                <p class="text-sm font-medium">{{ __('filing.industries') }}</p>
                <p class="text-sm text-muted">{{ __('filing.industries_hint') }}</p>
                <div class="mt-2 grid gap-2 sm:grid-cols-3">
                    @foreach (config('industries.categories', []) as $category)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="industries[]" value="{{ $category }}" @checked(in_array($category, old('industries', $selectedIndustries), true))> {{ __('ui.units.categories.'.$category) }}</label>
                    @endforeach
                </div>
            </div>
            <div class="flex gap-2">
                <x-ui.button>{{ __('filing.save') }}</x-ui.button>
            </div>
        </form>
        @if ($editing)
            <form method="post" action="{{ route($portal.'.documents.destroy', $document) }}" class="mt-4" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))">
                @csrf
                @method('DELETE')
                <button type="submit" onclick="return confirm(@js(__('ui.table.confirm_delete')))" class="text-sm text-red-700 hover:text-red-900 font-medium px-3 py-2 rounded-md hover:bg-red-50">{{ __('ui.table.delete') }}</button>
            </form>
        @endif
    </x-ui.card>
@endsection
