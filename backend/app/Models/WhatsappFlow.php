<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Database\Factories\WhatsappFlowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappFlow extends Model
{
    /** @use HasFactory<WhatsappFlowFactory> */
    use BelongsToCompany, HasFactory, HasUuid;

    protected $fillable = [
        'definition', 'api_connection_id', 'meta_flow_id', 'name', 'status', 'categories', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'definition' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function apiConnection(): BelongsTo
    {
        return $this->belongsTo(ApiConnection::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
