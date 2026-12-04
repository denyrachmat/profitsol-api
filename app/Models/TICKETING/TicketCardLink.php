<?php

namespace App\Models\TICKETING;

use App\Models\PROMASYS\KbCard;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketCardLink extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_card_link';

    protected $fillable = [
        'tktt_id',
        'kbc_id',
        'kbp_id',
        'tktcl_link_type',
        'created_by',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class, 'tktt_id');
    }

    public function card()
    {
        return $this->belongsTo(KbCard::class, 'kbc_id');
    }
}
