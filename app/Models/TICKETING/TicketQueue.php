<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketQueue extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_queue_mstr';

    protected $fillable = [
        'tktq_code',
        'tktq_name',
        'tktq_desc',
        'tktq_is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'tktq_is_active' => 'boolean',
    ];

    public function tickets()
    {
        return $this->hasMany(Ticket::class, 'tktq_id');
    }
}
