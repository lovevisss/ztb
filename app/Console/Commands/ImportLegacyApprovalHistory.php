<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportLegacyApprovalHistory extends Command
{
    protected $signature = 'legacy:import-approvals {--source-id= : Import one procurement application by its legacy ID} {--dry-run : Count matches without writing}';

    protected $description = 'Import legacy procurement approval decisions from lcgl_lzlsb';

    public function handle(): int
    {
        $sourceId = $this->option('source-id');
        $query = DB::connection('legacy_purchase')->table('lcgl_lzlsb')
            ->whereNotNull('sjbdid')->whereNotNull('clsj')
            ->when($sourceId, fn ($query) => $query->where('sjbdid', $sourceId))
            ->orderBy('id');
        $parents = DB::table('legacy_procurement_records')->where('source_table', 'zcy_cgsq')
            ->get(['source_id', 'number', 'creator_account', 'user_id', 'department_id'])
            ->keyBy('source_id');
        $matched = 0;
        $unmatched = 0;
        $written = 0;

        foreach ($query->cursor() as $row) {
            $parent = $parents->get($row->sjbdid);
            if ($parent === null) {
                $unmatched++;

                continue;
            }
            $matched++;
            if ($this->option('dry-run')) {
                continue;
            }

            DB::table('legacy_procurement_records')->upsert(
                [[
                    'source_table' => 'lcgl_lzlsb', 'source_id' => $row->id,
                    'application_source_id' => $parent->source_id,
                    'user_id' => $parent->user_id,
                    'department_id' => $parent->department_id,
                    'creator_account' => $parent->creator_account,
                    'number' => $parent->number,
                    'title' => $row->jdmc,
                    'status' => $row->czlx,
                    'occurred_at' => $row->clsj,
                    'details' => json_encode([
                        'lcid' => $row->lcid, 'lcslid' => $row->lcslid, 'jdid' => $row->jdid,
                        'jdmc' => $row->jdmc, 'clr' => $row->clr, 'clryhm' => $row->clryhm,
                        'czlx' => $row->czlx, 'shyj' => $row->shyj, 'scsj' => $row->scsj,
                        'clsj' => $row->clsj, 'sxh' => $row->sxh,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]],
                ['source_table', 'source_id'],
                ['application_source_id', 'user_id', 'department_id', 'creator_account', 'number',
                    'title', 'status', 'occurred_at', 'details', 'updated_at'],
            );
            $written++;
        }

        $this->info("匹配审批记录：{$matched}；未匹配申请：{$unmatched}；".($this->option('dry-run') ? '预览完成' : "已同步：{$written}"));

        return self::SUCCESS;
    }
}
