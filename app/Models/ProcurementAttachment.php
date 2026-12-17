<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProcurementAttachment extends Model
{
    public const DOCUMENT_RULES = ['file', 'mimes:pdf,doc,docx,xls,xlsx,png,jpg,jpeg', 'max:20480'];

    public static function forDisplay(int $applicationId): Collection
    {
        return DB::table('procurement_attachments as files')
            ->join('users', 'users.id', '=', 'files.uploaded_by')
            ->where('files.application_id', $applicationId)->orderBy('files.id')
            ->get(['files.id', 'files.kind', 'files.original_name', 'files.size', 'files.mime_type',
                'files.created_at', 'users.name as uploader_name']);
    }

    public static function requireMeetingNotice(ProcurementApplication $application, int $totalCents): void
    {
        if ($application->application_form !== 'central_tender' || $totalCents <= 50_000_000) {
            return;
        }

        $available = self::query()->where('application_id', $application->id)
            ->where('uploaded_by', $application->applicant_id)->where('kind', 'meeting_notice')
            ->get()->contains(fn ($file) => Storage::disk($file->disk)->exists($file->path));
        if (! $available) {
            throw ValidationException::withMessages([
                'meeting_notice' => '项目预算超过 50 万元，请在「附件 → 党政联席会抄告单」处上传并保存文件。',
            ]);
        }
    }

    protected $fillable = [
        'application_id', 'uploaded_by', 'kind', 'original_name', 'disk', 'path', 'mime_type', 'size',
    ];

    /** @return BelongsTo<ProcurementApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(ProcurementApplication::class);
    }
}
