@php $portal = auth()->user()->portal->value; $editing = $category->exists; @endphp
@extends('layouts.app')
@section('title', __('filing.category'))
@section('content')
    <x-ui.page-header :title="__('filing.category')" />
    <x-ui.card class="p-5">
        <form method="post" action="{{ $editing ? route($portal.'.documents.categories.update', $category) : route($portal.'.documents.categories.store') }}" class="grid max-w-xl gap-4">
            @csrf
            @if ($editing) @method('PUT') @endif
            <x-ui.input name="name" id="category-name" :label="__('filing.name')" :value="old('name', $category->name)" required :error="$errors->first('name')" />
            <x-ui.textarea name="description" id="category-description" :label="__('filing.description')">{{ old('description', $category->description) }}</x-ui.textarea>
            <x-ui.input name="display_order" id="category-order" type="number" :label="__('filing.order')" :value="old('display_order', $category->display_order)" />
            @if ($editing)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $category->status->value === 'active'))> {{ __('filing.active') }}</label>
            @endif
            <div class="flex gap-2">
                <x-ui.button>{{ __('filing.save') }}</x-ui.button>
                @if ($editing)
                    <button type="submit" form="delete-category" onclick="return confirm(@js(__('ui.table.confirm_delete')))" class="text-sm text-red-700 hover:text-red-900 font-medium px-3 py-2 rounded-md hover:bg-red-50">{{ __('ui.table.delete') }}</button>
                @endif
            </div>
        </form>
        @if ($editing)
            <form id="delete-category" method="post" action="{{ route($portal.'.documents.categories.destroy', $category) }}" class="hidden" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))">@csrf @method('DELETE')</form>
        @endif
    </x-ui.card>
@endsection
