(function () {
    'use strict';

    const DEFAULT_CENTER = [-7.9666, 112.6326]; // Initial map viewport only; not an event location.
    const DEFAULT_TILE = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    const DEFAULT_ATTRIBUTION = '© OpenStreetMap contributors';

    function mapOptions(el) {
        return {
            tileUrl: el.dataset.tileUrl || DEFAULT_TILE,
            attribution: el.dataset.tileAttribution || DEFAULT_ATTRIBUTION
        };
    }

    function makeMap(el, center, zoom) {
        if (!window.L || !el || el.dataset.mapReady === '1') return null;
        el.dataset.mapReady = '1';
        const map = L.map(el, { scrollWheelZoom: false }).setView(center || DEFAULT_CENTER, zoom || 5);
        const cfg = mapOptions(el);
        L.tileLayer(cfg.tileUrl, {
            maxZoom: 19,
            attribution: cfg.attribution
        }).addTo(map);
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
            const map = makeMap(mapEl, lat !== null && lng !== null ? [lat, lng] : DEFAULT_CENTER, lat !== null && lng !== null ? 16 : 12);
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
                        if (la !== null && lo !== null) map.setView([la, lo], Math.max(map.getZoom(), 15));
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
                    geocodeButton.addEventListener('click', async function () {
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
                                    status.textContent = 'Titik hasil pencarian dipilih. Pastikan marker tepat pada gedung/venue sebelum menyimpan.';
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

    function formatDistance(meters) {
        if (!Number.isFinite(meters)) return '';
        return meters < 1000 ? Math.round(meters) + ' m' : (meters / 1000).toFixed(1).replace('.', ',') + ' km';
    }

    function pointFeatures(data) {
        return data && Array.isArray(data.features) ? data.features.filter(function (f) {
            return f && f.geometry && f.geometry.type === 'Point' && Array.isArray(f.geometry.coordinates)
                && Number.isFinite(Number(f.geometry.coordinates[0])) && Number.isFinite(Number(f.geometry.coordinates[1]));
        }) : [];
    }

    function clusterMarkers(map, group, features, baseUrl) {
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
                L.marker(item.latlng).bindPopup(safePopup(item.feature, baseUrl)).addTo(group);
                return;
            }
            const lat = items.reduce((sum, item) => sum + item.latlng[0], 0) / items.length;
            const lng = items.reduce((sum, item) => sum + item.latlng[1], 0) / items.length;
            const icon = L.divIcon({
                className: '',
                html: '<span class="spatial-cluster-icon">' + items.length + '</span>',
                iconSize: [36, 36],
                iconAnchor: [18, 18]
            });
            L.marker([lat, lng], { icon: icon, keyboard: true })
                .bindTooltip(items.length + ' event di sekitar titik ini')
                .on('click', function () {
                    const bounds = L.latLngBounds(items.map(item => item.latlng));
                    map.fitBounds(bounds.pad(0.25), { maxZoom: 17 });
                }).addTo(group);
        });
    }

    function drawHeatmap(map, canvas, features) {
        if (!canvas) return;
        const size = map.getSize();
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        canvas.width = Math.max(1, Math.floor(size.x * ratio));
        canvas.height = Math.max(1, Math.floor(size.y * ratio));
        canvas.style.width = size.x + 'px';
        canvas.style.height = size.y + 'px';
        const ctx = canvas.getContext('2d');
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, size.x, size.y);
        const radius = 34;
        features.forEach(function (feature) {
            const xy = feature.geometry.coordinates;
            const point = map.latLngToContainerPoint([Number(xy[1]), Number(xy[0])]);
            if (point.x < -radius || point.y < -radius || point.x > size.x + radius || point.y > size.y + radius) return;
            const gradient = ctx.createRadialGradient(point.x, point.y, 2, point.x, point.y, radius);
            gradient.addColorStop(0, 'rgba(215, 55, 48, 0.28)');
            gradient.addColorStop(0.45, 'rgba(242, 135, 52, 0.16)');
            gradient.addColorStop(1, 'rgba(255, 190, 90, 0)');
            ctx.fillStyle = gradient;
            ctx.fillRect(point.x - radius, point.y - radius, radius * 2, radius * 2);
        });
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
            const baseUrl = el.dataset.baseUrl || '';
            const endpoint = el.dataset.endpoint || (baseUrl + '/api/spatial/events');
            const search = el.dataset.search || '';
            const category = el.dataset.category || '';
            let activeFeatures = [];
            let loadHandle = null;
            let currentLocationMarker = null;
            const heatCanvas = document.createElement('canvas');
            heatCanvas.className = 'spatial-heat-canvas';
            heatCanvas.style.cssText = 'position:absolute;inset:0;z-index:350;pointer-events:none;display:none';
            el.appendChild(heatCanvas);

            async function loadViewport() {
                const b = map.getBounds();
                const params = new URLSearchParams({
                    south: b.getSouth(), west: b.getWest(), north: b.getNorth(), east: b.getEast(),
                    search: search, category: category
                });
                try {
                    const response = await fetch(endpoint + '?' + params.toString(), { credentials: 'same-origin' });
                    const json = await response.json();
                    if (!response.ok || !json.success) throw new Error(json.message || 'Gagal mengambil lokasi event.');
                    activeFeatures = pointFeatures(json.data);
                    clusterMarkers(map, group, activeFeatures, baseUrl);
                } catch (e) {
                    const status = document.querySelector('[data-spatial-events-status]');
                    if (status) status.textContent = e.message || 'Peta belum dapat dimuat. Coba lagi setelah beberapa saat.';
                }
            }
            map.on('moveend', function () {
                clearTimeout(loadHandle);
                loadHandle = setTimeout(loadViewport, 180);
            });
            loadViewport();

            const heatToggle = document.querySelector('[data-spatial-heat-toggle]');
            if (heatToggle) heatToggle.addEventListener('change', function () {
                heatCanvas.style.display = heatToggle.checked ? 'block' : 'none';
                if (heatToggle.checked) drawHeatmap(map, heatCanvas, activeFeatures);
            });
            map.on('moveend zoomend resize', function () {
                if (heatToggle && heatToggle.checked) drawHeatmap(map, heatCanvas, activeFeatures);
            });

            const nearbyButton = document.querySelector('[data-spatial-nearby-button]');
            const selectOriginButton = document.querySelector('[data-spatial-select-origin]');
            const radiusSelect = document.querySelector('[data-spatial-radius]');
            const nearbyStatus = document.querySelector('[data-spatial-nearby-status]');
            const nearbyResults = document.querySelector('[data-spatial-nearby-results]');
            let selectingOrigin = false;

            async function searchAround(latitude, longitude, sourceLabel) {
                if (nearbyButton) nearbyButton.disabled = true;
                if (selectOriginButton) selectOriginButton.disabled = true;
                if (nearbyStatus) nearbyStatus.textContent = 'Mencari event dalam radius pilihan…';
                try {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                    const response = await fetch(baseUrl + '/api/spatial/nearby', {
                        method: 'POST', credentials: 'same-origin',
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
                    if (nearbyStatus) nearbyStatus.textContent = (json.data.count || 0) + ' event ditemukan dalam radius ' + json.data.radius_km + ' km. Titik referensi hanya digunakan untuk pencarian dan tidak disimpan.';
                    if (nearbyResults) renderNearbyResults(nearbyResults, activeFeatures, baseUrl);
                    if (heatToggle && heatToggle.checked) drawHeatmap(map, heatCanvas, activeFeatures);
                } catch (e) {
                    if (nearbyStatus) nearbyStatus.textContent = e.message || 'Pencarian gagal.';
                } finally {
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
            const canvas = document.createElement('canvas');
            canvas.style.cssText = 'position:absolute;inset:0;z-index:350;pointer-events:none;display:none';
            el.appendChild(canvas);
            const toggle = document.querySelector('[data-spatial-analytics-heat]');
            function refreshHeat() {
                if (toggle && toggle.checked) drawHeatmap(map, canvas, features);
            }
            if (toggle) toggle.addEventListener('change', function () {
                canvas.style.display = toggle.checked ? 'block' : 'none';
                refreshHeat();
            });
            map.on('moveend zoomend resize', refreshHeat);
            if (features.length) {
                map.fitBounds(L.latLngBounds(features.map(f => [Number(f.geometry.coordinates[1]), Number(f.geometry.coordinates[0])])).pad(0.15), { maxZoom: 12 });
            }
            setTimeout(() => map.invalidateSize(), 120);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!window.L) {
            document.querySelectorAll('[data-spatial-map], [data-spatial-events-map], [data-spatial-picker]').forEach(function (el) {
                const status = el.querySelector('[data-spatial-status]') || document.querySelector('[data-spatial-events-status]');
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
