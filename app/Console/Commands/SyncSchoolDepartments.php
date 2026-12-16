<?php

namespace App\Console\Commands;

use App\Services\SchoolDepartmentSync;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class SyncSchoolDepartments extends Command
{
    protected $signature = 'school:sync-departments';

    protected $description = '从学校中间库同步部门编码和名称，保留现有人员及审批配置';

    public function handle(SchoolDepartmentSync $sync): int
    {
        try {
            $result = $sync->sync();
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info("读取 {$result['departments_count']} 个部门，新增 {$result['departments_created']} 个，更新 {$result['departments_updated']} 个。");

        return self::SUCCESS;
    }
}
