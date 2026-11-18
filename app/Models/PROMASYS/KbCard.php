<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbCard extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_card_mstr';

    protected $fillable = [
        'kbp_id',
        'kbs_id',
        'kbspr_id',
        'kbc_parent_id',
        'kbc_code',
        'kbc_title',
        'kbc_desc',
        'kbc_type',
        'kbc_priority',
        'kbc_assignee',
        'kbc_reporter',
        'kbc_start_date',
        'kbc_due_date',
        'kbc_completed_at',
        'kbc_progress',
        'kbc_points',
        'kbc_rank',
        'kbc_status',
        'kbc_version',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'kbc_start_date' => 'datetime',
        'kbc_due_date' => 'datetime',
        'kbc_completed_at' => 'datetime',
        'kbc_progress' => 'integer',
        'kbc_points' => 'decimal:2',
        'kbc_version' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }

    public function stage()
    {
        return $this->belongsTo(KbStage::class, 'kbs_id');
    }

    public function sprint()
    {
        return $this->belongsTo(KbSprint::class, 'kbspr_id');
    }

    public function parent()
    {
        return $this->belongsTo(KbCard::class, 'kbc_parent_id');
    }

    public function children()
    {
        return $this->hasMany(KbCard::class, 'kbc_parent_id')->orderBy('id');
    }

    public function labels()
    {
        return $this->belongsToMany(KbLabel::class, 'kb_card_label_map', 'kbc_id', 'kbl_id')
            ->withTimestamps();
    }

    public function comments()
    {
        return $this->hasMany(KbComment::class, 'kbc_id');
    }

    public function activities()
    {
        return $this->hasMany(KbActivity::class, 'kbc_id');
    }

    public function links()
    {
        return $this->hasMany(KbCardLink::class, 'kbc_id');
    }
}
