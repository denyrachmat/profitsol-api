<?php

namespace App\Models\TICKETING;

use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketCategory extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_category_mstr';

    protected $fillable = [
        'tktc_code',
        'tktc_name',
        'tktc_desc',
        'tktc_is_active',
        'tktq_id',
        'tktc_default_assignee',
        'tktc_web_amsm_id',
        'tktc_phone_amsm_id',
        'tktc_kbp_id',
        'tktc_kbs_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'tktc_is_active' => 'boolean',
        'tktc_web_amsm_id' => 'integer',
        'tktc_phone_amsm_id' => 'integer',
    ];

    public function queue()
    {
        return $this->belongsTo(TicketQueue::class, 'tktq_id');
    }

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'tktc_kbp_id');
    }

    public function stage()
    {
        return $this->belongsTo(KbStage::class, 'tktc_kbs_id');
    }
}
