/* Independent renderer/algorithm; no global map initialization, no external dependency. */
(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.TixoraHeatmapCore = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';
    const MODES = ['events', 'participants', 'occupancy', 'attendance'];
    const COLORS = [[0, [37,99,235]], [.25,[22,163,74]], [.5,[250,204,21]], [.75,[249,115,22]], [1,[220,38,38]]];
    const clamp = n => Math.max(0, Math.min(1,n));
    function color(value) {
        const n=clamp(value);
        for(let i=1;i<COLORS.length;i++){
            const [b,bc]=COLORS[i], [a,ac]=COLORS[i-1];
            if(n<=b){const f=(n-a)/(b-a);return ac.map((v,j)=>Math.round(v+(bc[j]-v)*f));}
        }
        return COLORS[4][1].slice();
    }
    function radius(zoom) {return Math.max(32,Math.min(64,44+(Number.isFinite(zoom)?zoom-12:0)*2));}
    // A small CPU raster, accumulating a compact radial kernel. At most ~480k samples.
    // Relative to the maximum field in THIS viewport, not comparable across filters/zoom.
    function densityField(points,width,height,r,step=4) {
        if(!Number.isFinite(width)||!Number.isFinite(height)||width<=0||height<=0||!Number.isFinite(r)||r<=0)throw new RangeError('Ukuran raster tidak valid');
        if(!Number.isFinite(step)||step<1)throw new RangeError('Resolusi tidak valid');
        step=Math.max(step,Math.ceil(Math.sqrt(width*height/450000)));
        const w=Math.ceil(width/step),h=Math.ceil(height/step);
        if(w*h>500000)throw new RangeError('Raster terlalu besar');
        const field=new Float64Array(w*h);
        for(const p of points){
            if(!Number.isFinite(p.x)||!Number.isFinite(p.y)||!Number.isFinite(p.weight)||p.weight<=0)continue;
            const x0=Math.max(0,Math.floor((p.x-r)/step)),x1=Math.min(w-1,Math.ceil((p.x+r)/step));
            const y0=Math.max(0,Math.floor((p.y-r)/step)),y1=Math.min(h-1,Math.ceil((p.y+r)/step));
            for(let y=y0;y<=y1;y++)for(let x=x0;x<=x1;x++){
                const d2=((x*step+step/2-p.x)**2+(y*step+step/2-p.y)**2)/(r*r);
                if(d2<1)field[y*w+x]+=p.weight*(1-d2)**2;
            }
        }
        let max=0;for(const v of field)if(v>max)max=v;
        return {field,w,h,step,max};
    }
    function normalized(value,max){return max>0&&value>0?clamp(Math.log1p(value)/Math.log1p(max)):0;}
    function project(locations,mode,projection){
        if(!MODES.includes(mode))throw new RangeError('Indikator tidak valid');
        return locations.flatMap(g=>{
            const p=projection(g.lat,g.lng), m=g.metrics||{}, raw=m[mode];
            if(!p||!Number.isFinite(p.x)||!Number.isFinite(p.y)||typeof raw!=='number'||!Number.isFinite(raw)||raw<0)return [];
            return [{x:p.x,y:p.y,weight:raw,anomaly:(m.over_capacity_events||0)>0}];
        });
    }
    // Leaflet pane inside mapPane, below marker/popup and above tiles; align with container after pan/zoom.
    function createLeafletCanvas(map){
        const pane=map.getPane('tixoraHeatmap')||map.createPane('tixoraHeatmap');
        pane.style.zIndex='350';pane.style.pointerEvents='none';
        const canvas=pane.ownerDocument.createElement('canvas');
        canvas.style.cssText='position:absolute;left:0;top:0;pointer-events:none;display:none';
        canvas.setAttribute('aria-hidden','true');pane.appendChild(canvas);return canvas;
    }
    function renderLeaflet(map,canvas,locations,mode,dpr=1){
        const size=map.getSize();if(size.x<=0||size.y<=0)return {groups:0};
        const origin=map.containerPointToLayerPoint([0,0]);
        canvas.style.transform=`translate(${origin.x}px,${origin.y}px)`;
        canvas.style.display='block';
        return render(canvas,{locations,mode,width:size.x,height:size.y,zoom:map.getZoom(),dpr,
            projection:(lat,lng)=>map.latLngToContainerPoint([lat,lng])});
    }
    // Caller owns canvas lifecycle. Place in a noninteractive pane below markers and above tiles.
    function render(canvas,{locations,mode,width,height,zoom,projection,dpr=1}){
        if(!MODES.includes(mode))throw new RangeError('Indikator tidak valid');
        if(!Number.isFinite(width)||!Number.isFinite(height)||width<=0||height<=0||width*height>16000000)throw new RangeError('Ukuran canvas tidak valid');
        const ratio=Math.max(1,Math.min(2,Number(dpr)||1,Math.sqrt(16000000/(width*height))));
        canvas.width=Math.max(1,Math.floor(width*ratio));canvas.height=Math.max(1,Math.floor(height*ratio));
        canvas.style.width=width+'px';canvas.style.height=height+'px';
        const ctx=canvas.getContext('2d');if(!ctx)throw new Error('Canvas tidak tersedia');
        ctx.setTransform(ratio,0,0,ratio,0,0);ctx.clearRect(0,0,width,height);
        const margin=mode==='occupancy'?18:radius(zoom);
        const points=project(locations,mode,projection).filter(p=>p.x>=-margin&&p.x<=width+margin&&p.y>=-margin&&p.y<=height+margin);
        if(mode==='occupancy'){
            // Fixed scale, no addition of percentages. Draw groups in deterministic value order.
            // Individual points can visually overlap; exact-coordinate groups are weighted in PHP.
            for(const p of points.sort((a,b)=>Number(a.anomaly)-Number(b.anomaly)||a.weight-b.weight)){
                const c=color(p.weight/100);ctx.beginPath();ctx.arc(p.x,p.y,15,0,Math.PI*2);
                ctx.fillStyle=`rgba(${c.join(',')},0.72)`;ctx.fill();ctx.lineWidth=p.anomaly?3:1;
                ctx.strokeStyle=p.anomaly?'#111827':'#ffffff';ctx.stroke();
            }
            return {mode,groups:points.length,scale:'fixed',max:100};
        }
        const raster=densityField(points,width,height,radius(zoom));
        if(raster.max<=0)return {mode,groups:0,scale:'relative-viewport',max:0};
        const scratch=canvas.ownerDocument.createElement('canvas');scratch.width=raster.w;scratch.height=raster.h;
        const sc=scratch.getContext('2d');const image=sc.createImageData(raster.w,raster.h);
        for(let i=0;i<raster.field.length;i++){
            const v=raster.field[i];if(v<=0)continue;
            const t=normalized(v,raster.max),c=color(t);
            image.data.set([...c,Math.round(210*t)],i*4);
        }
        sc.putImageData(image,0,0);ctx.imageSmoothingEnabled=true;ctx.drawImage(scratch,0,0,width,height);
        return {mode,groups:points.filter(p=>p.weight>0).length,scale:'relative-viewport',max:raster.max};
    }
    return {MODES,color,radius,densityField,normalized,project,render,createLeafletCanvas,renderLeaflet};
});
