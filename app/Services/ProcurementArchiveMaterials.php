<?php

namespace App\Services;

use App\Models\ProcurementApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProcurementArchiveMaterials
{
    public function missing(ProcurementApplication $application): array
    {
        return $this->inspect($application)['missingKinds'];
    }

    /** @return array{requiredKinds: list<string>, missingKinds: list<string>, attachmentIds: list<int>} */
    public function inspect(ProcurementApplication $application): array
    {
        $rules = DB::table('procurement_archive_rules')
            ->where('application_form', $application->application_form)
            ->where('required', true);

        if ($application->application_form === 'self_purchase'
            && $application->budget_cents !== null
            && $application->budget_cents < ProcurementThreshold::SMALL_SELF_CENTS) {
            $rules->whereNotIn('kind', ['contract', 'result_announcement', 'purchase_process']);
        }

        $requiredKinds = $rules->orderBy('id')->pluck('kind')->all();
        $available = DB::table('procurement_attachments')->where('application_id', $application->id)->get()
            ->filter(fn ($file) => Storage::disk($file->disk)->exists($file->path));

        return [
            'requiredKinds' => $requiredKinds,
            'missingKinds' => array_values(array_diff($requiredKinds, $available->pluck('kind')->all())),
            'attachmentIds' => $available->pluck('id')->all(),
        ];
    }
}
