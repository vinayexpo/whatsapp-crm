<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    use BelongsToCompany, HasUuid;

    protected $hidden = ['manage_token'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['manage_token' => 'encrypted', 'reminder_consented_at' => 'datetime', 'confirmed_at' => 'datetime', 'reminder_queued_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
