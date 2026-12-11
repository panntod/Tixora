"""Optional offline browser verification. Requires installed Python Playwright + Chromium.
Does not connect to any real DB, API, Leaflet CDN, or tile provider. Canvas uses actual Chromium;
Admin UI uses mock Leaflet & fixture API. Run from any directory; not a runtime dependency.
"""
from pathlib import Path
import os,re,subprocess,json
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[1]
core=(root/'assets/heatmap-analytics-core.js').read_text()
canvas=(root/'bin/test-heatmap-canvas.html').read_text().replace('<script src="../assets/heatmap-analytics-core.js"></script>', '<script>'+core+'</script>')
markup=subprocess.check_output(['php','-r','define("BASE_URL", "");define("PAGES_DIR",getcwd()."/pages/");require "pages/admin/_peta-admin.php";'],cwd=root,env={**os.environ,'TIXORA_ENV':'testing','APP_ENV':'testing','TIXORA_MAP_TILE_URL':'https://tile.openstreetmap.org/{z}/{x}/{y}.png','TIXORA_MAP_ATTRIBUTION':'© OpenStreetMap contributors'},text=True)
markup=re.sub(r'<script\b[^>]*\bsrc=[^>]*></script>','',markup,flags=re.S|re.I)
markup=re.sub(r'<link\b[^>]*>','',markup,flags=re.S|re.I)
fixture_php='''require 'api/helpers/SpatialAnalyticsHelper.php'; echo json_encode(SpatialAnalyticsHelper::fromRows([['id'=>'a','lat'=>-7.9,'lng'=>112.6,'participants'=>2,'occupied'=>3,'attendance'=>1,'capacity'=>10,'attendance_unverified'=>0,'title'=>'Fixture','venue'=>'Venue','city'=>'Malang','status'=>'TERBIT','category'=>'Seminar','organizer'=>'Owner','starts_at'=>'2026-12-10 09:00:00']]));'''
fixture=json.loads(subprocess.check_output(['php','-r',fixture_php],cwd=root,text=True))
empty=json.loads(subprocess.check_output(['php','-r',"require 'api/helpers/SpatialAnalyticsHelper.php'; echo json_encode(SpatialAnalyticsHelper::fromRows([]));"],cwd=root,text=True))
# Minimal test double for Leaflet's interface. Not a replacement for real Leaflet integration tests.
mock=r'''
window.testRequests=[];window.testMarkers=0;window.testHold=false;
const callbacks={};const panes={};const map={setView(){return this;},on(names,fn){names.split(' ').forEach(n=>(callbacks[n]??=[]).push(fn));return this;},once(){return this;},getZoom(){return 12;},getMaxZoom(){return 19;},getSize(){return {x:500,y:300};},getBounds(){return {contains(){return true;}};},getPane(n){return panes[n];},createPane(n){const el=document.createElement('div');document.querySelector('[data-admin-map]').append(el);panes[n]=el;return el;},latLngToLayerPoint(){return {x:200,y:120};},latLngToContainerPoint(){return {x:200,y:120};},containerPointToLayerPoint(){return {x:0,y:0};},fitBounds(){return this;},invalidateSize(){return this;},closePopup(){return this;}};
window.L={map:()=>map,tileLayer:()=>({addTo(){return this;}}),featureGroup:()=>({addTo(){return this;},clearLayers(){window.testMarkers=0;}}),marker:()=>({bindPopup(){return this;},addTo(){window.testMarkers++;return this;},on(){return this;}}),divIcon:v=>v,latLngBounds:()=>({pad(){return this;}})};
window.fetch=(url,opt)=>{const q=new URL(url,'https://example.invalid').searchParams;window.testRequests.push(q.toString());const data=q.get('search')==='none'||q.get('statuses')===''?EMPTY:FIXTURE;return new Promise(resolve=>setTimeout(()=>resolve({ok:true,json:async()=>({success:true,data})}),q.get('search')==='slow'?650:20));};
'''
mock='const FIXTURE='+json.dumps(fixture)+';const EMPTY='+json.dumps(empty)+';'+mock
with sync_playwright() as p:
    args=['--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--no-first-run','--disable-background-networking']
    executable=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium')
    browser=p.chromium.launch(executable_path=executable,headless=True,args=args,timeout=10000)
    page=browser.new_page(); page.set_content(canvas,timeout=10000)
    actual=page.locator('#result').inner_text(timeout=5000); assert actual=='PASS 6 Canvas checks',actual;print(actual)
    page=browser.new_page(); errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',lambda route:route.abort())
    page.set_content(markup+'<script>'+mock+'</script><script>'+core+'</script><script>'+(root/'assets/spatial-admin.js').read_text()+'</script>',timeout=10000)
    page.wait_for_function("document.querySelector('[data-admin-feedback]').textContent.includes('Seluruh 1 acara')")
    assert page.locator('[data-admin-metrics] .heatmap-metric').count()==9;print('PASS Admin summary from fixture API')
    page.locator('[data-admin-heat]').check();page.wait_for_function("!document.querySelector('[data-admin-legend]').hidden && document.querySelector('[data-admin-map] canvas').width>1")
    for mode,label in [('participants','Peserta terdaftar'),('occupancy','Keterisian kuota'),('attendance','Kehadiran terverifikasi'),('events','Kepadatan acara')]:
        page.locator('[data-admin-mode]').select_option(mode);page.wait_for_function("label=>document.querySelector('[data-admin-legend-title]').textContent===label",arg=label)
    print('PASS all four mode legends and rankings')
    page.locator('[data-admin-markers]').uncheck();page.wait_for_function('window.testMarkers===0');assert not page.locator('[data-admin-legend]').is_hidden()
    page.locator('[data-admin-markers]').check();page.wait_for_function('window.testMarkers===1');page.locator('[data-admin-heat]').uncheck();page.wait_for_function("document.querySelector('[data-admin-legend]').hidden");assert page.evaluate('window.testMarkers')==1;print('PASS independent layer toggles')
    page.locator('[data-admin-year]').fill('2026');page.locator('[data-admin-year]').dispatch_event('change');page.locator('[data-admin-filters] button[type=submit]').click();page.wait_for_function("window.testRequests.some(s=>s.includes('from=2026-01-01')&&s.includes('to=2026-12-31'))");print('PASS year filter server request')
    page.locator('[data-admin-search]').fill('slow');page.wait_for_timeout(350);page.locator('[data-admin-search]').fill('none');page.wait_for_function("document.querySelector('[data-admin-feedback]').textContent.includes('Tidak ada acara sesuai filter')");page.wait_for_timeout(750);assert page.locator('[data-admin-feedback]').inner_text().startswith('Tidak ada');assert page.locator('[data-admin-list] button').count()==0;print('PASS stale response cannot overwrite empty filter')
    page.locator('[data-admin-reset]').click();page.wait_for_function("document.querySelector('[data-admin-feedback]').textContent.includes('Seluruh 1 acara')");assert not errors,errors;print('PASS reset and no unhandled JS errors')
    browser.close()
