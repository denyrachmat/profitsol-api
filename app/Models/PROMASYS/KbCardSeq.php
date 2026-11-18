<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KbCardSeq extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_card_seq';
    protected $primaryKey = 'kbp_id';
    public $incrementing = false;
    protected $keyType = 'int';

    protected $fillable = [
        'kbp_id',
        'kbsq_last',
    ];

    protected $casts = [
        'kbsq_last' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }
}
