<?php

namespace App\Mail;

use App\Models\MergeRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MergeCompletedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public MergeRequest $mergeRequest, public bool $secondary = false)
    {
    }

    public function build()
    {
        return $this->subject('Biashara Zimeunganishwa — MauzoSheet AI')
            ->markdown('emails.merge-completed')
            ->with([
                'mergeRequest' => $this->mergeRequest,
                'secondary'    => $this->secondary,
                'mainCompany'  => $this->mergeRequest->mainCompany,
                'secondaryCompany' => $this->mergeRequest->secondaryCompany,
                'branchesCount' => count($this->mergeRequest->branch_ids_converted ?? []),
            ]);
    }
}
