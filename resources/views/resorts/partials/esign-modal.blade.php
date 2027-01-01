{{--
    F8 shared e-signature "Accept" modal. Included once by layouts/app. Any page opens it with:
      ESign.open({title: 'Do\'s & don\'ts', previewText: '...' | previewUrl: '/file.pdf',
                  subjectType: 'announcement' | 'onboarding-dos-donts' | 'policy-file', subjectId: 12,
                  onAccepted: function (row) {...}})
    Preview -> sign (signature on file, draw, or type) -> tick "I have read and accept" -> Accept.
    Posts to resort.acknowledgements.store; the server hashes the document itself and writes the ledger row.
--}}
<div class="modal fade" id="esignModal" tabindex="-1" aria-labelledby="esignTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="esignTitle">Review and accept</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="esignPreviewText" class="border rounded p-3 mb-3" style="max-height:300px;overflow:auto;white-space:pre-wrap"></div>
                <iframe id="esignPreviewFrame" class="w-100 border rounded mb-3 d-none" style="height:300px" title="Document preview"></iframe>
                <div class="btn-group mb-2" role="group" aria-label="How to sign">
                    <input type="radio" class="btn-check" name="esignMethod" id="esignFile" value="file" checked>
                    <label class="btn btn-sm btn-outline-secondary" for="esignFile">My signature on file</label>
                    <input type="radio" class="btn-check" name="esignMethod" id="esignDraw" value="draw">
                    <label class="btn btn-sm btn-outline-secondary" for="esignDraw">Draw</label>
                    <input type="radio" class="btn-check" name="esignMethod" id="esignType" value="type">
                    <label class="btn btn-sm btn-outline-secondary" for="esignType">Type</label>
                </div>
                <div id="esignDrawBox" class="d-none">
                    <canvas id="esignCanvas" width="600" height="160" class="border rounded w-100" style="touch-action:none;background:#fff" aria-label="Signature pad"></canvas>
                    <button type="button" class="btn btn-link btn-sm p-0" id="esignClear">Clear</button>
                </div>
                <input type="text" id="esignTyped" class="form-control d-none" maxlength="100" placeholder="Type your full name" aria-label="Typed signature">
                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" id="esignAgree">
                    <label class="form-check-label" for="esignAgree">I have read this and accept it.</label>
                    <div class="form-text" id="esignScrollHint">Scroll to the end of the document to continue.</div>
                </div>
                <div id="esignError" class="text-danger small mt-2" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-themeGray" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-themeBlue" id="esignAccept" disabled>Accept</button>
            </div>
        </div>
    </div>
</div>
<script>
window.ESign = (function () {
    var opts = {}, drawn = false, modal, readToEnd = true;
    function el(id) { return document.getElementById(id); }
    function method() { return document.querySelector('input[name="esignMethod"]:checked').value; }
    function sync() {
        var m = method();
        el('esignDrawBox').classList.toggle('d-none', m !== 'draw');
        el('esignTyped').classList.toggle('d-none', m !== 'type');
        // Client CR item 5: a text document must be scrolled to the end before "I have read this" can be ticked.
        el('esignAgree').disabled = !readToEnd;
        el('esignScrollHint').classList.toggle('d-none', readToEnd);
        if (!readToEnd) el('esignAgree').checked = false;
        var ok = el('esignAgree').checked && (m === 'file' || (m === 'draw' && drawn) || (m === 'type' && el('esignTyped').value.trim() !== ''));
        el('esignAccept').disabled = !ok;
    }
    function clearPad() { var c = el('esignCanvas'); c.getContext('2d').clearRect(0, 0, c.width, c.height); drawn = false; sync(); }
    function initPad() {
        var c = el('esignCanvas'), ctx = c.getContext('2d'), down = false;
        ctx.lineWidth = 2.2; ctx.lineCap = 'round'; ctx.strokeStyle = '#111';
        function pos(e) { var r = c.getBoundingClientRect(); return [(e.clientX - r.left) * c.width / r.width, (e.clientY - r.top) * c.height / r.height]; }
        c.addEventListener('pointerdown', function (e) { down = true; var p = pos(e); ctx.beginPath(); ctx.moveTo(p[0], p[1]); c.setPointerCapture(e.pointerId); });
        c.addEventListener('pointermove', function (e) { if (!down) return; var p = pos(e); ctx.lineTo(p[0], p[1]); ctx.stroke(); drawn = true; });
        c.addEventListener('pointerup', function () { down = false; sync(); });
    }
    function accept() {
        var m = method(), btn = el('esignAccept');
        btn.disabled = true; el('esignError').textContent = '';
        $.post('{{ route('resort.acknowledgements.store') }}', {
            _token: '{{ csrf_token() }}', subject_type: opts.subjectType, subject_id: opts.subjectId, method: m, accept: 1,
            signature: m === 'draw' ? el('esignCanvas').toDataURL('image/png') : '', typed_name: m === 'type' ? el('esignTyped').value : ''
        }).done(function (res) {
            modal.hide();
            if (window.toastr) toastr.success(res.message || 'Accepted.');
            if (typeof opts.onAccepted === 'function') opts.onAccepted(res.data);
        }).fail(function (xhr) {
            var j = xhr.responseJSON || {};
            el('esignError').textContent = j.message || 'Could not record your acceptance.';
            sync();
        });
    }
    document.addEventListener('DOMContentLoaded', function () {
        if (!el('esignModal')) return;
        initPad();
        document.querySelectorAll('input[name="esignMethod"]').forEach(function (r) { r.addEventListener('change', sync); });
        el('esignAgree').addEventListener('change', sync);
        el('esignTyped').addEventListener('input', sync);
        el('esignClear').addEventListener('click', clearPad);
        el('esignAccept').addEventListener('click', accept);
        el('esignPreviewText').addEventListener('scroll', function () {
            var t = this;
            if (t.scrollTop + t.clientHeight >= t.scrollHeight - 4) { readToEnd = true; sync(); }
        });
    });
    return {
        open: function (o) {
            opts = o || {};
            el('esignTitle').textContent = opts.title || 'Review and accept';
            var useFrame = !!opts.previewUrl;
            el('esignPreviewFrame').classList.toggle('d-none', !useFrame);
            el('esignPreviewText').classList.toggle('d-none', useFrame);
            if (useFrame) { el('esignPreviewFrame').src = opts.previewUrl; } else { el('esignPreviewText').textContent = opts.previewText || ''; }
            el('esignAgree').checked = false; el('esignTyped').value = ''; el('esignError').textContent = ''; el('esignFile').checked = true;
            clearPad();
            modal = modal || new bootstrap.Modal(el('esignModal'));
            modal.show();
            // Short texts fit without scrolling; measured once the modal is visible.
            readToEnd = true;
            if (!useFrame) {
                el('esignModal').addEventListener('shown.bs.modal', function measure() {
                    el('esignModal').removeEventListener('shown.bs.modal', measure);
                    var t = el('esignPreviewText'); t.scrollTop = 0;
                    readToEnd = t.scrollHeight <= t.clientHeight + 4; sync();
                });
            }
        }
    };
})();
</script>
