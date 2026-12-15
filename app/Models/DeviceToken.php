<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DeviceToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'tokenable_type',
        'tokenable_id',
        'company_id',
        'branch_id',
        'token',
        'token_hash',
        'platform',
        'app_version',
        'last_seen_at',
    ];

    protected static function booted(): void
    {
        // Keep token_hash (the unique identity) in sync whenever the
        // raw token is set. Guarded so schemas predating the column
        // (already-migrated dev databases) keep working.
        $sync = function (DeviceToken $device) {
            if (!empty($device->token) && \Illuminate\Support\Facades\Schema::hasColumn('device_tokens', 'token_hash')) {
                $device->token_hash = hash('sha256', (string) $device->token);
            }
        };

        static::creating($sync);
        static::updating(function (DeviceToken $device) use ($sync) {
            if ($device->isDirty('token')) {
                $sync($device);
            }
        });
    }

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    public function tokenable(): MorphTo
    {
        return $this->morphTo();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
