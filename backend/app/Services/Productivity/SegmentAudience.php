<?php

namespace App\Services\Productivity;

use App\Models\Contact;
use App\Models\CustomerSegment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

class SegmentAudience
{
    public function query(CustomerSegment $segment): Builder
    {
        $q = Contact::where('company_id', $segment->company_id);
        foreach ($segment->rules as $r) {
            $v = $r['value'];
            switch ($r['field']) {
                case 'channel':$q->where('channel', $v);
                    break;
                case 'tag':$q->whereHas('tags', fn ($t) => $t->where('company_id', $segment->company_id)->where('name', $v));
                    break;
                case 'location':$q->where('location', $v);
                    break;
                case 'pipelineStage':$q->where('pipeline_stage_id', $v);
                    break;
                case 'inactiveDays':$q->where(fn ($t) => $t->where('last_interaction_at', '<=', now()->subDays((int) $v))->orWhere(fn ($n) => $n->whereNull('last_interaction_at')->where('created_at', '<=', now()->subDays((int) $v))));
                    break;
                case 'hasPurchased':$orders = Order::where('company_id', $segment->company_id)->where('payment_status', 'paid')->whereNotNull('contact_id')->select('contact_id');
                    $v === 'yes' ? $q->whereIn('id', $orders) : $q->whereNotIn('id', $orders);
                    break;
                case 'preferredLanguage':
                    $q->where('preferred_language', $v);
                    break;
                case 'consented':$q->whereNotNull('marketing_consented_at')->whereNull('marketing_opted_out_at');
                    break;
            }
        }

        return $q;
    }
}
