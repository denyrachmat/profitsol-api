<?php

namespace App\Http\Controllers\API\PORTAL;

use App\Models\User;
use App\Notifications\PORTAL\PortalEmailNotification;
use Illuminate\Http\Request;
use App\Models\PORTAL\PortalNotif;
use App\Models\PORTAL\NotificationDelivery;
use App\Models\PORTAL\NotificationFailure;
use App\Jobs\PORTAl\notifSentQueue;
use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use App\Models\CMS\FormAnswerUserDet;
use App\Models\CMS\FormShareDet;
use App\Traits\TOS\TrainingTraits;
use App\Traits\CMS\FormsTraits;
use App\Support\SqlDialect;

class NotifController extends BaseController
{
    use TrainingTraits, FormsTraits;
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $data = PortalNotif::where('pnm_to_users', $request->header('username'))
            ->where(DB::raw("(
                CASE WHEN pnm_end_date IS NULL OR pnm_end_date = '1900-01-01 00:00:00'
                    THEN 1
                    -- ELSE CASE WHEN GETDATE() <= pnm_end_date
                    ELSE CASE WHEN " . SqlDialect::now('sqlsrv') . " >= pnm_start_date AND " . SqlDialect::now('sqlsrv') . " <= pnm_end_date
                        THEN 1
                        ELSE 0
                    END
                END
            )"), 1)
            ->with('shared.forms.formMaster')
            ->orderBy('created_at', 'desc')
            ->where('pnm_notif_loc', 'portal')
            ->get()
            ->toArray();

        $hasil = [];
        foreach ($data as $key => $value) {
            // $hasil[] = $value->shared->forms->id;
            if (isset($value['shared'])) {
                if ($value['shared']['forms']['cfmt_quiz_flag'] == 1) {
                    $cekJawaban = FormAnswerUserDet::where('p_u_username', $request->header('username'))->where('cfm_id', $value['shared']['forms']['id'])->get()->toArray();
                    $cekListHasil = $this->getTrainingList($request->header('username'), $value['shared']['forms']['id'])[0];

                    $hasil[] = array_merge($value, ['answers' => $cekJawaban, 'listHasil' => $cekListHasil]);
                } else {
                    $hasil[] = $value;
                }
            }
        }

        return $this->handleResponse($hasil, 'Data Found !');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //test
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validate = $request->validate([
            'pnm_from_users' => 'required|string',
            'pnm_to_users' => 'required|string',
            'pnm_title' => 'required|string',
            'pnm_message' => 'required|string',
            'pnm_link' => 'nullable|string',
            'pnm_icon' => 'nullable|string',
            'pnm_hash_id_location' => 'nullable|string',
            'pnm_start_date' => 'nullable|date',
            'pnm_end_date' => 'nullable|date',
            'pnm_type' => 'nullable|string',
            'pnm_preview' => 'nullable|string',
            // 'pnm_notif_loc' => 'nullable|string'
        ]);

        $recipient = (string) $request->pnm_to_users;
        $idempotencyBase = trim((string) ($request->input('_idempotency_base') ?? ''));
        $portalKey = $this->deliveryKey($idempotencyBase, $recipient, 'portal');

        // Create the in-app row at most once per (publish event, recipient).
        // The unique idempotency key is what makes concurrent duplicates safe.
        $insert = null;
        if ($portalKey === null || NotificationDelivery::claim($portalKey, $recipient, 'portal', $idempotencyBase)) {
            try {
                $insert = PortalNotif::create([
                    'p_u_username' => $request->pnm_from_users,
                    'pnm_to_users' => $request->pnm_to_users,
                    'pnm_title' => $request->pnm_title,
                    'pnm_content' => $request->pnm_message,
                    'pnm_action_url' => $request->pnm_link,
                    'pnm_icon' => $request->pnm_icon,
                    'pnm_hash_id_location' => $request->pnm_hash_id_location ?? null,
                    'pnm_start_date' => $request->pnm_start_date,
                    'pnm_end_date' => $request->pnm_end_date,
                    'pnm_type' => $request->pnm_type,
                    'pnm_notif_loc' => $request->pnm_notif_loc ?? 'portal'
                ]);

                if ($portalKey !== null) {
                    NotificationDelivery::markSent($portalKey);
                }
            } catch (\Throwable $e) {
                // Release the claim so a retry can recreate the in-app row.
                if ($portalKey !== null) {
                    NotificationDelivery::forget($portalKey);
                }

                throw $e;
            }
        }

        if ($request->pnm_notif_loc == 'teams') {
            $this->sendTeamsNotification(new Request($request->graph));
        }

        if ($request->pnm_notif_loc == 'email') {
            $this->sendEmailNotification(
                $request->pnm_to_users,
                $request->pnm_title,
                $request->pnm_message,
                $request->pnm_link,
                $request->pnm_preview ?? '',
                $idempotencyBase
            );
        }

        return $this->handleResponse($insert ?? [], 'Notification Created !');
    }

