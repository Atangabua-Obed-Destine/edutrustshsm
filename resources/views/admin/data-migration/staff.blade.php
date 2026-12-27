@extends('layouts.admin')
@section('title', __('Import staff'))
@section('breadcrumb', __('Academic > Data Migration > Import staff'))

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div>
        <a href="{{ route('admin.data-migration.index') }}" class="text-sm text-teal-700 hover:underline">← {{ __('Data Migration') }}</a>
        <h2 class="text-lg font-semibold text-gray-800 mt-1">{{ __('Import staff') }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ __('All the school\'s staff in one file: who they are, their post, how they are paid. Each person gets a login and a temporary password, changed at the first sign-in.') }}</p>
    </div>

    @include('admin.data-migration._errors')

    @if(session('staff_added'))
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3" data-staff-added>
            <div class="flex items-center justify-between">
                <h3 class="font-semibold text-gray-800">{{ __('Logins to hand out') }}</h3>
                <button type="button" onclick="window.print()" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ __('Print') }}</button>
            </div>
            <p class="text-sm text-amber-700">{{ __('These passwords are shown only now. Print them, cut, and give each person their own.') }}</p>
            <table class="w-full text-sm">
                <thead><tr class="text-left text-xs text-gray-500 uppercase"><th class="py-1">{{ __('Name') }}</th><th class="py-1">{{ __('Staff ID') }}</th><th class="py-1">{{ __('Login') }}</th><th class="py-1">{{ __('Temporary password') }}</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                @foreach(session('staff_added') as $row)
                    <tr><td class="py-2">{{ $row['name'] }}</td><td class="py-2">{{ $row['staff_id'] }}</td><td class="py-2 font-mono">{{ $row['login'] }}</td><td class="py-2 font-mono">{{ $row['password'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
        <h3 class="font-semibold text-gray-800">{{ __('How it works') }}</h3>
        <ul class="list-disc list-inside text-sm text-gray-600 space-y-1.5">
            <li>{{ __('Needed for everyone: last name, first name and the basic salary. For staff paid by the hour, write "hourly" under pay and the rate per hour as the basic salary.') }}</li>
            <li>{{ __('Roles: teacher, accountant, receptionist, librarian or staff; several separated by commas. Nothing written means teacher.') }}</li>
            <li>{{ __('Someone without an email gets a login made from their name. Post and department are created if the school does not have them yet.') }}</li>
            <li>{{ __('Someone already here (same staff ID, same email, or same name with the same date of birth or phone) is left as they are, so the file can be sent again.') }}</li>
            <li>{{ __('Loans, allowances and leave are added on each person\'s page afterwards.') }}</li>
        </ul>
        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ route('admin.data-migration.staff.template') }}" class="px-4 py-2 rounded-lg border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('Download CSV Template') }}</a>
            @can('data-migration.import')
            <form method="POST" action="{{ route('admin.data-migration.staff.upload') }}" enctype="multipart/form-data" class="flex items-center gap-2">
                @csrf
                <input type="file" name="csv_file" accept=".csv,.txt,.xlsx" required class="text-sm">
                <button class="px-4 py-2 rounded-lg bg-teal-600 text-white text-sm font-medium hover:bg-teal-700">{{ __('Import staff') }}</button>
            </form>
            @endcan
        </div>
    </div>
</div>
@endsection
