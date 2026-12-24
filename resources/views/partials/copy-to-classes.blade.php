{{-- Give other classes what this one has (App\Services\CopyClassSetup).
     $form, $targets, $action, $what ('subjects'|'sequences') --}}
@if($targets->isNotEmpty())
<form method="POST" action="{{ $action }}" class="mt-6 bg-white rounded-xl shadow-sm border border-gray-200 p-5" data-copy-classes>
    @csrf
    <h4 class="font-semibold text-gray-800">{{ $what === 'subjects' ? __('Give the same subjects to other classes') : __('Give the same sequences to other classes') }}</h4>
    <p class="mt-1 text-sm text-gray-500">{{ $what === 'subjects'
        ? __('Copies the subjects, coefficients and types of :form as last saved. Subject masters are not copied.', ['form' => $form->name])
        : __('Copies the sequences of every term of :form as last saved.', ['form' => $form->name]) }}</p>
    <div class="mt-4 grid grid-cols-2 gap-2 md:grid-cols-4">
        @foreach($targets as $target)
            <label class="flex items-start gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm">
                <input type="checkbox" name="to[]" value="{{ $target['id'] }}" class="mt-0.5 rounded border-gray-300" @if($target['same']) data-same @endif>
                <span>
                    <span class="font-medium text-gray-800">{{ $target['name'] }}</span>
                    <span class="block text-xs text-gray-500">{{ $target['has'] === 0
                        ? __('Nothing yet')
                        : ($what === 'subjects' ? trans_choice('{1} :count subject|[2,*] :count subjects', $target['has'], ['count' => $target['has']]) : trans_choice('{1} :count sequence|[2,*] :count sequences', $target['has'], ['count' => $target['has']])) }}</span>
                </span>
            </label>
        @endforeach
    </div>
    <div class="mt-4 flex flex-wrap items-center gap-4">
        @if($targets->contains('same', true))
        <button type="button" class="px-3 py-1.5 text-xs font-medium bg-gray-50 text-gray-600 border border-gray-200 rounded-lg hover:bg-gray-100"
                onclick="this.form.querySelectorAll('[data-same]').forEach(function (box) { box.checked = true; })">{{ __('Tick all of :level', ['level' => \App\Models\Form::levelLabel($form->level)]) }}</button>
        @endif
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="replace" value="1" class="rounded border-gray-300">
            {{ __('Replace what a ticked class already has') }}
        </label>
        <button type="submit" class="px-4 py-2 bg-[#1e293b] text-white rounded-lg text-sm font-medium">{{ __('Copy to the ticked classes') }}</button>
    </div>
</form>
@endif
