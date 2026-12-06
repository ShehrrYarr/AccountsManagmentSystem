@extends('layouts.app')

@php($title = \App\Support\TransferRules::TITLES[$mode])

@section('title', $title)
@section('page-title', $title)
@section('breadcrumb-parent')<a href="{{ route('transfers.index') }}">Transfers</a>@endsection

@section('page-actions')
    <a href="{{ route('transfers.index') }}" class="btn btn-sm btn-light">
        <i class="ri-arrow-left-line me-1"></i>All transfers
    </a>
@endsection

@section('content')
    @include('layouts.partials.form-draft')
    <livewire:transfers.batch :mode="$mode" :company="request()->query('company')" :account="request()->query('account')" :agent="request()->query('agent')" />
@endsection
