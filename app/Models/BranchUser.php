<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pivot assigning a restricted (merged secondary) boss user to branches. */
class BranchUser extends Model
{
    protected $table = 'branch_user';

    protected $fillable = [
        'branch_id',
        'user_id',
        'access_level',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
