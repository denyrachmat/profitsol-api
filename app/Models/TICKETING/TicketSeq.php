<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketSeq extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_ticket_seq';

    protected $fillable = [
        'tktseq_year',
        'tktseq_last',
    ];
}
