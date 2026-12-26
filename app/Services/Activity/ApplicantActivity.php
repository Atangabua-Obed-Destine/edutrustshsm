<?php

namespace App\Services\Activity;

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\AdmissionStep;
use App\Models\Applicant;

/**
 * What someone applying to the school has to do next, or simply where each
 * application stands: the same facts as the portal's own pages.
 */
class ApplicantActivity
{
    public function items(Applicant $applicant): array
    {
        $applications = $applicant->applications()->with(['form', 'admissionSteps'])->orderByDesc('id')->limit(5)->get();

        if ($applications->isEmpty()) {
            return AcademicSession::openForAdmission()->isEmpty() ? [] : [Activity::item('start', 'unfinished', 'pencil', '#b54708',
                __('You have not applied yet'), __('Admissions are open'), __('Apply'), route('apply.create'))];
        }

        return $applications->flatMap(fn (AdmissionApplication $a) => Activity::gather($this, ['application'], fn () => $this->application($a)))->all();
    }

    public function links(Applicant $applicant): array
    {
        return [
            [route('apply.dashboard'), 'folder', __('My applications')],
            [route('apply.password'), 'key', __('My password')],
        ];
    }

    protected function application(AdmissionApplication $app): array
    {
        $what = trim(($app->form?->name ?? '').' · '.$app->application_number, ' ·');
        $see = route('apply.show', $app);
        $key = 'app'.$app->id;

        // Sent back at a step. The office's note is its own and is not shown
        // here, as on the application's page: the family asks the school.
        $last = $app->admissionSteps->last();
        if ($last?->outcome === AdmissionStep::RETURNED && in_array($app->status, ['pending', 'under_review'], true)) {
            return [Activity::item($key.'_back_'.$last->id, 'now', 'upload', '#d92d20', __('The school needs something more from you'),
                $what.' · '.(AdmissionApplication::stepLabels()[$last->step] ?? '').': '.__('ask the school what is missing'), __('See'), $see, null, __('Your application'), true)];
        }

        return match ($app->status) {
            'accepted' => [Activity::item($key.'_admitted', 'progress', 'check', '#15803d', __('You have been admitted'), $what, __('What next'), $see)],
            'rejected', 'enrolled' => [],
            default => [Activity::item($key.'_stage', 'progress', 'clock', '#0e7490', $app->status_badge['label'],
                $what.(($next = $app->nextStep()) ? ' · '.__('Next: :step', ['step' => AdmissionApplication::stepLabels()[$next]]) : ''), __('Follow'), $see)],
        };
    }
}
