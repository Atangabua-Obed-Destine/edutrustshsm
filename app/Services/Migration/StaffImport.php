<?php

namespace App\Services\Migration;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\StaffBankAccount;
use App\Models\User;
use App\Support\NextNumber;
use App\Support\Passwords;
use App\Support\SchoolCsv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The staff list a school keeps, brought in at once: who they are, what they
 * do, how they are paid. Each gets a temporary password, shown once, to be
 * changed at the first sign-in, as on the staff form. Someone already here
 * (same staff number or e-mail, or the same name with the same phone or birth
 * date) is left as they are, so the file can be sent again.
 */
class StaffImport
{
    public const COLUMNS = [
        'staff_id', 'last_name*', 'first_name*', 'other_names', 'gender', 'date_of_birth', 'phone', 'email',
        'national_id', 'roles', 'post', 'department', 'contract_type', 'pay', 'basic_salary*', 'joining_date',
        'tin_no', 'bank_name', 'account_number', 'present_address',
    ];

    private const ALIASES = [
        'matricule' => 'staff_id', 'staff_no' => 'staff_id', 'surname' => 'last_name', 'nom' => 'last_name', 'prenom' => 'first_name', 'prénom' => 'first_name',
        'given_names' => 'first_name', 'sex' => 'gender', 'sexe' => 'gender', 'dob' => 'date_of_birth', 'telephone' => 'phone', 'téléphone' => 'phone',
        'role' => 'roles', 'designation' => 'post', 'poste' => 'post', 'salary' => 'basic_salary', 'salaire' => 'basic_salary', 'niu' => 'tin_no',
        'contract' => 'contract_type', 'salary_type' => 'pay', 'date_hired' => 'joining_date', 'hired_on' => 'joining_date', 'address' => 'present_address',
        'cni' => 'national_id', 'id_card' => 'national_id', 'bank' => 'bank_name', 'account' => 'account_number',
    ];

    public const ROLE_WORDS = [
        'teacher' => ['teacher', 'enseignant', 'tutor'], 'accountant' => ['accountant', 'bursar', 'comptable', 'econome', 'économe'],
        'receptionist' => ['receptionist', 'secretary', 'secrétaire', 'secretaire'], 'librarian' => ['librarian', 'bibliothécaire'],
        'staff' => ['staff', 'support', 'worker', 'personnel'],
    ];

