(() => {
'use strict';
const {episode,voices,base}=window.cartoonState;
const $=selector=>document.querySelector(selector);
const root=$('#toon');
const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const pad=n=>String(n).padStart(2,'0');
const time=n=>pad(Math.floor(n/60))+':'+pad(n%60);
const num=i=>pad(i+1);
const btn=(text,action,id='',cls='')=>`<button type="button" data-do="${action}" data-id="${escape(id)}" class="${cls}">${escape(text)}</button>`;
const opts=(items,value)=>Object.entries(items).map(([k,v])=>`<option value="${escape(k)}" ${String(value)===k?'selected':''}>${escape(v)}</option>`).join('');
const field=(obj,key,label,rows=0,extra='',group='scene',index=0)=> {
    const attrs=`data-group="${group}" data-index="${index}" data-field="${key}" ${extra}`;
    return `<label>${label}${rows?`<textarea rows="${rows}" ${attrs}>${escape(obj[key])}</textarea>`:`<input ${attrs} value="${escape(obj[key])}">`}</label>`;
};
const select=(label,key,items,value)=>`<label>${label}<select data-field="${key}">${opts(items,value)}</select></label>`;
const url=episode?base+'/'+episode.id:'';
const project=episode?'/local-studio/'+episode.project_id:'';
const src=(id,small=false)=>project+'/asset/'+Number(id)+(small?'/thumbnail':'');
const result=id=>'/voice-studio/result/'+Number(id);
let b=episode?.board, rev=episode?.revision, media={jobs:{},images:[],runs:{}}, active=0;
let tab=b?.scenes.length?'Storyboard':'Episode & art', dirty=false,busy=false,model='minimax_h3_image',models=[], draft=null;
const panel=$('#ct-panel');
const tabs=['Scene editor','Episode & art','Read through','Cast & sets','Storyboard','Watch'];
const start=i=>b.scenes.slice(0,i).reduce((n,s)=>n+Number(s.seconds),0);
const img=o=>o.asset||media.images.find(a=>a.generation_id && a.generation_id===o.run)?.id;
const ready=id=>media.jobs[id]?.status==='completed';
const videos=()=>b.scenes.map((s,i)=>({...s,i})).filter(s=>ready(s.video));
const report=msg=>{const el=$('#ct-alert');if(el){el.textContent=msg;el.hidden=!msg}};
const blank=()=>({title:'New scene',location:'',seconds:10,frame:'',script:'',dialogue:'',pause:.5,effect:'none',voice:'Aiden',refs:[],cast:b.cast.map((c,i)=>img(c)?i:null).filter(i=>i!==null).slice(0,4)});
const effects={none:'No effects',room:'Room tone',ceiling_on:'Ceiling fan · start',desk_on:'Desk fan · start',both:'Both fans running',desk_off:'Desk fan · coast down',ceiling_off:'Ceiling fan · coast down'};
function changed(){dirty=true;$('#ct-saved').textContent='Unsaved edits'}
function picture(o,portrait=false){
    const id=img(o), run=media.runs[o.run];
    return `<button class="picture ${portrait?'portrait':''}" data-do="${id?'zoom':'noop'}" data-id="${id||active}">${id?`<img loading="lazy" alt="${escape(o.title||o.name)}" src="${src(id,true)}">`:escape(run?.error||run?.status||'No artwork yet')}</button>`;
}
function artTools(o,i,kind){
    return `<div class="stack"><div class="fields"><label>Local image model<select data-model>${opts({minimax_h3_image:'MiniMax H3',moss:'MOSS',ideogram:'Ideogram'},model)}</select></label>
    <label>Use project image<select data-use="${kind}" data-index="${i}"><option value="">Select artwork</option>${opts(Object.fromEntries(media.images.map(a=>[a.id,'#'+a.id+' '+a.name])),img(o))}</select></label></div>
    <label>Upload artwork<input type="file" data-upload="${kind}" data-index="${i}" accept="image/png,image/jpeg,image/webp"></label>
    <div class="ct-row">${btn('Generate artwork',kind,i,'primary')}${img(o)?btn('Enlarge','zoom',img(o)):''}</div></div>`;
}
function board(){
    return `<div class="ct-line"><h2>Storyboard</h2><div class="ct-row">${btn('Print boards','print')}${btn('＋ Scene','add','','primary')}</div></div>
    <p class="ct-muted">One opening frame per scene. Click a picture to enlarge it.</p><div class="boards">${b.scenes.map((s,i)=>`<article class="board">
    <div class="ct-line"><h3>${num(i)} · ${escape(s.title)}</h3><small>${time(start(i))}</small></div>
    ${picture(s)}<p>${escape(s.frame||s.script||s.location||'Plan the opening shot.')}</p>
    <div class="ct-row">${btn('Edit scene →','edit',i)}${ready(s.video)?btn('▶ '+s.seconds+'s','play',i,'primary'):`<small>${escape(media.jobs[s.video]?.status||(ready(s.track)?'Voice ready':media.jobs[s.track]?.status)||'Draft')} · ${s.seconds}s</small>`}</div></article>`).join('')}</div>`;
}
function editor(){
    const s=b.scenes[active];
    if(!s)return btn('＋ Add first scene','add');
    const job=media.jobs[s.video],track=media.jobs[s.track];
    const refs=(list,items)=>items.map(([id,name,image])=>`<label><img alt="" src="${src(image,true)}"><input type="checkbox" data-ref="${list}" value="${id}" ${s[list].includes(id)?'checked':''}> ${escape(name)}</label>`).join('');
    return `<div class="two"><div class="stack"><article class="stack">
    <div class="ct-line"><span class="eyebrow">Scene ${num(active)}　${time(start(active))} – ${time(start(active+1))}</span><div class="ct-row">${active?btn('↑ Earlier','move',-1):''}${active<b.scenes.length-1?btn('↓ Later','move',1):''}</div></div>
    ${field(s,'title','Scene title')}<div class="fields">${field(s,'location','Setting')}${field(s,'seconds','Duration · seconds',0,'type="number" min="5" max="15"')}</div>
    ${field(s,'script','Action & camera direction',6)}
    <div class="ct-line">${btn('＋ Scene','add')}${btn('Remove scene','remove')}</div></article>
    <article class="stack"><div class="ct-line"><h2>Dialogue & sound</h2><a class="ct-btn" href="/voice-studio" target="_blank">Voice Studio ↗</a></div>
    ${field(s,'dialogue','Dialogue',3,'maxlength="350"')}<div class="fields">${select('Speaker','voice',voices,s.voice)}${field(s,'pause','Start delay · seconds',0,'type="number" min="0" max="14" step="0.05"')}</div>
    ${select('Sound in final video','effect',effects,s.effect)}
    <div class="ct-row">${btn('Generate voice','speech',active)}<small>${escape(track?.error||track?.status)}</small></div>
    ${ready(s.track)?`<audio controls preload="none" src="${result(s.track)}"></audio>`:''}</article>
    <article class="stack"><div class="ct-line"><h2>Scene video</h2>${btn('Render H3 video','video',active,'primary')}</div>
    <small>${escape(job?.error||job?.status||'Uses the selected frame, references and generated dialogue. Render again after editing.')}</small>
    ${ready(s.video)?`<video controls playsinline preload="metadata" src="${result(s.video)}"></video><a class="ct-btn" href="${result(s.video)}?download=1">Download this scene</a>`:''}</article>
    <div class="ct-line">${active?btn('← Previous','edit',active-1):''}${active<b.scenes.length-1?btn('Next scene →','edit',active+1):''}</div></div>
    <div class="stack"><article class="stack"><div class="ct-line"><h2>Scene artwork</h2>${btn('All scenes','tab','Storyboard')}</div>${picture(s)}${field(s,'frame','Opening frame prompt',4)}${artTools(s,active,'frame')}</article>
    <article class="stack"><div class="ct-line"><h3>Recurring cast & sets</h3>${btn('Manage','tab','Cast & sets')}</div>
    <small>Choose up to four references in total. These guide both the frame and the video.</small>
    <div class="faces">${refs('cast',b.cast.map((c,i)=>[i,c.name,img(c)]).filter(a=>a[2]))}</div>
    <details><summary>Extra image references · ${s.refs.length}</summary><div class="faces">${refs('refs',media.images.map(a=>[a.id,'#'+a.id,a.id]))}</div></details>
    <label>Add reference<input type="file" data-upload="ref" data-index="${active}" accept="image/png,image/jpeg,image/webp"></label></article></div></div>`;
}
function cast(){
    return `<div class="ct-line"><h2>Cast & sets</h2>${btn('＋ Add reference','character','','primary')}</div><p>Give each character, place or prop a reference image. Select it in any scene to keep the look consistent.</p>
    <div class="boards">${b.cast.map((c,i)=>`<article class="stack">${picture(c,true)}${field(c,'name','Name',0,'','cast',i)}${field(c,'description','Appearance & continuity',5,'','cast',i)}${artTools(c,i,'cast')}${btn('Remove reference','uncast',i)}</article>`).join('')}</div>`;
}
function setup(){
    const prop=(k,l,r)=>field(b,k,l,r,'','episode');
    return `<div class="two"><article class="stack"><h2>Episode & art</h2>${prop('title','Title',0)}${prop('brief','Story idea',6)}${prop('style','Art direction',4)}
    <div class="ct-row">${btn('＋ Write a scene','add')}${btn('Create the cast','tab','Cast & sets')}<a class="ct-btn" href="/local-studio" target="_blank">Local Studio ↗</a></div></article>
    <article class="stack"><h2>Story writer</h2><small>OpenRouter receives the title, idea, art direction and cast descriptions. All media is generated locally.</small>
    ${models.length?`<label>OpenRouter model<select id="ct-model">${opts(Object.fromEntries(models.map(m=>[m.id,m.name])),null)}</select></label><label>Scenes<input id="ct-count" type="number" value="6" min="1" max="20"></label>${btn('Draft story','draft','','primary')}`:btn('Load OpenRouter models','models')}
    ${draft?`<h3>Story preview</h3>${draft.map(s=>`<p><strong>${escape(s.title)}</strong><br>${escape(s.script)}<br>${escape(s.dialogue)}</p>`).join('')}${btn('Append scenes','append','','primary')}`:''}</article></div>`;
}
function watch(){
    const clips=videos();
    const chosen=clips.find(s=>s.i===active)||clips[0];
    if(chosen)active=chosen.i;
    return `<div class="two"><article class="stack"><div class="ct-line"><h2>${escape(chosen?.title||'Episode preview')}</h2><span class="tag">${clips.length} / ${b.scenes.length} ready</span></div>
    ${chosen?`<video id="ct-player" controls playsinline src="${result(chosen.video)}"></video><p>${escape(chosen.dialogue)}</p>`:'<p>Render a scene to begin watching.</p>'}
    <small>Ready scenes play in order. Download the complete film when all scenes finish.</small></article>
    <article class="stack toc"><h3>Table of contents</h3>${b.scenes.map((s,i)=>`<button data-do="${ready(s.video)?'play':'edit'}" class="${chosen?.i===i?'active':''}" data-id="${i}"><span>${num(i)}　${escape(s.title)}</span><small>${ready(s.video)?time(start(i)):'Edit'}</small></button>`).join('')}</article></div>`;
}
function read(){
    return `<div class="stack"><div class="ct-line"><h2>Read through</h2>${btn('Print script','print')}</div>${b.scenes.map((s,i)=>`<article><div class="ct-line"><h3>${num(i)} · ${escape(s.title)}</h3>${btn(time(start(i))+' · Edit','edit',i)}</div><small>${escape(s.location)}</small><p>${escape(s.script)}</p><strong>${escape(voices[s.voice])}</strong><p>${escape(s.dialogue)}</p>${ready(s.track)?`<audio controls preload="none" src="${result(s.track)}"></audio>`:''}</article>`).join('')}</div>`;
}
function draw(){
    $('#ct-title').textContent=b.title;
    $('#ct-time').textContent=time(start(b.scenes.length))+' · '+videos().length+'/'+b.scenes.length+' rendered';
    $('#ct-nav').innerHTML=tabs.map(t=>btn(t,'tab',t,t===tab?'active':'')).join('');
    $('#ct-contents').innerHTML=`<p class="eyebrow">Scenes · ${b.scenes.length}</p>`+b.scenes.map((s,i)=>`<button data-do="edit" data-id="${i}" class="${active===i&&tab==='Scene editor'?'current':''}"><small>${num(i)}</small>${escape(s.title)}<time>${time(start(i))}</time></button>`).join('')+btn('＋ Add scene','add');
    panel.innerHTML=({'Storyboard':board,'Scene editor':editor,'Cast & sets':cast,'Read through':read,'Watch':watch,'Episode & art':setup})[tab]();
    const video=$('#ct-player');
    if(video)video.onended=()=>{const next=videos().find(s=>s.i>active);if(next)play(next.i)};
}
function play(i){
    active=i;tab='Watch';draw();
    $('#ct-player')?.play().catch(()=>report('Press play to continue.'));
}
async function api(path,method='GET',body){
    const headers={'Accept':'application/json','X-CSRF-TOKEN':$('meta[name=csrf-token]').content};
    if(body && !(body instanceof FormData)){headers['Content-Type']='application/json';body=JSON.stringify(body)}
    const response=await fetch(path,{method,headers,body});
    const value=await response.json().catch(()=>null);
    if(!response.ok||!value)throw Error(value?.message||'Request failed. Check your sign-in and retry.');
    return value;
}
async function refresh(force=false){
    const data=await api(url+'/media?revision='+rev);
    if(busy&&!force)return;
    const update=JSON.stringify(data)!==JSON.stringify(media);
    media=data;
    $('#ct-worker').textContent=data.online?'● Worker online':'Worker offline';
    if(data.revision!==rev&&data.board&&!dirty&&!busy){
        synced(data);
        active=Math.min(active,Math.max(0,b.scenes.length-1));
    }
    if(force||update&&tab!=='Episode & art'&&!panel.contains(document.activeElement)&&![...panel.querySelectorAll('video')].some(v=>!v.paused)&&![...panel.querySelectorAll('audio')].some(a=>!a.paused))draw();
}
function synced(value){
    rev=value.revision;b=value.board;dirty=false;$('#ct-saved').textContent='✓ Saved';
}
async function save(){
    if(dirty)synced(await api(url,'PUT',{revision:rev,board:b}));
}
root.addEventListener('input',e=>{
    const el=e.target, {field:key,group,index}=el.dataset;
    if(!key)return;
    const obj=group==='episode'?b:group==='cast'?b.cast[index]:b.scenes[active];
    obj[key]=el.type==='number'?Number(el.value):el.value;
    if(['voice','pause','dialogue'].includes(key))delete obj.track;
    changed();
});
async function task(fn){
    if(busy)return;
    report('');busy=true;panel?.setAttribute('inert','');
    if(episode)$('#ct-saved').textContent='Working…';
    try{await fn()}catch(err){report(err.message);$('#ct-alert')?.scrollIntoView({block:'nearest'})}
    finally{busy=false;panel?.removeAttribute('inert');if(episode)$('#ct-saved').textContent=dirty?'Unsaved edits':'✓ Saved'}
}
root.addEventListener('change',e=>{
    const el=e.target,{ref,upload,use,index}=el.dataset;
    if(el.hasAttribute('data-model')){model=el.value;root.querySelectorAll('[data-model]').forEach(n=>n.value=model);return}
    if(ref){
        const s=b.scenes[active];
        if(el.checked&&s.refs.length+s.cast.length>=4){el.checked=false;report('Choose up to four references.');return}
        s[ref]=el.checked?[...s[ref],+el.value]:s[ref].filter(x=>x!==+el.value);changed();
    }
    if(upload||use)task(async()=>{
        const obj=(upload||use)==='cast'?b.cast[index]:b.scenes[index];
        let id=Number(el.value);
        if(upload){
            if(!el.files.length)return;
            if(upload==='ref'&&obj.refs.length+obj.cast.length>=4)throw Error('Choose up to four references.');
            const form=new FormData();form.append('image',el.files[0]);
            id=(await api(project+'/upload','POST',form)).id;
        }
        if(upload==='ref')obj.refs.push(id);
        else {obj.asset=id||null;delete obj.run}
        changed();await save();await refresh(true);
    });
});
root.addEventListener('click',e=>{
    const button=e.target.closest('[data-do]');
    if(!button||busy)return;
    const {do:action,id}=button.dataset,i=Number(id);
    if(action==='close'){button.closest('dialog').close();return}
    if(action==='new'){$('#ct-new').showModal();return}
    if(action==='zoom'){$('#ct-large img').src=src(i);$('#ct-large').showModal();return}
    if(action==='print'){window.print();return}
    task(async()=>{
        if(action==='save'){await save();await refresh(true);return}
        if(action==='tab'){tab=id}
        if(action==='edit'){active=i;tab='Scene editor'}
        if(action==='play'){play(i);return}
        if(action==='add'){b.scenes.push(blank());active=b.scenes.length-1;tab='Scene editor';changed()}
        if(action==='remove'&&confirm('Remove this scene from the episode?')){
            b.scenes.splice(active,1);active=Math.max(0,active-1);changed();
        }
        if(action==='move'){const s=b.scenes.splice(active,1)[0];active+=i;b.scenes.splice(active,0,s);changed()}
        if(action==='character'){b.cast.push({name:'New reference',description:''});changed()}
        if(action==='uncast'&&confirm('Remove this reference from all scenes?')){
            b.cast.splice(i,1);b.scenes.forEach(s=>s.cast=s.cast.filter(n=>n!==i).map(n=>n>i?n-1:n));changed();
        }
        if(action==='models')models=await api(base+'/models');
        if(action==='draft'){
            const args={model:$('#ct-model').value,count:+$('#ct-count').value};
            await save();draft=(await api(url+'/write','POST',args)).scenes;
        }
        if(action==='append'){draft.forEach(s=>b.scenes.push({...blank(),...s}));draft=null;tab='Storyboard';changed()}
        if(action==='film'){
            await save();
            if(!b.scenes.length||videos().length!==b.scenes.length)throw Error('Finish every scene before downloading the entire film.');
            location.assign(url+'/film');return;
        }
        if(['cast','frame','speech','video'].includes(action)){
            await save();
            synced(await api(url+'/render','POST',{kind:action,index:i,model,revision:rev}));
            await refresh(true);return;
        }
        draw();
        if(['tab','edit','add'].includes(action))$('#ct-title').scrollIntoView({block:'nearest'});
    });
});
if(episode){
    draw();refresh().catch(err=>report(err.message));
    setInterval(()=>{if(!busy&&!document.hidden)refresh().catch(err=>report(err.message))},10000);
    window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue=''}});
}
})();
