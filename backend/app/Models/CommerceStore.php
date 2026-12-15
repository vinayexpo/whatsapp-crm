<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CommerceStore extends Model
{
    use BelongsToCompany, HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['webhook_secret', 'credentials', 'sync_cursor'];

    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'credentials' => 'encrypted:array', 'sync_cursor' => 'array', 'catalog_sync_enabled' => 'boolean', 'catalog_synced_at' => 'datetime', 'enabled' => 'boolean', 'last_event_at' => 'datetime'];
    }
}
