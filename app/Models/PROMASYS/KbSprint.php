<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbSprint extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_sprint_mstr';

    protected $fillable = [
        'kbp_id',
        'kbspr_name',
        'kbspr_goal',
        'kbspr_start_date',
        'kbspr_end_date',
        'kbspr_status',
        'kbspr_capacity',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'kbspr_start_date' => 'datetime',
        'kbspr_end_date' => 'datetime',
        'kbspr_capacity' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }

    public function cards()
    {
        return $this->hasMany(KbCard::class, 'kbspr_id');
    }
}
