@extends('layouts.app')

@section('title', 'Pay Tax')
@section('page-title', 'Pay Tax')
@section('breadcrumb-parent')<a href="{{ route('reports.tax-payments') }}">Tax Payments</a>@endsection

@section('page-actions')
    <a href="{{ route('reports.tax-payments') }}" class="btn btn-sm btn-light">
        <i class="ri-file-list-3-line me-1"></i>All tax payments
    </a>
@endsection

@section('content')
    @include('layouts.partials.form-draft')
    <livewire:tax-payments.create :as-page="true" />
@endsection
