<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SyncBudgetIndicators extends Command
{
    public const BUSY = 2;

    protected $signature = 'procurement:sync-budgets';

    protected $description = 'Synchronize budget codes from the read-only school middata source';

    public function handle(): int
    {
        try {
            $result = Cache::lock('procurement:sync-budgets', 1800)->get(fn () => $this->synchronize());
            if ($result === false) {
                $this->warn('经费同步正在进行，请稍后查看。');

                return self::BUSY;
            }
            $this->info("同步完成，新增 {$result['created']} 条，更新 {$result['updated']} 条，停用 {$result['disabled']} 条。");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('经费同步失败，请检查学校数据源及应用日志。');

            return self::FAILURE;
        }
    }

    private function synchronize(): array
    {
        $rows = [];
        foreach (DB::connection('school_source')->table('t_ejxyybt_jfdmb')->orderBy('code')->cursor() as $row) {
            $code = trim((string) $row->code);
            if ($code === '') {
                continue;
            }
            $sourceId = 'school_source:'.$code;
            if (isset($rows[$sourceId])) {
                throw new RuntimeException("Duplicate budget code in school source: {$code}");
            }
            $name = trim((string) $row->name);
            $rows[$sourceId] = [
                'source_id' => $sourceId,
                'source' => 'school_source',
                'code' => $code,
                'name' => $name !== '' ? $name : '未命名经费项目',
                'director' => $this->nullableText($row->charge_name),
                'charge_sno' => $this->nullableText($row->charge_sno ?? null),
                'department_code' => $this->nullableText($row->departcode),
                'department_name' => $this->nullableText($row->departname),
                'status' => strtoupper(trim((string) $row->validity)) === 'Y' ? '1' : '0',
                'available_cents' => null,
            ];
        }
        if ($rows === []) {
            throw new RuntimeException('School budget source returned no usable codes');
        }

        return DB::transaction(function () use ($rows): array {
            $now = now();
            $previous = DB::table('budget_indicators')->where('source', 'school_source')
                ->select(array_keys(reset($rows)))->cursor();
            $created = count($rows);
            $updated = $disabled = 0;
            $missing = [];
            foreach ($previous as $old) {
                $row = $rows[$old->source_id] ?? null;
                if ($row === null) {
                    if ($old->status !== '0') {
                        $missing[] = $old->source_id;
                    }

                    continue;
                }
                $created--;
                if ($old->status === '1' && $row['status'] === '0') {
                    $disabled++;
                } elseif ((array) $old !== $row) {
                    $updated++;
                }
            }

            // Missing codes remain available for historical references.
            foreach (array_chunk($missing, 500) as $ids) {
                $disabled += DB::table('budget_indicators')->whereIn('source_id', $ids)
                    ->update(['status' => '0', 'updated_at' => $now]);
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                foreach ($chunk as $index => $row) {
                    $chunk[$index]['created_at'] = $now;
                    $chunk[$index]['updated_at'] = $now;
                }
                DB::table('budget_indicators')->upsert($chunk, ['source_id'], [
                    'source', 'code', 'name', 'director', 'charge_sno', 'department_code',
                    'department_name', 'status', 'available_cents', 'updated_at',
                ]);
            }

            return compact('created', 'updated', 'disabled');
        });
    }

    private function nullableText(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
