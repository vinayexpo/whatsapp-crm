<?php

namespace App\Services\Productivity;

use App\Models\Contact;
use App\Models\FollowUpTask;
use App\Models\User;
use App\Services\Notifications\NotificationDispatchService;
use Illuminate\Support\Facades\DB;

class FollowUps
{
    public function overdue(): void
    {
        FollowUpTask::where('status', 'open')->whereNull('notified_at')->where('due_at', '<=', now())->eachById(function ($t) {
            DB::transaction(function () use ($t) {
                $t = FollowUpTask::whereKey($t->id)->lockForUpdate()->first();
                if (! $t || $t->notified_at || $t->status !== 'open') {
                    return;
                }
                $u = User::where('company_id', $t->company_id)->whereKey($t->owner_id)->where('status', 'active')->first();
                if ($u) {
                    app(NotificationDispatchService::class)->notify($u, 'automation_triggered', 'Follow-up overdue', $t->title, ['taskId' => $t->uuid, 'contactId' => Contact::find($t->contact_id)?->uuid]);
                }
                $t->notified_at = now();
                $t->save();
            });
        });
    }
}
