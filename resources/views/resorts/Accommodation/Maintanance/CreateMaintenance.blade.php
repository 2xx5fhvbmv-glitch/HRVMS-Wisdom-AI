@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<style>
    #maintenance-request-create-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #maintenance-request-create-hero { padding-bottom: 0; }
    }
</style>
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="maintenance-request-create-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Accommodation</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
                <div class="col-auto">
                    <a href="{{ route('resort.accommodation.MaintanaceRequestlist') }}" class="wai-btn wai-btn-ctx">View All</a>
                </div>
            </div>
        </div>

        <form id="CreateMaintenanceForm" class="mr-card" enctype="multipart/form-data" novalidate>
            <section class="mr-sec mr-s1">
                <div class="mr-sh"><h2>Who and where</h2></div>
                <div class="mr-who">
                    <div class="mr-f" data-f="raised_by">
                        <span class="mr-lb" id="mrWhoLb">Raised by <em>*</em></span>
                        @php
                            $me = Auth::guard('resort-admin')->user();
                            $employees = \App\Models\Employee::with('resortAdmin')
                                ->where('resort_id', $me->resort_id)
                                ->where('status', 'Active')
                                ->get();
                            // One call for every photo (never one per employee).
                            $photos = \App\Helpers\Common::getResortUserPicturesBatch($employees->pluck('Admin_Parent_id')->all());
                        @endphp
                        <select class="mr-native" name="raised_by" id="raised_by" tabindex="-1" aria-hidden="true">
                            <option value=""></option>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->id }}"
                                    data-name="{{ $emp->resortAdmin->first_name }} {{ $emp->resortAdmin->last_name }}"
                                    data-code="{{ $emp->Emp_id }}"
                                    data-gender="{{ $emp->resortAdmin->gender }}"
                                    data-photo="{{ $photos[$emp->Admin_Parent_id] ?? '' }}"
                                    @if($emp->Admin_Parent_id == $me->id) selected @endif>
                                    {{ $emp->resortAdmin->first_name }} {{ $emp->resortAdmin->last_name }} ({{ $emp->Emp_id }})
                                </option>
                            @endforeach
                        </select>
                        <div class="mr-cb">
                            <button type="button" class="mr-ctl mr-cbb" id="mrWhoBtn" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="mrWhoLb mrWhoV">
                                <span class="mr-v mr-ph" id="mrWhoV">Select employee</span>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                            <div class="mr-pop" id="mrPop">
                                <label class="mr-ps">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                                    <input type="text" id="mrQ" placeholder="Search name or employee ID" aria-label="Search name or employee ID" autocomplete="off">
                                </label>
                                <div class="mr-pl" id="mrList" role="listbox" aria-label="Employees"></div>
                            </div>
                        </div>
                        <span class="mr-err"></span>
                    </div>

                    <div class="mr-f" data-f="room">
                        <span class="mr-lb">Room</span>
                        <div class="mr-room mr-wait" id="mrRoom" tabindex="-1" aria-live="polite">
                            <span class="mr-ri"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" aria-hidden="true"><path d="M4 21V5.5L12 3l8 2.5V21"/><path d="M9 21v-4h6v4M8 8h2M14 8h2M8 12h2M14 12h2"/></svg></span>
                            <span class="mr-rt" id="mrRoomT"><b>Fills in automatically</b><small>Once you choose the employee</small></span>
                        </div>
                        <span class="mr-err"></span>
                    </div>
                    <p class="mr-hint mr-w3" id="mrNoRoom" hidden></p>

                    {{-- Filled from the accommodation record. Hidden, never disabled, so they still submit. --}}
                    <div hidden>
                        <select name="building_id" id="building_1">
                            <option value=""></option>
                            @foreach ($Building as $b)
                                <option value="{{ $b->id }}">{{ $b->BuildingName }}</option>
                            @endforeach
                        </select>
                        <select name="FloorNo" id="AvailableFloor_1"></select>
                        <select name="RoomNo" id="RoomNo_1"></select>
                    </div>
                </div>
            </section>

            <section class="mr-sec" style="--d:60ms">
                <div class="mr-sh">
                    <h2>What needs fixing</h2>
                    <p>A clear description helps engineering bring the right tools.</p>
                </div>
                <div class="mr-fs">
                    <div class="mr-f" data-f="item_id">
                        <span class="mr-lb">Affected amenity <i>(optional)</i></span>
                        <select class="dd-native-select" name="item_id" id="amenity" tabindex="-1" aria-hidden="true">
                            <option value="">Select amenity</option>
                            @foreach ($InventoryItems as $i)
                                <option value="{{ $i->id }}">{{ $i->ItemName }}</option>
                            @endforeach
                        </select>
                        <div class="dd mr-ph" data-target="#amenity">
                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="Affected amenity">
                                <span class="dd-lbl">Select amenity</span>
                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <div class="dd-panel" role="listbox" aria-label="Affected amenity">
                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find an amenity…" aria-label="Find an amenity"></div>
                                <div class="dd-scroll">
                                    <div class="dd-item active" role="option" data-value=""><span class="dd-nm">Select amenity</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                    @foreach ($InventoryItems as $i)
                                        <div class="dd-item" role="option" data-value="{{ $i->id }}"><span class="dd-nm">{{ $i->ItemName }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                        <span class="mr-err"></span>
                    </div>

                    <div class="mr-f mr-w2" data-f="priority">
                        <span class="mr-lb" id="mrPriLb">Priority <em>*</em></span>
                        <div class="mr-seg" id="priority" role="radiogroup" aria-labelledby="mrPriLb" aria-required="true">
                            @foreach (['Low', 'Medium', 'High'] as $level)
                                <label><input type="radio" name="priority" value="{{ $level }}"><span>{{ $level }}</span></label>
                            @endforeach
                        </div>
                        <span class="mr-hint" id="mrPriHint" aria-live="polite">Pick how urgent this is.</span>
                        <span class="mr-err"></span>
                    </div>

                    <div class="mr-f mr-w3" data-f="descriptionIssues">
                        <label class="mr-lb" for="desIssues">Description of issue <em>*</em></label>
                        <textarea class="mr-ctl" id="desIssues" name="descriptionIssues" placeholder="What is wrong, where exactly in the room, and since when?"></textarea>
                        <span class="mr-cnt" id="mrCount">0 characters</span>
                        <span class="mr-err"></span>
                    </div>
                </div>
            </section>

            <section class="mr-sec" style="--d:120ms">
                <div class="mr-sh">
                    <h2>Photo and video</h2>
                    <p>Optional, but a quick photo often saves a site visit.</p>
                </div>
                <div class="mr-ups">
                    <div class="mr-f" data-f="Image">
                        <div class="mr-up">
                            <input type="file" name="Image" id="image_check" accept="image/*" aria-label="Add a photo">
                            <span class="mr-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2.5"/><circle cx="9" cy="10" r="1.8"/><path d="m21 16-5-5-9 8"/></svg></span>
                            <span class="mr-say"><b>Add a photo</b><small>PNG or JPEG · drop or click to choose</small></span>
                            <div class="mr-prev"></div>
                        </div>
                        <span class="mr-err"></span>
                    </div>
                    <div class="mr-f" data-f="Video">
                        <div class="mr-up">
                            <input type="file" name="Video" id="video" accept="video/*" aria-label="Add a video">
                            <span class="mr-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="6" width="13" height="12" rx="2.5"/><path d="m16 10 5-3v10l-5-3"/></svg></span>
                            <span class="mr-say"><b>Add a video</b><small>MP4 or MOV · drop or click to choose</small></span>
                            <div class="mr-prev"></div>
                        </div>
                        <span class="mr-err"></span>
                    </div>
                </div>
            </section>

            <div class="mr-ft">
                <a href="{{ route('resort.accommodation.MaintanaceRequestlist') }}" class="wai-btn wai-btn-ctx">Cancel</a>
                <button type="submit" class="wai-btn wai-btn-primary">Submit request</button>
            </div>
        </form>

    </div>
</div>
@endsection

@section('import-css')
@include('resorts._dropdown_styles')
<link rel="stylesheet" href="{{ URL::asset('resorts_assets/css/maintenance-create.css') }}?v={{ @filemtime(public_path('resorts_assets/css/maintenance-create.css')) }}">
@endsection

@section('import-scripts')
@include('resorts._dropdown_script')
<script>
    window.MRQ = {
        accommodation: @json(route('resort.accommodation.getEmployeeAccommodation')),
        store: @json(route('resort.accommodation.StoreMaintenanceRequest')),
        list: @json(route('resort.accommodation.MaintanaceRequestlist'))
    };
</script>
<script src="{{ URL::asset('resorts_assets/js/maintenance-create.js') }}?v={{ @filemtime(public_path('resorts_assets/js/maintenance-create.js')) }}"></script>
@if (session('success'))
<script>wisdomToast('success', 'Success', @json(session('success')));</script>
@endif
@endsection
