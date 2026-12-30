{{-- The one page the app keeps on the device: shown only with no connection.
     It names the school and how to reach it, and nothing personal. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>{{ __('No connection') }} — {{ $name }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f1f5f9; color: #1e293b; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; padding: 24px; box-sizing: border-box; }
        .box { max-width: 420px; width: 100%; background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 28px 24px; text-align: center; box-shadow: 0 10px 30px rgba(15, 23, 42, .08); }
        img { width: 64px; height: 64px; border-radius: 14px; }
        h1 { font-size: 1.15rem; margin: 14px 0 6px; }
        p { font-size: .92rem; color: #475569; line-height: 1.5; margin: 0 0 10px; }
        .school { font-weight: 600; color: #0f172a; }
        button { margin-top: 10px; padding: 11px 22px; font-size: .95rem; font-weight: 600; color: #fff; background: #1e293b; border: 0; border-radius: 10px; cursor: pointer; }
        .reach { font-size: .82rem; color: #64748b; margin-top: 16px; }
    </style>
</head>
<body>
    <div class="box">
        <img src="{{ route('app.icon', 192) }}" alt="">
        <p class="school">{{ $name }}</p>
        <h1>{{ __('No connection') }}</h1>
        <p>{{ $portal === 'parent'
            ? __('The parent portal needs the internet to show your child\'s fees, results and notices. Nothing is kept on this phone.')
            : __('EduTrust needs the internet, or the school network, to show anything. Nothing is kept on this device.') }}</p>
        <p>{{ __('Check your data or Wi-Fi, then try again.') }}</p>
        <button type="button" onclick="location.reload()">{{ __('Try again') }}</button>
        @if ($school?->phone || $school?->email)
            <p class="reach">{{ __('To reach the school:') }} {{ collect([$school->phone, $school->email])->filter()->implode(' · ') }}</p>
        @endif
    </div>
</body>
</html>
