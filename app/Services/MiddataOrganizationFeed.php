<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MiddataOrganizationFeed
{
    /** @return list<array{code: string, name: string, parent_code: null, active: bool}> */
    public function readDepartments(): array
    {
        $departments = DB::connection('school_source')->table('t_cx_xyxx')->get(['dwbm', 'dwmc']);
        if ($departments->isEmpty()) {
            throw ValidationException::withMessages(['source' => '来源部门数据为空，已取消同步。']);
        }

        $departmentCodes = [];
        $departmentFeed = [];
        foreach ($departments as $department) {
            $code = trim((string) $department->dwbm);
            $name = trim((string) $department->dwmc);
            if ($code === '' || $name === '' || mb_strlen($code) > 255 || mb_strlen($name) > 255 || isset($departmentCodes[$code])) {
                throw ValidationException::withMessages(['source' => '来源院系编码或名称无效，或编码重复。']);
            }
            $departmentCodes[$code] = true;
            $departmentFeed[] = ['code' => $code, 'name' => $name, 'parent_code' => null, 'active' => true];
        }

        return $departmentFeed;
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $departmentFeed = $this->readDepartments();
        $people = DB::connection('school_source')->table('t_cx_zzqxryxx')->whereIn('rylx', ['1', '2'])
            ->get(['xgh', 'xm', 'rylx', 'dwbm', 'dzyx', 'yddh']);
        if ($people->isEmpty()) {
            throw ValidationException::withMessages(['source' => '来源人员数据为空，已取消同步。']);
        }
        $departmentCodes = array_fill_keys(array_column($departmentFeed, 'code'), true);
        if (! isset($departmentCodes['900'])) {
            $departmentCodes['900'] = true;
            $departmentFeed[] = ['code' => '900', 'name' => '未分配院系', 'parent_code' => null, 'active' => true];
        }

        $emailCounts = [];
        foreach ($people as $person) {
            $email = strtolower(trim((string) $person->dzyx));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emailCounts[$email] = ($emailCounts[$email] ?? 0) + 1;
            }
        }

        $accounts = [];
        $personFeed = [];
        foreach ($people as $person) {
            $account = trim((string) $person->xgh);
            $name = trim((string) $person->xm);
            $departmentCode = trim((string) $person->dwbm);
            if ($account === '' || $name === '' || isset($accounts[$account]) || ! isset($departmentCodes[$departmentCode])) {
                throw ValidationException::withMessages(['source' => '来源人员账号、姓名或院系关联无效，或账号重复。']);
            }
            $accounts[$account] = true;
            $email = strtolower(trim((string) $person->dzyx));
            $personFeed[] = [
                'account' => $account,
                'name' => $name,
                'mobile_phone' => trim((string) $person->yddh) ?: null,
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) && $emailCounts[$email] === 1
                    ? $email : hash('sha256', $account).'@school.invalid',
                'department_code' => $departmentCode,
                'position_code' => 'PERSON_TYPE_'.$person->rylx,
                'active' => true,
            ];
        }

        return [
            'complete_snapshot' => true,
            'departments' => $departmentFeed,
            'positions' => [
                ['code' => 'PERSON_TYPE_1', 'name' => '教职工'],
                ['code' => 'PERSON_TYPE_2', 'name' => '非编教职工'],
            ],
            'people' => $personFeed,
        ];
    }
}
