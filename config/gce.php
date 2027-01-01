<?php

/*
|--------------------------------------------------------------------------
| GCE entries file (2027-01-01)
|--------------------------------------------------------------------------
|
| The columns of the CSV of a series' entries: heading => field. The Board's
| exact format was not known when this was written, so the file does not
| claim to be it. When the school brings the Board's template, change the
| headings and their order here; nothing else needs to change.
|
| Fields: centre_number, candidate_number, matricule, kind, surname,
| other_names, date_of_birth, place_of_birth, gender, id_card_number, class,
| subject_count, subject_codes, fee, paid, status.
*/

return [
    'export_columns' => [
        'Centre Number' => 'centre_number',
        'Candidate Number' => 'candidate_number',
        'Student ID' => 'matricule',
        'School or External' => 'kind',
        'Surname' => 'surname',
        'Other Names' => 'other_names',
        'Date of Birth' => 'date_of_birth',
        'Place of Birth' => 'place_of_birth',
        'Gender' => 'gender',
        'ID Card Number' => 'id_card_number',
        'Class' => 'class',
        'Subject Count' => 'subject_count',
        'Subject Codes' => 'subject_codes',
        'Status' => 'status',
    ],
];
