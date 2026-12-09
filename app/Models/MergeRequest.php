<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MergeRequest extends Model
{
    protected $table = 'merge_requests';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ROLLED_BACK = 'rolled_back';

    /** Statuses that block a duplicate request for the same secondary company. */
    public const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED];

    protected $fillable = [
        'main_company_id',
        'secondary_company_id',
        'requested_by_user_id',
        'secondary_boss_user_id',
        'secondary_email',
        'status',
        'token_hash',
        'token_expires_at',
        'token_used_at',
        'responded_at',
        'completed_at',
        'approved_via',
        'branch_ids_converted',
        'snapshot',
    ];

    protected $casts = [
        'token_expires_at'   => 'datetime',
        'token_used_at'      => 'datetime',
        'responded_at'       => 'datetime',
        'completed_at'       => 'datetime',
        'branch_ids_converted' => 'array',
        'snapshot'           => 'array',
    ];

    protected $hidden = ['token_hash'];

    public function mainCompany()
    {
        return $this->belongsTo(Company::class, 'main_company_id');
    }

    public function secondaryCompany()
    {
        return $this->belongsTo(Company::class, 'secondary_company_id');
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function secondaryBoss()
    {
        return $this->belongsTo(User::class, 'secondary_boss_user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isTokenExpired(): bool
    {
        return $this->token_expires_at !== null && $this->token_expires_at->isPast();
    }

    public function toPayload(): array
    {
        return [
            'id'                      => (int) $this->id,
            'status'                  => $this->status,
            'main_company_id'         => (int) $this->main_company_id,
            'main_company_name'       => $this->mainCompany?->company_name,
            'secondary_company_id'    => (int) $this->secondary_company_id,
            'secondary_company_name'  => $this->secondaryCompany?->company_name,
            'secondary_email'         => $this->secondary_email,
            'requested_by_user_id'    => $this->requested_by_user_id ? (int) $this->requested_by_user_id : null,
            'secondary_boss_user_id'  => $this->secondary_boss_user_id ? (int) $this->secondary_boss_user_id : null,
            'token_expires_at'        => $this->token_expires_at?->toIso8601String(),
            'responded_at'            => $this->responded_at?->toIso8601String(),
            'completed_at'            => $this->completed_at?->toIso8601String(),
            'branch_ids_converted'    => $this->branch_ids_converted ?? [],
            'branches_count'          => isset($this->snapshot['branches'])
                ? count($this->snapshot['branches']) : null,
            'branches'                => $this->snapshot['branches'] ?? [],
            'created_at'              => $this->created_at?->toIso8601String(),
            'updated_at'              => $this->updated_at?->toIso8601String(),
        ];
    }
}
