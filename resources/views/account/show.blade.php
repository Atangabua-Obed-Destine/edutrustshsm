@extends('layouts.admin')
@section('title', __('My account'))
@section('breadcrumb', __('My account'))

@section('content')
<div class="max-w-3xl space-y-4">
    @if($account->must_change_password)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-must-change>
            {{ __('The password you signed in with was given to you by somebody else. Choose your own to go on: nobody but you will know it.') }}
        </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <h2 class="text-lg font-semibold text-gray-800">{{ $account->full_name }}</h2>
        <p class="text-sm text-gray-500">{{ $account->email }}</p>
        <p class="text-sm text-gray-500 mt-1">{{ __('Roles') }}: {{ $account->roleLabels() }}</p>
        @if($account->last_login_at)<p class="text-sm text-gray-500 mt-1">{{ __('Last signed in: :when', ['when' => $account->last_login_at->format('d/m/Y H:i')]) }}</p>@endif
        @if($account->permissionNames() === [] && ! $account->isSuperAdmin())
            <p class="text-sm text-amber-700 mt-3">{{ __('No screen is open to your role yet. The administrator chooses what a role may do under Roles & Permissions.') }}</p>
        @endif
    </div>

    @include('partials.whatsapp-consent', ['person' => $account, 'action' => route('account.whatsapp'), 'always' => true])

    <form method="POST" action="{{ route('account.password') }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        @csrf @method('PUT')
        <h3 class="text-base font-semibold text-gray-700 mb-4">{{ __('My password') }}</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            @foreach(['current_password' => __('Present password'), 'password' => __('New password'), 'password_confirmation' => __('New password again')] as $field => $label)
                <div>
                    <label for="{{ $field }}" class="block text-sm font-medium text-gray-700 mb-1">{{ $label }}</label>
                    <input type="password" id="{{ $field }}" name="{{ $field }}" required autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg">
                    @error($field) <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <p class="text-xs text-gray-500 mt-3">{{ __('At least 8 characters. Every other place you are signed in will ask for the new one.') }}</p>
        <div class="flex justify-end mt-4">
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2 rounded-lg text-sm font-medium transition">{{ __('Change my password') }}</button>
        </div>
    </form>
</div>
@endsection
