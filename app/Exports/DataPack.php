<?php

namespace App\Exports;

use App\Http\Controllers\Admin\BulkUploadController;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\FeeStructure;
use App\Models\SchoolSetting;
use App\Models\Term;
use App\Services\Migration\EarlierPlaces;
use App\Services\Migration\MarkSheetImport;
use App\Services\Migration\NurseryRatingsImport;
use App\Services\Migration\StaffImport;
use App\Services\NurseryAssessmentService;
use App\Services\TermResultCalculator;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The workbook a school fills in before it joins: what is already set up
 * here (classes, subjects, fees, competences) for it to check, and one sheet
 * per file it hands back, with the headings the imports read. Every sheet to
 * fill has its headings on the first line, so it uploads as it is: open the
 * sheet, save, upload (App\Support\SchoolCsv reads the sheet showing).
 */
class DataPack implements WithMultipleSheets
{
    public function sheets(): array
    {
        $session = AcademicSession::current();
        $now = Term::current();
        $earlier = $now ? Term::where('term_number', '<', $now->term_number)->orderBy('term_number')->get() : collect();
        $classes = ClassSection::with(['form', 'stream'])->orderBy('name')->get();
        $sheets = app(MarkSheetImport::class);
        $school = SchoolSetting::current();

        $readme = [
            [$school?->school_name ?? config('app.name')],
            [__('Data pack for joining the system').($session ? ' — '.$session->name : '').($now ? ', '.$now->name : '')],
            [''],
            [__('How to fill it in')],
            ['1. '.__('Check the sheets Classes, Subjects and Fees: they show what is set up. Tell us what is wrong before anything else.')],
            ['2. '.__('One sheet per class for the pupils on the roll today (sheets starting "Pupils"). Dates as DD/MM/YYYY, sex as M or F, phone numbers typed as text.')],
            ['3. '.__('Fees paid before the switch: one line per receipt already given this year.')],
            ['4. '.__('Earlier places: only pupils who changed class during the year or have left since. Everyone else is taken to have been in the same class all year.')],
            ['5. '.__('Staff: one line per member of staff, with the basic salary.')],
            ['6. '.__('Unpaid from past years: what each pupil still owes from earlier years, by kind of fee.')],
            ['7. '.__('Marks of the terms that are over are filled in on the mark sheets printed from the system, one per class and sequence, after the pupils are in.')],
            [''],
            [__('Do not rename the headings on the first line. Leave a box empty rather than writing "N/A".')],
        ];
        if ($earlier->isNotEmpty()) {
            $readme[] = [__('Terms already over, whose marks are needed sequence by sequence: :terms', ['terms' => $earlier->pluck('name')->implode(', ')])];
        }

        $list = [new PackSheet(__('Read me'), [], $readme)];
        $list[] = new PackSheet(__('Classes'), [__('Class'), __('Level'), __('Form'), __('Stream'), __('Pupils on the roll')], $classes->map(fn ($c) => [
            $c->name, \App\Models\Form::levelLabel($c->form?->school_level), $c->form?->name, $c->stream?->name, $c->activeStudents()->count(),
        ])->all());
        $list[] = new PackSheet(__('Subjects'), [__('Class'), __('Code'), __('Subject'), __('Coefficient')], $classes->flatMap(function ($c) use ($sheets) {
            if (NurseryAssessmentService::isNursery($c->form)) {
                return [];
            }
            $coef = DB::table('form_subject')->where('form_id', $c->form_id)->pluck('coefficient', 'subject_id');

            return $sheets->subjects($c)->map(fn ($s) => [$c->name, $s->code, $s->name, $coef[$s->id] ?? 1]);
        })->all());
        $list[] = new PackSheet(__('Fees'), [__('Form'), __('Stream'), __('Kind of fee'), __('Amount')], $session ? FeeStructure::with(['form', 'feeCategory', 'stream'])
            ->where('academic_session_id', $session->id)->get()->sortBy(fn ($f) => [$f->form?->display_order, $f->feeCategory?->name])
            ->map(fn ($f) => [$f->form?->name, $f->stream?->name, $f->feeCategory?->name, (float) $f->amount])->values()->all() : []);
        $nursery = $classes->filter(fn ($c) => NurseryAssessmentService::isNursery($c->form));
        if ($nursery->isNotEmpty()) {
            $ratings = app(NurseryRatingsImport::class);
            $list[] = new PackSheet(__('Competences'), [__('Class'), __('Column'), __('Competence')], $nursery->flatMap(fn ($c) => $ratings->competences($c)
                ->map(fn ($k) => [$c->name, 'C'.$k->id, $k->description]))->all());
        }

        $pupilHeads = array_map(fn ($h) => rtrim($h, '*'), BulkUploadController::COLUMNS);
        foreach ($classes as $c) {
            $list[] = new PackSheet(mb_substr(__('Pupils').' '.$c->name, 0, 31), $pupilHeads, []);
        }
        $list[] = new PackSheet(__('Fees paid before'), ['matricule', 'amount', 'date', 'old_receipt', 'payer_name'], []);
        if ($earlier->isNotEmpty()) {
            $list[] = new PackSheet(__('Earlier places'), EarlierPlaces::COLUMNS, []);
        }
        $list[] = new PackSheet(__('Staff'), array_map(fn ($h) => rtrim($h, '*'), StaffImport::COLUMNS), []);
        $list[] = new PackSheet(__('Unpaid from past years'), ['matricule', 'name', 'category', 'amount'], []);

        return $list;
    }
}
