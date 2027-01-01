@extends('layouts.admin')
@section('title', __('Earlier GCE results'))

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <div>
        <a href="{{ url()->previous() }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Back') }}</a>
        <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ __('Earlier GCE results') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ $student->full_name }} · {{ $student->student_id }}</p>
    </div>

    @include('admin.gce._flash')

    <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-4">
        <p class="text-xs text-gray-500">{{ __('O Level passes recorded here count towards the A Level rule. Use the Board\'s subject name, as in the list.') }}</p>
        @include('admin.gce._prior-results', [
            'storeUrl' => route('admin.gce.prior-results.store', $student),
            'removeUrl' => fn ($r) => route('admin.gce.prior-results.destroy', [$student, $r]),
        ])
    </div>
</div>
@endsection
