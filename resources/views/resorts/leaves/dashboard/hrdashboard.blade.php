@extends('resorts.layouts.app')
@section('page_tab_title' ,"Dashboard")

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    /* Same requested push as the Payroll / Talent Acquisition / People /
       Time and Attendance dashboards — extra breathing room between the
       hero and the KPI row below it, scoped to this page (.page-hedding's
       own margin-bottom is shared by every page's hero). padding-bottom,
       not margin: adjacent sibling margins collapse to the larger of the
       two rather than summing. Below Bootstrap's sm breakpoint the extra
       padding pushes the KPI row's first card into the teal hero curve's
       rounded bottom-left corner (body::before, border-radius 0 0 50px
       50px) — same collision found on Payroll — neutralized below 576px. */
    #leave-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #leave-hero { padding-bottom: 0; }
    }
</style>
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="leave-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Leave</span>
                        <h1>Dashboard</h1>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 g-xxl-4 card-heigth">
            <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card dashboard-boxcard timeAttend-boxcard">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <p class="mb-0 fw-500">Total Applied Leaves</p>
                            <strong>{{$total_applied_leaves ?? 0}}</strong>
                        </div>
                        <!-- <a href="#">
                            <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                        </a> -->
                    </div>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card dashboard-boxcard timeAttend-boxcard">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <p class="mb-0  fw-500">Approved</p>
                            <strong>{{$total_approved_leaves ?? 0}}</strong>
                        </div>
                        <!-- <a href="#">
                            <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                        </a> -->
                    </div>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card dashboard-boxcard timeAttend-boxcard">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <p class="mb-0  fw-500">Rejected</p>
                            <strong>{{$total_rejected_leaves ?? 0}}</strong>
                        </div>
                        <!-- <a href="#">
                            <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                        </a> -->
                    </div>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card dashboard-boxcard timeAttend-boxcard">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <p class="mb-0  fw-500">Pending</p>
                            <strong>{{$total_pending_leaves ?? 0}}</strong>
                        </div>
                        <!-- <a href="#">
                            <img src="{{ URL::asset('resorts_assets/images/arrow-right-circle.svg')}}" alt="" class="img-fluid">
                        </a> -->
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-md-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card" id="card-onLeave">
                    <div class="card-title">
                        <div class="row justify-content-between align-items-center g-1">
                            <div class="col">
                                <h3>Who's On Leave</h3>
                            </div>
                            <div class="col-auto">
                                <div class="form-group" style="width: 140px;">
                                    <select class="form-select dd-native-select filter-leave" id="filterLeaveFilter" aria-label="Default select example" data-url="{{ route('getEmployeesOnLeave') }}">
                                        <option value="Today" selected>Today</option>
                                        <option value="Tomorrow">Tomorrow</option>
                                    </select>
                                    <div class="dd" data-target="#filterLeaveFilter">
                                        <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="dd-lbl">Today</span>
                                            <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                        </button>
                                        <div class="dd-panel" role="listbox" aria-label="Leave Filter">
                                            <div class="dd-scroll">
                                                <div class="dd-item active" role="option" data-value="Today"><span class="dd-nm">Today</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                <div class="dd-item" role="option" data-value="Tomorrow"><span class="dd-nm">Tomorrow</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="leaveUser-main" id="onleave">
                        <!-- Leave list will be dynamically updated here -->
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-md-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card" id="card-upLeave">
                    <div class="card-title">
                        <div class="row justify-content-between align-items-center g-1">
                            <div class="col">
                                <h3>Upcoming Leaves</h3>
                            </div>
                            <div class="col-auto">
                                <div class="form-group">
                                    <select class="form-select dd-native-select" id="upcomingLeaveFilter" aria-label="Filter Upcoming Leaves">
                                        <option value="week" selected>This Week</option>
                                        <option value="month">This Month</option>
                                    </select>
                                    <div class="dd" data-target="#upcomingLeaveFilter">
                                        <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="dd-lbl">This Week</span>
                                            <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                        </button>
                                        <div class="dd-panel" role="listbox" aria-label="Upcoming Leaves">
                                            <div class="dd-scroll">
                                                <div class="dd-item active" role="option" data-value="week"><span class="dd-nm">This Week</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                <div class="dd-item" role="option" data-value="month"><span class="dd-nm">This Month</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="leaveUser-main" id="upcomingLeavesContainer">
                        <!-- Dynamic content will be loaded here via AJAX -->
                    </div>
                </div>
            </div>
            <div class="col-xl-6 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card h-auto" id="card-chartLeave">
                    <div class="card-title">
                        <div class="row justify-content-between align-items-center g-1">
                            <div class="col">
                                <h3 class="text-nowrap">Leave History</h3>
                            </div>
                            <div class="col-auto">
                                <div class="form-group">
                                    <select class="form-select dd-native-select YearWiseLeaveHistory" id="yearWiseLeaveHistory" aria-label="Default select example">
                                        <?php
                                        $currentYear = date('Y');

                                        for ($i = 0; $i < 3; $i++) {
                                            $startYear = $currentYear - $i;
                                            $endYear = $startYear + 1;

                                            echo "<option value=\"$startYear\"";

                                            if ($i == 0)
                                            {
                                                echo " selected";
                                            }

                                            echo ">Jan $startYear - Dec $startYear</option>";
                                        }
                                        ?>
                                    </select>
                                    <div class="dd" data-target="#yearWiseLeaveHistory">
                                        <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="dd-lbl">Jan <?php echo $currentYear; ?> - Dec <?php echo $currentYear; ?></span>
                                            <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                        </button>
                                        <div class="dd-panel" role="listbox" aria-label="Year">
                                            <div class="dd-scroll">
                                                <?php
                                                for ($i = 0; $i < 3; $i++) {
                                                    $startYear = $currentYear - $i;
                                                    $activeCls = $i == 0 ? ' active' : '';
                                                    echo "<div class=\"dd-item{$activeCls}\" role=\"option\" data-value=\"{$startYear}\"><span class=\"dd-nm\">Jan {$startYear} - Dec {$startYear}</span><svg class=\"dd-tick\" width=\"15\" height=\"15\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2.4\"><path d=\"M20 6L9 17l-5-5\"/></svg></div>";
                                                }
                                                ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <canvas id="myStackedBarChart" class="mb-3"></canvas>
                </div>
            </div>
            @include('resorts.leaves.dashboard._travel_risks')
            <div class="col-12 @if(App\Helpers\Common::checkRouteWisePermission('leave.request',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card h-auto">
                    <div class="card-title">
                        <div class="row justify-content-between align-items-center g-md-3 g-1">
                            <div class="col">
                                <h3 class="text-nowrap">Leave Requests</h3>
                            </div>
                            @if($show_department_filter ?? true)
                            <div class="col-auto">
                                <div class="form-group">
                                    <select id="department-filter" class="form-select dd-native-select" aria-label="Default select example">
                                        <option value="">All Departments</option>
                                        @if($resort_departments)
                                            @foreach($resort_departments as $dept)
                                                <option value="{{$dept->id}}">{{$dept->name}}</option>
                                            @endforeach
                                        @endif
                                    </select>
                                    <div class="dd" data-target="#department-filter">
                                        <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="dd-lbl">All Departments</span>
                                            <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                        </button>
                                        <div class="dd-panel" role="listbox" aria-label="Department">
                                            <div class="dd-scroll">
                                                <div class="dd-item active" role="option" data-value=""><span class="dd-nm">All Departments</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                @if($resort_departments)
                                                    @foreach($resort_departments as $dept)
                                                        <div class="dd-item" role="option" data-value="{{ $dept->id }}"><span class="dd-nm">{{ $dept->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    @endforeach
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @endif
                            <div class="col-auto"><a href="{{route('leave.request')}}" class="a-link">View All</a></div>
                        </div>
                    </div>
                    <table id="leave-request-table" class="table table-leaveReq w-100">
                        <thead>
                            <tr>
                                <th>Employee ID</th>
                                <th>Employee Name</th>
                                <th>Department</th>
                                <th>From</th>
                                <th>To</th>
                                <th>Total Days</th>
                                <th>Leave Type</th>
                                <th>Attachment</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="leave-requests-body">
                            <!-- Dynamic rows will be inserted here -->
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Wave C: seasonal leave patterns (24 months, deterministic peaks; AI bullets once the queued job stored them). --}}
            <div class="col-xl-4 col-md-6">
                <div class="card h-100" id="card-leaveSeasonal">
                    <div class="card-title"><h3>Seasonal leave patterns</h3></div>
                    <ul class="small ps-3 mb-0" id="leaveSeasonalList" aria-live="polite"><li class="text-muted">Loading…</li></ul>
                </div>
            </div>
            <div class="col-xl-4 col-md-6 @if(App\Helpers\Common::checkRouteWisePermission('resort.upcomingholiday.list',config('settings.resort_permissions.view')) == false) d-none @endif">
                <div class="card card-upcomingLeve">
                    <div class="card-title">
                        <div class="row g-1">
                            <div class="col">
                                <h3>Upcoming Public Holidays</h3>
                            </div>
                            <div class="col-auto">
                                <a href="{{route('resort.upcomingholiday.list')}}" class="a-link">View all</a>
                            </div>
                        </div>
                    </div>
                    <div class="leaveUser-main">
                        @if($upcomingHolidays && $upcomingHolidays->count() > 0)
                            @foreach($upcomingHolidays as $holiday)
                                <div class="leaveUser-bgBlock">
                                    <h6>{{ $holiday->PublicHolidayName }}</h6>
                                    <p>
                                        {{ \Carbon\Carbon::parse($holiday->PublicHolidaydate)->format('d M, D') }}
                                    </p>
                                </div>
                            @endforeach
                        @else
                            <p>No upcoming holidays available.</p>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="card card-upcomingBirthLeve">
                    <div class="card-title">
                        <div class="row g-1">
                            <div class="col">
                                <h3>Upcoming Birthdays</h3>
                            </div>
                            <div class="col-auto">
                                <a href="{{route('resort.upcomingBirthdays.list')}}" class="a-link">View all</a>
                            </div>
                        </div>
                    </div>
                    <div class="leaveUser-main">
                        <div class="leaveUser-bgBlock">
                            <h6>Today</h6>
                        </div>
                        @if($todayBirthdays)
                            @foreach($todayBirthdays as $employee)
                                <div class="leaveUser-block">
                                    <div class="img-circle">
                                        <img src="{{ $employee->profile_picture }}" alt="image">
                                    </div>
                                    <div>
                                        <h6>{{ $employee->resortAdmin->first_name }} {{ $employee->resortAdmin->last_name }}</h6>
                                        <p>{{ $employee->position->position_title }}</p>
                                        <div class="d-flex">
                                            <a href="#" class="a-linkTheme">Send Message</a>
                                            <a href="#" class="a-link notify-birthday" data-employee-id="{{ $employee->id }}">Notify All Employees</a>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        @endif
                        <div class="leaveUser-bgBlock">
                            <h6>Tomorrow</h6>
                        </div>
                        @if($tomorrowBirthdays)
                            @foreach($tomorrowBirthdays as $employee)
                                <div class="leaveUser-block">
                                    <div class="img-circle">
                                        <img src="{{ $employee->profile_picture }}" alt="image">
                                    </div>
                                    <div>
                                        <h6>{{ $employee->resortAdmin->first_name }} {{ $employee->resortAdmin->last_name }}</h6>
                                        <p>{{ $employee->position->position_title }}</p>
                                    </div>
                                </div>
                            @endforeach
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-lg-4 col-md-6">
                        <div class="card card-wiINsight wai-narrative">
                            @php $meta = $leaveInsights['_meta'] ?? null; @endphp
                            <div class="wai-head">
                                <h2>WAI Insights</h2>
                                @if($meta)
                                    <div class="wai-head-meta">
                                        <span>Updated {{ $meta['generated_at']->diffForHumans() }}</span>
                                        @if($meta['can_regenerate'])
                                            <a href="?regenerate_insights=1">Regenerate</a>
                                        @else
                                            <span title="{{ $meta['next_available']->format('d M Y, H:i') }}">&middot; Regenerate available {{ $meta['next_available']->diffForHumans() }}</span>
                                        @endif
                                    </div>
                                @endif
                            </div>
                            <div class="leaveUser-main wai-narrative-body">
                                @php
                                    $leaveInsightRows = [
                                        ['key' => 'occupancy', 'default' => 'Occupancy & Leave Window',       'modal' => 'leaveInsightOccupancyModal'],
                                        ['key' => 'peak',      'default' => 'AI Forecasted Peak Leave Periods', 'modal' => 'leaveInsightPeakModal'],
                                        ['key' => 'behavior',  'default' => 'Employee Leave Behavior Analysis', 'modal' => 'leaveInsightBehaviorModal'],
                                    ];
                                @endphp
                                @foreach ($leaveInsightRows as $lc)
                                    @php $hasRecommendation = !empty($leaveInsights[$lc['key']]['recommendation']); @endphp
                                    <div class="wai-row">
                                        <div class="wai-row-icon {{ $hasRecommendation ? 'is-flagged' : 'is-ok' }}">
                                            <i class="fa-solid {{ $hasRecommendation ? 'fa-triangle-exclamation' : 'fa-check' }}"></i>
                                        </div>
                                        <div class="wai-row-body">
                                            <h6>{{ $leaveInsights[$lc['key']]['title'] ?? $lc['default'] }}</h6>
                                            <p class="wai-row-text">{{ $leaveInsights[$lc['key']]['body'] ?? '' }}</p>
                                            <div class="lnkrow">
                                                @if($hasRecommendation)
                                                    <button type="button" class="lnk-rec"
                                                        data-title="{{ $leaveInsights[$lc['key']]['title'] ?? $lc['default'] }}"
                                                        data-rec="{{ $leaveInsights[$lc['key']]['recommendation'] }}"
                                                        data-details="{{ $lc['modal'] }}">View recommendation &rarr;</button>
                                                    <span class="sep"></span>
                                                @endif
                                                <a href="#" class="lnk" data-details="{{ $lc['modal'] }}">View details &rarr;</a>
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

