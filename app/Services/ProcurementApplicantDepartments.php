<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProcurementApplicantDepartments
{
    public function options(User $user): Collection
    {
        return DB::table('departments')
            ->where(function ($query) use ($user) {
                $query->where('id', $user->department_id);
                if ($user->is_active) {
                    $query->orWhere(fn ($delegated) => $delegated
                        ->where('is_active', true)
                        ->whereIn('id', DB::table('procurement_department_delegates')
                            ->where('user_id', $user->id)->select('department_id')));
                }
            })
            ->orderBy('name')->get(['id', 'name']);
    }

    public function resolve(Request $request): int
    {
        $data = $request->validate(['applicant_department_id' => ['sometimes', 'required', 'integer']]);
        $id = $data['applicant_department_id'] ?? $request->user()->department_id;
        abort_if($id === null, 422, '当前用户尚未关联部门');
        if (! $this->options($request->user())->contains(fn ($department) => (int) $department->id === (int) $id)) {
            throw ValidationException::withMessages(['applicant_department_id' => '请选择有权经办的申请单位。']);
        }

        return (int) $id;
    }
}
