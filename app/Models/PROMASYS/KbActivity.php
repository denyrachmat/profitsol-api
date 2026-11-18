<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KbActivity extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_activity_hist';

    protected $fillable = [
        'kbp_id',
        'kbc_id',
        'kba_actor_username',
        'kba_actor_type',
        'kba_action',
        'kba_field',
        'kba_before',
        'kba_after',
        'kba_meta',
        'kba_correlation_id',
    ];

    protected $casts = [
        'kba_before' => 'array',
        'kba_after' => 'array',
        'kba_meta' => 'array',
    ];

    public function project()
    {
        return $this->belongsTo(KbProject::class, 'kbp_id');
    }

    public function card()
    {
        return $this->belongsTo(KbCard::class, 'kbc_id');
    }
}
