<?php

namespace App\Http\Controllers\Resorts\People\Employee;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\PeopleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** HR (employee profile page): an employee's emergency contacts. Same HR gate as the flat emergency-contact edit. */
class EmergencyContactController extends Controller
{
    private function employee($employeeId): Employee
    {
        abort_unless(Common::canManageEmployeeRecords(), 403, 'Unauthorized action.');
        return Employee::where('resort_id', Auth::guard('resort-admin')->user()->resort_id)->findOrFail((int) $employeeId);
    }

    public function index($employeeId)
    {
        return response()->json(['success' => true, 'data' => PeopleService::emergencyContacts($this->employee($employeeId))]);
    }

    public function store(Request $request, $employeeId)
    {
        $employee = $this->employee($employeeId);
        $data = $request->validate(PeopleService::CONTACT_RULES + ['id' => 'nullable|integer']);
        $id = PeopleService::saveEmergencyContact($employee, $data, isset($data['id']) ? (int) $data['id'] : null);
        return response()->json(['success' => true, 'message' => 'Emergency contact saved.', 'id' => $id]);
    }

    public function destroy($employeeId, $id)
    {
        PeopleService::deleteEmergencyContact($this->employee($employeeId), (int) $id);
        return response()->json(['success' => true, 'message' => 'Emergency contact removed.']);
    }
}
