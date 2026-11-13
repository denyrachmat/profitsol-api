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
        'event_base',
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
    public static function claim(string $key, string $recipient, string $channel, string $eventBase = ''): bool
    {
        try {
            DB::connection('sqlsrv')->table('notification_deliveries')->insert([
                'idempotency_key' => $key,
                'event_base' => $eventBase !== '' ? $eventBase : null,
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
                // A previous attempt may have failed before delivery. Let this
                // attempt take it over so retries can resend. "sent" rows and
                // recent "claimed" rows (an attempt still in flight) are left
                // alone, while stale claims (crashed worker) can be reclaimed.
                $taken = DB::connection('sqlsrv')->table('notification_deliveries')
                    ->where('idempotency_key', $key)
                    ->where(function ($query) {
                        $query->where('status', 'failed')
                            ->orWhere(function ($query) {
                                $query->where('status', 'claimed')
                                    ->where('updated_at', '<', now()->subMinutes(15));
                            });
                    })
                    ->update([
                        'status' => 'claimed',
                        'updated_at' => now(),
                    ]);

                return $taken > 0;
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

    public static function forget(string $key): void
    {
        DB::connection('sqlsrv')->table('notification_deliveries')
            ->where('idempotency_key', $key)
            ->delete();
    }

    public static function markFailed(string $key): void
    {
        DB::connection('sqlsrv')->table('notification_deliveries')
            ->where('idempotency_key', $key)
            ->where('status', '!=', 'sent')
            ->update([
                'status' => 'failed',
                'updated_at' => now(),
            ]);
    }

    /**
     * Drop the claims that failed so a resubmit can retry them. Only rows in
     * the "failed" state are removed — "sent" rows (already delivered) and
     * "claimed" rows (an attempt currently in flight) are left alone, which is
     * what keeps a resubmit from sending anything twice.
     */
    public static function forgetUnsent(string $eventBase, string $recipient): int
    {
        $eventBase = trim($eventBase);
        if ($eventBase === '') {
            return 0;
        }

        return DB::connection('sqlsrv')->table('notification_deliveries')
            ->where('event_base', $eventBase)
            ->where('recipient', $recipient)
            ->where('status', 'failed')
            ->delete();
    }
}
