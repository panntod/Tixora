(function () {
    'use strict';

    const DEFAULT_CENTER = [-7.9666, 112.6326];
    const MAX_LIST = 150;

    function node(tag, className, text) {
        const n = document.createElement(tag);
        if (className) n.className = className;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    function init(root) {
        const mapEl = root.querySelector('[data-admin-map]');
        const dataEl = root.querySelector('[data-admin-data]');
        if (!mapEl || !dataEl) return;
        const summary = root.querySelector('[data-admin-summary]');
        if (!window.L) {
            if (summary) summary.textContent = 'Library peta tidak berhasil dimuat. Periksa koneksi jaringan/CDN.';
            return;
        }
        let data = { statuses: [], items: [] };
        try { data = JSON.parse(dataEl.textContent || '{}'); } catch (_) { /* data kosong */ }
        const statuses = Array.isArray(data.statuses) ? data.statuses : [];
        const items = Array.isArray(data.items) ? data.items : [];
        const baseUrl = root.dataset.baseUrl || '';
        const colorOf = {}, labelOf = {};
        statuses.forEach(function (s) { colorOf[s.key] = s.color; labelOf[s.key] = s.label; });

        const map = L.map(mapEl, { scrollWheelZoom: false }).setView(DEFAULT_CENTER, 5);
        L.tileLayer(root.dataset.tileUrl || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, attribution: root.dataset.tileAttribution || '© OpenStreetMap contributors'
        }).addTo(map);
        const group = L.featureGroup().addTo(map);
        const markerById = new Map();
        const active = new Set(statuses.map(function (s) { return s.key; }));
        let query = '';

        const heatToggle = root.querySelector('[data-admin-heat]');
        const heatCanvas = document.createElement('canvas');
        heatCanvas.style.cssText = 'position:absolute;inset:0;z-index:350;pointer-events:none;display:none';
        mapEl.appendChild(heatCanvas);

        // ---------- data & filter ----------
        const counts = {};
        items.forEach(function (it) { counts[it.status] = (counts[it.status] || 0) + 1; });

        function visible() {
            const q = query.trim().toLowerCase();
            return items.filter(function (it) {
                if (!active.has(it.status)) return false;
                if (!q) return true;
                return [it.title, it.organizer, it.city, it.venue].join(' ').toLowerCase().indexOf(q) !== -1;
            });
        }

        // ---------- kartu ----------
        function statusBadge(status) {
            const b = node('span', 'admin-card-status', labelOf[status] || status);
            b.style.background = colorOf[status] || '#8A90A6';
            return b;
        }

        function detailUrl(id) { return baseUrl + '/admin/tinjauan-acara?id=' + encodeURIComponent(String(id)); }

        function cardFor(it) {
            const root = node('div', 'admin-card');
            root.appendChild(statusBadge(it.status));
            root.appendChild(node('div', 'admin-card-title', it.title || 'Acara TIXORA'));
            root.appendChild(node('div', 'admin-card-meta', 'Penyelenggara: ' + (it.organizer || '—')));
            root.appendChild(node('div', 'admin-card-meta', [it.venue, it.city].filter(Boolean).join(', ') || '—'));
            root.appendChild(node('div', 'admin-card-meta', [it.date, it.category].filter(Boolean).join(' · ')));
            const link = node('a', 'admin-card-link', 'Buka tinjauan acara');
            link.href = detailUrl(it.id);
            root.appendChild(link);
            return root;
        }

        // Terbang ke lokasi satu acara pada zoom maksimum, lalu tampilkan kartu acaranya.
        function zoomToItem(it) {
            const target = L.latLng(it.lat, it.lng);
            const zoom = map.getMaxZoom() || 19;
            map.closePopup();
            const show = function () {
                L.popup({ className: 'admin-map-popup', minWidth: 230, maxWidth: 280, offset: [0, -8] })
                    .setLatLng(target).setContent(cardFor(it)).openOn(map);
            };
            if (map.getZoom() >= zoom && map.getCenter().distanceTo(target) < 2) { show(); return; }
            map.once('moveend', function () { setTimeout(show, 80); });
            map.flyTo(target, zoom, { duration: 0.8 });
        }

        function clusterCard(list) {
            const root = node('div', 'admin-card');
            root.appendChild(node('div', 'admin-card-title', list.length + ' acara di lokasi ini'));
            const ul = node('ul', 'admin-card-list');
            list.slice(0, 12).forEach(function (it) {
                const li = node('li');
                const dot = node('i', 'admin-dot'); dot.style.background = colorOf[it.status] || '#8A90A6';
                const a = node('a', null, it.title || 'Acara TIXORA'); a.href = detailUrl(it.id);
                a.title = 'Perbesar peta ke lokasi acara ini';
                a.addEventListener('click', function (event) {
                    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) return;
                    event.preventDefault();
                    zoomToItem(it);
                });
                li.append(dot, a);
                ul.appendChild(li);
            });
            root.appendChild(ul);
            if (list.length > 12) root.appendChild(node('div', 'admin-card-meta', '+' + (list.length - 12) + ' acara lainnya'));
            return root;
        }

        // ---------- marker ----------
        function pinIcon(color) {
            const span = document.createElement('span');
            span.style.background = color;
            const wrap = document.createElement('div');
            wrap.appendChild(span);
            return L.divIcon({ className: 'admin-pin', html: wrap.innerHTML, iconSize: [26, 26], iconAnchor: [13, 13], popupAnchor: [0, -14] });
        }

        function render() {
            group.clearLayers();
            markerById.clear();
            const list = visible();
            const buckets = new Map();
            const zoom = map.getZoom();
            const cell = Math.max(46, 96 - zoom * 4);
            list.forEach(function (it) {
                const p = map.latLngToLayerPoint([it.lat, it.lng]);
                const key = Math.floor(p.x / cell) + ':' + Math.floor(p.y / cell);
                if (!buckets.has(key)) buckets.set(key, []);
                buckets.get(key).push(it);
            });
            buckets.forEach(function (bucket) {
                if (bucket.length === 1) {
                    const it = bucket[0];
                    const m = L.marker([it.lat, it.lng], { icon: pinIcon(colorOf[it.status] || '#8A90A6'), keyboard: true })
                        .bindPopup(cardFor(it), { className: 'admin-map-popup', minWidth: 230, maxWidth: 280 }).addTo(group);
                    markerById.set(it.id, m);
                    return;
                }
                const lat = bucket.reduce(function (s, i) { return s + i.lat; }, 0) / bucket.length;
                const lng = bucket.reduce(function (s, i) { return s + i.lng; }, 0) / bucket.length;
                const icon = L.divIcon({ className: 'admin-cluster-wrap', html: '<span class="admin-cluster">' + bucket.length + '</span>', iconSize: [38, 38], iconAnchor: [19, 19] });
                const m = L.marker([lat, lng], { icon: icon, keyboard: true }).addTo(group);
                const open = function () {
                    const bounds = L.latLngBounds(bucket.map(function (i) { return [i.lat, i.lng]; }));
                    const tiny = bounds.getNorthEast().distanceTo(bounds.getSouthWest()) < 20;
                    if (tiny || map.getZoom() >= 17) {
                        L.popup({ className: 'admin-map-popup', minWidth: 230, maxWidth: 280 }).setLatLng(m.getLatLng()).setContent(clusterCard(bucket)).openOn(map);
                    } else {
                        map.fitBounds(bounds.pad(0.25), { maxZoom: 17 });
                    }
                };
                m.on('click', open);
                m._adminOpen = open;
                bucket.forEach(function (it) { markerById.set(it.id, m); });
            });
            renderList(list);
            drawHeat(list);
        }

        // ---------- panel daftar ----------
        const listEl = root.querySelector('[data-admin-list]');

        function focusItem(it) {
            const target = L.latLng(it.lat, it.lng);
            const openIt = function () {
                const m = markerById.get(it.id);
                if (!m) return;
                if (m._adminOpen) m._adminOpen(); else m.openPopup();
            };
            if (map.getZoom() >= 15 && map.getCenter().distanceTo(target) < 3) { openIt(); return; }
            map.once('moveend', function () { setTimeout(openIt, 80); });
            map.flyTo(target, Math.max(map.getZoom(), 15), { duration: 0.8 });
        }

        function renderList(list) {
            if (summary) {
                summary.textContent = list.length
                    ? 'Menampilkan ' + list.length + ' dari ' + items.length + ' acara bertitik lokasi.'
                    : (items.length ? 'Tidak ada acara yang cocok dengan filter.' : 'Belum ada acara dengan titik lokasi.');
            }
            if (!listEl) return;
            listEl.replaceChildren();
            list.slice(0, MAX_LIST).forEach(function (it) {
                const b = node('button', 'admin-map-item');
                b.type = 'button';
                const dot = node('i', 'admin-dot'); dot.style.background = colorOf[it.status] || '#8A90A6';
                const text = node('span', 'admin-map-item-text');
                text.appendChild(node('b', null, it.title || 'Acara TIXORA'));
                text.appendChild(node('small', null, [it.organizer, it.city].filter(Boolean).join(' · ')));
                b.append(dot, text);
                b.addEventListener('click', function () { focusItem(it); });
                listEl.appendChild(b);
            });
            if (list.length > MAX_LIST) listEl.appendChild(node('p', 'admin-map-more', 'Daftar dibatasi ' + MAX_LIST + ' item. Persempit dengan filter atau pencarian.'));
        }

        // ---------- filter status ----------
        const chipsEl = root.querySelector('[data-admin-chips]');
        function fit() {
            const list = visible();
            if (!list.length) return;
            map.fitBounds(L.latLngBounds(list.map(function (i) { return [i.lat, i.lng]; })).pad(0.2), { maxZoom: 14 });
        }
        if (chipsEl) {
            statuses.forEach(function (s) {
                const chip = node('button', 'admin-chip');
                chip.type = 'button';
                chip.setAttribute('aria-pressed', 'true');
                const dot = node('i', 'admin-dot'); dot.style.background = s.color;
                chip.append(dot, node('span', null, s.label), node('b', null, String(counts[s.key] || 0)));
                chip.addEventListener('click', function () {
                    if (active.has(s.key)) active.delete(s.key); else active.add(s.key);
                    chip.setAttribute('aria-pressed', active.has(s.key) ? 'true' : 'false');
                    render();
                    fit();
                });
                chipsEl.appendChild(chip);
            });
        }
        const searchEl = root.querySelector('[data-admin-search]');
        let searchTimer = null;
        if (searchEl) searchEl.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { query = searchEl.value; render(); fit(); }, 200);
        });

        // ---------- heatmap ----------
        function drawHeat(list) {
            if (!heatToggle || !heatToggle.checked) return;
            const size = map.getSize();
            const ratio = Math.min(window.devicePixelRatio || 1, 2);
            heatCanvas.width = Math.max(1, Math.floor(size.x * ratio));
            heatCanvas.height = Math.max(1, Math.floor(size.y * ratio));
            heatCanvas.style.width = size.x + 'px';
            heatCanvas.style.height = size.y + 'px';
            const ctx = heatCanvas.getContext('2d');
            ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
            ctx.clearRect(0, 0, size.x, size.y);
            const radius = 38;
            (list || visible()).forEach(function (it) {
                const pt = map.latLngToContainerPoint([it.lat, it.lng]);
                if (pt.x < -radius || pt.y < -radius || pt.x > size.x + radius || pt.y > size.y + radius) return;
                const g = ctx.createRadialGradient(pt.x, pt.y, 2, pt.x, pt.y, radius);
                g.addColorStop(0, 'rgba(215, 55, 48, 0.30)');
                g.addColorStop(0.45, 'rgba(242, 135, 52, 0.17)');
                g.addColorStop(1, 'rgba(255, 190, 90, 0)');
                ctx.fillStyle = g;
                ctx.fillRect(pt.x - radius, pt.y - radius, radius * 2, radius * 2);
            });
        }
        if (heatToggle) heatToggle.addEventListener('change', function () {
            heatCanvas.style.display = heatToggle.checked ? 'block' : 'none';
            if (heatToggle.checked) drawHeat(); else heatCanvas.getContext('2d').clearRect(0, 0, heatCanvas.width, heatCanvas.height);
        });

        map.on('zoomend', render);
        map.on('moveend resize', function () { drawHeat(); });
        render();
        fit();
        if (window.ResizeObserver) new ResizeObserver(function () { map.invalidateSize(); }).observe(mapEl);
        setTimeout(function () { map.invalidateSize(); }, 120);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-spatial-admin]').forEach(init);
    });
})();