<?php

namespace App\Models\CMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormSubmissionItem extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_RETRYING = 'retrying';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    public const ITERATION_WHOLE = 'whole';
    public const ITERATION_EACH = 'each';

    protected $connection = 'sqlsrv_cms';
    protected $table = 'cms_form_submission_items';

    protected $fillable = [
        'submission_id',
        'action_key',
        'action_type',
        'source_field',
        'iteration_mode',
        'item_index',
        'item_count',
        'item_reference',
        'value_snapshot',
        'value_hash',
        'idempotency_key',
        'status',
        'attempts',
        'available_at',
        'locked_at',
        'locked_by',
        'dispatched_at',
        'started_at',
        'completed_at',
        'result',
        'last_error',
    ];

    protected $casts = [
        'submission_id' => 'integer',
        'item_index' => 'integer',
        'item_count' => 'integer',
        'attempts' => 'integer',
        'available_at' => 'datetime',
        'locked_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function submission()
    {
        return $this->belongsTo(FormSubmission::class, 'submission_id', 'id');
    }
}
