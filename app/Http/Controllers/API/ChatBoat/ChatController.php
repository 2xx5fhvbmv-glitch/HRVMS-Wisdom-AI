<?php

namespace App\Http\Controllers\API\ChatBoat;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Auth;
use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\Conversation;
use Carbon\Carbon;
use App\Models\GroupChat;
use App\Models\GroupChatMember;
use App\Models\ChatMessageRead;
use Validator;
use Illuminate\Support\Facades\DB;

class ChatController extends Controller
{
     protected $resort;
    public function __construct()
    {
        // Mobile hits these routes on the Passport-token 'api' guard, the
        // web portal on the session 'resort-admin' guard — both providers
        // resolve to the same resort_admins table (config/auth.php), so
        // this is genuinely one identity, one set of conversations, just
        // reached two ways (Chat Module spec §1/§8: same login, same chat
        // identity on both platforms).
        $this->resort = Auth::guard('api')->user() ?: Auth::guard('resort-admin')->user();
    }

// In this controller, we are using the ResortAdmin table's ID, not the Employee table's ID,
// for sender_id and type_id (receiver_id) in the Conversation table.
// Therefore, we are using the ResortAdmin table's ID to retrieve the employee details.

     /** Receipts of the chat list's last messages, loaded once by index(). */
     private $lastReceipts;

