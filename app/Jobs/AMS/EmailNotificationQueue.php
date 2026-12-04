<?php

namespace App\Jobs\AMS;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Mail;
use Illuminate\Support\Facades\Notification;

use App\Mail\AMS\EmailNotification;
use App\Notifications\AMS\ApprovalNotification;
use App\Models\PORTAL\PortalUserDet;

class EmailNotificationQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public $from, $to, $subject, $isApprove, $content, $token, $dataVar;
    public function __construct($from, $to, $subject = 'AMS Notification', $isApprove = 0, $content = '', $token = '', $dataVar = [])
    {
        $this->from = $from;
        $this->to = $to;
        $this->subject = $subject;
        $this->isApprove = $isApprove;
        $this->content = $content;
        $this->token = $token;
        $this->dataVar = $dataVar;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Mail::to($this->to)
        //     ->cc($this->cc)
        //     ->send(new EmailNotification($this->subject, $this->content));

        $getUsersFrom = PortalUserDet::where('u_username', $this->from)->first();
        $getUsers = PortalUserDet::where('u_username', $this->to)->first();

        logger()->info('EmailNotificationQueue sending', [
            'from' => $this->from,
            'to' => $this->to,
            'subject' => $this->subject,
            'token' => $this->token,
        ]);

        // Convert fullname Recepient variable
        $convertContent = str_replace(search: "{{recipient_fullname}}", replace: $this->to, subject: $this->content);
        if (!empty($getUsers)) {
            $convertContent = str_replace(search: "{{recipient_fullname}}", replace: "{$getUsers->pud_first_name} {$getUsers->pud_last_name}", subject: $this->content);
        }

        // Convert fullname sender variable
        $convertContent = str_replace(search: "{{fullname}}", replace: $this->from, subject: $this->content);
        if (!empty($getUsers)) {
            $convertContent = str_replace(search: "{{fullname}}", replace: "{$getUsers->pud_first_name} {$getUsers->pud_last_name}", subject: $this->content);
        }

        $approvalLink = \App\Support\FeUrl::link("ams/approvalAction/{$this->token}");
        $convertContent = str_replace(search: "{{linkapproval}}", replace: $approvalLink, subject: $convertContent);

        foreach ($this->dataVar as $keyVar => $valueVar) {
            if (is_array($valueVar) || is_object($valueVar)) {
                // Loops are not supported in the email body; skip non-scalars.
                continue;
            }

            $stringValue = is_bool($valueVar)
                ? ($valueVar ? 'true' : 'false')
                : (string) $valueVar;

            $convertContent = str_replace("{{".$keyVar."}}", $stringValue, $convertContent);
            $convertContent = str_replace("{{\$".$keyVar."}}", $stringValue, $convertContent);
        }

        Notification::route('mail', $this->to)->notify(new ApprovalNotification(
            $this->to,
            $this->subject,
            $this->isApprove,
            $convertContent,
            $this->token
        ));

        logger()->info('EmailNotificationQueue sent', ['to' => $this->to]);
    }
}
