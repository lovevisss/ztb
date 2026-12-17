<?php

namespace App\Services;

use App\Models\ProcurementApplication;
use Illuminate\Support\Collection;

final class ApprovalExportDepartments
{
    public readonly string $demand;

    public readonly string $responsible;

    private readonly bool $separateUsage;

    private readonly bool $separateResponsible;

    public function __construct(
        ProcurementApplication $application,
        Collection $steps,
        ?string $applicantDepartment,
        ?string $usageName,
        ?string $responsibleName,
    ) {
        $central = ($application->application_form ?? $application->purchase_type) === 'central_tender';
        $applicantDepartment = $applicantDepartment ?: '未记录';
        if ($central) {
            $this->separateUsage = $application->usage_department_id !== null
                ? (int) $application->usage_department_id !== (int) $application->department_id
                : $application->has_usage_department || $steps->contains('role_code', 'usage_department_head');
            $this->separateResponsible = $this->separateUsage;
            $this->demand = $this->separateUsage ? ($usageName ?: '未记录') : $applicantDepartment.'（归口部门自用）';
            $this->responsible = $applicantDepartment;
        } else {
            $this->separateUsage = false;
            $this->separateResponsible = $application->responsible_department_id !== null
                ? (int) $application->responsible_department_id !== (int) $application->department_id
                : (filled($responsibleName) && $responsibleName !== $applicantDepartment) || $steps->contains('role_code', 'responsible_department');
            $this->demand = $applicantDepartment;
            $this->responsible = $this->separateResponsible ? ($responsibleName ?: '未记录') : $applicantDepartment;
        }
    }

    public function label(string $role): string
    {
        return match ($role) {
            'usage_department_head' => '需求部门负责人',
            'department_head' => $this->separateUsage ? '归口管理部门负责人' : '需求部门负责人',
            'responsible_department' => '归口管理部门负责人',
            default => ApprovalTimeline::label($role),
        };
    }

    public function rows(Collection $steps): Collection
    {
        $rows = $steps->values();
        if (! $this->separateResponsible) {
            // A department explicitly selected as its own user needs only one signature.
            $rows = $rows->reject(fn ($step) => ($step->status ?? null) === 'skipped'
                && in_array($step->role_code, ['department_head', 'responsible_department'], true)
                && in_array($step->source_role ?? null, ['usage_department_head', 'department_head'], true))->values();
        }

        $demand = $this->separateUsage || $rows->contains('role_code', 'usage_department_head')
            ? 'usage_department_head' : 'department_head';
        if (! $rows->contains('role_code', $demand)) {
            $rows->prepend((object) ['role_code' => $demand, 'status' => 'missing']);
        }
        $responsible = $this->separateUsage ? 'department_head' : 'responsible_department';
        if ($this->separateResponsible && ! $rows->contains('role_code', $responsible)) {
            $rows->splice(1, 0, [(object) ['role_code' => $responsible, 'status' => 'missing']]);
        }

        return $rows;
    }
}
