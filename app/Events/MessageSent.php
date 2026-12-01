<?php
namespace App\Events;

use App\Models\Conversation;
use App\Models\ResortAdmin;
use App\Helpers\StorageHelper;
use App\Http\Controllers\API\ChatBoat\ConversationController;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel; 
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use InteractsWithSockets, SerializesModels;

    public $message;

    public function __construct(Conversation $message)
    {
        $this->message = $message;
    }

    // For individual (private) conversation
    public function broadcastOn()
    {
        if ($this->message->type === 'group') {
            // Group chat on Presence or Private channel
            \Log::info('Broadcast group event triggered with message id: ' . $this->message->id);

            return new PresenceChannel('group.' . $this->message->type_id);
        } else {
            \Log::info('Broadcast individual event triggered with message id: ' . $this->message->id);

            // One-to-one chat: use a private channel
            return new PrivateChannel('chat.' . $this->message->type_id);
        }
    }

    public function broadcastWith()
    {
        // Same shape as a chat view message: attachment is the signed URL (the raw storage path used to go out,
        // which no client can open), plus message_type / attachment_name / file_size and the sender's name.
        $path = $this->message->attachment;
        $meta = $path ? (ConversationController::attachmentMeta($this->message->resort_id, [$path])[$path] ?? []) : [];

        return [
            'id' => $this->message->id,
            'sender_id' => $this->message->sender_id,
            'sender_name' => optional(ResortAdmin::where('resort_id', $this->message->resort_id)->find($this->message->sender_id))->full_name,
            'message' => $this->message->message,
            'type' => $this->message->type,
            'type_id' => $this->message->type_id,
            'attachment' => $path ? StorageHelper::temporaryUrl($path) : $path,
            'message_type' => ConversationController::messageType($path),
            'attachment_name' => $path ? ($meta['name'] ?? basename($path)) : null,
            'file_size' => $meta['size'] ?? null,
            'created_at' => $this->message->created_at->toDateTimeString(),
        ];
    }
}
