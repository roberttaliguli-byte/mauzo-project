<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;

class Bidhaa extends Model
{
    use HasFactory;
    use \App\Concerns\BelongsToBranch;

    protected $table = 'bidhaas';

    protected $fillable = [
        'jina',
        'aina',
        'kipimo',
        'idadi',
        'bei_nunua',
        'bei_kuuza',
        'bei_uzo_jumla',
        'bei_kiasi_cha_chaguo',
        'expiry',
        'barcode',
        'company_id',
        'branch_id',
        'image',        // Keep for backward compatibility
        'image_path',
        'image_mime_type',
        'image_size',
        'updated_by',
        'archived_at',
        'archived_by',
        'archive_reason',
    ];

    protected $casts = [
        'idadi' => 'decimal:2',
        'bei_nunua' => 'decimal:2',
        'bei_kuuza' => 'decimal:2',
        'bei_uzo_jumla' => 'decimal:2',
        'expiry' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'archived_at' => 'datetime',
        'image_size' => 'integer',
    ];

    protected $appends = [
        'image_url',
        'image_base64',
        'formatted_image_size',
        'has_image'
    ];

    /**
     * Get image URL (for filesystem storage)
     */
    public function getImageUrlAttribute()
    {
        if ($this->image_path) {
            return asset('storage/' . $this->image_path);
        }
        return null;
    }

    /**
     * Get image as base64 (for backward compatibility)
     */
    public function getImageBase64Attribute()
    {
        // Check filesystem first
        if ($this->image_path) {
            $path = storage_path('app/public/' . $this->image_path);
            if (file_exists($path)) {
                $content = file_get_contents($path);
                $mimeType = $this->image_mime_type ?: mime_content_type($path);
                return 'data:' . $mimeType . ';base64,' . base64_encode($content);
            }
        }
        
        // Fallback to BLOB for backward compatibility
        if ($this->image) {
            $mimeType = $this->getImageMimeType();
            return 'data:' . $mimeType . ';base64,' . base64_encode($this->image);
        }
        
        return null;
    }

    /**
     * Get formatted image size
     */
    public function getFormattedImageSizeAttribute()
    {
        if ($this->image_size) {
            $size = $this->image_size;
            if ($size < 1024) {
                return $size . ' B';
            } elseif ($size < 1024 * 1024) {
                return number_format($size / 1024, 2) . ' KB';
            } else {
                return number_format($size / (1024 * 1024), 2) . ' MB';
            }
        }
        return null;
    }

    /**
     * Check if product has image
     */
    public function getHasImageAttribute()
    {
        return !empty($this->image_path) || !empty($this->image);
    }

    /**
     * Legacy: Get image mime type (for backward compatibility)
     */
    private function getImageMimeType()
    {
        if (empty($this->image)) {
            return 'image/jpeg';
        }
        
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_buffer($finfo, $this->image);
        finfo_close($finfo);
        
        return $mimeType ?: 'image/jpeg';
    }

    /**
     * Check if product has image (legacy method)
     */
    public function hasImage()
    {
        return $this->has_image;
    }

    // Get image as base64 for display (legacy)
    public function getImageBase64LegacyAttribute()
    {
        if ($this->image) {
            $mimeType = $this->getImageMimeType();
            return 'data:' . $mimeType . ';base64,' . base64_encode($this->image);
        }
        return null;
    }

    public function getCurrentPriceAttribute(): float
    {
        if ($this->bei_kiasi_cha_chaguo === 'jumla' && $this->bei_uzo_jumla !== null) {
            return (float) $this->bei_uzo_jumla;
        }
        return (float) $this->bei_kuuza;
    }

    public function getFormattedCurrentPriceAttribute(): string
    {
        return number_format($this->current_price, 0) . ' TZS';
    }

    public function getPriceTypeLabelAttribute(): string
    {
        return $this->bei_kiasi_cha_chaguo === 'jumla' ? 'Jumla' : 'Rejareja';
    }

    public function getRetailPriceDisplayAttribute(): string
    {
        return number_format($this->bei_kuuza, 0) . ' TZS';
    }

    public function getWholesalePriceDisplayAttribute(): ?string
    {
        if ($this->bei_uzo_jumla !== null) {
            return number_format($this->bei_uzo_jumla, 0) . ' TZS';
        }
        return null;
    }

    public function getPricesDisplayAttribute(): string
    {
        $prices = "Rejareja: " . number_format($this->bei_kuuza, 0) . " TZS";
        if ($this->bei_uzo_jumla !== null) {
            $prices .= " | Jumla: " . number_format($this->bei_uzo_jumla, 0) . " TZS";
        }
        return $prices;
    }

