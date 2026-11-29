@extends('layouts.app')

@section('title', $head->name)
@section('page-title', $head->name)
@section('breadcrumb-parent')
    <a href="{{ route('goods-heads.index') }}">Goods Heads</a>
@endsection

@section('content')
    <livewire:goods.items :head-id="$head->id" />
@endsection
