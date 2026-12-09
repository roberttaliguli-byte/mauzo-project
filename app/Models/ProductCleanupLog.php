<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductCleanupLog extends Model
{
    use \App\Concerns\BelongsToBranch;

    protected $guarded = [];
    protected $casts = ['criteria' => 'array', 'products' => 'array'];
}
