<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockTakeUnmatched extends Model
{
    use \App\Concerns\BelongsToBranch;

    protected $table = 'stock_take_unmatched';
    protected $guarded = [];
    protected $casts = ['quantity' => 'float'];
}
