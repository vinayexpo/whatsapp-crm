<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaidAdOperation extends Model
{
    use BelongsToCompany, HasUuid;

    protected $fillable = ['company_id', 'paid_ad_account_id', 'kind', 'name', 'state', 'request_key', 'request_hash', 'remote_id', 'specification', 'result', 'error'];

    protected $hidden = ['request_hash', 'company_id', 'paid_ad_account_id'];

    protected function casts(): array
    {
        return ['specification' => 'array', 'result' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaidAdAccount::class, 'paid_ad_account_id');
    }
}
