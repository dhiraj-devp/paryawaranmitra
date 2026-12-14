@extends('layouts.app')

@section('title', __('ui.enquiries.edit'))

@section('content')
    <p class="mb-4 text-sm">
        <a href="{{ route(auth()->user()->portal->value.'.enquiries.show', $enquiry) }}" class="text-forest-800 hover:underline">{{ $enquiry->displayIdentifier() }}</a>
    </p>
    <x-ui.page-header :title="$enquiry->displayIdentifier()" :description="__('ui.enquiries.edit')" />
    @include('enquiries._form')
@endsection
