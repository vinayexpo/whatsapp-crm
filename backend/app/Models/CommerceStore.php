<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CommerceStore extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['webhook_secret'];

    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'enabled' => 'boolean', 'last_event_at' => 'datetime'];
    }
}
