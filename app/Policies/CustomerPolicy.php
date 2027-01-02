<?php

namespace App\Policies;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class CustomerPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view the model.
     *
     * @param \App\User $user
     * @param \App\User $model
     *
     * @return mixed
     */
    public function view(User $user, Customer $customer)
    {
        if (!$customer) {
            return false;
        }
        
        $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();

        if ($limited_visibility) {
            $mailbox_ids = $user->mailboxesIdsCanView();
            
            $accesible = Conversation::where('customer_id', $customer->id)
                ->whereIn('conversations.mailbox_id', $mailbox_ids)
                ->exists();

            if (!$accesible) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether the user has access to all conversations and messages of the customer.
     * Always true for admins and if customer visibility is not limited.
     * Archived mailboxes are not taken into account.
     *
     * @param \App\User     $user
     * @param \App\Customer $customer
     *
     * @return bool
     */
    public function access_conversations(User $user, Customer $customer)
    {
        if (!config('app.limit_user_customer_visibility') || $user->isAdmin()) {
            return true;
        }

        $archived_ids = Mailbox::all()->filter(function ($mailbox) {
            return $mailbox->isArchived();
        })->pluck('id')->toArray();

        // Archived mailboxes do not block access.
        $allowed_ids = array_merge($user->mailboxesIdsCanView(), $archived_ids);

        // Two separate queries, so that each of them can use its indexes:
        // conversations of the customer and conversations in which the customer takes part.
        $queries = [
            Conversation::where('customer_id', $customer->id),
            Conversation::whereIn('id', Thread::select('conversation_id')
                ->where('customer_id', $customer->id)
                ->orWhere('created_by_customer_id', $customer->id))
                // Conversations of the customer are checked by the first query.
                ->where(function ($query) use ($customer) {
                    $query->whereNull('customer_id')
                        ->orWhere('customer_id', '!=', $customer->id);
                }),
        ];

        foreach ($queries as $query) {
            if ((clone $query)->whereNotIn('mailbox_id', $allowed_ids)->exists()) {
                return false;
            }
        }

        if (!$user->canSeeOnlyAssignedConversations()) {
            return true;
        }

        // Conversations created by the user are always accessible. The assignee has to be
        // checked in PHP, as modules can change it via conversation.is_user_assignee filter.
        foreach ($queries as $query) {
            $all_assigned = $query->whereNotIn('mailbox_id', $archived_ids)
                ->where(function ($query) use ($user) {
                    $query->whereNull('created_by_user_id')
                        ->orWhere('created_by_user_id', '!=', $user->id);
                })
                // chunkById() returns false if the callback has returned false.
                ->chunkById(100, function ($conversations) use ($user) {
                    foreach ($conversations as $conversation) {
                        if (!$user->checkIsOnlyAssignedCondition($conversation)) {
                            return false;
                        }
                    }
                });

            if (!$all_assigned) {
                return false;
            }
        }

        return true;
    }
}
