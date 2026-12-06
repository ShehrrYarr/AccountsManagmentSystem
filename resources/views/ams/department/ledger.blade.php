@extends('layouts.app')

{{-- A department's own login: every cheque and payment with a running "remaining" (read only). --}}
@section('title', 'Ledger')
@section('page-title', 'Ledger')
@section('breadcrumb-parent', auth()->user()->department?->name)

@section('content')
    <livewire:department.ledger />
@endsection
