{{-- What this sheet assessed, printed on the competency report card. --}}
<label for="competence" class="block text-sm font-semibold text-gray-700">{{ __('Competency assessed in :sequence', ['sequence' => \App\Support\StockName::show($sequence->name)]) }}</label>
<p class="text-xs text-gray-500 mb-1">{{ __('Printed on the report card beside the mark, for the whole class. Write it in the language of the class.') }}</p>
<input type="text" id="competence" name="competence" value="{{ old('competence', $submission->competence) }}" maxlength="300" list="competences-before" autocomplete="off"
       placeholder="{{ __('e.g. Solve problems on proportion, statistics and symmetry') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
@error('competence') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
<datalist id="competences-before">
    @foreach($competencesBefore as $before)
    <option value="{{ $before }}">
    @endforeach
</datalist>
