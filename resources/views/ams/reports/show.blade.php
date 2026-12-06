@extends('layouts.app')

@php($title = (auth()->user()->isAdmin() ? '' : 'My ').\App\Services\ReportService::REPORTS[$report]['title'])

@section('title', $title)
@section('page-title', $title)
@section('breadcrumb-parent', 'Reports')

@section('content')
    <livewire:reports.show :report="$report" />
@endsection
