<?php

namespace App\Models\PORTAL;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PortalPageVisit extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv';
    protected $table = 'portal_page_visit_mstr';
    protected $fillable = [
        'cfmt_id',
        'ppv_slug',
        'ppv_title',
        'ppv_username',
        'ppv_source',
        'ppv_ip',
        'ppv_user_agent',
        'ppv_referer',
        'ppv_visited_at',
    ];

    protected $casts = [
        'ppv_visited_at' => 'datetime',
        'cfmt_id' => 'integer',
    ];
}
