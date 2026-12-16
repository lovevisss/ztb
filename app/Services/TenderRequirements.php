<?php

namespace App\Services;

use App\Models\ProcurementApplication;

final class TenderRequirements
{
    public const LABELS = [
        'technical' => '技术要求',
        'payment' => '采购资金的支付方式、时间、条件',
        'warranty' => '质保期',
        'service_standard' => '服务标准',
        'response' => '服务效率',
        'delivery' => '交付时间和地点',
        'acceptance' => '验收标准',
        'other' => '其他技术服务要求',
    ];

    public static function applies(?string $category): bool
    {
        return in_array($category, ['货物类', '服务类'], true);
    }

    public static function rules(): array
    {
        return [
            'tender_requirements' => ['nullable', 'array:'.implode(',', array_keys(self::LABELS))],
            'tender_requirements.*' => ['nullable', 'string'],
        ];
    }

    public static function errors(?string $category, ?array $values): array
    {
        $errors = [];
        if (self::applies($category)) {
            foreach (self::LABELS as $key => $label) {
                if (! preg_match('/\S/u', $values[$key] ?? '')) {
                    $errors["tender_requirements.$key"] = "请填写{$label}。";
                }
            }
        }

        return $errors;
    }

    public static function rows(ProcurementApplication $application): array
    {
        if ($application->application_form !== 'central_tender' || ! self::applies($application->category)) {
            return [];
        }
        $values = $application->tender_requirements;
        $rows = [];
        foreach (self::LABELS as $key => $label) {
            if (filled($values[$key] ?? null)) {
                $rows[] = [$label, $values[$key]];
            }
        }

        return $rows;
    }
}
