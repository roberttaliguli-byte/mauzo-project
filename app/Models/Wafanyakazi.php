<?php
// app/Models/Wafanyakazi.php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use App\Helpers\ActivityHelper;
use Laravel\Sanctum\HasApiTokens;
class Wafanyakazi extends Authenticatable
{
    use HasFactory;
    use HasApiTokens;
    use \App\Concerns\BelongsToBranch;
    protected $table = 'wafanyakazis';

    protected $fillable = [
        'jina',
        'simu',
        'jinsia',
        'anuani',
        'barua_pepe',
        'ndugu',
        'simu_ndugu',
        'username',
        'password',
        'role',
        'tarehe_kuzaliwa',
        'getini',
        'company_id',
        'branch_id',
        'preferred_branch_id',
        'uwezo',
        'salary',
        'salary_currency',
        'salary_frequency',
        'allow_counter_access',
        'remarks',
        'last_login_at',
        'login_count',
        'active'
    ];

    protected $hidden = ['password'];

    protected $attributes = [
        'role' => 'mfanyakazi',
        'uwezo' => 'mdogo',
        'salary' => 0,
        'salary_currency' => 'TZS',
        'salary_frequency' => 'monthly',
        'allow_counter_access' => false,
        'active' => true,
        'login_count' => 0
    ];

    protected $casts = [
        'salary' => 'float',
        'allow_counter_access' => 'boolean',
        'active' => 'boolean',
        'last_login_at' => 'datetime',
        'tarehe_kuzaliwa' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function deviceTokens()
    {
        return $this->morphMany(DeviceToken::class, 'tokenable');
    }

    public function pushNotifications()
    {
        return $this->morphMany(PushLog::class, 'recipient');
    }

    /** Primary/home branch (mirrors the is_primary pivot row). */
    public function primaryBranch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function preferredBranch()
    {
        return $this->belongsTo(Branch::class, 'preferred_branch_id');
    }

    /** All branches this employee may work in (branch_mfanyakazi pivot). */
    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_mfanyakazi', 'mfanyakazi_id', 'branch_id')
            ->withPivot(['access_level', 'is_primary'])
            ->withTimestamps();
    }

    public function branchAssignments()
    {
        return $this->hasMany(BranchMfanyakazi::class, 'mfanyakazi_id');
    }

    /**
     * Employee directory scope: primary branch OR any pivot assignment.
     * Falls back to a plain branch_id filter when the pivot is unavailable.
     */
    public static function applyBranchScope(\Illuminate\Database\Eloquent\Builder $query, int $branchId): void
    {
        $table = 'wafanyakazis';
        $hasBranchCol = false;
        $hasPivot = false;
        try {
            $hasBranchCol = \Illuminate\Support\Facades\Schema::hasColumn($table, 'branch_id');
            $hasPivot = \Illuminate\Support\Facades\Schema::hasTable('branch_mfanyakazi');
        } catch (\Throwable $e) {
        }

        if (!$hasBranchCol && !$hasPivot) {
            return;
        }

        $query->where(function ($q) use ($table, $branchId, $hasBranchCol, $hasPivot) {
            if ($hasBranchCol) {
                $q->where("{$table}.branch_id", $branchId);
            }
            if ($hasPivot) {
                $q->orWhereExists(function ($sub) use ($table, $branchId) {
                    $sub->selectRaw('1')
                        ->from('branch_mfanyakazi')
                        ->whereColumn('branch_mfanyakazi.mfanyakazi_id', "{$table}.id")
                        ->where('branch_mfanyakazi.branch_id', $branchId);
                });
            }
        });
    }

    public function salaries()
    {
        return $this->hasMany(EmployeeSalary::class, 'mfanyakazi_id');
    }

    public function salaryDeductions()
    {
        return $this->hasMany(EmployeeSalaryDeduction::class, 'mfanyakazi_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'created_by', 'id');
    }

    public function getCurrentSalaryAttribute()
    {
        return $this->salary ?? 0;
    }

    public function getTotalDeductionsAttribute()
    {
        return $this->salaryDeductions()
            ->where('status', 'approved')
            ->sum('amount');
    }

    public function getNetSalaryAttribute()
    {
        return $this->getCurrentSalaryAttribute() - $this->getTotalDeductionsAttribute();
    }

    public function hasFullAccess(): bool
    {
        return $this->uwezo === 'mkubwa';
    }

    public function hasCounterAccess(): bool
    {
        return $this->allow_counter_access && $this->getini === 'ingia';
    }

    public function recordLogin($ipAddress = null)
    {
        LoginHistory::create([
            'mfanyakazi_id' => $this->id,
            'company_id' => $this->company_id,
            'login_at' => now(),
            'ip_address' => $ipAddress ?? request()->ip(),
            'user_type' => 'mfanyakazi'
        ]);

        ActivityHelper::logLogin($this, 'employee');

        $this->update([
            'last_login_at' => now(),
            'login_count' => ($this->login_count ?? 0) + 1
        ]);
    }

    public function recordLogout()
    {
        $lastLogin = LoginHistory::where('mfanyakazi_id', $this->id)
            ->whereNull('logout_at')
            ->latest('login_at')
            ->first();

        if ($lastLogin) {
            $lastLogin->update(['logout_at' => now()]);
        }

        ActivityHelper::logLogout($this, 'employee');
    }
}