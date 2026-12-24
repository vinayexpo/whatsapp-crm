<?php

namespace App\Models;

use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SalesQuote extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['payment_link_id', 'payment_url'];

    protected function casts(): array
    {
        return ['total' => 'integer', 'requested_amount' => 'integer', 'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'payment_sent_at' => 'datetime', 'paid_at' => 'datetime'];
    }
}
