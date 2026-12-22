<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BudgetIndicators
{
    public static function summary(): array
    {
        $school = DB::table('budget_indicators')->where('source', 'school_source');
        $counts = (clone $school)->selectRaw("COUNT(*) as total, COUNT(CASE WHEN status = '1' THEN 1 END) as active, MAX(updated_at) as latest")->first();
        $unresolved = 0;
        $school->select('id', 'charge_sno')->chunkById(1000, function (Collection $rows) use (&$unresolved) {
            $unresolved += BudgetDirectors::resolve($rows)->reject->resolved()->count();
        });

        return [
            'total' => (int) $counts->total,
            'active' => (int) $counts->active,
            'inactive' => $counts->total - $counts->active,
            'lastSyncedAt' => $counts->latest,
            'unresolved' => $unresolved,
        ];
    }

    // Compare the fields saved on an application, including account-only changes.
    public static function version(object $row): string
    {
        return hash_hmac('sha256', json_encode([
            $row->code, $row->name, $row->director, $row->charge_sno,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function forDisplay(object $row): object
    {
        $row->version = self::version($row);
        unset($row->charge_sno);

        return $row;
    }

    public static function selected(array $ids): Collection
    {
        return DB::table('budget_indicators')->where('source', 'school_source')->whereIn('id', $ids)
            ->get(['id', 'code', 'name', 'director', 'charge_sno', 'status'])
            ->map(self::forDisplay(...));
    }
}
