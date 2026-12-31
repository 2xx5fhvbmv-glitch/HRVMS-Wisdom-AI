<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;

use App\Events\NewChatMessage;

use App\Models\Admin;
use App\Models\Support;
use App\Models\SupportChatMessage;
use App\Helpers\Common;
use File;
use DB;

class SupportChatController extends Controller
{
    public function index($support_id)
    {
        $decodedId = base64_decode($support_id);
        $support = Support::with(['support_category','createdBy.GetEmployee','assignedAdmin'])->where('id',$decodedId)->visibleToAdmin(Auth::guard('admin')->user())->firstOrFail();

        // Mark all admin-bound messages on this ticket as read for the
        // current admin so the unread badge on the support list clears.
        $loginAdminId = Auth::guard('admin')->id();
        if ($loginAdminId) {
            SupportChatMessage::where('support_id', $decodedId)
                ->where('receiver_id', $loginAdminId)
                ->where('receiver_type', 'admin')
                ->where('is_read', 0)
                ->update(['is_read' => 1]);
        }

        $messages = SupportChatMessage::where('support_id', $decodedId)->orderBy('created_at', 'asc')->get();
        return view('admin.support.chat',compact('messages','support'));
    }

    public function fetchMessages($support_id)
    {
        $support = Support::with(['support_category','createdBy.GetEmployee','assignedAdmin'])->where('id',base64_decode($support_id))->visibleToAdmin(Auth::guard('admin')->user())->firstOrFail();

        $messages = SupportChatMessage::where('support_id', base64_decode($support_id))->orderBy('created_at', 'asc')->get();
        
        return response()->json($messages);
    }

    public function sendMessage(Request $request)
    {
        $support = Support::with(['support_category','createdBy.GetEmployee','assignedAdmin'])->where('id',$request->support_id)->visibleToAdmin(Auth::guard('admin')->user())->firstOrFail();

         $employee = $support->createdBy->getEmployee;
        
        if (!$employee) 
        {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }

        $validatedData = $request->validate([
            'support_id' => 'required|exists:support,id',
            // Receiver fields come from the ticket below, not the form (M6).
            'message' => 'nullable|required_without:attachments|string',
            'attachments.*' => 'nullable|file|max:51200|mimes:jpg,jpeg,png,gif,webp,heic,heif,pdf,doc,docx,xls,xlsx,csv,txt,mp4,mov'
        ]);

        // Sender identity is set from the authenticated admin session, never
        // trusted from the form (S3-05).
        $admin = Auth::guard('admin')->user();
        $validatedData['senderId']    = $admin->id;
        $validatedData['senderType']  = 'admin';
        $validatedData['senderName']  = trim($admin->first_name . ' ' . $admin->last_name);
        $validatedData['senderImage'] = $admin->profile_pic ?? '';

        // Resolve the actual receiver from the support ticket. We don't trust
        // the form's receiverId — the customer's GetEmployee->id rendered in
        // the page may be stale (employee renamed/deleted, ticket reassigned).
        // Use the live DB value so the broadcast always lands on the right
        // channel (chat.{employee_id}).
        $resolvedReceiverId = optional($employee)->id;
        if (!$resolvedReceiverId) {
            \Illuminate\Support\Facades\Log::warning('Support chat: no employee for support', [
                'support_id'  => $validatedData['support_id'],
                'createdBy'   => optional($support->createdBy)->id,
            ]);
        }
        $validatedData['receiverId']     = $resolvedReceiverId ?: 0;
        $validatedData['receiverType']   = 'employee';
        $validatedData['receiver_name']  = trim(optional($support->createdBy)->first_name . ' ' . optional($support->createdBy)->last_name)
            ?: 'Customer';
        $validatedData['receiver_image'] = '';
        $validatedData['message']        = $validatedData['message'] ?? ''; // column is NOT NULL
        $uploadedFiles = []; 

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $status =   Common::AWSEmployeeFileUpload($support->resort_id, $file, $employee->Emp_id, null, true);

                if ($status['status'] == false) 
                {
                    break;
                }
                else
                {
                    if($status['status'] == true && isset($status['Chil_file_id']) && !empty($status['Chil_file_id']))
                    {

                        $filename = $file->getClientOriginalName();
                        $uploadedFiles[] = ['Filename' => $filename, 'Child_id' => $status['Chil_file_id']];
                    }
                }
            }            
        }
        // Save message to database
        $message = SupportChatMessage::create([
            'support_id' => $validatedData['support_id'],
            'sender_id' => $validatedData['senderId'],
            'sender_type' => $validatedData['senderType'],
            'receiver_id' => $validatedData['receiverId'],
            'receiver_type' => $validatedData['receiverType'],
            'message' => $validatedData['message'],
        ]);

        if(!empty($uploadedFiles))
        {
            // Save on the same instance so $message->attachment is set in
            // the JSON response; the sender-side appendMessage() reads
            // response.message.attachments to render the bubble.
            $message->attachment = json_encode($uploadedFiles);
            $message->save();
        }

        // Tell the person who raised the ticket (in-app + push) (H4).
        $support->notifyOwner('Support Ticket Reply', 'Support replied to your ticket ' . $support->ticketID . '.');

        // Send WebSocket event
        broadcast(new NewChatMessage(
            $validatedData['message'],
            $validatedData['senderId'],
            $validatedData['receiverId'],
            $validatedData['senderName'],
            $validatedData['senderImage'],
            $validatedData['receiver_name'],
            $validatedData['receiver_image'],
            $uploadedFiles,
            $validatedData['support_id']
        ))->toOthers();

        return response()->json([
            'success' => true,
            'message' => [
                'message' => $message->message,
                'sender_id' => $message->sender_id,
                'receiver_id' => $message->receiver_id,
                'sender_type' => $message->sender_type,
                'receiver_type' => $message->receiver_type,
                'attachments' => $message->attachment ? json_decode($message->attachment, true) : [] // Ensure it's an array
            ]
        ]);
    }

}