@extends('layouts.admin')
@section('title', __('Guide: bringing in a school'))
@section('breadcrumb', __('Academic > Data Migration > Guide'))

@section('content')
<?php
    $sections = [
        [__('Before the visit'), [
            __('Agree the day the school stops writing in its old books. Everything up to that day comes from the school; everything after is entered here.'),
            __('Install the school, choose its level (nursery and primary, secondary, or both), its language section, and finish the set-up so classes, subjects and fees are in place.'),
            __('Download the data pack from the Data Migration page and send it to the school. It holds the school\'s own classes, subjects and fees to check, and one sheet per thing to fill in.'),
            __('Ask for photographs or copies of the paper: the class registers, the fees book or receipt books, the mark sheets, the staff list and pay sheet. They are what the figures are checked against.'),
        ]],
        [__('Pupils'), [
            __('One sheet per class: every pupil on the roll on the day the school joins.'),
            __('Dates as DD/MM/YYYY. Sex as M or F. At least one parent\'s phone number. Phone numbers typed as text, so Excel keeps all the digits.'),
            __('A pupil with a matricule keeps it. Without one, the system gives one; never write the same matricule twice.'),
            __('Two pupils with the same name: both are fine, the date of birth tells them apart. The same pupil written twice is caught and left out.'),
            __('Brothers and sisters: write the same parent phone number, and they are put under the same parent, so the parent sees all of them and pays for all of them.'),
            __('Boarders: write boarding under residence type, so the boarding fee is billed and a bed can be given.'),
            __('A repeater is in the class they are repeating, like any other pupil. Write the previous class if the school wants it on the record.'),
        ]],
        [__('A school that joins in the second or third term'), [
            __('Register only today\'s pupils with the pupil sheets. They are taken to have been in the same class all year.'),
            __('Pupils who changed class during the year: one line each on the Earlier places sheet, with the class they were in and the terms.'),
            __('Pupils who have left since the start of the year: one line each on the Earlier places sheet, with name, sex, date of birth, the class and terms they were in, the day they left and how. They are recorded as gone and appear only on the old mark sheets and results.'),
            __('Pupils who joined during the year: nothing to do. Their marks are left empty for the terms before they came.'),
            __('The marks of every term that is over, sequence by sequence for each class (marks per subject for past years). Print the template of each class and sequence from the system after the pupils are in: it has the pupils down the side and the subjects across. Write ABS for a pupil who was absent, leave a box empty for a subject the pupil does not take.'),
            __('Nursery classes: the competence ratings of each term that is over, A (acquired), D (developing) or N (not yet), with the teacher\'s remark and the days present and absent.'),
            __('Imported marks go for approval like a teacher\'s. Someone other than whoever typed them checks them against the paper, approves them, and then works out the results of the term. The year\'s averages at the end then count every term.'),
        ]],
        [__('Fees and money'), [
            __('The fees of each class are set before the pupils are registered: registering a pupil bills them for the year.'),
            __('Fees paid before the switch: one line per receipt already given this year, with the matricule, the amount, the date and the old receipt number. Partial payments are simply the receipts given; a pupil who has paid everything has receipts adding up to the fees.'),
            __('A receipt larger than what the pupil still owes is refused: check the class fees and the discounts first. If the parent really paid ahead, record what is left over as the pupil\'s credit on their page.'),
            __('Discounts and scholarships: give them on the pupil\'s fees, with the reason, before recording the payments. An administrator approves each one.'),
            __('Payment plans agreed with parents: set them on the pupil\'s page after the fees are in.'),
            __('What is still owed from past years: the Unpaid from past years sheet, by pupil and kind of fee. It goes with the past year in Past Years.'),
            __('The cash box and the bank accounts: one each, with what was in them on the day. The accountant posts one opening entry in the ledger with those balances and the money owed to and by the school.'),
            __('Money paid before the switch is not counted again in today\'s takings or the cash book: it was received and booked in the old books.'),
        ]],
        [__('Staff'), [
            __('One line per member of staff: name, sex, phone, post, department, contract, how they are paid (monthly or hourly) and the basic salary or the rate per hour.'),
            __('Each person gets a login. Print the temporary passwords shown after the import and give each person their own; they choose their own password at the first sign-in.'),
            __('Loans still being paid back, allowances and leave are added on each person\'s page after the import.'),
            __('Then say who teaches what, class by class, so each teacher enters the marks of their own classes.'),
        ]],
        [__('Past years'), [
            __('Only if the school wants its earlier years in the system. Each past year is recorded from the paper: where each pupil was, their results as proclaimed, and what was left unpaid.'),
            __('A past year\'s results are never worked out again: they are as the school proclaimed them, checked by a second person.'),
        ]],
        [__('Parents'), [
            __('Print the parent slips from the Data Migration page and give one to each parent. Each slip works for 30 days.'),
            __('A parent without an email can still be reached by WhatsApp and SMS; the slip waits until they have one.'),
        ]],
        [__('The day the school goes live'), [
            __('Open the go-live check on the Data Migration page. Everything should be done or understood.'),
            __('The head and the bursar compare the figures with their registers and books: pupils by class, fees expected, paid and still owed, money owed from past years, cash and bank.'),
            __('When they agree, sign on the Data Migration page, saying who compared them and with what. From that day, everything is entered here and the old books are kept as they are.'),
            __('Give the school its tunnel so it can be reached from outside (setup.ps1 asks for the tunnel key), connect it to its body under System Settings, EdutrustPay Reporting, and run php artisan edutrustpay:doctor until it says all checks passed.'),
        ]],
    ];
?>
<div class="max-w-4xl mx-auto space-y-6">
    <div class="flex items-start justify-between gap-3">
        <div>
            <a href="{{ route('admin.data-migration.index') }}" class="text-sm text-teal-700 hover:underline">← {{ __('Data Migration') }}</a>
            <h2 class="text-lg font-semibold text-gray-800 mt-1">{{ __('Guide: bringing in a school') }}</h2>
            <p class="text-sm text-gray-500 mt-1">{{ __('For the school and for whoever installs it: what to collect, how to write it, and what happens to it.') }}</p>
        </div>
        <div class="flex gap-2 shrink-0">
            <a href="{{ route('admin.data-migration.pack') }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ __('Data pack (Excel)') }}</a>
            <button type="button" onclick="window.print()" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ __('Print') }}</button>
        </div>
    </div>
    @if($earlier->isNotEmpty())
        <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800">{{ __('This school joins in :term: the marks of :terms are needed, sequence by sequence.', ['term' => $term?->name, 'terms' => $earlier->pluck('name')->implode(', ')]) }}</div>
    @endif
    @foreach($sections as $section)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <h3 class="font-semibold text-gray-800 mb-2">{{ $section[0] }}</h3>
            <ul class="list-disc list-inside text-sm text-gray-600 space-y-1.5">
                @foreach($section[1] as $point)<li>{{ $point }}</li>@endforeach
            </ul>
        </div>
    @endforeach
</div>
@endsection
