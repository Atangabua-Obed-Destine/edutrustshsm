{{-- One line of hours on the payslip screen. $i is its number in the form, $row what is typed in it. --}}
<tr class="hour-row" data-row="{{ $i }}">
    <td class="px-2 py-1.5">
        <select name="hours[{{ $i }}][activity]" style="appearance:auto;-webkit-appearance:menulist;" class="px-2 py-1.5 border border-gray-300 rounded text-sm">
            @foreach($hourActivities as $key => $a)<option value="{{ $key }}" @selected(($row['activity'] ?? 'lesson') === $key)>{{ __($a['label']) }}</option>@endforeach
        </select>
    </td>
    <td class="px-2 py-1.5">
        <select name="hours[{{ $i }}][subject_id]" style="appearance:auto;-webkit-appearance:menulist;" class="hour-subject px-2 py-1.5 border border-gray-300 rounded text-sm">
            <option value="">{{ __('No particular subject') }}</option>
            @if($hourSubjects['own']->isNotEmpty())
            <optgroup label="{{ __('Subjects they teach') }}">
                @foreach($hourSubjects['own'] as $s)<option value="{{ $s->id }}" @selected((int) ($row['subject_id'] ?? 0) === $s->id)>{{ $s->name }}</option>@endforeach
            </optgroup>
            @endif
            <optgroup label="{{ __('All subjects') }}">
                @foreach($hourSubjects['other'] as $s)<option value="{{ $s->id }}" @selected((int) ($row['subject_id'] ?? 0) === $s->id)>{{ $s->name }}</option>@endforeach
            </optgroup>
        </select>
    </td>
    <td class="px-2 py-1.5">
        <select name="hours[{{ $i }}][form_id]" style="appearance:auto;-webkit-appearance:menulist;" class="hour-form px-2 py-1.5 border border-gray-300 rounded text-sm">
            <option value="">—</option>
            @foreach($hourForms as $f)<option value="{{ $f->id }}" @selected((int) ($row['form_id'] ?? 0) === $f->id)>{{ $f->name }}</option>@endforeach
        </select>
    </td>
    <td class="px-2 py-1.5"><input type="text" inputmode="decimal" name="hours[{{ $i }}][quantity]" value="{{ $row['quantity'] ?? '' }}" placeholder="0" autocomplete="off" style="width: 5rem;" class="px-2 py-1.5 border border-gray-300 rounded text-sm text-right"></td>
    <td class="px-2 py-1.5 text-right">
        <input type="text" inputmode="decimal" name="hours[{{ $i }}][rate]" value="{{ $row['rate'] ?? '' }}" placeholder="{{ __('auto') }}" autocomplete="off" style="width: 6rem;" class="hour-rate px-2 py-1.5 border border-gray-300 rounded text-sm text-right">
        <span class="hour-source block text-xs text-gray-400"></span>
    </td>
    <td class="hour-amount px-2 py-1.5 text-right font-medium tabular-nums whitespace-nowrap"></td>
    <td class="px-2 py-1.5"><input type="text" name="hours[{{ $i }}][note]" maxlength="255" value="{{ $row['note'] ?? '' }}" class="w-full px-2 py-1.5 border border-gray-300 rounded text-sm"></td>
    <td class="px-2 py-1.5"><button type="button" class="hour-remove text-red-500" title="{{ __('Remove') }}" aria-label="{{ __('Remove') }}">&times;</button></td>
</tr>
