@extends('layouts.admin')
@section('title', __('Parent slips'))
@section('breadcrumb', __('Academic > Data Migration > Parent slips'))

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div>
        <a href="{{ route('admin.data-migration.index') }}" class="text-sm text-teal-700 hover:underline">← {{ __('Data Migration') }}</a>
        <h2 class="text-lg font-semibold text-gray-800 mt-1">{{ __('Parent slips') }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ __('A slip for each parent, given to the child or at the next meeting. The parent scans the code or types the link, chooses the email and password they will sign in with, and sees their children.') }}</p>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4"><p class="text-xs text-gray-500 uppercase">{{ __('Parents') }}</p><p class="text-2xl font-bold text-gray-800">{{ $all }}</p></div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4"><p class="text-xs text-gray-500 uppercase">{{ __('Signed in already') }}</p><p class="text-2xl font-bold text-gray-800">{{ $withLogin }}</p></div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4"><p class="text-xs text-gray-500 uppercase">{{ __('Slip waiting') }}</p><p class="text-2xl font-bold text-gray-800">{{ $waiting }}</p></div>
    </div>

    @can('data-migration.import')
    <form method="POST" action="{{ route('admin.data-migration.slips') }}" target="_blank" data-no-busy class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3">
        @csrf
        <p class="text-sm text-gray-600">{{ __('Each slip works for :days days. A parent who has signed in gets no slip; printing again gives the same link while it still works.', ['days' => \App\Services\Migration\ParentSlips::DAYS]) }}</p>
        <div class="flex flex-wrap items-center gap-3">
            <select name="class_section_id" class="rounded-lg border border-gray-300 text-sm">
                <option value="">{{ __('Every class') }}</option>
                @foreach($classes as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
            </select>
            <button class="px-4 py-2 rounded-lg bg-teal-600 text-white text-sm font-medium hover:bg-teal-700">{{ __('Print the slips') }}</button>
        </div>
    </form>
    @endcan
</div>
@endsection
