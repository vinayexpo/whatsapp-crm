<?php

namespace App\Models;

use App\Concerns\HasUuid;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'status',
    ];

    protected function casts(): array
    {
        return ['support_settings' => 'array', 'productivity_settings' => 'array', 'agent_settings' => 'array', 'sales_settings' => 'array'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(ApiConnection::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
