<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KbCardLabel extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_card_label_map';

    protected $fillable = [
        'kbc_id',
        'kbl_id',
        'created_by',
    ];

    public function card()
    {
        return $this->belongsTo(KbCard::class, 'kbc_id');
    }

    public function label()
    {
        return $this->belongsTo(KbLabel::class, 'kbl_id');
    }
}
