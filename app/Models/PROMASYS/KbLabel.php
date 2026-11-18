<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbLabel extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_label_mstr';

    protected $fillable = [
        'kbp_id',
        'kbl_name',
        'kbl_color',
        'created_by',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }

    public function cards()
    {
        return $this->belongsToMany(KbCard::class, 'kb_card_label_map', 'kbl_id', 'kbc_id')
            ->withTimestamps();
    }
}