    public function sendTeamsNotification(Request $request)
    {
        logger()->info('sendTeamsNotification called with request: ' . json_encode($request->all()));
        $accessToken = $request->accessToken;
        $messageContent = $request->message;
        $recipientId = $request->userID; // The user ID or UPN of the person you're messaging

        // Note: Ensure your access token has 'Chat.Create' or 'Chat.ReadWrite' scope
        // This must be configured in your Azure AD app registration and token acquisition

        // --- FIX 1: Get the Sender's User ID ---
        // You need the ID of the user/app making the API call.
        // The most reliable way is to get it from the '/me' endpoint.
        $senderResponse = Http::withToken($accessToken)->get("https://graph.microsoft.com/v1.0/me");

        if ($senderResponse->failed()) {
            logger()->error('Failed to get sender details: ' . $senderResponse->body());
            return response()->json(['status' => 'error', 'message' => 'Failed to get sender details.', 'details' => $senderResponse->json()], 400);
        }
        $senderId = $senderResponse->json()['id'];

        // --- Create the Chat ---
        $createChatResponse = Http::withToken($accessToken)
            ->post("https://graph.microsoft.com/v1.0/chats", [
                'chatType' => 'oneOnOne',
                'members' => [
                    // Member 1: The Sender (logged-in user)
                    [
                        '@odata.type' => '#microsoft.graph.aadUserConversationMember',
                        'roles' => ['owner'],
                        'user@odata.bind' => "https://graph.microsoft.com/v1.0/users('{$senderId}')"
                    ],
                    // Member 2: The Recipient
                    [
                        '@odata.type' => '#microsoft.graph.aadUserConversationMember',
                        'roles' => ['owner'],
                        'user@odata.bind' => "https://graph.microsoft.com/v1.0/users('{$recipientId}')"
                    ]
                ]
            ]);

        if ($createChatResponse->failed()) {
            logger()->error('Failed to create chat: ' . $createChatResponse->body());
            // Correctly return the error from this specific call
            return response()->json(['status' => 'error', 'message' => 'Failed to create chat.', 'details' => $createChatResponse->json()], 400);
        }

        $chatId = $createChatResponse->json()['id'];

        // --- Send the Message to the newly created chat ---
        $messageResponse = Http::withToken($accessToken)
            ->post("https://graph.microsoft.com/v1.0/chats/{$chatId}/messages", [
                'body' => [
                    'contentType' => 'html', // Or 'text'
                    'content' => $messageContent
                ]
            ]);

        // --- FIX 2: Correct Error Handling for the Second Call ---
        if ($messageResponse->successful()) {
            logger()->info('Message sent successfully: ' . $messageResponse->body());
            return response()->json(['status' => 'success', 'message' => 'Notification sent successfully.']);
        } else {
            logger()->error('Failed to send message: ' . $messageResponse->body());
            // If sending the message fails, return its specific error
            return response()->json(['status' => 'error', 'message' => 'Chat created, but failed to send message.', 'details' => $messageResponse->json()], 400);
        }
    }

