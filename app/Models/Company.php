<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class Company extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_name', 
        'owner_name', 
        'owner_gender', 
        'owner_dob',
        'location', 
        'region', 
        'phone', 
        'email', 
        'business_type', 
        'hear_about_us',
        'is_verified', 
        'package', 
        'database_name', 
        'package_start', 
        'package_end', 
        'is_user_approved',
        'merged_into_company_id',
        'merged_at',
        'logo' // ADD logo to fillable
    ];

    // Cast dates
    protected $casts = [
        'owner_dob' => 'date',
        'package_start' => 'datetime',
        'package_end' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        // Every company gets a default branch automatically (existing rows
        // are backfilled onto it by the multi-branch migration).
        static::created(function ($company) {
            try {
                app(\App\Services\BranchService::class)->ensureDefaultBranch($company);
            } catch (\Throwable $e) {
                // branches table may not exist yet during early migrations
            }
        });
    }

    public function branches()
    {
        return $this->hasMany(Branch::class)->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id');
    }

    public function defaultBranch()
    {
        return $this->hasOne(Branch::class)->where('is_default', true);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function user()
    {
        return $this->hasOne(\App\Models\User::class, 'company_id');
    }

    public function bidhaa()
    {
        return $this->hasMany(\App\Models\Bidhaa::class);
    }

    public function wateja()
    {
        return $this->hasMany(Mteja::class);
    }

    public function wafanyakazi()
    {
        return $this->hasMany(\App\Models\Wafanyakazi::class);
    }

    public function masaplaya()
    {
        return $this->hasMany(\App\Models\Masaplaya::class);
    }

    public function smsLogs()
    {
        return $this->hasMany(SmsLog::class);
    }

    public function matumizi()
    {
        return $this->hasMany(\App\Models\Matumizi::class);
    }

    public function manunuzi()
    {
        return $this->hasMany(\App\Models\Manunuzi::class);
    }

    public function mauzo()
    {
        return $this->hasMany(\App\Models\Mauzo::class);
    }

    public function madeni()
    {
        return $this->hasMany(\App\Models\Madeni::class);
    }

    public function marejeshos()
    {
        return $this->hasMany(\App\Models\Marejesho::class);
    }
    
    public function comments()
    {
        return $this->hasMany(CompanyComment::class)->latest();
    }

    public function loginHistories()
    {
        return $this->hasMany(LoginHistory::class);
    }

    public function shiftSessions()
    {
        return $this->hasMany(ShiftSession::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    // Helper method to check if company has active package
    public function hasActivePackage()
    {
        return $this->package_end && Carbon::parse($this->package_end)->isFuture();
    }

    // Helper to get days left
    public function getDaysLeftAttribute()
    {
        if (!$this->package_end) {
            return 0;
        }
        return Carbon::now()->diffInDays(Carbon::parse($this->package_end), false);
    }

    public function getPackagePriceAttribute()
    {
        $prices = [
            'Free Trial 14 days' => 0,
            '30 days' => 15000,
            '180 days' => 75000,
            '366 days' => 150000
        ];
        return $prices[$this->package] ?? 0;
    }

    public function getPackagePriceFormattedAttribute()
    {
        $price = $this->package_price;
        return $price > 0 ? 'TZS ' . number_format($price) : 'Bure';
    }

    // Check if company is active (any user active in last 10 minutes)
    public function isActive()
    {
        $hasActiveUser = $this->users()
            ->where('last_activity_at', '>=', now()->subMinutes(10))
            ->exists();
        
        $hasActiveEmployee = false;
        if (method_exists($this, 'wafanyakazi')) {
            $hasActiveEmployee = $this->wafanyakazi()
                ->where('last_activity_at', '>=', now()->subMinutes(10))
                ->exists();
        }
        
        return $hasActiveUser || $hasActiveEmployee;
    }

    public function getActiveUsersCount()
    {
        $activeUsers = $this->users()
            ->where('last_activity_at', '>=', now()->subMinutes(10))
            ->count();
        
        $activeEmployees = 0;
        if (method_exists($this, 'wafanyakazi')) {
            $activeEmployees = $this->wafanyakazi()
                ->where('last_activity_at', '>=', now()->subMinutes(10))
                ->count();
        }
        
        return $activeUsers + $activeEmployees;
    }

    public function getTotalUsersCount()
    {
        $usersCount = $this->users()->count();
        $employeesCount = 0;
        if (method_exists($this, 'wafanyakazi')) {
            $employeesCount = $this->wafanyakazi()->count();
        }
        return $usersCount + $employeesCount;
    }

    public function getTotalLoginCount()
    {
        return $this->loginHistories()->count();
    }

    public function getLastLoginDate()
    {
        return $this->loginHistories()->max('login_at');
    }

    public function getDailyActiveUsers()
    {
        return $this->loginHistories()
            ->whereDate('login_at', today())
            ->distinct('user_id')
            ->count('user_id');
    }

    public function getWeeklyActivity()
    {
        $data = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = now()->subDays($i);
            $count = $this->loginHistories()
                ->whereDate('login_at', $date)
                ->distinct('user_id')
                ->count('user_id');
            
            $data[] = [
                'date' => $date->format('Y-m-d'),
                'day' => $date->format('D'),
                'active_users' => $count
            ];
        }
        return $data;
    }

    public function getSettingsAttribute($value)
    {
        return json_decode($value, true) ?? [];
    }

    public function setSettingsAttribute($value)
    {
        $this->attributes['settings'] = json_encode($value);
    }

    // GET LOGO URL - THIS RETURNS THE FULL URL FROM DATABASE STORAGE
    public function getLogoUrlAttribute()
    {
        if ($this->logo && Storage::disk('public')->exists($this->logo)) {
            return asset('storage/' . $this->logo);
        }
        return null;
    }

    // GET LOGO PATH
    public function getLogoPathAttribute()
    {
        if ($this->logo && Storage::disk('public')->exists($this->logo)) {
            return Storage::disk('public')->path($this->logo);
        }
        return null;
    }

    // CHECK IF COMPANY HAS LOGO
    public function hasLogo()
    {
        return !empty($this->logo) && Storage::disk('public')->exists($this->logo);
    }

    // DELETE LOGO
    public function deleteLogo()
    {
        if ($this->hasLogo()) {
            Storage::disk('public')->delete($this->logo);
            $this->logo = null;
            $this->save();
            return true;
        }
        return false;
    }

    public function getCoverUrlAttribute()
    {
        if ($this->cover_image) {
            return asset('storage/' . $this->cover_image);
        }
        return '/images/default-cover.jpg';
    }

    public function getWhatsappNumberAttribute()
    {
        $settings = $this->settings;
        if (isset($settings['whatsapp'])) {
            return $settings['whatsapp'];
        }
        if ($this->phone) {
            return preg_replace('/[^0-9]/', '', $this->phone);
        }
        return null;
    }

    public function getShowcaseUrlAttribute()
    {
        return route('public.showcase', ['companySlug' => $this->id]);
    }

    public function getQrCodeAttribute()
    {
        if (class_exists('SimpleSoftwareIO\QrCode\Facades\QrCode')) {
            return \SimpleSoftwareIO\QrCode\Facades\QrCode::size(200)
                ->generate($this->showcase_url);
        }
        return null;
    }
}