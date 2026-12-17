<?php

namespace App\Models\PORTAL;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PortalRPAHist extends Model
{
    use HasFactory;

    public const FLAG_PENDING = 0;
    public const FLAG_RUNNING = 1;
    public const FLAG_SUCCESS = 2;
    public const FLAG_FAILED = 3;
    public const FLAG_CANCELLED = 4;

    protected $table = 'portal_rpa_hist';

    protected $fillable = [
        'prh_prmid',
        'prh_robotnm',
        'prh_command',
        'prh_flag',
        'prh_result',
        'prh_cfaud_id',
        'prh_cfaud_batch_id',
        'prh_attempts',
        'prh_started_at',
        'prh_finished_at',
        'prh_response',
        'prh_error',
        'prh_run_id',
    ];

    protected $casts = [
        'prh_flag' => 'integer',
        'prh_cfaud_id' => 'integer',
        'prh_cfaud_batch_id' => 'integer',
        'prh_attempts' => 'integer',
        'prh_started_at' => 'datetime',
        'prh_finished_at' => 'datetime',
    ];

    public function master()
    {
        return $this->belongsTo(PortalRPAMaster::class, 'prh_prmid', 'id');
    }

    public static function statusLabel(int $flag): string
    {
        return match ($flag) {
            self::FLAG_PENDING => 'pending',
            self::FLAG_RUNNING => 'running',
            self::FLAG_SUCCESS => 'success',
            self::FLAG_FAILED => 'failed',
            self::FLAG_CANCELLED => 'cancelled',
            default => 'unknown',
        };
    }
}