    public function template(): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "sep=,\n");
        SchoolCsv::put($out, array_map(fn ($c) => rtrim($c, '*'), self::COLUMNS));
        SchoolCsv::put($out, ['', 'NJI', 'Paul', '', 'M', '12/03/1985', '677112233', '', '', 'teacher', 'Teacher', 'Sciences', 'Permanent', 'monthly', '150000', '01/09/2019', '', '', '', 'Kumba']);
        SchoolCsv::put($out, ['', 'EBOT', 'Grace', '', 'F', '', '699445566', '', '', 'teacher', 'Teacher', '', 'Part-time', 'hourly', '2500', '', '', '', '', '']);
        rewind($out);

        return stream_get_contents($out);
    }

    /** @return array{added: list<array{name: string, staff_id: string, login: string, password: string}>, skipped: list<string>, errors: list<string>} */
    public function import(string $path): array
    {
        $done = ['added' => [], 'skipped' => [], 'errors' => []];
        [$headers, $rows] = SchoolCsv::read($path, self::ALIASES);
        if ($missing = array_diff(['last_name', 'first_name', 'basic_salary'], $headers)) {
            $done['errors'][] = __('The file has no column for: :columns. Start from the template.', ['columns' => implode(', ', $missing)]);

            return $done;
        }

        $people = [];
        foreach ($rows as $line => $row) {
            $d = SchoolCsv::combine($headers, $row);
            if (implode('', $d) === '') {
                continue;
            }
            $get = fn ($k) => SchoolCsv::oneLine($d[$k] ?? '');
            $name = trim($get('last_name').' '.$get('first_name')) ?: '—';
            $problems = [];
            if ($get('last_name') === '' || $get('first_name') === '') {
                $problems[] = __('a first and a last name are needed');
            }
            $gender = match (mb_strtolower($get('gender'))) {
                'm', 'male', 'masculin', 'h', 'homme' => 'male', 'f', 'female', 'féminin', 'feminin', 'femme' => 'female', '' => null, default => false,
            };
            if ($gender === false) {
                $problems[] = __('sex ":value" should be M or F', ['value' => $get('gender')]);
            }
            $born = $get('date_of_birth') === '' ? null : SchoolCsv::date($get('date_of_birth'));
            if ($get('date_of_birth') !== '' && (! $born || $born->gt(today()->subYears(16)) || $born->lt(today()->subYears(90)))) {
                $problems[] = __('date of birth ":value" is not a believable date (use DD/MM/YYYY)', ['value' => $get('date_of_birth')]);
            }
            $hired = $get('joining_date') === '' ? null : SchoolCsv::date($get('joining_date'));
            if ($get('joining_date') !== '' && (! $hired || $hired->year < 1950 || $hired->gt(today()->addYear()))) {
                $problems[] = __('joining date ":value" is not a believable date (use DD/MM/YYYY)', ['value' => $get('joining_date')]);
            }
            if ($get('phone') !== '' && ! \App\Rules\PhoneNumber::check($get('phone'))) {
                $problems[] = __('phone ":value" is not a phone number: use 8 to 15 digits', ['value' => $get('phone')]);
            }
            if ($get('email') !== '' && ! filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $problems[] = __('e-mail ":value" is not an e-mail address', ['value' => $get('email')]);
            }
            $salary = SchoolCsv::amount($get('basic_salary'));
            if ($salary === null || $salary < 0) {
                $problems[] = __('salary ":value" is not an amount', ['value' => $get('basic_salary')]);
            }
            $hourly = in_array(mb_strtolower($get('pay')), ['hourly', 'per hour', 'horaire', 'vacataire', '2'], true);
            if ($get('pay') !== '' && ! $hourly && ! in_array(mb_strtolower($get('pay')), ['monthly', 'fixed', 'mensuel', 'fixe', '1'], true)) {
                $problems[] = __('pay ":value" should be monthly or hourly', ['value' => $get('pay')]);
            }
            $roles = [];
            foreach (preg_split('/[;,\/|]+/', mb_strtolower($get('roles'))) as $word) {
                if (($word = trim($word)) === '') {
                    continue;
                }
                $role = collect(self::ROLE_WORDS)->search(fn ($words) => in_array($word, $words, true));
                $role ? $roles[] = $role : $problems[] = __('role ":value" is not one of: teacher, accountant, receptionist, librarian, staff', ['value' => $word]);
            }
            if ($problems) {
                $done['errors'][] = __('Line :line (:name): :problems', ['line' => $line, 'name' => $name, 'problems' => implode('; ', $problems)]);

                continue;
            }
            $people[$line] = [
                'staff_id' => $get('staff_id') ?: null, 'first_name' => $get('first_name'), 'last_name' => $get('last_name'), 'other_names' => $get('other_names') ?: null,
                'gender' => $gender, 'date_of_birth' => $born?->toDateString(), 'phone' => $get('phone') ?: null, 'email' => $get('email') ?: null,
                'national_id' => $get('national_id') ?: null, 'contract_type' => $get('contract_type') ?: null, 'salary_type' => $hourly ? 2 : 1,
                'basic_salary' => $salary, 'joining_date' => $hired?->toDateString(), 'tin_no' => $get('tin_no') ?: null, 'present_address' => $get('present_address') ?: null,
                'roles' => $roles ?: ['teacher'], 'post' => $get('post'), 'department' => $get('department'), 'bank_name' => $get('bank_name'), 'account_number' => $get('account_number'),
            ];
        }
        if ($done['errors']) {
            return $done;
        }

        DB::transaction(function () use ($people, &$done) {
            foreach ($people as $line => $p) {
                if ($same = $this->alreadyHere($p)) {
                    $done['skipped'][] = __('Line :line (:name): already on file as :staff_id', ['line' => $line, 'name' => $p['last_name'].' '.$p['first_name'], 'staff_id' => $same->staff_id ?: $same->email]);

                    continue;
                }
                $password = Passwords::temporary();
                $user = new User(collect($p)->only(['first_name', 'last_name', 'other_names', 'gender', 'date_of_birth', 'phone', 'national_id', 'contract_type',
                    'salary_type', 'basic_salary', 'joining_date', 'tin_no', 'present_address'])->all() + [
                        'email' => $p['email'] ?: $this->login($p), 'role' => User::primaryRoleFor($p['roles']), 'is_active' => true,
                        'designation_id' => $p['post'] !== '' ? Designation::firstOrCreate(['title' => $p['post']], ['slug' => Str::slug($p['post']), 'status' => true])->id : null,
                        'department_id' => $p['department'] !== '' ? Department::firstOrCreate(['name' => $p['department']])->id : null,
                    ]);
                $user->staff_id = $p['staff_id'] ?: $this->nextStaffId();
                $user->password = Hash::make($password);
                $user->must_change_password = true;
                $user->save();
                $user->joinWorkingBranch();
                $user->giveRoles(Role::whereIn('name', $p['roles'])->pluck('id')->all());
                $user->forceFill(['role' => User::primaryRoleFor($user->roles()->pluck('name')->all())])->save();
                if ($p['bank_name'] !== '') {
                    StaffBankAccount::create(['user_id' => $user->id, 'bank_name' => $p['bank_name'], 'account_name' => $user->full_name, 'account_number' => $p['account_number'] ?: null, 'is_default' => true]);
                }
                $done['added'][] = ['name' => $user->full_name, 'staff_id' => $user->staff_id, 'login' => $user->email, 'password' => $password];
            }
        });
        \App\Models\AuditLog::log('staff_imported', null, null, null, ['added' => count($done['added']), 'skipped' => count($done['skipped'])]);

        return $done;
    }

    private function alreadyHere(array $p): ?User
    {
        if ($p['staff_id'] && ($u = User::where('staff_id', $p['staff_id'])->first())) {
            return $u;
        }
        if ($p['email'] && ($u = User::where('email', $p['email'])->first())) {
            return $u;
        }
        $digits = fn ($v) => substr(preg_replace('/\D+/', '', (string) $v), -9);

        return User::whereRaw('LOWER(first_name) = ?', [mb_strtolower($p['first_name'])])->whereRaw('LOWER(last_name) = ?', [mb_strtolower($p['last_name'])])->get()
            ->first(fn (User $u) => ($p['date_of_birth'] && $u->date_of_birth?->toDateString() === $p['date_of_birth']) || ($p['phone'] && $u->phone && $digits($u->phone) === $digits($p['phone'])));
    }

    /** No e-mail on the list: a sign-in name made from theirs, at the school. */
    private function login(array $p): string
    {
        $school = Str::slug(SchoolSetting::current()?->school_code ?: 'school');
        $base = Str::slug($p['first_name'].'.'.$p['last_name'], '.') ?: 'staff';
        $login = "$base@$school.staff";
        for ($n = 2; User::where('email', $login)->exists(); $n++) {
            $login = "$base$n@$school.staff";
        }

        return $login;
    }

    private function nextStaffId(): string
    {
        $prefix = SchoolSetting::current()?->school_code ?: 'STF';
        $next = NextNumber::take("staff:$prefix", fn () => NextNumber::highest(User::withoutGlobalScopes(), 'staff_id', $prefix));

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
