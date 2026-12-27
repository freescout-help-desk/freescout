<?php
/**
 * todo: implement caching by saving all options in one cache variable on register_shutdown_function.
 */

namespace App;

use App\Mailbox;
use App\Notifications\BroadcastNotification;
use App\Notifications\WebsiteNotification;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    // Event types
    // Changing ticket status does not fire event
    const EVENT_TYPE_NEW = 1;
    const EVENT_TYPE_ASSIGNED = 2;
    // This event type exists but not used anywhere for now.
    const EVENT_TYPE_UPDATED = 3;
    const EVENT_TYPE_CUSTOMER_REPLIED = 4;
    const EVENT_TYPE_USER_REPLIED = 5;
    const EVENT_TYPE_USER_ADDED_NOTE = 6;
    const EVENT_TYPE_USER_MOVED = 7;

    // Events
    // Notify me when…
    const EVENT_NEW_CONVERSATION = 1;
    const EVENT_CONVERSATION_ASSIGNED_TO_ME = 2;
    const EVENT_CONVERSATION_ASSIGNED = 6;
    const EVENT_FOLLOWED_CONVERSATION_UPDATED = 13;
    
    //const EVENT_MY_TEAM_MENTIONED = 15;
    // Notify me when a customer replies…
    const EVENT_CUSTOMER_REPLIED_TO_UNASSIGNED = 4;
    const EVENT_CUSTOMER_REPLIED_TO_MY = 3;
    const EVENT_CUSTOMER_REPLIED_TO_ASSIGNED = 7;
    // Notify me when another a user replies or adds a note…
    const EVENT_USER_REPLIED_TO_UNASSIGNED = 8;
    const EVENT_USER_REPLIED_TO_MY = 5;
    const EVENT_USER_REPLIED_TO_ASSIGNED = 9;

    // Mediums
    const MEDIUM_EMAIL = 1; // This is also website notifications
    const MEDIUM_BROWSER = 2; // Browser push notification
    const MEDIUM_MOBILE = 3;
    const MEDIUM_MENU = 10; // Notifications menu

    public static $mediums = [
        self::MEDIUM_EMAIL,
        self::MEDIUM_BROWSER,
        self::MEDIUM_MOBILE,
    ];

    public static $default_subscriptions = [
        self::MEDIUM_EMAIL => [
            self::EVENT_CONVERSATION_ASSIGNED_TO_ME,
            self::EVENT_FOLLOWED_CONVERSATION_UPDATED,
            //self::EVENT_MY_TEAM_MENTIONED,
            self::EVENT_CUSTOMER_REPLIED_TO_MY,
            self::EVENT_USER_REPLIED_TO_MY,
        ],
        self::MEDIUM_BROWSER => [
            self::EVENT_CONVERSATION_ASSIGNED_TO_ME,
            self::EVENT_FOLLOWED_CONVERSATION_UPDATED,
            //self::EVENT_MY_TEAM_MENTIONED,
            self::EVENT_CUSTOMER_REPLIED_TO_MY,
            self::EVENT_USER_REPLIED_TO_MY,
        ],
    ];

    /**
     * List of events that occurred.
     */
    public static $occurred_events = [];

    public $timestamps = false;

    /**
     * The attributes that are not mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * Subscribed user.
     */
    public function user()
    {
        return $this->belongsTo('App\User');
    }

    /**
     * Add default subscriptions for user.
     *
     * @param int $user_id
     */
    public static function addDefaultSubscriptions($user_id)
    {
        self::saveFromArray(self::getDefaultSubscriptions(), $user_id);
    }

    public static function getDefaultSubscriptions()
    {
        return Option::get('subscription_defaults', self::$default_subscriptions);
    }

    /**
     * Save subscriptions from passed array.
     *
     * @param array $subscriptions [description]
     *
     * @return [type] [description]
     */
    public static function saveFromArray($new_subscriptions, $user_id)
    {
        $subscriptions = [];

        if (is_array($new_subscriptions)) {
            foreach ($new_subscriptions as $medium => $events) {
                foreach ($events as $event) {
                    $subscriptions[] = [
                        'user_id' => $user_id,
                        'medium'  => $medium,
                        'event'   => $event,
                    ];
                }
            }
        }

        self::where('user_id', $user_id)->delete();
        self::insert($subscriptions);
    }

    /**
     * Check if subscription exists.
     */
    public static function exists(array $params, $subscriptions = null)
    {
        if ($subscriptions) {
            // Look in the passed list
            foreach ($subscriptions as $subscription) {
                foreach ($params as $param_name => $param_value) {
                    if ($subscription->$param_name != $param_value) {
                        continue 2;
                    }
                }

                return true;
            }
        } else {
            // Search in DB
        }

        return false;
    }

    /**
     * Detect users to notify by medium.
     */
    public static function usersToNotify($event_type, $conversation, $threads, $mailbox_user_ids = null)
    {
        $users_to_notify = [];
        $thread = null;

        // Ignore imported conversations when they are created.
        if ($event_type == self::EVENT_TYPE_NEW && $conversation && $conversation->imported) {
            return true;
        }

        if (isset($threads[0])) {
            $thread = $threads[0];
        } elseif (count($threads)) {
            $thread = array_shift(array_values($threads));
        }

        if (!$thread) {
            return $users_to_notify;
        }

        // Ignore imported threads.
        if ($thread->imported) {
            return true;
        }

        // Detect events
        $events = [];

        $prev_thread = null;
        if (!empty($threads[1])) {
            $prev_thread = $threads[1];
        }

        switch ($event_type) {
            case self::EVENT_TYPE_NEW:
            case self::EVENT_TYPE_USER_MOVED:
                $events[] = self::EVENT_NEW_CONVERSATION;
                break;

            case self::EVENT_TYPE_ASSIGNED:
                $events[] = self::EVENT_CONVERSATION_ASSIGNED_TO_ME;
                $events[] = self::EVENT_CONVERSATION_ASSIGNED;
                break;

            case self::EVENT_TYPE_CUSTOMER_REPLIED:
                $events[] = self::EVENT_FOLLOWED_CONVERSATION_UPDATED;
                if (!empty($prev_thread) && $prev_thread->user_id) {
                    $events[] = self::EVENT_CUSTOMER_REPLIED_TO_MY;
                    $events[] = self::EVENT_CUSTOMER_REPLIED_TO_ASSIGNED;
                } else {
                    $events[] = self::EVENT_CUSTOMER_REPLIED_TO_UNASSIGNED;
                }
                break;

            case self::EVENT_TYPE_USER_REPLIED:
            case self::EVENT_TYPE_USER_ADDED_NOTE:
                $events[] = self::EVENT_FOLLOWED_CONVERSATION_UPDATED;
                if (!empty($prev_thread) && $prev_thread->user_id) {
                    $events[] = self::EVENT_USER_REPLIED_TO_MY;
                    $events[] = self::EVENT_USER_REPLIED_TO_ASSIGNED;
                } else {
                    $events[] = self::EVENT_USER_REPLIED_TO_UNASSIGNED;
                }
                break;
        }

        $events = \Eventy::filter('subscription.events_by_type', $events, $event_type, $thread);

        // Check if assigned user changed
        $user_changed = false;
        if (!in_array($event_type, [self::EVENT_TYPE_ASSIGNED, self::EVENT_TYPE_NEW, self::EVENT_TYPE_USER_MOVED])) {
            if ($thread->type == Thread::TYPE_LINEITEM && $thread->action_type == Thread::ACTION_TYPE_USER_CHANGED) {
                $user_changed = true;
            } elseif ($prev_thread) {
                if ($prev_thread->user_id != $thread->user_id) {
                    $user_changed = true;
                }
            } else {
                // Get prev thread
                if ($prev_thread && $prev_thread->user_id != $thread->user_id) {
                    $user_changed = true;
                }
            }
        }
        if ($user_changed) {
            $events[] = self::EVENT_CONVERSATION_ASSIGNED_TO_ME;
            $events[] = self::EVENT_CONVERSATION_ASSIGNED;
            $events[] = self::EVENT_FOLLOWED_CONVERSATION_UPDATED;
        }
        $events = array_unique($events);

        // Detect subscribed users
        if ($mailbox_user_ids === null) {
            $mailbox_user_ids = $conversation->mailbox->userIdsHavingAccess();
        }

        $subscriptions = self::whereIn('user_id', $mailbox_user_ids)
            ->whereIn('event', $events)
            ->get();

        $subscriptions = \Eventy::filter('subscription.subscriptions', $subscriptions, $conversation, $events, $thread);

        // Filter subscribers
        foreach ($subscriptions as $i => $subscription) {
            // Actions on conversation where user must be assignee
            if (in_array($subscription->event, [self::EVENT_CONVERSATION_ASSIGNED_TO_ME, self::EVENT_CUSTOMER_REPLIED_TO_MY, self::EVENT_USER_REPLIED_TO_MY]) 
                && ($conversation->user_id != $subscription->user_id && !\Eventy::filter('subscription.is_user_assignee', false, $subscription, $conversation))
            ) {
                continue;
            }

            // Check if user is following this conversation.
            if ($subscription->event == self::EVENT_FOLLOWED_CONVERSATION_UPDATED 
                && !$conversation->isUserFollowing($subscription->user_id)
            ) {
                continue;
            }

            // Skip if user muted notifications for this mailbox
            //if ($subscription->user->isAdmin()) {

            // Mute notifications for events not related directly to the user.
            if (!in_array($subscription->event, [self::EVENT_CONVERSATION_ASSIGNED_TO_ME, self::EVENT_FOLLOWED_CONVERSATION_UPDATED, self::EVENT_CUSTOMER_REPLIED_TO_MY, self::EVENT_USER_REPLIED_TO_MY])
                && !\Eventy::filter('subscription.is_related_to_user', false, $subscription, $thread)
            ) {
                $mailbox_settings = $conversation->mailbox->getUserSettings($subscription->user_id);

                if (!empty($mailbox_settings->mute)) {
                    continue;
                }
            }
            //}
            
            // https://github.com/freescout-helpdesk/freescout/issues/3843#issuecomment-1974811457
            // Users who can see only assigned conversations are notified
            // only if they are assignees (unless hook allows it).
            if ($conversation->user_id != $subscription->user_id
                && $subscription->user->canSeeOnlyAssignedConversations()
                && !\Eventy::filter('subscription.is_only_assigned_user_allowed', false, $subscription, $conversation)
            ) {
                continue;
            }

            if (\Eventy::filter('subscription.filter_out', false, $subscription, $thread)) {
                continue;
            }

            $users_to_notify[$subscription->medium][] = $subscription->user;
            $users_to_notify[$subscription->medium] = array_unique($users_to_notify[$subscription->medium]);
        }

        // Add menu notifications, for example.
        $users_to_notify = \Eventy::filter('subscription.users_to_notify', $users_to_notify, $event_type, $events, $thread);

        return $users_to_notify;
    }

    /**
     * Process events which occurred.
     */
    public static function processEvents()
    {
        $notify = [];

        $delay = now()->addSeconds(Conversation::UNDO_TIMOUT);

        // Collect into notify array information about all users who need to be notified
        foreach (self::$occurred_events as $event) {
            // Get mailbox users ids (from previous $notify record).
            /*$mailbox_user_ids = null;
            foreach (self::$mediums as $medium) {
                if (!empty($notify[$medium])) {
                    foreach ($notify[$medium] as $conversation_id => $notify_row) {
                        if ($notify_row['conversation']->mailbox_id == $event['conversation']->mailbox_id) {
                            $mailbox_user_ids = $notify_row['mailbox_user_ids'];
                            break 2;
                        }
                    }
                }
            }
            if ($mailbox_user_ids === null) {
                $mailbox_user_ids = $event['conversation']->mailbox->userIdsHavingAccess();
            }*/
            $mailbox_user_ids = $event['conversation']->mailbox->userIdsHavingAccess();

            // When conversation is moved to another mailbox
            // notify only users NOT having access to the original mailbox.
            // https://github.com/freescout-help-desk/freescout/issues/5580
            if ($event['event_type'] == self::EVENT_TYPE_USER_MOVED && !empty($event['extra_data']['from_mailbox'])) {
                $original_mailbox_user_ids = $event['extra_data']['from_mailbox']->userIdsHavingAccess();
                $mailbox_user_ids = array_diff($mailbox_user_ids, $original_mailbox_user_ids);
            }

            // Get users and threads from previous results to avoid repeated SQL queries.
            $users = [];
            $threads = [];
            foreach (self::$mediums as $medium) {
                // Some mediums may have no recipients, for example when users disabled email notifications.
                if (!empty($notify[$medium][$event['conversation']->id])) {
                    $users[$medium] = $notify[$medium][$event['conversation']->id]['users'];
                    $threads = $notify[$medium][$event['conversation']->id]['threads'];
                }
            }
            if (!count($threads)) {
                $threads = $event['conversation']->getThreads();
            }

            $users_to_notify = self::usersToNotify($event['event_type'], $event['conversation'], $threads, $mailbox_user_ids);

            if (!$users_to_notify || !is_array($users_to_notify)) {
                continue;
            }

            foreach ($users_to_notify as $medium => $medium_users_to_notify) {

                // Remove current user from recipients if action caused by current user
                foreach ($medium_users_to_notify as $i => $user) {
                    if ($user->id == $event['caused_by_user_id']) {
                        unset($medium_users_to_notify[$i]);
                    }
                }

                if (count($medium_users_to_notify)) {
                    $notify[$medium][$event['conversation']->id] = [
                        // Users subarray contains all users who need to receive notification
                        // for all events for the media.
                        'users'            => array_unique(array_merge($users[$medium] ?? [], $medium_users_to_notify)),
                        'conversation'     => $event['conversation'],
                        'threads'          => $threads,
                        //'mailbox_user_ids' => $mailbox_user_ids,
                    ];
                }
            }
        }

        // - Email notification (better to create them first)
        if (!empty($notify[self::MEDIUM_EMAIL])) {
            foreach ($notify[self::MEDIUM_EMAIL] as $conversation_id => $notify_info) {
                \App\Jobs\SendNotificationToUsers::dispatch($notify_info['users'], $notify_info['conversation'], $notify_info['threads'])
                    ->delay($delay)
                    ->onQueue('emails');
            }
        }

        // - Menu notification (uses same medium as for Email, if email notifications are disabled - use Browser notificaitons)
        if (!empty($notify[self::MEDIUM_EMAIL]) 
            || !empty($notify[self::MEDIUM_BROWSER])
            || !empty($notify[self::MEDIUM_MENU])
        ) {
            // https://github.com/freescout-help-desk/freescout/issues/5491
            $notify_menu = [];
            if (!empty($notify[self::MEDIUM_EMAIL])) {
                $notify_menu = $notify[self::MEDIUM_EMAIL] ?? [];
            }
            // Merge users per conversation, otherwise menu-only recipients
            // are dropped when someone else gets an email or browser notification.
            // https://github.com/freescout-help-desk/freescout/issues/5758
            foreach ([self::MEDIUM_BROWSER, self::MEDIUM_MENU] as $medium) {
                foreach ($notify[$medium] ?? [] as $conversation_id => $notify_info) {
                    if (empty($notify_menu[$conversation_id])) {
                        $notify_menu[$conversation_id] = $notify_info;
                    } else {
                        $notify_menu[$conversation_id]['users'] = collect($notify_menu[$conversation_id]['users'])
                            ->merge($notify_info['users'])->unique('id')->values()->all();
                    }
                }
            }
            //$notify_menu = $notify_menu + ($notify[self::MEDIUM_MENU] ?? []);

            foreach ($notify_menu as $notify_info) {
                $website_notification = new WebsiteNotification($notify_info['conversation'], self::chooseThread($notify_info['threads']));
                $website_notification->delay($delay);

                \Notification::send($notify_info['users'], $website_notification);
            }
        }

        // Send broadcast notifications:
        // - Browser push notification
        $broadcasts = [];
        foreach ([self::MEDIUM_EMAIL, self::MEDIUM_BROWSER] as $medium) {
            if (empty($notify[$medium])) {
                continue;
            }
            foreach ($notify[$medium] as $notify_info) {
                $thread_id = self::chooseThread($notify_info['threads'])->id;

                foreach ($notify_info['users'] as $user) {
                    $broadcast_id = $thread_id.'_'.$user->id;
                    $mediums = [$medium];
                    if (!empty($broadcasts[$broadcast_id]['mediums'])) {
                        $mediums = array_unique(array_merge($mediums, $broadcasts[$broadcast_id]['mediums']));
                    }
                    $broadcasts[$broadcast_id] = [
                        'user'         => $user,
                        'conversation' => $notify_info['conversation'],
                        'threads'      => $notify_info['threads'],
                        'mediums'      => $mediums,
                    ];
                }
            }
        }
        // \Notification::sendNow($notify_info['users'], new BroadcastNotification($notify_info['conversation'], $notify_info['threads'][0]));
        foreach ($broadcasts as $broadcast_id => $to_broadcast) {
            $broadcast_notification = new BroadcastNotification($to_broadcast['conversation'], self::chooseThread($to_broadcast['threads']), $to_broadcast['mediums']);
            $broadcast_notification->delay($delay);
            $to_broadcast['user']->notify($broadcast_notification);
        }

        // - Mobile
        \Eventy::action('subscription.process_events', $notify);

        self::$occurred_events = [];
    }

    /**
     * Get fist meaningful thread for the notification.
     */
    public static function chooseThread($threads)
    {
        //$last_meaningful_thread = null;

        $actions_types = [
            Thread::ACTION_TYPE_USER_CHANGED,
        ];
        // First thread is the newest.
        foreach ($threads as $thread) {
            if ($thread->type == Thread::TYPE_LINEITEM && !in_array($thread->action_type, $actions_types)) {
                continue;
            } else {
                // if (!$last_meaningful_thread) {
                //     $last_meaningful_thread = $thread;
                // }

                // // Make sure that user is not Deleted to filter out automatic messages.
                // if (($thread->isUserMessage() || $thread->isNote()) && $thread->created_by_user && $thread->created_by_user->isDeleted()) {
                //     continue;
                // }
                return $thread;
            }
        }
        //return $last_meaningful_thread ?? $threads[0];
        return $threads[0];
    }

    /**
     * Remember event type to process in ProcessSubscriptionEvents middleware on terminate.
     */
    public static function registerEvent($event_type, $conversation, $caused_by_user_id, $extra_data = [], $process_now = false)
    {
        self::$occurred_events[] = [
            'event_type'        => $event_type,
            'conversation'      => $conversation,
            'caused_by_user_id' => $caused_by_user_id,
            'extra_data'        => $extra_data,
        ];

        // Automatically add EVENT_TYPE_UPDATED
        if (!in_array($event_type, [self::EVENT_TYPE_UPDATED, self::EVENT_TYPE_NEW])) {
            self::$occurred_events[] = [
                'event_type'        => self::EVENT_TYPE_UPDATED,
                'conversation'      => $conversation,
                'caused_by_user_id' => $caused_by_user_id,
                'extra_data'        => $extra_data,
            ];
        }
        if ($process_now) {
            self::processEvents();
        }
    }
}
