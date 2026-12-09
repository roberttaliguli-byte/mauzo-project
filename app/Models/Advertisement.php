<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Advertisement extends Model
{
    protected $fillable = [
        'title',
        'caption',
        'image_path',
        'image_mime_type',
        'image_size',
        'link_url',
        'is_active',
        'show_popup',
        'starts_at',
        'ends_at',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'show_popup' => 'boolean',
        'starts_at'  => 'datetime',
        'ends_at'    => 'datetime',
        'sort_order' => 'integer',
        'image_size' => 'integer',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function impressions()
    {
        return $this->hasMany(AdvertisementImpression::class);
    }

    public function getImageUrlAttribute(): ?string
    {
        if ($this->image_path && Storage::disk('public')->exists($this->image_path)) {
            return asset('storage/' . $this->image_path);
        }
        return $this->image_path ? asset('storage/' . $this->image_path) : null;
    }

    /** Currently live adverts (active + inside their schedule window). */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    public function scopePopup($query)
    {
        return $query->where('show_popup', true);
    }

    public function isLive(): bool
    {
        return $this->is_active
            && (!$this->starts_at || $this->starts_at->isPast())
            && (!$this->ends_at || $this->ends_at->isFuture());
    }
}
