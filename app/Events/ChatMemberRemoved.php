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
     * creator was not HR (other HR can still manage an HR-created group) the most senior (EXCOM/GM, HOD, HR, MGR, then rank order; then earliest) remaining member becomes the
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
                    // Verify-4 W2-D: EXCOM (1) and GM (8) first, then HOD (2), HR (3), MGR (4), then other ranks
                    // ascending; no rank last; ties go to the earliest member.
                    $rank = \DB::table('employees')->whereColumn('employees.Admin_Parent_id', 'chat_group_member.user_id')
                        ->selectRaw("MIN(CASE WHEN employees.`rank` REGEXP '^[0-9]+$' AND employees.`rank` > 0 THEN
                            CASE CAST(employees.`rank` AS UNSIGNED) WHEN 1 THEN 0 WHEN 8 THEN 0 WHEN 2 THEN 1 WHEN 3 THEN 2 WHEN 4 THEN 3
                            ELSE 100 + CAST(employees.`rank` AS UNSIGNED) END END)");
                    $heir = \App\Models\GroupChatMember::where('chat_group_id', $groupId)
                        ->where('user_id', '!=', $userId)
                        ->select('chat_group_member.*')->selectSub($rank, 'heir_rank')
                        ->orderByRaw('heir_rank IS NULL')->orderBy('heir_rank')->orderBy('chat_group_member.id')->first();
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
