<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class DripSequence extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['steps' => 'array'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
