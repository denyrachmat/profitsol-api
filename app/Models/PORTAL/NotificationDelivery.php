<?php

namespace App\Models\PORTAL;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class NotificationDelivery extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'notification_deliveries';

    protected $fillable = [
        'idempotency_key',
        'recipient',
        'channel',
        'status',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    /**
     * Atomically claim a delivery slot.
     *
     * Returns true when this caller is the first to claim the key (and should
     * send), false when the key already exists (already sent / being sent).
     * The unique index on idempotency_key is what makes this race-free.
     */
    public static function claim(string $key, string $recipient, string $channel): bool
    {
        try {
            DB::connection('sqlsrv')->table('notification_deliveries')->insert([
                'idempotency_key' => $key,
                'recipient' => $recipient,
                'channel' => $channel,
                'status' => 'claimed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? null;
            $driverCode = (int) ($e->errorInfo[1] ?? 0);

            // SQL Server: 2627 = unique constraint violation, 2601 = duplicate key.
            if ($sqlState === '23000' || in_array($driverCode, [2601, 2627], true)) {
                return false;
            }

            throw $e;
        }
    }

    public static function markSent(string $key): void
    {
        DB::connection('sqlsrv')->table('notification_deliveries')
            ->where('idempotency_key', $key)
            ->update([
                'status' => 'sent',
                'sent_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
