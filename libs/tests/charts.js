const fs=require('fs'),vm=require('vm'),assert=require('assert');
const code=fs.readFileSync(__dirname+'/../charts.js','utf8');
const now=1796468400;
const ranges={
 '24h':{from:now-86400,to:now,data:'quarter',step:900,label:'15-Minuten-Mittelwerte'},
 '7d':{from:now-604800,to:now,data:'hour',step:3600,label:'Stundenmittelwerte'},
 '30d':{from:now-30*86400,to:now,data:'day',step:86400,label:'Tagesmittelwerte'},
 '6m':{from:now-183*86400,to:now,data:'day',step:86400,label:'Tagesmittelwerte'}
};
const entry={status:'ok'};
for(const [k,step,n] of [['quarter',900,96],['hour',3600,168],['day',86400,183]])entry[k]=Array.from({length:n},(_,i)=>[now-(n-i)*step,35+15*Math.sin(i/9)]).filter((_,i)=>![7,8,9].includes(i));
const data={moisture:{name:'Monstera',label:'Bodenfeuchtigkeit',unit:'%',color:'#7db4df',digits:1,threshold:30,at:now,ranges,entry},missing:{name:'Ficus',label:'Batterie',unit:'%',color:'#a5c699',digits:0,threshold:20,at:0,ranges:{},entry:{status:'Archivierung nicht aktiv'}}};
const storage=new Map();
class N{
 constructor(tag,ds={}){this.tag=tag;this.dataset=ds;this.attrs={};this.events={};this.children=[];this.textContent='';this.hidden=false;this.disabled=false;this.clientWidth=700;this.clientHeight=300;}
 setAttribute(k,v){this.attrs[k]=String(v)}
 addEventListener(k,f){(this.events[k]??=[]).push(f)}
 emit(k,e={}){for(const f of this.events[k]||[])f(e)}
 replaceChildren(){this.children=[]}
 appendChild(n){this.children.push(n)}
 getBoundingClientRect(){return {left:0,top:0,width:this.clientWidth,height:this.clientHeight}}
 setPointerCapture(){}
 closest(k){return k==='button'&&this.tag==='button'?this:null}
}
function setup(){
 const root=new N('root',{whScope:'test'}), nodes={};
 for(const c of ['.wh-overlay','.wh-svg','.wh-empty','.wh-title','.wh-sub','.wh-foot','.wh-readout','.wh-data'])nodes[c]=new N(c);
 nodes['.wh-overlay'].hidden=true;nodes['.wh-data'].textContent=JSON.stringify(data);
 const actions={};for(const x of ['left','right','in','out','reset','close']){actions[x]=new N('button',{whAction:x});nodes['[data-wh-action="'+x+'"]']=actions[x];}
 const periods={};for(const x of Object.keys(ranges))periods[x]=new N('button',{whPeriod:x});
 root.querySelector=s=>nodes[s];root.querySelectorAll=s=>s==='[data-wh-period]'?Object.values(periods):Object.values(actions).filter(x=>x!==actions.close);root.contains=()=>true;
 const currentScript={closest:()=>root};
 const ctx={document:{currentScript,createElementNS:(ns,tag)=>new N(tag)},window:new N('window'),sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},console};
 vm.runInNewContext(code,ctx);
 const click=b=>root.emit('click',{target:b});
 return {root,nodes,actions,periods,click,svg:nodes['.wh-svg'],overlay:nodes['.wh-overlay'],open:id=>click(new N('button',{whSeries:id})),path:()=>nodes['.wh-svg'].children.find(p=>p.tag==='path')?.attrs.d};
}
let app=setup();
app.open('moisture');assert.equal(app.overlay.hidden,false);assert.equal(app.nodes['.wh-title'].textContent,'Monstera · Bodenfeuchtigkeit');
assert(app.svg.children.some(n=>n.attrs['stroke-dasharray']==='5 4'));
for(const k of Object.keys(ranges)){app.click(app.periods[k]);assert.equal(app.periods[k].attrs['aria-pressed'],'true');assert(app.path());}
app.click(app.periods['7d']);const original=app.path();app.click(app.actions.in);assert.notEqual(app.path(),original);app.click(app.actions.right);
const before=app.path();app=setup();assert(!app.overlay.hidden);assert.equal(app.path(),before);app.click(app.actions.reset);assert.equal(app.path(),original);
app.svg.emit('pointermove',{clientX:340,pointerId:999});assert(app.nodes['.wh-readout'].textContent.includes('%'));
app.svg.emit('wheel',{clientX:300,deltaY:-150,preventDefault(){}});assert.notEqual(app.path(),original);
app.click(app.actions.reset);
for(const [event,e] of [['pointerdown',{clientX:200,pointerId:1}],['pointerdown',{clientX:400,pointerId:2}],['pointermove',{clientX:480,pointerId:2}],['pointerup',{clientX:480,pointerId:2}],['pointerup',{clientX:200,pointerId:1}]])app.svg.emit(event,e);
assert.notEqual(app.path(),original);
app.click(app.actions.close);assert(app.overlay.hidden);app.open('missing');assert.equal(app.nodes['.wh-empty'].textContent,'Archivierung nicht aktiv');assert.equal(app.svg.hidden,true);
console.log('PASS actual JS with mock DOM: period selection, threshold, zoom, panning, tooltip, pinch, session restoration, empty archive');
