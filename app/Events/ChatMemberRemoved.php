<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Verify-3 L2: a member was taken out of a chat group (removed by its admin, or cut off as a leaver). Pushed on the
 * member's OWN private inbox channel (chat.{resort_admin id}) so an open tab unsubscribes from group.{id} at once —
 * Pusher only checks membership when the tab subscribes, so without this it kept receiving the group's messages.
 */
class ChatMemberRemoved implements ShouldBroadcastNow
{
    public function __construct(public int $userId, public int $groupId)
    {
    }

    public function broadcastOn()
    {
        return new PrivateChannel('chat.' . $this->userId);
    }

    public function broadcastWith()
    {
        return ['type' => 'group', 'type_id' => $this->groupId, 'status' => 'removed'];
    }

    /**
     * Employee::cutOffLeaver: soft-removes a leaver (resort_admins id) from every chat group and tells their open tabs.
     * A group the leaver created loses its only manager (Common::isChatGroupAdmin keys on created_by); when the
     * creator was not HR (other HR can still manage an HR-created group) the earliest remaining member becomes the
     * group's creator/admin. A group with nobody left is left as is.
     */
    public static function removeFromAllGroups(int $userId, bool $leaverIsHr): void
    {
        $groupIds = \App\Models\GroupChatMember::where('user_id', $userId)->pluck('chat_group_id')->all();
        if (!$groupIds) {
            return;
        }
        \DB::transaction(function () use ($userId, $groupIds, $leaverIsHr) {
            if (!$leaverIsHr) {
                $owned = \App\Models\GroupChat::whereIn('id', $groupIds)->where('created_by', $userId)->pluck('id');
                foreach ($owned as $groupId) {
                    $heir = \App\Models\GroupChatMember::where('chat_group_id', $groupId)
                        ->where('user_id', '!=', $userId)->orderBy('id')->first();
                    if ($heir) {
                        // Query-builder updates: the GroupChat saving hook would stamp modified_by from the session user.
                        \App\Models\GroupChat::whereKey($groupId)->update(['created_by' => $heir->user_id]);
                        \App\Models\GroupChatMember::whereKey($heir->id)->update(['role' => 'admin']);
                    }
                }
            }
            \App\Models\GroupChatMember::where('user_id', $userId)->delete();
        });
        self::notify($userId, $groupIds);
    }

    /** Fire-and-forget: a broadcast failure (Pusher down) must never undo the removal. */
    public static function notify(int $userId, array $groupIds): void
    {
        foreach (array_unique(array_map('intval', $groupIds)) as $groupId) {
            try {
                event(new self($userId, $groupId)); // ShouldBroadcastNow: the dispatcher broadcasts it at once
            } catch (\Throwable $e) {
                \Log::warning("ChatMemberRemoved broadcast failed (user {$userId}, group {$groupId}): " . $e->getMessage());
            }
        }
    }
}
