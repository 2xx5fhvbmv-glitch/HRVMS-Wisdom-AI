<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\PeopleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Mobile: the caller's own emergency contacts (several). The first one is the old flat emergency contact. */
class EmergencyContactController extends Controller
{
    private function employee()
    {
        $employee = Auth::guard('api')->user()?->GetEmployee;
        abort_unless($employee, 404, 'Employee not found');
        return $employee;
    }

    public function index()
    {
        return response()->json(['success' => true, 'data' => PeopleService::emergencyContacts($this->employee())]);
    }

    public function store(Request $request)
    {
        $employee = $this->employee();
        $id = PeopleService::saveEmergencyContact($employee, $request->validate(PeopleService::CONTACT_RULES));
        return response()->json(['success' => true, 'message' => 'Emergency contact saved.', 'id' => $id], 201);
    }

    public function update(Request $request, $id)
    {
        $employee = $this->employee();
        PeopleService::saveEmergencyContact($employee, $request->validate(PeopleService::CONTACT_RULES), (int) $id);
        return response()->json(['success' => true, 'message' => 'Emergency contact updated.']);
    }

    public function destroy($id)
    {
        PeopleService::deleteEmergencyContact($this->employee(), (int) $id);
        return response()->json(['success' => true, 'message' => 'Emergency contact removed.']);
    }
}
