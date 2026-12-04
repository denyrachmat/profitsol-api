<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketAdmin extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_admin_map';

    protected $fillable = [
        'username',
        'created_by',
        'updated_by',
    ];
}
