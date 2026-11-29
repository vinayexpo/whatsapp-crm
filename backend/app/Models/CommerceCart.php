<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CommerceCart extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['items' => 'array', 'total' => 'integer', 'activity_at' => 'datetime', 'consented_at' => 'datetime', 'opted_out_at' => 'datetime', 'converted_at' => 'datetime'];
    }
}
