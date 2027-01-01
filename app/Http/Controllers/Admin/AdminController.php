<?php


namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use App\Models\Admin;
use App\Models\Role;
use DB;
use File;
use App\Exports\AdminExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Helpers\Common;

class AdminController extends Controller
{
  public function index()
  {
    return view('admin.admins.index');
  }

  public function profile()
  {
    $data = Auth::user();
    $role_name = 'Super Admin';

    if($data->type == 'sub') {
      $role = Role::where('id', $data->role_id)->first();
      $role_name = $role->name;
    }
    return view('admin.admins.profile')->with(compact('data','role_name'));
  }

  public function profileUpdate( Request $request )
  {
    try {
      // Own row only, and only profile fields: never type, role_id, status or password from this form.
      $admin = Auth::guard('admin')->user();
      $input = $request->only(['first_name', 'middle_name', 'last_name', 'email', 'home_phone', 'cell_phone', 'address', 'notes']);

      if( isset( $request->profile_picture ) ) {
        $path = config('settings.admin_folder');

        // Remove previous image
        if( $admin->profile_picture != '' ) {
          $imgpath = $path."/".$admin->profile_picture;

          if( \File::exists( $imgpath ) ) {
            unlink($imgpath);
          }
        }

        $imgName = "admin_profile_".$admin->id."_" . date('mdYHis') . uniqid() . "." . Common::imageExtension($request->profile_picture);

        if( !File::isDirectory($path) ) {
          Common::makeDiractory($path);
        }

        $path = config('settings.admin_folder');
        Common::uploadFile($request->profile_picture, $imgName, $path);
        $input['profile_picture'] = $imgName;
      }

      $admin->update( $input );

      $response['success'] = true;
      $response['msg'] = "Profile updated";
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( 'File: '. $e->getFile() );
      \Log::emergency( 'Line: '. $e->getLine() );
      \Log::emergency( 'Message: '. $e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }

  public function list(Request $request)
  {
      try {
          $perPage = $request->length;
          $skip = $request->start;
          $take = $request->length;

          // Base query excluding current user and Super Admin
          $query = Admin::where('id', '!=', Auth::guard('admin')->user()->id)
              ->where('id', '!=', 1);

          // Handle ordering from DataTables
          if ($request->has('order')) {
              $columnIndex = $request->input('order.0.column');
              $columnName = $request->input("columns.$columnIndex.data");
              $direction = $request->input('order.0.dir', 'desc');

              // Whitelisted sortable columns (must be DB fields)
              $sortable = ['first_name', 'last_name', 'email', 'status', 'created_by', 'created_at', 'updated_at'];

              if (in_array($columnName, $sortable)) {
                  $query->orderBy($columnName, $direction);
              } else {
                  $query->orderBy('created_at', 'desc');
              }
          } else {
              $query->orderBy('created_at', 'desc');
          }

          // Get total records before pagination
          $total = $query->count();

          // Apply pagination
          $admins = $query->skip($skip)->take($take)->get();

          // Return DataTable response
          return datatables()->of($admins)
              ->addColumn('checkbox', function ($data) {
                  return '<input type="checkbox" name="student_checkbox[]" class="student_checkbox" value="' . $data->id . '" />';
              })
              ->editColumn('status', function ($data) {
                  $inactive_url = route('admin.block', $data->id);
                  $active_url = route('admin.active', $data->id);
                  $cls = Common::hasPermission(config('settings.admin_modules.admin_users'), config('settings.permissions.edit')) ? 'changeStatus' : '';

                  if ($data->status == "active") {
                      return '<a href="javascript:void(0)" class="active-status ' . $cls . '" data-url="' . $inactive_url . '" title="Click here to deactivate"><span class="badge badge-success">Active</span></a>';
                  } else {
                      return '<a href="javascript:void(0)" class="inactive-status ' . $cls . '" data-url="' . $active_url . '" title="Click here to activate"><span class="badge badge-danger">Inactive</span></a>';
                  }
              })
              ->addColumn('name', function ($data) {
                  return ucwords($data->first_name . ' ' . $data->last_name);
              })
              ->addColumn('role_name', function ($data) {
                  $role = Role::find($data->role_id);
                  return $role ? $role->name : 'Super Admin';
              })
              ->addColumn('action', function ($data) {
                  $edit_url = route('admin.edit', $data->id);
                  $delete_url = route('admin.destroy', $data->id);

                  $actions = '<div class="btn-group">';
                  if (Common::hasPermission(config('settings.admin_modules.admin_users'), config('settings.permissions.edit'))) {
                      $actions .= '<a title="Edit" class="btn btn-info mx-1 btn-sm" href="' . $edit_url . '"><i class="fas fa-pencil-alt"></i></a>';
                  }
                  if (Common::hasPermission(config('settings.admin_modules.admin_users'), config('settings.permissions.delete'))) {
                      $actions .= '<a title="Delete" class="btn btn-danger mx-1 btn-sm action-delete" href="JavaScript:void(0);" data-url="' . $delete_url . '"><i class="fas fa-trash"></i></a>';
                  }
                  $actions .= '</div>';
                  return $actions;
              })
              ->rawColumns(['checkbox', 'status', 'action']) // only the HTML built here; stored text (names) stays escaped
              ->setTotalRecords($total)
              ->make(true);

      } catch (\Exception $e) {
          \Log::emergency("File: " . $e->getFile());
          \Log::emergency("Line: " . $e->getLine());
          \Log::emergency("Message: " . $e->getMessage());
          return response()->json(['error' => 'Failed to load admin data'], 500);
      }
  }


  public function checkEmailExists( Request $request )
  {
    try {
      if( isset( $request->id ) ) {
        $admin = Admin::withTrashed()->where([
          [ 'email', $request->email ],
          [ 'id', '!=', $request->id ]
        ])->first();
      } else {
        $admin = Admin::withTrashed()->where( 'email', $request->email )->first();
      }

      if( !empty( $admin ) ) {
        echo "false";
      } else {
        echo "true";
      }
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
    }
  }

  public function create()
  {
    try {
      $admin = new Admin();
      $isNew = 1;
      $roles = Role::where('status', 'active')->get();
      return view('admin.admins.create')->with(compact(
        'admin',
        'isNew',
        'roles'
      ));
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
    }
  }

  public function store(Request $request)
  {
    $this->assertAssignableRole($request->input('role_id'));
    // QA M3-L2: same password rule as change password, plus name and a unique email (was only the DB's unique key).
    $v = \Validator::make($request->all(), [
      'first_name' => 'required|string|max:255',
      'last_name' => 'nullable|string|max:255',
      'email' => 'required|email|max:255|unique:admins,email',
      'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::min(12)->mixedCase()->numbers()->uncompromised()],
    ]);
    if ($v->fails()) {
      return response()->json(['success' => false, 'msg' => $v->errors()->first()]);
    }
    try {
      $input = $request->except(['_token']);
      if (Auth::guard('admin')->user()->type !== 'super') {
        $input['type'] = 'sub';
      }

      $input['password'] = bcrypt($input['password']);
      $input['status'] = 'active';
      $admin = Admin::create($input);
      if ($admin) {
        // Security hardening (S4): the registration email below still
        // sends this password in plaintext (fixing that outright needs a
        // set-password-link redesign, separate scope) — force a change at
        // first login so nobody keeps using a password someone else set.
        // Direct property assignment, not mass assignment — the field is
        // deliberately not in $fillable.
        $admin->must_change_password = true;
        $admin->save();
      }

      if($admin){
        $admin->sendAdminRegistrationEmail($admin,($request['password']));
      }

      $response['success'] = true;
      $response['redirect_url'] = route('admin.index');
      $response['msg'] = __('messages.addSuccess', ['name' => 'Admin']);
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }

  public function changePassword(Request $request)
  {
    try {
      // IDOR fix: this used to trust $request->admin_id, letting any
      // logged-in admin change any other admin's password. Always use
      // the authenticated session's own id.
      $admin = Admin::where( 'id', Auth::guard('admin')->id() )->first();
      // Wrong old passwords count toward the shared lockout; locked = refused even with the right one.
      if (Common::isAccountLocked($admin)) {
        return response()->json(['success' => false, 'msg' => 'Too many wrong passwords. Please try again in a few minutes.']);
      }
      if (!$request->filled('old_pass') || !\Hash::check($request->old_pass, $admin->password)) {
        Common::registerFailedLogin($admin);
        return response()->json(['success' => false, 'msg' => 'Old password is incorrect.']);
      }
      Common::registerSuccessfulLogin($admin);
      // Same policy as the admin reset flow — a missing field used to hash an empty password.
      $check = \Validator::make($request->all(), [
        'password' => ['required', 'different:old_pass', \Illuminate\Validation\Rules\Password::min(12)->mixedCase()->numbers()->uncompromised()],
        'password_confirm' => ['required', 'same:password'],
      ], [
        'password.different' => 'New password must be different from the old password.',
        'password_confirm.same' => 'Confirm password must match the new password.',
      ]);
      if ($check->fails()) {
        return response()->json(['success' => false, 'msg' => $check->errors()->first()]);
      }
      $admin->password = bcrypt($request->password);
      $admin->must_change_password = false;
      $admin->save();

      Auth::guard('admin')->logout();

      $response['success'] = true;
      $response['redirect_url'] = route('admin.loginindex');
      $response['msg'] = __('messages.changeSuccess', ['name' => 'Password']);
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = 'An error occurred. Please try again later.';
      return response()->json($response);
    }
  }

  public function edit($id)
  {
    try {
      $admin = Admin::where('id','!=',1)->findOrFail($id);
      $isNew = 0;
      $roles = Role::where('status', 'active')->get();
      return view('admin.admins.create')->with(compact('admin','isNew','roles'));
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
      // Redirect to a 404 error page
      abort(404);
    }
  }

  /**
   * Target of an edit/status change from the Admin Users screen. Admin id 1 is never changed here (edit() already
   * hides it); a non-super admin can't change a super admin, nor their own status. Called outside each method's
   * try/catch, which would otherwise swallow the 403.
   */
  /** A non-super admin may only give a role whose every permission they hold themselves: they can delegate, not hand out (or take) more. */
  private function assertAssignableRole($roleId): void
  {
    abort_if(!$this->roleWithinCaller($roleId), 403, 'You can only assign a role with permissions you hold yourself.');
  }

  /** Every permission of the role is one the caller holds (always true for a super admin or no role). */
  private function roleWithinCaller($roleId): bool
  {
    if (!$roleId || Auth::guard('admin')->user()->type === 'super') {
      return true;
    }
    return !\App\Models\AdminRoleModulePermission::where('role_id', $roleId)->with('module_permission')->get()
      ->contains(fn ($p) => !$p->module_permission || !Common::hasPermission($p->module_permission->module_id, $p->module_permission->permission_id));
  }

  private function editableAdmin($id, bool $statusChange = false): Admin
  {
    $caller = Auth::guard('admin')->user();
    $target = Admin::findOrFail($id);
    abort_if($target->id == 1 || ($caller->type !== 'super' && ($target->type === 'super' || ($statusChange && $target->id == $caller->id))), 403);
    // Audit run-3 M7: a non-super editor can't change (e.g. reset the email / password of) an admin whose role
    // carries permissions the editor doesn't hold — that would be a way into the broader role.
    abort_if($caller->type !== 'super' && !$this->roleWithinCaller($target->role_id), 403, 'This admin has permissions you do not hold.');
    return $target;
  }

  /** Delete targets: as editableAdmin() for a status change, and never the caller themselves — super admins included. */
  private function deletableAdmin($id): Admin
  {
    $target = $this->editableAdmin($id, true);
    abort_if($target->id == Auth::guard('admin')->id(), 403, 'You cannot delete your own account.');
    return $target;
  }

  public function update(Request $request, $id)
  {
    $admin = $this->editableAdmin($id);
    $this->assertAssignableRole($request->input('role_id'));
    try {
      $input = $request->only(['first_name', 'middle_name', 'last_name', 'email', 'role_id']);
      if (Auth::guard('admin')->user()->type === 'super') {
        $input += $request->only(['type']);
      }
      if ($request->filled('password')) {
        $input['password'] = bcrypt($request->password);
      }

      $admin->update($input);

      $response['success'] = true;
      $response['msg'] = __('messages.updateSuccess', ['name' => 'Admin']);
      $response['redirect_url'] = route('admin.index');
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }

  public function destroy($id)
  {
    $admin = $this->deletableAdmin($id);   // audit run-3 M6: was any admin but id 1 — other super admins and the caller too
    try {
      $admin->email = base64_encode($admin->email);
      $admin->save();
      $admin->delete();

      $response['success'] = true;
      $response['msg'] = __('messages.deleteSuccess', ['name' => 'Admin']);
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }

  public function block($id)
  {
    $data = $this->editableAdmin($id, true);
    try {
      $data->status ='inactive';
      $data->save();

      $response['success'] = true;
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = true;
      return response()->json($response);
    }
  }

  public function active($id)
  {
    $data = $this->editableAdmin($id, true);
    try {
      $data->status ='active';
      $data->save();

      $response['success'] = true;
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }

  public function massremove(Request $request)
  {
    // Audit run-3 M6: the same rules as a single delete, per admin (outside the catch, so a refusal is a 403).
    $data = collect((array) $request->input('id'))->map(fn ($id) => $this->deletableAdmin($id));
    try {

      foreach ($data as $key => $value) {
        $value->email = Common::generateUniqueCode(35, 'admins', 'email');
        $value->save();
        $value->delete();
      }

      $response['success'] = true;
      $response['msg'] = 'Admins deleted';
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }
}
