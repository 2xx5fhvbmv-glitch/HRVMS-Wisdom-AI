<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use App\Models\ResortNotification;
use App\Models\Announcement;
use App\Models\AnnouncementNotification;
use App\Models\Employee;
use App\Helpers\Common;

class InAppNotificationController extends Controller
{
    protected $user;
    protected $resort_id;

    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user                                 = Auth::guard('api')->user();
            $this->resort_id                            = $this->user->resort_id;
        }
    }

  /**
   * The caller's own notification rows. resort_notifications.user_id holds an
   * employees.id for staff but a shopkeepers.id for 'Staff Shop' rows (see
   * Shopkeeper\DashboardController) — without the module filter an employee
   * whose id equals a shopkeeper's id read/marked that shop's notifications
   * (audit run-4). NULL module rows are the employee's own, so keep them.
   */
  private function ownNotifications()
  {
    return ResortNotification::where('user_id', $this->user->GetEmployee->id)
      ->where('resort_id', $this->resort_id)
      ->where(function ($q) {
        $q->whereNull('module')->orWhere('module', '<>', 'Staff Shop');
      });
  }

  public function employeeInAppNotification()
  {
    return $this->buildNotificationList(['unread', 'read']);
  }

  /**
   * GET notification/active-list — unread only. Backs the "active
   * notification panel" — a notification tapped/marked read via
   * mark-read (or the older delete-message-read) drops out of this list
   * immediately without needing to reload the whole notification set.
   */
  public function activeNotifications()
  {
    return $this->buildNotificationList(['unread']);
  }

  /**
   * GET notification/inactive-list — read/handled history. The
   * retained audit trail the ticket asked for: nothing is hard-deleted
   * when a notification is read, it just moves out of the active list
   * and into this one.
   */
  public function inactiveNotifications()
  {
    return $this->buildNotificationList(['read']);
  }

  private function buildNotificationList(array $statuses)
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    try {
        $rows                                           = $this->ownNotifications()
                                                            ->whereIn('status', $statuses)
                                                            ->orderBy('created_at', 'desc')
                                                            ->get();
        $extras                                         = $this->notificationExtras($rows);
        $notifications                                  = $rows->filter(fn ($n) => isset($extras[$n->id]))
                                                            ->map(function ($notification) use ($extras) {
                                                                if($notification->module == 'Birthday') {
                                                                  $user = Employee::find($notification->request_id);
                                                                  if($notification->request_id != null){
                                                                    $notification->profile_picture =   Common::getResortUserPicture($user->Admin_Parent_id);
                                                                  }
                                                                }
                                                                return [
                                                                  'id'              => $notification->id,
                                                                  'resort_id'       => $notification->resort_id,
                                                                  'user_id'         => $notification->user_id ?? null,
                                                                  'message'         => $notification->message,
                                                                  'status'          => $notification->status,
                                                                  'created_at'      => $notification->created_at,
                                                                  'updated_at'      => $notification->updated_at,
                                                                  'module'          => $notification->module ?? null,
                                                                  'page_id'         => $notification->page_id ?? null,
                                                                  'type'            => $notification->type ?? null,
                                                                  'request_id'      => $notification->request_id ?? null,
                                                                ] + $extras[$notification->id] + [
                                                                  // getCreatedAtAttribute() already formats this into the
                                                                  // resort's display format (e.g. "29/06/2026 23:24") —
                                                                  // re-parsing that with Carbon::parse() below crashed the
                                                                  // whole endpoint for resorts using a d/m/Y-style setting.
                                                                  '_sort_key'       => $notification->getRawOriginal('created_at'),
                                                                ];
                                                              });

        $Announcement                                   = Announcement::join('announcement_notification as an','an.announcement_id','=','announcement.id')
                                                            ->where('announcement.employee_id',$this->user->GetEmployee->id)
                                                            ->where('announcement.resort_id', $this->resort_id)
                                                            ->whereIn('an.status', $statuses)
                                                            ->orderby('an.created_at', 'desc')
                                                            ->get(['announcement.*','an.status','an.id'])->map(function ($announcement) {
                                                              $employee    = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                            ->where('employees.id', $announcement->employee_id)
                                                                            ->select('ra.first_name','ra.last_name')
                                                                            ->first();
                                                                return [
                                                                  'id'              => $announcement->id,
                                                                  'resort_id'       => $announcement->resort_id,
                                                                  'user_id'         => $announcement->employee_id,
                                                                  'message'         => $employee->first_name . ' ' . $employee->last_name . ' says Congratulation',
                                                                  'status'          => $announcement->status,
                                                                  'created_at'      => $announcement->created_at,
                                                                  'updated_at'      => $announcement->updated_at,
                                                                  'module'          => 'Announcement Wish',
                                                                  'page_id'         => 'announcement-detail',
                                                                  'type'            => 'You have a new message',
                                                                  'request_id'      => null,
                                                                  'category'        => 'update',
                                                                  'due_date'        => null,
                                                                  'record'          => null,
                                                                  'actor'           => null,
                                                                  'resolved'        => null,
                                                                  '_sort_key'       => $announcement->getRawOriginal('created_at'),
                                                                ];
                                                              })
                                                              // Same 30-day rule as updates above (announcement wishes are updates).
                                                              ->filter(fn ($a) => $a['_sort_key'] >= now()->subDays(self::UPDATE_TTL_DAYS)->toDateTimeString())
                                                              ->values();

        // Merge both collections and sort by created_at in descending order

        $merged                                         = collect(array_merge($notifications->values()->all(), $Announcement->all()))
                                                          ->sortByDesc(function ($item) {
                                                          return \Carbon\Carbon::parse($item['_sort_key']);
                                                          })->values()
                                                          ->map(function ($item) {
                                                            unset($item['_sort_key']);
                                                            return $item;
                                                          });

        if ($merged->isEmpty()) {
            return response()->json(['success' => true, 'status' => true, 'message' => 'No notifications found', 'notification_data' => []], 200);
        }

        $response['status']                               =   true;
        $response['message']                              =   'Successfully fetched notifications';
        $response['notification_data']                    =   $merged;

      return response()->json($response);

    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  /** category=update rows older than this drop out of the lists (never deleted). */
  const UPDATE_TTL_DAYS = 30;

  /**
   * Modules whose `actor` (created_by) may be shown. Allow-list, not deny-list: the creator of a
   * grievance, disciplinary, survey, incident or resignation row can be the confidential/anonymous
   * reporter (and a module named later may be too), so anything not listed gets actor = null.
   */
  const ACTOR_MODULES = [
    'Leave', 'Boarding Pass', 'Payroll', 'Payroll Approval', 'Attendance', 'DutyRoster', 'Chat',
    'Calendar', 'Accommodation', 'Maintenance', 'Learning', 'Visa', 'Request', 'Staff Shop',
    'Workforce Planning', 'Talent Acquisition', 'Talent Acquisition (Hiring Request)', 'File Management',
    'People', 'People - Announcement', 'Performance',
  ];

  /** module => [record.module, table, status column or null]. Only modules whose request_id was verified to be that table's id. */
  const RECORD_MODULES = [
    'Leave'            => ['leave', 'employees_leaves', 'status'],
    'Boarding Pass'    => ['boarding_pass', 'employee_travel_passes', 'status'],
    'Payroll Approval' => ['payroll', 'payroll', null],
  ];

  /**
   * Per-row additive fields, batched (one query per linked table + one for actors):
   * category, due_date, record {module,id}, actor {user_id,name,gender,profile_picture}, resolved.
   * Rows left out of the result are hidden (category=update older than UPDATE_TTL_DAYS).
   */
  private function notificationExtras($rows): array
  {
    $cutoff = now()->subDays(self::UPDATE_TTL_DAYS)->toDateTimeString();

    // Record ids per linked table, then one lookup each (resort-scoped) for status.
    $recordOf = function ($n) {
      $id = (int) $n->request_id;
      if ($id <= 0) return null;
      if (isset(self::RECORD_MODULES[$n->module])) return self::RECORD_MODULES[$n->module][0];
      // Overtime decisions: request_id = parent_attendaces.id (TimeAndAttendanceController overtime-* page ids).
      if ($n->module === 'Attendance' && str_starts_with((string) $n->page_id, 'overtime-')) return 'attendance';
      return null;
    };
    $statusByRecord = [];
    foreach (self::RECORD_MODULES as $module => [$key, $table, $col]) {
      $ids = $rows->filter(fn ($n) => $recordOf($n) === $key)->pluck('request_id')->unique()->all();
      if ($col && $ids) {
        $found = \DB::table($table)->where('resort_id', $this->resort_id)->whereIn('id', $ids)->pluck($col, 'id');
        foreach ($ids as $id) {
          // A deleted request has nothing left to act on.
          $statusByRecord[$key][$id] = isset($found[$id]) ? $found[$id] : null;
        }
      }
    }

    // created_by is the resort_admins.id of whoever was logged in when the row was written (model boot).
    $actorIds = $rows->map(fn ($n) => (int) $n->getRawOriginal('created_by'))->filter()->unique()->values()->all();
    $actors = $actorIds
      ? \App\Models\ResortAdmin::where('resort_id', $this->resort_id)->whereIn('id', $actorIds)->get(['id', 'first_name', 'last_name', 'gender'])->keyBy('id')
      : collect();
    $pictures = $actors->isNotEmpty() ? Common::getResortUserPicturesBatch($actors->keys()->all()) : [];

    $out = [];
    foreach ($rows as $n) {
      $category = Common::notificationCategory($n->module, $n->page_id, $n->type);
      $created  = (string) $n->getRawOriginal('created_at');
      if ($category === 'update' && $created < $cutoff) continue;

      $key    = $recordOf($n);
      $record = $key ? ['module' => $key, 'id' => (int) $n->request_id] : null;
      $resolved = null;
      if ($key && array_key_exists((int) $n->request_id, $statusByRecord[$key] ?? [])) {
        $status   = $statusByRecord[$key][(int) $n->request_id];
        $resolved = $status === null || $status !== 'Pending';
      }

      $a = in_array($n->module, self::ACTOR_MODULES, true) ? ($actors[(int) $n->getRawOriginal('created_by')] ?? null) : null;
      $out[$n->id] = [
        'category' => $category,
        'due_date' => self::dueDateFromMessage($n->type, $n->message, $created),
        'record'   => $record,
        'actor'    => $a ? [
          'user_id'         => $a->id,
          'name'            => trim($a->first_name . ' ' . $a->last_name),
          'gender'          => $a->gender,
          'profile_picture' => $pictures[$a->id] ?? url(config('settings.default_picture')),
        ] : null,
        'resolved' => $resolved,
      ];
    }
    return $out;
  }

  /**
   * Only structured-enough formats: the visa expiry reminders
   * (CheckVisaExpiryReminders: title "<Doc> Expiry Reminder", message "... (N days remaining)").
   * Due = the day the reminder was written + N — independent of the resort's display date format.
   */
  public static function dueDateFromMessage($title, $message, $createdAtRaw): ?string
  {
    if (!str_ends_with((string) $title, 'Expiry Reminder') || !$createdAtRaw) return null;
    if (!preg_match('/\((\d+) days remaining\)/', (string) $message, $m)) return null;
    return \Carbon\Carbon::parse($createdAtRaw)->addDays((int) $m[1])->toDateString();
  }

  /**
   * POST notifications/{id}/dismiss — soft-hide one of the caller's own
   * notifications (status=deleted, the same value delete_all uses; the row
   * stays). Pass module="Announcement Wish" to dismiss an announcement item
   * (its id comes from the announcement_notification table). Someone else's
   * id, or another resort's, is a 404.
   */
  public function dismiss(Request $request, $id)
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'status' => false, 'message' => 'Unauthorized'], 401);
    }

    $row = $request->input('module') === 'Announcement Wish'
      // The list shows a wish to the announced employee (announcement.employee_id);
      // announcement_notification.employee_id is the congratulator.
      ? AnnouncementNotification::where('id', $id)->where('resort_id', $this->resort_id)
          ->whereIn('announcement_id', Announcement::where('resort_id', $this->resort_id)->where('employee_id', $this->user->GetEmployee->id)->select('id'))
          ->first()
      : $this->ownNotifications()->where('id', $id)->first();

    if (!$row) {
      return response()->json(['success' => false, 'status' => false, 'message' => 'Notification not found'], 404);
    }
    $row->status = 'deleted';
    $row->save();

    return response()->json(['success' => true, 'status' => true, 'message' => 'Notification dismissed']);
  }

  /**
   * POST notification/mark-read — the clear, single-purpose entry point
   * the ticket asked for (deleteMessageRead below already supported this
   * via module:'other', but that generic multi-purpose shape is easy to
   * get wrong client-side). Body: {"notification_id": 123}. Flips
   * unread -> read; never deletes the row, so it still shows up in
   * inactive-list for history/audit.
   */
  public function markRead(Request $request)
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    $validator = \Validator::make($request->all(), [
      'notification_id' => 'required',
    ]);
    if ($validator->fails()) {
      return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
    }

    $notification = $this->ownNotifications()->where('id', $request->notification_id)
      ->first();

    if (!$notification) {
      return response()->json(['success' => false, 'message' => 'Notification not found'], 404);
    }

    if ($notification->status === 'unread') {
      $notification->status = 'read';
      $notification->save();
    }

    return response()->json(['success' => true, 'message' => 'Notification marked as read']);
  }

  public function deleteMessageRead(Request $request)
  {
      if (!Auth::guard('api')->check()) {
        return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
      }

      // M5 (rule 9): a notification's status is only ever unread, read or deleted (was saved as typed; 'zzz' hid it for good).
      if ($request->has('status') && !in_array($request->status, ['unread', 'read', 'deleted'], true)) {
        return response()->json(['success' => false, 'message' => 'The status must be unread, read or deleted.'], 422);
      }

      try {

        if($request->module == 'Announcement Wish' && $request->has('notification_id') && $request->has('status')) {

            // notification_id was client-supplied with no ownership/resort
            // check — any authenticated user could flip the status on any
            // other resort's/employee's announcement notification.
            $announcement                               = AnnouncementNotification::where('id', $request->notification_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->where('employee_id', $this->user->GetEmployee->id)
                                                                ->first();
            if ($announcement) {
                $announcement->status                   = $request->status;
                $announcement->save();
                return response()->json([
                  'success'                             =>  true,
                  'message'                             =>  "Announcement {$request->status} Successfully"
                ]);
            }
        }

        if ($request->has('notification_id') && $request->has('status') && $request->module == 'other') {
            // Same IDOR pattern — scope to the caller's own resort + user.
            $notification                               =   $this->ownNotifications()->where('id', $request->notification_id)
                                                                ->first();
            if ($notification) {
                $notification->status                   =   $request->status;
                $notification->save();
                return response()->json([
                  'success'                             =>  true,
                  'message'                             =>  "Notification {$notification->status} Successfully"
                ]);
            }
            return response()->json(['success' => false, 'message' => 'Notification not found'], 200);
        }

        // Send birthday message if request_id and message are provided
        if ($request->has('request_id') && $request->has('message')) {

          // Find the user by request_id (assuming request_id is the employee
          // ID) — scoped to the caller's own resort, same IDOR fix already
          // applied to the other lookups in this method above.
          $user                                         =   Employee::where('id', $request->request_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();

          // Was commented out (one of the two variants had the wrong arg
          // count for the current sendMobileNotification signature) — the
          // birthday-wish reply never reached the recipient by any
          // mechanism.
          // run-5 W11: only on the recipient's birthday, short, signed with the sender's name, once per sender->recipient per day.
          $message                                      =   trim(strip_tags((string) $request->message));
          $dob                                          =   $user && $user->dob ? rescue(fn () => \Carbon\Carbon::parse($user->dob), null, false) : null;
          if (!$user || !$dob || $dob->format('m-d') !== now()->format('m-d')) {
            return response()->json(['success' => false, 'message' => 'Birthday wishes can only be sent on the employee\'s birthday.'], 422);
          }
          if ($message === '' || mb_strlen($message) > 300) {
            return response()->json(['success' => false, 'message' => 'Message must be 1-300 characters.'], 422);
          }
          if (!\Illuminate\Support\Facades\Cache::add('birthday-wish:' . $this->user->id . ':' . $user->id . ':' . now()->toDateString(), 1, now()->endOfDay())) {
            return response()->json(['success' => false, 'message' => 'You have already sent a birthday wish today.'], 429);
          }
          $sender                                       =   trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
          Common::sendMobileNotification($user->resort_id, 2, null, null, 'Birthday Wish', $sender . ': ' . $message, 'Birthday', [$user->id], null);

          return response()->json([
            'success'                                   =>  true,
            'message'                                   =>  'Notification Sent Successfully'
          ]);
        }

        // Clear all notifications for the user
        if ($request->module == 'delete_all') {

          $this->ownNotifications()
            ->update(['status' => 'deleted']);

              return response()->json([
                'success'                             =>  true,
                'message'                             =>  'Notification cleared Successfully'
              ]);
        }

         return response()->json(['success' => false, 'message' => 'Notification not found'], 200);
      } catch (\Exception $e) {
        \Log::emergency("File: " . $e->getFile());
        \Log::emergency("Line: " . $e->getLine());
        \Log::error($e->getMessage());
        return response()->json(['success' => false, 'message' => 'Server eror'], 500);
      }
  }

}
