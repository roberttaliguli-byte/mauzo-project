<?php

namespace App\Mail;

use App\Models\MergeRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MergeApprovalMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public MergeRequest $mergeRequest, public string $plainToken)
    {
    }

    public function build()
    {
        $url = url('/merge/' . $this->plainToken);

        return $this->subject('Ombi la Kuunganisha Biashara — MauzoSheet AI')
            ->markdown('emails.merge-approval')
            ->with([
                'mergeRequest' => $this->mergeRequest,
                'approveUrl'   => $url,
                'mainCompany'  => $this->mergeRequest->mainCompany,
                'secondaryCompany' => $this->mergeRequest->secondaryCompany,
                'expiresAt'    => $this->mergeRequest->token_expires_at,
            ]);
    }
}