     public function index(Request $request){
     
          $resort = $this->resort;

         // Only the caller's own one-to-one conversations. This used to collect every sender/receiver id in the resort
         // (group ids too), so the list showed people the caller never talked to — with a last message taken from
         // their private chats with someone else.
         $mine = Conversation::where('resort_id', $resort->resort_id)
               ->where('type', 'individual')
               ->where(fn ($q) => $q->where('sender_id', $resort->id)->orWhere('type_id', $resort->id));
          $chatHaveEmpIds = array_merge(
               (clone $mine)->where('sender_id', $resort->id)->distinct()->pluck('type_id')->all(),
               (clone $mine)->where('type_id', $resort->id)->distinct()->pluck('sender_id')->all()
          );
              $chatWithEmp = ResortAdmin::where('resort_id', $resort->resort_id)
                         ->where('id', '!=', $resort->id)
                         ->whereIn('id', $chatHaveEmpIds)
                         ->with(['GetEmployee' => function ($query) {
                              $query->where('status', 'Active');
                         }])
                         ->get();

              // Same one-query-per-row picture lookup already fixed on the
              // employee-list pickers — this is the conversation list itself,
              // loaded on every panel open, so it pays the same N+1 cost.
              $pictures = Common::getResortUserPicturesBatch($chatWithEmp->pluck('id')->all());

              // Module 15 L4: last message and unread count for every person in one grouped query each (was 3 per row).
              $lastIdByPartner = (clone $mine)
                         ->selectRaw('CASE WHEN sender_id = ? THEN type_id ELSE sender_id END AS partner, MAX(id) AS mid', [$resort->id])
                         ->groupBy('partner')->pluck('mid', 'partner');
              $unreadByPartner = ChatMessageRead::where('chat_message_read.user_id', $resort->id)
                         ->where('chat_message_read.status', 'Unread')
                         ->join('conversation as c', 'c.id', '=', 'chat_message_read.conversation_id')
                         ->whereNull('c.deleted_at')
                         ->where('c.resort_id', $resort->resort_id)->where('c.type', 'individual')->where('c.type_id', $resort->id)
                         ->groupBy('c.sender_id')->selectRaw('c.sender_id, COUNT(*) AS n')->pluck('n', 'c.sender_id');

              $chatWithEmp = $chatWithEmp
                         ->map(function ($ResortAdmin) use ($pictures, $lastIdByPartner, $unreadByPartner) {
                              $unreadCount = (int) ($unreadByPartner[$ResortAdmin->id] ?? 0);
                              // last_msg / last_message_time / last_message are filled below, once the
                              // last messages of every chat (people and groups) are loaded in one query.
                              return [
                                   '_mid' => $lastIdByPartner[$ResortAdmin->id] ?? 0,
                                   'id' => $ResortAdmin->id,
                                   'name' => $ResortAdmin->first_name . ' ' . $ResortAdmin->last_name,
                                   'last_seen' => $ResortAdmin->updated_at,
                                   'last_seen_at' => $ResortAdmin->last_seen_at ? Carbon::parse($ResortAdmin->last_seen_at)->toIso8601String() : null,
                                   'profile' => $pictures[$ResortAdmin->id] ?? Common::getResortUserPicture($ResortAdmin->id),
                                   'gender' => $ResortAdmin->gender,
                                   'unread_count' => $unreadCount,
                                   'type' => 'individual',
                              ];
                         });


               $groups = GroupChat::where('resort_id', $resort->resort_id)
                      ->join('chat_group_member', 'chat_group_member.chat_group_id', '=', 'chat_group.id')
                      ->where('chat_group_member.user_id', $resort->id)
                      ->whereNull('chat_group_member.deleted_at') // a removed member no longer sees the group or its messages
                      ->select('chat_group.*')
                      ->distinct()
                      ->get();
               $creators = ResortAdmin::where('resort_id', $resort->resort_id)
                      ->whereIn('id', $groups->pluck('created_by')->filter()->unique())
                      ->get()->keyBy('id');
               // Module 15 L4 + H3: one grouped query each; the last message is the newest since the caller joined.
               $lastIdByGroup = Conversation::where('conversation.resort_id', $resort->resort_id)
                      ->where('conversation.type', 'group')
                      ->join('chat_group_member as m', fn ($j) => $j->on('m.chat_group_id', '=', 'conversation.type_id')
                           ->where('m.user_id', $resort->id)->whereNull('m.deleted_at'))
                      ->whereColumn('conversation.created_at', '>=', 'm.joined_at')
                      ->groupBy('conversation.type_id')
                      ->selectRaw('conversation.type_id, MAX(conversation.id) AS mid')->pluck('mid', 'conversation.type_id');
               $unreadByGroup = ChatMessageRead::where('chat_message_read.user_id', $resort->id)
                      ->where('chat_message_read.status', 'Unread')
                      ->join('conversation as c', 'c.id', '=', 'chat_message_read.conversation_id')
                      ->whereNull('c.deleted_at')
                      ->where('c.resort_id', $resort->resort_id)->where('c.type', 'group')->where('c.sender_id', '!=', $resort->id)
                      ->whereIn('c.type_id', $groups->pluck('id'))
                      ->groupBy('c.type_id')->selectRaw('c.type_id, COUNT(*) AS n')->pluck('n', 'c.type_id');
               $lastMessages = Conversation::whereIn('id', $lastIdByPartner->values()->merge($lastIdByGroup->values())->all())->get()->keyBy('id');
               // Receipts of every last message in one query (lastMessagePayload used to run one per row).
               $this->lastReceipts = ChatMessageRead::whereIn('conversation_id', $lastMessages->keys())->get(['conversation_id', 'status', 'delivered_at'])->groupBy('conversation_id');
               $chatWithEmp = $chatWithEmp->map(function ($row) use ($resort, $lastMessages) {
                      $m = $lastMessages[$row['_mid']] ?? null;
                      $row['last_message'] = $this->lastMessagePayload($m, $resort);
                      $row['last_msg'] = $this->lastMessagePreview($row['last_message']);
                      $row['last_message_time'] = optional($m)->created_at;
                      unset($row['_mid']);
                      return $row;
               });
               $chatInGroups = $groups
                      ->map(function ($group) use ($resort, $creators, $lastMessages, $lastIdByGroup, $unreadByGroup) {
                               $lastMessage = $lastMessages[$lastIdByGroup[$group->id] ?? 0] ?? null;
                               $unreadCount = (int) ($unreadByGroup[$group->id] ?? 0);

                              $last = $this->lastMessagePayload($lastMessage, $resort);
                              return [
                                   'id' => $group->id,
                                   'name' => $group->name,
                                   'last_seen' => $group->updated_at,
                                   'profile' => $group->profile_picture ? \App\Helpers\StorageHelper::temporaryUrl($group->profile_picture) : null,
                                   'last_msg' => $this->lastMessagePreview($last),
                                   'last_message_time' => optional($lastMessage)->created_at,
                                   'last_message' => $last,
                                   'unread_count' => $unreadCount,
                                   'type' => 'group',
                                   'created_at' => optional($group->created_at)->toIso8601String(),
                                   'created_by' => $group->created_by ? (int) $group->created_by : null,
                                   'created_by_name' => optional($creators->get($group->created_by))->full_name,
                              ];
                      });

               // Was returned in whatever order the underlying ResortAdmin/
               // GroupChat queries happened to return (registration order),
               // completely unrelated to which conversation most recently
               // received a message — the newest message never bumped its
               // thread to the top. Sort by last_message_time descending;
               // conversations with no messages yet sink to the bottom
               // instead of being scattered in with active ones.
               $chats = $chatWithEmp->toBase()->merge($chatInGroups)
                    ->sortByDesc(function ($chat) {
                         return $chat['last_message_time'] ?? '0000-00-00 00:00:00';
                    })
                    ->values();

               return response()->json([
                    'success' => true,
                    'chats' => $chats,
               ]);
     }

