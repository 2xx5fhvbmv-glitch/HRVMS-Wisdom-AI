/* Accommodation › Calendar. FullCalendar v3 stays the engine; this only styles its output,
   builds the request list and drives the Create Task modal. URLs come from window.ACAL (the Blade view).
   Needs jQuery, moment, FullCalendar, flatpickr, wavHTML/wavEsc (shared avatar), wisdomDD, wisdomToast. */
$(function () {
    var $cal = $('#calendar'), $form = $('#CreateMaintenanceForm'), $modal = $('#createTask-modal'), $list = $('#calsidebar');
    var esc = wavEsc, DAY = 'YYYY-MM-DD';
    var sel = null, flashId = null, popId = null, pending = null, side = null, first = true, shownStart = null;

    /* ---------- data ---------- */

    // The side list feed is HTML and covers the current month only; it is the only place
    // priority, location and reporter are available today. Read it as data.
    // ponytail: scrape goes away once getClanderData returns these fields (docs/accommodation-calendar-for-ankit-2026-11-27.md).
    function parseSide(html) {
        var map = {}, doc = new DOMParser().parseFromString(html || '', 'text/html');
        $(doc).find('.d-flex > .date-block').each(function () {
            var day = $(this).find('h5').text().trim() + ' ' + (this.firstChild.textContent || '').trim();
            $(this).next().children('.leaveUser-bgBlock').each(function () {
                var $u = $(this).next(), title = $(this).find('h6').text();
                var loc = $u.children('p').text().match(/^(.*?)(?:, Room No - (.*?))?(?:, Floor No - (.*?))?$/) || [];
                var key = day + '|' + norm(title);
                (map[key] = map[key] || []).push({
                    priority: $u.children('.badge').text().trim(),
                    building_name: loc[1] || '', room_no: loc[2] || '', floor_no: loc[3] || '',
                    reporter_name: $u.find('.userApplicants-btn').text().trim(),
                    reporter_photo: $u.find('img').attr('src') || ''
                });
            });
        });
        return map;
    }
    function norm(s) { return String(s || '').replace(/\s+/g, ' ').trim(); }

    function loadSide() {
        if (!side) {
            side = $.ajax({ url: ACAL.side, type: 'get' }).then(function (r) {
                return r.success ? parseSide(r.data) : {};
            }, function () {
                side = null;
                wisdomToast('error', 'Could not load request details', 'Priority and location may be missing.');
                return $.Deferred().resolve({});
            });
        }
        return side;
    }

    // Both lists come back newest id first, so same-day same-title requests line up one to one.
    // If the counts differ, copy details only when every candidate is identical: never guess.
    function merge(events, map) {
        var groups = {}, year = moment().year();
        events.slice().sort(function (a, b) { return b.id - a.id; }).forEach(function (e) {
            var d = moment(String(e.start).slice(0, 10), DAY);
            if (d.year() !== year) return;
            var k = d.format('DD MMM') + '|' + norm(e.title);
            (groups[k] = groups[k] || []).push(e);
        });
        Object.keys(groups).forEach(function (k) {
            var g = groups[k], m = map[k];
            if (!m) return;
            var same = m.every(function (x) { return JSON.stringify(x) === JSON.stringify(m[0]); });
            if (m.length !== g.length && !same) return;
            g.forEach(function (e, i) {
                var d = m.length === g.length ? m[i] : m[0];
                for (var f in d) if (!e[f]) e[f] = d[f];
            });
        });
        return events;
    }

    function fetchEvents(start, end, timezone, callback) {
        $.when($.ajax({ url: ACAL.events, type: 'get', dataType: 'json' }), loadSide()).then(function (res, map) {
            var events = merge(res[0] || [], map);
            if (pending) {
                var added = events.filter(function (e) { return String(e.start).slice(0, 10) === pending; })
                    .sort(function (a, b) { return b.id - a.id; })[0];
                if (added) { sel = pending; flashId = popId = added.id; }
                pending = null;
            }
            callback(events);
        }, function () {
            callback([]);
            wisdomToast('error', 'Could not load the calendar', 'Please refresh the page.');
        });
    }

    /* ---------- formatting ---------- */

    function prio(e) { var p = String(e.priority || '').toLowerCase(); return p === 'high' || p === 'medium' || p === 'low' ? p : ''; }
    function prioName(e) { var p = prio(e); return p ? p.charAt(0).toUpperCase() + p.slice(1) : ''; }
    function timeText(e) { return e.start.hasTime() ? e.start.format('h:mm a') : ''; }
    function tip(e) { return [timeText(e), e.title, prio(e) && prioName(e) + ' priority'].filter(Boolean).join(' · '); }
    function where(e) {
        if (!e.building_name) return '';
        if (e.room_no) return 'Room ' + e.room_no + ' · ' + e.building_name + (e.floor_no ? ', Floor ' + e.floor_no : '');
        return e.building_name + (e.floor_no ? ' · Floor ' + e.floor_no : ' · Whole building');
    }

    /* ---------- calendar ---------- */

    function height() { return Math.max(620, window.innerHeight - 120); }
    function view() { return $cal.fullCalendar('getView'); }
    function inView() {
        var v = view(), a = v.intervalStart.format(DAY), b = v.intervalEnd.format(DAY);
        return $cal.fullCalendar('clientEvents', function (e) {
            var d = e.start.format(DAY);
            return d >= a && d < b;
        });
    }

    function eventRender(e, element, v) {
        var t = '<span class="acal-tm">' + esc(timeText(e)) + '</span>', title = '<span class="acal-t">' + esc(e.title) + '</span>', html;
        if (v.name === 'basicDay') {
            var sub = [e.reporter_name, where(e)].filter(Boolean).join(' · ');
            html = t + '<span class="acal-t">' + esc(e.title) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</span>' +
                '<span class="acal-pr">' + prioName(e) + '</span>';
        } else if (v.name === 'basicWeek') {
            var rm = [e.building_name, e.room_no].filter(Boolean).join(' · ');
            html = t + title + (rm ? '<span class="acal-rm">' + esc(rm) + '</span>' : '');
        } else {
            html = title + t;
        }
        element.addClass('acal-p-' + (prio(e) || 'none') + (e.id === popId ? ' acal-new' : ''))
            .attr({ 'data-id': e.id, 'data-bs-toggle': 'tooltip', title: tip(e) })
            .find('.fc-content').html(html);
        new bootstrap.Tooltip(element[0], { container: 'body', trigger: 'hover' });
    }

    function markSelected() {
        $cal.find('.fc-bg td').removeClass('acal-sel');
        if (sel) $cal.find('.fc-bg td[data-date="' + sel + '"]').addClass('acal-sel');
    }

    function select(date, id) {
        sel = date;
        flashId = id || null;
        markSelected();
        renderList();
    }

    $cal.fullCalendar({
        header: { left: 'prev,next', center: 'title', right: 'month,basicWeek,basicDay' },
        buttonText: { month: 'Month', week: 'Week', day: 'Day' },
        views: {
            month: { eventLimit: 3 }, // the third row becomes "+N more" once a day has more than three
            basicWeek: { titleFormat: 'DD-MMM-YYYY', columnHeaderFormat: 'ddd D' },
            basicDay: { titleFormat: 'ddd, DD-MMM-YYYY' }
        },
        defaultDate: moment(),
        height: height(),
        navLinks: false,
        editable: false,
        events: fetchEvents,
        eventRender: eventRender,
        eventDestroy: function (e, element) {
            var t = bootstrap.Tooltip.getInstance(element[0]);
            if (t) t.dispose();
        },
        viewRender: function (v) {
            var start = v.intervalStart.format(DAY), box = $cal.find('.fc-view-container')[0];
            if (shownStart && shownStart !== start && box) {
                box.classList.remove('acal-fwd', 'acal-back');
                void box.offsetWidth;
                box.classList.add(start > shownStart ? 'acal-fwd' : 'acal-back');
                sel = null;
            }
            shownStart = start;
        },
        eventAfterAllRender: function (v) {
            var $events = $cal.find('a.fc-event');
            if (first && $events.length) {
                first = false;
                $events.each(function (i) { this.style.setProperty('--d', Math.min(i, 20) * 30 + 'ms'); $(this).addClass('acal-rv'); });
            }
            $cal.find('.acal-none').remove();
            if (v.name === 'basicDay' && !$events.length) $cal.find('.fc-view').append('<div class="acal-none">No requests on this day.</div>');
            markSelected();
            renderList();
        },
        dayClick: function (date) {
            if (view().name === 'basicDay') return;
            var d = date.format(DAY);
            select(sel === d ? null : d);
        },
        eventClick: function (e) { select(e.start.format(DAY), e.id); },
        eventLimitClick: function (info) { select(info.date.format(DAY)); },
        windowResize: function () {
            $('.acal-wrap').css('--acal-h', height() + 'px');
            $cal.fullCalendar('option', 'height', height());
        }
    });
    $('.acal-wrap').css('--acal-h', height() + 'px');
    $cal.find('.fc-prev-button').attr('aria-label', 'Previous');
    $cal.find('.fc-next-button').attr('aria-label', 'Next');

    /* ---------- request list ---------- */

    function card(e, today) {
        var d = e.start, w = where(e), t = timeText(e), p = prio(e);
        var who = e.reporter_name
            ? wavHTML({ photo: e.reporter_photo, name: e.reporter_name, gender: e.reporter_gender, id: e.reporter_emp_id }) +
              '<span class="acal-nm">' + esc(e.reporter_name) + '</span>'
            : '';
        return '<div class="acal-it' + (d.format(DAY) === today ? ' acal-today' : '') + '" data-id="' + esc(e.id) + '">' +
            '<div class="acal-dt acal-p-' + (p || 'none') + '" title="' + esc(tip(e)) + '"><small>' + d.format('MMM') + '</small><b>' + d.format('DD') + '</b><small>' + d.format('ddd') + '</small></div>' +
            '<div class="acal-bd"><div class="acal-issue">' + esc(e.title) + '</div>' +
            (w ? '<div class="acal-where">' + esc(w) + '</div>' : '') +
            (who || t ? '<div class="acal-ft">' + who + '<span class="acal-time">' + t + '</span></div>' : '') +
            '</div></div>';
    }

    function renderList() {
        var v = view(), today = moment().format(DAY), all = inView(), title;
        if (sel) {
            all = $cal.fullCalendar('clientEvents', function (e) { return e.start.format(DAY) === sel; });
            title = moment(sel, DAY).format('ddd, D MMM');
        } else if (v.name === 'basicWeek') {
            var thisWeek = today >= v.intervalStart.format(DAY) && today < v.intervalEnd.format(DAY);
            title = thisWeek ? 'This week' : 'Week of ' + v.intervalStart.format('DD-MMM-YYYY');
        } else if (v.name === 'basicDay') {
            title = v.intervalStart.format('ddd, D MMM');
        } else {
            title = v.intervalStart.format('MMMM') + ' requests';
        }
        all.sort(function (a, b) { return a.start.valueOf() - b.start.valueOf(); });
        $('#acalTitle').text(title);
        $('#acalCount').text(all.length + (all.length === 1 ? ' request' : ' requests'));
        $('#acalAll').prop('hidden', !sel);
        $list.html(all.map(function (e) { return card(e, today); }).join('') || '<div class="acal-empty">No requests in this period.</div>');
        $list.removeClass('acal-fade');
        void $list[0].offsetWidth;
        $list.addClass('acal-fade');

        if (flashId === null) return;
        var $it = $list.find('.acal-it[data-id="' + flashId + '"]');
        flashId = null;
        if (!$it.length) return;
        $it[0].scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth' });
        $it.addClass('acal-flash');
        setTimeout(function () { $it.removeClass('acal-flash'); }, 1200);
    }
    $('#acalAll').on('click', function () { select(null); });

    /* ---------- Create Task modal ---------- */

    var fp = flatpickr('#start_date', { dateFormat: 'd/m/Y', altInput: true, altFormat: 'd-M-Y', allowInput: true, appendTo: document.body });
    fp.calendarContainer.classList.add('acal-fp');
    fp.altInput.id = 'start_date_display';
    $('label[for="start_date"]').attr('for', 'start_date_display');

    function label12(t) { return moment(t, 'HH:mm').format('h:mm a'); }
    var HALF_HOURS = [];
    for (var m = 0; m < 1440; m += 30) HALF_HOURS.push(moment().startOf('day').add(m, 'minutes').format('HH:mm'));

    function options(first, values, text) {
        return '<option value="">' + first + '</option>' + values.map(function (v) {
            return '<option value="' + esc(v) + '">' + esc(text ? text(v) : v) + '</option>';
        }).join('');
    }
    function fill(id, html, value) {
        $(id).html(html).val(value || '');
        wisdomDD.rebuild(id);
    }
    function lock(id, locked) { $('.dd[data-target="' + id + '"] .dd-trigger').prop('disabled', locked); }

    // Start list begins at 6 am (night hours follow); End only offers times after the start.
    function fillStart() { fill('#start_time', options('Start time', HALF_HOURS.slice(12).concat(HALF_HOURS.slice(0, 12)), label12)); }
    function fillEnd(start, value) {
        var list = HALF_HOURS.concat('23:59').filter(function (t) { return !start || t > start; });
        fill('#end_time', options('End time', list, label12), list.indexOf(value) > -1 ? value : '');
    }

    function buildingId() { return $form.find('[name="building_id"]').filter('select, :checked').val() || ''; }
    function buildingName() {
        var $b = $form.find('[name="building_id"]').filter('select, :checked');
        if (!$b.val()) return '';
        return $b.is('select') ? $b.find('option:selected').text() : $b.next('label').text().trim();
    }

    function resetRooms() {
        var hasBuilding = !!buildingId(), floor = $('#AvailableFloor_1').val();
        fill('#RoomNo_1', hasBuilding ? options(floor ? 'Whole floor' : 'Whole building', []) : '');
        lock('#RoomNo_1', !hasBuilding);
        $('#acalRoomHint').prop('hidden', !hasBuilding || !!floor);
    }

    function resetForm() {
        $form[0].reset();
        $form.validate().resetForm();
        $form.find('.acal-er').removeClass('acal-er');
        wisdomDD.sync('#Building');
        fill('#AvailableFloor_1', '');
        lock('#AvailableFloor_1', true);
        resetRooms();
        fillStart();
        fillEnd('');
        $('#acalCc').text('0 / 300');
    }

    function summary() {
        var date = fp.selectedDates[0], start = $('#start_time').val(), end = $('#end_time').val(), parts = [];
        if (date) parts.push('<b>' + moment(date).format('ddd D MMM') + '</b>');
        if (start) parts.push(label12(start) + (end ? ' – ' + label12(end) : ''));
        if (buildingName()) {
            var room = $('#RoomNo_1').val(), floor = $('#AvailableFloor_1').val();
            parts.push(esc(buildingName() + (room ? ' · ' + room : floor ? ' · Floor ' + floor : '')));
        }
        $('#acalSum').html(parts.join(' · '));
    }

    function request(url, data, done) {
        $.ajax({
            url: url, type: 'get', data: data,
            success: function (r) { if (r.success) done(r.data); else wisdomToast('error', 'Error', r.message || 'Something went wrong.'); },
            error: showError
        });
    }
    function showError(xhr) {
        var r = xhr.responseJSON || {};
        var errs = $.map(r.errors || {}, function (e) { return [].concat(e); });
        wisdomToast('error', 'Error', errs.length ? '' : (r.message || 'Something went wrong.'), errs.length ? { list: errs } : {});
    }

    $form.on('change', '.buildingAvailable', function () {
        var id = buildingId();
        fill('#AvailableFloor_1', '');
        lock('#AvailableFloor_1', true);
        resetRooms();
        if (!id) return;
        request(ACAL.floors, { _token: ACAL.token, buildingId: id }, function (floors) {
            if (id !== buildingId()) return; // a newer building was picked meanwhile
            fill('#AvailableFloor_1', options('Any floor', floors));
            lock('#AvailableFloor_1', false);
        });
    });

    $form.on('change', '.AvailableFloor', function () {
        var floor = this.value, building = buildingId();
        resetRooms();
        if (!floor) return;
        request(ACAL.rooms, { _token: ACAL.token, AvailableFloor: floor, building_id: building }, function (rooms) {
            if (floor !== $('#AvailableFloor_1').val() || building !== buildingId()) return;
            fill('#RoomNo_1', options('Whole floor', rooms));
        });
    });

    $form.on('change', '#start_time', function () {
        var start = this.value;
        var end = start ? (moment(start, 'HH:mm').hour() === 23 ? '23:59' : moment(start, 'HH:mm').add(1, 'hour').format('HH:mm')) : '';
        fillEnd(start, end);
        if (end && $('#end_time').closest('.acal-f').hasClass('acal-er')) $('#end_time').valid();
    });

    $form.on('change', 'input, select, textarea', function () {
        summary();
        if ($(this).closest('.acal-f').hasClass('acal-er')) $(this).valid();
    });
    $form.on('input', 'textarea', function () { $('#acalCc').text(this.value.length + ' / 300'); });

    $form.validate({
        ignore: '',
        rules: { date: 'required', building_id: 'required', start_time: 'required', end_time: 'required', priority: 'required', descriptionIssues: { required: true, normalizer: $.trim } },
        messages: {
            date: 'Pick a date', building_id: 'Choose a building', start_time: 'Pick a start time',
            end_time: 'Pick an end time', priority: 'Choose a priority', descriptionIssues: 'Add a short description'
        },
        errorPlacement: function (error, element) { element.closest('.acal-f').append(error); },
        highlight: function (el) { $(el).closest('.acal-f').addClass('acal-er'); },
        unhighlight: function (el) { $(el).closest('.acal-f').removeClass('acal-er'); },
        invalidHandler: function () {
            var box = $modal.find('.modal-content')[0];
            box.classList.remove('acal-shake');
            void box.offsetWidth;
            box.classList.add('acal-shake');
        },
        submitHandler: function (form) {
            var $btn = $(form).find('[type="submit"]').prop('disabled', true);
            var date = moment(fp.selectedDates[0] || moment($('#start_date').val(), 'DD/MM/YYYY').toDate());
            var done = [date.format('ddd, D MMM'), label12($('#start_time').val()), buildingName()].join(' · ');
            $.ajax({
                url: ACAL.store, type: 'POST', data: new FormData(form), processData: false, contentType: false,
                success: function (response) {
                    if (!response.success) {
                        wisdomToast('error', 'Error', response.message);
                        return;
                    }
                    resetForm();
                    bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
                    wisdomToast('success', 'Task created', done);
                    side = null;
                    $cal.fullCalendar('gotoDate', date);
                    pending = date.format(DAY);
                    $cal.fullCalendar('refetchEvents');
                },
                error: showError,
                complete: function () { $btn.prop('disabled', false); }
            });
        }
    });

    // Date follows the calendar: selected day, else today, else the 1st of the month on screen.
    $modal.on('show.bs.modal', function () {
        var v = view(), today = moment();
        var d = sel ? moment(sel, DAY) : (today.isSame(v.intervalStart.format(DAY), 'month') ? today : moment(v.intervalStart.format(DAY), DAY));
        fp.setDate(d.toDate(), false);
        summary();
    });

    // Esc closes an open list or date picker first, then the modal.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !$modal.hasClass('show')) return;
        var $open = $modal.find('.dd.open');
        if (!$open.length && !fp.isOpen) return;
        e.stopPropagation();
        $open.removeClass('open').find('.dd-trigger').attr('aria-expanded', 'false');
        fp.close();
    }, true);

    resetForm();
});
