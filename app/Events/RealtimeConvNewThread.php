<?php
/**
 * New thread created in conversation.
 */
namespace App\Events;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeConvNewThread implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * The notification data.
     *
     * @var array
     */
    public $data = [];

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel|array
     */
    public function broadcastOn()
    {
        return new \Illuminate\Broadcasting\Channel($this->channelName());
    }

    /**
     * Get the data to broadcast.
     *
     * @return array
     */
    public function broadcastWith()
    {
        return $this->data;
    }

    /**
     * Get the broadcast channel name for the event.
     *
     * @return string
     */
    protected function channelName()
    {
        if (!empty($this->data['conversation_id'])) {
            return 'conv.'.$this->data['conversation_id'];
        } else {
            return 'conv.0';
        }
    }

    /**
     * Helper funciton.
     */
    public static function dispatchSelf($thread)
    {
        if ($thread->state != Thread::STATE_PUBLISHED) {
            return;
        }
        $notification_data = [
            'thread_id'       => $thread->id,
            'conversation_id' => $thread->conversation_id,
            // conversation is prefetched in ThreadObserver.
            'mailbox_id'      => $thread->conversation->mailbox_id,
            //'user_id'         => $thread->created_by_user_id,
        ];
        event(new \App\Events\RealtimeConvNewThread($notification_data));
    }

    public static function processPayload($payload)
    {
        $user = auth()->user();

        if (!$user) {
            return [];
        }

        $thread = Thread::find($payload->thread_id);

        // Check if user can listen to this event.
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-w668-wq26-6c94
        if (!$thread) {
            return [];
        }

        $conversation = $thread->conversation;

        if (!$conversation) {
            return [];
        }

        if (!$user->can('view', $conversation)) {
            return [];
        }

        // Add thread html to the payload.
        $template_data = [
            'conversation' => $conversation,
            'mailbox'      => $conversation->mailbox,
            'threads'      => [$thread],
        ];

        $payload->thread_html = \View::make('conversations/partials/threads')->with($template_data)->render();
        $payload->conversation_user_id = $conversation->user_id;
        $payload->conversation_status = $conversation->status;
        $payload->conversation_status_class = Conversation::$status_classes[$conversation->status];
        $payload->conversation_status_icon = Conversation::$status_icons[$conversation->status];

        // Audio notification for chats: customer messages only.
        if ($conversation->isChat() && $thread->type == Thread::TYPE_CUSTOMER) {
            $payload->audio = [
                'thread_id' => $thread->id,
            ];
        }

        return $payload;
    }
}
