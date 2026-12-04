<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ticket extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_ticket_mstr';

    protected $fillable = [
        'tenant_id',
        'tktt_number',
        'tktq_id',
        'tktt_requester_type',
        'tktt_requester',
        'tktt_requester_email',
        'tktt_assignee',
        'tktt_status',
        'tktt_priority',
        'tktt_category',
        'tktt_subject',
        'tktt_description',
        'tktt_channel',
        'tktt_first_response_due_at',
        'tktt_resolution_due_at',
        'tktt_first_response_at',
        'tktt_resolved_at',
        'tktt_closed_at',
        'tktt_reopened_count',
        'tktt_version',
        'tktt_due_source',
        'tktt_approval_amsm_id',
        'tktt_approval_token',
        'tktt_approval_status',
        'tktt_source',
        'tktt_source_ref',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'tktt_first_response_due_at' => 'datetime',
        'tktt_resolution_due_at' => 'datetime',
        'tktt_first_response_at' => 'datetime',
        'tktt_resolved_at' => 'datetime',
        'tktt_closed_at' => 'datetime',
        'tktt_reopened_count' => 'integer',
        'tktt_version' => 'integer',
        'tktt_approval_amsm_id' => 'integer',
    ];

    public function queue()
    {
        return $this->belongsTo(TicketQueue::class, 'tktq_id');
    }

    public function category()
    {
        return $this->belongsTo(TicketCategory::class, 'tktt_category', 'tktc_code');
    }

    public function messages()
    {
        return $this->hasMany(TicketMessage::class, 'tktt_id')->orderBy('created_at')->orderBy('id');
    }

    public function cardLink()
    {
        return $this->hasOne(TicketCardLink::class, 'tktt_id');
    }

    public function events()
    {
        return $this->hasMany(TicketEvent::class, 'tktt_id')->orderBy('created_at')->orderBy('id');
    }
}