@include('resorts.leaves.dashboard._insight_modals')
@includeWhen(isset($leaveInsights), 'partials._wai_insight_modals')

<!-- Modal HTML -->
<div id="rejectionModal" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Reason for Rejection</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <textarea id="rejectionReason" class="form-control" rows="3" placeholder="Enter a reason (optional)"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn leave-btn-neutral" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="confirmRejectBtn" class="btn leave-btn-critical">Reject</button>
            </div>
        </div>
    </div>
</div>

@include('resorts.leaves._leave_buttons_v2_styles')
@include('resorts._dropdown_styles')
@include('resorts._dropdown_script')
@endsection

@section('import-css')
<style>
    /* WAI Insights — same gradient header as the other WAI Insights cards
       (Time and Attendance, Payroll, Talent Acquisition). This card's 3
       checks (occupancy, peak, behavior) are narrative AI insights — title
       + descriptive body + optional recommendation — not pass/fail
       compliance counts, so no hero/count here either, same reasoning as
       the other narrative-style cards: icon is amber when there's a
       recommendation worth acting on, teal tick when the insight is
       purely informational. No fixed card height here — unlike Payroll/TA,
       this card never had one to preserve. */
    .card-wiINsight.wai-narrative { padding: 0; overflow: hidden; border-radius: 16px; }
    .wai-narrative .wai-head { position: relative; overflow: hidden; padding: 17px 18px; }
    .wai-narrative .wai-head::before {
        content: ""; position: absolute; inset: 0; pointer-events: none;
        background: linear-gradient(110deg, var(--teal) 0%, #0e8a9e 40%, #7fa61e 70%, var(--lime) 100%);
    }
    .wai-narrative .wai-head::after {
        content: ""; position: absolute; inset: 0; pointer-events: none;
        background: linear-gradient(110deg, rgba(1,40,48,.35), transparent 55%);
    }
    .wai-narrative .wai-head h2 { position: relative; color: #fff; font-size: 18px; font-weight: 600; margin: 0; }
    .wai-narrative .wai-head-meta { position: relative; margin-top: 4px; font-size: 10.5px; font-weight: 500; color: rgba(255,255,255,.75); display: flex; gap: 6px; }
    .wai-narrative .wai-head-meta a { color: #fff; font-weight: 600; text-decoration: underline; }

    .wai-narrative-body { padding: 16px; }
    .wai-narrative .wai-row { display: flex; align-items: flex-start; gap: 12px; padding: 12px 2px; border-bottom: 1px solid #F2F6F6; }
    .wai-narrative .wai-row:last-child { border-bottom: none; }
    .wai-narrative .wai-row-icon { width: 32px; height: 32px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; margin-top: 2px; }
    .wai-narrative .wai-row-icon.is-ok { background: var(--positive-bg); color: var(--positive); }
    .wai-narrative .wai-row-icon.is-flagged { background: var(--warning-bg); color: var(--warning); }
    .wai-narrative .wai-row-body { flex: 1 1 auto; min-width: 0; }
    .wai-narrative .wai-row-body h6 { margin: 0 0 4px; font-size: 14px; font-weight: 600; color: var(--ink); }
    .wai-narrative .wai-row-text { margin: 0 0 4px; font-size: 14px; color: var(--muted); line-height: 1.5; }
    .wai-narrative .wai-row-link { display: inline-block; margin-top: 2px; font-size: 14px; font-weight: 600; color: var(--teal); }
</style>
@endsection

@section('import-scripts')
<script type="text/javascript">
    const leaveDetailsBaseUrl = "{{ url('leave.details') }}";

    function fetchLeaveData(filter) {
        const url = $('.filter-leave').data('url'); // Get the route URL from the dropdown

        $.ajax({
            url: url,
            type: 'GET',
            data: { filter: filter },
            success: function (data) {
                const leaveList = $('#onleave');
                leaveList.empty(); // Clear existing content
                console.log(data.data);
                if (data.data.length>0) {
                    data.data.forEach(employee => {
                        leaveList.append(`
                            <div class="leaveUser-block">
                                <div class="img-circle">
                                    <img src="${employee.profile_picture}" alt="image">
                                </div>
                                <div>
                                    <h6>${employee.first_name} ${employee.last_name}</h6>
                                    <p>${employee.position}</p>
                                </div>
                                <div><span class="badge" style="color:${employee.color}; background:${employee.color}1F;">${employee.leave_type}</span></div>
                            </div>
                        `);
                    });
                } else {
                    leaveList.append('<p class="text-center">No employees on leave for the selected date.</p>');
                }
            },
            error: function (xhr, status, error) {
                console.error('Error fetching leave data:', error);
            }
        });
    }

    // Fetch data on dropdown change
    $('.filter-leave').on('change', function () {
        const filter = $(this).val();
        fetchLeaveData(filter);
    });

    // Trigger default fetch for 'Today'
    fetchLeaveData('Today');

    function loadUpcomingLeaves(filter) {
        $.ajax({
            url: "{{ route('getUpcomingLeaves') }}", // Add the correct route name here
            type: "GET",
            data: { filter: filter },
            beforeSend: function () {
                $('#upcomingLeavesContainer').html('<p>Loading...</p>');
            },
            success: function (response) {
                let content = '';
                if (response.data.length > 0) {
                    response.data.forEach(employee => {
                        content += `
                            <div class="leaveUser-block">
                                <div class="img-circle">
                                    <img src="${employee.profile_picture}" alt="image">
                                </div>
                                <div>
                                    <h6>${employee.first_name} ${employee.last_name}</h6>
                                    <p>${employee.position}</p>
                                    <span class="badge badge-themeNew1"><i class="fa-regular fa-calendar"></i> ${employee.leave_dates}</span>
                                </div>
                                <div>
                                    <span class="badge" style="color:${employee.color}; background:${employee.color}1F;">${employee.leave_type}</span>
                                    <span class="total">Total: ${employee.total_days}</span>
                                </div>
                            </div>
                        `;
                    });
                } else {
                    content = '<p>No upcoming leaves found.</p>';
                }
                $('#upcomingLeavesContainer').html(content);
            },
            error: function () {
                $('#upcomingLeavesContainer').html('<p>Error loading data.</p>');
            }
        });
    }

    // Load initial data for this week
    loadUpcomingLeaves('week');

    // Reload data when filter changes
    $('#upcomingLeaveFilter').change(function () {
        const filter = $(this).val();
        loadUpcomingLeaves(filter);
    });

    $('#leave-request-table tbody').empty();
    if ($.fn.DataTable.isDataTable('#leave-request-table'))
    {
        $('#leave-request-table').DataTable().destroy();
    }
    // Initialize DataTable with AJAX for server-side processing
    var table = $('#leave-request-table').DataTable({
        searching: false,
        bLengthChange: false,
        bFilter: true,
        bInfo: true,
        bAutoWidth: false,
        scrollX: true,
        iDisplayLength: 10,
        processing: true,
        serverSide: true,
        ordering: true, 
        ajax: function(data, callback, settings) {
            // Get the department filter value
            var departmentId = ($('#department-filter').length ? $('#department-filter').val() : '') || '';
        
            // Extract ordering information
            var order = {};
            if (data.order && data.order.length > 0) {
                var columnIndex = data.order[0].column;
                var columnName = data.columns[columnIndex].data;
                var direction = data.order[0].dir;
                order = {
                    column: columnName,
                    dir: direction
                };
            }

            $.ajax({
                url: "{{ route('leave-requests.get') }}",
                method: "GET",
                data: {
                    department_id: departmentId,
                    start: settings.start, // For pagination
                    length: settings.length, // For pagination
                    order: order, // For sorting
                },
                success: function(response) {

                    callback({
                        draw: settings.draw,
                        recordsTotal: response.recordsTotal, // Total records
                        recordsFiltered: response.recordsFiltered, // Filtered records
                        data: response.data, // Data for the current page
                        permission: response.permission // Pass permissions to the DataTable
                    });
                }
            });
        },
        columns: [
            {   
            data: 'employee_id' },
            {   
                data: 'full_name', render: function(data, type, row) {
                return '<div class="tableUser-block"><div class="img-circle"><img src="'+row.profile_picture+'" alt="user"></div><span class="userApplicants-btn">'+ row.first_name + ' ' + row.last_name + '</span>' + (row.priority && row.priority.label !== 'low' ? ' <span class="badge ' + (row.priority.label === 'high' ? 'badge-themeDanger' : 'badge-themeWarning') + '" title="' + row.priority.reason + '">' + (row.priority.label === 'high' ? 'Urgent' : 'Soon') + '</span>' : '') + '</div>';
            }},
            {   
                data: 'department', render: function(data, type, row) {
                return '<td>'+row.department+' <span class="badge badge-themeLight">'+row.code+'</span></td>';
            }},
            {   
                data: 'from_date' },
            {   
                data: 'to_date' },
            {   
                data: 'total_days' },
            {   
                data: 'leave_type' },
            {   
                data: 'attachments',
                render: function(data, type, row) {
                    // Check if there's an attachment
                    if (row.attachments) {
                        return `<a href="${row.attachments}" target="_blank">
                                    <img src="/resorts_assets/images/pdf1.svg" alt="icon">
                                </a>`;
                    } else {
                        return 'No attachments'; // Return an empty string if there's no attachment
                    }
                }
            },
            {   
                data: 'leave_status',
                render: function(data, type, row) {
                    let statusClass = 'badge-secondary'; // Default class

                    // Check for specific keywords in the status text and assign the appropriate class
                    if (row.status_text.includes('Approved')) {
                        statusClass = 'badge-themeSuccess'; // Green for approved
                    } else if (row.status_text.includes('Rejected')) {
                        statusClass = 'badge-themeDanger'; // Red for rejected
                    } else if (row.status_text.includes('Pending')) {
                        statusClass = 'badge-themeWarning'; // Yellow for pending
                    }

                    // Render the badge with the dynamic class and status text
                    return `<span class="badge ${statusClass}">${row.status_text}</span>`;
                }
            },
            {
                data: 'action',
                render: function(data, type, row , meta) {
                    var permission = meta.settings.json ? meta.settings.json.permission : '';
                    var canApprove = row.hasOwnProperty('can_approve') ? row.can_approve : true;
                    var approveRejectClass = (permission + (canApprove ? '' : ' d-none')).trim();
                    return `
                        <a title="Leave Details" href="${row.routes}" class="eye-btn mx-1 ">
                            <i class="fa-regular fa-eye"></i>
                        </a>
                        <a href="#" class="correct-btn mx-1 approve-btn ${approveRejectClass}" data-leave-id="${row.id}">
                                <i class="fa-solid fa-check"></i>
                        </a>
                        <a href="#" class="close-btn mx-1 reject-btn ${approveRejectClass}" data-leave-id="${row.id}">
                            <i class="fa-solid fa-xmark"></i>
                        </a>
                    `;
                }
            },
        ],
    });

    // Trigger table reload when department filter changes
    $('#department-filter').on('change', function() {
        table.ajax.reload(); // Reload the DataTable with the new department filter
    });

    let currentLeaveId = null; // To track the leave ID being rejected

    $('#leave-request-table').on('click', '.approve-btn', function () {
        const leaveId = $(this).data('leave-id');

        // Perform the approval action
        handleLeaveAction(leaveId, 'Approved', '');
    });

    $('#leave-request-table').on('click', '.reject-btn', function () {
        currentLeaveId = $(this).data('leave-id');

        // Show the rejection modal
        $('#rejectionModal').modal('show');
    });

    $('#confirmRejectBtn').on('click', function () {
        const reason = $('#rejectionReason').val(); // Get the reason (optional)

        // Perform the rejection action
        handleLeaveAction(currentLeaveId, 'Rejected', reason);

        // Hide the modal
        $('#rejectionModal').modal('hide');
        $('#rejectionReason').val(''); // Clear the input for the next use
    });

    function handleLeaveAction(leaveId, action, reason) {
        $.ajax({
            url: "{{route('leave.handleAction')}}",
            method: 'POST',
            data: {
                leave_id: leaveId,
                action: action,
                reason: reason,
                _token: $('meta[name="csrf-token"]').attr('content'),
            },
            success: function (response) {
                // console.log(response);
                if (response.status == "success") {
                    toastr.success(response.message, "Success", {
                        positionClass: 'toast-bottom-right'
                    });

                    window.setTimeout(function () {
                        window.location.reload();
                    }, 2000);
                } else {
                    toastr.error(response.message, "Error", {
                        positionClass: 'toast-bottom-right'
                    });
                }
            },
            error: function (xhr) {
                if (xhr.status === 403) {
                    let response = xhr.responseJSON;
                    if (response.status == "error") {
                        toastr.error(response.message, "Error", {
                            positionClass: 'toast-bottom-right'
                        });
                    }
                } else {
                    toastr.error("An unexpected error occurred. Please try again.", "Error", {
                        positionClass: 'toast-bottom-right'
                    });
                }
            }
        });
    }

    function equalizeHeights() {
        // Get the elements
        const block1 = document.getElementById('card-chartLeave');
        const block2_1 = document.getElementById('card-upLeave');
        const block2_2 = document.getElementById('card-onLeave');

        // Check if elements exist
        if (block1 && block2_1 && block2_2) {
            // Get the height of block1
            const block1Height = block1.offsetHeight;

            // Set the height of block2 elements to match block1's height
            block2_1.style.height = block1Height + 'px';
            block2_2.style.height = block1Height + 'px';
        }
    }

    window.onload = equalizeHeights; // Initial height adjustment

    // Adjust heights on window resize
    window.onresize = equalizeHeights;

</script>
<script type="module">
    document.addEventListener('DOMContentLoaded', function () {
        document.body.addEventListener('click', function (e) {
            if (e.target && e.target.classList.contains('notify-birthday')) {
                const employeeId = e.target.getAttribute('data-employee-id');
                console.log('Notify button clicked for employee ID:', employeeId);

                // Call the function to send notifications
                sendBirthdayNotification(employeeId);
            }
        });
    });

    const routes = {
        sendBirthdayNotification: "{{ route('birthday.notification.send') }}"
    };
    function sendBirthdayNotification(employeeId) {
        fetch(routes.sendBirthdayNotification, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify({ employee_id: employeeId })
        })
            .then(response => response.json())
            .then(data => {
                if (data.status === 'success') {
                    alert('Birthday notifications sent successfully!');
                } else {
                    alert(data.message || 'Failed to send notifications. Try again.');
                }
            })
            .catch(error => console.error('Error:', error));
    }

    var ctx = document.getElementById('myStackedBarChart').getContext('2d');
    var myStackedBarChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: [],
            datasets: []
        },
        options: {
            plugins: {
                legend: {
                    display: true
                }
            },
            scales: {
                x: {
                    stacked: true
                },
                y: {
                    stacked: true,
                    beginAtZero: true,
                    ticks: {
                        stepSize: 20
                    }
                }
            }
        }
    });
    // datasets are populated entirely by the AJAX response below (server-
    // supplied colours, out of scope) — only axes/legend retheme.
    if (window.WaiChart) window.WaiChart.registerForTheme(myStackedBarChart);

    // Function to fetch and update the chart
    function GetLeaveHistory() {
        $.ajax({
            url: "{{ route('leave-chart-data') }}", // Replace with your actual route
            type: "POST",
            data: {
                "_token": "{{ csrf_token() }}",
                "YearWiseLeaveHistory": $(".YearWiseLeaveHistory").val()
            },
            success: function (response) {
            console.log(response);
                myStackedBarChart.data.labels = response.labels;
                myStackedBarChart.data.datasets = response.datasets;
                myStackedBarChart.update();
            },
            error: function (xhr) {
                console.error("Failed to fetch chart data", xhr);
            }
        });
    }

    // Trigger data load on dropdown change
    $(document).on("change", ".YearWiseLeaveHistory", function () {
        GetLeaveHistory();
    });

    // Initial chart load
    GetLeaveHistory();

</script>
<script>
$(function () {
    $.get("{{ route('leave.ai.seasonal') }}").done(function (r) {
        var $ul = $('#leaveSeasonalList').empty();
        (r.bullets || []).forEach(function (b) { $ul.append($('<li></li>').text(b)); });
        if (r.ai) { $ul.append('<li class="list-unstyled text-muted mt-1"><span class="badge badge-themeLight">AI</span> summary of the numbers</li>'); }
    }).fail(function () { $('#leaveSeasonalList').html('<li class="text-muted">Not available.</li>'); });
});
</script>
@endsection