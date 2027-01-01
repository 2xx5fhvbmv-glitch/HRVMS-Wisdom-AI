@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@if ($message = Session::get('success'))
    <div class="alert alert-success">
        <p>{{ $message }}</p>
    </div>
@endif

@section('content')
<style>
    #visa-xpact-sync-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #visa-xpact-sync-hero { padding-bottom: 0; }
    }
</style>
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="visa-xpact-sync-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>VISA MANAGEMENT</span>
                        <h1>{{$page_title}}</h1>
                    </div>
                </div>
            </div>
        </div>

        <div>
            <div class="card Xpat-Sync-card">
                <form enctype="multipart/form-data" data-parsley-validate id="XpatSyncForm">
                    @csrf  
                    <div class="row">
                        <!-- Xpat File Upload -->
                        <div class="col-lg-6">
                            <div class="card bg h-100">
                                <div class="uploadFileNew-block h-100">
                                    <img src="{{URL::asset('resorts_assets/images/upload.svg')}}" alt="icon">
                                    <h5>Upload Screenshot(s) From Xpat</h5>
                                    <input 
                                        type="file" 
                                        id="Xpatfile" 
                                        name="Xpatfile" 
                                        class="form-control" 
                                        accept=".jpg,.jpeg,.png,.heic,.heif,image/heic,image/heif,.pdf"
                                        required
                                        data-parsley-required-message="Please upload a file from Xpat"
                                        data-parsley-fileextension="jpg,jpeg,png,heic,heif,pdf"
                                        data-parsley-fileextension-message="Only JPG, JPEG, PNG, HEIC, HEIF, or PDF files are allowed."
                                        data-parsley-trigger="change"
                                    >
                                    <p class="mb-0">You can upload a single file.</p>
                                </div>
                            </div>
                        </div>

                        <!-- Quota Slot Fees Upload -->
                        <div class="col-lg-6">
                            <div class="card bg h-100">
                                <div class="uploadFileNew-block h-100">
                                    <img src="{{URL::asset('resorts_assets/images/upload.svg')}}" alt="icon">
                                    <h5>Upload Screenshot(s) From Quota Slot Fees</h5>
                                    <input 
                                        type="file" 
                                        id="QuotaSlotFees" 
                                        name="QuotaSlotFees" 
                                        class="form-control" 
                                        accept=".jpg,.jpeg,.png,.heic,.heif,image/heic,image/heif,.pdf"
                                        required
                                        data-parsley-required-message="Please upload files from Quota Slot Fees"
                                        data-parsley-fileextension="jpg,jpeg,png,heic,heif,pdf"
                                        data-parsley-fileextension-message="Only JPG, JPEG, PNG, HEIC, HEIF, or PDF files are allowed."
                                        data-parsley-trigger="change">
                                    <p class="mb-0">You can upload a single file.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Previews -->
                    <div class="row mt-3">
                        <div class="col-lg-6 Xpatfile">
                            <img id="XpatfilePreviewIMG" style="display:none; max-width:100%; height:auto;" />
                            <iframe id="XpatfilePreviewPDF" style="display:none; width:100%; height:400px;"></iframe>
                        </div>

                        <div class="col-lg-6 QuotaSlotFees">
                            <img id="QuotaSlotFeesPreviewIMG" style="display:none; max-width:100%; height:auto;" />
                            <iframe id="QuotaSlotFeesPreviewPDF" style="display:none; width:100%; height:400px;"></iframe>
                        </div>
                    </div>

                    <!-- Submit -->
                    <div class="card-footer mt-3">
                        <button type="submit" class="btn eb-btn-primary btn-sm float-end next SubmitFile">Submit</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Bulk Xpat sync: one row per employee (Xpat PDF + Quota Slot Fees PDF), each row runs as its own queued sync. --}}
        <div class="card mt-3" id="XpatBulkSyncCard">
            <div class="card-title"><h3>Bulk sync <small class="text-muted">(many employees at once, PDF only, up to 25)</small></h3></div>
            <form enctype="multipart/form-data" id="XpatBulkSyncForm">
                @csrf
                <div id="XpatBulkRows">
                    <div class="row g-2 mb-2 xpat-bulk-row">
                        <div class="col-md-6"><label class="form-label">Xpat document</label><input type="file" name="xpat_files[]" class="form-control" accept=".pdf" required></div>
                        <div class="col-md-6"><label class="form-label">Quota Slot Fees document</label><input type="file" name="quota_files[]" class="form-control" accept=".pdf" required></div>
                    </div>
                </div>
                <button type="button" class="btn eb-btn-neutral btn-sm" id="XpatBulkAddRow">Add employee</button>
                <button type="submit" class="btn eb-btn-primary btn-sm float-end" id="XpatBulkSubmit">Sync all</button>
            </form>
            <ul class="list-unstyled mt-3 mb-0" id="XpatBulkResults"></ul>
        </div>

    </div>
