<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaLeadReceipt extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['lead_details'];

    protected function casts(): array
    {
        return ['lead_details' => 'encrypted:array'];
    }
}
