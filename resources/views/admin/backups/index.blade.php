@extends('layouts.admin')

@section('title', __('Backups'))

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ __('Backups') }}</h1>
            <p class="text-sm text-gray-500 mt-1">{{ __('One file holds everything the school has recorded: pupils, marks, fees, accounts, staff and their documents.') }}</p>
        </div>
        <form method="POST" action="{{ route('admin.backups.store') }}" class="shrink-0">
            @csrf
            <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-white px-5 py-2.5 rounded-lg text-sm font-medium">{{ __('Back up now') }}</button>
        </form>
    </div>

    {{-- How it stands, in one line --}}
    <div role="status" @class([
        'rounded-xl border px-5 py-4',
        'bg-emerald-50 border-emerald-200 text-emerald-900' => $verdict['level'] === 'ok',
        'bg-amber-50 border-amber-200 text-amber-900' => $verdict['level'] === 'warn',
        'bg-red-50 border-red-200 text-red-900' => $verdict['level'] === 'error',
    ])>
        <p class="font-semibold">{{ $verdict['title'] }}</p>
        <p class="text-sm mt-0.5">{{ $verdict['message'] }}</p>
    </div>

    {{-- Where and when --}}
    <form method="POST" action="{{ route('admin.backups.update') }}" class="bg-white rounded-xl border border-gray-200 p-5 space-y-4">
        @csrf
        @method('PUT')
        <h2 class="font-semibold text-gray-800">{{ __('Where the backups go') }}</h2>
        <div>
            <p class="text-xs font-medium text-gray-500">{{ __('On this computer') }}</p>
            <p class="font-mono text-sm text-gray-800 break-all">{{ $folder }}</p>
        </div>
        <div>
            <label for="copy_to" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Second folder') }}</label>
            <input type="text" id="copy_to" name="copy_to" value="{{ old('copy_to', $copyFolder) }}" placeholder="E:\EduTrust backups" autocomplete="off" spellcheck="false" aria-describedby="copy_to_hint"
                   class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm font-mono">
            @error('copy_to') <p class="text-red-600 text-sm mt-1" role="alert">{{ $message }}</p> @enderror
            <p id="copy_to_hint" class="text-xs text-gray-500 mt-1">{{ __('A folder on a USB disk or a second disk of the server computer, or a folder that Google Drive or OneDrive sends to the internet. If the disk is away one day, the missing backups are copied when it is back.') }}</p>
        </div>
        <div>
            <label for="hour" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Made every day from') }}</label>
            <div class="flex flex-wrap items-center gap-2">
                <select id="hour" name="hour" class="w-28 px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    @foreach (range(0, 23) as $h)
                        <option value="{{ $h }}" @selected((int) old('hour', $hours[0]) === $h)>{{ sprintf('%02d:00', $h) }}</option>
                    @endforeach
                </select>
                <label for="hour2" class="text-sm text-gray-600">{{ __('and again from') }}</label>
                <select id="hour2" name="hour2" class="w-32 px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    <option value="">{{ __('once a day') }}</option>
                    @foreach (range(0, 23) as $h)
                        <option value="{{ $h }}" @selected((string) old('hour2', $hours[1] ?? '') === (string) $h)>{{ sprintf('%02d:00', $h) }}</option>
                    @endforeach
                </select>
            </div>
            @error('hour') <p class="text-red-600 text-sm mt-1" role="alert">{{ $message }}</p> @enderror
            @error('hour2') <p class="text-red-600 text-sm mt-1" role="alert">{{ $message }}</p> @enderror
            <p class="text-xs text-gray-500 mt-1">{{ __('Choose hours when the computer is still on. If it was off, the backup is made when it is next switched on.') }}</p>
        </div>
        <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save') }}</button>
    </form>

    {{-- The cloud --}}
    <div class="bg-white rounded-xl border border-gray-200 p-5 space-y-3" data-cloud>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="font-semibold text-gray-800">{{ __('The cloud') }}</h2>
                <p class="text-sm text-gray-500 mt-0.5">{{ __('The database goes up after every backup, and every uploaded file goes up once, soon after it is saved. Nothing in the cloud can be removed for 30 days.') }}</p>
            </div>
            @if ($cloud['configured'])
            <div class="flex gap-2 shrink-0">
                <form method="POST" action="{{ route('admin.backups.cloud-check') }}">
                    @csrf
                    <button type="submit" class="text-sm font-medium border border-gray-300 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Check') }}</button>
                </form>
                <form method="POST" action="{{ route('admin.backups.cloud-send') }}">
                    @csrf
                    <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-white text-sm font-medium rounded-lg px-4 py-2">{{ __('Send now') }}</button>
                </form>
            </div>
            @endif
        </div>
        @if ($cloud['configured'])
        <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
            <div><dt class="text-xs text-gray-500">{{ __('Area') }}</dt><dd class="font-mono text-gray-800">{{ $cloud['area'] }}</dd></div>
            <div><dt class="text-xs text-gray-500">{{ __('Last database sent') }}</dt><dd class="text-gray-800">{{ isset($cloud['state']['backup_at']) ? \Carbon\Carbon::parse($cloud['state']['backup_at'])->format('d/m/Y H:i') : __('not yet') }}</dd></div>
            <div><dt class="text-xs text-gray-500">{{ __('Files') }}</dt><dd class="text-gray-800">{{ __(':sent in the cloud', ['sent' => number_format($cloud['files'], 0, '.', ' ')]) }}@if (($cloud['state']['files_left'] ?? 0) > 0), {{ __(':left still to go', ['left' => number_format($cloud['state']['files_left'], 0, '.', ' ')]) }}@endif</dd></div>
        </dl>
        @if ($cloud['waiting'] > 0)
            <p class="text-sm text-amber-700">{{ trans_choice('{1} One backup is waiting here for the internet.|[2,*] :count backups are waiting here for the internet.', $cloud['waiting'], ['count' => $cloud['waiting']]) }}</p>
        @endif
        @if ($cloud['state']['error'] ?? null)
            <p class="text-sm text-red-700" role="alert">{{ $cloud['state']['error'] }}</p>
        @endif
        @else
        <p class="text-sm text-amber-700">{{ __('Not set up on this computer. Whoever installs EduTrust puts the key of this school\'s area in the settings file (.env); the installer asks for it.') }}</p>
        @endif
    </div>

    @if ($scheduler !== 'running')
    <div class="bg-white rounded-xl border border-amber-200 p-5">
        <h2 class="font-semibold text-gray-800">{{ __('Backups are not made on their own yet') }}</h2>
        <p class="text-sm text-gray-600 mt-1">{{ __('The scheduler, which does the daily work of EduTrust, is not running on this computer. Until it does, press “Back up now” every day.') }}</p>
        @if ($schedulerSetup['trial'] ?? false)
        <p class="text-sm text-gray-600 mt-3">{{ __('This is a trial of EduTrust: it has no scheduler, and nothing starts it. On a school\'s server the installer sets it up.') }}</p>
        @else
        <p class="text-sm text-gray-600 mt-3">
            @if ($schedulerSetup['windows'])
                {{ __('To start it, once: open “Command Prompt” as Administrator (right-click, Run as administrator), paste this line and press Enter:') }}
            @else
                {{ __('To start it, once: add this line as a cron job of the web server\'s user:') }}
            @endif
        </p>
        <pre class="mt-2 select-all whitespace-pre-wrap break-all rounded-lg border border-gray-200 bg-gray-50 p-3 font-mono text-xs text-gray-800">{{ $schedulerSetup['command'] }}</pre>
        @endif
    </div>
    @endif

    {{-- The backups --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200">
            <h2 class="font-semibold text-gray-800">{{ __('Backups on this computer') }}</h2>
            <p class="text-xs text-gray-500 mt-0.5">{{ __('Every backup of the last :days days is kept, then the last one of each month for :months months.', ['days' => config('backup.keep_days'), 'months' => config('backup.keep_months')]) }}</p>
            @foreach ($room as $where => $r)
                <p class="text-xs text-gray-500 mt-0.5">
                    <span class="font-medium text-gray-700">{{ $where === 'here' ? __('On this computer') : __('Second folder') }}:</span>
                    {{ __($r['count'] === 1 ? 'One backup takes :size. :free is free, room for :more more.' : ':count backups take :size. :free is free, room for :more more.', [
                        'count' => $r['count'], 'size' => \App\Support\FileSize::of($r['size']),
                        'free' => \App\Support\FileSize::of($r['free']),
                        'more' => $r['more'] > 999 ? __('over 1 000') : $r['more'],
                    ]) }}
                </p>
            @endforeach
        </div>
        @if ($backups->isEmpty())
            <p class="px-5 py-8 text-center text-sm text-gray-500">{{ __('None yet. Press “Back up now” to make the first one.') }}</p>
        @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-500">
                    <tr>
                        <th class="px-5 py-3">{{ __('Made on') }}</th>
                        <th class="px-5 py-3 text-right">{{ __('Size') }}</th>
                        <th class="px-5 py-3">{{ __('Second folder') }}</th>
                        <th class="px-5 py-3 text-right">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($backups as $b)
                    <tr>
                        <td class="px-5 py-3 whitespace-nowrap">
                            <span class="font-medium text-gray-900">{{ $b['at']->format('d/m/Y H:i') }}</span>
                            @if ($b['future'])
                                <span class="block text-xs text-red-600">{{ __('This date is still to come') }}</span>
                            @endif
                            @if (($known['tested']['name'] ?? null) === $b['name'] && $known['tested']['ok'] !== null)
                                @if ($known['tested']['ok'])
                                <span class="block text-xs {{ empty($known['tested']['differs']) ? 'text-emerald-700' : 'text-amber-700' }}">{{ empty($known['tested']['differs']) ? __('Read back in full') : __('Read back, with other figures than were counted') }}</span>
                                @else
                                <span class="block text-xs text-red-600">{{ __('Could not be read back') }}</span>
                                @endif
                            @endif
                        </td>
                        <td class="px-5 py-3 text-right whitespace-nowrap text-gray-600">{{ \App\Support\FileSize::of($b['size']) }}</td>
                        <td class="px-5 py-3 text-gray-600">{{ $b['copied'] ? __('Copied') : __('Not copied') }}</td>
                        <td class="px-5 py-3">
                            <div class="flex items-center justify-end gap-4">
                                @if ($b['future'])
                                <form method="POST" action="{{ route('admin.backups.set-aside', $b['name']) }}" data-ask="{{ __('This computer says it is :now. Set this backup aside only if that is right.', ['now' => now()->format('d/m/Y H:i')]) }}">
                                    @csrf
                                    <button type="submit" class="text-red-600 hover:text-red-800 font-medium whitespace-nowrap">{{ __('Set aside') }}</button>
                                </form>
                                @endif
                                <form method="POST" action="{{ route('admin.backups.test', $b['name']) }}">
                                    @csrf
                                    <button type="submit" class="text-blue-600 hover:text-blue-800 font-medium whitespace-nowrap">{{ __('Try it') }}</button>
                                </form>
                                <a href="{{ route('admin.backups.download', $b['name']) }}" class="text-blue-600 hover:text-blue-800 font-medium">{{ __('Download') }}</a>
                            </div>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
        <div class="px-5 py-4 border-t border-gray-200 text-xs text-gray-500 space-y-1">
            <p>{{ __('“Try it” reads the backup into a database made for the purpose, counts what came back and removes that database. Nothing of the school changes. It is also done on its own once a month.') }}</p>
            <p>{{ __('Whoever has a backup can read everything in it. Keep the disk locked away. Each download is written in the audit log.') }}</p>
            <p>{{ \App\Support\WindowsInstaller::folder() ? __('To put a backup back on this or another computer, type in PowerShell, opened as administrator:') : __('To put a backup back on this or another computer, type in the EduTrust folder:') }} <span class="font-mono text-gray-700">{{ \App\Support\WindowsInstaller::say('php artisan edutrust:restore') }} "…"</span></p>
            <p>{{ __('The .env file of this computer is not in the backups. Keep a copy of it apart.') }}</p>
        </div>
    </div>
</div>
@endsection
