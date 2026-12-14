@extends('layouts.app')

@section('title', __('ui.enquiries.create'))

@section('content')
    <p class="mb-4 text-sm">
        <a href="{{ route(auth()->user()->portal->value.'.enquiries.index') }}" class="text-forest-800 hover:underline">{{ __('ui.enquiries.back') }}</a>
    </p>
    <x-ui.page-header :title="__('ui.enquiries.create')" :description="__('ui.enquiries.intro')" />
    @include('enquiries._form')
@endsection
