<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PushLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'branch_id',
        'recipient_type',
        'recipient_id',
        'type',
        'title',
        'body',
        'data',
        'status',
        'token_count',
        'error',
    ];

    protected $casts = [
        'data' => 'array',
    ];

    public function recipient(): MorphTo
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
