<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbStage extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_stage_mstr';

    protected $fillable = [
        'kbp_id',
        'kbs_code',
        'kbs_name',
        'kbs_color',
        'kbs_order',
        'kbs_type',
        'kbs_wip_limit',
        'kbs_is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'kbs_order' => 'integer',
        'kbs_wip_limit' => 'integer',
        'kbs_is_active' => 'boolean',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }

    public function cards()
    {
        return $this->hasMany(KbCard::class, 'kbs_id');
    }
}
