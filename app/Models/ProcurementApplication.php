<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcurementApplication extends Model
{
    protected $fillable = [
        'tender_requirements',
        'applicant_id', 'department_id', 'title', 'budget_cents', 'funding_source',
        'organization_form', 'purchase_method', 'reason', 'responsible_department',
        'is_fixed_asset', 'purchase_type', 'status', 'project_number', 'submitted_at',
        'classification_rule_id', 'classification_threshold_cents',
        'application_form', 'project_leader', 'procurement_requirements', 'purchase_list',
        'technical_parameters', 'service_requirements', 'acceptance_criteria', 'budget_basis_note',
        'approval_template_id', 'approval_attempt',
        'source_application_id',
        'executor_id',
        'category', 'contact_phone', 'is_special_purchase', 'is_non_expenditure',
        'has_usage_department', 'usage_department_id', 'special_purchase_reason', 'remarks',
        'responsible_department_id', 'reason_category', 'has_furniture', 'has_equipment_asset',
    ];

    protected function casts(): array
    {
        return ['tender_requirements' => 'array', 'is_fixed_asset' => 'boolean', 'is_special_purchase' => 'boolean', 'is_non_expenditure' => 'boolean', 'has_usage_department' => 'boolean', 'has_furniture' => 'boolean', 'has_equipment_asset' => 'boolean', 'submitted_at' => 'datetime'];
    }
}