</div>
    <div class="modal fade" id="quotaslot-modal" tabindex="-1" aria-labelledby="quotaslot-modal" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg ">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="staticBackdropLabel">Payment Type </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="VisaQuotaslot" data-parsley-validate>
                    @csrf
                    <div class="modal-body">
                        <input type="hidden" name="emp_id" id="QuotaSlot_emp_id" class="form-control" placeholder="Enter Employee ID">
                        <input type="hidden" name="flag" id="QuotaSlot_flag" class="form-control" placeholder="Enter Flag">

                        <div class="row mb-3">
                            <div class="col-12">
                                <label class="form-label d-block">Payment Type<span class="red-mark">*</span></label>
                                <div class="form-check form-check-inline">
                                    <input type="radio" name="payment_type" id="payment_type_lumpsum" class="form-check-input"
                                        value="Lumpsum" required data-parsley-errors-container="#payment_type_error">
                                    <label class="form-check-label" for="payment_type_lumpsum">Lumpsum</label>
                                </div>
                                <div class="form-check form-check-inline">
                                    <input type="radio" name="payment_type" id="payment_type_installment" class="form-check-input"
                                        value="Installment" required data-parsley-errors-container="#payment_type_error">
                                    <label class="form-check-label" for="payment_type_installment">Installment</label>
                                </div>
                                <div id="payment_type_error" class="text-danger"></div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <a href="javascript:void(0)" data-bs-dismiss="modal" class="btn eb-btn-neutral ms-auto">Cancel</a>
                        <button type="submit" class="btn eb-btn-primary FileUploadButton" href="javascript:void(0)">Submit</button>
                    </div>
                </form>
            </div>
        </div>
        </div>
@include('resorts._emotional_buttons_v2_styles')
@endsection

@section('import-css')
@endsection

