<?php
/**
 * Thread opened by customer in conversation.
 */
namespace App\Events;

use App\Thread;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class RealtimeConvThreadOpened implements ShouldBroadcastNow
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
     * Dispatch event when a published thread has opened_at set.
     *
     * @param Thread $thread
     */
    public static function dispatchSelf($thread)
    {
        if ($thread->state != Thread::STATE_PUBLISHED || empty($thread->opened_at)) {
            return;
        }

        $notification_data = [
            'thread_id'       => $thread->id,
            'conversation_id' => $thread->conversation_id,
        ];

        event(new \App\Events\RealtimeConvThreadOpened($notification_data));
    }

    /**
     * Validate, authorize, and enrich the broadcast payload for the current user.
     *
     * @param object $payload
     *
     * @return object|array
     */
    public static function processPayload($payload)
    {
        $user = auth()->user();

        if (!$user) {
            return [];
        }

        if (empty($payload->thread_id) || empty($payload->conversation_id)) {
            return [];
        }

        $thread = Thread::find($payload->thread_id);

        if (!$thread || $thread->state != Thread::STATE_PUBLISHED || empty($thread->opened_at)) {
            return [];
        }

        if ((int)$thread->conversation_id !== (int)$payload->conversation_id) {
            return [];
        }

        $conversation = $thread->conversation;

        if (!$conversation) {
            return [];
        }

        if (!$user->can('view', $conversation)) {
            return [];
        }

        $payload->thread_opened_html = \View::make('conversations/partials/thread_opened', [
            'thread' => $thread,
        ])->render();

        return $payload;
    }
}

