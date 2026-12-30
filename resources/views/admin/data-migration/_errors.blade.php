@if(session('upload_errors'))
    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4" data-upload-errors>
        <p class="text-sm font-medium text-amber-800 mb-2">{{ __('Lines to look at:') }}</p>
        <ul class="text-xs text-amber-700 space-y-1 max-h-72 overflow-y-auto">
            @foreach(session('upload_errors') as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif
