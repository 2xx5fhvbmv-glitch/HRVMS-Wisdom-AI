/* Accommodation › Create Maintenance Request. URLs come from window.MRQ (the Blade view).
   Needs jQuery, wavHTML/wavEsc (shared avatar) and wisdomToast. */
$(function () {
    var $form = $('#CreateMaintenanceForm'), select = document.getElementById('raised_by');
    var $btn = $('#mrWhoBtn'), $pop = $('#mrPop'), $q = $('#mrQ'), $list = $('#mrList');
    var $room = $('#mrRoom'), $submit = $form.find('[type="submit"]'), esc = wavEsc;

    function field(name) { return $form.find('.mr-f[data-f="' + name + '"]'); }
    function mark(name, message) { field(name).addClass('mr-bad').children('.mr-err').text(message); }
    function clear(name) { field(name).removeClass('mr-bad'); }

    /* ---------- Raised by: a searchable list over the real <select> ---------- */
    var people = $(select).find('option[value!=""]').map(function () {
        var d = this.dataset;
        return { id: this.value, name: d.name, code: d.code, gender: d.gender, photo: d.photo };
    }).get();
    var byId = {};
    people.forEach(function (p) { byId[p.id] = p; });

    function avatar(p) { return wavHTML({ photo: p.photo, name: p.name, gender: p.gender, id: p.code }); }

    function drawWho() {
        var p = byId[select.value];
        $btn.children('.wav').remove();
        $('#mrWhoV').toggleClass('mr-ph', !p).html(p ? esc(p.name) + '<small>' + esc(p.code) + '</small>' : 'Select employee');
        if (p) $btn.prepend(avatar(p));
    }
    function drawList() {
        var q = $q.val().trim().toLowerCase();
        var rows = people.filter(function (p) { return !q || (p.name + ' ' + p.code).toLowerCase().indexOf(q) > -1; });
        $list.html(rows.map(function (p) {
            return '<button type="button" class="mr-po" role="option" tabindex="-1" aria-selected="' + (p.id === select.value) + '" data-id="' + esc(p.id) + '">' +
                avatar(p) + '<span>' + esc(p.name) + '</span><small>' + esc(p.code) + '</small></button>';
        }).join('') || '<div class="mr-none">No employee matches that search.</div>');
        $list.children('.mr-po').first().addClass('mr-kf');
    }
    function open(on) {
        $pop.toggleClass('mr-on', on);
        $btn.toggleClass('mr-open', on).attr('aria-expanded', on);
        if (!on) return;
        $q.val('');
        drawList();
        setTimeout(function () { $q[0].focus({ preventScroll: true }); }, 30);
    }
    function pick(id) {
        open(false);
        $btn.trigger('focus');
        select.value = id;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    $btn.on('click', function () { open(!$pop.hasClass('mr-on')); });
    $q.on('input', drawList);
    $list.on('click', '.mr-po', function () { pick(this.dataset.id); });
    $q.on('keydown', function (e) {
        var $rows = $list.children('.mr-po'), i = $rows.index($rows.filter('.mr-kf'));
        if (e.key === 'Enter') {
            e.preventDefault(); // never submit the form from the search box
            if (i > -1) pick($rows[i].dataset.id);
        } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && $rows.length) {
            e.preventDefault();
            i = (i + (e.key === 'ArrowDown' ? 1 : -1) + $rows.length) % $rows.length;
            $rows.removeClass('mr-kf').eq(i).addClass('mr-kf')[0].scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Tab') {
            open(false);
        }
    });
    $(document).on('click', function (e) { if (!$(e.target).closest('.mr-cb').length) open(false); });
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $pop.hasClass('mr-on')) { open(false); $btn.trigger('focus'); }
    });

    /* ---------- Room: filled from the employee's accommodation record, never edited here ---------- */
    var WAIT = {
        idle: ['Fills in automatically', 'Once you choose the employee'],
        loading: ['Finding the room…', 'Checking the Accommodation records'],
        none: ['No room on record', 'Assign one in Accommodation first'],
        error: ['Could not load the room', 'Choose the employee again']
    };
    var roomState = 'idle';

    // Building, Floor and Room stay as hidden (not disabled) fields so they submit as before.
    function setLocation(building, floor, room) {
        $('#building_1').val(building);
        $('#AvailableFloor_1').empty().append(floor === '' ? null : new Option(floor, floor, true, true));
        $('#RoomNo_1').empty().append(room === '' ? null : new Option(room, room, true, true));
    }
    function showRoom(state) {
        var filled = state === 'filled', p = byId[select.value];
        var line = filled ? ['Room ' + $('#RoomNo_1').val(), $('#building_1 option:selected').text() + ' · Floor ' + $('#AvailableFloor_1').val()] : WAIT[state];
        roomState = state;
        $room.toggleClass('mr-wait', state === 'idle' || state === 'loading').removeClass('mr-tint');
        $('#mrRoomT').html('<b>' + esc(line[0]) + '</b><small>' + esc(line[1]) + '</small>');
        clear('room');
        $('#mrNoRoom').prop('hidden', state !== 'none').text(state === 'none' && p
            ? p.name + ' has no room in the Accommodation records, so this request cannot be raised yet. Assign a room in Accommodation first.' : '');
        if (filled) { void $room[0].offsetWidth; $room.addClass('mr-tint'); }
    }

    $(select).on('change', function () {
        var empId = this.value;
        drawWho();
        clear('raised_by');
        setLocation('', '', '');
        if (!empId) { showRoom('idle'); return; }
        showRoom('loading');
        $.ajax({
            url: MRQ.accommodation,
            type: 'GET',
            data: { emp_id: empId },
            success: function (r) {
                if (empId !== select.value) return; // a newer employee was picked meanwhile
                var has = r.success && r.has_accommodation && r.floor != null && r.floor !== '' && r.room != null && r.room !== '';
                if (has) setLocation(r.building_id, r.floor, r.room);
                showRoom(has && $('#building_1').val() ? 'filled' : 'none');
            },
            error: function () { if (empId === select.value) showRoom('error'); }
        });
    });

    /* ---------- amenity, priority, description ---------- */
    $('#amenity').on('change', function () { $(this).siblings('.dd').toggleClass('mr-ph', !this.value); clear('item_id'); });
    var MEANING = { Low: 'Can wait for routine maintenance.', Medium: 'Should be fixed within a few days.', High: 'Affects safety, or the room cannot be used.' };
    $form.on('change', '[name="priority"]', function () { $('#mrPriHint').text(MEANING[this.value]); clear('priority'); });
    $('#desIssues').on('input', function () {
        var n = this.value.length;
        $('#mrCount').text(n + (n === 1 ? ' character' : ' characters'));
        if (this.value.trim()) clear('descriptionIssues');
    });

    /* ---------- photo and video: one file each, on the real inputs ---------- */
    // Same types the server accepts (extensions, because some phones send no MIME type for HEIC).
    var TYPES = { Image: [/\.(jpe?g|png|gif|svg|webp|heic|heif)$/i, 'PNG or JPEG'], Video: [/\.(mp4|mov)$/i, 'MP4 or MOV'] };
    function size(n) { return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }

    function showFile($up) {
        var input = $up.children('input')[0], name = input.name, file = input.files[0];
        if ($up.data('url')) { URL.revokeObjectURL($up.data('url')); $up.removeData('url'); }
        $up.children('.mr-prev').empty();
        $up.removeClass('mr-has');
        clear(name);
        if (!file) return;
        if (!TYPES[name][0].test(file.name)) {
            input.value = '';
            wisdomToast('error', 'That file type is not supported', 'Use ' + TYPES[name][1] + '.');
            return;
        }
        var url = URL.createObjectURL(file);
        $up.data('url', url).addClass('mr-has').children('.mr-prev').html(
            '<span class="mr-th">' + (name === 'Image' ? '<img src="' + url + '" alt="">' : '<video src="' + url + '#t=0.1" muted playsinline preload="metadata"></video>') + '</span>' +
            '<span class="mr-fi"><b title="' + esc(file.name) + '">' + esc(file.name) + '</b><small>' + size(file.size) + '</small></span>' +
            '<button type="button" class="mr-rm">Remove</button>');
    }
    $('.mr-up')
        .on('change', 'input', function () { showFile($(this).parent()); })
        .on('click', '.mr-rm', function () {
            var $up = $(this).closest('.mr-up');
            $up.children('input').val('');
            showFile($up);
            $up.children('input').trigger('focus');
        })
        .on('dragenter dragover', function (e) {
            e.preventDefault(); // also stops the browser opening a file dropped on a filled tile
            if (!$(this).hasClass('mr-has')) $(this).addClass('mr-drag');
        })
        .on('dragleave drop', function () { $(this).removeClass('mr-drag'); })
        .on('drop', function (e) {
            e.preventDefault();
            var files = e.originalEvent.dataTransfer.files;
            if ($(this).hasClass('mr-has') || !files.length) return;
            var one = new DataTransfer(), input = $(this).children('input')[0];
            one.items.add(files[0]);
            input.files = one.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

    /* ---------- submit ---------- */
    function busy(on) { $submit.prop('disabled', on).text(on ? 'Submitting…' : 'Submit request'); }

    function pointToFirst(title) {
        var $first = $form.find('.mr-bad').first();
        if (!$first.length) return false;
        $first[0].scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth' });
        var target = $first.find('.mr-cbb, .mr-room, .dd-trigger, textarea, input, select').not('.mr-native, .dd-native-select, .dd-search input').filter(':visible')[0];
        if (target) target.focus({ preventScroll: true });
        wisdomToast('error', title, 'They are marked in red.');
        return true;
    }

    function check() {
        $form.find('.mr-bad').removeClass('mr-bad');
        if (!select.value) mark('raised_by', 'Choose who is raising this request.');
        else if (roomState !== 'filled') mark('room', roomState === 'loading' ? 'Wait for the room to load.' : roomState === 'error' ? 'Choose the employee again to load the room.' : 'A room on record is needed.');
        if (!$form.find('[name="priority"]:checked').length) mark('priority', 'Choose a priority.');
        if (!$('#desIssues').val().trim()) mark('descriptionIssues', 'Describe the issue.');
        return !pointToFirst('A few details are missing');
    }

    $form.on('submit', function (e) {
        e.preventDefault();
        if ($submit.prop('disabled') || !check()) return;
        var data = new FormData(this);
        busy(true);
        $.ajax({
            url: MRQ.store,
            type: 'POST',
            data: data,
            processData: false,
            contentType: false,
            success: function (response) {
                if (!response.success) {
                    busy(false);
                    wisdomToast('error', 'Error', response.message);
                    return;
                }
                wisdomToast('success', 'Success', response.message);
                window.location.href = MRQ.list;
            },
            error: function (xhr) {
                busy(false);
                var r = xhr.responseJSON || {}, left = [];
                var where = { building_id: 'room', FloorNo: 'room', RoomNo: 'room' };
                $.each(r.errors || {}, function (key, messages) {
                    var name = where[key] || key, message = [].concat(messages)[0];
                    if (field(name).length) mark(name, message);
                    else left.push(message);
                });
                if (left.length) wisdomToast('error', 'Error', '', { list: left });
                else if (!pointToFirst('Please check a few details')) wisdomToast('error', 'Error', r.message || 'Something went wrong.');
            }
        });
    });
    window.addEventListener('pageshow', function (e) { if (e.persisted) busy(false); }); // back button after submitting

    // The logged-in employee is pre-selected: show them, and their room, straight away.
    $(select).trigger('change');
});
