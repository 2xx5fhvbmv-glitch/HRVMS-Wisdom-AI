<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use App\Models\AnnouncementNotification;
use App\Models\Announcement;
use App\Helpers\Common;
use DB;

class AnnouncementController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user                                 =   Auth::guard('api')->user();
            $this->resort_id                            =   $this->user->resort_id;
        }
    }

    public function announcementListing()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $announcement                               =   Announcement::join('employees as e', 'e.id', '=', 'announcement.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') 
                                                                ->join('announcement_category as ac', 'ac.id', '=', 'announcement.title')
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->where('announcement.resort_id', $this->resort_id)
                                                                ->where('announcement.status', 'Published')
                                                                ->where(fn ($q) => $q->whereNull('announcement.archived')->orWhere('announcement.archived', 0)) // Module 15 H2
                                                                ->select('announcement.*', 'e.Admin_Parent_id','ra.first_name','ra.last_name','ra.profile_picture','ac.name as category_name','rp.position_title')
                                                                ->orderBy('announcement.created_at', 'desc')
                                                                ->get();
            $readIds                                    =   \DB::table('announcement_reads')->where('resort_id', $this->resort_id)
                                                                ->where('employee_id', optional($this->user->GetEmployee)->id ?? 0)
                                                                ->pluck('announcement_id')->flip();
            $announcement                               =   $announcement->map(function ($item) use ($readIds) {
                                                                    $item->is_read = $readIds->has($item->id);
                                                                    $item->who_congratulate =  AnnouncementNotification::join('employees as e', 'e.id', '=', 'announcement_notification.employee_id')
                                                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                                                ->where('announcement_id', $item->id)
                                                                                                ->select('e.Admin_Parent_id', 'ra.first_name', 'ra.profile_picture')
                                                                                                ->get()->map(function ($congratulate) {
                                                                                                    $congratulate->profile_picture = Common::getResortUserPicture($congratulate->Admin_Parent_id);
                                                                                                    return $congratulate;
                                                                                                });
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                    return $item;
                                                                });
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Announcement dashboard retrieved successfully.',
                'data'                                  =>  $announcement
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function sendCongratulation($announcementId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $announcementId                                 =   base64_decode($announcementId);
        $employee                                       =   $this->user->GetEmployee;
        DB::beginTransaction();
        try {
            // Was any resort's announcement by id.
            // Module 15 H2 (rule 4): only live (Published, not archived) posts, never your own, never about someone who left.
            $announcement                               =   Announcement::where('resort_id', $this->resort_id)
                                                                ->where('status', 'Published')
                                                                ->where(fn ($q) => $q->whereNull('archived')->orWhere('archived', 0))
                                                                ->find($announcementId);

            if (!$announcement) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Announcement not found.'], 200);
            }
            if ((int) $announcement->employee_id === (int) optional($employee)->id) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'You cannot congratulate yourself.'], 422);
            }
            $featured                                   =   \App\Models\Employee::find($announcement->employee_id);
            if (!$featured || !in_array($featured->status, \App\Models\Employee::LOGIN_ALLOWED_STATUSES, true)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This colleague is no longer with the organization.'], 422);
            }

            // One congratulation per person per announcement: repeated taps used to add a row (and a push) each time.
            $AnnouncementNotification                   =   AnnouncementNotification::firstOrCreate([
                'resort_id'                             =>  $this->resort_id,
                'announcement_id'                       =>  $announcementId,
                'employee_id'                           =>  $employee->id
            ]);
            if (!$AnnouncementNotification->wasRecentlyCreated) {
                DB::commit();
                return response()->json(['success' => true, 'message' => 'You have already congratulated them.', 'data' => $AnnouncementNotification], 200);
            }

            Common::sendMobileNotification($this->resort_id,3,null,$announcement->employee_id,'Congratulation','You have a new message.','Announcement',[$announcement->employee_id],$announcement->id,false,'announcement-message');

            DB::commit();

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Congratulation message sent successfully.',
                'data'                                  =>  $AnnouncementNotification
            ], 200);

        } catch (\Throwable $e) {
            // Was \Exception only — sendMobileNotification()'s type-3 path
            // (below) had an unguarded null property access, which throws
            // \Error, not \Exception, and would skip this catch block
            // entirely, producing a raw uncaught 500 with nothing logged.
            // Widened to \Throwable so any future bug in that path still
            // returns a proper JSON response instead of a bare crash.
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Full detail for a single announcement — body, attachments,
     * congratulators list. announcementListing() only returns the summary
     * row for the dashboard grid; the mobile "Announcement Detail" screen
     * needs the full body + attachments, which this adds.
     */
    public function announcementDetail($id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $id                                              =   base64_decode($id);

        try {
            $announcement                                =   Announcement::join('employees as e', 'e.id', '=', 'announcement.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                ->join('announcement_category as ac', 'ac.id', '=', 'announcement.title')
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->where('announcement.resort_id', $this->resort_id)
                                                                ->where('announcement.id', $id)
                                                                ->where('announcement.status', 'Published') // Module 15 H2: drafts/scheduled/archived are not for staff
                                                                ->where(fn ($q) => $q->whereNull('announcement.archived')->orWhere('announcement.archived', 0))
                                                                ->select('announcement.*', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ac.name as category_name', 'rp.position_title')
                                                                ->first();

            if (!$announcement) {
                return response()->json(['success' => false, 'message' => 'Announcement not found.'], 200);
            }

            $announcement->profile_picture               =   Common::getResortUserPicture($announcement->Admin_Parent_id);

            // Read receipt: the first time this employee opens it.
            if ($this->user->GetEmployee && $announcement->status === 'Published') {
                \App\Services\PeopleService::markAnnouncementRead((int) $this->resort_id, (int) $announcement->id, (int) $this->user->GetEmployee->id);
            }

            $announcement->attachments                   =   \App\Models\AnnouncementAttachment::where('announcement_id', $id)
                                                                ->get()
                                                                ->map(function ($attachment) {
                                                                    $aws = Common::GetAWSFile($attachment->child_file_id, $this->resort_id);
                                                                    return [
                                                                        'id'  => $attachment->id,
                                                                        'url' => $aws['success'] ? $aws['NewURLshow'] : null,
                                                                    ];
                                                                })
                                                                ->filter(fn ($a) => !empty($a['url']))
                                                                ->values();

            $announcement->congratulators                =   AnnouncementNotification::join('employees as e', 'e.id', '=', 'announcement_notification.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                ->where('announcement_id', $id)
                                                                ->select('e.Admin_Parent_id', 'ra.first_name', 'ra.last_name')
                                                                ->get()
                                                                ->map(function ($congratulate) {
                                                                    $congratulate->profile_picture = Common::getResortUserPicture($congratulate->Admin_Parent_id);
                                                                    return $congratulate;
                                                                });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Announcement detail retrieved successfully.',
                'data'                                  =>  $announcement,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
}