    public function getFormattedIdadiAttribute(): string
    {
        return number_format($this->idadi, 2);
    }

    public function getIdadiAsFloatAttribute(): float
    {
        return (float) $this->idadi;
    }

    public function getIsOutOfStockAttribute(): bool
    {
        return $this->idadi <= 0;
    }

    public function getIsLowStockAttribute(): bool
    {
        return $this->idadi > 0 && $this->idadi < 10;
    }

    public function getStockStatusAttribute(): string
    {
        if ($this->idadi <= 0) {
            return 'out_of_stock';
        }
        if ($this->idadi < 10) {
            return 'low_stock';
        }
        return 'in_stock';
    }

    public function manunuzi()
    {
        return $this->hasMany(Manunuzi::class);
    }

    public function mauzos()
    {
        return $this->hasMany(Mauzo::class, 'bidhaa_id');
    }

    public function madeni()
    {
        return $this->hasMany(Madeni::class);
    }

    public function company()
    {
        return $this->belongsTo(\App\Models\Company::class);
    }

    /**
     * Total amount of sales (jumla) recorded for this product.
     */
    public function totalSales(): float
    {
        return (float) $this->mauzos()
            ->where('company_id', $this->company_id)
            ->sum('jumla');
    }

    /**
     * Number of sales (mauzo) recorded for this product.
     */
    public function salesCount(): int
    {
        return (int) $this->mauzos()
            ->where('company_id', $this->company_id)
            ->count();
    }

    public function histories()
    {
        return $this->hasMany(\App\Models\BidhaaHistory::class)->orderBy('created_at', 'desc');
    }

    /** Context set by a caller (quick update, stock taking, ...) for the next write. */
    private static array $historyContext = [];

    public static function setHistoryContext(array $context): void
    {
        self::$historyContext = $context;
    }

    public static function clearHistoryContext(): void
    {
        self::$historyContext = [];
    }

    /** Resolve the actor across every guard used by this app (web, employee, API). */
    private static function historyActor(): array
    {
        if (!empty(self::$historyContext['actor'])) {
            return self::$historyContext['actor'];
        }

        foreach (['web', 'admin', 'mfanyakazi', 'sanctum'] as $guard) {
            $user = Auth::guard($guard)->user();
            if ($user) {
                return [
                    'id' => $user->id ?? null,
                    'name' => $user->name ?? $user->jina ?? $user->username ?? $user->email ?? 'Mtumiaji',
                    'guard' => $guard,
                ];
            }
        }

        return ['id' => null, 'name' => 'Mfumo', 'guard' => 'system'];
    }

    /** Where the change came from, e.g. Mauzo, Madeni, Manunuzi, Stoku. */
    private static function historySource(): string
    {
        if (!empty(self::$historyContext['source'])) {
            return self::$historyContext['source'];
        }

        $route = request()->route()?->getName() ?? '';
        foreach ([
            'stocktake' => 'Stoku', 'madeni' => 'Madeni', 'manunuzi' => 'Manunuzi',
            'mauzo' => 'Mauzo', 'order' => 'Order', 'bidhaa' => 'Bidhaa',
        ] as $needle => $label) {
            if (str_contains($route, $needle)) {
                return $label;
            }
        }

        return 'Mfumo';
    }