     /**
      * Structured last message for the room list. read_status is only for my own message (null otherwise):
      * sent | delivered | read from the per-recipient chat_message_read rows, same rule as the message thread.
      */
     private function lastMessagePayload($m, $resort)
     {
          if (!$m) {
               return null;
          }
          $name = $m->attachment
               ? (ConversationController::attachmentMeta($resort->resort_id, [$m->attachment])[$m->attachment]['name'] ?? basename($m->attachment))
               : null;
          $mine = (int) $m->sender_id === (int) $resort->id;
          return [
               'id' => $m->id,
               'text' => $m->message,
               'message_type' => ConversationController::messageType($m->attachment),
               'attachment_name' => $name,
               'sender_id' => (int) $m->sender_id,
               'created_at' => optional($m->created_at)->toIso8601String(),
               'read_status' => $mine
                    ? ConversationController::receiptStatus($this->lastReceipts->get($m->id, collect()))['read_status']
                    : null,
          ];
     }

     /** last_msg string: the text, or for an attachment-only message 'Photo' / the file name (was null). */
     private function lastMessagePreview($last)
     {
          if (!$last) {
               return null;
          }
          if ($last['text'] !== null && $last['text'] !== '') {
               return $last['text'];
          }
          return $last['message_type'] === 'image' ? 'Photo' : ($last['attachment_name'] ?? null);
     }

// Here we are geting Employee list for new chat but here also used id is resortAdmin table's id
     // not employee table's id
     public function newChat(Request $request){
          $resort = $this->resort;

          // One-to-one chat is unrestricted for every user regardless of
          // department, position, rank, or reporting line (Chat Module spec
          // §2/§14) — department scoping only applies to group creation.
          // Module 15 M1 (rule 6): only people still working here can be picked.
          $employees = Employee::where('resort_id', $resort->resort_id)->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES);

               $employees->with('resortAdmin',function($query) use ($resort) {
                    $query->where('id','!=' ,$resort->id);
               });

