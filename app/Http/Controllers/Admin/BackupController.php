<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\CloudCopy;
use App\Services\Backup\SchoolBackup;
use App\Services\EdutrustPay\SchedulerPulse;
use Illuminate\Http\Request;

/**
 * The backups of the school. A backup holds everything about everybody, so
 * the routes are for the super admin alone and a download leaves a trace.
 */
class BackupController extends Controller
{
    public function __construct(private SchoolBackup $backup, private CloudCopy $cloud) {}

    public function index()
    {
        return view('admin.backups.index', [
            'verdict' => $this->backup->verdict(),
            'backups' => $this->backup->all(),
            'known' => $this->backup->remembered(),
            'folder' => $this->backup->folder(),
            'copyFolder' => $this->backup->copyFolder(),
            'hours' => $this->backup->hours(),
            'cloud' => [
                'configured' => $this->cloud->configured(),
                'area' => $this->cloud->area(),
                'state' => $this->cloud->state(),
                'waiting' => $this->cloud->waiting()->count(),
                'files' => \Illuminate\Support\Facades\Schema::hasTable('cloud_file_copies') ? \Illuminate\Support\Facades\DB::table('cloud_file_copies')->count() : 0,
            ],
            'room' => $this->backup->room(),
            'scheduler' => SchedulerPulse::state(),
            'schedulerSetup' => SchedulerPulse::setup(),
        ]);
    }

    public function store()
    {
        try {
            $made = $this->backup->make();
        } catch (BackupFailed $e) {
            return back()->with('error', $e->getMessage());
        }
        AuditLog::log('backup_made', null, null, null, ['file' => $made['name']]);

        if ($said = $this->backup->remembered()['copy_error'] ?? null) {
            return back()->with('error', __('The backup is made, but on this computer only.').' '.$said);
        }

        return back()->with('success', $this->backup->copyFolder()
            ? __('The backup is made and copied to the second folder.')
            : __('The backup is made.'));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'copy_to' => ['nullable', 'string', 'max:500'],
            'hour' => ['required', 'integer', 'between:0,23'],
            'hour2' => ['nullable', 'integer', 'between:0,23', 'different:hour'],
        ]);
        $to = rtrim(trim((string) ($data['copy_to'] ?? '')), " \t");
        // "E:\" is a place, "E:" is not; anything longer needs no last bar.
        $to = preg_match('#^[A-Za-z]:[\\\\/]?$#', $to) ? substr($to, 0, 2).'\\' : rtrim($to, '\\/');

        if ($to !== '' && ($why = $this->backup->refuses($to))) {
            return back()->withInput()->withErrors(['copy_to' => $why]);
        }
        $this->backup->choose($to ?: null, array_filter([(int) $data['hour'], isset($data['hour2']) ? (int) $data['hour2'] : null], fn ($h) => $h !== null));

        // Straight away: the person is here, and the disk is plugged in.
        if ($to !== '' && ($why = $this->backup->copy())) {
            return back()->with('error', $why);
        }

        return back()->with('success', __('Saved.'));
    }

    /** Send what waits for the cloud, now, while somebody watches. */
    public function cloudSend()
    {
        $done = $this->cloud->send(120);
        if ($done['error']) {
            return back()->with('error', $done['error']);
        }

        return back()->with('success', __('Sent to the cloud: :backups backups and :files files.', $done)
            .($done['left'] ? ' '.__(':left files still to go: they go on by themselves.', $done) : ''));
    }

    /** Put a small file in the cloud and read it back. */
    public function cloudCheck()
    {
        $why = $this->cloud->check();

        return $why ? back()->with('error', $why) : back()->with('success', __('The cloud answers: a file was put in and read back.'));
    }

    /** Read a backup back into a database of its own and count what came. */
    public function test(string $name)
    {
        abort_unless($backup = $this->backup->find($name), 404);

        try {
            $back = $this->backup->tryOut($backup);
        } catch (BackupFailed $e) {
            return back()->with('error', $e->getMessage());
        }

        $counted = ['rows' => number_format($back['rows'], 0, '.', ' '), 'tables' => $back['tables']];
        if ($back['differs']) {
            return back()->with('success', __('This backup can be put back: :rows rows in :tables tables.', $counted).' '.implode(' ', $back['differs']).' '.__('It can happen when people are at work while it is made. Try a newer one.'));
        }

        return back()->with('success', __('This backup can be put back: :rows rows in :tables tables, as many as were saved.', $counted));
    }

    /** The clock was wrong when it was made: out of the list, not off the disk. */
    public function setAside(string $name)
    {
        abort_unless($this->backup->find($name)['future'] ?? false, 404);
        if (! $this->backup->setAside($name)) {
            return back()->with('error', __('The file could not be renamed. Is somebody using it?'));
        }
        AuditLog::log('backup_set_aside', null, null, null, ['file' => $name]);

        return back()->with('success', __('It is out of the list. The file is still in the folder, as :name.', ['name' => 'misdated_'.$name]));
    }

    public function download(string $name)
    {
        abort_unless($backup = $this->backup->find($name), 404);
        AuditLog::log('backup_downloaded', null, null, null, ['file' => $name]);

        return response()->download($backup['path']);
    }
}
