{{-- Wave C: read a fee receipt, propose the matching unpaid Work Permit / quota slot installment, HR confirms.
     Nothing is marked paid until "Mark as paid" is pressed on one proposed row (AppliedAiController::receiptConfirm). --}}
<div class="card mt-3" id="visaReceiptReader">
    <div class="card-title"><h3>Read a payment receipt</h3></div>
    <form class="row g-2 align-items-center" id="visaReceiptForm" enctype="multipart/form-data">
        <div class="col-md-6"><input type="file" class="form-control" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required aria-label="Receipt file"></div>
        <div class="col-auto"><button type="submit" class="btn btn-themeBlue btn-sm">Read receipt</button></div>
    </form>
    <div id="visaReceiptResult" class="mt-3" aria-live="polite"></div>
</div>
<script>
window.addEventListener('load', function () { // jQuery loads after the page content
    var esc = function (v) { return $('<div>').text(v == null ? '' : String(v)).html(); };
    var receipt = null;
    $(document).on('submit', '#visaReceiptForm', function (e) {
        e.preventDefault();
        var fd = new FormData(this); fd.append('_token', "{{ csrf_token() }}");
        $('#visaReceiptResult').text('Reading…');
        $.ajax({ url: "{{ route('resort.visa.ai.readReceipt') }}", type: 'POST', data: fd, processData: false, contentType: false })
            .done(function (r) {
                receipt = r.receipt;
                var h = '<p class="small mb-2">Read: ' + esc(r.receipt.currency) + ' ' + esc(r.receipt.amount) + ' · ' + esc(r.receipt.date || 'no date')
                      + ' · ref ' + esc(r.receipt.reference || '-') + ' · ' + esc(r.receipt.fee_type || 'fee type unknown') + '</p>';
                if (!r.candidates.length) {
                    h += '<p class="small text-muted mb-0">No unpaid installment with this amount. Use Mark as Paid on the employee\'s page.</p>';
                } else {
                    h += '<table class="table table-sm"><thead><tr><th>Employee</th><th>Fee</th><th>Month</th><th>Due</th><th>Amount</th><th>Why</th><th></th></tr></thead><tbody>';
                    r.candidates.forEach(function (c) {
                        h += '<tr><td>' + esc(c.employee) + '</td><td>' + esc(c.type === 'work_permit' ? 'Work Permit fee' : 'Quota slot') + '</td><td>' + esc(c.month)
                           + '</td><td>' + esc(c.due_date) + '</td><td>' + esc(c.currency) + ' ' + esc(c.amount) + '</td><td class="small">' + esc(c.why)
                           + '</td><td><button type="button" class="btn btn-sm btn-themeBlue visa-receipt-confirm" data-type="' + esc(c.type) + '" data-id="' + esc(c.id) + '">Mark as paid</button></td></tr>';
                    });
                    h += '</tbody></table>';
                }
                $('#visaReceiptResult').html(h);
            })
            .fail(function (x) { $('#visaReceiptResult').text((x.responseJSON && x.responseJSON.message) || 'The receipt could not be read.'); });
    });
    $(document).on('click', '.visa-receipt-confirm', function () {
        var $b = $(this);
        var ref = window.prompt('Receipt number', (receipt && receipt.reference) || '');
        if (!ref) { return; }
        $b.prop('disabled', true);
        $.post("{{ route('resort.visa.ai.receiptConfirm') }}", { _token: "{{ csrf_token() }}", type: $b.data('type'), id: $b.data('id'), receipt_number: ref, payment_date: receipt && receipt.date })
            .done(function (r) { $b.replaceWith('<span class="badge badge-themeSuccess">' + esc(r.message) + '</span>'); if (typeof FetchIndexDate === 'function') { FetchIndexDate(); } })
            .fail(function (x) { $b.prop('disabled', false); alert((x.responseJSON && x.responseJSON.message) || 'Could not mark as paid.'); });
    });
});
</script>