@section('import-scripts')
<script>

    // Bulk Xpat sync: post every row, then poll each queued job on the single-sync status route.
    $('#XpatBulkAddRow').on('click', function () {
        if ($('.xpat-bulk-row').length >= 25) { toastr.error('Up to 25 employees per bulk sync.'); return; }
        var row = $('.xpat-bulk-row').first().clone();
        row.find('input').val('');
        $('#XpatBulkRows').append(row);
    });
    $('#XpatBulkSyncForm').on('submit', function (e) {
        e.preventDefault();
        var $btn = $('#XpatBulkSubmit').prop('disabled', true).text('Queuing…');
        $.ajax({ url: "{{ route('resorts.visa.xpactsync.bulk') }}", type: 'POST', data: new FormData(this), processData: false, contentType: false })
            .done(function (res) {
                $('#XpatBulkResults').empty();
                (res.jobs || []).forEach(function (job) {
                    var $li = $('<li class="mb-1"></li>').text(job.file + ': queued');
                    $('#XpatBulkResults').append($li);
                    var poll = function () {
                        $.get(job.status_url).done(function (r) {
                            if (r.status === 'done' || r.status === 'failed') {
                                var d = r.data || {};
                                $li.text(job.file + ': ' + (d.success ? 'synced' + (d.employee ? ' (' + d.employee + ')' : '') : 'failed — ' + ((d.errors && d.errors.message) || 'error')))
                                   .addClass(d.success ? 'text-success' : 'text-danger');
                            } else { setTimeout(poll, 10000); }
                        }).fail(function () { setTimeout(poll, 20000); });
                    };
                    setTimeout(poll, 5000);
                });
                toastr.success('Bulk sync queued for ' + (res.jobs || []).length + ' employee(s).');
            })
            .fail(function (xhr) {
                var errs = (xhr.responseJSON && (xhr.responseJSON.errors || xhr.responseJSON.message)) || 'Could not start the bulk sync.';
                toastr.error(typeof errs === 'string' ? errs : Object.values(errs).flat().join('<br>'));
            })
            .always(function () { $btn.prop('disabled', false).text('Sync all'); });
    });

    window.Parsley.addValidator('fileextension', {
        requirementType: 'string',
        validateString: function(value, requirement, parsleyInstance) {
            const fileInput = parsleyInstance.$element[0];
            const allowedExtensions = requirement.split(',');

            if (!fileInput.files.length) return false;

            for (let i = 0; i < fileInput.files.length; i++) {
                const file = fileInput.files[i];
                const ext = file.name.split('.').pop().toLowerCase();
                if (!allowedExtensions.includes(ext)) return false;
            }
            return true;
        },
        messages: {
            en: 'Invalid file extension.'
        }
    });
    $("#Xpatfile").on("change", function () 
    {
        const file = this.files[0];
        if (!file) 
        {
            console.log("No file selected.");
            return false;
        }

        const fileType = file.type;
        const reader = new FileReader();

        reader.onload = function (e) {
            const fileURL = e.target.result;
            console.log("File URL: " + fileURL,fileType);
            if (fileType === "application/pdf") {
                $("#XpatfilePreviewPDF").attr("src", fileURL).show();
                $("#XpatfilePreviewIMG").hide();
            } else if (fileType.startsWith("image/")) {
                $("#XpatfilePreviewIMG").attr("src", fileURL).show();
                $("#XpatfilePreviewPDF").hide();
            } 
            else
             {
                toastr.error("Unsupported file type. Please upload a valid image or PDF file.");
                $("#XpatfilePreviewIMG").hide();
                $("#XpatfilePreviewPDF").hide();
            }
        };

        reader.readAsDataURL(file);
    });

     $("#QuotaSlotFees").on("change", function () 
    {
        const file = this.files[0];
        if (!file) 
        {
            console.log("No file selected.");
            return false;
        }

        const fileType = file.type;
        const reader = new FileReader();

        reader.onload = function (e) {
            const fileURL = e.target.result;
            console.log("File URL: " + fileURL,fileType);
            if (fileType === "application/pdf") {
                $("#QuotaSlotFeesPreviewPDF").attr("src", fileURL).show();
                $("#QuotaSlotFeesPreviewIMG").hide(); 
            } else if (fileType.startsWith("image/")) {
                $("#QuotaSlotFeesPreviewIMG").attr("src", fileURL).show();
                $("#QuotaSlotFeesPreviewPDF").hide();
            } 
            else
             {
                toastr.error("Unsupported file type. Please upload a valid image or PDF file.");
                $("#QuotaSlotFeesPreviewIMG").hide();
                $("#QuotaSlotFeesPreviewPDF").hide();
            }
        };

        reader.readAsDataURL(file);
    });

    // Reset the Submit button back to its idle state.
    function restoreXpatSubmit() {
        $(".SubmitFile").removeClass('eb-btn-critical').addClass('eb-btn-primary')
                        .html('Submit').attr('data-processing', 'false');
    }

    // The upload now returns instantly with a job id; the extraction runs in the
    // background on the server. Poll the status endpoint until it's done/failed
    // so the page never waits on the slow OCR (and can't hit the 50s timeout).
    function pollXpatSync(statusUrl) {
        var tries = 0, maxTries = 24; // ~12 min ceiling at 30s
        var iv = setInterval(function () {
            tries++;
            $.ajax({ url: statusUrl, type: 'GET' })
              .done(function (res) {
                  if (res && res.status === 'processing') {
                      if (tries >= maxTries) {
                          clearInterval(iv); $(window).off('beforeunload'); restoreXpatSubmit();
                          toastr.error("Still processing — please check back shortly.", "Timeout",
                              { positionClass: 'toast-bottom-right' });
                      }
                      return; // keep waiting
                  }
                  clearInterval(iv);
                  $(window).off('beforeunload');
                  var d = (res && res.data) ? res.data : {};
                  if (d.success) {
                      toastr.success(d.msg || 'Completed successfully.', "Success",
                          { positionClass: 'toast-bottom-right' });
                      // Redirect to verify-details, pre-filtered to the employee
                      // whose documents were just updated.
                      var verifyUrl = "{{ route('resort.visa.VerifyDetails') }}";
                      if (d.employee) { verifyUrl += '?search=' + encodeURIComponent(d.employee); }
                      setTimeout(function () { window.location.href = verifyUrl; }, 1200);
                      return; // navigating away — don't restore the button
                  } else {
                      var msg = (d.errors && d.errors.message) ? d.errors.message : (d.msg || 'Extraction failed.');
                      toastr.error(msg, "Error", { positionClass: 'toast-bottom-right' });
                  }
                  restoreXpatSubmit();
              })
              .fail(function () {
                  // transient network blip — keep polling until the ceiling
                  if (tries >= maxTries) { clearInterval(iv); $(window).off('beforeunload'); restoreXpatSubmit(); }
              });
        }, 30000); // poll every 30s to avoid hammering the status endpoint
    }

    $('#XpatSyncForm').on('submit', function(e) {
        e.preventDefault();
        if ($(this).parsley().isValid())
        {
            $(".SubmitFile").addClass('eb-btn-critical').removeClass('eb-btn-primary')
                   .html("Please Wait, AI Insights is Working. Don't Refresh Page")
                   .attr('data-processing', 'true');
            
            // Add beforeunload event to prevent page refresh
            $(window).on('beforeunload', function(e) {
                if ($(".SubmitFile").attr('data-processing') === 'true') {
                    // Show confirmation dialog
                    e.preventDefault();
                    // Message for modern browsers
                    e.returnValue = 'Data is currently being processed. Are you sure you want to leave?';
                    return 'Data is currently being processed. Are you sure you want to leave?';
                }
            });
            
            $.ajax({
            url: "{{ route('resorts.visa.xpactsync.store') }}",
            type: 'POST',
            data: new FormData(this),
            contentType: false,
            processData: false,
            success: function(response) {
                // Async path: the server accepted the upload and is processing
                // it in the background — poll for the result instead of waiting.
                if (response && response.processing && response.job_id) {
                    var statusUrl = response.status_url
                        || ("{{ url('resort/visa/xpact-sync/status') }}/" + response.job_id);
                    pollXpatSync(statusUrl);
                    return;
                }

                // Fallback: synchronous response (kept for safety).
                $(window).off('beforeunload');
                if (response.success)
                {
                    toastr.success(response.msg, "Success", { positionClass: 'toast-bottom-right' });
                }
                else
                {
                    toastr.error(response.msg, "Error", { positionClass: 'toast-bottom-right' });
                }
                restoreXpatSubmit();
            },
            error: function(response) {
                // Remove beforeunload event when processing is complete
                $(window).off('beforeunload');
                
                if (response.status === 422) {
                var errs = '';

                // Laravel Validation Errors
                if (response.responseJSON.errors) {
                    let errors = response.responseJSON.errors;

                    if (typeof errors === 'object') {
                    $.each(errors, function (field, messages) {
                        // Check if it's an array (standard Laravel validation)
                        if (Array.isArray(messages)) {
                        $.each(messages, function (index, message) {
                            errs += message + '<br>';
                        });
                        } else {
                        // Just a message string
                        errs += messages + '<br>';
                        }
                    });
                    } else {
                    // If errors is a string
                    errs = errors;
                    }
                }
                $(".SubmitFile").removeClass('eb-btn-critical').addClass('eb-btn-primary')
                           .html('Submit').attr('data-processing', 'false');

                toastr.error(errs, "Validation Error", {
                    positionClass: 'toast-bottom-right'
                });
                } else {
                $(".SubmitFile").removeClass('eb-btn-critical').addClass('eb-btn-primary')
                           .html('Submit').attr('data-processing', 'false');
                toastr.error("An unexpected error occurred.", "Error", {
                    positionClass: 'toast-bottom-right'
                });
                }
            }
            });
            
            // Prevent multiple submissions
            $(this).on('submit', function(e) {
            if ($(".SubmitFile").attr('data-processing') === 'true') {
                e.preventDefault();
                return false;
            }
            });
        } 
        else
        {
            console.log("Validation failed.");
        }
    });

</script>
@endsection
