{{-- A form that arrived after its sign-in had gone. See App\Support\LostSession. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Nothing you typed is lost') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; color: #0f172a; font: 16px/1.5 system-ui, "Segoe UI", sans-serif; }
        main { max-width: 32rem; padding: 1.5rem; }
        h1 { font-size: 1.35rem; margin: 0 0 .5rem; }
        p, ol { margin: 0 0 1rem; color: #475569; }
        ol { padding-left: 1.2rem; }
        a, button { display: inline-block; padding: .65rem 1.1rem; border-radius: .5rem; border: 1px solid #1e293b; background: #1e293b; color: #fff; font: inherit; text-decoration: none; cursor: pointer; }
        a { background: #fff; color: #1e293b; }
        #standing { font-weight: 600; color: #0f172a; }
        #standing.not { color: #b91c1c; }
        .row { display: flex; flex-wrap: wrap; gap: .75rem; }
    </style>
</head>
<body>
    @include('partials.going', ['mark' => false])
<main>
    <h1>{{ __('Nothing you typed is lost') }}</h1>
    <p>{{ __('You were signed out before the form arrived, so it is not saved yet. It is kept on this page: do not close it.') }}</p>
    <ol>
        <li>{{ __('Sign in again. It opens in another window.') }}</li>
        <li>{{ __('Come back here and press "Save what I typed".') }}</li>
    </ol>
    @if($hadFiles)
        <p>{{ __('The files you chose cannot be kept: add them again afterwards.') }}</p>
    @endif
    <p id="standing" role="status">{{ $name ? __('Signed in as :name.', ['name' => $name]) : __('Not signed in yet.') }}</p>

    <form method="POST" action="{{ $action }}" id="again">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        @foreach($fields as $box => $value)
        <input type="hidden" name="{{ $box }}" value="{{ $value }}">
        @endforeach
        <div class="row">
            <a href="{{ $login }}" target="_blank" rel="opener">{{ __('Sign in again') }}</a>
            <button>{{ __('Save what I typed') }}</button>
        </div>
    </form>
</main>
<script>
(function () {
    const form = document.getElementById('again');
    const line = document.getElementById('standing');
    const T = {!! json_encode([
        'as' => __('Signed in as :name.', ['name' => '%s']),
        'not' => __('Not signed in yet.'),
        'off' => __('The server does not answer. Try again in a moment.'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};

    async function ask() {
        try {
            const answer = await fetch(@json($standing), { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });
            const now = await answer.json();
            line.textContent = now.name ? T.as.replace('%s', now.name) : T.not;
            line.className = now.name ? '' : 'not';
            if (now.token) form.elements.namedItem('_token').value = now.token;
            return Boolean(now.name);
        } catch (e) {
            line.textContent = T.off;
            line.className = 'not';
            return false;
        }
    }

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!await ask()) return;
        // Sent as from the page it was filled in on, so the answer (saved,
        // or a mistake to correct with what was typed) opens there.
        const from = @json($from);
        if (from) history.replaceState(null, '', from);
        // A box of the sheet may itself be called "submit".
        HTMLFormElement.prototype.submit.call(form);
    });
    window.addEventListener('focus', ask);
    document.addEventListener('visibilitychange', () => document.hidden || ask());
})();
</script>
</body>
</html>
