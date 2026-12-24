@extends('layouts.admin')

@section('title', __('My payslips'))
@section('breadcrumb', __('My payslips'))

@section('content')
<div class="space-y-4 max-w-3xl">
    <h3 class="text-lg font-semibold text-gray-700">{{ __('My payslips') }}</h3>
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Month') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Paid on') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Net Salary') }}</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($payrolls as $p)
                <tr>
                    <td class="px-4 py-2.5">{{ \Illuminate\Support\Carbon::parse($p->salary_month.'-01')->translatedFormat('F Y') }}</td>
                    <td class="px-4 py-2.5">{{ $p->pay_date?->format('d/m/Y') }}</td>
                    <td class="px-4 py-2.5 text-right font-medium">{{ format_currency($p->net_salary) }}</td>
                    <td class="px-4 py-2.5 text-right"><a href="{{ route('admin.my-payslips.pdf', $p) }}" target="_blank" class="text-blue-600 hover:underline">{{ __('Payslip (PDF)') }}</a></td>
                </tr>
                @empty
                <tr><td colspan="4" class="px-4 py-8 text-center text-gray-500">{{ __('No paid payslip yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
