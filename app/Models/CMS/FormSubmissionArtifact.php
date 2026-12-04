<?php

namespace App\Models\CMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormSubmissionArtifact extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    protected $connection = 'sqlsrv_cms';
    protected $table = 'cms_form_submission_artifacts';

    protected $fillable = [
        'submission_id',
        'action_key',
        'format',
        'status',
        'file_name',
        'file_path',
        'item_count',
        'error',
    ];

    protected $casts = [
        'submission_id' => 'integer',
        'item_count' => 'integer',
    ];

    public function submission()
    {
        return $this->belongsTo(FormSubmission::class, 'submission_id', 'id');
    }
}
