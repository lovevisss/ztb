<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SchoolDepartmentSync
{
    public function __construct(private MiddataOrganizationFeed $source) {}

    /** @return array{departments_count:int, departments_created:int, departments_updated:int} */
    public function sync(?User $actor = null): array
    {
        $run = [
            'source' => 'middata_departments', 'actor_id' => $actor?->id,
            'complete_snapshot' => false, 'positions_count' => 0,
            'people_count' => 0, 'deactivated_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ];
        $failure = '读取学校部门失败，请检查中间库连接。';
        try {
            $departments = $this->source->readDepartments();
            $failure = '保存部门失败，已回滚本次变更，请检查应用日志。';

            return DB::transaction(function () use ($departments, $run) {
                $existing = DB::table('departments')->whereNotNull('external_code')
                    ->lockForUpdate()->pluck('name', 'external_code');
                $created = $updated = 0;
                foreach ($departments as ['code' => $code, 'name' => $name]) {
                    if (! $existing->has($code)) {
                        DB::table('departments')->insert([
                            'external_code' => $code, 'name' => $name,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $created++;
                    } elseif ($existing->get($code) !== $name) {
                        DB::table('departments')->where('external_code', $code)
                            ->update(['name' => $name, 'updated_at' => now()]);
                        $updated++;
                    }
                }
                $counts = [
                    'departments_count' => count($departments),
                    'departments_created' => $created, 'departments_updated' => $updated,
                ];
                DB::table('organization_sync_runs')->insert($run + $counts + ['status' => 'success']);

                return $counts;
            }, 3);
        } catch (Throwable $e) {
            if ($e instanceof ValidationException) {
                $failure = $e->getMessage();
            } else {
                report($e);
            }
            DB::table('organization_sync_runs')->insert($run + [
                'status' => 'failed', 'error' => $failure,
                'departments_count' => 0, 'departments_created' => 0, 'departments_updated' => 0,
            ]);
            throw ValidationException::withMessages(['departments' => $failure]);
        }
    }
}
