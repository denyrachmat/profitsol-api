<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketMessage extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_message_det';

    protected $fillable = [
        'tktt_id',
        'tktm_author',
        'tktm_author_type',
        'tktm_visibility',
        'tktm_channel',
        'tktm_body',
        'tktm_external_message_id',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class, 'tktt_id');
    }
}
