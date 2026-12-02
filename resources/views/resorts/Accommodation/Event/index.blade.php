
@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@if ($message = Session::get('success'))
    <div class="alert alert-success">
        <p>{{ $message }}</p>
    </div>
@endif

@section('content')
<style>
    #accommodation-event-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #accommodation-event-hero { padding-bottom: 0; }
    }
</style>
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="accommodation-event-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Accommodation</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
                <div class="col-auto">
                    <div class="d-flex justify-content-end">
                        <a href="#createTask-modal" data-bs-toggle="modal" class="wai-btn wai-btn-primary @if(App\Helpers\Common::checkRouteWisePermission('resort.accommodation.event',config('settings.resort_permissions.create')) == false) d-none @endif">Create Task</a>
                    </div>
                </div>
            </div>
        </div>

        <div class="acal-wrap">
            <section class="acal-card acal-main">
                <div id="calendar"></div>
            </section>

            <aside class="acal-card acal-side">
                <div class="acal-sh">
                    <h3 id="acalTitle">Requests</h3>
                    <span class="acal-count" id="acalCount"></span>
                    <button type="button" class="acal-all" id="acalAll" hidden>Show all</button>
                    <div class="acal-key" aria-label="Priority colours">
                        <span class="acal-p-high">High</span><span class="acal-p-medium">Medium</span><span class="acal-p-low">Low</span>
                    </div>
                </div>
                <div class="acal-list" id="calsidebar"></div>
            </aside>
        </div>
    </div>
</div>

<div class="modal fade" id="createTask-modal" tabindex="-1" aria-labelledby="createTaskTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="acal-mh">
                <h5 id="createTaskTitle">Create Task</h5>
                <p>Schedule maintenance or housekeeping for a building or room.</p>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="CreateMaintenanceForm" novalidate>
                @csrf
                <div class="modal-body">
                    <div>
                        <h6>When</h6>
                        <div class="acal-g3">
                            <div class="acal-f" id="acalDate">
                                <label class="acal-lb" for="start_date">Date</label>
                                <input type="text" class="form-control" name="date" id="start_date" placeholder="Select date">
                            </div>
                            <div class="acal-f">
                                <span class="acal-lb">Start</span>
                                <select class="dd-native-select" id="start_time" name="start_time"></select>
                            <div class="dd" data-target="#start_time">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="Start time">
                                    <span class="dd-lbl">Start time</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Start time">
                                    <div class="dd-scroll"></div>
                                </div>
                            </div>
                            </div>
                            <div class="acal-f acal-end">
                                <span class="acal-lb">End</span>
                                <select class="dd-native-select" id="end_time" name="end_time"></select>
                            <div class="dd" data-target="#end_time">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="End time">
                                    <span class="dd-lbl">End time</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="End time">
                                    <div class="dd-scroll"></div>
                                </div>
                            </div>
                            </div>
                        </div>
                    </div>

                    <div>
                        <h6>Where</h6>
                        <div class="acal-f">
                            {{-- Up to four buildings are tiles; more would crowd the box, so they become a searchable list. --}}
                            @if ($Building->count() <= 4)
                                <div class="acal-radios acal-bld" id="Building" role="radiogroup" aria-label="Building">
                                    @forelse ($Building as $b)
                                        <div>
                                            <input type="radio" class="buildingAvailable" name="building_id" id="acalB{{ $b->id }}" value="{{ $b->id }}">
                                            <label for="acalB{{ $b->id }}">{{ $b->BuildingName }}</label>
                                        </div>
                                    @empty
                                        <span class="acal-hint">No buildings have been added yet.</span>
                                    @endforelse
                                </div>
                            @else
                                <span class="acal-lb">Building</span>
                                <select class="dd-native-select buildingAvailable" id="Building" name="building_id">
                                <option value="">Select building</option>
                                @foreach ($Building as $b)
                                    <option value="{{ $b->id }}">{{ $b->BuildingName }}</option>
                                @endforeach
                            </select>
                            <div class="dd" data-target="#Building">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="Building">
                                    <span class="dd-lbl">Select building</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Building">
                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a building…"></div>
                                    <div class="dd-scroll">
                                        @foreach ($Building as $b)
                                            <div class="dd-item" role="option" data-value="{{ $b->id }}"><span class="dd-nm">{{ $b->BuildingName }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            @endif
                        </div>
                        <div class="acal-g2">
                            <div class="acal-f">
                                <span class="acal-lb">Floor <em>Optional</em></span>
                                <select class="dd-native-select AvailableFloor" id="AvailableFloor_1" name="FloorNo" data-id="1"></select>
                            <div class="dd" data-target="#AvailableFloor_1">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="Floor">
                                    <span class="dd-lbl">Select floor</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Floor">
                                    <div class="dd-scroll"></div>
                                </div>
                            </div>
                            </div>
                            <div class="acal-f acal-room">
                                <span class="acal-lb">Room <em>Optional</em></span>
                                <select class="dd-native-select RoomNo" id="RoomNo_1" name="RoomNo" data-id="1"></select>
                            <div class="dd" data-target="#RoomNo_1">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="Room">
                                    <span class="dd-lbl">Select room</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Room">
                                    <div class="dd-scroll"></div>
                                </div>
                            </div>
                                <span class="acal-hint" id="acalRoomHint" hidden>Select a floor to pick a room.</span>
                            </div>
                        </div>
                    </div>

                    <div class="acal-f">
                        <h6>Priority</h6>
                        <div class="acal-radios acal-prio" id="priority" role="radiogroup" aria-label="Priority">
                            @foreach (['High', 'Medium', 'Low'] as $p)
                                <div class="acal-p-{{ strtolower($p) }}">
                                    <input type="radio" name="priority" id="acalP{{ $p }}" value="{{ $p }}">
                                    <label for="acalP{{ $p }}">{{ $p }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="acal-f">
                        <label class="acal-lb" for="acalDesc">Description</label>
                        <div class="position-relative">
                            <textarea class="form-control" name="descriptionIssues" id="acalDesc" placeholder="What needs doing? e.g. AC not cooling, water dripping from the indoor unit"></textarea>
                            <span class="acal-cc" id="acalCc">0 / 300</span>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <div class="acal-sum" id="acalSum" aria-live="polite"></div>
                    <button type="button" class="btn eb-btn-neutral" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn eb-btn-primary">Create task</button>
                </div>
            </form>
        </div>
    </div>
</div>
@include('resorts._emotional_buttons_v2_styles')
@endsection

@section('import-css')
@include('resorts._dropdown_styles')
<link rel="stylesheet" href="{{ URL::asset('resorts_assets/css/accommodation-calendar.css') }}?v={{ @filemtime(public_path('resorts_assets/css/accommodation-calendar.css')) }}">
@endsection

@section('import-scripts')
@include('resorts._dropdown_script')
<script>
    window.ACAL = {
        events: @json(route('resort.accommodation.getClanderData')),
        side: @json(route('resort.accommodation.event.sidelist')),
        store: @json(route('resort.accommodation.StoreMaintenanceRequest')),
        floors: @json(route('resort.accommodation.config.getFloor')),
        rooms: @json(route('resort.accommodation.config.GetFloorWiseRooms')),
        token: @json(csrf_token())
    };
</script>
<script src="{{ URL::asset('resorts_assets/js/accommodation-calendar.js') }}?v={{ @filemtime(public_path('resorts_assets/js/accommodation-calendar.js')) }}"></script>
@endsection
