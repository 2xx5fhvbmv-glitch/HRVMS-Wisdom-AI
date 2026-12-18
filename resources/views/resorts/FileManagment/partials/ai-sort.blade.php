{{-- Wave C: sort a bulk upload into employee folders. Each file is classified in its own queued job (file name first,
     the AI reads the file only when the name doesn't settle it); the user checks type + employee and files each one.
     HR heads only (Common::isFileManagementPrivileged), File Management module on. --}}
@if(\App\Helpers\Common::moduleEnabled((int) auth()->guard('resort-admin')->user()->resort_id, 'file-management')
    && \App\Helpers\Common::isFileManagementPrivileged(auth()->guard('resort-admin')->user()->GetEmployee ?? null))
<div class="card mb-3" id="aiSortCard">
    <div class="card-title"><h3>Sort employee documents</h3></div>
    <p class="small text-muted mb-2">Upload up to 25 documents. Each is sorted by type and matched to an employee; you confirm before anything is filed.</p>
    <form class="row g-2 align-items-center" id="aiSortForm" enctype="multipart/form-data">
        <div class="col-md-6"><input type="file" class="form-control" name="files[]" multiple required aria-label="Documents to sort"></div>
        <div class="col-auto"><button type="submit" class="btn btn-themeBlue btn-sm">Upload &amp; sort</button></div>
    </form>
    <div class="table-responsive mt-3"><table class="table table-sm d-none" id="aiSortTable">
        <thead><tr><th>File</th><th>Type</th><th>Employee</th><th></th></tr></thead><tbody></tbody>
    </table></div>
</div>
<script>
window.addEventListener('load', function () { // jQuery loads after the page content
    var esc = function (v) { return $('<div>').text(v == null ? '' : String(v)).html(); };
    var pending = [], timer = null, types = {};
    function row(token, s) {
        var $tr = $('#aiSortTable tr[data-token="' + token + '"]');
        if (s.status !== 'done') { $tr.find('td:eq(1)').text(s.status === 'missing' ? 'Expired' : 'Sorting…'); return false; }
        var typeSel = '<select class="form-select form-select-sm ai-sort-type">' + Object.keys(types).map(function (k) {
            return '<option value="' + esc(k) + '"' + (k === s.doc_type ? ' selected' : '') + '>' + esc(types[k]) + '</option>'; }).join('') + '</select>';
        var emp = (s.employees || []).length
            ? '<select class="form-select form-select-sm ai-sort-emp">' + (s.employees.length > 1 ? '<option value="">Pick…</option>' : '') + s.employees.map(function (e) {
                return '<option value="' + esc(e.id) + '">' + esc(e.name) + ' (' + esc(e.emp_id) + ')</option>'; }).join('') + '</select>'
            : '<input type="number" class="form-control form-control-sm ai-sort-emp" placeholder="No match' + (s.person_name ? ' for ' + esc(s.person_name) : '') + ' — employee id">';
        $tr.find('td:eq(1)').html(typeSel + '<small class="text-muted">from ' + esc(s.source) + '</small>');
        $tr.find('td:eq(2)').html(emp);
        $tr.find('td:eq(3)').html('<button type="button" class="btn btn-sm btn-themeBlue ai-sort-file">File it</button> <button type="button" class="btn btn-sm btn-link ai-sort-discard">Discard</button>');
        return true;
    }
    function poll() {
        if (!pending.length) { return; }
        $.get("{{ route('FileManage.aiSort.status') }}", { tokens: pending }).done(function (r) {
            types = r.types || types;
            pending = pending.filter(function (t) { return !row(t, r.files[t] || { status: 'missing' }) && (r.files[t] || {}).status !== 'missing'; });
            if (pending.length) { timer = setTimeout(poll, 4000); }
        });
    }
    $(document).on('submit', '#aiSortForm', function (e) {
        e.preventDefault();
        var fd = new FormData(this); fd.append('_token', "{{ csrf_token() }}");
        $.ajax({ url: "{{ route('FileManage.aiSort.upload') }}", type: 'POST', data: fd, processData: false, contentType: false })
            .done(function (r) {
                $('#aiSortTable').removeClass('d-none');
                r.files.forEach(function (f) {
                    $('#aiSortTable tbody').append('<tr data-token="' + esc(f.token) + '"><td>' + esc(f.file) + '</td><td>Sorting…</td><td></td><td></td></tr>');
                    pending.push(f.token);
                });
                clearTimeout(timer); timer = setTimeout(poll, 2000);
            })
            .fail(function (x) { alert((x.responseJSON && x.responseJSON.message) || 'Upload failed.'); });
    });
    $(document).on('click', '.ai-sort-discard', function () {
        var $tr = $(this).closest('tr');
        $.post("{{ route('FileManage.aiSort.discard') }}", { _token: "{{ csrf_token() }}", token: $tr.data('token') })
            .done(function () { $tr.remove(); });
    });
    $(document).on('click', '.ai-sort-file', function () {
        var $tr = $(this).closest('tr'), emp = $tr.find('.ai-sort-emp').val();
        if (!emp) { alert('Pick the employee first.'); return; }
        $(this).prop('disabled', true);
        $.post("{{ route('FileManage.aiSort.file') }}", { _token: "{{ csrf_token() }}", token: $tr.data('token'), employee_id: emp, doc_type: $tr.find('.ai-sort-type').val() })
            .done(function (r) { $tr.find('td:eq(3)').html('<span class="badge badge-themeSuccess">' + esc(r.message) + '</span>'); })
            .fail(function (x) { $tr.find('.ai-sort-file').prop('disabled', false); alert((x.responseJSON && x.responseJSON.message) || 'Could not file it.'); });
    });
});
</script>
@endif
