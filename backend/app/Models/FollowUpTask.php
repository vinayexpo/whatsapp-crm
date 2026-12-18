<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class FollowUpTask extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
