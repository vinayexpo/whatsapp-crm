<?php

namespace App\Models;

use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'interactive_flow', 'conversation_id', 'direction', 'text', 'status', 'external_message_id',
        'attachment_url', 'attachment_type', 'attachment_name', 'sent_at', 'buttons', 'interactive_reply_id', 'origin',
        'location_lat', 'location_lng', 'interactive_style', 'list_button_label', 'reply_routing',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'buttons' => 'array',
            'reply_routing' => 'array',
            'interactive_flow' => 'array',
            'location_lat' => 'decimal:7',
            'location_lng' => 'decimal:7',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
