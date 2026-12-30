<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Stream;
use App\Models\Subject;
use Illuminate\Database\Seeder;

/**
 * The curriculum every school starts from. The school itself and its first
 * account come from the install page (App\Services\SchoolInstaller).
 */
class DefaultDataSeeder extends Seeder
{
    public function run(): void
    {
        // Secondary forms (Form 1-5 = First Cycle, Lower/Upper Sixth = Second Cycle).
        // Forms 1 to 3 take the same subjects: the streams begin in Form 4. A
        // school that does it otherwise ticks "Has streams" on the class.
        $forms = [
            ['name' => 'Form 1', 'short_name' => 'F1', 'school_level' => 'secondary', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 1, 'has_streams' => false],
            ['name' => 'Form 2', 'short_name' => 'F2', 'school_level' => 'secondary', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 2, 'has_streams' => false],
            ['name' => 'Form 3', 'short_name' => 'F3', 'school_level' => 'secondary', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 3, 'has_streams' => false],
            ['name' => 'Form 4', 'short_name' => 'F4', 'school_level' => 'secondary', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 4, 'has_streams' => true],
            ['name' => 'Form 5', 'short_name' => 'F5', 'school_level' => 'secondary', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 5, 'has_streams' => true],
            ['name' => 'Lower Sixth', 'short_name' => 'LS', 'school_level' => 'secondary', 'level' => 'second_cycle', 'education_system' => 'english', 'display_order' => 6, 'has_streams' => true],
            ['name' => 'Upper Sixth', 'short_name' => 'US', 'school_level' => 'secondary', 'level' => 'second_cycle', 'education_system' => 'english', 'display_order' => 7, 'has_streams' => true],

            // Nursery & Primary classes (no streams)
            ['name' => 'Nursery 1', 'short_name' => 'N1', 'school_level' => 'nursery_primary', 'level' => 'nursery', 'education_system' => 'english', 'display_order' => 1, 'has_streams' => false],
            ['name' => 'Nursery 2', 'short_name' => 'N2', 'school_level' => 'nursery_primary', 'level' => 'nursery', 'education_system' => 'english', 'display_order' => 2, 'has_streams' => false],
            ['name' => 'Nursery 3', 'short_name' => 'N3', 'school_level' => 'nursery_primary', 'level' => 'nursery', 'education_system' => 'english', 'display_order' => 3, 'has_streams' => false],
            ['name' => 'Class 1', 'short_name' => 'C1', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 4, 'has_streams' => false],
            ['name' => 'Class 2', 'short_name' => 'C2', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 5, 'has_streams' => false],
            ['name' => 'Class 3', 'short_name' => 'C3', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 6, 'has_streams' => false],
            ['name' => 'Class 4', 'short_name' => 'C4', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 7, 'has_streams' => false],
            ['name' => 'Class 5', 'short_name' => 'C5', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 8, 'has_streams' => false],
            ['name' => 'Class 6', 'short_name' => 'C6', 'school_level' => 'nursery_primary', 'level' => 'primary', 'education_system' => 'english', 'display_order' => 9, 'has_streams' => false],
        ];

        foreach ($forms as $form) {
            Form::create($form);
        }

        // Streams
        Stream::create(['name' => 'General', 'code' => 'GEN', 'is_general' => true]);
        $science = Stream::create(['name' => 'Science', 'code' => 'SCI']);
        $arts = Stream::create(['name' => 'Arts', 'code' => 'ART']);
        Stream::create(['name' => 'Commercial', 'code' => 'COM']);

        // Attach streams only to forms that use streams (secondary); nursery/primary have none
        $allStreams = Stream::all();
        foreach (Form::where('has_streams', true)->get() as $form) {
            $form->streams()->attach($allStreams);
        }

        // Departments
        $departmentNames = [
            'Languages', 'Sciences', 'Mathematics', 'Social Sciences',
            'Commercial Studies', 'Technical Studies', 'Physical Education', 'Religious Studies',
        ];

        $deptModels = [];
        foreach ($departmentNames as $name) {
            $deptModels[$name] = Department::create(['name' => $name]);
        }

        // Subjects (Cameroon Anglophone curriculum). A subject with a level is
        // offered at that level only; one without (English, French) at both.
        $subjects = [
            // The primary school's own
            ['name' => 'Science and Technology', 'code' => 'P-SCT', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Information and Communication Technologies', 'code' => 'P-ICT', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Social Studies', 'code' => 'P-SST', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Vocational Studies', 'code' => 'P-VOC', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'Arts and Crafts', 'code' => 'P-ART', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'National Languages and Cultures', 'code' => 'P-NLC', 'school_level' => 'nursery_primary', 'department_id' => $deptModels['Languages']->id],

            // Languages
            ['name' => 'English Language', 'code' => 'ENG', 'department_id' => $deptModels['Languages']->id],
            ['name' => 'French', 'code' => 'FRE', 'department_id' => $deptModels['Languages']->id],
            ['name' => 'Literature in English', 'code' => 'LIT', 'school_level' => 'secondary', 'department_id' => $deptModels['Languages']->id],
            ['name' => 'Spanish', 'code' => 'SPA', 'school_level' => 'secondary', 'department_id' => $deptModels['Languages']->id],
            ['name' => 'German', 'code' => 'GER', 'school_level' => 'secondary', 'department_id' => $deptModels['Languages']->id],

            // Sciences
            ['name' => 'Mathematics', 'code' => 'MAT', 'department_id' => $deptModels['Mathematics']->id],
            ['name' => 'Additional Mathematics', 'code' => 'ADD', 'school_level' => 'secondary', 'department_id' => $deptModels['Mathematics']->id],
            ['name' => 'Physics', 'code' => 'PHY', 'school_level' => 'secondary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Chemistry', 'code' => 'CHE', 'school_level' => 'secondary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Biology', 'code' => 'BIO', 'school_level' => 'secondary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Computer Science', 'code' => 'CSC', 'school_level' => 'secondary', 'department_id' => $deptModels['Sciences']->id],
            ['name' => 'Further Mathematics', 'code' => 'FMA', 'school_level' => 'secondary', 'department_id' => $deptModels['Mathematics']->id],

            // Social Sciences
            ['name' => 'History', 'code' => 'HIS', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Geography', 'code' => 'GEO', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Economics', 'code' => 'ECO', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Citizenship Education', 'code' => 'CIT', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Logic', 'code' => 'LOG', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],
            ['name' => 'Philosophy', 'code' => 'PHI', 'school_level' => 'secondary', 'department_id' => $deptModels['Social Sciences']->id],

            // Commercial Studies
            ['name' => 'Commerce', 'code' => 'COM', 'school_level' => 'secondary', 'department_id' => $deptModels['Commercial Studies']->id],
            ['name' => 'Accounting', 'code' => 'ACC', 'school_level' => 'secondary', 'department_id' => $deptModels['Commercial Studies']->id],
            ['name' => 'Business Studies', 'code' => 'BUS', 'school_level' => 'secondary', 'department_id' => $deptModels['Commercial Studies']->id],
            ['name' => 'Financial Accounting', 'code' => 'FAC', 'school_level' => 'secondary', 'department_id' => $deptModels['Commercial Studies']->id],
            ['name' => 'Management', 'code' => 'MGT', 'school_level' => 'secondary', 'department_id' => $deptModels['Commercial Studies']->id],

            // Technical Studies
            ['name' => 'Food and Nutrition', 'code' => 'FNU', 'school_level' => 'secondary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'Home Economics', 'code' => 'HEC', 'school_level' => 'secondary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'Technical Drawing', 'code' => 'TDR', 'school_level' => 'secondary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'Woodwork', 'code' => 'WOD', 'school_level' => 'secondary', 'department_id' => $deptModels['Technical Studies']->id],
            ['name' => 'Metalwork', 'code' => 'MET', 'school_level' => 'secondary', 'department_id' => $deptModels['Technical Studies']->id],

            // Physical Education
            ['name' => 'Physical Education', 'code' => 'PHE', 'department_id' => $deptModels['Physical Education']->id],
            ['name' => 'Sports Science', 'code' => 'SSC', 'school_level' => 'secondary', 'department_id' => $deptModels['Physical Education']->id],

            // Religious Studies
            ['name' => 'Christian Religious Studies', 'code' => 'CRS', 'department_id' => $deptModels['Religious Studies']->id],
            ['name' => 'Islamic Religious Studies', 'code' => 'IRS', 'department_id' => $deptModels['Religious Studies']->id],
            ['name' => 'Moral Education', 'code' => 'MOR', 'department_id' => $deptModels['Religious Studies']->id],
        ];

        foreach ($subjects as $subject) {
            Subject::create($subject);
        }

        // Grade Scale (Cameroon 0-20 system)
        $grades = [
            ['grade' => 'A+', 'min_mark' => 18.0, 'max_mark' => 20.0, 'description' => 'Excellent', 'display_order' => 1],
            ['grade' => 'A',  'min_mark' => 16.0, 'max_mark' => 17.9, 'description' => 'Very Good', 'display_order' => 2],
            ['grade' => 'B+', 'min_mark' => 15.0, 'max_mark' => 15.9, 'description' => 'Good', 'display_order' => 3],
            ['grade' => 'B',  'min_mark' => 14.0, 'max_mark' => 14.9, 'description' => 'Fairly Good', 'display_order' => 4],
            ['grade' => 'C+', 'min_mark' => 13.0, 'max_mark' => 13.9, 'description' => 'Satisfactory', 'display_order' => 5],
            ['grade' => 'C',  'min_mark' => 12.0, 'max_mark' => 12.9, 'description' => 'Average', 'display_order' => 6],
            ['grade' => 'D+', 'min_mark' => 11.0, 'max_mark' => 11.9, 'description' => 'Below Average', 'display_order' => 7],
            ['grade' => 'D',  'min_mark' => 10.0, 'max_mark' => 10.9, 'description' => 'Pass', 'display_order' => 8],
            ['grade' => 'E',  'min_mark' => 8.0,  'max_mark' => 9.9,  'description' => 'Poor', 'display_order' => 9],
            ['grade' => 'F',  'min_mark' => 0.0,  'max_mark' => 7.9,  'description' => 'Fail', 'display_order' => 10],
        ];

        foreach ($grades as $grade) {
            GradeScale::create($grade);
        }

        // Fee Categories
        $feeCategories = [
            ['name' => 'Tuition Fee', 'code' => 'TUI', 'is_mandatory' => true, 'is_refundable' => false, 'is_tuition' => true],
            ['name' => 'Registration Fee', 'code' => 'REG', 'is_mandatory' => true, 'is_refundable' => false],
            ['name' => 'PTA Levy', 'code' => 'PTA', 'is_mandatory' => true, 'is_refundable' => false],
            ['name' => 'Sports Fee', 'code' => 'SPT', 'is_mandatory' => true, 'is_refundable' => false],
            ['name' => 'Library Fee', 'code' => 'LIB', 'is_mandatory' => true, 'is_refundable' => false],
            ['name' => 'Lab Fee', 'code' => 'LAB', 'is_mandatory' => false, 'is_refundable' => false],
            ['name' => 'Boarding Fee', 'code' => 'BRD', 'is_mandatory' => false, 'is_refundable' => true, 'is_boarding' => true],
            ['name' => 'Exam Fee', 'code' => 'EXM', 'is_mandatory' => true, 'is_refundable' => false],
        ];

        foreach ($feeCategories as $cat) {
            FeeCategory::create($cat);
        }
    }
}
