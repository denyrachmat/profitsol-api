<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KbMember extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_member_map';

    protected $fillable = [
        'kbp_id',
        'kbm_username',
        'kbm_role',
        'created_by',
        'updated_by',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }
}
