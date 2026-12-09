<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Masaplaya extends Model
{
    use HasFactory;
    use \App\Concerns\BelongsToBranch;

    protected $fillable = [
        'jina',
        'simu',
        'barua_pepe',
        'anaopoishi',
        'ofisi',
        'maelezo',
        'company_id',
        'branch_id',
    ];

    public function company()
{
    return $this->belongsTo(\App\Models\Company::class);
}

}
