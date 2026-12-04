<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketEvent extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_event_hist';

    protected $fillable = [
        'tktt_id',
        'tkte_actor',
        'tkte_action',
        'tkte_before',
        'tkte_after',
        'tkte_meta',
    ];

    protected $casts = [
        'tkte_before' => 'array',
        'tkte_after' => 'array',
        'tkte_meta' => 'array',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class, 'tktt_id');
    }
}
