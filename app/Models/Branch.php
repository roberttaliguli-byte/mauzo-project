<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'location',
        'region',
        'phone',
        'email',
        'address',
        'maelezo',
        'is_active',
        'is_default',
        'sort_order',
        'merged_from_company_id',
        'merged_at',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'is_default' => 'boolean',
        'sort_order' => 'integer',
        'merged_at'  => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function mfanyakaziAssignments()
    {
        return $this->hasMany(BranchMfanyakazi::class);
    }

    public function mfanyakazis()
    {
        return $this->belongsToMany(Wafanyakazi::class, 'branch_mfanyakazi', 'branch_id', 'mfanyakazi_id')
            ->withPivot(['access_level', 'is_primary'])
            ->withTimestamps();
    }

    // Operational records in this branch. Written with explicit branch_id
    // predicates (not the company relations) so counts stay correct even
    // while another branch is the active one.
    public function bidhaa()      { return $this->hasMany(Bidhaa::class, 'branch_id'); }
    public function mauzo()       { return $this->hasMany(Mauzo::class, 'branch_id'); }
    public function manunuzi()    { return $this->hasMany(Manunuzi::class, 'branch_id'); }
    public function matumizi()    { return $this->hasMany(Matumizi::class, 'branch_id'); }
    public function wateja()      { return $this->hasMany(Mteja::class, 'branch_id'); }
    public function masaplaya()   { return $this->hasMany(Masaplaya::class, 'branch_id'); }
    public function madeni()      { return $this->hasMany(Madeni::class, 'branch_id'); }
    public function orders()      { return $this->hasMany(Order::class, 'branch_id'); }
    public function shiftSessions() { return $this->hasMany(ShiftSession::class, 'branch_id'); }

    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function toPayload(array $extra = []): array
    {
        return array_merge([
            'id'         => (int) $this->id,
            'company_id' => (int) $this->company_id,
            'name'       => $this->name,
            'code'       => $this->code,
            'location'   => $this->location,
            'region'     => $this->region,
            'phone'      => $this->phone,
            'email'      => $this->email,
            'address'    => $this->address,
            'maelezo'    => $this->maelezo,
            'is_active'  => (bool) $this->is_active,
            'is_default' => (bool) $this->is_default,
            'sort_order' => (int) $this->sort_order,
        ], $extra);
    }
}
