<?php

namespace Tests\Feature\ParentPortal;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\User;
use App\Support\FamilyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Children wrongly joined to another family before 23 December 2026, when a
 * shared emergency number alone made two families one (paxhitestbed round 4,
 * R6). The usual case sits under a first family that has its own phone.
 */
class FamilyCheckTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
    }

    private function family(array $attributes): Guardian
    {
        return Guardian::create(['branch_id' => $this->branch->id] + $attributes);
    }

    private function child(Guardian $g, string $first, string $last, string $joined = '2026-10-01'): Student
    {
        static $n = 0;
        $n++;
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.$n, 'first_name' => $first, 'last_name' => $last,
            'date_of_birth' => '2020-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
        $g->students()->attach($student->id, ['relationship' => 'Parent', 'is_primary' => true, 'can_access_portal' => true]);
        DB::table('guardian_student')->where('student_id', $student->id)->update(['created_at' => $joined.' 09:00:00']);
        Student::whereKey($student->id)->update(['guardian_id' => $g->id]);

        return $student->fresh();
    }

    /** The usual case: a father with his own phone, and a child of another surname joined through the pastor's number. */
    public function test_a_family_with_its_own_phone_is_listed_with_different_surnames_first(): void
    {
        $tabi = $this->family(['father_name' => 'Tabi John', 'father_phone' => '677111222', 'emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '699123456']);
        $this->child($tabi, 'Ade', 'Tabi');
        $this->child($tabi, 'Bih', 'Ngwa', '2026-11-02');
        $siblings = $this->family(['mother_name' => 'Mami Fon', 'mother_phone' => '677333444', 'emergency_contact_name' => 'Mami Fon', 'emergency_contact_phone' => '677333444']);
        $this->child($siblings, 'Cho', 'Fon');
        $this->child($siblings, 'Dan', 'Fon');
        $this->family(['father_name' => 'Ngwa Paul', 'father_phone' => '677555666', 'emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '+237 699 123 456']);

        $families = FamilyCheck::families();
        $this->assertSame([$tabi->id, $siblings->id], $families->map(fn ($f) => $f['guardian']->id)->all(), 'every 2+ family, different surnames first');
        $first = $families->first();
        $this->assertTrue($first['mixed_surnames']);
        $this->assertTrue($first['children'][1]['odd_surname'], 'Bih Ngwa is the odd one out');
        $this->assertTrue($first['children'][1]['old_rule']);
        $this->assertStringContainsString('also on 1 other family record', implode(' ', $first['reasons']));
        $this->assertStringContainsString('before 23 December 2026', implode(' ', $first['reasons']));

        $html = $this->get(route('admin.parent-portal.duplicates'))->assertOk()->getContent();
        $this->assertStringContainsString('data-family-check', $html);
        $this->assertStringContainsString('Bih Ngwa', $html);
        $this->assertStringContainsString('Cho Fon', $html, 'a family with its own phone is listed too');
        $this->assertLessThan(strpos($html, 'Cho Fon'), strpos($html, 'Bih Ngwa'));
        $this->assertStringContainsString('Take Bih Ngwa out of the family of Tabi John?', html_entity_decode($html, ENT_QUOTES), 'the confirm names child and family');
        // Nothing is deleted, so the confirm must not say Delete: no DELETE method on the family check (round 4 review, 6a).
        $check = substr($html, strpos($html, 'data-family-check'));
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $check);
        $this->assertStringContainsString(route('admin.parent-portal.students.not-this-family', [$tabi, $first['children'][1]['student']]), $check);
        // Only classes the built stylesheet has (6b).
        $this->assertStringNotContainsString('bg-amber-50/60', $html);
    }

    /** Opening the list changes nothing. */
    public function test_the_list_changes_nothing(): void
    {
        $g = $this->family(['emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '699123456']);
        $this->child($g, 'Ade', 'Tabi');
        $this->child($g, 'Bih', 'Ngwa');
        $before = DB::table('guardian_student')->orderBy('id')->get()->toJson();

        $this->get(route('admin.parent-portal.duplicates'))->assertOk()->assertSee('only the emergency contact can have joined');
        $this->assertSame($before, DB::table('guardian_student')->orderBy('id')->get()->toJson());
        $this->assertSame(1, Guardian::count());
    }

    /** "Not this family" on a child linked to nobody else gives them a record of their own; the family keeps the rest. */
    public function test_not_this_family_gives_a_sole_child_a_record_of_their_own(): void
    {
        $tabi = $this->family(['father_name' => 'Tabi John', 'father_phone' => '677111222', 'emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '699123456']);
        $ade = $this->child($tabi, 'Ade', 'Tabi');
        $bih = $this->child($tabi, 'Bih', 'Ngwa');

        $this->post(route('admin.parent-portal.students.not-this-family', [$tabi, $bih]), ['own_record' => '1'])
            ->assertRedirect(route('admin.students.edit', $bih).'#parents');

        $bih->refresh();
        $this->assertNotSame($tabi->id, $bih->guardian_id);
        $own = Guardian::findOrFail($bih->guardian_id);
        $this->assertNull($own->father_phone, 'the other family\'s phone is not copied');
        $this->assertSame('Pastor Ndi', $own->emergency_contact_name);
        $this->assertSame([$ade->id], $tabi->students()->pluck('students.id')->all());
        $this->assertSame('677111222', $tabi->fresh()->father_phone, 'the family record is untouched');
        $this->assertTrue(AuditLog::where('action', 'family_separated')->where('model_id', $bih->id)->exists());
    }

    /** Without the deliberate answer, a sole child is still never left without an adult. */
    public function test_a_sole_child_is_not_detached_without_the_answer(): void
    {
        $g = $this->family(['father_phone' => '677111222', 'emergency_contact_name' => 'X', 'emergency_contact_phone' => '699123456']);
        $this->child($g, 'Ade', 'Tabi');
        $bih = $this->child($g, 'Bih', 'Ngwa');

        $this->post(route('admin.parent-portal.students.not-this-family', [$g, $bih]))->assertSessionHas('error');
        $this->assertSame($g->id, $bih->fresh()->guardian_id);
        $this->assertSame(1, Guardian::count());
    }

    /** The pupil edit page says the parent details are the family's, shared by the other children. */
    public function test_editing_a_child_warns_the_parent_details_are_shared(): void
    {
        $g = $this->family(['father_name' => 'Tabi John', 'father_phone' => '677111222', 'emergency_contact_name' => 'X', 'emergency_contact_phone' => '699123456']);
        $ade = $this->child($g, 'Ade', 'Tabi');
        $this->child($g, 'Bih', 'Ngwa');

        $this->get(route('admin.students.edit', $ade))->assertOk()
            ->assertSee('data-shared-family', false)->assertSee('Bih Ngwa');
    }
}
