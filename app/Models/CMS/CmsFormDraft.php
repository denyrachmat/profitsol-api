<?php

namespace App\Models\CMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CmsFormDraft extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_cms';
    protected $table = 'cms_form_drafts';

    protected $fillable = [
        'cfm_id',
        'p_u_username',
        'cfd_answers',
        'cfd_source_form_id',
        'cfd_source_batch_id',
        'cfd_status',
        'cfd_submission_key',
        'cfd_cfaud_batch',
        'cfd_reject_reason',
    ];

    protected $casts = [
        'cfm_id' => 'integer',
        'cfd_answers' => 'array',
        'cfd_source_form_id' => 'integer',
        'cfd_source_batch_id' => 'integer',
        'cfd_cfaud_batch' => 'integer',
    ];
}
