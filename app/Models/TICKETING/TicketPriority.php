<?php

namespace App\Models\TICKETING;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketPriority extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'tkt_priority_mstr';

    protected $fillable = [
        'tktp_code',
        'tktp_name',
        'tktp_order',
        'tktp_is_active',
        'tktp_is_default',
        'tktp_response_hours',
        'tktp_resolution_hours',
        'tktp_color',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'tktp_order' => 'integer',
        'tktp_is_active' => 'boolean',
        'tktp_is_default' => 'boolean',
        'tktp_response_hours' => 'integer',
        'tktp_resolution_hours' => 'integer',
    ];
}
