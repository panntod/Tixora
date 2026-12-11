(function () {
    'use strict';

    const DEFAULT_CENTER = [-7.9666, 112.6326]; // Initial map viewport only; not an event location.
    const DEFAULT_TILE = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    const DEFAULT_ATTRIBUTION = '© OpenStreetMap contributors';

    function mapOptions(el) {
        const picker = el.closest('[data-spatial-picker]');
        return {
            tileUrl: el.dataset.tileUrl || (picker && picker.dataset.tileUrl) || DEFAULT_TILE,
            attribution: el.dataset.tileAttribution || (picker && picker.dataset.tileAttribution) || DEFAULT_ATTRIBUTION
        };
    }

    function makeMap(el, center, zoom) {
        if (!window.L || !el || el.dataset.mapReady === '1') return null;
        el.dataset.mapReady = '1';
        const map = L.map(el, { scrollWheelZoom: false }).setView(center || DEFAULT_CENTER, zoom || 5);
        const cfg = mapOptions(el);
        const tileLayer = L.tileLayer(cfg.tileUrl, {
            maxZoom: 19,
            attribution: cfg.attribution
        }).addTo(map);
        tileLayer.on('tileerror', function () {
            const picker = el.closest('[data-spatial-picker]');
            const status = picker && picker.querySelector('[data-spatial-status]');
            if (status) status.textContent = 'Peta dasar gagal dimuat. Anda masih dapat mengisi koordinat manual.';
        });
        return map;
    }

    function numberInput(input) {
        if (!input || input.value.trim() === '') return null;
        const n = Number(input.value);
        return Number.isFinite(n) ? n : null;
    }

    function syncPicker(picker, marker, map, latInput, lngInput, status) {
        const lat = numberInput(latInput);
        const lng = numberInput(lngInput);
        if (lat === null || lng === null || lat < -90 || lat > 90 || lng < -180 || lng > 180) {
            if (marker) map.removeLayer(marker);
            marker = null;
            if (status) status.textContent = (latInput.value || lngInput.value)
                ? 'Isi latitude dan longitude yang valid, atau pilih titik pada peta.'
                : 'Belum ada titik lokasi. Klik peta atau geser marker untuk memilih lokasi.';
            picker._spatialMarker = null;
            return;
        }
        const latlng = [lat, lng];
        if (marker) marker.setLatLng(latlng);
        else {
            marker = L.marker(latlng, { draggable: picker.dataset.disabled !== '1' }).addTo(map);
            if (picker.dataset.disabled !== '1') {
                marker.on('dragend', function () {
                    const p = marker.getLatLng();
                    latInput.value = p.lat.toFixed(7);
                    lngInput.value = p.lng.toFixed(7);
                    if (status) status.textContent = 'Titik lokasi telah dipilih.';
                });
            }
        }
        picker._spatialMarker = marker;
        if (status) status.textContent = 'Koordinat: ' + lat.toFixed(6) + ', ' + lng.toFixed(6);
    }

    function initPickers() {
        document.querySelectorAll('[data-spatial-picker]').forEach(function (picker) {
            const mapEl = picker.querySelector('[data-spatial-picker-map]');
            const latInput = picker.querySelector('[name="latitude"]');
            const lngInput = picker.querySelector('[name="longitude"]');
            const status = picker.querySelector('[data-spatial-status]');
            if (!mapEl || !latInput || !lngInput) return;

            const lat = numberInput(latInput);
            const lng = numberInput(lngInput);
            const validInitial = lat !== null && lng !== null && Math.abs(lat) <= 90 && Math.abs(lng) <= 180;
            const map = makeMap(mapEl, validInitial ? [lat, lng] : DEFAULT_CENTER, validInitial ? 16 : 12);
            if (!map) return;

            let marker = null;
            const disabled = picker.dataset.disabled === '1';
            syncPicker(picker, marker, map, latInput, lngInput, status);
            marker = picker._spatialMarker;

            if (!disabled) {
                map.on('click', function (event) {
                    latInput.value = event.latlng.lat.toFixed(7);
                    lngInput.value = event.latlng.lng.toFixed(7);
                    syncPicker(picker, marker, map, latInput, lngInput, status);
                    marker = picker._spatialMarker;
                });
                [latInput, lngInput].forEach(function (input) {
                    input.addEventListener('change', function () {
                        syncPicker(picker, marker, map, latInput, lngInput, status);
                        marker = picker._spatialMarker;
                        const la = numberInput(latInput), lo = numberInput(lngInput);
                        if (la !== null && lo !== null && Math.abs(la) <= 90 && Math.abs(lo) <= 180) map.setView([la, lo], Math.max(map.getZoom(), 15));
                    });
                });
                const clear = picker.querySelector('[data-spatial-clear]');
                if (clear) clear.addEventListener('click', function () {
                    latInput.value = '';
                    lngInput.value = '';
                    syncPicker(picker, marker, map, latInput, lngInput, status);
                    marker = null;
                });
                const geocodeButton = picker.querySelector('[data-spatial-geocode-button]');
                const geocodeQuery = picker.querySelector('[data-spatial-geocode-query]');
                const geocodeResults = picker.querySelector('[data-spatial-geocode-results]');
                if (geocodeButton && geocodeQuery && geocodeResults) {
                    function venueGuess() {
                        const form = picker.closest('form');
                        const venue = form && form.querySelector('[name="nama_tempat"]');
                        const city = form && form.querySelector('[name="kota"]');
                        return [venue ? venue.value.trim() : '', city ? city.value.trim() : ''].filter(Boolean).join(', ');
                    }
                    geocodeQuery.addEventListener('focus', function () {
                        if (!geocodeQuery.value.trim()) geocodeQuery.value = venueGuess();
                    });
                    geocodeButton.addEventListener('click', async function () {
                        if (!geocodeQuery.value.trim()) geocodeQuery.value = venueGuess();
                        const query = geocodeQuery.value.trim();
                        geocodeResults.replaceChildren();
                        if (query.length < 3 || query.length > 180) {
                            if (status) status.textContent = 'Masukkan alamat atau nama tempat antara 3–180 karakter.';
                            return;
                        }
                        geocodeButton.disabled = true;
                        if (status) status.textContent = 'Mencari alamat melalui OpenStreetMap Nominatim…';
                        try {
                            const csrf = document.querySelector('meta[name="csrf-token"]')?.content
                                || document.querySelector('input[name="csrf_token"]')?.value || '';
                            const response = await fetch(geocodeButton.dataset.endpoint || '', {
                                method: 'POST', credentials: 'same-origin',
                                headers: { 'Content-Type': 'application/json', ...(csrf ? { 'X-CSRF-Token': csrf } : {}) },
                                body: JSON.stringify({ query: query })
                            });
                            const json = await response.json();
                            if (!response.ok || !json.success) throw new Error(json.message || 'Pencarian alamat gagal.');
                            const results = json.data && Array.isArray(json.data.results) ? json.data.results : [];
                            if (!results.length) {
                                if (status) status.textContent = 'Tidak ada hasil yang cocok. Perbaiki kata kunci atau pilih lokasi langsung pada peta.';
                                return;
                            }
                            results.forEach(function (result) {
                                const option = document.createElement('button');
                                option.type = 'button';
                                option.className = 'spatial-geocode-result';
                                option.textContent = result.label || 'Hasil lokasi';
                                option.addEventListener('click', function () {
                                    latInput.value = Number(result.latitude).toFixed(7);
                                    lngInput.value = Number(result.longitude).toFixed(7);
                                    syncPicker(picker, marker, map, latInput, lngInput, status);
                                    marker = picker._spatialMarker;
                                    map.setView([Number(result.latitude), Number(result.longitude)], 17);
                                    if (status) status.textContent = 'Titik hasil pencarian dipilih. Pastikan marker tepat pada gedung/venue sebelum menyimpan.';
                                    geocodeResults.replaceChildren();
                                });
                                geocodeResults.appendChild(option);
                            });
                            if (status) status.textContent = results.length + ' hasil ditemukan. Pilih hasil yang paling sesuai, lalu periksa marker.';
                        } catch (error) {
                            if (status) status.textContent = error.message || 'Pencarian alamat tidak tersedia. Anda tetap dapat memilih titik manual.';
                        } finally {
                            geocodeButton.disabled = false;
                        }
                    });
                    geocodeQuery.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter') { event.preventDefault(); geocodeButton.click(); }
                    });
                }

                const locate = picker.querySelector('[data-spatial-locate]');
                if (locate) locate.addEventListener('click', function () {
                    if (!navigator.geolocation) {
                        if (status) status.textContent = 'Browser tidak mendukung geolokasi.';
                        return;
                    }
                    if (status) status.textContent = 'Meminta izin lokasi perangkat…';
                    navigator.geolocation.getCurrentPosition(function (position) {
                        latInput.value = position.coords.latitude.toFixed(7);
                        lngInput.value = position.coords.longitude.toFixed(7);
                        syncPicker(picker, marker, map, latInput, lngInput, status);
                        marker = picker._spatialMarker;
                        map.setView([position.coords.latitude, position.coords.longitude], 17);
                    }, function () {
                        if (status) status.textContent = 'Lokasi perangkat tidak dapat diakses. Pilih titik secara manual pada peta.';
                    }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
                });
            }
            setTimeout(function () { map.invalidateSize(); }, 100);
        });
    }

    function safePopup(feature, baseUrl) {
        const p = feature.properties || {};
        const root = document.createElement('div');
        const title = document.createElement('div');
        title.className = 'spatial-popup-title';
        title.textContent = p.title || 'Event TIXORA';
        root.appendChild(title);
        const meta = document.createElement('div');
        meta.className = 'spatial-popup-meta';
        meta.textContent = [p.venue, p.city, p.category].filter(Boolean).join(' · ');
        root.appendChild(meta);
        if (p.distance_m !== undefined && p.distance_m !== null) {
            const distance = document.createElement('div');
            distance.className = 'spatial-popup-meta';
            distance.textContent = formatDistance(Number(p.distance_m));
            root.appendChild(distance);
        }
        const link = document.createElement('a');
        link.className = 'spatial-popup-link';
        link.href = baseUrl + '/detail-acara?id=' + encodeURIComponent(String(p.id || ''));
        link.textContent = 'Lihat detail event';
        root.appendChild(link);
        return root;
    }

    // Info acara muncul saat kursor diarahkan ke marker dan tetap terbuka sebentar setelah kursor
    // pindah, sehingga tombol "Lihat detail" bisa diklik. Layar sentuh tidak punya hover:
    // di sana kartu yang sama dibuka dengan ketukan.
    function canHover() {
        return !!(window.matchMedia && window.matchMedia('(hover: hover)').matches);
    }

    function infoCard(feature, baseUrl) {
        const p = feature.properties || {};
        const root = document.createElement('div');
        root.className = 'spatial-card';
        if (p.category) {
            const badge = document.createElement('span');
            badge.className = 'spatial-card-badge';
            badge.textContent = p.category;
            root.appendChild(badge);
        }
        const title = document.createElement('div');
        title.className = 'spatial-card-title';
        title.textContent = p.title || 'Event TIXORA';
        root.appendChild(title);
        const place = [p.venue, p.city].filter(Boolean).join(', ');
        if (place) {
            const meta = document.createElement('div');
            meta.className = 'spatial-card-meta';
            meta.textContent = place;
            root.appendChild(meta);
        }
        if (p.distance_m !== undefined && p.distance_m !== null && Number.isFinite(Number(p.distance_m))) {
            const distance = document.createElement('div');
            distance.className = 'spatial-card-meta';
            distance.textContent = 'Jarak ' + formatDistance(Number(p.distance_m));
            root.appendChild(distance);
        }
        const link = document.createElement('a');
        link.className = 'spatial-card-link';
        link.href = baseUrl + '/detail-acara?id=' + encodeURIComponent(String(p.id || ''));
        link.textContent = 'Lihat detail acara';
        root.appendChild(link);
        return root;
    }

    // Terbang ke lokasi sebuah acara pada zoom maksimum lalu tampilkan kartu acara tunggalnya.
    function focusEvent(map, feature, baseUrl) {
        const c = feature.geometry.coordinates;
        const latlng = L.latLng(Number(c[1]), Number(c[0]));
        const target = map.getMaxZoom() || 19;
        map.closePopup();
        const show = function () {
            L.popup({ closeButton: true, autoPan: true, offset: [0, -30], minWidth: 220, maxWidth: 280, className: 'spatial-hover-card' })
                .setLatLng(latlng).setContent(infoCard(feature, baseUrl)).openOn(map);
        };
        if (map.getZoom() >= target && map.getCenter().distanceTo(latlng) < 2) { show(); return; }
        map.once('moveend', function () { setTimeout(show, 60); });
        map.flyTo(latlng, target, { duration: 0.8 });
    }

    // Kartu daftar untuk beberapa acara yang berada di titik yang sama (atau terlalu dekat untuk dipisah).
    function listCard(features, baseUrl, map) {
        const root = document.createElement('div');
        root.className = 'spatial-card';
        const head = document.createElement('div');
        head.className = 'spatial-card-title';
        head.textContent = features.length + ' acara di lokasi ini';
        root.appendChild(head);
        const place = (features[0].properties && [features[0].properties.venue, features[0].properties.city].filter(Boolean).join(', ')) || '';
        if (place && features.every(function (f) {
            const p = f.properties || {};
            return [p.venue, p.city].filter(Boolean).join(', ') === place;
        })) {
            const meta = document.createElement('div');
            meta.className = 'spatial-card-meta';
            meta.textContent = place;
            root.appendChild(meta);
        }
        const list = document.createElement('ul');
        list.className = 'spatial-card-list';
        features.forEach(function (feature) {
            const p = feature.properties || {};
            const li = document.createElement('li');
            const link = document.createElement('a');
            link.href = baseUrl + '/detail-acara?id=' + encodeURIComponent(String(p.id || ''));
            link.textContent = p.title || 'Event TIXORA';
            link.title = 'Perbesar peta ke lokasi acara ini';
            link.addEventListener('click', function (event) {
                // Klik biasa: zoom ke lokasi acara. Ctrl/Cmd/klik tengah tetap membuka halaman detail.
                if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || !map) return;
                event.preventDefault();
                focusEvent(map, feature, baseUrl);
            });
            li.appendChild(link);
            const sub = [p.category, p.distance_m !== undefined && p.distance_m !== null && Number.isFinite(Number(p.distance_m))
                ? formatDistance(Number(p.distance_m)) : ''].filter(Boolean).join(' · ');
            if (sub) {
                const small = document.createElement('small');
                small.textContent = sub;
                li.appendChild(small);
            }
            list.appendChild(li);
        });
        root.appendChild(list);
        return root;
    }

    function bindHoverContent(marker, content, map, offsetY) {
        const options = { closeButton: false, autoPan: false, offset: [0, offsetY], minWidth: 220, maxWidth: 280, className: 'spatial-hover-card' };
        if (!canHover()) {
            marker.bindPopup(content, Object.assign({}, options, { closeButton: true, autoPan: true, offset: [0, offsetY + 6] }));
            return marker;
        }
        const popup = L.popup(options).setContent(content);
        let closeTimer = null;
        const cancelClose = function () { clearTimeout(closeTimer); };
        const scheduleClose = function () {
            cancelClose();
            closeTimer = setTimeout(function () { map.closePopup(popup); }, 400);
        };
        const open = function () {
            cancelClose();
            popup.setLatLng(marker.getLatLng());
            map.openPopup(popup);
        };
        marker.on('mouseover', open);
        marker.on('click', open);
        marker.on('mouseout', scheduleClose);
        popup.on('add', function () {
            const el = popup.getElement();
            if (!el) return;
            el.addEventListener('mouseenter', cancelClose);
            el.addEventListener('mouseleave', scheduleClose);
        });
        return marker;
    }

    function bindEventInfo(marker, feature, baseUrl, map) {
        return bindHoverContent(marker, infoCard(feature, baseUrl), map, -30);
    }

    function formatDistance(meters) {
        if (!Number.isFinite(meters)) return '';
        return meters < 1000 ? Math.round(meters) + ' m' : (meters / 1000).toFixed(1).replace('.', ',') + ' km';
    }

    function pointFeatures(data) {
        return data && Array.isArray(data.features) ? data.features.filter(function (f) {
            return f && f.geometry && f.geometry.type === 'Point' && Array.isArray(f.geometry.coordinates)
                && f.geometry.coordinates[0]!==null && f.geometry.coordinates[1]!==null
                && Number.isFinite(Number(f.geometry.coordinates[0])) && Number.isFinite(Number(f.geometry.coordinates[1]))
                && Math.abs(Number(f.geometry.coordinates[0]))<=180 && Math.abs(Number(f.geometry.coordinates[1]))<=90;
        }) : [];
    }

    function clusterIcon(count) {
        return L.divIcon({
            className: '',
            html: '<span class="spatial-cluster-icon">' + count + '</span>',
            iconSize: [36, 36],
            iconAnchor: [18, 18]
        });
    }

    // Titik dianggap "tidak bisa dipisah dengan zoom" jika semua koordinatnya identik / sangat berdekatan
    // atau peta sudah di zoom maksimum. Pada kasus itu klik/hover membuka daftar acara, bukan zoom.
    const STACK_METERS = 15;
    const LIST_ZOOM = 17;

    function clusterMarkers(map, group, features, baseUrl) {
        const signature = map.getZoom() + '|' + features.map(function (f) {
            return JSON.stringify([f.geometry.coordinates, f.properties || {}]);
        }).join(';');
        if (group._clusterSignature === signature) return;
        group._clusterSignature = signature;
        group.clearLayers();
        const buckets = new Map();
        const zoom = map.getZoom();
        const cellSize = Math.max(54, 108 - zoom * 4);
        features.forEach(function (feature) {
            const coords = feature.geometry.coordinates;
            const latlng = [Number(coords[1]), Number(coords[0])];
            const pixel = map.latLngToLayerPoint(latlng);
            const key = Math.floor(pixel.x / cellSize) + ':' + Math.floor(pixel.y / cellSize);
            if (!buckets.has(key)) buckets.set(key, []);
            buckets.get(key).push({ feature: feature, latlng: latlng });
        });
        buckets.forEach(function (items) {
            if (items.length === 1) {
                const item = items[0];
                bindEventInfo(L.marker(item.latlng, { keyboard: true }), item.feature, baseUrl, map).addTo(group);
                return;
            }
            const lat = items.reduce((sum, item) => sum + item.latlng[0], 0) / items.length;
            const lng = items.reduce((sum, item) => sum + item.latlng[1], 0) / items.length;
            const bounds = L.latLngBounds(items.map(item => item.latlng));
            const spread = bounds.getNorthEast().distanceTo(bounds.getSouthWest());
            const marker = L.marker([lat, lng], { icon: clusterIcon(items.length), keyboard: true });

            if (spread < STACK_METERS || zoom >= LIST_ZOOM) {
                // Beberapa acara di titik yang sama: tampilkan semuanya dalam satu kartu daftar.
                bindHoverContent(marker, listCard(items.map(item => item.feature), baseUrl, map), map, -24);
            } else {
                marker.bindTooltip(items.length + ' event di sekitar titik ini')
                    .on('click', function () {
                        map.fitBounds(bounds.pad(0.25), { maxZoom: 18 });
                    });
            }
            marker.addTo(group);
        });
    }

    function drawHeatmap(map, canvas, features) {
        if (!canvas || !window.TixoraHeatmapCore) return;
        const locations=features.map(f=>({lat:Number(f.geometry.coordinates[1]),lng:Number(f.geometry.coordinates[0]),metrics:{events:1}}));
        try { return window.TixoraHeatmapCore.renderLeaflet(map,canvas,locations,'events',window.devicePixelRatio); }
        catch (_) { canvas.width=1;canvas.style.display='none';return null; }
    }

    function initSingleLocationMaps() {
        document.querySelectorAll('[data-spatial-location-map]').forEach(function (el) {
            const lat = Number(el.dataset.latitude), lng = Number(el.dataset.longitude);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;
            const map = makeMap(el, [lat, lng], 16);
            if (!map) return;
            const marker = L.marker([lat, lng]).addTo(map);
            if (el.dataset.title) {
                const tooltip = document.createElement('span');
                tooltip.textContent = el.dataset.title;
                marker.bindTooltip(tooltip);
            }
            // Detail page's location tab starts hidden; observe it so Leaflet recalculates after the tab is opened.
            if (window.ResizeObserver) new ResizeObserver(() => map.invalidateSize()).observe(el);
            setTimeout(() => map.invalidateSize(), 120);
        });
    }

    function initEventExplorerMap() {
        document.querySelectorAll('[data-spatial-events-map]').forEach(function (el) {
            const map = makeMap(el, DEFAULT_CENTER, 5);
            if (!map) return;
            const group = L.featureGroup().addTo(map);
            const scope = el.closest('[data-spatial-explorer]') || document;
            const countEl = scope.querySelector('[data-spatial-count]');
            const baseUrl = el.dataset.baseUrl || '';
            const endpoint = el.dataset.endpoint || (baseUrl + '/api/spatial/events');
            const search = el.dataset.search || '';
            const category = el.dataset.category || '';
            let activeFeatures = [];
            let loadHandle = null;
            let viewportSequence = 0;
            let viewportRequest = null;
            let radiusMode = false;
            let radiusRequest = false;
            let userMoved = false;
            scope.querySelectorAll('[data-spatial-events-status], [data-spatial-nearby-status]').forEach(el => { el.setAttribute('role','status'); el.setAttribute('aria-live','polite'); });
            const heatToggle = scope.querySelector('[data-spatial-heat-toggle]');
            let currentLocationMarker = null;
            const heatCanvas=heatToggle&&window.TixoraHeatmapCore ? window.TixoraHeatmapCore.createLeafletCanvas(map) : null;
            const markerToggle=scope.querySelector('[data-spatial-marker-toggle]');
            const legend=scope.querySelector('[data-spatial-heat-legend]');
            let heatFrame=0;let moving=false;
            function refreshHeat(){
                if(heatFrame)cancelAnimationFrame(heatFrame);
                heatFrame=requestAnimationFrame(()=>{
                    heatFrame=0;const enabled=!!(heatToggle&&heatToggle.checked);if(legend)legend.hidden=!enabled;
                    if(!heatCanvas){if(enabled&&legend)legend.querySelector('[data-spatial-heat-note]').textContent='Renderer belum tersedia.';return;}
                    if(!enabled||moving){heatCanvas.style.display='none';return;}
                    const result=drawHeatmap(map,heatCanvas,activeFeatures);
                    if(legend)legend.querySelector('[data-spatial-heat-note]').textContent=result&&result.groups?'Intensitas relatif terhadap hasil peta yang sedang dimuat, bukan jumlah peserta.':'Tidak ada bobot acara yang dapat divisualisasikan.';
                });
            }
            if(markerToggle)markerToggle.addEventListener('change',()=>{map.closePopup();if(markerToggle.checked)group.addTo(map);else map.removeLayer(group);});

            async function loadViewport() {
                if (radiusMode) return;
                if (viewportRequest) viewportRequest.abort();
                const controller = new AbortController();
                viewportRequest = controller;
                const sequence = ++viewportSequence;
                activeFeatures=[];clusterMarkers(map,group,activeFeatures,baseUrl);refreshHeat();
                const b = map.getBounds();
                const params = new URLSearchParams({
                    south: b.getSouth(), west: b.getWest(), north: b.getNorth(), east: b.getEast(),
                    search: search, category: category
                });
                try {
                    const response = await fetch(endpoint + '?' + params.toString(), { credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
                    const json = await response.json();
                    if (!response.ok || !json.success) throw new Error(json.message || 'Gagal mengambil lokasi event.');
                    if (sequence !== viewportSequence) return;
                    activeFeatures = pointFeatures(json.data);
                    clusterMarkers(map, group, activeFeatures, baseUrl);
                    const status = scope.querySelector('[data-spatial-events-status]');
                    if (countEl) countEl.textContent='';
                    if (status) status.textContent=activeFeatures.length+' acara publik pada hasil viewport (maks. 400); '+(activeFeatures.length>=400?'Batas tercapai, perbesar peta untuk hasil lebih rinci.':'');
                    refreshHeat();
                } catch (e) {
                    if (sequence !== viewportSequence) return;
                    activeFeatures = [];
                    clusterMarkers(map, group, activeFeatures, baseUrl);
                    refreshHeat();
                    const status = scope.querySelector('[data-spatial-events-status]');
                    if (countEl) countEl.textContent='';
                    if (status) status.textContent = e.message || 'Peta belum dapat dimuat. Coba lagi setelah beberapa saat.';
                }
            }
            map.on('dragstart', function () {
                userMoved = true;
                if (radiusMode && !radiusRequest) {
                    radiusMode = false;
                    if (currentLocationMarker) { map.removeLayer(currentLocationMarker); currentLocationMarker = null; }
                    const status = scope.querySelector('[data-spatial-nearby-status]');
                    const results = scope.querySelector('[data-spatial-nearby-results]');
                    if (status) status.textContent = 'Menampilkan area peta, bukan hasil radius.';
                    if (results) results.replaceChildren();
                }
            });
            map.on('moveend', function () {
                if (radiusMode) return;
                if (viewportRequest) viewportRequest.abort();
                ++viewportSequence; // invalidate in-flight response immediately
                activeFeatures=[];clusterMarkers(map,group,activeFeatures,baseUrl);refreshHeat();
                clearTimeout(loadHandle);
                loadHandle = setTimeout(loadViewport, 180);
            });
            // Tampilan awal: zoom ke semua acara (sesuai filter) agar peserta langsung melihat marker,
            // bukan peta seluruh Indonesia yang kosong.
            async function fitToAllEvents() {
                try {
                    const response = await fetch(endpoint + '?' + new URLSearchParams({ search: search, category: category }).toString(), { credentials: 'same-origin', cache: 'no-store' });
                    const json = await response.json();
                    if (!response.ok || !json.success) throw new Error(json.message || 'Gagal mengambil lokasi event.');
                    const all = pointFeatures(json.data);
                    if (countEl) {
                        countEl.textContent = all.length
                            ? all.length + ' acara dengan titik lokasi dimuat untuk tampilan awal (maks. 400; bukan total seluruh acara).'
                            : 'Belum ada acara dengan titik lokasi pada filter ini.';
                    }
                    if (all.length && !radiusMode && !userMoved) {
                        map.fitBounds(L.latLngBounds(all.map(function (f) {
                            return [Number(f.geometry.coordinates[1]), Number(f.geometry.coordinates[0])];
                        })).pad(0.2), { maxZoom: 13 });
                    }
                } catch (e) {
                    if (countEl) countEl.textContent = e.message || 'Peta belum dapat dimuat. Coba lagi setelah beberapa saat.';
                }
            }
            fitToAllEvents().then(loadViewport);
            window.addEventListener('focus', function () { clearTimeout(loadHandle); loadViewport(); });

            if(heatToggle)heatToggle.addEventListener('change',refreshHeat);
            map.on('movestart zoomstart',()=>{moving=true;if(heatCanvas)heatCanvas.style.display='none';});
            map.on('moveend',()=>{moving=false;refreshHeat();});map.on('zoomend resize',refreshHeat);

            const nearbyButton = scope.querySelector('[data-spatial-nearby-button]');
            const selectOriginButton = scope.querySelector('[data-spatial-select-origin]');
            const radiusSelect = scope.querySelector('[data-spatial-radius]');
            const nearbyStatus = scope.querySelector('[data-spatial-nearby-status]');
            const nearbyResults = scope.querySelector('[data-spatial-nearby-results]');
            let selectingOrigin = false;

            async function searchAround(latitude, longitude, sourceLabel) {
                if (radiusRequest) return;
                radiusRequest = true; radiusMode = true; userMoved = true;
                if (viewportRequest) viewportRequest.abort();
                ++viewportSequence; clearTimeout(loadHandle);
                if (nearbyButton) nearbyButton.disabled = true;
                if (selectOriginButton) selectOriginButton.disabled = true;
                activeFeatures=[];clusterMarkers(map,group,activeFeatures,baseUrl);refreshHeat();
                if (nearbyStatus) nearbyStatus.textContent = 'Mencari event dalam radius pilihan…';
                try {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                    const response = await fetch(baseUrl + '/api/spatial/nearby', {
                        method: 'POST', credentials: 'same-origin', cache: 'no-store',
                        headers: { 'Content-Type': 'application/json', ...(csrf ? { 'X-CSRF-Token': csrf } : {}) },
                        body: JSON.stringify({
                            latitude: latitude,
                            longitude: longitude,
                            radius_km: Number(radiusSelect ? radiusSelect.value : 5),
                            search: search,
                            category: category
                        })
                    });
                    const json = await response.json();
                    if (!response.ok || !json.success) throw new Error(json.message || 'Pencarian event terdekat gagal.');
                    activeFeatures = pointFeatures(json.data);
                    clusterMarkers(map, group, activeFeatures, baseUrl);
                    const origin = [latitude, longitude];
                    if (currentLocationMarker) map.removeLayer(currentLocationMarker);
                    const originTooltip = document.createElement('span');
                    originTooltip.textContent = sourceLabel;
                    currentLocationMarker = L.circleMarker(origin, { radius: 8, color: '#fff', weight: 3, fillColor: '#2764d8', fillOpacity: 1 }).addTo(map).bindTooltip(originTooltip);
                    if (activeFeatures.length) {
                        const bounds = L.latLngBounds([origin].concat(activeFeatures.map(f => [Number(f.geometry.coordinates[1]), Number(f.geometry.coordinates[0])]))) ;
                        map.fitBounds(bounds.pad(0.18), { maxZoom: 14 });
                    } else {
                        map.setView(origin, 13);
                    }
                    if (countEl) countEl.textContent='Peta memakai hasil pencarian radius.';
                    if (nearbyStatus) nearbyStatus.textContent = (json.data.count || 0) + ' event dimuat (maks. 100) dalam radius ' + json.data.radius_km + ' km. Titik referensi hanya digunakan untuk pencarian dan tidak disimpan.';
                    if (nearbyResults) renderNearbyResults(nearbyResults, activeFeatures, baseUrl);
                    refreshHeat();
                } catch (e) {
                    radiusMode = false;
                    if (currentLocationMarker) { map.removeLayer(currentLocationMarker); currentLocationMarker = null; }
                    if (nearbyResults) nearbyResults.replaceChildren();
                    if (nearbyStatus) nearbyStatus.textContent = e.message || 'Pencarian gagal.';
                    loadViewport();
                } finally {
                    radiusRequest = false;
                    if (nearbyButton) nearbyButton.disabled = false;
                    if (selectOriginButton) selectOriginButton.disabled = false;
                }
            }

            if (nearbyButton) nearbyButton.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    if (nearbyStatus) nearbyStatus.textContent = 'Browser tidak mendukung geolokasi. Gunakan tombol pilih titik pada peta.';
                    return;
                }
                nearbyButton.disabled = true;
                if (nearbyStatus) nearbyStatus.textContent = 'Meminta izin lokasi perangkat… Lokasi hanya digunakan untuk pencarian ini.';
                navigator.geolocation.getCurrentPosition(function (position) {
                    searchAround(position.coords.latitude, position.coords.longitude, 'Lokasi perangkat (hanya untuk pencarian)');
                }, function (error) {
                    const messages = { 1: 'Izin lokasi ditolak. Izinkan akses lokasi atau gunakan pilihan titik pada peta.', 2: 'Lokasi perangkat tidak tersedia.', 3: 'Permintaan lokasi melewati batas waktu.' };
                    if (nearbyStatus) nearbyStatus.textContent = messages[error.code] || 'Lokasi perangkat tidak dapat diakses.';
                    nearbyButton.disabled = false;
                }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
            });

            if (selectOriginButton) selectOriginButton.addEventListener('click', function () {
                selectingOrigin = true;
                map.getContainer().style.cursor = 'crosshair';
                if (nearbyStatus) nearbyStatus.textContent = 'Klik satu titik pada peta untuk menjadikannya lokasi referensi pencarian. Tidak perlu memberikan izin lokasi perangkat.';
            });
            map.on('click', function (event) {
                if (!selectingOrigin) return;
                selectingOrigin = false;
                map.getContainer().style.cursor = '';
                searchAround(event.latlng.lat, event.latlng.lng, 'Titik pilihan pada peta (hanya untuk pencarian)');
            });

            setTimeout(() => map.invalidateSize(), 120);
        });
    }

    function renderNearbyResults(container, features, baseUrl) {
        container.replaceChildren();
        if (!features.length) {
            const empty = document.createElement('p');
            empty.className = 'spatial-map-note';
            empty.textContent = 'Belum ada event dengan koordinat di dalam radius ini. Coba radius yang lebih luas.';
            container.appendChild(empty);
            return;
        }
        features.forEach(function (feature) {
            const p = feature.properties || {};
            const row = document.createElement('div');
            row.className = 'spatial-nearby-item';
            const content = document.createElement('div');
            const link = document.createElement('a');
            link.href = baseUrl + '/detail-acara?id=' + encodeURIComponent(String(p.id || ''));
            link.textContent = p.title || 'Event TIXORA';
            content.appendChild(link);
            const meta = document.createElement('div');
            meta.className = 'spatial-nearby-meta';
            meta.textContent = [p.venue, p.city, p.category].filter(Boolean).join(' · ');
            content.appendChild(meta);
            const distance = document.createElement('span');
            distance.className = 'spatial-distance';
            distance.textContent = formatDistance(Number(p.distance_m));
            row.append(content, distance);
            container.appendChild(row);
        });
    }

    function initAnalyticsMap() {
        document.querySelectorAll('[data-spatial-analytics-map]').forEach(function (el) {
            let dataEl = document.getElementById(el.dataset.geojsonId || 'spatial-analytics-data');
            let data = {};
            try { data = JSON.parse(dataEl ? dataEl.textContent : '{}'); } catch (_) { data = {}; }
            const features = pointFeatures(data);
            const map = makeMap(el, DEFAULT_CENTER, 5);
            if (!map) return;
            const group = L.featureGroup().addTo(map);
            clusterMarkers(map, group, features, el.dataset.baseUrl || '');
            const canvas=window.TixoraHeatmapCore?window.TixoraHeatmapCore.createLeafletCanvas(map):null;
            const toggle = document.querySelector('[data-spatial-analytics-heat]');
            function refreshHeat() {
                if (toggle && toggle.checked) drawHeatmap(map, canvas, features);
            }
            if (toggle) toggle.addEventListener('change', function () {
                if(canvas)canvas.style.display = toggle.checked ? 'block' : 'none';
                refreshHeat();
            });
            map.on('movestart zoomstart',()=>{if(canvas)canvas.style.display='none';});
            map.on('moveend resize', refreshHeat);
            map.on('zoomend', function () { clusterMarkers(map, group, features, el.dataset.baseUrl || ''); });
            if (features.length) {
                map.fitBounds(L.latLngBounds(features.map(f => [Number(f.geometry.coordinates[1]), Number(f.geometry.coordinates[0])])).pad(0.15), { maxZoom: 12 });
            }
            setTimeout(() => map.invalidateSize(), 120);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!window.L) {
            document.querySelectorAll('[data-spatial-map], [data-spatial-events-map], [data-spatial-picker]').forEach(function (el) {
                const holder = el.closest('[data-spatial-explorer]') || document;
                const status = el.querySelector('[data-spatial-status]') || holder.querySelector('[data-spatial-count]');
                if (status) status.textContent = 'Library peta tidak berhasil dimuat. Periksa koneksi jaringan/CDN.';
            });
            return;
        }
        initPickers();
        initSingleLocationMaps();
        initEventExplorerMap();
        initAnalyticsMap();
    });
})();