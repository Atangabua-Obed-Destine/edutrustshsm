{{--
    One line above the counter while money taken does not reach the accounts
    (App\Services\Accounting\BooksReady). Quiet once the books are set up.
--}}
<?php $notReady = \App\Services\Accounting\BooksReady::missing(); ?>
@if($notReady !== [])
<div class="mb-5 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
    <strong>{{ __('Receipts are right, but the money does not reach the accounts yet:') }}</strong> {{ implode('; ', $notReady) }}.
    @if(auth()->user()->can('school-settings.edit'))
        <a href="{{ route('admin.school-standard.index') }}" class="font-medium underline underline-offset-2">{{ __('Finish the set-up') }}</a>
    @elseif(auth()->user()->can('account-mapping.edit'))
        <a href="{{ route('admin.account-mappings.index') }}" class="font-medium underline underline-offset-2">{{ __('Set the accounts') }}</a>
    @else
        {{ __('Tell the accountant.') }}
    @endif
</div>
@endif
