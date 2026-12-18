{{-- Wave C: Draft letter with WAI — merged template + AI wording; HR edits, then it goes out through the
     existing employment-certificate flow (letterhead PDF + email) as letter_content. --}}
<div class="modal fade" id="draftLetterModal" tabindex="-1" aria-labelledby="draftLetterModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="draftLetterModalLabel">Relieving / Experience Letter</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2" id="draftLetterNote">Drafting...</p>
                <div id="draftLetterBody" contenteditable="true" class="form-control" style="min-height:320px" aria-label="Letter text, editable"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-themeSkyblue btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-theme btn-sm" id="draftLetterSend" disabled>Send Letter</button>
            </div>
        </div>
    </div>
</div>
<script>
function draftExitLetter() {
    var $note = $('#draftLetterNote'), $body = $('#draftLetterBody'), $send = $('#draftLetterSend');
    $note.text('Drafting...'); $body.html(''); $send.prop('disabled', true);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('draftLetterModal')).show();
    $.post("{{ route('people.exit-clearance.draft-letter', base64_encode($exit_clearance->id)) }}", { _token: "{{ csrf_token() }}" })
        .done(function (res) {
            if (!res.success) { $note.text(res.message || 'Could not draft the letter.'); return; }
            $body.html(res.html); // server-purified
            $note.text(res.ai ? 'Drafted by WAI from your template and the employee record. Check and edit before sending.' : 'Filled from your template and the employee record. Edit before sending.');
            $send.prop('disabled', false);
        })
        .fail(function (xhr) { $note.text((xhr.responseJSON && xhr.responseJSON.message) || 'Could not draft the letter.'); });
}
$(document).on('click', '#draftLetterSend', function () {
    var $btn = $(this).prop('disabled', true);
    $.post("{{ route('people.exit-clearance.employement-certificate', base64_encode($exit_clearance->id)) }}",
        { _token: "{{ csrf_token() }}", letter_content: $('#draftLetterBody').html() })
        .done(function (res) {
            if (res.success) {
                toastr.success(res.message, 'Success', { positionClass: 'toast-bottom-right' });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('draftLetterModal')).hide();
            } else {
                toastr.error(res.message || 'Something went wrong!', 'Error', { positionClass: 'toast-bottom-right' });
            }
        })
        .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Something went wrong while sending the letter.', 'Error', { positionClass: 'toast-bottom-right' }); })
        .always(function () { $btn.prop('disabled', false); });
});
</script>