    public function sendEmailNotification($to, $subject, $content, $linkPost, $preview = '', $idempotencyBase = '')
    {
        $user = User::where('username', $to)->with('det')->first();
        $recipient = $user ? (string) $user->username : (string) $to;
        $idempotencyBase = trim((string) $idempotencyBase);

        $firstError = null;

        // --- Mail channel (independent of WebPush) ---
        $mailKey = $this->deliveryKey($idempotencyBase, $recipient, 'mail');
        if ($mailKey === null || NotificationDelivery::claim($mailKey, $recipient, 'mail', $idempotencyBase)) {
            try {
                if ($user && !empty($user->email)) {
                    $user->notify(new PortalEmailNotification(
                        $subject,
                        $content,
                        'STX-I Intranet Notification',
                        $linkPost,
                        $user,
                        ['email'],
                        $preview
                    ));
                } else {
                    Notification::route('mail', $to)->notify(new PortalEmailNotification(
                        $subject,
                        $content,
                        'STX-I Intranet Notification',
                        $linkPost,
                        null,
                        ['email'],
                        $preview
                    ));
                }

                if ($mailKey !== null) {
                    NotificationDelivery::markSent($mailKey);
                }
            } catch (\Throwable $e) {
                if ($mailKey !== null) {
                    NotificationDelivery::markFailed($mailKey);
                }
                $firstError = $firstError ?: $e;
                Log::error('sendEmailNotification (mail) failed', [
                    'to' => $to,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // --- WebPush channel ---
        if ($user && method_exists($user, 'routeNotificationForWebPush') && $user->pushSubscriptions()->exists()) {
            $pushKey = $this->deliveryKey($idempotencyBase, $recipient, 'webpush');
            if ($pushKey === null || NotificationDelivery::claim($pushKey, $recipient, 'webpush', $idempotencyBase)) {
                try {
                    $user->notify(new PortalEmailNotification(
                        $subject,
                        $content,
                        'STX-I Intranet Notification',
                        $linkPost,
                        $user,
                        ['webpush'],
                        $preview
                    ));

                    if ($pushKey !== null) {
                        NotificationDelivery::markSent($pushKey);
                    }
                } catch (\Throwable $e) {
                    if ($pushKey !== null) {
                        NotificationDelivery::markFailed($pushKey);
                    }
                    $firstError = $firstError ?: $e;
                    Log::error('sendEmailNotification (webpush) failed', [
                        'to' => $to,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Let the queue retry the channels that failed; markers keep the ones
        // that already succeeded from being sent again.
        if ($firstError) {
            throw $firstError;
        }
    }

    /**
     * Deterministic key per (publish event, recipient, channel). Returns null
     * when no event identity is supplied (e.g. a one-off manual send), which
     * preserves the previous "always send" behaviour.
     */
    private function deliveryKey(string $base, string $recipient, string $channel): ?string
    {
        $base = trim($base);
        if ($base === '') {
            return null;
        }

        return hash('sha256', $base . '|' . strtolower(trim($recipient)) . '|' . $channel);
    }

    /**
     * Re-dispatch a notification that previously failed. Triggered from the
     * signed "Resubmit Notification" button in the admin alert email.
     */
    public function resubmitFailure(Request $request, $id)
    {
        $failure = NotificationFailure::find($id);

        if (!$failure) {
            return response('Notification failure not found.', 404);
        }

        // Retry only the channels that were never delivered; channels already
        // marked "sent" keep their marker and will be skipped.
        NotificationDelivery::forgetUnsent(
            (string) $failure->idempotency_base,
            (string) $failure->recipient
        );

        $payload = $failure->payload ?? [];

        notifSentQueue::dispatch(
            $payload['from'] ?? '',
            $payload['to'] ?? $failure->recipient,
            $payload['title'] ?? '',
            $payload['message'] ?? '',
            $payload['startDate'] ?? null,
            $payload['endDate'] ?? null,
            $payload['type'] ?? 'post',
            $payload['loc'] ?? 'email',
            $payload['link'] ?? '',
            $payload['icon'] ?? '',
            $payload['hashIdLocation'] ?? '',
            $payload['graph'] ?? null,
            $payload['preview'] ?? '',
            $payload['idempotencyBase'] ?? $failure->idempotency_base
        )->onQueue('notifications');

        $failure->forceFill(['resubmitted_at' => now()])->save();

        return view('PORTAL.resubmitResult', ['failure' => $failure]);
    }


    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $req, $id)
    {
        $hasil = PortalNotif::where('id', $id)->first();
        $deleteShare = FormShareDet::where('cfsd_gen_link', $hasil->pnm_hash_id_location)->where('p_u_username', $req->header('username'))->delete();
        $deleteNotif = PortalNotif::where('id', $id)->delete();
        return $this->handleResponse([
            'dataNotif' => $hasil,
            'delete_share' => $deleteShare,
            'delete_notif' => $deleteNotif
        ], 'Data Deleted !');
    }
}
