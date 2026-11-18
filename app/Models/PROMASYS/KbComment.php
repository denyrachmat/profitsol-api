<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbComment extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_comment_det';

    protected $fillable = [
        'kbc_id',
        'kbp_id',
        'kbc_comment_author',
        'kbc_comment_body',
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
