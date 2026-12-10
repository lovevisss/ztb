<?php

namespace App\Services;

use App\Models\ProcurementApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProcurementArchiveMaterials
{
    public function missing(ProcurementApplication $application): array
    {
        $required = DB::table('procurement_archive_rules')->where('application_form', $application->application_form)
            ->where('required', true)->pluck('kind')->all();
        $present = DB::table('procurement_attachments')->where('application_id', $application->id)->get()
            ->filter(fn ($file) => Storage::disk($file->disk)->exists($file->path))->pluck('kind')->all();

        return array_values(array_diff($required, $present));
    }
}
