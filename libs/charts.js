;(function () {
    'use strict';
    var script = document.currentScript;
    var root = script && script.closest('.willow-history-root');
    if (!root || root.dataset.whInitialized === '1') return;
    root.dataset.whInitialized = '1';
    var find = function (s) { return root.querySelector(s); };
    var data;
    try { data = JSON.parse(find('.wh-data').textContent); } catch (e) { return; }
    var overlay = find('.wh-overlay'), svg = find('.wh-svg'), empty = find('.wh-empty');
    var title = find('.wh-title'), sub = find('.wh-sub'), foot = find('.wh-foot'), readout = find('.wh-readout');
    var scope = 'willow-chart:' + (root.dataset.whScope || 'default');
    var key = null, period = '7d', range = null, series = null, from = 0, to = 0;
    var plot = null, visible = [], marker = null, markerLine = null, pointers = new Map(), drag = null;
    var ns = 'http://www.w3.org/2000/svg';
    var clamp = function(n,a,b) { return Math.max(a,Math.min(b,n)); };
    function element(tag, attrs, value) {
        var node = document.createElementNS(ns,tag);
        Object.keys(attrs || {}).forEach(function(k){node.setAttribute(k,String(attrs[k]));});
        if (value !== undefined) node.textContent = value;
        svg.appendChild(node);
        return node;
    }
    function fmt(v, digits) { return Number(v).toLocaleString('de-AT',{maximumFractionDigits:digits,minimumFractionDigits:0}); }
    function date(t, span) {
        var options = span <= 36*3600 ? {hour:'2-digit',minute:'2-digit'} : span <= 8*86400 ? {day:'2-digit',month:'2-digit',hour:'2-digit'} : {day:'2-digit',month:'2-digit'};
        return new Date(t*1000).toLocaleString('de-AT',options);
    }
    function fullDate(t) { return new Date(t*1000).toLocaleString('de-AT',{day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'}); }
    function store() {
        try {
            if (key === null) sessionStorage.removeItem(scope);
            else sessionStorage.setItem(scope,JSON.stringify({key:key,period:period,from:from,to:to}));
        } catch(e) { /* Some client renderers disable storage. */ }
    }
    function updateControls() {
        root.querySelectorAll('[data-wh-period]').forEach(function(b){b.setAttribute('aria-pressed',String(b.dataset.whPeriod===period));});
        root.querySelectorAll('.wh-controls button').forEach(function(b){b.disabled=!range||!visible.length&&!(series&&series.entry&&Array.isArray(series.entry[range.data])&&series.entry[range.data].length);});
        if (range) {
            var span=to-from, full=range.to-range.from;
            find('[data-wh-action="out"]').disabled=span>=full-1;
            find('[data-wh-action="reset"]').disabled=span>=full-1;
            find('[data-wh-action="left"]').disabled=from<=range.from+1;
            find('[data-wh-action="right"]').disabled=to>=range.to-1;
            find('[data-wh-action="in"]').disabled=span<=minSpan()+1||!visible.length;
        }
    }
    function minSpan() { return range ? Math.min(range.to-range.from,Math.max(900,range.step*2)) : 900; }
    function setWindow(a,b,persist) {
        if (!range) return;
        var width=clamp(b-a,minSpan(),range.to-range.from);
        from=clamp(a,range.from,range.to-width); to=from+width;
        render(); if(persist!==false) store();
    }
    function choosePeriod(next,restore) {
        period=next;
        range=series&&series.ranges&&series.ranges[period]||null;
        if(range&&(!Number.isFinite(range.from)||!Number.isFinite(range.to)||range.to<=range.from)) range=null;
        if (range) {
            from=range.from;to=range.to;
            if(restore&&Number.isFinite(restore.from)&&Number.isFinite(restore.to)&&restore.to>restore.from&&restore.from>=range.from&&restore.to<=range.to) {
                from=restore.from;to=restore.to;
            }
        } else {from=to=0;}
        readout.textContent='';
        render();store();
    }
    function open(id,selected,restore) {
        if (!Object.prototype.hasOwnProperty.call(data,id)) return;
        key=id;series=data[id];
        title.textContent=series.name+' · '+series.label;
        overlay.hidden=false;
        choosePeriod(['24h','7d','30d','6m'].indexOf(selected)>=0?selected:'7d',restore);
    }
    function close() {
        overlay.hidden=true; key=null;series=null;range=null;plot=null;pointers.clear();drag=null;store();
    }
    function render() {
        if (!series || overlay.hidden) return;
        svg.replaceChildren();visible=[];marker=null;markerLine=null;plot=null;
        var entry=series.entry||{}, rows=range&&Array.isArray(entry[range.data])?entry[range.data]:[];
        if(range) visible=rows.filter(function(p){return Array.isArray(p)&&Number.isFinite(p[0])&&Number.isFinite(p[1])&&p[0]>=from&&p[0]<=to;});
        sub.textContent=(range?range.label:'Archiv')+' · '+series.unit;
        foot.textContent=series.at?'Archivstand: '+fullDate(series.at):'';
        if(series.threshold!==null) foot.textContent+=(foot.textContent?' · ':'')+'Warnschwelle '+fmt(series.threshold,0)+' %';
        if(entry.status&&entry.status!=='ok') foot.textContent+=(foot.textContent?' · ':'')+entry.status;
        if(!visible.length) {
            svg.hidden=true;empty.hidden=false;
            empty.textContent=entry.status&&entry.status!=='ok'?entry.status:'Keine Archivdaten im gewählten Zeitraum.';
            readout.textContent=''; updateControls(); return;
        }
        empty.hidden=true;svg.hidden=false;
        var w=Math.max(280,svg.clientWidth),h=Math.max(170,svg.clientHeight),l=47,r=w-12,t=13,b=h-30;
        svg.setAttribute('viewBox','0 0 '+w+' '+h);
        var vals=visible.map(function(p){return p[1];}),lo=Math.min.apply(null,vals),hi=Math.max.apply(null,vals);
        if(series.unit==='%'){lo=0;hi=100;}
        else if(series.unit==='lx'){lo=0;hi=Math.max(1,hi*1.07);}
        else {var pad=Math.max(0.5,(hi-lo)*.12);lo-=pad;hi+=pad;}
        var x=function(ts){return l+(ts-from)/(to-from)*(r-l);}, y=function(v){return b-(v-lo)/(hi-lo)*(b-t);};
        plot={w:w,h:h,l:l,r:r,t:t,b:b,x:x,y:y};
        for(var i=0;i<=4;i++){
            var val=lo+(hi-lo)*i/4, py=y(val);
            element('line',{x1:l,x2:r,y1:py,y2:py,stroke:'#35434b','stroke-width':1});
            element('text',{x:l-6,y:py+3,fill:'#aebcc4','font-size':10,'text-anchor':'end'},fmt(val,series.unit==='lx'?0:1));
        }
        var ticks=w<430?3:5;
        for(var j=0;j<ticks;j++){
            var ts=from+(to-from)*j/(ticks-1),px=x(ts);
            element('line',{x1:px,x2:px,y1:t,y2:b,stroke:'#35434b','stroke-opacity':'.55'});
            element('text',{x:px,y:b+17,fill:'#aebcc4','font-size':10,'text-anchor':j===0?'start':j===ticks-1?'end':'middle'},date(ts,to-from));
        }
        if(series.threshold!==null&&series.threshold>=lo&&series.threshold<=hi){
            element('line',{x1:l,x2:r,y1:y(series.threshold),y2:y(series.threshold),stroke:'#ffb36b','stroke-width':1.4,'stroke-dasharray':'5 4'});
        }
        // Break the line across missing aggregation buckets. A single measured bucket is a dot.
        var commands=[],prev=null;
        visible.forEach(function(p){
            var discontinuity=prev===null||p[0]-prev[0]>range.step*1.8;
            commands.push((discontinuity?'M':'L')+x(p[0]).toFixed(2)+' '+y(p[1]).toFixed(2));prev=p;
        });
        element('path',{d:commands.join(' '),fill:'none',stroke:series.color,'stroke-width':2.2,'stroke-linecap':'round','stroke-linejoin':'round'});
        visible.forEach(function(p,i){
            var isolated=(i===0||p[0]-visible[i-1][0]>range.step*1.8)&&(i===visible.length-1||visible[i+1][0]-p[0]>range.step*1.8);
            if(visible.length<35||isolated)element('circle',{cx:x(p[0]),cy:y(p[1]),r:isolated?3:2,fill:series.color});
        });
        markerLine=element('line',{x1:0,x2:0,y1:t,y2:b,stroke:'#e6edf2','stroke-opacity':'.65',visibility:'hidden'});
        marker=element('circle',{cx:0,cy:0,r:4,fill:series.color,stroke:'#e5e9ec','stroke-width':1.3,visibility:'hidden'});
        readout.textContent=visible.length+' Archivpunkte · '+fmt(Math.min.apply(null,vals),series.digits)+'–'+fmt(Math.max.apply(null,vals),series.digits)+' '+series.unit;
        updateControls();
    }
    function fraction(e) {
        if(!plot)return .5;
        var rect=svg.getBoundingClientRect();
        return clamp(((e.clientX-rect.left)*plot.w/Math.max(1,rect.width)-plot.l)/(plot.r-plot.l),0,1);
    }
    function tooltip(e) {
        if(!plot||!visible.length)return;
        var t=from+fraction(e)*(to-from),best=visible[0];
        visible.forEach(function(p){if(Math.abs(p[0]-t)<Math.abs(best[0]-t))best=p;});
        var px=plot.x(best[0]);markerLine.setAttribute('x1',px);markerLine.setAttribute('x2',px);markerLine.setAttribute('visibility','visible');
        marker.setAttribute('cx',px);marker.setAttribute('cy',plot.y(best[1]));marker.setAttribute('visibility','visible');
        readout.textContent=fullDate(best[0])+'  ·  '+fmt(best[1],series.digits)+' '+series.unit;
    }
    function zoom(factor,center){
        if(!range)return;
        var span=clamp((to-from)*factor,minSpan(),range.to-range.from),middle=from+(to-from)*center;
        setWindow(middle-span*center,middle+span*(1-center));
    }
    root.addEventListener('click',function(e){
        var button=e.target.closest('button');
        if(!button||!root.contains(button))return;
        if(button.dataset.whSeries){open(button.dataset.whSeries,'7d');return;}
        if(button.dataset.whPeriod){choosePeriod(button.dataset.whPeriod);return;}
        switch(button.dataset.whAction){
            case 'close':close();break;
            case 'in':zoom(.55,.5);break;
            case 'out':zoom(1.8,.5);break;
            case 'reset':if(range)setWindow(range.from,range.to);break;
            case 'left':if(range)setWindow(from-(to-from)*.55,to-(to-from)*.55);break;
            case 'right':if(range)setWindow(from+(to-from)*.55,to+(to-from)*.55);break;
        }
    });
    overlay.addEventListener('click',function(e){if(e.target===overlay)close();});
    root.addEventListener('keydown',function(e){if(e.key==='Escape'&&!overlay.hidden)close();});
    svg.addEventListener('wheel',function(e){if(!range||!plot)return;e.preventDefault();zoom(e.deltaY < 0 ? .75 : 1.35,fraction(e));},{passive:false});
    function rebase() {
        var p=Array.from(pointers.values());
        if(!p.length){drag=null;return;}
        drag={from:from,to:to,start:p[0].x,distance:p.length>1?Math.max(1,Math.abs(p[1].x-p[0].x)):0,
            center:p.length>1?(p[0].f+p[1].f)/2:p[0].f,moved:false};
    }
    svg.addEventListener('pointerdown',function(e){
        if(!plot)return;try{svg.setPointerCapture(e.pointerId);}catch(err){}
        pointers.set(e.pointerId,{x:e.clientX,f:fraction(e)});rebase();tooltip(e);
    });
    svg.addEventListener('pointermove',function(e){
        if(!plot)return;
        if(!pointers.has(e.pointerId)||!drag){tooltip(e);return;}
        pointers.set(e.pointerId,{x:e.clientX,f:fraction(e)});
        var p=Array.from(pointers.values()),span=drag.to-drag.from;
        if(p.length>1&&drag.distance){
            var dist=Math.max(1,Math.abs(p[1].x-p[0].x)),newSpan=clamp(span*drag.distance/dist,minSpan(),range.to-range.from);
            var anchor=drag.from+span*drag.center;
            setWindow(anchor-newSpan*drag.center,anchor+newSpan*(1-drag.center),false);drag.moved=true;
        }else if(p.length===1){
            var dx=p[0].x-drag.start;
            if(Math.abs(dx)>4||drag.moved){drag.moved=true;var shift=-dx*span/Math.max(1,svg.getBoundingClientRect().width*(plot.r-plot.l)/plot.w);setWindow(drag.from+shift,drag.to+shift,false);}
            else tooltip(e);
        }
    });
    function finish(e){if(!pointers.has(e.pointerId))return;var moved=drag&&drag.moved;pointers.delete(e.pointerId);if(!moved)tooltip(e);store();rebase();}
    svg.addEventListener('pointerup',finish);svg.addEventListener('pointercancel',finish);svg.addEventListener('lostpointercapture',finish);
    window.addEventListener('resize',function(){if(!overlay.hidden)render();});
    try{
        var saved=JSON.parse(sessionStorage.getItem(scope)||'null');
        if(saved&&saved.key&&Object.prototype.hasOwnProperty.call(data,saved.key))open(saved.key,saved.period,saved);
    }catch(e){}
})();