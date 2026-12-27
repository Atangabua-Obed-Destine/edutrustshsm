@extends('layouts.admin')

@section('title', __('General Ledger'))
@section('breadcrumb', __('Accounting > Reports > General Ledger'))

@section('content')
<div class="space-y-5">
    <h3 class="text-lg font-semibold text-gray-700">{{ __('General Ledger') }} <span class="text-sm text-gray-400">(Grand Livre)</span></h3>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        @foreach([['admin.accounting-reports.trial-balance', __('Trial Balance'), 'Balance'], ['admin.accounting-reports.income-statement', __('Income Statement'), 'Compte de résultat'], ['admin.accounting-reports.balance-sheet', __('Balance Sheet'), 'Bilan']] as [$route, $title, $fr])
        <a href="{{ route($route) }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 hover:border-slate-400 hover:shadow transition"><p class="font-semibold text-gray-900">{{ $title }}</p>@if(app()->getLocale() !== 'fr')<p class="text-xs text-gray-500">{{ $fr }}</p>@endif<p class="text-sm text-blue-600 mt-2">{{ __('View Report →') }}</p></a>
        @endforeach
    </div>

    @include('admin.accounting.reports.partials.ledger-tools')
</div>
@endsection
