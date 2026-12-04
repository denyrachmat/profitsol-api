<?php

namespace App\Models\CMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormSubmission extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    protected $connection = 'sqlsrv_cms';
    protected $table = 'cms_form_submissions';

    protected $fillable = [
        'submission_key',
        'submission_identity_key',
        'cfm_id',
        'cfaud_batch',
        'username',
        'user_id',
        'status',
        'submit_mode',
        'total_items',
        'completed_items',
        'failed_items',
        'started_at',
        'completed_at',
        'last_error',
    ];

    protected $casts = [
        'cfm_id' => 'integer',
        'cfaud_batch' => 'integer',
        'total_items' => 'integer',
        'completed_items' => 'integer',
        'failed_items' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(FormSubmissionItem::class, 'submission_id', 'id');
    }
}
