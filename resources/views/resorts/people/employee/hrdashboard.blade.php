@extends('resorts.layouts.app')
@section('page_tab_title' ,"Dashboard")

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    /* Same requested push as the Payroll / Talent Acquisition dashboards —
       extra breathing room between the hero and the KPI row below it,
       scoped to this page (.page-hedding's own margin-bottom is shared by
       every page's hero). padding-bottom, not margin: adjacent sibling
       margins collapse to the larger of the two rather than summing.
       Below Bootstrap's sm breakpoint the extra padding pushes the KPI
       row's first card into the teal hero curve's rounded bottom-left
       corner (body::before, border-radius 0 0 50px 50px) — same collision
       found on Payroll — neutralized below 576px. */
    #people-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #people-hero { padding-bottom: 0; }
    }
</style>
    <div class="body-wrapper pb-5">
        <div class="container-fluid">
            <div class="page-hedding" id="people-hero">
                <div class="row  g-3">
                    <div class="col-auto">
                        <div class="page-title">
                            <span>People</span>
                            <h1>Dashboard</h1>
                        </div>
                    </div>
                    <div class="col-auto ms-auto">
                        <a class="wai-btn wai-btn-primary @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif" href="{{route('people.employees')}}" >View Employees</a>
                    </div>
                </div>
            </div>

            @include('resorts.people.employee.partials.workforce-health')
            <div class="row g-3 g-xxl-4 card-heigth">
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card dashboard-boxcard timeAttend-boxcard">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-0  fw-500">Total Active Employee</p>
                                <strong>{{$total_active_employees ?? 0}}</strong>
                            </div>
                            <a href="{{route('people.employees')}}">
                                <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                            </a>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card dashboard-boxcard timeAttend-boxcard">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-0  fw-500">Total Inactive Employee</p>
                                <strong>{{$total_inactive_employees ?? 0}}</strong>
                            </div>
                            <a href="{{route('people.employees')}}">
                                <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                            </a>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card dashboard-boxcard timeAttend-boxcard">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-0  fw-500">Total New Hires</p>
                                <strong>{{$total_new_hired ?? 0}}</strong>
                            </div>
                            <a href="{{route('people.employees')}}">
                                <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                            </a>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card dashboard-boxcard timeAttend-boxcard">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-0  fw-500">Expected Employee</p>
                                <strong>{{$expected_employees ?? 0}}</strong>
                            </div>
                            <a href="{{route('people.employees')}}">
                                <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-lg-3 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card">
                        <div class="card-title">
                            <h3>Employee Type</h3>
                        </div>
                        <div class="incident-chart mb-md-3 mb-2">
                            <canvas id="myDoughnutChart" data-male="{{$male_emp}}" data-female="{{$female_emp}}"></canvas>
                        </div>
                        <div class="row g-2 justify-content-center">
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-theme"></span>Female
                                </div>
                            </div>
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-themeSkyblue"></span>Male
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-9">
                    <div class="card">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3 class="text-nowrap">Distribution by department</h3>
                                </div>
                                <div class="col-auto">
                                    <select class="form-select dd-native-select" aria-label="Default select example" id="divisionFilter">
                                        <option value="" selected>All Divisions</option>
                                        @if($resort_divisions)
                                            @foreach($resort_divisions as $division)
                                                <option value="{{$division->id}}">{{$division->name}}</option>
                                            @endforeach
                                        @endif
                                    </select>
                                    <div class="dd" data-target="#divisionFilter">
                                        <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="dd-lbl">All Divisions</span>
                                            <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                        </button>
                                        <div class="dd-panel" role="listbox" aria-label="Division">
                                            <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a division…"></div>
                                            <div class="dd-scroll">
                                                <div class="dd-item active" role="option" data-value=""><span class="dd-nm">All Divisions</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                @if($resort_divisions)
                                                    @foreach($resort_divisions as $division)
                                                        <div class="dd-item" role="option" data-value="{{$division->id}}"><span class="dd-nm">{{$division->name}}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    @endforeach
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <canvas id="myBarChart" width="1244" height="263"></canvas>
                    </div>
                </div>

                <div class="col-xl-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card">
                        <div class="card-title">
                            <h3>Location-Wise Employee</h3>
                        </div>
                        <div class="locationEmp-chart mb-md-3 mb-2">
                            <canvas id="locationEmpChart" width="328" height="328" data-resort="{{ $resortLocationCount ?? 0 }}" data-male="{{ $maleLocationCount ?? 0 }}"></canvas>
                        </div>
                        <div class="row g-2 justify-content-center ">
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-theme"></span>Organization
                                </div>
                            </div>
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-themeSkyblue"></span>Malé
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employees',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-localPeopleEmp">
                        <div class="card-title">
                            <h3>Local vs Xpat employees</h3>
                        </div>
                        <div class="two-progressbar mb-3">
                            <div class="progress-container blue" id="localProgress" data-bs-toggle="tooltip" data-bs-placement="bottom" title="Local Staff">
                                <svg class="progress-circle" viewBox="0 0 120 120">
                                    <circle class="progress-background" cx="60" cy="60" r="54"></circle>
                                    <circle class="progress" cx="60" cy="60" r="54"></circle>
                                </svg>
                            </div>
                            <div class="progress-container skyblue" id="xpatProgress" data-bs-toggle="tooltip" data-bs-placement="bottom" title="Xpat Staff">
                                <svg class="progress-circle" viewBox="0 0 120 120">
                                    <circle class="progress-background" cx="60" cy="60" r="54"></circle>
                                    <circle class="progress" cx="60" cy="60" r="54"></circle>
                                </svg>
                            </div>
                        </div>
                        <div class="row g-2 justify-content-center">
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-theme"></span>Local
                                </div>
                            </div>
                            <div class="col-auto">
                                <div class="doughnut-label">
                                    <span class="bg-themeSkyblue"></span>Xpat
                                </div>
                            </div>
                        </div>
                    </div>
                </div>


                
                <div class="col-xl-6 col-12">
                    <div class="card">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Announcements</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.announcement.create')}}" class="btn btn-themeBlue btn-sm">
                                        <i class="fa-solid fa-plus me-2"></i>
                                        Create Announcement
                                    </a>
                                </div>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table id="announcementsTable" class="table-lableNew table-totalAnnPeopleEmp w-100">
                                <thead>
                                    <tr>
                                        <th>Emp ID</th>
                                        <th>Employee Name</th>
                                        <th>Category</th>
                                        <th>Date Published</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($announcements as $announcement)
                                            <tr>
                                                <td>#{{ $announcement->employee->Emp_id ?? 'N/A' }}</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle">
                                                            <img src="{{ Common::getResortUserPicture($announcement->employee->Admin_Parent_id ?? null); }}" alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">
                                                            {{ $announcement->employee->resortAdmin->full_name ?? 'N/A' }}
                                                        </span>
                                                    </div>
                                                </td>
                                                <td>{{ $announcement->category->name ?? 'N/A' }}</td>
                                                <td>{{ $announcement->published_date ? Carbon\Carbon::parse($announcement->published_date)->format('d M Y') : 'N/A' }}</td>
                                                <td>
                                                    @php
                                                        $statusClass = match($announcement->status) {
                                                            'Published' => 'badge-blue',
                                                            'Scheduled' => 'badge-themeYellow',
                                                            'Draft' => 'badge-themeSkyblue',
                                                            default => 'badge-secondary'
                                                        };
                                                    @endphp
                                                    <span class="badge {{ $statusClass }}">{{ $announcement->status }}</span>
                                                </td>
                                            </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                {{-- Announcements summary card (Total Published + category
                     counts) hidden for now (per request).
                <div class="col-xl-3 col-lg-4 col-md-5 ">
                    <div class="card card-annoPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Announcements</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.announcements')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="leaveUser-main">
                            <div class="leaveUser-bgBlock">
                                <h6>Total Announcements Published</h6>
                                <strong>{{ $totalPublished }}</strong>
                            </div>
                            <div class="table-responsive">
                                <table class="table-lableNew table-totalAnnSPeopleEmp w-100">
                                    <tbody>
                                        @if($categoryCounts)
                                            @foreach($categoryCounts as $category)
                                                <tr>
                                                    <td>{{ $category->name }}</td>
                                                    <th>{{ $category->announcement_count }}</th>
                                                </tr>
                                            @endforeach
                                        @endif
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                --}}

                <div class="col-12 @if(App\Helpers\Common::checkRouteWisePermission('people.exit-clearance',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-exitInterviewPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                        <h3>Exit Interview</h3>
                                </div>
                                <div class="col-auto ms-auto">
                                        <h6 class="fw-600" id="resignationCount"></h6>
                                </div>
                                {{-- Date-range calendar filter hidden for now (per request).
                                <div class="col-auto">
                                        <input type="text"
                                        class="form-control form-control-small datepicker" id="depDate" placeholder="Select Duration" autocomplete="off" readonly style="background:#fff; cursor:pointer;">
                                </div>
                                --}}
                                <div class="col-auto">
                                        <select class="form-select form-select-large dd-native-select" aria-label="Default select example" id="exitDeptSelect">
                                        {{-- Empty value = no department filter; controller's
                                             `if ($departmentId)` then aggregates across all
                                             departments. --}}
                                        <option value="" selected>All Departments</option>
                                        @foreach($departments as $department)
                                            <option value="{{$department->id}}">{{$department->name}}</option>
                                        @endforeach
                                        </select>
                                        <div class="dd" data-target="#exitDeptSelect">
                                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                <span class="dd-lbl">All Departments</span>
                                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                            </button>
                                            <div class="dd-panel" role="listbox" aria-label="Department">
                                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a department…"></div>
                                                <div class="dd-scroll">
                                                    <div class="dd-item active" role="option" data-value=""><span class="dd-nm">All Departments</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    @foreach($departments as $department)
                                                        <div class="dd-item" role="option" data-value="{{$department->id}}"><span class="dd-nm">{{$department->name}}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                </div>

                            </div>
                        </div>

                        <div class="row g-md-3 g-2 g-xxl-4" id="exitInterviewCards">
                            {{-- <div class="col-xl-3 col-sm-6">
                                <div class="bg-themeGrayLight h-100">
                                        <h6 class="fw-600 mb-3">Top Reasons for Leaving</h6>
                                        <canvas id="myBarReasonsChart" width="349" height="199"></canvas>
                                </div>
                            </div>
                            <div class="col-xl-3 col-sm-6">
                                <div class="bg-themeGrayLight h-100">
                                        <h6 class="fw-600 mb-3">Turnover Trends</h6>
                                        <canvas id="myLineChart" width="365" height="199"></canvas>
                                        <!-- <canvas id="myBarTurnTrendChart" width="1244" height="263"></canvas> -->
                                </div>
                            </div>
                            <div class="col-xl-6">
                                <div class="bg-themeGrayLight h-100">
                                        <h6 class="fw-600 mb-3">Attrition Rates</h6>
                                        <canvas id="myBarAttrRateChart" width="824" height="199"></canvas>
                                </div>
                            </div> --}}
                        </div>
                    </div>
                </div>
                
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.salary-increment.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-salaryIncrePeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3 class="text-nowrap">Salary Increment & Alignment</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.salary-increment.grid-index')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="row w gx-xxl-4  g-2 mb-3">
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Number Of Employees Shortlisted</h6>
                                    <strong>{{$totalSalaryIncrementShortListedEmp->count()}}</strong>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Current Basic Salary</h6>
                                    <strong>{{$SLE_basic_salary}}</strong>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Proposed Increment Amount</h6>
                                    <strong>{{$totalProposedIncrementAmount}}</strong>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Average Increment Percentage</h6>
                                    <strong>{{$averageIncrementPercentage}}%</strong>
                                </div>
                            </div>
                        </div>
                        <h6 class="fw-600 mb-3">Increment Status Breakdown</h6>
                        <canvas id="myBarsalaryIncreChart" width="800" height="199"></canvas>
                    </div>
                </div>
                <div class="col-lg-6  @if(App\Helpers\Common::checkRouteWisePermission('people.promotion.dashboard',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-promotionPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Promotion</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.promotion.list')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="row gx-xl-4 g-2 mb-3">
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Promotions</h6>
                                    <strong>{{$total_promotions ?? 0 }}</strong>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Avg. Salary Increase</h6>
                                    <strong>{{$average_salary_increase}}%</strong>
                                </div>
                            </div>
                        </div>
                        <h6 class="fw-600 mb-3">Recent Promotions</h6>
                        <div class="table-responsive">
                            <table class="table-lableNew table-recentPromoPeopleEmp w-100">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Employee Name</th>
                                        <th>Department</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @if(isset($recent_promotions) && count($recent_promotions)>0)
                                        @foreach($recent_promotions as $promotion)
                                            <tr>
                                                <td>{{$promotion->employee->Emp_id ?? 'N/A'}}</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle">
                                                            <img src="{{Common::getResortUserPicture($promotion->employee->Admin_Parent_id ?? null)}}" alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">{{$promotion->employee->resortAdmin->full_name ?? 'N/A'}}</span>
                                                    </div>
                                                </td>
                                                <td>{{$promotion->employee->department->name ?? 'N/A'}}</td>
                                                <td>
                                                    @php
                                                        echo match ($promotion->status) {
                                                            'Approved' => '<span class="badge badge-themeSuccess">Approved</span>',
                                                            'Rejected' => '<span class="badge badge-themeDanger">Rejected</span>',
                                                            'On Hold'  => '<span class="badge badge-themeSkyblue">On Hold</span>',
                                                            default    => '<span class="badge badge-themeWarning">Pending</span>',
                                                        };
                                                    @endphp
                                                </td>
                                            </tr>
                                        @endforeach
                                    @else
                                        <tr>
                                            <td colspan="4">No Recent Promotions Found.</td>
                                        </tr>
                                    @endif
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.info-update.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-infoUpdatePeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Info Update Requests</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.info-update.index')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="leaveUser-main">

                            @foreach($employeeInfoUpdateRequest as $emp_info)
                                @php
                                    // getResortUserPicture is null-safe and AWS-aware;
                                    // GetAdminResortProfile fatals when Admin_Parent_id
                                    // is null and only builds a local-disk path.
                                    $profilePicture = App\Helpers\Common::getResortUserPicture($emp_info->employee->Admin_Parent_id ?? null);
                                @endphp
                                <div class="leaveUser-block">
                                        <div class="img-circle">
                                            <img src="{{$profilePicture}}" alt="user" class="img-fluid" />
                                        </div>
                                        <div>
                                            <h6 title="{{$emp_info->employee->resortAdmin->id ?? ''}}">{{@$emp_info->employee->resortAdmin->full_name}}</h6>
                                            <p>{{$emp_info->title}}</p>
                                        </div>
                                        <div>
                                            @if($emp_info->status == 'Pending')
                                                <a href="{{route('people.info-update.show',$emp_info->id)}}"  data-bs-toggle="modal" data-bs-target="#reqApproval-modal" class="a-linkTheme open-ajax-modal">Update</a>
                                                <a href="#" class="a-linkDanger"  data-bs-toggle="modal" data-id="{{$emp_info->id}}" data-bs-target="#reqReject-modal" >Reject</a>
                                            @else
                                                <a href="#" class="@if($emp_info->status == 'Approved') a-linkTheme @else a-linkDanger @endif" >{{$emp_info->status}}</a>
                                            @endif
                                        </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.probation',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-probationPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Probation</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.probation')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="row g-xxl-4 g-md-3 g-2 mb-3">
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock h-100">
                                    <div class="d-flex">
                                        <h6>Total Employees On Probation</h6>
                                        <strong>{{$probationalEmployees ?? 0}}</strong>
                                    </div>
                                    <div class="w-100 text-center">
                                        <div class="row  g-xxl-4 g-md-2 g-2 ">
                                            <div class="col">
                                                <p class="fw-500">Active</p>
                                                <strong>{{$activeProbationCount ?? 0}}</strong>
                                            </div>
                                            <div class="col">
                                                <p class="fw-500">Failed</p>
                                                <strong>{{$failedProbationCount ?? 0}}</strong>
                                            </div>
                                            <div class="col">
                                                <p class="fw-500">Completed</p>
                                                <strong>{{$completedProbationCount ?? 0}}</strong>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock flex-nowrap">
                                    <h6>Ending In The Next 30 Days</h6>
                                    <strong>{{$count30 ?? 0}}</strong>
                                </div>
                                <div class="leaveUser-bgBlock flex-nowrap">
                                    <h6>Ending In The Next 15 Days</h6>
                                    <strong>{{$count15 ?? 0}}</strong>
                                </div>
                                <div class="leaveUser-bgBlock flex-nowrap">
                                    <h6>Ending In The Next 7 Days</h6>
                                    <strong>{{$count7 ?? 0}}</strong>
                                </div>
                            </div>
                        </div>
                        <h6 class="fw-600 mb-2">Training Completion Rate</h6>
                        <div>
                            <div class="d-flex align-items-center  mb-lg-2 mb-1">
                                <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                    <div class="progress-bar" role="progressbar" style="width: {{ $trainingCompletionRate ?? 0 }}%" aria-valuenow="{{ $trainingCompletionRate ?? 0 }}"
                                        aria-valuemin="0" aria-valuemax="100">{{ $trainingCompletionRate ?? 0 }}%</div>
                                </div>
                                <span>{{ $trainingCompletionRate ?? 0 }}%</span>
                            </div>
                            <span>{{ $trainingCompletionRate ?? 0 }}% Complete</span>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.transfer.initiate',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-transferPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Transfer</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.transfer.list')}}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="row gx-xl-4 g-2 mb-3">
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock" id="total_transfer">
                                    <h6>Total Transfer Requests</h6>
                                    <strong>50</strong>
                                </div>
                                <div class="table-responsive">
                                    <table class="table-lableNew table-transferPeopleEmp w-100" id="transferStat">
                                        <tbody>
                                            <tr>
                                                <td>Pending Approvals</td>
                                                <th>06</th>
                                            </tr>
                                            <tr>
                                                <td>Approved Transfers</td>
                                                <th>01</th>
                                            </tr>
                                            <tr>
                                                <td>Rejected/On-Hold Transfers</td>
                                                <th>01</th>
                                            </tr>
                                            <tr>
                                                <td>Pending For Letter Dispatch</td>
                                                <th>01</th>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="transferEmp-chart mb-md-3 mb-2">
                                    <canvas id="transferEmpChart" width="328" height="328"></canvas>
                                </div>
                                <div class="row g-2 justify-content-center ">
                                    <div class="col-auto">
                                        <div class="doughnut-label">
                                            <span class="bg-theme"></span>Temporary
                                        </div>
                                    </div>
                                    <div class="col-auto">
                                        <div class="doughnut-label">
                                            <span class="bg-themeSkyblue"></span>Permanent
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.advance-salary.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-salaryadvPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3 class="text-nowrap">Salary advance and loan</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.advance-salary-repayment-tracker.index')}}" class="a-link">View Payroll Deduction Status</a>
                                </div>
                            </div>
                        </div>
                        <div class="row gx-xl-4 g-2">
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Salary Advance/Loan Requests</h6>
                                    <strong>{{$advanceSalary->count()}}</strong>
                                </div>
                                <div class="table-responsive">
                                    <table class="table-lableNew table-transferPeopleEmp w-100">
                                        <tbody>
                                            <tr>
                                                <td>Pending Guarantor Approval</td>
                                                <th>{{$guarantorCount}}</th>
                                            </tr>
                                            <tr>
                                                <td>Pending HR Approval</td>
                                                <th>{{$advanceSalary->where('hr_status','Pending')->count()}}</th>
                                            </tr>
                                            <tr>
                                                <td>Pending Approval By Finance</td>
                                                <th>{{$advanceSalary->where('hr_status','Approved')->where('finance_status','Pending')->count()}}</th>
                                            </tr>
                                            <tr>
                                                <td>Pending Approval By GM</td>
                                                <th>{{$advanceSalary->where('finance_status','Approved')->where('gm_status','Pending')->count()}}</th>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Amount Scheduled For Repayment</h6>
                                    <strong>{{ $advanceSalaryRescheduleAmount }}</strong>
                                </div>
                                <div class="row g-2 align-items-center">
                                    <div class="col-xxl-auto col-lg-12 col-sm-auto">
                                        <div class="salaryadvPeopleEmp-chart">
                                            <canvas id="mySalaryChart"></canvas>
                                        </div>
                                    </div>
                                    <div class="col">
                                        <div class="row g-2 justify-content-center ">
                                            <div class="col-xxl-12 col-lg-auto col-sm-12 col-auto">
                                                <div class="doughnut-label">
                                                    <span class="bg-theme"></span>Salary Advance
                                                </div>
                                            </div>
                                            <div class="col-xxl-12 col-lg-auto col-sm-12 col-auto">
                                                <div class="doughnut-label">
                                                    <span class="bg-themeSkyblue"></span>Loan
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>
                <div class="col-lg-3 @if(App\Helpers\Common::checkRouteWisePermission('people.advance-salary-repayment-tracker.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-repayTrackPeopleEmp">
                        <div class="card-title">
                            <h3>Repayment Tracking</h3>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Total Active Repayment In Progress</h6>
                            <strong>{{$totalRepayment->where('recovery_status','In Progress')->count()}}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Total Active Repayment Scheduled</h6>
                            <strong>{{$totalRepayment->where('recovery_status','Scheduled')->count()}}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Total Active Repayment Complete</h6>
                            <strong>{{$totalRepayment->where('recovery_status','Completed')->count()}}</strong>
                        </div>
                    </div>
                </div>
                <div class="col-lg-9 @if(App\Helpers\Common::checkRouteWisePermission('people.exit-clearance',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-exitClearPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3 class="text-nowrap">Exit Clearance</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{route('people.exit-clearance')}}" class="a-link">View Exit Clearance</a>
                                </div>
                            </div>
                        </div>
                        <div class="exitClearPeopleEmp-block mb-2">{{$exit_interviews->where('status','!=','Pending')->count()}} employees require exit interviews</div>
                        <div class="row gx-xl-4 g-3 mb-3">
                            <div class="col-lg-4 col-sm-6">
                                <div class="leaveUser-bgBlock">
                                    <h6>Total Exits Initiated</h6>
                                    <strong>{{ $totalExitInitiated }}</strong>
                                </div>
                                <div class="leaveUser-bgBlock">
                                    <h6>Pending Departmental Clearances</h6>
                                    <strong>{{$ExitClearanceFormAssignments->where('assigned_to_type','department')->where('status','Pending')->count()}}</strong>
                                </div>
                                {{-- Pending Resignations — Awaiting MY Approval.
                                     Shown only when there's at least one row so the
                                     dashboard doesn't carry a permanent "0" block.
                                     Each name links straight to the show page where
                                     HR can click Approve / Reject. --}}
                                @if(($pendingResignationsForHrCount ?? 0) > 0)
                                    <div class="leaveUser-bgBlock border-danger">
                                        <h6>Resignations Awaiting Your Approval</h6>
                                        <strong class="text-danger">{{ $pendingResignationsForHrCount }}</strong>
                                        <ul class="list-unstyled mt-2 mb-0" style="font-size:12px;">
                                            @foreach($pendingResignationsForHr->take(5) as $r)
                                                <li class="mb-1">
                                                    <a href="{{ route('people.employee-resignation.show', ['id' => base64_encode($r->id)]) }}"
                                                       class="text-decoration-none">
                                                        <i class="fa-solid fa-arrow-right me-1"></i>
                                                        {{ optional(optional($r->employee)->resortAdmin)->full_name ?? 'Employee' }}
                                                        <span class="text-muted">
                                                            ({{ optional(optional($r->employee)->department)->name ?? '—' }})
                                                        </span>
                                                    </a>
                                                </li>
                                            @endforeach
                                            @if($pendingResignationsForHrCount > 5)
                                                <li class="mt-1">
                                                    <a href="{{ route('people.employee-resignation.index') }}"
                                                       class="text-decoration-none small">
                                                        + {{ $pendingResignationsForHrCount - 5 }} more — view all
                                                    </a>
                                                </li>
                                            @endif
                                        </ul>
                                    </div>
                                @endif
                                <h6 class="fw-600 mb-2">Exit Interview Completion Rate</h6>
                                @php
                                    // Only count exit interviews that are not 'Completed' (case-insensitive)
                                    $completedExitInterviews = $exit_interviews->filter(function($item) {
                                        return $item->status == 'Completed';
                                    })->count();

                                    $totalExitInterviews = $exit_interviews->count();
                                    $exitInterviewCompletionRate = $totalExitInterviews > 0
                                        ? round((($totalExitInterviews - $completedExitInterviews) / $totalExitInterviews) * 100)
                                        : 0;
                                @endphp
                                <div class="d-flex align-items-center  mb-lg-2 mb-1">
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: {{$exitInterviewCompletionRate}}%"
                                            aria-valuenow="{{$exitInterviewCompletionRate}}" aria-valuemin="0" aria-valuemax="100">{{$exitInterviewCompletionRate}}%</div>
                                    </div>
                                    <span>{{$exitInterviewCompletionRate}}%</span>
                                </div>
                            </div>
                            <div class="col-lg-4 col-sm-6">
                                <div class="table-responsive">
                                    <table class="table-lableNew table- w-100">
                                        <tbody>
                                            <tr>
                                                <td>Total Exit Interview Requests</td>
                                                <th>{{$exit_interviews->where('status','!=','complete')->count()}}</th>
                                            </tr>
                                            <tr>
                                                <td>Pending Exit Interviews</td>
                                                <th>{{$exit_interviews->where('status','Pending')->count()}}</th>
                                            </tr>
                                            <tr>
                                                <td>Full And Final Settlements Generated</td>
                                                <th>{{$exitClearances->where('full_and_final_settlement','yes')->count()}}</th>
                                            </tr>
                                            <tr>
                                                <td>Employment Certificates Issued</td>
                                                <th>{{$exitClearances->where('certificate_issue','yes')->count()}}</th>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-lg-4 ">
                                <h6 class="fw-600  mb-lg-3 mb-2">Exit Clearance Completion Rate</h6>
                                @php
                                        $_scopedDeptIds = \App\Helpers\Common::getScopedDepartmentIds();
                                        $departments = \App\Models\ResortDepartment::where('resort_id', $resort->resort_id)
                                            ->when(is_array($_scopedDeptIds), fn($q) => $q->whereIn('id', $_scopedDeptIds))
                                            ->get();
                                        $assignmentsByDept = $ExitClearanceFormAssignments->groupBy('department_id');
                                    @endphp

                                        @foreach($departments as $department)
                                            @php
                                                $deptAssignments = $assignmentsByDept->get($department->id, collect());
                                                $total = $deptAssignments->count();
                                                $completed = $deptAssignments->where('status', 'Completed')->count();
                                                $percentage = $total > 0 ? round(($completed / $total) * 100) : 0;
                                            @endphp
                                            @if($total > 0 )
                                                <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                                    <p>{{ $department->name }}</p>
                                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                                        <div class="progress-bar" role="progressbar" style="width: {{ $percentage }}%"
                                                            aria-valuenow="{{ $percentage }}" aria-valuemin="0" aria-valuemax="100">{{ $percentage }}%</div>
                                                    </div>
                                                    <span>{{ $percentage }}%</span>
                                                </div>
                                            @endif
                                        @endforeach
                                    
                                
                                {{-- <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                    <p>Finance</p>
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: 85%"
                                            aria-valuenow="85" aria-valuemin="0" aria-valuemax="100">85%</div>
                                    </div>
                                    <span>85%</span>
                                </div>
                                <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                    <p>Home</p>
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: 65%"
                                            aria-valuenow="65" aria-valuemin="0" aria-valuemax="100">65%</div>
                                    </div>
                                    <span>65%</span>
                                </div>
                                <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                    <p>Security</p>
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: 85%"
                                            aria-valuenow="85" aria-valuemin="0" aria-valuemax="100">85%</div>
                                    </div>
                                    <span>85%</span>
                                </div>
                                <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                    <p>HR</p>
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: 65%"
                                            aria-valuenow="65" aria-valuemin="0" aria-valuemax="100">65%</div>
                                    </div>
                                    <span>65%</span>
                                </div> --}}
                            </div>
                        </div>

                    </div>
                </div>
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employee-resignation.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-approvalsPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Approvals</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{ route('people.approvel.index') }}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Total Pending Approvals</h6>
                            <strong>{{ $approvalPending ?? 0 }}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Approved</h6>
                            <strong>{{ $approvalApproved ?? 0 }}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Held</h6>
                            <strong>{{ $approvalHeld ?? 0 }}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Rejected</h6>
                            <strong>{{ $approvalRejected ?? 0 }}</strong>
                        </div>
                        <div class="approvalsPeopleEmp-block">
                            <p>Oldest Pending Request</p>
                            <p><i>{{ $oldestPendingApproval ?? 'N/A' }}</i></p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('people.employee-resignation.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-resignationPeopleEmp">
                        <div class="card-title">
                            <h3>Resignation</h3>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Total Resignations</h6>
                            <strong>{{$total_resignations}}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Pending Clearance</h6>
                            <strong>{{ $ExitClearanceFormAssignments->where('assigned_to_type','department')->where('status','Pending')->count() }}</strong>
                        </div>
                        <div class="leaveUser-bgBlock">
                            <h6>Withdrew Resignation</h6>
                            <strong>{{$withdraw_resignations}}</strong>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6 @if(App\Helpers\Common::checkRouteWisePermission('people.liability.index',config('settings.resort_permissions.view')) == false) d-none @endif">
                    <div class="card card-liabilityTrackPeopleEmp">
                        <div class="card-title">
                            <div class="row g-md-2 g-1 align-items-center">
                                <div class="col">
                                    <h3>Liability Tracker</h3>
                                </div>
                                <div class="col-auto">
                                    <a href="{{ route('people.liability.index') }}" class="a-link">View All</a>
                                </div>
                            </div>
                        </div>
                        <div class="leaveUser-bgBlock mb-md-3 mb-2">
                            <h6>Total Estimated Liability</h6>
                            <div>
                                <strong>{{ Common::formatCurrency($liabilityEstimated, 'USD', 2) }}</strong>
                                <span>({{ $liabilityYear }})</span>
                            </div>
                        </div>

                        <div class="row g-md-4 g-2">
                            <div class="col-sm-6">
                                <div class="bg-themeGrayLight">
                                    <h6 class="fw-600 mb-2">Monthly Deduction Trend</h6>
                                    <div class="table-responsive">
                                        <table class="table-lableNew  w-100">
                                            <tbody>
                                                @forelse($liabilityMonthlyTrend as $row)
                                                <tr>
                                                    <td>{{ $row['month'] }}</td>
                                                    <th>{{ Common::formatCurrency($row['paid'], 'USD', 2) }}</th>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="2">No payments recorded</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <h6 class="fw-600 mb-2">Actual Payments Made</h6>
                                <div class="d-flex align-items-center  mb-lg-3 mb-2">
                                    <div class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: {{ $liabilityPaidPercent }}%"
                                            aria-valuenow="{{ $liabilityPaidPercent }}" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                    <span>{{ Common::formatCurrency($liabilityActualPaid, 'USD', 2) }}</span>
                                </div>
                                <h6 class="fw-600 mb-2">Manual Adjustments</h6>
                                <p>No manual adjustments recorded</p>
                            </div>
                            <div class="col-12">
                                <h6 class="fw-600 mb-md-2 mb-1">Estimation vs. Actual Comparison</h6>
                                <div class="table-responsive">
                                    <table class="table-lableNew table-liabilityTrackPeopleEmp w-100">
                                        <thead>
                                            <tr>
                                                <th>Cost Category</th>
                                                <th>Estimated Cost</th>
                                                <th>Actual Cost</th>
                                                <th>Remaining Liability</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse($liabilityCostComparison as $row)
                                            <tr>
                                                <td>{{ $row['category'] }}</td>
                                                <td>{{ Common::formatCurrency($row['estimated'], 'USD', 2) }}</td>
                                                <td>{{ Common::formatCurrency($row['actual'], 'USD', 2) }}</td>
                                                <td>
                                                    <span class="{{ $row['remaining'] < 0 ? 'text-themeDanger' : 'text-themeSuccess' }}">
                                                        {{ Common::formatCurrency($row['remaining'], 'USD', 2) }}
                                                    </span>
                                                </td>
                                            </tr>
                                            @empty
                                            <tr>
                                                <td colspan="4">No cost data available</td>
                                            </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>


    {{--START info Update And Reject Modal Code --}}
        
    <div class="modal fade" id="reqApproval-modal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-reqApproval">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="staticBackdropLabel">Request Approval</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div id="ajax-modal-body">
                    
                </div>
                
            </div>
        </div>
    </div>

    <div class="modal fade" id="reqReject-modal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-reqReject">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Reason for Rejection</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form action="{{route('people.info-update.request-rejected')}}" id="requestRejected">
                        @csrf
                        <input type="hidden" name="id" value="">
                        <input type="hidden" name="status" value="rejected">
                        <textarea id="rejectionReason" class="form-control" name="reject_reason" rows="3" placeholder="Enter a reason (required)" required></textarea>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn eb-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" id="confirmRejectBtn" class="btn eb-btn-critical">Reject</button>
                </div>
                
            </div>
        </div>
    </div>
    {{--END info Update And Reject Modal Code --}}

@include('resorts._emotional_buttons_v2_styles')
@endsection

@section('import-css')
@include('resorts._dropdown_styles')
@endsection

@section('import-scripts')
<script> 
    let myBarChart = null;  // Declare chart variable globally
    let transferEmpChart = null; // store chart instance globally


    $(document).ready(function() {
        $('.select2t-none').select2();

        // Announcements table — paginate at 4 rows per page.
        if ($.fn.DataTable && $('#announcementsTable').length) {
            $('#announcementsTable').DataTable({
                pageLength: 4,
                lengthChange: false,
                searching: false,
                ordering: false,
                info: true,
                autoWidth: false,
                language: { emptyTable: 'No announcements found.' }
            });
        } 

                $(function() {  
                    let startOfMonth = moment().startOf('month').format('YYYY-MM-DD');
                    let endOfMonth = moment().endOf('month').format('YYYY-MM-DD');
                    $('#depDate').daterangepicker({
                        autoUpdateInput: true,
                        startDate: startOfMonth,
                        endDate: endOfMonth,
                        minDate: moment().subtract(1, 'year').format('YYYY-MM-DD'), // Allow dates from 1 year ago
                        maxDate: moment().add(1, 'year').format('YYYY-MM-DD'), // Allow dates up to 1 year in future
                        showDropdowns: true, // Enable month/year dropdowns
                        locale: {
                            cancelLabel: 'Clear',
                            format: 'YYYY-MM-DD'
                        },
                        ranges: {
                           'Today': [moment(), moment()],
                           'Yesterday': [moment().subtract(1, 'days'), moment().subtract(1, 'days')],
                           'Last 7 Days': [moment().subtract(6, 'days'), moment()],
                           'Last 30 Days': [moment().subtract(29, 'days'), moment()],
                           'This Month': [moment().startOf('month'), moment().endOf('month')],
                           'Next Month': [moment().add(1, 'month').startOf('month'), moment().add(1, 'month').endOf('month')],
                           'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]
                        }
                    });
                    $('#depDate').val(startOfMonth + ' to ' + endOfMonth);

                    let $deptSelect = $('#exitDeptSelect');
                    if ($deptSelect.find('option').length > 0) {
                        $deptSelect.val($deptSelect.find('option:first').val());
                    }

                    // Fetch data on load
                    fetchExitInterviewData();

                    $('#depDate').on('apply.daterangepicker', function(ev, picker) {
                        $(this).val(picker.startDate.format('YYYY-MM-DD') + ' to ' + picker.endDate.format('YYYY-MM-DD'));
                        fetchExitInterviewData();
                    });
                    $('#depDate').on('cancel.daterangepicker', function(ev, picker) {
                        $(this).val('');
                        fetchExitInterviewData();
                    });
                    $('#exitDeptSelect').on('change', function() {
                        fetchExitInterviewData();
                    });

                    function renderExitInterviewCharts(response) {
                        if (document.getElementById('myBarReasonsChart')) {
                            const ctz = document.getElementById('myBarReasonsChart').getContext('2d');
                            var _pReasons = window.WaiChart ? window.WaiChart.palette().teal : '#014653';
                            var _reasonsChart = new Chart(ctz, {
                                type: 'bar',
                                data: {
                                    labels: response.reasonLabels,
                                    datasets: [{
                                        data: response.reasonCounts,
                                        backgroundColor: _pReasons,
                                        borderColor: _pReasons,
                                        borderWidth: 1,
                                        borderRadius: 5,
                                        barThickness: 32
                                    }]
                                },
                                options: {
                                    plugins: {
                                        legend: { display: false },
                                        layout: { padding: { top: 0, bottom: 0, left: 0, right: 0 } },
                                        tooltip: {
                                            enabled: true,
                                            callbacks: {
                                                label: function (tooltipItem) {
                                                    const value = tooltipItem.raw.toLocaleString();
                                                    return ` ${value}`;
                                                }
                                            }
                                        }
                                    },
                                    scales: {
                                        x: {
                                            beginAtZero: true,
                                            grid: { display: false },
                                            border: { display: true }
                                        },
                                        y: {
                                            beginAtZero: true,
                                            grid: { display: false },
                                            ticks: { stepSize: 1 },
                                            border: { display: true }
                                        }
                                    }
                                }
                            });
                            if (window.WaiChart) window.WaiChart.registerForTheme(_reasonsChart, function (c, p) {
                                c.data.datasets[0].backgroundColor = c.data.datasets[0].borderColor = p.teal;
                            });
                        }

                        // Bar Chart: Attrition Rates
                        if (document.getElementById('myBarAttrRateChart')) {
                            const cta = document.getElementById('myBarAttrRateChart').getContext('2d');
                            var _pAttr = window.WaiChart ? window.WaiChart.palette().aqua : '#2EACB3';
                            var _attrChart = new Chart(cta, {
                                type: 'bar',
                                data: {
                                    labels: response.attritionLabels,
                                    datasets: [{
                                        data: response.attritionCounts,
                                        backgroundColor: _pAttr,
                                        borderColor: _pAttr,
                                        borderWidth: 1,
                                        borderRadius: 6,
                                        barThickness: 36
                                    }]
                                },
                                options: {
                                    plugins: {
                                        legend: { display: false },
                                        layout: { padding: { top: 0, bottom: 0, left: 0, right: 0 } },
                                        tooltip: {
                                            enabled: true,
                                            callbacks: {
                                                // Hover shows the FULL department name.
                                                title: function (items) {
                                                    return items.length ? items[0].label : '';
                                                },
                                                label: function (tooltipItem) {
                                                    const value = tooltipItem.raw.toLocaleString();
                                                    return ` ${value}`;
                                                }
                                            }
                                        }
                                    },
                                    scales: {
                                        x: {
                                            beginAtZero: true,
                                            grid: { display: false },
                                            border: { display: true },
                                            ticks: {
                                                // Truncate long department names on the axis
                                                // (e.g. "Human Resources" -> "Human Reso…");
                                                // the full name appears in the hover tooltip.
                                                callback: function (value) {
                                                    var label = this.getLabelForValue(value);
                                                    return (label && label.length > 10)
                                                        ? label.slice(0, 10) + '…'
                                                        : label;
                                                }
                                            }
                                        },
                                        y: {
                                            beginAtZero: true,
                                            grid: { display: false },
                                            ticks: { stepSize: 1 },
                                            border: { display: true }
                                        }
                                    }
                                }
                            });
                            if (window.WaiChart) window.WaiChart.registerForTheme(_attrChart, function (c, p) {
                                c.data.datasets[0].backgroundColor = c.data.datasets[0].borderColor = p.aqua;
                            });
                        }

                        // Line Chart: Turnover Trends
                        if (document.getElementById('myLineChart')) {
                            const ctp = document.getElementById('myLineChart').getContext('2d');
                            var _pTurnover = window.WaiChart ? window.WaiChart.palette().teal : '#014653';
                            var _turnoverChart = new Chart(ctp, {
                                type: 'line',
                                data: {
                                    labels: response.lineLabels,
                                    datasets: [{
                                        label: 'Resignations',
                                        data: response.lineData,
                                        borderColor: _pTurnover,
                                        backgroundColor: _pTurnover,
                                        borderWidth: 1,
                                        fill: false,
                                        tension: 0.4,
                                        pointRadius: 0
                                    }]
                                },
                                options: {
                                    plugins: { legend: { display: false } },
                                    layout: { padding: { top: 0, bottom: 0, left: 0, right: 0 } },
                                    scales: {
                                        x: {
                                            beginAtZero: true,
                                            grid: { display: false },
                                            border: { display: true }
                                        },
                                        y: {
                                            grid: { display: false },
                                            beginAtZero: true,
                                            ticks: { stepSize: 1 }
                                        }
                                    }
                                }
                            });
                            if (window.WaiChart) window.WaiChart.registerForTheme(_turnoverChart, function (c, p) {
                                c.data.datasets[0].borderColor = c.data.datasets[0].backgroundColor = p.teal;
                            });
                        }
                    }

                    function fetchExitInterviewData() {
                        var departmentId = $('#exitDeptSelect').val();
                        var dateRange = $('#depDate').val();

                        $.ajax({
                            url: "{{ route('people.exit-interview.staticstics') }}",
                            type: 'GET',
                            data: {
                                department_id: departmentId,
                                date_range: dateRange
                            },
                            success: function(response) {
                                $('#exitInterviewCards').html(response.html);
                                $('#resignationCount').text('Total Resignation - ' + response.resignation_count);
                                renderExitInterviewCharts(response);
                            },
                            error: function() {
                                toastr.error("Failed to fetch exit interview data.", "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        });
                    }
                });
                
        // Initialize chart data when page loads
        getBarChartData();
        getEmployeeStats();
        loadTransferStats();
        loadTransferTypeChart();
        // Optionally, add event listener for other interactions, like filtering or selection
        $('#divisionFilter').on('change', function() {
            const divisionId = $(this).val();

            // "All Divisions" selected — reload the chart with every department.
            if (!divisionId) {
                getBarChartData();
                return;
            }

            const url = `{{ route('get.division-by-dept', ['id' => '::id::']) }}`.replace('::id::', divisionId);

            $.ajax({
                url: url,
                method: 'GET',
                success: function(data) {
                    const departments = data.map(item => item.department);
                    const counts = data.map(item => item.count);

                    // Create or update the chart with filtered data
                    createChart(departments, counts);
                },
                error: function(xhr, status, error) {
                    console.error('Error loading filtered department data:', error);
                }
            });
        });

    });

    // Function to create the chart
    function createChart(labels, data) {
        // Destroy the existing chart if it exists
        // If the chart exists, destroy it before creating a new one
        if (myBarChart) {
            myBarChart.destroy();
        }

        const ctx = document.getElementById('myBarChart').getContext('2d');
        var _pDeptBar = window.WaiChart ? window.WaiChart.palette().aqua : '#2EACB3';
        myBarChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: labels, // Dynamic labels
                datasets: [
                    {
                        label: 'Departments',
                        data: data, // Dynamic data
                        backgroundColor: _pDeptBar,
                        borderColor: _pDeptBar,
                        borderWidth: 1,
                        borderRadius: 6,
                        barThickness: 36
                    },
                ]
            },
            options: {
                plugins: {
                    legend: {
                        display: false
                    },
                    layout: {
                        padding: {
                            top: 0,
                            bottom: 0,
                            left: 0,
                            right: 0
                        }
                    },
                    tooltip: {
                        enabled: true, // Enable tooltips
                        callbacks: {
                            label: function(tooltipItem) {
                                const value = tooltipItem.raw.toLocaleString(); // Format the value with commas
                                return `${value}`; // Custom tooltip format
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true, // Start x-axis at zero
                        grid: {
                            display: false // Hide grid lines on the x-axis
                        },
                        border: {
                            display: true // Show the x-axis border
                        }
                    },
                    y: {
                        beginAtZero: true, // Do not start y-axis at zero
                        grid: {
                            display: false // Hide grid lines on the y-axis
                        },
                        ticks: {
                            stepSize: 20,
                        },
                        border: {
                            display: true // Show the y-axis border
                        },
                    }
                }
            }
        });
        if (window.WaiChart) window.WaiChart.registerForTheme(myBarChart, function (c, p) {
            c.data.datasets[0].backgroundColor = c.data.datasets[0].borderColor = p.aqua;
        });
    }

    // Fetch data for the chart
    function getBarChartData() {
        $.ajax({
            url: '{{ route('get.division-by-dept') }}', // Update this URL to fetch your dynamic data
            method: 'GET',
            success: function(data) {
                // Assume `data` is an array of objects like [{ department: 'Dept 1', count: 80 }, ...]
                const departments = data.map(item => item.department);
                const counts = data.map(item => item.count);

                // Create or update the chart with dynamic data
                createChart(departments, counts);
            },
            error: function(xhr, status, error) {
                console.error('Error loading department data:', error);
            }
        });
    }

    function getEmployeeStats(){
        $.ajax({
            url: '{{route("get.employeeStats")}}', // Route to get stats
            method: 'GET',
            success: function (data) {
                const localPercentage = data.localPercentage;
                const expatPercentage = data.expatPercentage;

                // Update the progress circles with the fetched percentages
                updateProgressCircle('#localProgress', localPercentage);
                updateProgressCircle('#xpatProgress', expatPercentage);

                // Set tooltip content dynamically
                $('#localProgress').attr('title', `Local Staff ${localPercentage}%`);
                $('#xpatProgress').attr('title', `Xpat Staff ${expatPercentage}%`);

                // Initialize Bootstrap tooltips
                $('[data-bs-toggle="tooltip"]').tooltip();
            },
            error: function (xhr, status, error) {
                console.error('Error fetching employee stats:', error);
            }
        });
    }

    // Function to update progress circle
    function updateProgressCircle(element, percentage) {
        const progressCircle = $(element).find('.progress');
        const offset = 2 * Math.PI * 54;  // Circumference of the circle (2 * PI * radius)
        const offsetValue = offset - (percentage / 100) * offset;

        // Update the stroke-dasharray and stroke-dashoffset to animate the circle
        progressCircle.css({
            'stroke-dasharray': offset,
            'stroke-dashoffset': offsetValue
        });
    }

    function loadTransferStats() {
        $.ajax({
            url: '{{ route("employee.transfer.stats") }}',
            type: 'POST',
            data: {
                _token: '{{ csrf_token() }}'
            },
            success: function (res) {
                if (res.success) {
                    $('#total_transfer strong').text(res.data.total);
                    $('#transferStat').html(`
                        <tr>
                            <td>Pending Approvals</td>
                            <th>${res.data.pending}</th>
                        </tr>
                        <tr>
                            <td>Approved Transfers</td>
                            <th>${res.data.approved}</th>
                        </tr>
                        <tr>
                            <td>Rejected/On-Hold Transfers</td>
                            <th>${res.data.rejected_on_hold}</th>
                        </tr>
                        <tr>
                            <td>Pending For Letter Dispatch</td>
                            <th>${res.data.pending_letter}</th>
                        </tr>
                    `);
                }
            }
        });
    }

    function loadTransferTypeChart() {
        $.ajax({
            url: '{{ route("employee.transfer.type.chart") }}',
            type: 'POST',
            data: {
                _token: '{{ csrf_token() }}'
            },
            success: function (res) {
                if (res.success) {
                    const temp = res.data.temporary;
                    const perm = res.data.permanent;
                    var _pTransfer = window.WaiChart ? window.WaiChart.palette() : { teal: '#014653', aqua: '#2EACB3' };

                    const chartData = {
                        labels: ['Temporary', 'Permanent'],
                        datasets: [{
                            data: [temp, perm],
                            backgroundColor: [_pTransfer.teal, _pTransfer.aqua],
                            borderWidth: 0
                        }]
                    };

                    if (transferEmpChart) {
                        // update existing chart
                        transferEmpChart.data = chartData;
                        transferEmpChart.update();
                    } else {
                        // create new chart
                        const ctx = document.getElementById('transferEmpChart').getContext('2d');
                        const transferPieLabelsInside = {
                            id: 'transferPieLabelsInside',
                            afterDraw: function (chart) {
                                var ctx = chart.ctx;
                                chart.data.datasets.forEach(function (dataset, i) {
                                    var meta = chart.getDatasetMeta(i);
                                    if (!meta.hidden) {
                                        meta.data.forEach(function (element, index) {
                                            var dataValue = dataset.data[index];
                                            var total = dataset.data.reduce((acc, val) => acc + val, 0);
                                            var percentage = total ? ((dataValue / total) * 100).toFixed(0) + '%' : '0%';
                                            var position = element.tooltipPosition();
                                            ctx.fillStyle = '#fff';
                                            ctx.font = 'bold 18px Arial';
                                            ctx.textAlign = 'center';
                                            ctx.textBaseline = 'middle';
                                            ctx.fillText(percentage, position.x, position.y);
                                        });
                                    }
                                });
                            }
                        };

                        transferEmpChart = new Chart(ctx, {
                            type: 'pie',
                            data: chartData,
                            options: {
                                responsive: true,
                                plugins: {
                                    transferPieLabelsInside: true,
                                    legend: { display: false }
                                },
                                layout: {
                                    padding: { top: 10, bottom: 10, left: 0, right: 0 }
                                }
                            },
                            plugins: [transferPieLabelsInside]
                        });
                    }
                    if (window.WaiChart) window.WaiChart.registerForTheme(transferEmpChart, function (c, p) {
                        c.data.datasets[0].backgroundColor = [p.teal, p.aqua];
                    });
                }
            }
        });
    }

</script>
<script type="module">
    // Get the canvas and its data attributes
    var canvas = document.getElementById('myDoughnutChart');
    var ctx = canvas.getContext('2d');
    var maleCount = parseInt(canvas.getAttribute('data-male')) || 0;
    var femaleCount = parseInt(canvas.getAttribute('data-female')) || 0;

    // Rounds a set of values to integer percentages that always sum to
    // exactly 100 (largest-remainder method). Rounding each slice on its
    // own with toFixed(0) let the labels add up to 99% or 101%.
    function percentagesSumTo100(values) {
        var total = values.reduce(function (a, b) { return a + b; }, 0);
        if (!total) return values.map(function () { return 0; });
        var raw = values.map(function (v) { return (v / total) * 100; });
        var floored = raw.map(Math.floor);
        var remainder = 100 - floored.reduce(function (a, b) { return a + b; }, 0);
        var byFrac = raw
            .map(function (v, idx) { return { idx: idx, frac: v - Math.floor(v) }; })
            .sort(function (a, b) { return b.frac - a.frac; });
        for (var r = 0; r < remainder && r < byFrac.length; r++) {
            floored[byFrac[r].idx]++;
        }
        return floored;
    }

    // Custom plugin for inside labels
    const doughnutLabelsInside = {
        id: 'doughnutLabelsInside',
        afterDraw: function (chart) {
            var ctx = chart.ctx;
            chart.data.datasets.forEach(function (dataset, i) {
                var meta = chart.getDatasetMeta(i);
                if (!meta.hidden) {
                    var percents = percentagesSumTo100(dataset.data);
                    meta.data.forEach(function (element, index) {
                        var percentage = percents[index] + '%';

                        var position = element.tooltipPosition();
                        ctx.fillStyle = '#fff';
                        ctx.font = 'normal 14px Poppins';
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'middle';
                        ctx.fillText(percentage, position.x, position.y);
                    });
                }
            });
        }
    };

    // Chart config
    var _pGenderDough = window.WaiChart ? window.WaiChart.palette() : { teal: '#014653', aqua: '#2EACB3' };
    var myDoughnutChart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: ['Male', 'Female'],
            datasets: [{
                data: [maleCount, femaleCount],
                backgroundColor: [_pGenderDough.aqua, _pGenderDough.teal],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            plugins: {
                doughnutLabelsInside: true,
                legend: {
                    display: false
                }
            },
            layout: {
                padding: {
                    top: 10,
                    bottom: 10
                }
            }
        },
        plugins: [doughnutLabelsInside]
    });
    if (window.WaiChart) window.WaiChart.registerForTheme(myDoughnutChart, function (c, p) {
        c.data.datasets[0].backgroundColor = [p.aqua, p.teal];
    });

    var locCanvas = document.getElementById('locationEmpChart');
    var cte = locCanvas.getContext('2d');
    var resortLocationCount = parseInt(locCanvas.getAttribute('data-resort')) || 0;
    var maleLocationCount = parseInt(locCanvas.getAttribute('data-male')) || 0;
    // Custom plugin to display percentage labels inside the pie chart
    const pieLabelsInside = {
        id: 'pieLabelsInside',
        afterDraw: function (chart) {
            var ctx = chart.ctx;
            chart.data.datasets.forEach(function (dataset, i) {
                var meta = chart.getDatasetMeta(i);
                if (!meta.hidden) {
                    var percents = percentagesSumTo100(dataset.data);
                    meta.data.forEach(function (element, index) {
                        var percentage = percents[index] + '%';

                        var position = element.tooltipPosition(); // Position for the label

                        ctx.fillStyle = '#fff'; // Label color
                        ctx.font = 'bold 18px Arial'; // Font style
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'middle';

                        // Draw the percentage label at the center of each slice
                        ctx.fillText(percentage, position.x, position.y);
                    });
                }
            });
        }
    };
    // Create the pie chart
    var _pLocEmp = window.WaiChart ? window.WaiChart.palette() : { teal: '#014653', aqua: '#2EACB3' };
    var locationEmpChart = new Chart(cte, {
        type: 'pie', // Change to 'pie' for pie chart
        data: {
            // labels: ['January 2024', 'February 2024', 'March 2024', 'April 2024', 'May 2024', 'June 2024'],
            datasets: [{
                data: [resortLocationCount, maleLocationCount],
                backgroundColor: [_pLocEmp.teal, _pLocEmp.aqua],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            plugins: {
                pieLabelsInside: true, // Enable the custom plugin
                legend: {
                    display: false
                }
            },
            layout: {
                padding: {
                    top: 10,
                    bottom: 10,
                    left: 0,
                    right: 0
                }
            }
        },
        plugins: [pieLabelsInside] // Attach the plugin to this chart only
    });
    if (window.WaiChart) window.WaiChart.registerForTheme(locationEmpChart, function (c, p) {
        c.data.datasets[0].backgroundColor = [p.teal, p.aqua];
    });

    const ctq = document.getElementById('myBarsalaryIncreChart').getContext('2d');
    // Only #C80000 (Rejected) matches an SSOT token (--danger); the other 3
    // don't — left literal as a whole set (status colours, avoid a
    // half-themed status palette).
    const myBarsalaryIncreChart = new Chart(ctq, {
        type: 'bar',
        data: {
            labels: ['Pending', 'Approved', 'Rejected', 'On Hold'],
            datasets: [
                {
                    data: [{{$pandingIncrement}}, {{$approvedIncrement}}, {{$rejectedIncrement}}, {{$onHoldIncrement}}],
                    backgroundColor: ['#F0B919', '#27CF86', '#C80000', '#43B4BA'],
                    borderColor: ['#F0B919', '#27CF86', '#C80000', '#43B4BA'],
                    borderWidth: 1,
                    borderRadius: 6,
                    barThickness: 36
                },
            ]
        },
        options: {
            plugins: {
                legend: {
                    display: false
                },
                layout: {
                    padding: {
                        top: 0,
                        bottom: 0,
                        left: 0,
                        right: 0
                    }
                },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: function (tooltipItem) {
                            const value = tooltipItem.raw.toLocaleString();
                            return `${value}`;
                        }
                    }
                }
            },
            scales: {
                x: {
                    beginAtZero: true,
                    grid: {
                        display: false
                    },
                    border: {
                        display: true
                    }
                },
                y: {
                    beginAtZero: true,
                    grid: {
                        display: false
                    },
                    ticks: {
                        stepSize: 5,
                    },
                    border: {
                        display: true
                    },
                }
            }
        }
    });
    if (window.WaiChart) window.WaiChart.registerForTheme(myBarsalaryIncreChart);


    var ctr = document.getElementById('mySalaryChart').getContext('2d');
    // Custom plugin only registered for this chart
    const doughnutSalaryLabelsInside = {
        id: 'doughnutSalaryLabelsInside',
        afterDraw: function (chart) {
            var ctx = chart.ctx; // Corrected
            chart.data.datasets.forEach(function (dataset, i) {
                var meta = chart.getDatasetMeta(i);
                if (!meta.hidden) {
                    meta.data.forEach(function (element, index) {
                        var dataValue = dataset.data[index];
                        var total = dataset.data.reduce(function (acc, val) {
                            return acc + val;
                        }, 0);
                        var percentage = ((dataValue / total) * 100).toFixed(0) + '%';

                        var position = element.tooltipPosition();

                        ctx.fillStyle = '#fff';
                        ctx.font = 'normal 14px Poppins';
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'middle';

                        ctx.fillText(percentage, position.x, position.y);
                    });
                }
            });
        }
    };
    // Custom plugin for center text
    var _pSalaryDough = window.WaiChart ? window.WaiChart.palette() : { teal: '#014653', aqua: '#2EACB3' };
    var mySalaryChart = new Chart(ctr, {
        type: 'doughnut',
        data: {
            labels: ['Salary Advance', 'Loan'],
            datasets: [{
                data: [{{$totalAdvanceRequests}}, {{$totalLoanRequests}}],
                backgroundColor: [_pSalaryDough.aqua, _pSalaryDough.teal],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            plugins: {
                doughnutSalaryLabelsInside: true, // Enable the custom plugin
                legend: {
                    display: false
                }
            },
            layout: {
                padding: {
                    top: 10,
                    bottom: 10,
                    left: 0,
                    right: 0
                }
            },
            // hoverOffset: 30
        },
        plugins: [doughnutSalaryLabelsInside] // Attach the plugin to this chart only
    });
    if (window.WaiChart) window.WaiChart.registerForTheme(mySalaryChart, function (c, p) {
        c.data.datasets[0].backgroundColor = [p.aqua, p.teal];
    });

    // Update And Reject info Update request
        $(document).on('click', '.open-ajax-modal', function(e) {
            e.preventDefault();
            var url = $(this).attr('href');
            $.ajax({
                url: url,
                type: 'GET',
                success: function(response) {
                    if(response.status == 'success'){
                        $('#ajax-modal-body').html(response.html);
                    }
                },
                error: function() {
                    alert('Failed to load content.');
                }
            });
        });

        document.addEventListener('DOMContentLoaded', function () {
            var rejectModal = document.getElementById('reqReject-modal');

            rejectModal.addEventListener('show.bs.modal', function (event) {

                var button = event.relatedTarget; 
                var empId = button.getAttribute('data-id'); 

                var approvalModal = bootstrap.Modal.getInstance(document.getElementById('reqApproval-modal'));
                if (approvalModal) {
                    approvalModal.hide();
                }

                var idInput = rejectModal.querySelector('input[name="id"]');
                if (idInput) {
                    idInput.value = empId;
                }
            });
        });
        
        // Approve an Info Update request. The show_details modal is loaded
        // via AJAX so the button must be bound with a delegated handler —
        // the dashboard previously had none, so "Update" did nothing here.
        $(document).on('click', '#update-info-btn', function () {
            var url = $(this).data('url');
            $.ajax({
                type: "POST", // changes data: never a GET (no CSRF check),
                url: url,
                success: function (response) {
                    $('#reqApproval-modal').modal('hide');
                    toastr.success(response.message || "Request updated successfully.", "Success", {
                        positionClass: 'toast-bottom-right'
                    });
                    // Card is server-rendered — reload so it leaves the list.
                    setTimeout(function () { location.reload(); }, 1200);
                },
                error: function () {
                    toastr.error("Something went wrong", "Error", {
                        positionClass: 'toast-bottom-right'
                    });
                }
            });
        });

        $(document).on('click', '#confirmRejectBtn', function () {
            var $form = $('#requestRejected');

            var reason = $form.find('#rejectionReason').val().trim();
            if (!reason) {
                toastr.error("Rejection reason is required.","Error",{
                        positionClass: 'toast-bottom-right'
                    });
                return;
            }

            var formData = new FormData($form[0]);
            var url = $form.attr('action');

            $.ajax({
                type: "POST",
                url: url,
                data: formData,
                contentType: false,
                processData: false,
                cache: false,
            
                success: function (result) {

                    $('#reqReject-modal').modal('hide');
                    toastr.success("Request rejected successfully.", "Success", {
                        positionClass: 'toast-bottom-right'
                    });
                    // The Info Update Requests card is server-rendered, not
                    // AJAX — reload so the rejected request drops off the
                    // Pending list. loadUpdateRequests() was called here but
                    // never defined, which threw a ReferenceError and
                    // aborted the refresh entirely.
                    setTimeout(function () { location.reload(); }, 1200);
                },
                error: function () {
                    toastr.error("Something went wrong", "Error", {
                        positionClass: 'toast-bottom-right'
                    });
                }
            });
        });
</script>
@include('resorts._dropdown_script')
@endsection