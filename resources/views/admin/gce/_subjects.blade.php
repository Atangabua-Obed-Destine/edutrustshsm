{{-- The Board subjects to tick, with their rules, and what to say when the rules would refuse the entry.
     $session, $gceSubjects, $chosen (ids), $candidate (optional) --}}
@php($eleventh = $session->level === 'o_level' && $gceSubjects->contains('allows_eleventh', true))
<div>
    <label class="block text-sm font-semibold text-gray-700 mb-1">{{ __('Subjects') }}</label>
    <p class="text-xs text-gray-500 mb-3">
        {{ __('Between :min and :max for :level.', ['min' => $session->min_subjects, 'max' => $session->max_subjects, 'level' => $session->level_label]) }}
        @if($eleventh) {{ __('One more when a subject marked "11th" is among them.') }} @endif
        @if($session->level === 'o_level' && $session->passes_for_single > 0) {{ __('Somebody with :n passes already may enter single subjects.', ['n' => $session->passes_for_single]) }} @endif
        {{ __('The rules are checked before the entry is saved.') }}
    </p>
    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
        @foreach($gceSubjects as $gceSubject)
        <label class="flex items-center gap-2 border border-gray-100 rounded-lg px-3 py-2 cursor-pointer hover:bg-gray-50">
            <input type="checkbox" name="gce_subject_ids[]" value="{{ $gceSubject->id }}"
                   @checked(in_array($gceSubject->id, $chosen)) class="rounded text-indigo-600">
            <span class="text-sm text-gray-700">
                <span class="font-mono text-xs text-gray-400">{{ $gceSubject->code }}</span>
                {{ $gceSubject->name }}
                @if($session->level === 'o_level' && $session->check_compulsory && $gceSubject->is_compulsory)<span class="text-[10px] font-semibold text-red-600 uppercase ml-1">{{ __('Compulsory') }}</span>@endif
                @if($gceSubject->has_practical)<span class="text-[10px] font-semibold text-blue-600 uppercase ml-1">{{ __('Practical') }}</span>@endif
                @if($session->level === 'o_level' && $gceSubject->allows_eleventh)<span class="text-[10px] font-semibold text-emerald-600 uppercase ml-1">{{ __('11th') }}</span>@endif
            </span>
        </label>
        @endforeach
    </div>
</div>

@if($session->level === 'a_level' && $session->o_passes_for_a_level > 0)
<div class="border-t border-gray-100 pt-5">
    <label class="block text-sm font-semibold text-gray-700 mb-1">{{ __('Equivalent to O Level passes') }}</label>
    <p class="text-xs text-gray-500 mb-2">{{ __('A Level needs :n O Level passes. Record them as earlier results, or describe here an equivalent the school accepts.', ['n' => $session->o_passes_for_a_level]) }}</p>
    @can('gce-rules.override')
        <textarea name="o_level_equivalent" rows="2" class="border w-full rounded-lg border-gray-200 text-sm">{{ old('o_level_equivalent', $candidate->o_level_equivalent ?? '') }}</textarea>
    @else
        <p class="text-sm text-gray-700">{{ ($candidate->o_level_equivalent ?? null) ?: __('Only a manager who may override the rules accepts an equivalent.') }}</p>
    @endcan
</div>
@endif

@can('gce-rules.override')
<details class="border-t border-gray-100 pt-5" @if(old('override_reason', $candidate->override_reason ?? null)) open @endif>
    <summary class="text-sm font-semibold text-gray-700 cursor-pointer">{{ __('Enter even though the rules refuse it') }}</summary>
    <p class="text-xs text-gray-500 my-2">{{ __('Only when the Board has agreed. The reason is kept on the entry, with your name.') }}</p>
    <textarea name="override_reason" rows="2" class="border w-full rounded-lg border-gray-200 text-sm" placeholder="{{ __('Why this entry is allowed') }}">{{ old('override_reason', $candidate->override_reason ?? '') }}</textarea>
</details>
@endcan
