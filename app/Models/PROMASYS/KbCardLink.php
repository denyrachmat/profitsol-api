<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbCardLink extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_card_link_det';

    protected $fillable = [
        'kbc_id',
        'kbp_id',
        'kbc_link_module',
        'kbc_link_ref_type',
        'kbc_link_ref_id',
        'kbc_link_ref_url',
        'kbc_link_meta',
        'created_by',
    ];

    protected $casts = [
        'kbc_link_meta' => 'array',
    ];

    public function card()
    {
        return $this->belongsTo(KbCard::class, 'kbc_id');
    }

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }
}
