{{-- Earlier GCE results of a person. $results, $storeUrl (null: read only), $removeUrl (fn ($result) => url), $boardSubjects --}}
<table class="w-full text-sm">
    @forelse($results as $result)
    <tr class="border-b border-gray-50">
        <td class="py-1">{{ $result->exam_year }}</td>
        <td class="py-1">{{ $result->level === 'a_level' ? __('A Level') : __('O Level') }}</td>
        <td class="py-1">{{ $result->subject }}</td>
        <td class="py-1 font-semibold {{ $result->isPass() ? 'text-emerald-700' : 'text-gray-400' }}">{{ $result->grade }}</td>
        <td class="py-1 text-right">
            @if($storeUrl)
            <form method="POST" action="{{ $removeUrl($result) }}" data-ask="{{ __('Remove this result?') }}">
                @csrf @method('DELETE')
                <button type="submit" class="text-xs text-red-500">{{ __('Remove') }}</button>
            </form>
            @endif
        </td>
    </tr>
    @empty
    <tr><td class="py-2 text-gray-400">{{ __('None recorded.') }}</td></tr>
    @endforelse
</table>
@if($storeUrl)
<form method="POST" action="{{ $storeUrl }}" class="grid grid-cols-2 sm:grid-cols-5 gap-2">
    @csrf
    <input type="number" name="exam_year" required min="1970" max="{{ now()->year }}" placeholder="{{ __('Year') }}" class="border rounded-lg border-gray-200 text-sm">
    <select name="level" class="border rounded-lg border-gray-200 text-sm">
        <option value="o_level">{{ __('O Level') }}</option>
        <option value="a_level">{{ __('A Level') }}</option>
    </select>
    {{-- The Board's own subject names, so a pass counts for the subject it is; another name can still be typed. --}}
    <input type="text" name="subject" required maxlength="150" list="gce-board-subjects" placeholder="{{ __('Subject') }}" class="border rounded-lg border-gray-200 text-sm sm:col-span-2">
    <datalist id="gce-board-subjects">
        @foreach($boardSubjects->unique('name') as $subject)
            <option value="{{ $subject->name }}"></option>
        @endforeach
    </datalist>
    <div class="flex gap-1">
        <input type="text" name="grade" required maxlength="5" placeholder="{{ __('Grade') }}" class="border w-16 rounded-lg border-gray-200 text-sm">
        <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-3">+</button>
    </div>
</form>
@endif
