@extends('layouts.admin')
@section('title', __('GCE settings'))

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <div>
        <a href="{{ route('admin.gce.sessions.index') }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Exam Series') }}</a>
        <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ __('GCE settings') }}</h1>
    </div>

    @include('admin.gce._flash')

    <form method="POST" action="{{ route('admin.gce.settings.update') }}" class="space-y-6" x-data="{ centre: @js((bool) old('centre', $enabled)) }">
        @csrf @method('PUT')

        <div class="bg-white rounded-xl border border-gray-100 p-6 space-y-4">
            <h2 class="text-sm font-semibold text-gray-700">{{ __('Approved centre') }}</h2>
            <label class="flex items-start gap-3">
                <input type="checkbox" name="centre" value="1" x-model="centre" class="mt-1 rounded text-indigo-600">
                <span>
                    <span class="text-sm font-medium text-gray-800">{{ __('We are an approved GCE centre') }}</span>
                    <span class="block text-xs text-gray-500 mt-1">{{ __('Outside candidates can then register here, as well as the school\'s own pupils. Leave it off when the school enters its pupils through another centre.') }}</span>
                </span>
            </label>
            <div x-show="centre" x-cloak>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Centre number') }}</label>
                <input type="text" name="centre_number" maxlength="20" value="{{ old('centre_number', $centreNumber) }}" class="border w-full sm:w-64 rounded-lg border-gray-200 text-sm">
                <p class="text-[11px] text-gray-400 mt-1">{{ __('As the Board gave it.') }}</p>
            </div>
            @if($enabled && $unfinished > 0)
            <p class="text-xs text-amber-700">{{ trans_choice('{1} One outside candidate in an open series is not finished: the centre cannot be turned off until the entry is confirmed or withdrawn.|[2,*] :count outside candidates in open series are not finished: the centre cannot be turned off until their entries are confirmed or withdrawn.', $unfinished, ['count' => $unfinished]) }}</p>
            @endif
            <p class="text-xs text-gray-500">{{ __('Turning it off stops new outside entries. Their records, receipts and certificates stay readable.') }}</p>
        </div>

        <div class="bg-white rounded-xl border border-gray-100 p-6 space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-gray-700">{{ __('Accounts') }}</h2>
                <p class="text-xs text-gray-500 mt-1">{{ __('Each GCE payment is split: the Board\'s part is held for the Board until it is paid over, and only the school\'s service charge is income. No GCE money is taken until both accounts are chosen.') }}</p>
                @unless($saved)
                <p class="text-xs text-amber-700 mt-2">{{ __('Not saved yet: the accounts shown are only suggested.') }}</p>
                @endunless
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('The Board\'s money is held on') }}</label>
                <select name="board_account_id" class="border w-full rounded-lg border-gray-200 text-sm">
                    <option value="">—</option>
                    @foreach($liabilities as $account)
                        <option value="{{ $account->id }}" @selected(old('board_account_id', $boardAccountId) == $account->id)>{{ $account->account_code }} — {{ $account->account_name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('The school\'s service charge is income on') }}</label>
                <select name="service_account_id" class="border w-full rounded-lg border-gray-200 text-sm">
                    <option value="">—</option>
                    @foreach($incomes as $account)
                        <option value="{{ $account->id }}" @selected(old('service_account_id', $serviceAccountId) == $account->id)>{{ $account->account_code }} — {{ $account->account_name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex justify-end">
            <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Save') }}</button>
        </div>
    </form>
</div>
@endsection
