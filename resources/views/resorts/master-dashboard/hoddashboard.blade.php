@extends('resorts.layouts.app')
@section('page_tab_title' ,"Dashboard")

@if ($message = Session::get('success'))
    <div class="alert alert-success">
        <p>{{ $message }}</p>
    </div>
@endif

@section('content')
    <div class="body-wrapper pb-5">
        <div class="container-fluid">
            <div class="page-hedding">
                <div class="row  g-3">
                    <div class="col-auto">
                        <div class="page-title">
                            <span>Master</span>
                            <h1>{!! $page_header ?? '<span class="arca-font">HOD</span> Dashboard' !!}</h1>
                        </div>
                    </div>
                    <!-- <div class="col-auto"><a class="btn btn-theme" href="#">View Employees</a></div> -->
                </div>
            </div>

            <div class="row g-3 g-xxl-4 ">
                <div class="col-xl-9 col-lg-12">
                    <div class="row g-3 g-xxl-4 card-heigth">
                        <div class="col-12">
                            <div class="card card-talentAcqEmpHOD">
                                <div class="row g-xxl-4 g-md-3 g-2">
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Total Employees</p>
                                                    <strong>{{ $total_employees }}</strong>
                                                </div>
                                                <a href="#">
                                                    <img src="assets/images/arrow-right-circle.svg" alt=""
                                                        class="img-fluid">
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Present</p>
                                                    <strong>{{ $present_employee_counts }}</strong>
                                                </div>
                                                <a href="#">
                                                    <img src="assets/images/arrow-right-circle.svg" alt=""
                                                        class="img-fluid">
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Absent</p>
                                                    <strong>{{ $absent_employee_counts }}</strong>
                                                </div>
                                                <a href="#">
                                                    <img src="assets/images/arrow-right-circle.svg" alt=""
                                                        class="img-fluid">
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">On Leave</p>
                                                    <strong>{{$leave_employee_counts}}</strong>
                                                </div>
                                                <a href="#">
                                                    <img src="assets/images/arrow-right-circle.svg" alt=""
                                                        class="img-fluid">
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <div class="bg-themeGrayLight ">
                                            <div class="card-title">
                                                <h3>Positions</h3>
                                            </div>
                                            <div class="row g-xxl-4 g-sm-3 g-1">
                                                @if($resort_positions->count() > 0)
                                                @foreach($resort_positions as $position)
                                                    <div class="col-lg-4 col-sm-4">
                                                        <div class="table-responsive">
                                                            <table class="table-lableNew w-100">
                                                                <tbody>
                                                                    <tr>
                                                                        <td>{{ $position->position_title }}</td>
                                                                        <th>{{ $position->employees_count }}</th>
                                                                    </tr>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    </div>
                                                @endforeach
                                                @else
                                                    <div class="col-12">
                                                        <p class="text-center">No positions available.</p>
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>
                        <div class="col-xl-8 col-lg-7">
                            <div class="card">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">Requests</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table class="table-lableNew table-talentAcqRequests w-100">
                                        <thead>
                                            <tr>
                                                <th>Request Type</th>
                                                <th>Requested By</th>
                                                <th>Date</th>
                                                <th>Status</th>
                                                <th>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td>#14521</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle"><img src="assets/images/user-2.svg"
                                                                alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">John Doe</span>
                                                    </div>
                                                </td>
                                                <td>15 Mar 2025</td>
                                                <td><span class="badge badge-themeSuccess">Approved</span></td>
                                                <td>
                                                    <a href="#" class="eye-btn skyBlue"><i
                                                            class="fa-regular fa-eye"></i></a>
                                                    <a href="#" class="close-btn"><i class="fa-solid fa-xmark"></i></a>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td>#14521</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle"><img src="assets/images/user-2.svg"
                                                                alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">Christian Slater</span>
                                                    </div>
                                                </td>
                                                <td>15 Mar 2025</td>
                                                <td><span class="badge badge-themeYellow">Pending</span></td>
                                                <td>
                                                    <a href="#" class="eye-btn skyBlue"><i
                                                            class="fa-regular fa-eye"></i></a>
                                                    <a href="#" class="correct-btn"><i
                                                            class="fa-solid fa-check"></i></a>
                                                    <a href="#" class="close-btn"><i class="fa-solid fa-xmark"></i></a>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td>#14521</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle"><img src="assets/images/user-2.svg"
                                                                alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">Brijesh Pandey</span>
                                                    </div>
                                                </td>
                                                <td>15 Mar 2025</td>
                                                <td><span class="badge badge-themeSuccess">Approved</span></td>
                                                <td>
                                                    <a href="#" class="eye-btn skyBlue"><i
                                                            class="fa-regular fa-eye"></i></a>
                                                    <a href="#" class="correct-btn"><i
                                                            class="fa-solid fa-check"></i></a>
                                                    <a href="#" class="close-btn"><i class="fa-solid fa-xmark"></i></a>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td>#14521</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle"><img src="assets/images/user-2.svg"
                                                                alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">Seerish Yadav</span>
                                                    </div>
                                                </td>
                                                <td>15 Mar 2025</td>
                                                <td><span class="badge badge-themeYellow">Pending</span></td>
                                                <td>
                                                    <a href="#" class="eye-btn skyBlue"><i
                                                            class="fa-regular fa-eye"></i></a>
                                                    <a href="#" class="correct-btn"><i
                                                            class="fa-solid fa-check"></i></a>
                                                    <a href="#" class="close-btn"><i class="fa-solid fa-xmark"></i></a>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td>#14521</td>
                                                <td>
                                                    <div class="tableUser-block">
                                                        <div class="img-circle"><img src="assets/images/user-2.svg"
                                                                alt="user">
                                                        </div>
                                                        <span class="userApplicants-btn">John Doe</span>
                                                    </div>
                                                </td>
                                                <td>15 Mar 2025</td>
                                                <td><span class="badge badge-themeYellow">Pending</span></td>
                                                <td>
                                                    <a href="#" class="eye-btn skyBlue"><i
                                                            class="fa-regular fa-eye"></i></a>
                                                    <a href="#" class="correct-btn"><i
                                                            class="fa-solid fa-check"></i></a>
                                                    <a href="#" class="close-btn"><i class="fa-solid fa-xmark"></i></a>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-4 col-lg-5">
                            <div class="card card-talentAcqRecentActivity">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">Recent Activity</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="border-bottom">
                                    <h6 class="fw-600">Leave Request REQ-003 Rejected</h6>
                                    <p>2-week vacation request for Mike Johnson denied</p>
                                    <span>15 mins ago</span>
                                </div>
                                <div class="border-bottom">
                                    <h6 class="fw-600">New Position Posted</h6>
                                    <p>Senior Manager role opened in management Team</p>
                                    <span>15 mins ago</span>
                                </div>
                                <div class="border-bottom">
                                    <h6 class="fw-600">Leave Request REQ-003 Rejected</h6>
                                    <p>2-week vacation request for Mike Johnson denied</p>
                                    <span>15 mins ago</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="card card-talentAcqApproveBudgetHOD">
                                <div class="card-title">
                                    <h3>Approved Budgets</h3>
                                </div>
                                <div class="row g-xxl-4 g-md-3 g-2">
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Total Budget</p>
                                                    <strong>{{ Common::GetResortCurrencySymbol() }} 1.2M</strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Spent</p>
                                                    <strong>{{ Common::GetResortCurrencySymbol() }} 345K</strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Remaining</p>
                                                    <strong>{{ Common::GetResortCurrencySymbol() }} 855K</strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3 col-sm-6">
                                        <div class="bg-themeGrayLight">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div>
                                                    <p class="mb-0  fw-500">Spent %</p>
                                                    <strong>28.8%</strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <h6 class="fw-600 mb-2">Budget Utilization</h6>
                                        <div class="progress progress-custom progress-themeskyblueNew flex-grow-1 me-2">
                                            <div class="progress-bar" role="progressbar" style="width: 32.5%"
                                                aria-valuenow="32.5" aria-valuemin="0" aria-valuemax="100">32.5%
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
                <div class="col-xl-3 col-lg-12">
                    <div class="row g-xxl-4 g-3">
                        <div class="col-xl-12 col-md-6">
                            <div class="card h-auto">
                                <div class="mb-4 overflow-hidden">
                                    <div id="calendar"></div>
                                </div>
                                <div class="card-title">
                                    <div class="row justify-content-between align-items-center g-3">
                                        <div class="col">
                                            <h3>Upcoming Interviews</h3>
                                        </div>

                                    </div>
                                </div>
                                <div id="upinterviews">
                                </div>
                            </div>
                        </div>

                        <div class="col-xl-12 col-md-6">
                            <div class="card card-talentAcqCompliances h-100">
                                <div class="card-title">
                                    <h3>Compliance</h3>
                                </div>
                                <div class="border-bottom">
                                    <h6>Workforce Planning</h6>
                                    <div class="d-flex">
                                        <p>Employees Under Minimum Wage:</p>
                                        <span class="text-danger">03</span>
                                    </div>
                                </div>
                                <div class="border-bottom">
                                    <h6>Time & Attendance</h6>
                                    <div class="d-flex">
                                        <p>Excessive Overtime Hours</p>
                                        <span class="text-danger">48</span>
                                    </div>
                                    <div class="d-flex">
                                        <p>Mandatory Break Not Taken</p>
                                        <span class="text-danger">03</span>
                                    </div>
                                </div>
                                <div class="border-bottom">
                                    <h6>Workforce Planning</h6>
                                    <div class="d-flex">
                                        <p>Employees Under Minimum Wage:</p>
                                        <span class="text-danger">03</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-6">
                    <div class="row g-3 g-xxl-4">
                        <div class="col-12">
                            <div class="card card-theme card-talentAcqHRStatistics">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">HR STATISTICS</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-xxl-6 col-xl-8 col-md-6 col-sm-8">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <h3>Employee Type</h3>
                                                </div>
                                                <div class="row g-md-3 g-2 align-items-center">
                                                    <div class="col-sm-6">
                                                        <div class="talentAcqHRStatiEmp-chart">
                                                             <canvas id="myDoughnutChart" data-expatriate_employee ="{{$expatriate_employees_count}}" data-local_employee="{{$local_employees_count}}"></canvas></div>
                                                    </div>
                                                    <div class="col-sm-6">
                                                        <div
                                                            class="row g-2  mb-md-3 mb-2 doughnut-labelTop justify-content-center justify-content-sm-start">
                                                            <div class="col-xl-12 col-auto">
                                                                <div class="doughnut-label">
                                                                    <span class="bg-theme"></span>Local Maldivian
                                                                </div>
                                                            </div>
                                                            <div class="col-xl-12 col-auto">
                                                                <div class="doughnut-label">
                                                                    <span class="bg-themeSkyblue"></span>Expatriate
                                                                    Employees
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-xxl-6 col-xl-4 col-md-6 col-sm-4">
                                            <div class="row g-md-3 g-2">
                                                <div class="col-12">
                                                    <div class="bg-themeGrayLight d-flex">
                                                        <p>Total Budgeted Employees:</p>
                                                        <strong> {{ $manning_response->TotalBudgtedemp ?? '0' }}</strong>
                                                    </div>
                                                </div>
                                                <div class="col-12">
                                                    <div class="bg-themeGrayLight d-flex">
                                                        <p>Filled Positions</p>
                                                        <strong>{{ $manning_response->total_filled_positions_count ?? '0'}}</strong>
                                                        <div class="progress progress-custom progress-themeBlue">
                                                    
                                                            @php
                                                                $total_budgeted = $manning_response->total_budgeted_employees ?? 0;
                                                                $filled_positions = $manning_response->total_filled_positions_count ?? 0;
                                                                $filled_percentage = $total_budgeted > 0 ? ($filled_positions / $total_budgeted) * 100 : 0;
                                                            @endphp
                                                            <div class="progress-bar" role="progressbar" style="width: {{ $filled_percentage }}%"
                                                                aria-valuenow="{{ $filled_percentage }}" aria-valuemin="0" aria-valuemax="100">
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-12">
                                                    <div class="bg-themeGrayLight d-flex">
                                                        <p>Vacant</p>
                                                        <strong class="fw-bold">{{ $manning_response->total_vacant_count ?? '0' }}</strong>
                                                    </div>
                                                </div>
                                                <div class="col-12">
                                                    <div class="bg-themeGrayLight">
                                                        <div class="d-flex align-items-center  mb-lg-2 mb-1">
                                                            <div class="progress progress-custom progress-themeBlue flex-grow-1 me-2">
                                                                <div class="progress-bar" role="progressbar" style="width: {{$male_emp_percentage}}%"
                                                                    aria-valuenow="{{$male_emp_percentage}}" aria-valuemin="0" aria-valuemax="100">{{$male_emp_percentage}}%
                                                                </div>
                                                            </div>
                                                            <span>Male</span>
                                                        </div>
                                                        <div class="d-flex align-items-center  mb-lg-2 mb-1">
                                                            <div
                                                                class="progress progress-custom progress-themeskyblue flex-grow-1 me-2">
                                                                <div class="progress-bar" role="progressbar" style="width: {{$female_emp_percentage}}%"
                                                                    aria-valuenow="{{$female_emp_percentage}}" aria-valuemin="0" aria-valuemax="100">{{$female_emp_percentage}}%
                                                                </div>
                                                            </div>
                                                            <span>Female</span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="card card-theme card-talentAcqTurnoverRatio">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">TURNOVER RATIO</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2 mb-md-4 mb-3">
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Annual Turnover</p>
                                                <strong>6.5%</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Quarterly Turnover</p>
                                                <strong>2.1%</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>This Month</p>
                                                <strong>3</strong>
                                            </div>
                                        </div>
                                    </div>
                                    <h6 class="fw-600 mb-2">Industry Average</h6>
                                    <div class="progress progress-custom progress-themeskyblueNew w-100 me-2">
                                        <div class="progress-bar" role="progressbar" style="width: 80%"
                                            aria-valuenow="80" aria-valuemin="0" aria-valuemax="100">80%
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="card card-theme card-talentAcqTimeAttend">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">TIME AND ATTENDANCE</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{route('resort.timeandattendance.hoddashboard')}}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                @if(isset($pendingPayrollApprovals) && $pendingPayrollApprovals->isNotEmpty())
                                <div class="card-body pb-0">
                                    <div class="card mb-3" style="border: 1px solid #0d6efd; border-radius: 8px;">
                                        <div class="card-title px-3 pt-3 pb-0 mb-0">
                                            <h3><i class="fa-solid fa-file-invoice-dollar me-1 text-primary"></i> Payroll Approval Requests</h3>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-hover mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>#</th>
                                                        <th>Period</th>
                                                        <th>Employees</th>
                                                        <th>Status</th>
                                                        <th>Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($pendingPayrollApprovals as $index => $approval)
                                                        @if($approval->payroll)
                                                        <tr>
                                                            <td>{{ $index + 1 }}</td>
                                                            <td>{{ \Carbon\Carbon::parse($approval->payroll->start_date)->format('d M Y') }} - {{ \Carbon\Carbon::parse($approval->payroll->end_date)->format('d M Y') }}</td>
                                                            <td>{{ $approval->payroll->total_employees ?? '-' }}</td>
                                                            <td><span class="badge badge-themeWarning">Pending Your Approval</span></td>
                                                            <td>
                                                                <a href="{{ route('payroll.run') }}?resume={{ $approval->payroll_id }}&viewonly=1"
                                                                   class="btn btn-sm btn-themeBlue"
                                                                   onclick="localStorage.setItem('payroll_id','{{ $approval->payroll_id }}');localStorage.setItem('currentStep','7');">
                                                                    <i class="fa-solid fa-eye me-1"></i> Review & Approve
                                                                </a>
                                                            </td>
                                                        </tr>
                                                        @endif
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                                @endif

                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-sm-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-2 align-items-center ">
                                                        <div class="col">
                                                            <h3>To Do List</h3>
                                                        </div>
                                                        <div class="col-auto"> <a href="#" class="a-link">View all</a>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="todoList-main">
                                                    @forelse ($attendanceDataTodoList as $todo)
                                                        <div class="todoList-block">
                                                                    @if ($todo->flag == 'previous_day' &&  isset($todo->CheckingOutTime))

                                                                            <div class="img-circle">
                                                                                <img src="{{ $todo->profileImg }}" alt="image">
                                                                            </div>
                                                                        <div>
                                                                            <p>
                                                                                {{ $todo->EmployeeName }} is doing Overtime for yesterday
                                                                                {{ $todo->StartTime }} to {{ $todo->EndTime }}
                                                                                (including overtime: {{ $todo->EndTimeWithOvertime }})
                                                                            </p>
                                                                            <a href="javascript:void(0)"
                                                                                data-todoimage="{{ $todo->profileImg }}"
                                                                                data-todoname="{{ $todo->first_name .' '. $todo->last_name }}"
                                                                                data-differenceInHours="{{ $todo->differenceInHours }}"
                                                                                data-shiftname="{{ $todo->ShiftName }}"
                                                                                data-todoshiftstime="{{ $todo->StartTime }}"
                                                                                data-todoshiftetime="{{ $todo->EndTime }}"
                                                                                data-todoassignedot="{{ $todo->OverTime ?? '-' }}"
                                                                                data-totalExtraHours="{{ $todo->differenceInHours }}"
                                                                                data-flag="{{ $todo->flag }}"
                                                                                    data-CheckingOutTime="{{ $todo->CheckingOutTime }}"

                                                                                data-bs-toggle="modal" class="eye-btn OverTimeModel">
                                                                                <i class="fa-regular fa-eye"></i>
                                                                            </a>
                                                                        </div>



                                                                @elseif ($todo->flag == 'today')

                                                                            <div class="img-circle">
                                                                                <img src="{{ $todo->profileImg }}" alt="image">
                                                                            </div>
                                                                        <div>
                                                                            <p>
                                                                                {{ $todo->EmployeeName }}  checkout time is missing is  he/she doing Overtime for today
                                                                                {{-- {{ $todo->StartTime }} to {{ $todo->EndTime }} --}}
                                                                            </p>
                                                                            <a href="javascript:void(0)"
                                                                                data-todoimage="{{ $todo->profileImg }}"
                                                                                data-todoname="{{ $todo->first_name .' '. $todo->last_name }}"
                                                                                data-differenceInHours="{{ $todo->differenceInHours }}"
                                                                                data-shiftname="{{ $todo->ShiftName }}"
                                                                                data-attendance_id ="{{ $todo->attendance_id }}"
                                                                                data-todoshiftstime="{{ $todo->StartTime }}"
                                                                                data-todoshiftetime="{{ $todo->EndTime }}"
                                                                                data-todoassignedot="{{ $todo->OverTime ?? '-' }}"
                                                                                data-totalExtraHours="{{ $todo->differenceInHours }}"
                                                                                data-OTStatus="{{ $todo->OTStatus }}"
                                                                                data-bs-toggle="modal" class="eye-btn OverTimeModel"><i class="fa-regular fa-eye"></i>
                                                                            </a>
                                                                        </div>


                                                                @else
                                                                    <p>No tasks available for today.</p>
                                                                @endif

                                                        </div>
                                                    @empty
                                                        <div class="todoList-block">
                                                            <p>No tasks available for today.</p>
                                                        </div>
                                                    @endforelse
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <h3>Overtime history</h3>
                                                </div>
                                                <div class="leaveUser-main">
                                                    <div class="leaveUser-bgBlock mb-1">
                                                        <h6>Total Hours</h6>
                                                        <strong>{{$totalOverallWorkingHours}}</strong>
                                                    </div>
                                                    <div class="table-responsive mb-md-3 mb-2">
                                                        <table class="table-lableNew w-100">
                                                            <tbody>
                                                                <tr>
                                                                    <td>Normal OT</td>
                                                                    <th>{{$totalNormalWorkingHours}}</th>
                                                                </tr>
                                                                <tr>
                                                                    <td>Holiday OT</td>
                                                                    <th>{{$totalHolidayWorkingHours}}</th>
                                                                </tr>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                    <h6 class="mb-md-3 mb-2">Employees with highest number of OTs</h6>
                                                    @foreach($rosterData as $roster)
                                                        
                                                        <div class="leaveUser-block">
                                                            <div class="img-circle">
                                                                <img src="{{$roster->profile_picture}}" alt="image">
                                                            </div>
                                                            <div>
                                                                <h6>{{ $roster->first_name }} {{ $roster->last_name }}</h6>
                                                                <span>{{$roster->totalOvertime}} Hours</span>
                                                            </div>
                                                        </div>
                                                    @endforeach

                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-12">
                                            <div class="bg-themeGrayLight h-auto">
                                                <div id="card-duty">
                                                    <div class=" card-title">
                                                        <div class="row justify-content-between align-items-center g-md-3 g-1">
                                                            <div class="col">
                                                                <h3>Duty Roster</h3>
                                                            </div>
                                                            <div class="col-auto">
                                                                <div class="form-group">
                                                                    <select class="form-select" aria-label="Default select example" id="ResortPosition">
                                                                        <option selected="">All Positions</option>
                                                                        @if($resort_positions->isNotEmpty())
                                                                            @foreach($resort_positions as $position)
                                                                                <option value="{{$position->id}}">{{$position->position_title}}</option>
                                                                            @endforeach
                                                                        @endif
                                                                    </select>
                                                                </div>
                                                            </div>
                                                            <div class="col-auto">
                                                                <div class="form-group">
                                                                    <input type="text" class="form-control datepicker RosterDate" id="RosterDate">
                                                                </div>
                                                            </div>
                                                            <div class="col-auto"><a href="{{route('resort.timeandattendance.hoddashboard')}}" class="btn btn-themeSkyblue btn-sm">View All</a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <table id="DutyRoster" class="table  table-timeAtten w-100">
                                                        <thead>
                                                            <tr>
                                                                <th>Employee Name</th>
                                                                <th>Position</th>
                                                                <th>Shift</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>

                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="card card-theme card-talentAcqPeopleRelation">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">PEOPLE RELATION</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('GrievanceAndDisciplinery.Hrdashboard') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="card-title">
                                        <div class="row g-2 align-items-center ">
                                            <div class="col">
                                                <h3>Grievances</h3>
                                            </div>
                                            <div class="col-auto"><a href="{{route('GrievanceAndDisciplinery.grivance.GrivanceIndex')}}" class="a-link">View All</a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row g-md-4 g-2 mb-md-4 mb-3">
                                        @foreach($grivanceSubmissionModel as $grievance)
                                            <div class="col-sm-6">
                                                <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                                                    <p class="mb-0">{{ $grievance->category_name }}</p>
                                                    <p>{{ $grievance->count }}</p>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>

                                    <div class="card-title">
                                        <div class="row g-2 align-items-center ">
                                            <div class="col">
                                                <h3>Disciplinary</h3>
                                            </div>
                                            <div class="col-auto"> <a href="{{route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex')}}" class="a-link">View all</a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row g-md-4 g-2">
                                         @foreach($disciplinarySubmissionModel as $disciplinary)
                                            <div class="col-sm-6">
                                                <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                                                    <p class="mb-0">{{ $disciplinary->category_name }}</p>
                                                    <p>{{ $disciplinary->count }}</p>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="card card-theme card-talentAcqLearningDevel">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">LEARNING AND DEVELOPMENT</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('learning.hod.dashboard') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-md-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-2 align-items-center ">
                                                        <div class="col">
                                                            <h3>Pending Requests</h3>
                                                        </div>
                                                        <div class="col-auto"> <a href="{{ route('learning.hod.dashboard')}}" class="a-link">View all</a>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="leaveUser-main">
                                                    @if(count($pending_learning_request)>0)
                                                        @foreach($pending_learning_request as $request)
                                                            <div class="leaveUser-block">
                                                                <div>
                                                                    <h6>{{$request->learning->name}}</h6>
                                                                    <p>{{$request->learning->description}}</p>
                                                                    <div>
                                                                        <a href="{{ route('learning.request.details', ['id' => $request->id]) }}" class="a-linkTheme">
                                                                            View Details
                                                                        </a>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <div class="leaveUser-block">
                                                            <div>
                                                                <p>No Pending Request Found</p>
                                                            </div>
                                                        </div>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-2 align-items-center ">
                                                        <div class="col">
                                                            <h3 class="text-nowrap">Ongoing Training Progress</h3>
                                                        </div>
                                                        <div class="col-auto"> <a href="#" class="a-link">View all</a>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="table-responsive">
                                                    <table class="table-lableNew table-empLDHod w-100">
                                                        <tr>
                                                            <th>Employee Name</th>
                                                            <th>Training</th>
                                                            <th>Training Period</th>
                                                        </tr>
                                                        @foreach($ongoing_tranning as $training)
                                                            <tr>
                                                                <td>
                                                                    <div class="tableUser-block">
                                                                        <div class="img-circle"><img src="{{$training->participant && $training->participant->employee ? App\Helpers\Common::getResortUserPicture($training->participant->employee->Admin_Parent_id) : asset('assets/images/user-2.svg')}}"
                                                                                alt="user">
                                                                        </div>
                                                                        <span class="userApplicants-btn">{{$training->participant && $training->participant->employee ? $training->participant->employee->resortAdmin->full_name : 'N/A'}}</span>
                                                                    </div>
                                                                </td>
                                                                <td>{{$training->learningProgram->name}}</td>
                                                                <td>{{ \Carbon\Carbon::parse($training->start_date)->format('d M') }} To {{ \Carbon\Carbon::parse($training->end_date)->format('d M') }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6">
                            <div class="card card-theme card-talentAcqAnnouncement h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">ANNOUNCEMENT</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('people.announcements') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="" class="table table-talentAcqAnnouncement w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Title</th>
                                                    <th>Employee Name</th>
                                                    <th>Publication Date</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($AnnouncementData as $announcement)
                                                <tr>
                                                    <td>{{$announcement->category->name}}</td>
                                                    <td>
                                                        <div class="tableUser-block">
                                                            <div class="img-circle"><img src="{{App\Helpers\Common::getResortUserPicture($announcement->Admin_Parent_id)}}"
                                                                    alt="user">
                                                            </div>
                                                            <span class="userApplicants-btn">{{$announcement->employee->resortAdmin->full_name}}</span>   
                                                        </div>
                                                    </td>
                                                    <td>{{ Carbon\Carbon::flexible($announcement->created_at)->format('d M Y') }}</td>
                                                    <td>
                                                        @if($announcement->status === 'Published')
                                                            <span class="badge badge-themeSuccess">{{$announcement->status}}</span>
                                                        @elseif($announcement->status === 'Scheduled')
                                                            <span class="badge badge-themeSkyblue">{{$announcement->status}}</span>
                                                        @elseif($announcement->status === 'Draft')
                                                            <span class="badge badge-themeWarning">{{$announcement->status}}</span>
                                                        @else
                                                            <span class="badge badge-themeGray">{{$announcement->status}}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6">
                            <div class="card card-theme card-talentAcqProbation h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">PROBATION</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('people.probation') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="" class="table data-Table  table-peopleProbationList w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Employee Name</th>
                                                    <th>Position</th>
                                                    <th>Probation End Date</th>
                                                    <th>Onboarding Training</th>
                                                    <th>Monthly Check-in Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($probationEmployees as $probationEmployee)
                                                <tr>
                                                    <td>
                                                        <div class="tableUser-block">
                                                            <div class="img-circle"><img src="{{App\Helpers\Common::getResortUserPicture($probationEmployee->Admin_Parent_id)}}"
                                                                    alt="user">
                                                            </div>
                                                            <span class="userApplicants-btn">{{$probationEmployee->resortAdmin->full_name}}</span>
                                                        </div>
                                                    </td>
                                                    <td>{{$probationEmployee->position->position_title}}</td>
                                                    <td>15 Feb 2022 (Due in 2 days)</td>
                                                    <td><span class="badge badge-themeSuccess">Completed</span></td>
                                                    <td><span class="badge badge-themeSuccess">Up to date</span></td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-6">
                    <div class="row g-3 g-xxl-4">
                        <div class="col-xl-12 col-lg-6">
                            <div class="card card-theme card-talentAcqRecruitment">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">RECRUITMENT</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2 mb-2">
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>In Progress</p>
                                                <strong>{{$InProgressApplicants}}</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Total Applicants</p>
                                                <strong>{{$TotalApplicantCounts}}</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Lined Up Interviews</p>
                                                <strong>{{$Interviews}}</strong>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-title">
                                        <h3>Lined up interviews</h3>
                                    </div>
                                    <div class="table-responsive">
                                        <table id="" class="table table-talentAcqRecruitment w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Candidate</th>
                                                    <th>Position</th>
                                                    <th>Date & Time</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @if(!$UplcomingApplicants->isEmpty())
                                                    @foreach($UplcomingApplicants as $interview)
                                                    <tr>
                                                        <td>
                                                            <div class="tableUser-block">
                                                                <div class="img-circle"><img src="{{$interview->profileImg}}"
                                                                        alt="user">
                                                                </div>
                                                                <span class="userApplicants-btn">{{$interview->name}}</span>
                                                            </div>
                                                        </td>
                                                        <td>{{$interview->Position}}</td>
                                                        <td>{{$interview->InterViewDate}} - {{$interview->ResortInterviewtime}}</td>
                                                    </tr>
                                                    @endforeach
                                                @else
                                                    <tr>
                                                        <td colspan="3" class="text-center">No Upcoming Interviews</td>
                                                    </tr>
                                                @endif
                                                
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12 order-lg-1 order-xl-0">
                            <div class="card card-theme card-talentAcqLeaveHOD">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">LEAVE</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{route('leave.hoddashboard')}}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-md-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-1 align-items-center">
                                                        <div class="col">
                                                            <h3>Who's On Leave</h3>
                                                        </div>
                                                        <div class="col-auto">
                                                             <p>Today</p>
                                                            {{-- <div class="form-group" style="    width: 110px;">
                                                                <select class="form-select form-select-sm"
                                                                    aria-label="Default select example">
                                                                    <option selected="">Today</option>
                                                                    <option value="1">Tommorrow</option>

                                                                </select>
                                                            </div> --}}
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="leaveUser-main">
                                                    @foreach($todayleaveUsers as $leaveUser)
                                                        <div class="leaveUser-block">
                                                            <div class="img-circle">
                                                                <img src="{{App\Helpers\Common::getResortUserPicture($leaveUser->employee->Admin_Parent_id)}}" alt="image">
                                                            </div>
                                                            <div>
                                                                <h6>{{$leaveUser->employee->resortAdmin->full_name}}</h6>
                                                                <p>{{$leaveUser->employee->department->name}} - {{$leaveUser->employee->position->position_title}}</p>
                                                            </div>
                                                            <div><span class="badge badge-themeGray ">{{$leaveUser->reason}}</span>
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-1 align-items-center">
                                                        <div class="col">
                                                            <h3>Upcoming Leaves</h3>
                                                        </div>
                                                        {{-- <div class="col-auto">
                                                            <div class="form-group">
                                                                <select class="form-select form-select-sm"
                                                                    aria-label="Default select example">
                                                                    <option selected="">This Week</option>
                                                                    <option value="1">abc</option>

                                                                </select>
                                                            </div>
                                                        </div> --}}
                                                    </div>
                                                </div>
                                                <div class="leaveUser-main">
                                                    @foreach($upcomingLeaveUsers as $leaveUser)
                                                        <div class="leaveUser-block">
                                                            <div class="img-circle">
                                                                <img src="{{App\Helpers\Common::getResortUserPicture($leaveUser->employee->Admin_Parent_id)}}" alt="image">
                                                            </div>
                                                            <div>
                                                                <h6>{{$leaveUser->employee->resortAdmin->full_name}}</h6>
                                                                <p>{{$leaveUser->employee->department->name}} - {{$leaveUser->employee->position->position_title}}</p>
                                                                <span class="badge badge-themeNew1"><i
                                                                        class="fa-regular fa-calendar"></i> {{ Carbon\Carbon::parse($leaveUser->from_date)->format('d-M') }} To
                                                                    {{ Carbon\Carbon::parse($leaveUser->to_date)->format('d-M') }}</span>
                                                            </div>
                                                            <div><span class="badge badge-themeGray ">{{$leaveUser->reason}}</span>
                                                                <span class="fw-500">Total: {{$leaveUser->total_days}}</span>
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6 order-lg-0 order-xl-0">
                            <div class="card card-theme">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">ACCOMMODATION</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{route('resort.accommodation.hoddashboard')}}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="" class="table table-talentAcqAccom w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Employee</th>
                                                    <th>Building name</th>
                                                    <th>Floor number</th>
                                                    <th>Room number</th>
                                                    <th>Bed number</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($accommodationData as $accommodation)
                                                <tr>
                                                    <td>
                                                        <div class="tableUser-block">
                                                            <div class="img-circle"><img src="{{App\Helpers\Common::getResortUserPicture($accommodation->employee->Admin_Parent_id)}}" alt="user">
                                                            </div>
                                                            <span class="userApplicants-btn">{{$accommodation->employee->resortAdmin->full_name}}</span>
                                                        </div>
                                                    </td>
                                                    <td>{{$accommodation->availableAccommodation->building->BuildingName ?? '-'}}</td>

                                                    <td>{{$accommodation->availableAccommodation->Floor ?? '-'}}</td>
                                                    <td>{{$accommodation->availableAccommodation->RoomNo ?? '-'}}</td>
                                                    <td>{{$accommodation->availableAccommodation->BedNo ?? '-'}}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6 order-lg-2 order-xl-0">
                            <div class="card card-theme card-talentAcqPerforHOD h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">PERFORMANCE</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('Performance.HODdashboard') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Appraisal Pending</p>
                                                <strong>12</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Employees In PIP</p>
                                                <strong>5</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Employees In PDP</p>
                                                <strong>3</strong>
                                            </div>
                                        </div>
                                        <div class="col-12">
                                            <div class="bg-themeGrayLight">
                                                <div class="card-title">
                                                    <div class="row g-md-3 g-1 align-items-center">
                                                        <div class="col">
                                                            <h3 class="text-nowrap">Monthly Check-In</h3>
                                                        </div>
                                                        <div class="col-auto"><a href="#" class="a-link">View All</a>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="overflow-auto pe-1">
                                                    @foreach($monthlyCheckinPerformance as $checkin)
                                                        <div class="monthlyCheck-block">
                                                            <div class="img-circle  userImg-block "><img src="{{ Common::getResortUserPicture($checkin->employee->Admin_Parent_id) }}"
                                                                    alt="user">
                                                            </div>
                                                            <div>
                                                                <div class="d-flex">
                                                                    <div>
                                                                        <h6>{{ $checkin->employee->resortAdmin->full_name }}</h6><span
                                                                            class="badge badge-white">{{ $checkin->employee->Emp_id }}</span>
                                                                    </div>
                                                                    <span class="badge badge-themeNew1"><i
                                                                            class="fa-regular fa-calendar me-2"></i>{{ Carbon\Carbon::flexible($checkin->created_at)->format('d M Y') }}</span>
                                                                </div>
                                                                <p>{{ $checkin->comment }}</p>
                                                                <a href="{{ route('Performance.GetMonthlyCheckInDetails', base64_encode($checkin->id)) }}"
                                                                    class="btn btn-themeYellow btn-small me-xl-3 me-2">View Details</a> 
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6 order-lg-3 order-xl-0">
                            <div class="card card-theme card-talentAcqIncidentHOD h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">INCIDENT</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{route('incident.hod.dashboard')}}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="row g-md-3 g-2">
                                        <div class="col-sm-6">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Total Incidents</p>
                                                <strong>{{ $totalIncidentCounts }}</strong>
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="bg-themeGrayLight d-flex">
                                                <p>Under Investigation</p>
                                                <strong>{{ $underInvestigationIncidentCounts }}</strong>
                                            </div>
                                        </div>
                                        <div class="col-12">
                                            <div class="col-12">
                                                <div class="bg-themeGrayLight">
                                                    <div class="card-title">
                                                        <div class="row g-md-3 g-1 align-items-center">
                                                            <div class="col">
                                                                <h3 class="text-nowrap">To Do List</h3>
                                                            </div>
                                                            <div class="col-auto"><a href="{{ route('incident.index')}}" class="a-link">View
                                                                    All</a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="leaveUser-main">
                                                        @foreach($incidentData as $incident)
                                                        <div class="leaveUser-block">
                                                            <div>
                                                                <div class="d-flex">
                                                                    <h6>{{ $incident->incident_name }}</h6>
                                                                    <span class="badge badge-white">{{ \Carbon\Carbon::flexible($incident->created_at)->diffForHumans() }}</span>
                                                                </div>
                                                                <p>{{ $incident->description }}</p>
                                                                <div>
                                                                    <a href="{{route('incident.view', base64_encode($incident->id))}}" class="eye-btn skyBlue"><i
                                                                            class="fa-regular fa-eye"></i></a>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-12 col-lg-6 order-lg-4 order-xl-0">
                            <div class="card card-theme  h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">SOS</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('sos.dashboard.index') }}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="" class="table table-talentAcqSos w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Active SOS name</th>
                                                    <th>location</th>
                                                    <th>Date</th>
                                                    <th>Time</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                 @foreach($SOSHistory as $history)
                                                <tr>
                                                    <td>{{ $history->getSos->name }}</td>

                                                    <td>{{$history->location}}</td>
                                                    <td>{{$history->date}}</td>
                                                    <td>{{$history->time}}</td>
                                                    <td>
                                                        @if($history->status == 'Completed')
                                                            <span class="badge badge-themeSuccess">{{$history->status}}</span>
                                                        @elseif($history->status == 'Active')
                                                            <span class="badge badge-themeSuccess">{{$history->status}}</span>
                                                        @elseif($history->status == 'Drill-Active')
                                                            <span class="badge badge-infoBorder">{{$history->status}}</span>
                                                        @elseif($history->status == 'Pending')
                                                        <span class="badge badge-themeWarning">{{$history->status}}</span>
                                                        @elseif($history->status == 'Rejected' || $history->status == 'Drill-Rejected')
                                                            <span class="badge badge-themeDanger">{{$history->status}}</span>
                                                        @else
                                                            <span class="badge badge-themeGray">{{$history->status}}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        {{-- ─────── Pending Resignations — Awaiting My Approval ───────
                             Two-stage approval flow: HOD approves first, then HR. This
                             card lists rows where the current user is the assigned HOD
                             and hod_status is still 'Pending'. XCOM/GM sees the
                             resort-wide queue (matches the scoping convention used by
                             the exit-clearance card below). Each name links straight
                             to the show page where the approve/reject controls live. --}}
                        @php
                            $isXcomScope = strtoupper((string) request('dashboard_label', 'HOD')) === 'XCOM';
                        @endphp
                        @if(!empty($pendingResignationsForHod) && count($pendingResignationsForHod) > 0)
                            {{-- Full-width like the Exit Clearance card below; same
                                 card-theme + table-talentAcqExitClear classes so the
                                 visual treatment matches and the table styles render
                                 (header bar, row spacing, etc.). Earlier version
                                 used col-xl-6 + plain "table table-theme" which left
                                 the rows unstyled and crammed against the heading. --}}
                            <div class="col-xl-12 col-lg-6 order-lg-4 order-xl-0">
                                <div class="card card-theme h-100">
                                    <div class="card-title">
                                        <div class="row g-md-2 g-1 align-items-center">
                                            <div class="col">
                                                <h3 class="text-nowrap">
                                                    @if($isXcomScope)
                                                        RESIGNATIONS AWAITING APPROVAL — ACROSS DEPARTMENTS
                                                    @else
                                                        RESIGNATIONS AWAITING YOUR APPROVAL
                                                    @endif
                                                    <span class="badge badge-themeDanger ms-1">{{ $pendingResignationsForHodCount }}</span>
                                                </h3>
                                            </div>
                                            <div class="col-auto">
                                                <a href="{{ route('people.employee-resignation.index') }}" class="a-link">View all</a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <div class="table-responsive">
                                            <table class="table table-talentAcqExitClear w-100 mb-1">
                                                <thead>
                                                    <tr>
                                                        <th>Employee</th>
                                                        <th>Position</th>
                                                        @if($isXcomScope)
                                                            <th>Department</th>
                                                        @endif
                                                        <th>Resignation Date</th>
                                                        <th>Last Working Day</th>
                                                        <th>Status</th>
                                                        <th class="text-end">Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($pendingResignationsForHod->take(8) as $r)
                                                        @php
                                                            $emp  = $r->employee;
                                                            $name = optional(optional($emp)->resortAdmin)->full_name ?? '—';
                                                            $pos  = optional(optional($emp)->position)->position_title;
                                                            $dept = optional(optional($emp)->department)->name;
                                                        @endphp
                                                        <tr>
                                                            <td>
                                                                <div class="tableUser-block">
                                                                    @if($emp)
                                                                        <div class="img-circle"><img src="{{ App\Helpers\Common::getResortUserPicture($emp->Admin_Parent_id) }}" alt="user"></div>
                                                                    @endif
                                                                    <span class="userApplicants-btn">{{ $name }}</span>
                                                                </div>
                                                            </td>
                                                            <td>{{ $pos ?? '—' }}</td>
                                                            @if($isXcomScope)
                                                                <td>{{ $dept ?? '—' }}</td>
                                                            @endif
                                                            <td>{{ $r->resignation_date ? \Carbon\Carbon::parse($r->resignation_date)->format('d M Y') : '—' }}</td>
                                                            <td>{{ $r->last_working_day ? \Carbon\Carbon::parse($r->last_working_day)->format('d M Y') : 'N/A' }}</td>
                                                            <td>
                                                                @if($r->status === 'On Hold')
                                                                    <span class="badge badge-themeGray">On Hold</span>
                                                                @else
                                                                    <span class="badge badge-themeWarning">Pending</span>
                                                                @endif
                                                            </td>
                                                            <td class="text-end">
                                                                <a href="{{ route('people.employee-resignation.show', ['id' => base64_encode($r->id)]) }}"
                                                                   class="btn btn-themeSkyblue btn-sm">
                                                                    Review &amp; Approve
                                                                </a>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            @if($pendingResignationsForHodCount > 8)
                                                <div class="text-center mt-2">
                                                    <a href="{{ route('people.employee-resignation.index') }}" class="a-link small">
                                                        + {{ $pendingResignationsForHodCount - 8 }} more
                                                    </a>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endif

                        {{-- ─────── Pending Exit Clearance Forms ───────
                             Renders every unfinished `department`-type clearance form
                             the controller put into $pendingExitClearanceForms. Scope
                             depends on which dashboard the controller served:
                                • HOD view  → only forms assigned to this HOD
                                • XCOM view → every pending form across the resort
                             We don't decide the scope in Blade — the controller did.
                             We just add the Department column in XCOM mode so the
                             oversight view shows where each form lives. Hidden
                             entirely when nothing's pending. --}}
                        @if(!empty($pendingExitClearanceForms) && count($pendingExitClearanceForms) > 0)
                            <div class="col-xl-12 col-lg-6 order-lg-5 order-xl-0">
                                <div class="card card-theme h-100">
                                    <div class="card-title">
                                        <div class="row g-md-2 g-1 align-items-center">
                                            <div class="col">
                                                <h3 class="text-nowrap">
                                                    @if($isXcomScope)
                                                        Exit Clearance Forms — Across Departments
                                                    @else
                                                        Exit Clearance Forms To Fill
                                                    @endif
                                                    <span class="badge bg-warning ms-1">{{ count($pendingExitClearanceForms) }}</span>
                                                </h3>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <div class="table-responsive">
                                            <table class="table table-talentAcqExitClear w-100 mb-1">
                                                <thead>
                                                    <tr>
                                                        <th>Employee</th>
                                                        @if($isXcomScope) <th>Department</th> @endif
                                                        <th>Form</th>
                                                        <th>Last Working Day</th>
                                                        <th>Deadline</th>
                                                        <th>Status</th>
                                                        <th class="text-end">Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($pendingExitClearanceForms as $assignment)
                                                        @php
                                                            $emp  = optional($assignment->employeeResignation)->employee;
                                                            $name = optional(optional($emp)->resortAdmin)->full_name ?? '—';
                                                            $pos  = optional(optional($emp)->position)->position_title;
                                                            $dept = optional(optional($emp)->department)->name;
                                                            $lwd  = optional($assignment->employeeResignation)->last_working_day;
                                                            $dl   = $assignment->deadline_date;
                                                            $isOverdue = $dl && \Carbon\Carbon::parse($dl)->isPast();
                                                        @endphp
                                                        <tr>
                                                            <td>
                                                                <div class="tableUser-block">
                                                                    @if($emp)
                                                                        <div class="img-circle"><img src="{{ App\Helpers\Common::getResortUserPicture($emp->Admin_Parent_id) }}" alt="user"></div>
                                                                    @endif
                                                                    <span class="userApplicants-btn">
                                                                        {{ $name }}
                                                                        @if($pos)<br><small class="text-muted">{{ $pos }}</small>@endif
                                                                    </span>
                                                                </div>
                                                            </td>
                                                            @if($isXcomScope) <td>{{ $dept ?? '—' }}</td> @endif
                                                            <td>{{ optional($assignment->exitClearanceForm)->form_name ?? '—' }}</td>
                                                            <td>{{ $lwd ? \Carbon\Carbon::parse($lwd)->format('d M Y') : '—' }}</td>
                                                            <td class="{{ $isOverdue ? 'text-danger fw-bold' : '' }}">
                                                                {{ $dl ? \Carbon\Carbon::parse($dl)->format('d M Y') : '—' }}
                                                                @if($isOverdue) <small>(overdue)</small> @endif
                                                            </td>
                                                            <td>
                                                                @if($assignment->status === 'Pending')
                                                                    <span class="badge badge-themeWarning">Pending</span>
                                                                @elseif($assignment->status === 'On Hold')
                                                                    <span class="badge badge-themeGray">On Hold</span>
                                                                @else
                                                                    <span class="badge badge-themeSkyblue">{{ $assignment->status }}</span>
                                                                @endif
                                                            </td>
                                                            <td class="text-end">
                                                                <a href="{{ route('people.exit-clearance.department-form', base64_encode($assignment->emp_resignation_id)) }}"
                                                                   class="btn btn-themeSkyblue btn-sm">
                                                                    Fill Form
                                                                </a>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endif

                        <div class="col-xl-12 col-lg-6 order-lg-5 order-xl-0">
                            <div class="card card-theme  h-100">
                                <div class="card-title">
                                    <div class="row g-md-2 g-1 align-items-center">
                                        <div class="col">
                                            <h3 class="text-nowrap">EXIT CLEARANCE</h3>
                                        </div>
                                        <div class="col-auto">
                                            <a href="{{ route('people.exit-clearance.index')}}" class="a-link">View All</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="" class="table table-talentAcqExitClear  w-100 mb-1">
                                            <thead>
                                                <tr>
                                                    <th>Employee Name</th>
                                                    <th>Position</th>
                                                    <th>Last Working Date</th>
                                                    <th>Clearance Form</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($EmployeeResignation as $resign_employee)
                                                <tr>
                                                    <td>
                                                        <div class="tableUser-block">
                                                            <div class="img-circle"><img src="{{App\Helpers\Common::getResortUserPicture($resign_employee->employee->Admin_Parent_id)}}"
                                                                    alt="user">
                                                            </div>
                                                            <span class="userApplicants-btn">{{$resign_employee->employee->resortAdmin->full_name}}</span>
                                                        </div>
                                                    </td>
                                                    <td>{{$resign_employee->employee->department->name}}</td>
                                                    <td>
                                                        {{ \Carbon\Carbon::parse($resign_employee->last_working_date)->format('d M Y') }} 
                                                          @if(\Carbon\Carbon::parse($resign_employee->last_working_date)->isToday())
                                                            Last Working Day
                                                        @elseif(\Carbon\Carbon::parse($resign_employee->last_working_date)->isFuture())
                                                            (Due in {{ \Carbon\Carbon::parse($resign_employee->last_working_date)->diffForHumans() }})
                       
                                                        @endif</td>
                                                    <td>
                                                        @if($resign_employee->assignedForm->status == 'Pending')
                                                            <span class="badge badge-themeWarning">{{$resign_employee->assignedForm->status}}</span>
                                                        @elseif($resign_employee->assignedForm->status == 'Completed')
                                                            <span class="badge badge-themeSuccess">{{$resign_employee->assignedForm->status}}</span>
                                                        @else
                                                            <span class="badge badge-themeGray">{{$resign_employee->assignedForm->status}}</span>
                                                        @endif
                                                        
                                                    </td>
                                                </tr>
                                                @endforeach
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
    </div>
@endsection

@section('import-css')
@endsection

@section('import-scripts')
<script>   
    $(function () {
        var todayDate = moment().startOf('day');
        var YM = todayDate.format('YYYY-MM');
        var YESTERDAY = todayDate.clone().subtract(1, 'day').format('YYYY-MM-DD');
        var TODAY = todayDate.format('YYYY-MM-DD');
        var TOMORROW = todayDate.clone().add(1, 'day').format('YYYY-MM-DD');
        var cal = $('#calendar').fullCalendar({
            header: {
                left: 'prev',
                center: 'title',
                right: 'next'
            },
            editable: true,
            eventLimit: 0,
            navLinks: false,
            // Render at natural content height (no internal vertical scrollbar).
            height: 'auto',
            contentHeight: 'auto',
            events: function(start, end, timezone, callback) {
                let Resort_id = $("#Dasboard_resort_id").val();

                $.ajax({
                    url: "{{ route('resort.ta.GetDateclickWiseUpcomingInterview') }}",
                    type: "POST",
                    data: {
                        start: start.format('YYYY-MM-DD'),
                        end: end.format('YYYY-MM-DD'),
                        Resort_id: Resort_id,
                        "_token": "{{ csrf_token() }}",
                    },
                    success: function(response) {
                        $("#upinterviews").html(response.view);
                        $('.fc-day').removeClass('custom-dot');

                        response.dates.forEach(function(date) {
                            let formattedDate = moment(date).format('YYYY-MM-DD');
                            let dayCell = $(`.fc-day[data-date="${formattedDate}"]`);
                            if (dayCell.length)
                            {
                                dayCell.addClass('custom-dot');
                            }
                        });
                        callback([]);
                    },
                    error: function(xhr) {
                        console.error("Error fetching interview dates", xhr);
                    }
                });
            },
            dayClick: function(date, jsEvent, view) {

                    let Resort_id = $("#Dasboard_resort_id").val();
                    $.ajax({
                        url: "{{ route('resort.ta.GetDateclickWiseUpcomingInterview') }}",
                        type: "POST",
                        data: {
                            date: date.format('YYYY-MM-DD'),
                            Resort_id: Resort_id,
                            "_token": "{{ csrf_token() }}"
                        },
                        success: function(response) {

                            if (response.success) {
                                $("#upinterviews").html(response.view);

                            } else {
                                // Display error message if success is false
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        },
                        error: function(response) {
                            var errors = response.responseJSON;
                            var errs = '';

                            if (errors && errors.errors) {
                                $.each(errors.errors, function(key, error) {
                                    console.log(error);
                                    errs += error + '<br>';
                                });
                            } else {
                                errs = "An unexpected error occurred.";
                            }

                            toastr.error(errs, {
                                positionClass: 'toast-bottom-right'
                            });
                        }
                    });
                }
        });
    });


    $('#respond-HoldModel').on('shown.bs.modal', function () {
        $('#calendarModal').fullCalendar('render');
    });

    $('#sendRequest-modal').on('shown.bs.modal', function () {
        $('#calendarModalSendInterView').fullCalendar('render');
    });

    $(function () {
        var todayDate = moment().startOf('day');
        var YM = todayDate.format('YYYY-MM');
        var YESTERDAY = todayDate.clone().subtract(1, 'day').format('YYYY-MM-DD');
        var TODAY = todayDate.format('YYYY-MM-DD');
        var TOMORROW = todayDate.clone().add(1, 'day').format('YYYY-MM-DD');

        // Calendar for respond modal
        $('#calendarModal').fullCalendar({
            header: {
                    left: 'prev',
                    center: 'title',
                    right: 'next'
                },
                editable: true,
                eventLimit: 0,
                navLinks: false,
                selectable: true,
                select: function(start, end) {
                    var selectedStartDate = start.format('YYYY-MM-DD');  // Format as you need
                    $("#HoldDate").val(selectedStartDate);
                    isDateSelected = true;
                    $("#respond-HoldModel").modal("show");
                },
        });

        // Calendar for send request modal
        $('#calendarModalSendInterView').fullCalendar({
            header: {
                    left: 'prev',
                    center: 'title',
                    right: 'next'
                },
                editable: true,
                eventLimit: 0,
                navLinks: false,
                selectable: true, // Add this line
                select: function(start, end) {
                    var selectedStartDate = start.format('YYYY-MM-DD');  // Format as you need
                    $("#InterviewDate").val(selectedStartDate);
                    $("#TimeSlotsFormdate").val(selectedStartDate);
                    $("#sendRequest-modal").modal("show");
                }
        });
    });

</script>

    <script type="module">
        var ctr = document.getElementById('myDoughnutChart').getContext('2d');
        var expatriateEmployees = parseInt(document.getElementById('myDoughnutChart').getAttribute('data-expatriate_employee'));
        var localEmployees = parseInt(document.getElementById('myDoughnutChart').getAttribute('data-local_employee'));

        // Custom plugin only registered for this chart
        const doughnutLabels = {
            id: 'doughnutLabels',
            afterDraw: function (chart) {
            var ctx = chart.ctx;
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
        var _pMdHod = window.WaiChart ? window.WaiChart.palette() : { teal: '#014653', aqua: '#2EACB3' };
        var myDoughnutChart = new Chart(ctr, {
            type: 'doughnut',
            data: {
            labels: ['Local Maldivian', 'Expatriate Employees'],
            datasets: [{
                data: [localEmployees, expatriateEmployees],
                backgroundColor: [_pMdHod.aqua, _pMdHod.teal],
                borderWidth: 0
            }]
            },
            options: {
            responsive: true,
            plugins: {
                doughnutLabels: true, // Enable the custom plugin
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
            },
            plugins: [doughnutLabels] // Attach the plugin to this chart only
        });
        if (window.WaiChart) window.WaiChart.registerForTheme(myDoughnutChart, function (c, p) {
            c.data.datasets[0].backgroundColor = [p.aqua, p.teal];
        });

    </script>

    <script>
        $(document).ready(function() {

            $(document).on("click", ".respondOfFreshmodal", function() {

                // FreshRespond-modal
                $('#FreshRespond-modal').modal('show');
                var image= $(this).attr("data-images");
                var name = $(this).attr("data-name");
                var position = $(this).attr("data-position");
                var department = $(this).attr("data-departmentname");
                var NoOfVacnacy = $(this).attr("data-NoOfVacnacy");
                var rank = $(this).attr('data-rank');
                var ta_id= $(this).attr('data-ta_id');
                var Child_ta_id= $(this).attr('data-Child_ta_id');

                $("#holdResponseModel").attr("data-ta_id",ta_id);
                $("#RejectResponseModel").attr("data-ta_id",ta_id);
                $("#ApprovedResponseModel").attr("data-ta_id",ta_id);
                $("#ApprovedResponseModel").attr("data-Child_ta_id",Child_ta_id);

                $("#holdResponseModel").attr("data-Child_ta_id",Child_ta_id);
                $("#RejectResponseModel").attr("data-Child_ta_id",Child_ta_id);


                let hm =`<div class="respond-block">
                                    <div class="img-circle">
                                        <img src="${image}" alt="image">
                                    </div>
                                    <div>
                                        <h6>${department} (${rank})</h6>
                                        <p>Requested to Hire ${NoOfVacnacy} ${position}</p>
                                    </div>

                        </div>`;
                    $(".respond-main").html(hm);
            });

            // Hold Request Start

            $(document).on("click", "#holdResponseModel", function() {
                var Child_ta_id= $(this).attr('data-Child_ta_id');

                $("#Calender_ta_id").val(Child_ta_id);


            });
            $(document).on("click", ".destoryApplicant", function() {
                var base64_id= $(this).attr('data-id');
                var location= $(this).attr('data-location');
                    $.ajax({
                        url: "{{ route('resort.ta.destoryApplicant') }}",
                        type: "POST",
                        data: {base64_id:base64_id,"_token":"{{ csrf_token() }}" },

                        success: function(response) {
                            $('#respond-rejectModal').modal('hide');
                            if (response.success)
                            {

                                    toastr.success(response.message, "Success", {
                                        positionClass: 'toast-bottom-right'
                                    });
                                    $("#talentPool_"+location).remove();

                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        },
                        error: function(response) {
                            var errors = response.responseJSON;
                            var errs = '';
                            $.each(errors.errors, function(key, error) { // Adjust according to your response format
                                console.log(error);
                                errs += error + '<br>';
                            });
                            toastr.error(errs, { positionClass: 'toast-bottom-right' });
                        }
                    });

            });

            $('#HoldNewVacanciyForm').validate({
                rules: {
                    HoldDate: {
                        required: true,
                    }
                },
                messages: {
                    HoldDate: {
                        required: "Please select Hold Date.",
                    }
                },
                submitHandler: function(form) {
                    var formData = new FormData(form);
                    if (!isDateSelected) {

                        toastr.error("Please select a date from the calendar.", "Error", {
                            positionClass: 'toast-bottom-right'
                        });
                        return false;
                    }

                    $.ajax({
                        url: "{{ route('resort.ta.HiringNotification') }}",
                        type: "POST",
                        data: formData,
                        processData: false,
                        contentType: false,
                        success: function(response) {
                            $('#respond-HoldModel').modal('hide');
                            if (response.success)
                            {
                                $("#FreshHiringRequest").html(response.view);
                                toastr.success(response.message, "Success", {
                                    positionClass: 'toast-bottom-right'
                                });

                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        }

                    });
                }
            });

            // End of Hold Request.

            // Reject Vacanciy form
            $(document).on("click", "#RejectResponseModel", function() {
                var Child_ta_id= $(this).attr('data-Child_ta_id');

                $("#Rejectio_ta_id").val(Child_ta_id);

            });

            $('#rejectionNewVacanciyForm').validate({
                rules: {
                    New_Vacancy_Rejected: {
                        required: true,
                    }
                },
                messages :
                {
                    New_Vacancy_Rejected: {
                        required: "Please Enter Reason.",
                    }
                },
                submitHandler: function(form) {

                    var formData = new FormData(form);

                    $.ajax({
                        url: "{{ route('resort.ta.RejectionVcancies') }}",
                        type: "POST",
                        data: formData,
                        processData: false,
                        contentType: false,
                        success: function(response) {
                            $('#respond-rejectModal').modal('hide');
                            if (response.success)
                            {

                                $("#FreshHiringRequest").html(response.view);
                                    toastr.success(response.message, "Success", {
                                        positionClass: 'toast-bottom-right'
                                    });

                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        }
                    });
                }
            });

            // End of Reject Vacanciy form
            //  Approval

            flatpickr('#link_Expiry_date', {
                dateFormat: 'd/m/Y',
                allowInput: true,
                appendTo: document.body
            });
            $("#ApprovedResponseModel").on("click",function(){
                var ta_id= $(this).attr('data-ta_id');
                var Child_ta_id = $(this).attr('data-Child_ta_id');
                $.ajax({
                        url: "{{ route('resort.ta.ApprovedVcancies') }}",
                        type: "POST",
                        data: {ta_id:ta_id,Child_ta_id:Child_ta_id,"_token":"{{ csrf_token() }}" },

                        success: function(response) {
                            $('#respond-rejectModal').modal('hide');
                            if (response.success)
                            {
                                $('#respond-approvalModal').modal('show');
                                $("#FreshHiringRequest").html(response.view);
                                $(".todoList-main").html(response.Todolistview);
                                    toastr.success(response.message, "Success", {
                                        positionClass: 'toast-bottom-right'
                                    });

                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        },
                        error: function(response) {
                            var errors = response.responseJSON;
                            var errs = '';
                            $.each(errors.errors, function(key, error) { // Adjust according to your response format
                                console.log(error);
                                errs += error + '<br>';
                            });
                            toastr.error(errs, { positionClass: 'toast-bottom-right' });
                        }
                    });
            });

            $(document).on("click", ".jobAD-modal", function () {
                $("#jobAD-modal").modal("show");

                // Fetch data attributes
                let applicationUrlShow = $(this).data("applicationurlshow");
                let applicantLink = $(this).data("applicant_link");
                let jobAdv = $(this).data("jobadvertisement");
                let jobLink = $(this).data("link");
                let childId = $(this).data("ta_childid");
                let expiryDate = $(this).data("expirydate");
                let sourceLinks = $(this).data("source_links"); // This is the new data attribute

                // Set values in the modal
                $(".ta_child_id").val(childId);
                $(".AppendJobAdvLink").attr("href", applicantLink).text(applicationUrlShow);

                if (jobLink === "") {
                    $(".AppendJobAdvLink")
                        .attr("href", applicantLink)
                        .text(applicationUrlShow)
                        .attr("data-disabled", "true")
                        .addClass("ta-adv-disabled");
                    $(".Resort_id").val($(this).attr("data-Resort_id"));
                } else {
                    $(".AppendJobAdvLink")
                        .attr("href", applicantLink)
                        .text(applicationUrlShow)
                        .attr("data-disabled", "false")
                        .removeClass("ta-adv-disabled");
                    $("#link_Expiry_date").addClass("link_Expiry_date_" + childId);
                    $(".link_Expiry_date_" + childId).attr("disabled", "true");
                }

                if (expiryDate) {
                    var parts = expiryDate.split("-");
                    var formattedDate = parts[2] + "/" + parts[1] + "/" + parts[0];
                    $("#link_Expiry_date").datepicker("setDate", formattedDate);
                }

                $(".link_Job").val(applicantLink).addClass("link_Job_");
                $("#JobAdvertisementImage").attr("src", jobAdv);
                $(".DowloadAdvertisement").attr("data-hrefLink", jobAdv);

                // Handle Source Links
                let sourceLinksList = $("#sourceLinksList");
                let sourceLinksHidden = $("#sourceLinksHidden");
                sourceLinksList.empty(); // Clear previous links

                if (sourceLinks && sourceLinks.length) {
                    sourceLinksHidden.val(JSON.stringify(sourceLinks)); // Save links in hidden input
                    sourceLinks.forEach((link) => {
                        let listItem = $("<li></li>");
                        let anchor = $("<a></a>")
                            .attr("href", link)
                            .attr("target", "_blank")
                            .text(link);
                        listItem.append(anchor);
                        sourceLinksList.append(listItem);
                    });
                } else {
                    sourceLinksHidden.val(applicantLink); // Save default applicant link in hidden input
                    sourceLinksList.append(`<li><a href="${applicantLink}" target="_blank">${applicantLink}</a></li>`); // Display the default applicant link
                }
            });

            $(".AppendJobAdvLink").on('click', function (e) {
                if ($(this).attr('data-disabled') === 'true')
                {
                    e.preventDefault();
                }
            });

            $(document).on("click", ".DowloadAdvertisement", function() {

                var fileName = $(this).attr('data-hrefLink');

                var link = document.createElement('a');

                link.href = fileName;

                link.download = fileName.split('/').pop();  // This extracts the file name from the URL

                document.body.appendChild(link);

                link.click();

                document.body.removeChild(link);

            });

            //  jobAD-form
            $('#jobAD-form').validate({
                rules: {
                    link_Expiry_date: {
                        required: true,
                    }
                },
                messages :
                {
                    link_Expiry_date: {
                        required: "Please Select Expiry Date.",
                    }
                },
                submitHandler: function(form) {
                    var formData = new FormData(form);
                    $.ajax({
                        url: "{{ route('resort.ta.GenrateAdvLink') }}",
                        type: "POST",
                        data: formData,
                        processData: false,
                        contentType: false,
                        success: function(response) {
                            $('#respond-rejectModal').modal('hide');
                            if (response.success)
                            {
                                $(form)
                                .find('a')
                                .removeClass('ta-adv-disabled')
                                .attr('data-disabled', 'false')
                                $("#FreshHiringRequest").html(response.view);
                                    toastr.success(response.message, "Success", {
                                        positionClass: 'toast-bottom-right'
                                    });

                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        },
                        error: function(response) {
                            var errors = response.responseJSON;
                            var errs = '';
                            $.each(errors.errors, function(key, error) { // Adjust according to your response format
                                console.log(error);
                                errs += error + '<br>';
                            });
                            toastr.error(errs, { positionClass: 'toast-bottom-right' });
                        }
                    });
                }
            });

            //SortListed Employee
            $(document).on("click", ".SortlistedEmployee", function()
            {
                let resort_id= $(this).data('resort_id');
                let ApplicantID= $(this).data('applicantid');
                let ApplicantStatus_id= $(this).data('applicantstatus_id');
                $("#Resort_id").val(resort_id);
                $("#ApplicantID").val(ApplicantID);
                $("#ApplicantStatus_id").val(ApplicantStatus_id);
                $("#sendRequest-modal").modal("show");
            });

            $('#InterviewRequestSentForm').validate({
                rules: {
                    InterviewDate: {
                        required: true,
                    }
                },
                messages :
                {
                    InterviewDate: {
                        required: "Please Select Inteview Date.",
                    }
                },
                submitHandler: function(form) {
                    let Resort_id = $("#Resort_id").val();
                    let ApplicantID = $("#ApplicantID").val();
                    let ApplicantStatus_id = $("#ApplicantStatus_id").val();
                    let InterviewDate = $('#InterviewDate').val();

                    $.ajax({
                        url: "{{ route('resort.ta.ApplicantTimeZoneget') }}",
                        type: "POST",
                        data:{InterviewDate:InterviewDate,Resort_id:Resort_id, ApplicantID:ApplicantID, ApplicantStatus_id:ApplicantStatus_id,"_token":"{{ csrf_token()}}"},

                        success: function(response) {
                            if (response.success)
                            {
                                toastr.success(response.message, "Success", {
                                            positionClass: 'toast-bottom-right'
                                });
                                InterViewDate = response.InterviewDate;
                                $("#sendRequest-modal").modal("hide");
                                $("#TimeSlots-modal").modal("show");
                                $(".sendRequestTime-main").html(response.view);

                            }
                            else
                            {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        }
                    });
                }
            });

            $(document).on("focus", '[name^="MalidivanManualTime"], [name^="ApplicantManualTime"]', function () {
                $(".row_time").removeClass("active").find("input").prop("disabled", false);
                $('[name^="ApplicantInterviewtime"]').val('');
                $('[name^="ResortInterviewtime"]').val('');
            });
            $(document).on("change", '[name="MalidivanManualTime"]', function () {
                const timeValue = $(this).val(); // Get the value of the time input
                if (timeValue) {
                    const [hours, minutes] = timeValue.split(":"); // Split the time into hours and minutes
                    const period = hours >= 12 ? "PM" : "AM"; // Determine AM or PM
                    const formattedHours = hours % 12 || 12; // Convert to 12-hour format
                    let MalidivanManualTime1 = formattedHours +":"+minutes+" "+period;
                    $('[name="MalidivanManualTime1"]').val(MalidivanManualTime1); // Display in console
                } else {
                    console.log("No time selected");
                }
            });
            $(document).on("change", '[name="ApplicantManualTime"]', function () {
                const timeValue = $(this).val(); // Get the value of the time input
                if (timeValue) {
                    const [hours, minutes] = timeValue.split(":"); // Split the time into hours and minutes
                    const period = hours >= 12 ? "PM" : "AM"; // Determine AM or PM
                    const formattedHours = hours % 12 || 12; // Convert to 12-hour format
                    let ApplicantManualTime1 = formattedHours +":"+minutes+" "+period;
                    $('[name="ApplicantManualTime1"]').val(ApplicantManualTime1); // Display in console
                } else {
                    console.log("No time selected");
                }
            });

            $(document).on("click", ".Timezone_checkBox", function() {
                // Remove 'Active' class and enable all other rows
                $(".row_time").not($(this).closest(".row_time")).removeClass("active").find("input").prop("disabled", false);

                // Toggle 'active' class on the clicked row
                $(this).closest(".row_time").toggleClass("active");
                let location = $(this).data('id');

                if ($(this).closest(".row_time").hasClass("active")) {
                    // Disable other rows and clear all input values
                    $(".row_time").not($(this).closest(".row_time")).find("input").prop("disabled", true);
                    $('[name^="ApplicantInterviewtime"]').val('');
                    $('[name^="ResortInterviewtime"]').val('');

                    // Retrieve and set the data attributes for the selected row
                    let ApplicantInterviewtime = $(this).data('applicantinterviewtime');
                    let ResortInterviewtime = $(this).data('resortinterviewtime');

                    // Check if data attributes are undefined or null before setting
                    if (ApplicantInterviewtime) {
                        $("#ApplicantInterviewtime_" + location).val(ApplicantInterviewtime);
                    }

                    if (ResortInterviewtime) {
                        $("#ResortInterviewtime_" + location).val(ResortInterviewtime);
                    }
                } else {
                    // Enable all rows if no row is active
                    $(".row_time").find("input").prop("disabled", false);
                }
            });


            $('#TimeSlotsForm').validate({
                rules: {
                        SlotBook: {
                            required: function (element) {
                                // Require SlotBook only if both ManualTime fields are empty
                                return (
                                    $('[name="MalidivanManualTime"]').val().trim() === "" &&
                                    $('[name="ApplicantManualTime"]').val().trim() === ""
                                );
                            },
                        },
                        MalidivanManualTime: {
                            required: function (element) {
                                // Require ManualTime fields only if SlotBook is not selected
                                return $('[name="SlotBook"]:checked').length === 0;
                            },
                        },
                        ApplicantManualTime: {
                            required: function (element) {
                                // Same condition for the second ManualTime field
                                return $('[name="SlotBook"]:checked').length === 0;
                            },
                        },
                    },
                    messages: {
                        SlotBook: {
                            required: "Please select a valid time slot or enter a manual time.",
                        },
                        MalidivanManualTime: {
                            required: "Please enter Malidivan Manual Time or select a valid time slot.",
                        },
                        ApplicantManualTime: {
                            required: "Please enter Applicant Manual Time or select a valid time slot.",
                        },
                    },
                errorPlacement: function(error, element) {
                    if (element.hasClass("Timezone_checkBox")) {
                        // Append error message after the .row_time element
                        element.closest(".row_time").after(error);
                        } else {
                            error.insertAfter(element); // Default behavior
                        }
                    },
                    submitHandler: function(form) {
                        var formData = new FormData(form);

                        $.ajax({
                        url: "{{ route('resort.ta.InterviewRequest') }}",
                        type: "POST",
                        data: formData,
                        processData: false,
                        contentType: false,

                        success: function(response) {
                            if (response.success) {
                                toastr.success(response.message, "Success", {
                                    positionClass: 'toast-bottom-right'
                                });


                                $("#sendRequest-modal").modal("hide");
                                $("#TimeSlots-modal").modal("hide");
                                $(".sendRequestTime-main").html(response.view);
                                $("#todoList-main").html( response.TodoDataview);
                                console.log(response,response.Final_response_data);
                                $("#Final_response_data").html(response.Final_response_data);
                                $("#sendRequestFinal-modal").modal("show");
                                
                            } else {
                                toastr.error(response.message, "Error", {
                                    positionClass: 'toast-bottom-right'
                                });
                            }
                        }
                    });
                }
            });

        });
    </script>

    
    <script>
         $(document).ready(function () {
            $('#ResortPosition').select2({
                placeholder: "Select a Poitions", // Placeholder text
                allowClear: true // Adds a clear (X) button to reset the dropdown
            });

            DutyRosterList();

            $('#ResortPosition').on('change', function () {
                DutyRosterList();
            });
            $('#RosterDate').on('change', function () {
                DutyRosterList();
            });
            $('#RosterDate').datepicker({
                format: 'dd/mm/yyyy',
                autoclose: true,
                todayHighlight: true
            }).datepicker('setDate', new Date());

        });
        
        function DutyRosterList(){

            if ($.fn.DataTable.isDataTable('#DutyRoster')){
                $('#DutyRoster').DataTable().destroy();
            }
            var DutyRoster = $('#DutyRoster').DataTable({
                searching: false,
                bLengthChange: false,
                bFilter: true,
                bInfo: true,
                bAutoWidth: false,
                scrollX: true,
                iDisplayLength: 6,
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('resort.timeandattendance.DutyRosterdashboardTable')}}",
                    type: 'GET',
                    data: function(d) {
                        d.ResortDepartment = $("#ResortDepartment").val();
                        d.RosterDate = $('#RosterDate').val();
                        d.Positions  = $('#ResortPosition').val();
                    }
                },
                columns: [
                    { data: 'EmployeeName', name: 'EmployeeName', render: function (data, type, row) {
                        return `<div class="tableUser-block">
                            <div class="img-circle"><img src="${row.profileImg || '{{ url(config('settings.default_picture')) }}'}" alt="user"></div>
                            <span class="userApplicants-btn" data-id="${row.id}">${row.EmployeeName}</span>
                        </div>`;
                    }},
                    { data: 'Position', name: 'Position' },
                    { data: 'Shift', name: 'Shift' }
                ]
            });
        }

    </script>
@endsection

