@extends('layouts.admin')

@section('title', __('Activity bubble'))
@section('breadcrumb', __('System Settings > Activity bubble'))

@section('content')
<form method="POST" action="{{ route('admin.activity-settings.update') }}" class="space-y-4 max-w-4xl">
    @csrf
    @method('PUT')
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Activity bubble') }}</h3>
        <p class="text-sm text-gray-500 mt-1">{{ __('The round button on every page lists what needs each person, and staff can receive a payment or check parents\' receipts in it. It is always on. Here you choose who may also use "Ask".') }}</p>
    </div>

    @unless($keySet)
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-lg px-4 py-3 text-sm">
            {{ __('No Google Gemini key is set on this server, so "Ask" shows for nobody, whatever is ticked below. The person who looks after the server adds it to the settings file (.env) as GEMINI_API_KEY.') }}
        </div>
    @endunless

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 space-y-3 text-sm">
        <h4 class="font-semibold text-gray-700">{{ __('Ask: questions answered from a person\'s own records') }}</h4>
        <p class="text-gray-600">{{ __('A person types a question and the answer comes from what the system holds about them. Their question and those records (first names and classes, fees, results, absences, what is waiting for them) are sent to Google Gemini over the internet. Tick a group only if the school agrees to that.') }}</p>

        @if($errors->any())
            <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3" role="alert">{{ $errors->first() }}</div>
        @endif

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                        <th class="py-2 pr-4 font-medium">{{ __('Who') }}</th>
                        <th class="py-2 pr-4 font-medium">{{ __('Questions a person may ask in a day') }}</th>
                        <th class="py-2 pr-4 font-medium text-right">{{ __('Asked today') }}</th>
                        <th class="py-2 pr-4 font-medium text-right">{{ __('Answered') }}</th>
                        <th class="py-2 font-medium text-right">{{ __('People') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach(['staff' => __('Staff'), 'parent' => __('Parents'), 'applicant' => __('Applicants')] as $portal => $label)
                        <tr>
                            <td class="py-3 pr-4">
                                <label class="flex items-center gap-2 font-medium text-gray-800">
                                    <input type="hidden" name="ask_{{ $portal }}" value="0">
                                    <input type="checkbox" name="ask_{{ $portal }}" value="1" @checked(old('ask_'.$portal, $row->askOn($portal))) @cannot('activity-bubble.edit') disabled @endcannot class="rounded border-gray-300">
                                    {{ $label }}
                                </label>
                            </td>
                            <td class="py-3 pr-4">
                                <input type="number" min="1" max="500" name="limit_{{ $portal }}" value="{{ old('limit_'.$portal, $row->limitFor($portal)) }}" aria-label="{{ $label }}: {{ __('Questions a person may ask in a day') }}"
                                       @cannot('activity-bubble.edit') disabled @endcannot class="w-24 px-3 py-2 border border-gray-300 rounded-lg">
                            </td>
                            <td class="py-3 pr-4 text-right tabular-nums">{{ (int) ($usage[$portal]->asked ?? 0) }}</td>
                            <td class="py-3 pr-4 text-right tabular-nums">{{ (int) ($usage[$portal]->answered ?? 0) }}</td>
                            <td class="py-3 text-right tabular-nums">{{ (int) ($usage[$portal]->people ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-xs text-gray-500">{{ __('Only the number of questions is kept here, never what was asked or answered.') }}</p>
    </div>

    @can('activity-bubble.edit')
        <div class="flex justify-end"><button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save settings') }}</button></div>
    @endcan
</form>
@endsection
