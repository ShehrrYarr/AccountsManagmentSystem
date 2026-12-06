@extends('layouts.app')

{{-- A department's own login: its totals and latest entries (read only). --}}
@php($department = auth()->user()->department)
@php($d = app(\App\Services\DepartmentPortal::class)->dashboard($department))

@section('title', 'Dashboard')
@section('page-title', $department->name)

@section('page-actions')
    <a href="{{ route('department.ledger') }}" class="btn btn-sm btn-primary"><i class="ri-book-open-line me-1"></i>Full ledger</a>
@endsection

@section('content')
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <x-stat-card label="Remaining" :value="money($d['remaining'])" icon="ri-scales-3-line" :color="\App\Support\Money::isNegative($d['remaining']) ? 'danger' : 'primary'"
                :hint="\App\Support\Money::isNegative($d['remaining']) ? 'More was paid for you than your cheques' : 'Your cheques less what was paid for you'" :href="route('department.ledger')" />
        </div>
        <div class="col-md-4">
            <x-stat-card label="Cheques received" :value="money($d['cheques'])" icon="ri-bank-card-line" color="success"
                :hint="number_format($d['counts']['cheques']).' '.\Illuminate\Support\Str::plural('cheque', $d['counts']['cheques']).' · this month '.e(money($d['month']['cheques'])).(\App\Support\Money::isPositive($d['taxes']) ? ' · taxes taken '.e(money($d['taxes'])) : '')" />
        </div>
        <div class="col-md-4">
            <x-stat-card label="Payments made" :value="money($d['payments'])" icon="ri-hand-coin-line" color="warning"
                :hint="number_format($d['counts']['payments']).' '.\Illuminate\Support\Str::plural('payment', $d['counts']['payments']).' · this month '.e(money($d['month']['payments']))" />
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex align-items-center">
            <h5 class="card-title mb-0 me-auto">Latest entries</h5>
            @if ($d['lastEntry'])<span class="fs-12 text-muted me-3">Last entry {{ $d['lastEntry']->format('d M Y') }}</span>@endif
            <a href="{{ route('department.ledger') }}" class="btn btn-sm btn-light">View all<i class="ri-arrow-right-s-line ms-1"></i></a>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 fs-13 ams-table">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Entry</th>
                        <th class="d-none d-md-table-cell">Bank / cash</th>
                        <th class="money text-end">Cheque</th>
                        <th class="money text-end">Payment</th>
                        <th class="money text-end">Remaining</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($d['latest'] as $r)
                        <tr>
                            <td class="text-nowrap">{{ $r['date']->format('d M Y') }}</td>
                            <td>
                                <span class="badge {{ $r['kind'] === 'cheque' ? 'bg-success-subtle text-success' : ($r['kind'] === 'payment' ? 'bg-warning-subtle text-warning' : ($r['kind'] === 'tax' ? 'bg-danger-subtle text-danger' : 'bg-secondary-subtle text-secondary')) }}">{{ $r['type'] }}</span>
                                @if ($r['particulars'] !== $r['type'])<div class="text-truncate" style="max-width:340px">{{ $r['particulars'] }}</div>@endif
                            </td>
                            <td class="d-none d-md-table-cell">{{ $r['account'] ?? '—' }}</td>
                            <td class="money text-end text-nowrap text-success">{{ $r['cheque'] ? money($r['cheque']) : '' }}</td>
                            <td class="money text-end text-nowrap text-warning">{{ $r['payment'] ? money($r['payment']) : '' }}</td>
                            <td class="money text-end text-nowrap {{ \App\Support\Money::isNegative($r['remaining']) ? 'text-danger' : '' }}">{{ money($r['remaining']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">No entries yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