    public static function boot()
    {
        parent::boot();

        static::created(function ($bidhaa) {
            $bidhaa->recordHistory('ingizo', $bidhaa->idadi, 'Bidhaa mpya imeingizwa');
        });

        static::updated(function ($bidhaa) {
            $source = self::historySource();

            if ($bidhaa->wasChanged('idadi')) {
                $oldIdadi = (float) $bidhaa->getOriginal('idadi');
                $newIdadi = (float) $bidhaa->idadi;
                $delta = round(abs($newIdadi - $oldIdadi), 2);

                if ($newIdadi > $oldIdadi) {
                    $bidhaa->recordHistory('ingizo', $delta, "Idadi imeongezwa ({$source})");
                } else {
                    $type = $source === 'Madeni' ? 'kopesha' : 'mauzo';
                    $bidhaa->recordHistory($type, $delta, "Idadi imepungua ({$source})");
                }

                // Push alerts on threshold crossings only (not on every
                // decrement): stock-out (< =0) is important, dropping
                // below the low-stock threshold (<10) is informational.
                // Restocking above the threshold re-arms the alert.
                try {
                    $notify = null;
                    if ($newIdadi <= 0 && $oldIdadi > 0) {
                        $notify = [
                            'stock.out', 'Stock imeisha',
                            "Stock ya {$bidhaa->jina} imeisha.", 'important',
                        ];
                    } elseif ($newIdadi > 0 && $newIdadi < 10 && $oldIdadi >= 10) {
                        $notify = [
                            'stock.low', 'Stock ni ndogo',
                            "Stock ya {$bidhaa->jina} ni {$newIdadi} (chini ya 10).", 'info',
                        ];
                    }
                    if ($notify && $bidhaa->company_id) {
                        [$type, $title, $bodyText, $priority] = $notify;
                        $service = app(\App\Services\NotificationService::class);
                        $service->send(
                            (int) $bidhaa->company_id,
                            $bidhaa->branch_id ? (int) $bidhaa->branch_id : null,
                            ['boss', 'mkubwa'],
                            $type,
                            $title,
                            $bodyText,
                            ['route' => '/home/products', 'bidhaa_id' => $bidhaa->id],
                            $service->actorRef(request()?->user()),
                            $priority
                        );
                    }
                } catch (\Throwable $e) {
                    \Log::warning('Stock-crossing push failed: ' . $e->getMessage());
                }
                return;
            }

            // Non-stock edits (name, prices, expiry, barcode, image, archive) must
            // also be observed in the history. updated_by/updated_at are noise.
            $labels = [
                'jina' => 'jina', 'aina' => 'aina', 'kipimo' => 'kipimo',
                'bei_nunua' => 'bei ya kununua', 'bei_kuuza' => 'bei ya kuuza',
                'bei_uzo_jumla' => 'bei ya jumla', 'bei_kiasi_cha_chaguo' => 'aina ya bei',
                'expiry' => 'tarehe ya kuisha', 'barcode' => 'barcode',
                'image_path' => 'picha', 'image' => 'picha', 'image_mime_type' => 'picha',
                'image_size' => 'picha', 'archived_at' => 'hifadhi', 'archived_by' => 'hifadhi',
                'archive_reason' => 'sababu ya kuhifadhi',
            ];
            $changed = [];
            foreach ($labels as $field => $label) {
                if ($bidhaa->wasChanged($field)) {
                    $changed[] = $label;
                }
            }
            if ($changed) {
                $bidhaa->recordHistory(
                    'marekebisho',
                    0,
                    'Maelezo yamebadilika: ' . implode(', ', array_unique($changed)) . " ({$source})"
                );
            }
        });

        // Delete associated records when product is deleted
        static::deleting(function ($bidhaa) {
            $bidhaa->recordHistory(
                'kufutwa',
                0,
                'Bidhaa imefutwa (' . self::historySource() . ')'
            );

            // Delete all Mauzo records associated with this product
            $bidhaa->mauzos()->delete();

            // Delete all Madeni records associated with this product
            $bidhaa->madeni()->delete();

            // Delete all Manunuzi records associated with this product
            $bidhaa->manunuzi()->delete();

            // Delete image file if exists
            if ($bidhaa->image_path) {
                Storage::disk('public')->delete($bidhaa->image_path);
            }

            // Log the deletion
            \Log::info("Product deleted: {$bidhaa->jina} (ID: {$bidhaa->id}) - All associated records deleted");
        });
    }

    public function recordHistory($type, $quantity, $description = null, array $context = [])
    {
        $actor = $context['actor'] ?? self::$historyContext['actor'] ?? self::historyActor();
        $source = $context['source'] ?? self::$historyContext['source'] ?? self::historySource();

        $historyData = [
            'company_id' => $this->company_id,
            'idadi_iliyoingizwa' => in_array($type, ['ingizo', 'manunuzi'], true) ? $quantity : 0,
            'idadi_iliyouzwa' => in_array($type, ['mauzo', 'kopesha'], true) ? $quantity : 0,
            'idadi_iliyobaki' => $this->idadi,
            'bei_nunua' => $this->bei_nunua,
            'bei_kuuza' => $this->bei_kuuza,
            'bei_uzo_jumla' => $this->bei_uzo_jumla,
            'aina_ya_shughuli' => $type,
            'maelezo' => $description,
            'mtumiaji_id' => $actor['id'] ?? null,
            'mtumiaji_jina' => $actor['name'] ?? 'Mfumo',
            'mtumiaji_guard' => $actor['guard'] ?? null,
            'chanzo' => $source,
        ];

        // Histories belong to the product's branch (column may be absent in
        // legacy minimal test schemas).
        try {
            if (\Illuminate\Support\Facades\Schema::hasColumn('bidhaa_histories', 'branch_id')) {
                $historyData['branch_id'] = $this->branch_id;
            }
        } catch (\Throwable $e) {
        }

        return $this->histories()->create($historyData);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('bidhaas.archived_at');
    }
}