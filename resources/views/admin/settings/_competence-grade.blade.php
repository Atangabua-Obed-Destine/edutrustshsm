<tr class="border-t border-gray-100">
    <td class="py-2 pr-2"><input type="text" maxlength="5" required name="cba[{{ $i }}][grade]" value="{{ $grade['grade'] ?? '' }}" aria-label="{{ __('Letter') }}" class="{{ $cbaBox }}"></td>
    <td class="py-2 pr-2"><input type="number" step="0.01" min="0" max="{{ $cbaOutOf }}" required name="cba[{{ $i }}][from]" value="{{ $grade['from'] ?? '' }}" aria-label="{{ __('From (out of :max)', ['max' => $cbaOutOf]) }}" class="{{ $cbaBox }}"></td>
    <td class="py-2 pr-2">
        <select required name="cba[{{ $i }}][level]" aria-label="{{ __('How well the competencies are acquired') }}" class="{{ $cbaBox }}">
            @if(empty($grade['level']))<option value="">{{ __('Choose') }}</option>@endif
            @foreach($cbaLevels as $level => $words)
            <option value="{{ $level }}" @selected(($grade['level'] ?? '') === $level)>{{ $words }}</option>
            @endforeach
        </select>
    </td>
    <td class="py-2 text-center"><button type="button" data-cba-drop title="{{ __('Remove') }}" aria-label="{{ __('Remove') }}" class="text-red-400 hover:text-red-600" style="font-size:18px; line-height:1;">&times;</button></td>
</tr>
