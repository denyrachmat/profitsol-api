<?php

namespace App\Services\TICKETING;

use App\Models\AMS\ApprovalApiKey;
use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketCategory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TicketApprovalService
{
    public function start(Ticket $ticket, TicketCategory $category, string $channel): void
    {
        $workflowId = $channel === 'phone'
            ? $category->tktc_phone_amsm_id
            : $category->tktc_web_amsm_id;

        if ($workflowId === null) {
            return;
        }

        $url = (string) config('ticketing.ams.url');
        $callbackUrl = (string) config('ticketing.ams.callback_url');
        $apiKey = $this->resolveApiKey((int) $workflowId);
        $callbackKey = static::callbackKey();

        if ($url === '' || $apiKey === '' || $callbackUrl === '') {
            throw new RuntimeException(
                'Ticketing AMS approval is not configured for workflow ' . $workflowId
                . '. Generate an API key for this approval in the AMS module, or set TICKETING_AMS_API_KEY.'
            );
        }

        $response = Http::timeout(15)
            ->withHeaders([
                'X-Api-Key' => $apiKey,
                'Accept' => 'application/json',
            ])
            ->post($url, [
                'amsm_id' => (int) $workflowId,
                'username' => $ticket->tktt_requester,
                'data' => [
                    'ticket_id' => (int) $ticket->id,
                    'ticket_number' => $ticket->tktt_number,
                    'subject' => $ticket->tktt_subject,
                    'description' => $ticket->tktt_description,
                    'category' => $ticket->tktt_category,
                    'priority' => $ticket->tktt_priority,
                    'channel' => $ticket->tktt_channel,
                ],
                'remarks' => 'Ticket ' . $ticket->tktt_number,
                'source' => 'ticketing',
                'source_ref' => ['ticket_id' => (int) $ticket->id],
                'onDone' => [
                    'url' => $callbackUrl,
                    'methods' => 'POST',
                    'headers' => [
                        'X-Ticketing-Key' => $callbackKey,
                    ],
                    'params' => [
                        'ticket_id' => (int) $ticket->id,
                    ],
                ],
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('AMS approval request failed with HTTP ' . $response->status());
        }

        $payload = $response->json();

        if (($payload['status'] ?? false) !== true) {
            throw new RuntimeException('AMS approval request was rejected.');
        }

        $token = trim((string) ($payload['data']['amstd_token'] ?? ''));

        if ($token !== '') {
            $ticket->update(['tktt_approval_token' => $token]);
        }
    }

    /**
     * Resolve the API key for a workflow. Prefer TICKETING_AMS_API_KEY when set;
     * otherwise use the newest active key generated for that approval in AMS.
     */
    protected function resolveApiKey(int $workflowId): string
    {
        $configured = trim((string) config('ticketing.ams.api_key'));

        if ($configured !== '') {
            return $configured;
        }

        $keys = ApprovalApiKey::query()
            ->where('ak_active', true)
            ->orderByDesc('id')
            ->get();

        foreach ($keys as $key) {
            $allowed = array_map('intval', (array) ($key->ak_allowed_amsm_ids ?? []));

            if (!in_array($workflowId, $allowed, true) || empty($key->ak_key_encrypted)) {
                continue;
            }

            try {
                return Crypt::decryptString($key->ak_key_encrypted);
            } catch (\Throwable $e) {
                Log::warning('Ticketing: could not decrypt AMS API key', [
                    'key_id' => (int) $key->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return '';
    }

    /**
     * Shared secret for the AMS callback. Falls back to an APP_KEY-derived value
     * so same-app deployments work without a manual TICKETING_CALLBACK_KEY.
     */
    public static function callbackKey(): string
    {
        $configured = trim((string) config('ticketing.callback_key'));

        if ($configured !== '') {
            return $configured;
        }

        return hash_hmac('sha256', 'ticketing-ams-callback', (string) config('app.key'));
    }
}
