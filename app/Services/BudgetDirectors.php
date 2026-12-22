<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class BudgetDirectors
{
    private function __construct(private array $accounts, public array $userIds) {}

    private static function split(?string $value): array
    {
        return preg_split('/\s*[,，]\s*/u', preg_replace('/^\s+|\s+$/u', '', (string) $value));
    }

    /** @return Collection<int, self> Matches are keyed like the input indicators or allocations. */
    public static function resolve(Collection $rows): Collection
    {
        $accounts = $rows->map(fn ($row) => self::split($row->charge_sno));
        $unique = array_unique(array_filter($accounts->flatten()->all(), 'strlen'));
        $users = [];
        foreach (array_chunk($unique, 900) as $batch) {
            $users += DB::table('users')->where('is_active', true)->whereIn('school_account', $batch)
                ->pluck('id', 'school_account')->all();
        }

        return $accounts->map(function (array $parts) use ($users) {
            // Keep the source positions so an empty or repeated account cannot shift later names.
            $ids = [];
            foreach (array_unique(array_filter($parts, 'strlen')) as $index => $account) {
                $ids[$index] = $users[$account] ?? null;
            }

            return new self($parts, $ids);
        });
    }

    public function resolved(): bool
    {
        return $this->userIds !== [] && ! in_array(null, $this->userIds, true);
    }

    public function forDisplay(?string $director): array
    {
        $names = self::split($director);
        $paired = count($names) === count($this->accounts);
        $people = [];
        foreach ($this->userIds as $index => $id) {
            $people[] = [
                'name' => $paired ? $names[$index] : null,
                'account' => $this->accounts[$index],
                'resolved' => $id !== null,
            ];
        }

        return $people;
    }
}
