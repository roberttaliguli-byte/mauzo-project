<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\PushLog;
use App\Services\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Delivers one business notification to a resolved recipient list
 * (morph type/id pairs produced by NotificationService). Dispatched
 * as the last step of the triggering transaction: with the database
 * queue the job row commits atomically with the business data; with
 * QUEUE_CONNECTION=sync it executes inline but FcmService never
 * throws, so it can never break the sale/order request.
 */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @param  array<int,array{type:string,id:int}> $recipients
     * @param  array<string,string> $data
     */
    public function __construct(
        public ?int $companyId,
        public ?int $branchId,
        public array $recipients,
        public string $type,
        public string $title,
        public string $body,
        public array $data = [],
        public string $priority = 'important',
    ) {
    }

    public function handle(FcmService $fcm): void
    {
        $configured = $fcm->isConfigured();

        foreach ($this->recipients as $recipient) {
            $tokens = [];
            try {
                $query = DeviceToken::query()
                    ->where('tokenable_type', $recipient['type'])
                    ->where('tokenable_id', $recipient['id']);
                if ($this->companyId) {
                    $query->where('company_id', $this->companyId);
                }
                $tokens = $query->pluck('token')->all();
            } catch (\Throwable $e) {
                Log::warning('Push recipient token lookup failed: ' . $e->getMessage());
            }

            $status = 'skipped';
            $error = null;
            $sent = 0;

            if (!$configured) {
                $error = 'Firebase credentials not configured';
            } elseif (empty($tokens)) {
                $error = 'No device token registered';
            } else {
                $result = $fcm->sendMulticast(
                    $tokens,
                    $this->title,
                    $this->body,
                    $this->data,
                    $this->priority
                );
                $sent = $result['sent'];
                $error = $result['error'];
                $status = $sent === 0
                    ? 'failed'
                    : ($result['failed'] > 0 ? 'partial' : 'sent');

                if (!empty($result['pruned'])) {
                    DeviceToken::whereIn('token', $result['pruned'])->delete();
                }
            }

            try {
                PushLog::create([
                    'company_id'     => $this->companyId,
                    'branch_id'      => $this->branchId,
                    'recipient_type' => $recipient['type'],
                    'recipient_id'   => $recipient['id'],
                    'type'           => $this->type,
                    'title'          => $this->title,
                    'body'           => $this->body,
                    'data'           => $this->data,
                    'status'         => $status,
                    'token_count'    => count($tokens),
                    'error'          => $error,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Push log write failed: ' . $e->getMessage());
            }
        }
    }
}
