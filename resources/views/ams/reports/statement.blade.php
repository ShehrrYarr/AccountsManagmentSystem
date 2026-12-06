@extends('layouts.app')

{{-- A report's detail: one department / supplier / account with every entry and a running balance. --}}
@php($title = $subject instanceof \App\Models\Account ? ($subject->isAdminCash() ? 'Admin cash in hand' : $subject->shortLabel()) : $subject->name)
@php($back = route('reports.'.$report, array_filter(request()->only(['company', 'from', 'to']), 'filled')))

@section('title', $title.' — '.\App\Services\ReportService::REPORTS[$report]['title'])
@section('page-title', $title)
@section('breadcrumb-parent')<a href="{{ $back }}">{{ \App\Services\ReportService::REPORTS[$report]['title'] }}</a>@endsection

@section('page-actions')
    <a href="{{ $back }}" class="btn btn-sm btn-light"><i class="ri-arrow-left-line me-1"></i>Back to {{ \App\Services\ReportService::REPORTS[$report]['title'] }}</a>
@endsection

@section('content')
    @php($company = request('company'))
    <livewire:statements.ledger :kind="$kind" :subject-id="$subject->id"
        :filter-company="$kind !== 'account' && is_numeric($company) ? (int) $company : null"
        :from="preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) request('from')) ? request('from') : ''"
        :to="preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) request('to')) ? request('to') : ''" />
@endsection