          if ($request->has('search') && $request->search != '') {
               $searchTerm = $request->search;
               $employees->where(function ($query) use ($searchTerm) {
                    $query->where('id', 'LIKE', "%{$searchTerm}%")
                         ->orWhere('Emp_id', 'LIKE', "%{$searchTerm}%")
                         ->orWhereHas('resortAdmin', function ($adminQuery) use ($searchTerm) {
                         $adminQuery->where('first_name', 'LIKE', "%{$searchTerm}%")
                              ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                              ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$searchTerm}%"])
                              ->orWhere('email', 'LIKE', "%{$searchTerm}%");
                         });
                    });
          }

          $employees = $employees->get();

          // getResortUserPicture() runs one query per call — on a resort
          // with hundreds of employees this was one query per row (the
          // reported 3-4s load), all to build a picture URL. Batch-resolve
          // every picture in a single query instead, same pattern already
          // used elsewhere via getResortUserPicturesBatch().
          $adminIds = $employees->pluck('resortAdmin.id')->filter()->values()->all();
          $pictures = Common::getResortUserPicturesBatch($adminIds);

          $datas = [];
          foreach ($employees as $employee) {
               if($employee->resortAdmin != null ){
                    $datas[] = [
                         'id' => $employee->resortAdmin->id,
                         'name' => $employee->resortAdmin->full_name,
                         'profile' => $pictures[$employee->resortAdmin->id] ?? Common::getResortUserPicture($employee->resortAdmin->id),
                         'gender' => $employee->resortAdmin->gender,
                         'type' => 'individual',
                    ];
               }
          }
          return response()->json([
               'success' => true, 
               'data' => $datas
          ]);
     }

     public function createGroupChat(Request $request){

          $resort = $this->resort;
          $validator = Validator::make($request->all(), [
               'name' => 'required|string|max:255',
               'members' => 'required|array|min:1',
          ]);

          if ($validator->fails()) {
               return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
          }

          $permission = $this->resolveChatGroupPermission($resort);
          if (!$permission['can_create']) {
               return response()->json(['success' => false, 'message' => 'You are not authorized to create a group.'], 403);
          }

          // Server-side enforcement — a dept HOD/XCOM's group is scoped to
          // their own department no matter what the client sends, so
          // manually entering another department's employee id can't bypass
          // the restriction (Chat Module spec rule #10).
          $outOfScope = $this->membersOutsideChatScope($request->members, $resort, $permission);
          if (!empty($outOfScope)) {
               return response()->json(['success' => false, 'message' => 'You can only add employees from your own department to this group.'], 403);
          }

          try {

               DB::beginTransaction();
                                  
               $group = GroupChat::create([
                    'name' => $request->name,
                    'resort_id' => $resort->resort_id,
                    'description' => $request->description ?? null,
                    'created_by' => $resort->id,
                    'modified_by' => $resort->id,
               ]);

               $members =  GroupChatMember::create([
                         'user_id' => $resort->id,
                         'chat_group_id' => $group->id,
                         'role' => 'admin',
                         'joined_at' => Carbon::now()
                    ]);
               // One row per person: the creator is already the admin, and a repeated id adds no second row.
               foreach (array_diff(array_unique(array_map('intval', $request->members)), [(int) $resort->id]) as $memberId) {
                   $members =  GroupChatMember::create([
                         'user_id' => $memberId,
                         'chat_group_id' => $group->id,
                         'role' => 'member',
                         'joined_at' => Carbon::now()
                    ]);
               }
                           
               DB::commit();
               $group->members_count = $group->groupMembers()->count();
               $group->members = $group->groupMembers()->get();

               return response()->json(['success' => true, 'group' => $group], 201);
          } catch (\Exception $e) {
               DB::rollBack();
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);
          }
     }

     public function deleteGroup(Request $request, $type_id){
          $resort = $this->resort;
          $group = GroupChat::where('id', $type_id)
               ->where('resort_id', $resort->resort_id)
               ->first();
          if (!$group) {
               return response()->json(['success' => false, 'message' => 'Group not found'], 404);
          }
          if (!Common::isChatGroupAdmin($group, $resort)) {
               return response()->json(['success' => false, 'message' => 'You are not authorized to delete this group'], 403);
          }
          try {
               DB::beginTransaction();
               $messages = Conversation::where('resort_id', $resort->resort_id)->where('type', 'group')->where('type_id', $group->id);
               // Module 15 L3: the per-recipient receipts go with the messages. Attachments stay: they are
               // filed in the sender's File Management folder (AWSEmployeeFileUpload), which owns them.
               ChatMessageRead::whereIn('conversation_id', (clone $messages)->pluck('id'))->delete();
               $messages->delete();

               $group->groupMembers()->delete();
               $group->delete();
               DB::commit();
               return response()->json(['success' => true, 'message' => 'Group deleted successfully'], 200);
          } catch (\Exception $e) {
               DB::rollBack();
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);

          }

     }

     public function newEmployeeList(Request $request,$type_id)
     {
          $resort = $this->resort;
          try {

               $group = GroupChat::where('id', $type_id)
                    ->where('resort_id', $resort->resort_id)
                    ->first();

               if (!$group) {
                    return response()->json(['success' => false, 'message' => 'Group not found'], 404);
               }
               if (!Common::isChatGroupAdmin($group, $resort)) {
                    return response()->json(['success' => false, 'message' => 'You are not authorized to manage this group.'], 403);
               }

               $members = $group->groupMembers()->pluck('user_id')->toArray();
               $permission = $this->resolveChatGroupPermission($resort);

               $newMemberList = Employee::where('resort_id', $resort->resort_id)
                    ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES) // Module 15 M1
                    ->when(!$permission['unrestricted'], fn($q) => $q->where('Dept_id', $permission['dept_id']))
                    ->with('resortAdmin',function($query) use ($resort, $members) {
                         $query->whereNotIn('id', $members);
                    })->get();

               $adminIds = $newMemberList->pluck('resortAdmin.id')->filter()->values()->all();
               $pictures = Common::getResortUserPicturesBatch($adminIds);

               $datas = [];
               foreach ($newMemberList as $employee) {
                         if($employee->resortAdmin != null ){
                              $datas[] = [
                                   'id' => $employee->resortAdmin->id,
                                   'name' => $employee->resortAdmin->full_name,
                                   'profile' => $pictures[$employee->resortAdmin->id] ?? Common::getResortUserPicture($employee->resortAdmin->id),
                                   'gender' => $employee->resortAdmin->gender,
                              ];
                         }
                    }
               return response()->json(['success' => true, 'data' => $datas], 201);
          } catch (\Exception $e) {
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);
          }
     }

     public function addMember(Request $request, $type_id)
     {
          $resort = $this->resort;
          $validator = Validator::make($request->all(), [
               'members' => 'required|array|min:1',
          ]);
          if ($validator->fails()) {
               return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
          }
          try {
               DB::beginTransaction();
               $group = GroupChat::where('id', $type_id)
                    ->where('resort_id', $resort->resort_id)
                    ->first();
                    
               if (!$group) {
                    return response()->json(['success' => false, 'message' => 'Group not found'], 404);
               }
               if (!Common::isChatGroupAdmin($group, $resort)) {
                    return response()->json(['success' => false, 'message' => 'You are not authorized to manage this group.'], 403);
               }

               $permission = $this->resolveChatGroupPermission($resort);
               $outOfScope = $this->membersOutsideChatScope($request->members, $resort, $permission);
               if (!empty($outOfScope)) {
                    return response()->json(['success' => false, 'message' => 'You can only add employees from your own department to this group.'], 403);
               }

               foreach ($request->members as $memberId) {
                    if($group->groupMembers()->where('user_id', $memberId)->exists()) {
                         continue; // Skip if member already exists
                    }
                    GroupChatMember::create([
                         'user_id' => $memberId,
                         'chat_group_id' => $group->id,
                         'role' => 'member',
                         'joined_at' => Carbon::now()
                    ]);
               }

               DB::commit();
               $group->members_count = $group->groupMembers()->count();
               $group->members = $group->groupMembers()->get();
               return response()->json(['success' => true, 'message' => 'Members added successfully', 'group' => $group], 201);
          } catch (\Exception $e) {
               DB::rollBack();
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);
          }
     }

     public function removeMember(Request $request, $type_id)
     {
          $resort = $this->resort;
          $validator = Validator::make($request->all(), [
               'member_id' => 'required|exists:chat_group_member,user_id',
          ]);
          if ($validator->fails()) {
               return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
          }
          try {
               DB::beginTransaction();
               $group = GroupChat::where('id', $type_id)
                    ->where('resort_id', $resort->resort_id)
                    ->first();     
               if (!$group) {
                    return response()->json(['success' => false, 'message' => 'Group not found'], 404);

               }
               if (!Common::isChatGroupAdmin($group, $resort)) {
                    return response()->json(['success' => false, 'message' => 'You are not authorized to manage this group.'], 403);
               }
               // Every row for that person (older data can hold duplicates); the admin cannot be removed.
               $removed = GroupChatMember::where('chat_group_id', $group->id)
                    ->where('user_id', $request->member_id)
                    ->where('role', '!=', 'admin')
                    ->delete();

               if (!$removed) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Member not found in this group'], 404);
               }
               DB::commit();
               // Verify-3 L2: the removed member's open tabs unsubscribe from group.{id} now, not at their next chat/list.
               \App\Events\ChatMemberRemoved::notify((int) $request->member_id, [(int) $group->id]);
               $group->members_count = $group->groupMembers()->count();
               $group->members = $group->groupMembers()->get();
               return response()->json(['success' => true, 'message' => 'Member removed successfully', 'group' => $group], 200);
          } catch (\Exception $e) {
               DB::rollBack();
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);
          }

     }

     /**
      * Group creation/member-selection permission for the logged-in user
      * (Chat Module spec §4-§7). One-to-one chat (newChat) is deliberately
      * NOT gated by this — only group creation and membership are.
      *
      * - GM, HR (rank 3), and HR-department EXCOM/HOD get unrestricted,
      *   cross-department group creation.
      * - Other EXCOM/HOD (rank 1/2) and the Finance approver role (rank 7)
      *   can create groups, but member selection is scoped to their own
      *   department.
      * - Everyone else (line workers / general employees) cannot create
      *   groups at all.
      */
     private function resolveChatGroupPermission($resort)
     {
          $employee = $resort->GetEmployee;
          $rank = (int) ($employee->rank ?? 0);
          $deptId = $employee->Dept_id ?? null;

          $unrestricted = $rank === 8
               || $rank === 3
               || (in_array($rank, [1, 2], true) && Common::isHRDepartment($deptId));

          if ($unrestricted) {
               return ['can_create' => true, 'unrestricted' => true, 'dept_id' => null];
          }

          $canCreate = in_array($rank, [1, 2, 7], true) && !empty($deptId);

          return ['can_create' => $canCreate, 'unrestricted' => false, 'dept_id' => $deptId];
     }

     /**
      * Member ids (resort_admin ids) outside the acting user's department —
      * always empty for an unrestricted permission. Checked server-side so
      * a restricted user can't bypass the UI by posting another
      * department's employee id directly (Chat Module spec rule #10).
      */
     private function membersOutsideChatScope(array $memberIds, $resort, array $permission)
     {
          if (empty($memberIds)) {
               return [];
          }

          $deptByAdminId = Employee::where('resort_id', $resort->resort_id)
               ->whereIn('Admin_Parent_id', $memberIds)
               ->pluck('Dept_id', 'Admin_Parent_id');

          return collect($memberIds)
               ->filter(function ($id) use ($deptByAdminId, $permission) {
                    // Not an employee of this resort at all — blocked for
                    // everyone, including HR/GM. This is tenant isolation,
                    // not the department rule below, so it isn't skipped by
                    // 'unrestricted'.
                    if (!$deptByAdminId->has($id)) {
                         return true;
                    }
                    if ($permission['unrestricted']) {
                         return false;
                    }
                    return $deptByAdminId[$id] != $permission['dept_id'];
               })
               ->values()->all();
     }

     /**
      * Candidate list for a brand-new group (no group exists yet) — same
      * department scoping as newEmployeeList(), without an exclusion list.
      */
     public function groupMemberCandidates(Request $request)
     {
          $resort = $this->resort;
          $permission = $this->resolveChatGroupPermission($resort);

          if (!$permission['can_create']) {
               return response()->json(['success' => false, 'message' => 'You are not authorized to create a group.'], 403);
          }

          $employees = Employee::where('resort_id', $resort->resort_id)
               ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES) // Module 15 M1
               ->when(!$permission['unrestricted'], fn($q) => $q->where('Dept_id', $permission['dept_id']))
               ->with('resortAdmin', fn($query) => $query->where('id', '!=', $resort->id))
               ->get();

          // Same one-query-per-row picture lookup already fixed on newChat()/
          // newEmployeeList() (the reported 3-4s employee-list load) — this
          // picker had the identical unpatched pattern.
          $adminIds = $employees->pluck('resortAdmin.id')->filter()->values()->all();
          $pictures = Common::getResortUserPicturesBatch($adminIds);

          $datas = [];
          foreach ($employees as $employee) {
               if ($employee->resortAdmin != null) {
                    $datas[] = [
                         'id' => $employee->resortAdmin->id,
                         'name' => $employee->resortAdmin->full_name,
                         'profile' => $pictures[$employee->resortAdmin->id] ?? Common::getResortUserPicture($employee->resortAdmin->id),
                         'gender' => $employee->resortAdmin->gender,
                    ];
               }
          }

          return response()->json(['success' => true, 'data' => $datas]);
     }

     /**
      * Group Admin action — rename the group and/or replace its photo.
      */
     public function updateGroup(Request $request, $type_id)
     {
          $resort = $this->resort;
          $validator = Validator::make($request->all(), [
               'name' => 'nullable|string|max:255',
               'photo' => 'nullable|image|max:5120',
          ]);
          if ($validator->fails()) {
               return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
          }

          $group = GroupChat::where('id', $type_id)
               ->where('resort_id', $resort->resort_id)
               ->first();
          if (!$group) {
               return response()->json(['success' => false, 'message' => 'Group not found'], 404);
          }
          if (!Common::isChatGroupAdmin($group, $resort)) {
               return response()->json(['success' => false, 'message' => 'You are not authorized to manage this group.'], 403);
          }

          if ($request->filled('name')) {
               $group->name = $request->name;
          }

          if ($request->hasFile('photo')) {
               $status = Common::AWSEmployeeFileUpload($resort->resort_id, $request->file('photo'), $resort->GetEmployee->Emp_id, 'ChatGroupPhotos', false);
               if (($status['status'] ?? false) === true) {
                    $group->profile_picture = $status['path'];
               }
          }

          $group->modified_by = $resort->id;
          $group->save();

          return response()->json([
               'success' => true,
               'message' => 'Group updated successfully.',
               'group' => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'profile_picture' => $group->profile_picture ? \App\Helpers\StorageHelper::temporaryUrl($group->profile_picture) : null,
               ],
          ]);
     }

     /**
      * FAQ content for the "Chat FAQ" placeholder screen — no bot service,
      * just a static per-resort list.
      */
     public function faqList()
     {
          if (!$this->resort) {
               return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
          }

          try {
               $faqs = \App\Models\Faq::where('resort_id', $this->resort->resort_id)
                    ->where('status', 'Active')
                    ->orderBy('sort_order', 'asc')
                    ->get(['id', 'question', 'answer']);

               return response()->json([
                    'success' => true,
                    'message' => 'FAQ list fetched successfully.',
                    'data'    => $faqs,
               ], 200);

          } catch (\Exception $e) {
               \Log::emergency("File: " . $e->getFile());
               \Log::emergency("Line: " . $e->getLine());
               \Log::error($e->getMessage());
               return response()->json(['success' => false, 'message' => 'Server error'], 500);
          }
     }

}
