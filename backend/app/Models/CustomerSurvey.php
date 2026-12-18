<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CustomerSurvey extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['score' => 'integer', 'answered_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
