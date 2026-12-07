@extends('layouts.app')

@php($title = (auth()->user()->isAdmin() ? '' : 'My ').\App\Services\ReportService::REPORTS[$report]['title'])

@section('title', $title)
@section('page-title', $title)
@section('breadcrumb-parent', 'Reports')

@if ($report === 'tax-payments')
    @section('page-actions')
        <a href="{{ route('tax-payments.create') }}" class="btn btn-sm btn-primary"><i class="ri-add-line me-1"></i>Pay Tax</a>
    @endsection
@endif

@section('content')
    <livewire:reports.show :report="$report" />
    @if ($report === 'tax-payments')
        <livewire:tax-payments.create />
    @endif
@endsection
