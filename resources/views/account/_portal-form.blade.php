{{-- The password form of the parent and applicant portals. $action, $account --}}
@if($account->must_change_password)
    <div style="max-width:560px; margin-bottom:16px; background:#fffbeb; border:1px solid #fde68a; color:#92400e; border-radius:10px; padding:12px 16px; font-size:0.85rem;" data-must-change>
        {{ __('The password you signed in with was given to you by somebody else. Choose your own to go on: nobody but you will know it.') }}
    </div>
@endif
<form method="POST" action="{{ $action }}" style="max-width:560px; background:#fff; border-radius:12px; box-shadow:0 1px 3px rgba(0,0,0,0.07); padding:22px;">
    @csrf @method('PUT')
    @foreach(['current_password' => __('Present password'), 'password' => __('New password'), 'password_confirmation' => __('New password again')] as $field => $label)
        <div style="margin-bottom:14px;">
            <label for="{{ $field }}" style="display:block; font-size:0.78rem; font-weight:600; color:#374151; margin-bottom:6px;">{{ $label }}</label>
            <input type="password" id="{{ $field }}" name="{{ $field }}" required autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}"
                   style="width:100%; padding:11px 13px; border:1px solid #d1d5db; border-radius:8px; font-size:0.88rem;">
            @error($field) <p style="color:#dc2626; font-size:0.76rem; margin-top:4px;">{{ $message }}</p> @enderror
        </div>
    @endforeach
    <p style="font-size:0.76rem; color:#64748b; margin-bottom:14px;">{{ __('At least 8 characters.') }}</p>
    <button type="submit" style="background:#0f766e; color:#fff; border:0; padding:10px 20px; border-radius:8px; font-size:0.85rem; font-weight:600; cursor:pointer;">{{ __('Change my password') }}</button>
</form>
