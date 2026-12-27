@extends('layouts.admin')
@section('title', __('Finish the set-up'))
@section('breadcrumb', __('Settings'))

@section('content')
<div class="max-w-3xl mx-auto space-y-4">
    <div>
        <h1 class="text-2xl font-bold text-gray-800">{{ __('Finish the set-up') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ __('What a school in Cameroon usually has and this one does not have yet. Nothing already there is changed.') }}</p>
    </div>

    @if(session('error'))
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    @if($parts === [] && ! $french && ! $technical)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-sm font-medium text-emerald-700">{{ __('Nothing is missing. The school has all of it.') }}</div>
    @else
    <form method="POST" action="{{ route('admin.school-standard.store') }}" class="space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
        @csrf
        @if($parts === [])
            <p class="text-sm font-medium text-emerald-700">{{ __('Nothing is missing. The school has all of it.') }}</p>
        @endif
        <div class="divide-y divide-gray-100">
            @foreach($parts as $key => $part)
                <label class="flex items-start gap-2 py-3 text-sm text-gray-700">
                    <input type="checkbox" name="parts[]" value="{{ $key }}" checked class="mt-1">
                    <span><span class="block font-semibold text-gray-800">{{ $part['label'] }}</span><span class="block text-gray-600">{{ $part['adds'] }}</span></span>
                </label>
                @if($key === 'fiscal_year' && $firstFiscalYear)
                    <div class="py-3 pl-6">
                        <label for="accounting_year" class="block text-xs font-medium text-gray-600 mb-1">{{ __('The accounting year runs from') }}</label>
                        <select id="accounting_year" name="accounting_year" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                            <option value="calendar">{{ __('1 January to 31 December (SYSCOHADA)') }}</option>
                            <option value="school">{{ __('1 September to 31 August') }}</option>
                        </select>
                    </div>
                @endif
            @endforeach
            @if($french)
                <label class="flex items-start gap-2 py-3 text-sm text-gray-700">
                    <input type="checkbox" name="parts[]" value="french" class="mt-1">
                    <span><span class="block font-semibold text-gray-800">{{ __('French-speaking section') }}</span><span class="block text-gray-600">{{ __('Only if the school has one: Maternelle, SIL to CM2, 6e to Terminale with séries A, C, D and TI, and their subjects.') }}</span></span>
                </label>
            @endif
            @if($technical)
                <div class="py-3" x-data="{ on: false }">
                    <label class="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="parts[]" value="technical" class="mt-1" x-model="on">
                        <span><span class="block font-semibold text-gray-800">{{ __('Commercial and technical section') }}</span><span class="block text-gray-600">{{ __('Only if the school teaches trades: accountancy, secretarial studies, marketing, electricity, building, motor mechanics and clothing as streams; the séries ACA, ACC, CG, F2, F3, F4 and IH in a French-speaking section; their subjects and a practicals fee.') }}</span></span>
                    </label>
                    <label class="mt-2 ml-6 flex items-start gap-2 text-sm text-gray-700" x-show="on" x-cloak>
                        <input type="hidden" name="trades_from_first" value="0">
                        <input type="checkbox" name="trades_from_first" value="1" class="mt-1">
                        <span>{{ __('The trades begin in the first class (Form 1, 6e), not in Form 4 and Seconde') }}</span>
                    </label>
                </div>
            @endif
        </div>
        <div class="flex justify-end">
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2 rounded-lg text-sm font-medium">{{ __('Add what is ticked') }}</button>
        </div>
    </form>
    @endif

    <p class="text-sm text-gray-500">{{ __('Taxes on salaries are not filled in here: their rates change with each finance law. The accountant enters them under Payroll.') }}</p>
</div>
@endsection
