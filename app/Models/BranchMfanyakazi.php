<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pivot: which employee may work in which branch, and at what level. */
class BranchMfanyakazi extends Model
{
    protected $table = 'branch_mfanyakazi';

    protected $fillable = [
        'branch_id',
        'mfanyakazi_id',
        'access_level', // employee | manager
        'is_primary',
    ];

    protected $casts = [
        'is_primary' => 'boolean',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function mfanyakazi()
    {
        return $this->belongsTo(Wafanyakazi::class, 'mfanyakazi_id');
    }

    public function isManager(): bool
    {
        return $this->access_level === 'manager';
    }
}
