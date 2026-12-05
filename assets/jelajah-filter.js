(function () {
    'use strict';

    // ---- Carousel chip filter: bayangan putih samar di sisi yang masih bisa digeser ----
    document.querySelectorAll('[data-fl-bar-wrap]').forEach(function (wrap) {
        var bar = wrap.querySelector('.fl-bar');
        if (!bar) return;
        function update() {
            var max = bar.scrollWidth - bar.clientWidth;
            wrap.classList.toggle('has-more-left', max > 2 && bar.scrollLeft > 2);
            wrap.classList.toggle('has-more-right', max > 2 && bar.scrollLeft < max - 2);
        }
        bar.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        update();
    });

    var sheet = document.getElementById('fl-sheet');
    var overlay = document.getElementById('fl-overlay');
    var form = document.getElementById('fl-form');
    if (!sheet || !overlay || !form) return;

    var tabs = Array.prototype.slice.call(sheet.querySelectorAll('[data-fl-tab]'));
    var panels = Array.prototype.slice.call(sheet.querySelectorAll('[data-fl-panel]'));
    var latEl = form.querySelector('[data-fl-lat]');
    var lngEl = form.querySelector('[data-fl-lng]');
    var geoStatus = form.querySelector('[data-fl-geo-status]');
    var dates = form.querySelector('[data-fl-dates]');
    var lastOpener = null;

    function show(tab) {
        tabs.forEach(function (t) {
            var on = t.getAttribute('data-fl-tab') === tab;
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        panels.forEach(function (p) { p.hidden = p.getAttribute('data-fl-panel') !== tab; });
        var panelsBox = sheet.querySelector('.fl-panels');
        if (panelsBox) panelsBox.scrollTop = 0;
    }

    function open(tab, opener) {
        lastOpener = opener || null;
        show(tab || 'kategori');
        overlay.hidden = false;
        sheet.hidden = false;
        document.body.classList.add('fl-open');
        var active = sheet.querySelector('.fl-tab.is-active');
        if (active) active.focus();
    }

    function close() {
        overlay.hidden = true;
        sheet.hidden = true;
        document.body.classList.remove('fl-open');
        if (lastOpener) lastOpener.focus();
    }

    document.querySelectorAll('[data-fl-open]').forEach(function (btn) {
        btn.addEventListener('click', function () { open(btn.getAttribute('data-fl-open'), btn); });
    });
    sheet.querySelectorAll('[data-fl-close]').forEach(function (b) { b.addEventListener('click', close); });
    overlay.addEventListener('click', close);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !sheet.hidden) close();
    });
    tabs.forEach(function (t) {
        t.addEventListener('click', function () { show(t.getAttribute('data-fl-tab')); });
    });

    // ---- Kolom pencarian di dalam panel (kategori / wilayah) ----
    sheet.querySelectorAll('[data-fl-search]').forEach(function (input) {
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            sheet.querySelectorAll(input.getAttribute('data-fl-search')).forEach(function (item) {
                var text = item.getAttribute('data-text') || '';
                item.hidden = q !== '' && text.indexOf(q) === -1;
            });
        });
    });

    // ---- Lokasi: jarak vs wilayah saling eksklusif ----
    function setMode(mode) {
        var r = form.querySelector('input[name="lokasi_mode"][value="' + mode + '"]');
        if (r) r.checked = true;
    }

    function requestLocation() {
        if (latEl.value && lngEl.value) return;
        if (!navigator.geolocation) {
            geoStatus.textContent = 'Peramban tidak mendukung lokasi perangkat.';
            return;
        }
        geoStatus.textContent = 'Meminta izin lokasi…';
        navigator.geolocation.getCurrentPosition(function (pos) {
            latEl.value = pos.coords.latitude.toFixed(5);
            lngEl.value = pos.coords.longitude.toFixed(5);
            geoStatus.textContent = 'Lokasi perangkat terdeteksi.';
        }, function () {
            geoStatus.textContent = 'Lokasi tidak dapat diakses. Izinkan akses lokasi atau pilih berdasarkan wilayah.';
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 });
    }

    form.querySelectorAll('input[name="jarak"]').forEach(function (r) {
        r.addEventListener('change', function () { setMode('jarak'); requestLocation(); });
    });
    var modeJarak = form.querySelector('input[name="lokasi_mode"][value="jarak"]');
    if (modeJarak) modeJarak.addEventListener('change', function () {
        if (modeJarak.checked) requestLocation();
    });
    form.querySelectorAll('input[name="kota[]"]').forEach(function (c) {
        c.addEventListener('change', function () { setMode('wilayah'); });
    });

    // ---- Tanggal: kolom "Pilih Tanggal" ----
    function syncDates() {
        var picked = form.querySelector('input[name="tanggal"]:checked');
        if (dates) dates.hidden = !(picked && picked.value === 'pilih');
    }
    form.querySelectorAll('input[name="tanggal"]').forEach(function (r) { r.addEventListener('change', syncDates); });
    if (dates) dates.querySelectorAll('input').forEach(function (i) {
        i.addEventListener('focus', function () {
            var r = form.querySelector('input[name="tanggal"][value="pilih"]');
            if (r) { r.checked = true; syncDates(); }
        });
    });
    syncDates();

    // ---- Reset (mengosongkan pilihan; tekan Terapkan untuk memakainya) ----
    var resetBtn = sheet.querySelector('[data-fl-reset]');
    if (resetBtn) resetBtn.addEventListener('click', function () {
        form.querySelectorAll('input[type="checkbox"]').forEach(function (c) { c.checked = false; });
        form.querySelectorAll('input[name="jarak"], input[name="lokasi_mode"]').forEach(function (r) { r.checked = false; });
        ['tanggal', 'harga'].forEach(function (name) {
            var all = form.querySelector('input[name="' + name + '"][value=""]');
            if (all) all.checked = true;
        });
        form.querySelectorAll('input[type="date"], input[type="search"]').forEach(function (i) { i.value = ''; });
        form.querySelectorAll('[data-fl-item], [data-fl-wilayah]').forEach(function (i) { i.hidden = false; });
        latEl.value = ''; lngEl.value = '';
        geoStatus.textContent = 'Lokasi perangkat dipakai hanya untuk mencari acara terdekat dan tidak disimpan.';
        syncDates();
    });

    // ---- Kirim: buang parameter kosong agar URL tetap rapi ----
    form.addEventListener('submit', function (e) {
        var mode = form.querySelector('input[name="lokasi_mode"]:checked');
        var jarak = form.querySelector('input[name="jarak"]:checked');
        if (mode && mode.value === 'jarak' && jarak && !(latEl.value && lngEl.value)) {
            e.preventDefault();
            show('lokasi');
            geoStatus.textContent = 'Lokasi perangkat belum tersedia. Izinkan akses lokasi, atau pilih berdasarkan wilayah.';
            requestLocation();
            return;
        }
        var useJarak = mode && mode.value === 'jarak' && jarak;
        var useWilayah = mode && mode.value === 'wilayah';
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name) return;
            if (el.name === 'jarak' || el.name === 'lat' || el.name === 'lng') { if (!useJarak) el.disabled = true; }
            if (el.name === 'kota[]' && !useWilayah) el.disabled = true;
            if (el.name === 'lokasi_mode' && !el.checked) el.disabled = true;
            if ((el.type === 'date' || el.type === 'hidden') && el.value === '') el.disabled = true;
            if (el.type === 'radio' && el.checked && el.value === '') el.disabled = true;
        });
        var picked = form.querySelector('input[name="tanggal"]:checked');
        if (!picked || picked.value !== 'pilih') {
            form.querySelectorAll('input[type="date"]').forEach(function (d) { d.disabled = true; });
        }
    });
})();