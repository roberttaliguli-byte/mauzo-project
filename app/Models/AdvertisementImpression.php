<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdvertisementImpression extends Model
{
    /** Maximum times a popup advert is shown to the same user (across logins). */
    public const MAX_IMPRESSIONS = 2;

    protected $fillable = [
        'advertisement_id',
        'subject_type', // user | mfanyakazi
        'subject_id',
        'impressions',
        'last_shown_at',
    ];

    protected $casts = [
        'impressions'   => 'integer',
        'last_shown_at' => 'datetime',
    ];

    public function advertisement()
    {
        return $this->belongsTo(Advertisement::class);
    }

    public static function countFor(string $subjectType, int $subjectId, int $advertisementId): int
    {
        return (int) static::where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('advertisement_id', $advertisementId)
            ->value('impressions') ?? 0;
    }

    public static function record(string $subjectType, int $subjectId, int $advertisementId): void
    {
        $impression = static::firstOrNew([
            'subject_type'     => $subjectType,
            'subject_id'       => $subjectId,
            'advertisement_id' => $advertisementId,
        ]);
        $impression->impressions = ((int) ($impression->impressions ?? 0)) + 1;
        $impression->last_shown_at = now();
        $impression->save();
    }
}
