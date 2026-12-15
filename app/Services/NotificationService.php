<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\User;
use App\Models\Wafanyakazi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Business-event push notifications (FCM).
 *
 * Audiences resolve against the dual identity model (bosses are
 * `users`, employees are `wafanyakazis`):
 *  - 'boss'      company owners (role=boss), all branches of the company
 *  - 'mkubwa'    senior employees (uwezo=mkubwa), branch-filtered
 *  - 'staff'     all employees, branch-filtered
 *  - 'admin'     system administrators (platform-wide, ignores company)
 *  - 'employee:{id}' / 'user:{id}'  one specific person
 *  - 'broadcast' every boss + employee of every company (app updates)
 *
 * The actor who caused the event is always excluded when supplied.
 * Sending is queued after-commit and never throws to the caller.
 */
class NotificationService
{
    /**
     * @param  string[] $audiences
     * @param  array<string,mixed> $data  Values are cast to strings for FCM.
     * @param  Model|array{type:string,id:int}|null $excludeActor
     */
    public function send(
        ?int $companyId,
        ?int $branchId,
        array $audiences,
        string $type,
        string $title,
        string $body,
        array $data = [],
        $excludeActor = null,
        string $priority = 'important'
    ): void {
        try {
            $recipients = $this->resolveRecipients($companyId, $branchId, $audiences, $excludeActor);
            if (empty($recipients)) {
                return;
            }

            $payload = ['type' => $type];
            foreach ($data as $key => $value) {
                $payload[(string) $key] = is_array($value)
                    ? json_encode($value)
                    : (string) ($value ?? '');
            }
            if ($companyId) {
                $payload['company_id'] = (string) $companyId;
            }
            if ($branchId) {
                $payload['branch_id'] = (string) $branchId;
            }

            // Plain dispatch (no afterCommit): with the database queue
            // the job row joins the caller's transaction and only
            // becomes visible to workers after commit; with sync it
            // runs inline but never throws. Callers dispatch as their
            // last step before returning success.
            SendPushNotification::dispatch(
                $companyId,
                $branchId,
                $recipients,
                $type,
                $title,
                $body,
                $payload,
                $priority
            );
        } catch (\Throwable $e) {
            Log::warning('Push dispatch failed [' . $type . ']: ' . $e->getMessage());
        }
    }

    /** @return array{type:string,id:int}|null */
    public function actorRef($user): ?array
    {
        if (!$user instanceof Model) {
            return null;
        }

        return ['type' => get_class($user), 'id' => (int) $user->id];
    }

    /**
     * @param  string[] $audiences
     * @param  Model|array{type:string,id:int}|null $excludeActor
     * @return array<int,array{type:string,id:int}>
     */
    public function resolveRecipients(?int $companyId, ?int $branchId, array $audiences, $excludeActor = null): array
    {
        $found = [];

        $add = function (string $type, $id) use (&$found) {
            $id = (int) $id;
            if ($id > 0) {
                $found[$type . ':' . $id] = ['type' => $type, 'id' => $id];
            }
        };

        foreach ($audiences as $audience) {
            if ($audience === 'boss') {
                User::query()
                    ->where('company_id', $companyId)
                    ->where('role', 'boss')
                    ->pluck('id')
                    ->each(fn ($id) => $add(User::class, $id));
            } elseif ($audience === 'admin') {
                User::query()
                    ->where('role', 'admin')
                    ->pluck('id')
                    ->each(fn ($id) => $add(User::class, $id));
            } elseif ($audience === 'mkubwa' || $audience === 'staff') {
                $query = Wafanyakazi::query()->where('company_id', $companyId);
                if ($audience === 'mkubwa') {
                    $query->whereRaw('LOWER(uwezo) = ?', ['mkubwa']);
                }
                if ($branchId) {
                    $query->where(function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId)
                          ->orWhere('preferred_branch_id', $branchId);
                    });
                }
                $query->pluck('id')
                    ->each(fn ($id) => $add(Wafanyakazi::class, $id));
            } elseif ($audience === 'broadcast') {
                User::query()->where('role', 'boss')->pluck('id')
                    ->each(fn ($id) => $add(User::class, $id));
                Wafanyakazi::query()->pluck('id')
                    ->each(fn ($id) => $add(Wafanyakazi::class, $id));
            } elseif (str_starts_with($audience, 'employee:')) {
                $add(Wafanyakazi::class, substr($audience, strlen('employee:')));
            } elseif (str_starts_with($audience, 'user:')) {
                $add(User::class, substr($audience, strlen('user:')));
            }
        }

        $exclude = null;
        if ($excludeActor instanceof Model) {
            $exclude = $this->actorRef($excludeActor);
        } elseif (is_array($excludeActor) && isset($excludeActor['type'], $excludeActor['id'])) {
            $exclude = ['type' => (string) $excludeActor['type'], 'id' => (int) $excludeActor['id']];
        }

        if ($exclude) {
            unset($found[$exclude['type'] . ':' . $exclude['id']]);
        }

        return array_values($found);
    }
}
