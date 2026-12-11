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
            const feedback=root.querySelector('[data-admin-feedback]');if(feedback)feedback.textContent='Peta belum tersedia. Muat ulang halaman.';
            if (summary) summary.textContent = 'Library peta tidak berhasil dimuat. Periksa koneksi jaringan/CDN.';
            return;
        }
        let data = { statuses: [], items: [] };
        try { data = JSON.parse(dataEl.textContent || '{}'); } catch (_) { /* data kosong */ }
        const statuses = Array.isArray(data.statuses) ? data.statuses : [];
        let items = [];
        let analytics = null;
        let request = null;
        let sequence = 0;
        const modes={events:"Kepadatan acara",participants:"Peserta terdaftar",occupancy:"Keterisian kuota",attendance:"Kehadiran terverifikasi"};
        const modeEl=root.querySelector("[data-admin-mode]");
        const mode=()=>modeEl.value;
        const markerToggle=root.querySelector("[data-admin-markers]");
        const feedback=root.querySelector("[data-admin-feedback]");
        const form=root.querySelector("[data-admin-filters]");
        const fmt=n=>Number(n).toLocaleString("id-ID",{maximumFractionDigits:1});
        const pct=n=>n==null?"N/A":fmt(n)+"%";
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

        const heatToggle = root.querySelector('[data-admin-heat]');
        const heatCanvas = window.TixoraHeatmapCore ? window.TixoraHeatmapCore.createLeafletCanvas(map) : document.createElement('canvas');

        // ---------- data & filter ----------
        let counts = {};

        function visible() {
            return items;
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
            root.appendChild(node('div', 'admin-card-meta', [String(it.date||'').slice(0,16).replace('T',' '), it.category].filter(Boolean).join(' · ')));
            if(it.metrics) root.appendChild(node('div','admin-card-meta','Peserta '+fmt(it.metrics.participants)+' · Kuota '+pct(it.metrics.occupancy)+' · Hadir '+fmt(it.metrics.attendance)));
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
                if(!items.includes(it))return;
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
            if(markerToggle.checked) buckets.forEach(function (bucket) {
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
            scheduleHeat();
        }

        // ---------- panel daftar ----------
        const listEl = root.querySelector('[data-admin-list]');

        function focusItem(it) {
            const target = L.latLng(it.lat, it.lng);
            const openIt = function () {
                if(!items.includes(it))return;
                const m = markerById.get(it.id);
                if (!m) { zoomToItem(it); return; }
                if (m._adminOpen) m._adminOpen(); else m.openPopup();
            };
            if (map.getZoom() >= 15 && map.getCenter().distanceTo(target) < 3) { openIt(); return; }
            map.once('moveend', function () { setTimeout(openIt, 80); });
            map.flyTo(target, Math.max(map.getZoom(), 15), { duration: 0.8 });
        }

        function renderList(list) {
            if (summary) {
                summary.textContent = list.length
                    ? 'Menampilkan ' + list.length + ' acara bertitik lokasi dari seluruh hasil filter.'
                    : (analytics && analytics.summary.events ? 'Hasil filter tidak memiliki koordinat valid.' : 'Belum ada acara dengan titik lokasi.');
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

        // ---------- server-side filtering ----------
        const chipsEl=root.querySelector('[data-admin-chips]');
        const searchEl=root.querySelector('[data-admin-search]');
        const yearEl=root.querySelector('[data-admin-year]');
        const chips=new Map();
        function fit(){if(items.length)map.fitBounds(L.latLngBounds(items.map(i=>[i.lat,i.lng])).pad(.2),{maxZoom:14});}
        statuses.forEach(s=>{
            const chip=node('button','admin-chip');chip.type='button';chip.setAttribute('aria-pressed','true');
            const dot=node('i','admin-dot');dot.style.background=s.color;
            const count=node('b',null,'—');chip.append(dot,node('span',null,s.label),count);chips.set(s.key,{chip,count});
            chip.addEventListener('click',()=>{if(active.has(s.key))active.delete(s.key);else active.add(s.key);chip.setAttribute('aria-pressed',String(active.has(s.key)));load(true);});chipsEl.appendChild(chip);
        });
        const setText=(sel,value)=>{const el=root.querySelector(sel);if(el)el.textContent=value;};
        function addRow(tbody,values){const tr=node('tr');values.forEach(v=>tr.appendChild(node('td',null,v)));tbody.appendChild(tr);}
        function renderAnalytics(){
            const metrics=root.querySelector('[data-admin-metrics]');metrics.replaceChildren();
            const ranks=root.querySelector('[data-admin-rank]');ranks.replaceChildren();const cities=root.querySelector('[data-admin-cities]');cities.replaceChildren();
            const noloc=root.querySelector('[data-admin-noloc]');noloc.hidden=true;root.querySelector('[data-admin-noloc-list]').replaceChildren();
            setText('[data-admin-rank-mode]',modes[mode()]);setText('[data-admin-diagnostics]','');
            chips.forEach(({count},key)=>count.textContent=analytics?fmt(counts[key]||0):'—');
            if(!analytics){setText('[data-admin-viewport]','');return;}
            const s=analytics.summary;
            [['Acara sesuai filter',s.events,'events'],['Koordinat valid',s.mapped_events],['Tanpa koordinat valid',s.unmapped_events],['Peserta terkonfirmasi',s.participants,'participants'],['Kursi terpakai',s.occupied],['Kapasitas diketahui',s.capacity],['Keterisian agregat',pct(s.occupancy),'occupancy'],['Kehadiran terverifikasi',s.attendance,'attendance'],['Kelompok koordinat',s.unique_coordinate_groups]].forEach(([name,value,key])=>{const b=node('div','heatmap-metric'+(key===mode()?' heatmap-metric-active':''));b.append(node('span',null,name),node('strong',null,typeof value==='number'?fmt(value):value));metrics.appendChild(b);});
            setText('[data-admin-diagnostics]','Partisipasi per acara, bukan individu unik lintas acara. Kuota tidak tersedia: '+fmt(s.capacity_unavailable)+' acara; melebihi kapasitas: '+fmt(s.over_capacity_events)+' acara; kehadiran historis tanpa audit cocok: '+fmt(s.attendance_unverified)+' (tidak dihitung sebagai hadir terverifikasi).');
            const compare=(a,b)=> (b.metrics[mode()]??-1)-(a.metrics[mode()]??-1) || a.label.localeCompare(b.label,'id');
            [...analytics.locations].sort(compare).slice(0,20).forEach(g=>{const m=g.metrics;addRow(ranks,[g.label+' ('+g.lat.toFixed(5)+', '+g.lng.toFixed(5)+')',fmt(m.events),fmt(m.participants),pct(m.occupancy)+(m.over_capacity_events?' ⚠':''),fmt(m.attendance)]);});
            if(!analytics.locations.length)addRow(ranks,['Tidak ada lokasi','—','—','—','—']);
            [...analytics.cities].sort(compare).slice(0,20).forEach(g=>{const m=g.metrics;addRow(cities,[g.label,fmt(m.events),fmt(m.mapped_events),fmt(m.participants),pct(m.occupancy),fmt(m.attendance)]);});
            if(!analytics.cities.length)addRow(cities,['Tidak ada data','—','—','—','—','—']);
            const pending=analytics.unmapped_pending||[];noloc.hidden=!pending.length;
            setText('[data-admin-noloc-title]',fmt(analytics.unmapped_pending_total)+' pengajuan tanpa koordinat valid (maks. 50 ditampilkan)');
            pending.slice(0,50).forEach(it=>{const li=node('li');const a=node('a',null,it.title);a.href=detailUrl(it.id);li.append(a,node('span','admin-noloc-meta',' · '+it.organizer+' · '+it.city));root.querySelector('[data-admin-noloc-list]').append(li);});
        }
        function clearData(){analytics=null;items=[];counts={};heatCanvas.style.display='none';heatCanvas.width=1;map.closePopup();renderAnalytics();render();}
        let applied=new URLSearchParams(new FormData(form));
        async function load(refit){
            clearTimeout(timer);
            if(request)request.abort();const controller=new AbortController();request=controller;const seq=++sequence;
            clearData();feedback.textContent='Memuat analitik…';
            const params=new URLSearchParams(applied);params.set('mode',mode());params.set('statuses',[...active].join(','));params.set('search',searchEl.value);
            try{const res=await fetch(baseUrl+'/api/spatial/admin-analytics?'+params.toString(),{credentials:'same-origin',cache:'no-store',signal:controller.signal});const json=await res.json();if(seq!==sequence)return;
                if(!res.ok||!json.success)throw new Error(json.message||'Analitik belum tersedia.');
                analytics=json.data;items=analytics.items;counts=analytics.status_counts;renderAnalytics();render();if(refit)fit();
                feedback.textContent=analytics.summary.events?('Seluruh '+fmt(analytics.summary.events)+' acara sesuai filter; maksimal 2.000 per permintaan.'):'Tidak ada acara sesuai filter. Gunakan Reset filter.';
            }catch(e){if(seq!==sequence||e.name==='AbortError')return;clearData();feedback.textContent=e.message||'Analitik belum dapat dimuat.';}
        }
        form.addEventListener('submit',e=>{e.preventDefault();applied=new URLSearchParams(new FormData(form));load(true);});
        yearEl.addEventListener('change',()=>{const v=yearEl.value;if(!v){form.elements.from.value='';form.elements.to.value='';}else if(yearEl.checkValidity()){form.elements.from.value=v+'-01-01';form.elements.to.value=v+'-12-31';}});
        ['from','to'].forEach(k=>form.elements[k].addEventListener('input',()=>{yearEl.value='';}));
        root.querySelector('[data-admin-reset]').addEventListener('click',()=>{form.reset();applied=new URLSearchParams(new FormData(form));searchEl.value='';statuses.forEach(s=>active.add(s.key));chips.forEach(({chip})=>chip.setAttribute('aria-pressed','true'));load(true);});
        let timer;searchEl.addEventListener('input',()=>{clearTimeout(timer);if(request)request.abort();++sequence;clearData();feedback.textContent='Menunggu pencarian…';timer=setTimeout(()=>load(true),300);});
        modeEl.addEventListener('change',()=>{renderAnalytics();scheduleHeat();});
        markerToggle.addEventListener('change',()=>{map.closePopup();render();});
        // ---------- heatmap ----------
        let frame=0;let moving=false;
        function scheduleHeat(){if(frame)cancelAnimationFrame(frame);frame=requestAnimationFrame(drawHeat);}
        function drawHeat(){
            frame=0;const legend=root.querySelector('[data-admin-legend]');legend.hidden=!heatToggle.checked;heatCanvas.style.display=heatToggle.checked?'block':'none';
            const b=map.getBounds();const inView=items.filter(i=>b.contains([i.lat,i.lng]));
            const v=inView.reduce((a,i)=>{const m=i.metrics;a.p+=m.participants;a.h+=m.attendance;a.o+=m.occupancy_seats;a.c+=m.capacity;return a;},{p:0,h:0,o:0,c:0});
            setText('[data-admin-viewport]',analytics?'Viewport: '+fmt(inView.length)+' acara · '+fmt(v.p)+' partisipasi · '+pct(v.c>0?100*v.o/v.c:null)+' keterisian · '+fmt(v.h)+' hadir terverifikasi. Ringkasan di atas mencakup seluruh hasil filter.':'');
            if(!heatToggle.checked||moving){heatCanvas.style.display='none';return;}
            const size=map.getSize();if(size.x<1||size.y<1)return;
            setText('[data-admin-legend-title]',modes[mode()]);setText('[data-admin-scale]',mode()==='occupancy'?'0% · 25% · 50% · 75% · 100%':'Rendah · Sedang · Tinggi');
            let note=mode()==='occupancy'?'Skala tetap. Bingkai gelap: ada acara >100% dalam kelompok. N/A tidak digambar; titik berdekatan dapat bertumpuk, perbesar untuk membedakan.':'Intensitas logaritmik relatif terhadap viewport; warna antarpeta tidak langsung sebanding.';
            try{const result=window.TixoraHeatmapCore.renderLeaflet(map,heatCanvas,analytics?analytics.locations:[],mode(),window.devicePixelRatio);if(!result.groups)note+=' Tidak ada bobot yang dapat divisualisasikan.';else if(mode()!=='occupancy'&&inView.length===1)note+=' Satu acara dalam viewport; warna maksimum bukan bukti keramaian absolut.';}
            catch(e){heatCanvas.width=1;heatCanvas.height=1;note+=' Renderer tidak tersedia.';}
            setText('[data-admin-legend-note]',note);
        }
        heatToggle.addEventListener('change',scheduleHeat);
        map.on('movestart zoomstart',()=>{moving=true;heatCanvas.style.display='none';});
        map.on('moveend',()=>{moving=false;render();});map.on('zoomend resize',scheduleHeat);
        window.addEventListener('focus',()=>load(false));
        if(window.ResizeObserver)new ResizeObserver(()=>map.invalidateSize()).observe(mapEl);
        load(true);setTimeout(()=>map.invalidateSize(),120);
    }
    document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-spatial-admin]').forEach(init));
})();
