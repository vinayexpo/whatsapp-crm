<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class BookingService extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['api_secret'];

    protected function casts(): array
    {
        return ['api_secret' => 'encrypted', 'hours' => 'array', 'holidays' => 'array', 'active' => 'boolean'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
