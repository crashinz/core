import { compactCity } from './weather-labels.js?v=20260924e1';
// Optional avatar presentation. Nothing in core chat awaits this module.
const boot = document.getElementById('avatar-pose-config');
if (boot) start(JSON.parse(boot.textContent));
function start(config) {
  const stage=document.getElementById('room-stage'), menu=document.getElementById('ctx-menu');
  if(!stage||!menu)return;
  const controller=new AbortController(), events={signal:controller.signal};
  const key=`private-avatar-layout:${config.user}:${config.room}`;
  let offsets={}, active=false, mine=null, people=[], dirty=false, busy=false, drag=null, failures=0, dead=false, serverOffset=0, weatherNext=0, pollTimer, paintTimer, contextId='', refreshing=false;
  const badges=new Map(), originals=new WeakMap();
  const effectDefaults={roll:0,idle:false,idleStrength:25,idleSpeed:35,shadow:false};
  // Keep weather inside the room's stacking context and clipped avatar viewport.
  const weatherLayer=document.createElement('div');weatherLayer.className='aa-weather-layer';
  (document.getElementById('room-stage-viewport')||stage).append(weatherLayer);
  let holdTimer, holdInterval, heldButton=null;
  function rangeControl(name,key,min,max){return `<div class="aa-range"><label for="aa-range-${key}">${name}</label><output data-output="${key}" for="aa-range-${key}"></output><div class="aa-stepper"><button type="button" data-step="${key}" data-delta="-1" aria-label="Decrease ${name}">−</button><input id="aa-range-${key}" type="range" aria-label="${name}" data-key="${key}" min="${min}" max="${max}"><button type="button" data-step="${key}" data-delta="1" aria-label="Increase ${name}">+</button></div></div>`;}
  try{const saved=JSON.parse(localStorage.getItem(key)||'{}');for(const [id,p]of Object.entries(saved).slice(-128))if(/^(?:\d+|relationship:[A-Za-z0-9:-]{1,100})$/.test(id)&&Number.isFinite(p.x)&&Number.isFinite(p.y)&&Math.abs(p.x)<=1&&Math.abs(p.y)<=1)offsets[id]=p;}catch{}
  const panel=document.createElement('section');panel.className='aa-panel';panel.hidden=true;panel.setAttribute('role','dialog');panel.setAttribute('aria-label','Appearance and motion');
  panel.innerHTML=`<header data-panel-drag title="Drag to move"><h2 tabindex="0" aria-label="Move appearance panel: drag or use arrow keys">Appearance &amp; motion</h2><button type="button" data-close aria-label="Close appearance controls">×</button></header>
<fieldset class="aa-view"><legend>Your view only</legend><label class="aa-check"><input type="checkbox" data-view-weather checked> Show city &amp; weather on my screen</label><label class="aa-check"><input type="checkbox" data-effects checked> Show avatar effects on my screen</label></fieldset>
<p class="aa-help">Change your own avatar for everyone below. Rearranging avatars stays in your view.</p><p data-status role="status" class="aa-status"></p>
<fieldset data-settings><legend>Your avatar</legend><label class="aa-check"><input type="checkbox" data-key="enabled"> Lifted 3D appearance</label>
<div class="aa-default"><button type="button" data-default>Default</button></div>
${rangeControl('Turn','turn',-40,40)}
<div class="aa-buttons"><button type="button" data-turn="-30">Left −30°</button><button type="button" data-turn="30">Right +30°</button></div>
${rangeControl('Tilt (top / bottom)','lift',-65,65)}
${rangeControl('Side-to-side tilt','roll',-30,30)}
${rangeControl('Float height (stationary)','float',0,34)}
${rangeControl('Depth strength','depth',0,100)}
<p class="aa-help">Subtle → Strong. Changes how much nearer edges appear larger.</p>
<label class="aa-check"><input type="checkbox" data-key="idle"> Gentle idle movement</label>
${rangeControl('Movement strength','idleStrength',1,100)}
${rangeControl('Movement speed','idleSpeed',1,100)}
<p class="aa-help">A gentle bob and sway. Lower speed is slower. Motion follows your device’s reduced-motion preference.</p>
<label class="aa-check"><input type="checkbox" data-key="shadow"> Soft shadow</label>
<p class="aa-help">These effects use Lifted 3D appearance above. Others see your saved effects unless they turn avatar effects off.</p>
<label class="aa-check"><input type="checkbox" data-key="weather"> Show my city and weather</label>
<label class="aa-city">City or region<input type="search" data-city aria-label="City or region" aria-describedby="aa-city-status" maxlength="80" placeholder="e.g. Seattle, WA"></label>
<p id="aa-city-status" data-city-status role="status" class="aa-status"></p><p data-location class="aa-help"></p>
<div class="aa-buttons"><button type="button" data-search>Find city</button><button type="button" data-clear-city>Clear city</button></div><div class="aa-buttons"><button type="button" data-detect>Use my current location</button></div><div data-results class="aa-results"></div>
<label>Temperature <select data-key="unit" aria-label="Temperature units"><option value="fahrenheit">Fahrenheit (°F)</option><option value="celsius">Celsius (°C)</option></select></label>
<p class="aa-help">Select a city, turn on “Show my city and weather,” then save below. Changes apply to your own avatar.</p>
<div class="aa-buttons"><button type="button" data-save>Save appearance &amp; weather</button></div><p data-save-status role="status" class="aa-status"></p>
<p class="aa-help">Choose any valid city. Current location is optional: only clicking that button requests your location and sends rounded coordinates for a city lookup. Nothing changes until you confirm a city. Your selected city and weather are shared when enabled. <a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Weather: Open-Meteo (CC BY 4.0)</a> · <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">City lookup: © OpenStreetMap contributors</a>.</p>
<div class="aa-buttons"><button type="button" data-sway>Sway once</button><button type="button" data-reset>Reset my appearance</button></div></fieldset>
<button type="button" data-layout-reset>Reset all local positions</button>
<fieldset data-admin hidden><legend>Administrator</legend><label class="aa-check"><input type="checkbox" data-site> Enable avatar appearance and weather for the site</label><p class="aa-help">Turning this off restores ordinary avatars for everyone. Chat continues working.</p></fieldset>`;
  document.body.append(panel);
  const titleBar=panel.querySelector('[data-panel-drag]');let panelDrag=null;
  function positionPanel(x,y){const r=panel.getBoundingClientRect();panel.style.right='auto';panel.style.left=Math.max(8,Math.min(x,window.innerWidth-r.width-8))+'px';panel.style.top=Math.max(8,Math.min(y,window.innerHeight-r.height-8))+'px';}
  function endPanelDrag(){if(!panelDrag)return;const id=panelDrag.id;panelDrag=null;titleBar.classList.remove('aa-dragging');if(titleBar.hasPointerCapture(id))titleBar.releasePointerCapture(id);}
  function closePanel(){stopHold();endPanelDrag();panel.hidden=true;}
  titleBar.addEventListener('pointerdown',e=>{if(e.button!==0||e.target.closest('button'))return;e.preventDefault();stopHold();const r=panel.getBoundingClientRect();panelDrag={id:e.pointerId,x:e.clientX-r.left,y:e.clientY-r.top};titleBar.setPointerCapture(e.pointerId);titleBar.classList.add('aa-dragging');},events);
  titleBar.addEventListener('pointermove',e=>{if(!panelDrag||e.pointerId!==panelDrag.id)return;e.preventDefault();positionPanel(e.clientX-panelDrag.x,e.clientY-panelDrag.y);},events);
  for(const type of ['pointerup','pointercancel','lostpointercapture'])titleBar.addEventListener(type,endPanelDrag,events);
  titleBar.addEventListener('keydown',e=>{if(e.target!==titleBar.querySelector('h2'))return;const delta={ArrowLeft:[-10,0],ArrowRight:[10,0],ArrowUp:[0,-10],ArrowDown:[0,10]}[e.key];if(!delta)return;e.preventDefault();const r=panel.getBoundingClientRect();positionPanel(r.x+delta[0],r.y+delta[1]);},events);
  window.addEventListener('blur',endPanelDrag,events);
  window.addEventListener('resize',()=>{if(!panel.hidden){const r=panel.getBoundingClientRect();positionPanel(r.x,r.y);}},events);
  document.addEventListener('pointerdown',e=>{if(!panel.hidden&&!panel.contains(e.target))closePanel();},{capture:true,signal:controller.signal});
  const entry=document.createElement('button');entry.type='button';entry.textContent='Appearance & motion…';entry.hidden=true;entry.className='aa-menu-item';
  const reset=document.createElement('button');reset.type='button';reset.textContent='Reset position for me';reset.hidden=true;reset.className='aa-menu-item';
  const settings=document.getElementById('ctx-avatar-settings-submenu');
  if(settings)settings.insertBefore(entry,document.getElementById('ctx-orientation-wrap'));
  else menu.insertBefore(entry,document.getElementById('ctx-change-avatar'));
  menu.appendChild(reset);
  entry.setAttribute('role','menuitem');reset.setAttribute('role','menuitem');
  function dismissContext(){if(typeof closeContextMenu==='function')closeContextMenu();else menu.classList.remove('visible');}
  let showEffects=true;try{showEffects=localStorage.getItem(key+':effects')!=='off';}catch{}
  let showWeather=showEffects;try{const savedWeather=localStorage.getItem(key+':weather');if(savedWeather!==null)showWeather=savedWeather!=='off';else localStorage.setItem(key+':weather',showWeather?'on':'off');}catch{}
  panel.querySelector('[data-effects]').checked=showEffects;
  panel.querySelector('[data-view-weather]').checked=showWeather;
  function status(s){panel.querySelector('[data-status]').textContent=s;}
  function cityStatus(s){panel.querySelector('[data-city-status]').textContent=s;}
  function saveStatus(s){panel.querySelector('[data-save-status]').textContent=s;}
  function persist(){try{offsets=Object.fromEntries(Object.entries(offsets).slice(-128));localStorage.setItem(key,JSON.stringify(offsets));}catch{status('Your arrangement lasts until this page closes; browser storage is unavailable.');}}
  function layoutKey(person,image=stage.querySelector(`.avatar[data-participant-id="${person.id}"]`)){return image?.dataset.relationshipId||String(person.user_id);}
  async function api(action,values={}){
    const timeout=new AbortController(), t=setTimeout(()=>timeout.abort(),7000);
    try{
      const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',signal:timeout.signal,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':config.csrf},body:JSON.stringify({action,session_id:config.session_id,join_token:config.join_token,...values})});
      const result=await response.json();if(!response.ok||result.error)throw new Error(result.error||'Appearance is unavailable.');return result;
    }finally{clearTimeout(t);}
  }
  function context(){
    if(typeof ctxMenuParticipantId!=='undefined')contextId=String(ctxMenuParticipantId);
    const isOwn=contextId===String(config.own);
    entry.hidden=!isOwn;reset.hidden=!active||!people.find(p=>String(p.id)===contextId&&offsets[layoutKey(p)]);
  }
  const menuObserver=new MutationObserver(context);menuObserver.observe(menu,{attributes:true,attributeFilter:['class']});
  function sync(){
    if(!mine)return;
    for(const input of panel.querySelectorAll('[data-key]')){const k=input.dataset.key;if(input.type==='checkbox')input.checked=mine[k];else input.value=mine[k];const o=panel.querySelector(`[data-output="${k}"]`);if(o)o.value=mine[k]+(['depth','idleStrength','idleSpeed'].includes(k)?'%':k==='float'?'px':'°');}
    panel.querySelector('[data-settings]').disabled=!active||busy;
    panel.querySelector('[data-save]').disabled=busy;
    panel.querySelector('[data-sway]').disabled=busy||!mine.enabled;
    panel.querySelector('[data-location]').textContent=mine.location?'Selected: '+mine.location.label:'No city selected.';
    panel.querySelector('[data-clear-city]').disabled=busy||!mine.location;
    for(const button of panel.querySelectorAll('[data-step]')){const input=panel.querySelector(`[data-key="${button.dataset.step}"]`);button.disabled=Number(button.dataset.delta)<0?Number(input.value)<=Number(input.min):Number(input.value)>=Number(input.max);}
  }
  function stopHold(){clearTimeout(holdTimer);clearInterval(holdInterval);heldButton=null;}
  function step(button){
    if(!active||busy||!mine||panel.hidden||button.matches(':disabled')){stopHold();return false;}
    const key=button.dataset.step,input=panel.querySelector(`[data-key="${key}"]`);
    const next=Math.max(Number(input.min),Math.min(Number(input.max),mine[key]+Number(button.dataset.delta)));
    if(next===mine[key]){stopHold();return false;}
    mine[key]=next;dirty=true;sync();paint();return true;
  }
  function startHold(button){stopHold();if(!step(button))return;heldButton=button;holdTimer=setTimeout(()=>{holdInterval=setInterval(()=>step(button),75);},350);}
  panel.addEventListener('pointerdown',e=>{const b=e.target.closest('[data-step]');if(!b||e.button!==0||b.matches(':disabled'))return;e.preventDefault();b.focus();b.setPointerCapture(e.pointerId);startHold(b);},events);
  for(const type of ['pointerup','pointercancel','lostpointercapture'])panel.addEventListener(type,stopHold,events);
  panel.addEventListener('keydown',e=>{const b=e.target.closest('[data-step]');if(!b||!['Enter',' '].includes(e.key))return;e.preventDefault();if(!e.repeat)startHold(b);},events);
  panel.addEventListener('keyup',e=>{if(e.target.closest('[data-step]')&&['Enter',' '].includes(e.key)){e.preventDefault();stopHold();}},events);
  panel.addEventListener('focusout',e=>{if(e.target===heldButton)stopHold();},events);
  window.addEventListener('blur',stopHold,events);
  document.addEventListener('visibilitychange',()=>{if(document.hidden)stopHold();},events);
  const props=['--aa-turn','--aa-lift','--aa-float','--aa-depth','--aa-roll','--aa-bob','--aa-rock','--aa-period','--aa-phase','--aa-shadow','--aa-x','--aa-y'];
  function remember(el){if(!originals.has(el))originals.set(el,new Map(props.map(p=>[p,el.style.getPropertyValue(p)])));}
  function property(el,k,v){remember(el);if(el.style.getPropertyValue(k)!==v)el.style.setProperty(k,v);}
  function restore(el){el.classList.remove('aa-pose','aa-idle','aa-local');const old=originals.get(el);if(old)for(const [p,v]of old){if(v)el.style.setProperty(p,v);else el.style.removeProperty(p);}originals.delete(el);}
  function restoreAll(){for(const e of stage.querySelectorAll('.aa-pose,.aa-local'))restore(e);for(const b of badges.values())b.remove();badges.clear();}
  function condition(code){if(code===0)return ['☀','Clear'];if(code<=3)return ['☁','Cloudy'];if(code<=48)return ['☁','Fog'];if(code<=67)return ['🌧','Rain'];if(code<=77)return ['❄','Snow'];if(code<=82)return ['🌧','Showers'];if(code<=86)return ['❄','Snow showers'];return ['⛈','Thunderstorms'];}
  function paint(){
    if(!active||dead)return;
    const live=new Set();
    for(const person of people){
      const id=String(person.id), image=stage.querySelector(`.avatar[data-participant-id="${id}"]`);if(!image)continue;
      const incompatible=image.classList.contains('avatar-hidden-by-viewer')||image.classList.contains('webcam')||image.tagName==='VIDEO';
      const animating=!!image.dataset.relationshipDanceGeneration||!!image.dataset.lapAnimationGeneration||['avatar-flipping','avatar-materialize','avatar-dusting'].some(c=>image.classList.contains(c));
      const p={...effectDefaults,...(id===String(config.own)&&dirty?mine:person.pose)};
      const group=image.dataset.relationshipId,offset=offsets[layoutKey(person,image)];
      const layers=[...stage.querySelectorAll(`[data-participant-id="${id}"]`)].filter(e=>e.matches('.avatar,.avatar-name,.avatar-aura-layer,.chat-bubble,.typing-bubble'));
      // Relationship geometry owns linked avatars; weather is an independent overlay.
      if(incompatible)for(const layer of layers)restore(layer);
      if(!incompatible||group)for(const e of layers){if(offset&&(!animating||group)){property(e,'--aa-x',offset.x*stage.clientWidth+'px');property(e,'--aa-y',offset.y*stage.clientHeight+'px');e.classList.add('aa-local');}else{e.classList.remove('aa-local');}}
      if(!incompatible&&p.enabled&&showEffects&&!animating){
        const time=Date.now()+serverOffset-(p.motion||0);const sway=!window.matchMedia('(prefers-reduced-motion: reduce)').matches&&time>=0&&time<2400?Math.sin(time/2400*Math.PI*2)*18:0;
        property(image,'--aa-turn',(p.turn+sway)+'deg');property(image,'--aa-lift',-p.lift+'deg');property(image,'--aa-float',-p.float+'px');property(image,'--aa-depth',(1800*Math.pow(250/1800,p.depth/100))+'px');
        property(image,'--aa-roll',p.roll+'deg');
        property(image,'--aa-bob',(p.idleStrength/100*10)+'px');property(image,'--aa-rock',(p.idleStrength/100*4)+'deg');
        const period=12-p.idleSpeed/100*9;
        // Fixed phase keeps motion continuous through polling, with a shared room clock.
        if(image.dataset.aaIdleSpeed!==String(p.idleSpeed)||!image.classList.contains('aa-idle')){
          property(image,'--aa-period',period+'s');property(image,'--aa-phase',-((Date.now()+serverOffset)/1000+person.user_id*.37)%period+'s');image.dataset.aaIdleSpeed=String(p.idleSpeed);
        }
        property(image,'--aa-shadow',p.shadow?`0 ${6+p.float*.45}px ${12+p.float*.55}px rgba(0,0,0,0.34)`:'none');
        image.classList.add('aa-pose');image.classList.toggle('aa-idle',p.idle&&!window.matchMedia('(prefers-reduced-motion: reduce)').matches&&!(drag&&(drag.uid===String(person.user_id)||drag.group&&drag.group===group)));
      }else image.classList.remove('aa-pose','aa-idle');
      if(p.weather&&showWeather&&!image.classList.contains('avatar-hidden-by-viewer')){
        live.add(id);let badge=badges.get(id);if(!badge){badge=document.createElement('div');badge.className='aa-weather';badge.dataset.participantId=id;badge.innerHTML='<span aria-hidden="true"></span><div><strong></strong><small></small></div>';weatherLayer.append(badge);badges.set(id,badge);}
        const city=id===String(config.own)&&dirty?(mine.location?.label||''):p.city;
        badge.querySelector('strong').textContent=city||'Choose a city';const w=person.weather||{};const [icon,label]=condition(w.code??3);
        badge.querySelector('span').textContent=icon;
        badge.querySelector('small').textContent=['current','stale'].includes(w.status)?`${w.temperature}${w.unit} · ${label}${w.status==='stale'?' · Updated earlier':''}`:'Weather unavailable';
        badge.querySelector('strong').textContent=compactCity(city)||'Choose a city';
        const tooltip=city||'Choose a city';
        if(badge.title!==tooltip)badge.title=tooltip;
        const r=image.getBoundingClientRect(),s=weatherLayer.getBoundingClientRect();badge.hidden=!r.width||!r.height||r.bottom<s.top||r.top>s.bottom||r.right<s.left||r.left>s.right||getComputedStyle(image).visibility==='hidden';
        const width=Math.max(0,Math.min(r.width,s.width));badge.style.width=width+'px';
        badge.style.left=Math.max(0,Math.min(s.width-width,r.left-s.left))+'px';badge.style.top=Math.max(4,r.top-s.top-52)+'px';
      }
    }
    for(const [id,b]of badges)if(!live.has(id)){b.remove();badges.delete(id);}
  }
  async function weather(){if(!mine?.weather||!mine.location||Date.now()<weatherNext||!active)return;weatherNext=Date.now()+600000;try{await api('weather');}catch(e){if(!panel.hidden)cityStatus(e.message);weatherNext=Date.now()+60000;}}
  async function poll(){
    if(dead||refreshing)return;refreshing=true;
    try{
      const data=await api('state');if(dead)return;failures=0;active=!!data.enabled;document.body.classList.toggle('aa-active',active);people=data.people;serverOffset=data.now-Date.now();if(!dirty&&!busy)mine={...effectDefaults,...data.mine};
      panel.querySelector('[data-admin]').hidden=!data.admin;panel.querySelector('[data-site]').checked=active;
      if(!active){stopHold();restoreAll();status('Avatar appearance is disabled. Normal chat is active.');}else if(!dirty)status('');
      sync();paint();void weather();
    }catch(e){failures++;if(failures>=2){stopHold();active=false;document.body.classList.remove('aa-active');restoreAll();status('Appearance is unavailable. Normal chat is active.');sync();}}
    finally{refreshing=false;if(!dead)pollTimer=setTimeout(poll,failures?10000:1500);}
  }
  async function save(){if(!mine||busy)return;if(mine.weather&&!mine.location){cityStatus('Choose a city before saving weather.');panel.querySelector('[data-city]').focus();return;}busy=true;sync();try{const profile=Object.fromEntries(['enabled','turn','lift','float','depth','roll','idle','idleStrength','idleSpeed','shadow','weather','unit'].map(k=>[k,mine[k]]));const result=await api('save',{profile,version:mine.version});mine=result.profile;dirty=false;weatherNext=0;cityStatus('');saveStatus(mine.weather?'Saved. Your city and weather are visible to people who show weather.':'Saved. Your city and weather are hidden.');const self=people.find(p=>p.id===config.own);if(self)self.pose={...mine,city:mine.location?.label||''};}catch(e){saveStatus(e.message);}finally{busy=false;sync();paint();}}
  entry.addEventListener('click',()=>{dismissContext();panel.hidden=false;sync();const r=panel.getBoundingClientRect();positionPanel(r.x,r.y);panel.querySelector('[data-close]').focus();},events);
  panel.querySelector('[data-close]').addEventListener('click',closePanel,events);
  panel.addEventListener('input',e=>{const k=e.target.dataset.key;if(!k||!mine||busy)return;mine[k]=e.target.type==='checkbox'?e.target.checked:e.target.type==='range'?Number(e.target.value):e.target.value;dirty=true;saveStatus('Changes not saved yet.');sync();paint();},events);
  panel.addEventListener('click',async e=>{
    const button=e.target.closest('button');if(!button)return;
    try{
      if(button.hasAttribute('data-step')&&e.detail===0)step(button);
      if(button.dataset.turn!==undefined&&mine){mine.turn=Number(button.dataset.turn);dirty=true;sync();paint();}
      if(button.hasAttribute('data-default')&&mine){Object.assign(mine,{enabled:false,turn:0,lift:14,float:18,depth:32,...effectDefaults});dirty=true;saveStatus('Default 3D settings restored. Select Save appearance & weather to apply.');sync();paint();}
      if(button.hasAttribute('data-save'))await save();
      if(button.hasAttribute('data-reset')&&mine){Object.assign(mine,{enabled:false,turn:0,lift:14,float:18,depth:32,...effectDefaults,weather:false});dirty=true;await save();}
      if(button.hasAttribute('data-sway')){if(dirty)await save();if(dirty)return;const r=await api('sway');mine.motion=r.motion;const p=people.find(p=>p.id===config.own);if(p)p.pose.motion=r.motion;}
      if(button.hasAttribute('data-layout-reset')){offsets={};persist();restoreAll();paint();status('All local positions reset.');}
      if(button.hasAttribute('data-search')){button.disabled=true;cityStatus('Finding cities…');const results=panel.querySelector('[data-results]');results.replaceChildren();const r=await api('search',{query:panel.querySelector('[data-city]').value});for(const item of r.results){const b=document.createElement('button');b.type='button';b.textContent=item.label;b.dataset.location=String(item.id);results.append(b);}cityStatus(r.results.length?'Select a city from the results below.':'No city found. Try adding the region or country.');}
      if(button.hasAttribute('data-detect')){
        button.disabled=true;panel.querySelector('[data-results]').replaceChildren();cityStatus('Waiting for location permission. You can still choose a city manually.');
        if(!navigator.geolocation)throw new Error('Location detection is unavailable. Use Find city instead.');
        const position=await new Promise((resolve,reject)=>navigator.geolocation.getCurrentPosition(resolve,()=>reject(new Error('Location was not available or permission was declined. Use Find city instead.')),{enableHighAccuracy:false,timeout:12000,maximumAge:0}));
        const r=await api('detect-city',{latitude:Math.round(position.coords.latitude*100)/100,longitude:Math.round(position.coords.longitude*100)/100});
        for(const item of r.results){const b=document.createElement('button');b.type='button';b.textContent='Use this city: '+item.label;b.dataset.location=String(item.id);panel.querySelector('[data-results]').append(b);}
        cityStatus(r.results.length?'Confirm a city below to use it. Your saved city has not changed.':'No city found. Choose any city with Find city instead.');
      }
      if(button.dataset.location||button.hasAttribute('data-clear-city')){
        if(busy||!mine)return;const clearing=button.hasAttribute('data-clear-city'),draft={...mine};busy=true;sync();
        try{const r=await api(clearing?'clear-location':'location',clearing?{version:mine.version}:{location_id:Number(button.dataset.location),version:mine.version});mine={...r.profile,...draft,location:r.profile.location,version:r.profile.version};if(clearing)mine.weather=false;
          dirty=['enabled','turn','lift','float','depth','roll','idle','idleStrength','idleSpeed','shadow','weather','unit'].some(k=>mine[k]!==r.profile[k]);
          const self=people.find(p=>String(p.id)===String(config.own));if(self){self.pose={...r.profile,city:r.profile.weather?(r.profile.location?.label||''):''};self.weather={status:'unavailable'};}
          panel.querySelector('[data-results]').replaceChildren();panel.querySelector('[data-city]').value=clearing?'':r.profile.location.label;weatherNext=0;saveStatus('');cityStatus(clearing?'City removed and weather turned off.':mine.weather?'City selected. Save appearance & weather to apply your settings.':'City selected. Turn on “Show my city and weather,” then select Save appearance & weather.');
        }finally{busy=false;sync();paint();}
      }
    }catch(error){if(button.matches('[data-search],[data-detect],[data-clear-city],[data-location]'))cityStatus(error.message);else status(error.message);}finally{if(button.hasAttribute('data-search')||button.hasAttribute('data-detect'))button.disabled=false;}
  },events);
  reset.addEventListener('click',()=>{const p=people.find(p=>String(p.id)===contextId);if(p){delete offsets[layoutKey(p)];persist();restoreAll();paint();}dismissContext();},events);
  panel.querySelector('[data-effects]').addEventListener('change',e=>{showEffects=e.target.checked;try{localStorage.setItem(key+':effects',showEffects?'on':'off');}catch{}restoreAll();paint();},events);
  panel.querySelector('[data-view-weather]').addEventListener('change',e=>{showWeather=e.target.checked;try{localStorage.setItem(key+':weather',showWeather?'on':'off');}catch{}restoreAll();paint();},events);
  panel.querySelector('[data-site]').addEventListener('change',async e=>{const value=e.target.checked;e.target.disabled=true;try{const r=await api('site',{enabled:value});active=r.enabled;if(!active)restoreAll();sync();status(active?'Add-on enabled for the site.':'Add-on disabled. Normal chat is active.');}catch(error){e.target.checked=!value;status(error.message);}finally{e.target.disabled=false;}},events);
  document.addEventListener('keydown',e=>{if(e.key==='Escape')closePanel();},events);
  document.addEventListener('pointerdown',e=>{
    if(!active||e.button!==0)return;
    const image=e.target.closest('.avatar[data-participant-id]');if(!image||!stage.contains(image)||image.matches('video,.webcam,.avatar-hidden-by-viewer'))return;
    const group=image.dataset.relationshipId;if(image.closest('.relationship-canvas')&&!group)return;
    const p=people.find(p=>String(p.id)===image.dataset.participantId);if(!p)return;
    e.preventDefault();e.stopImmediatePropagation();panel.hidden=true;const positionKey=layoutKey(p,image),offset=offsets[positionKey]||{x:0,y:0};
    const members=group?[...stage.querySelectorAll('.avatar[data-participant-id]')].filter(el=>el.dataset.relationshipId===group):[image];
    const boxes=members.map(el=>el.getBoundingClientRect()).filter(r=>r.width&&r.height);
    const rect={left:Math.min(...boxes.map(r=>r.left)),right:Math.max(...boxes.map(r=>r.right)),top:Math.min(...boxes.map(r=>r.top)),bottom:Math.max(...boxes.map(r=>r.bottom))};
    drag={image,group,positionKey,uid:String(p.user_id),id:e.pointerId,x:e.clientX,y:e.clientY,offset,rect};image.setPointerCapture(e.pointerId);
  },{capture:true,signal:controller.signal});
  document.addEventListener('pointermove',e=>{if(!drag||drag.id!==e.pointerId)return;if(drag.group!==drag.image.dataset.relationshipId){end(e);return;}drag.moved=drag.moved||Math.hypot(e.clientX-drag.x,e.clientY-drag.y)>4;e.preventDefault();e.stopImmediatePropagation();const s=stage.getBoundingClientRect(),r=drag.rect;const dx=Math.max(s.left-r.left,Math.min(e.clientX-drag.x,s.right-r.right)),dy=Math.max(s.top-r.top,Math.min(e.clientY-drag.y,s.bottom-r.bottom));offsets[drag.positionKey]={x:drag.offset.x+dx/stage.clientWidth,y:drag.offset.y+dy/stage.clientHeight};paint();},{capture:true,signal:controller.signal});
  // Own-avatar drops reuse the existing relationship owner. Moving another
  // person's avatar locally must never request a relationship.
  function linkTargetAfterDrop(d){
    if(!d.moved||d.uid!==String(config.user)||typeof avatarRuntime==='undefined')return null;
    const runtime=avatarRuntime,own=runtime?.state?.get(Number(config.own));
    if(!own||runtime.relationships?.relationshipForParticipant(own.id))return null;
    const r=d.image.getBoundingClientRect(),cx=r.left+r.width/2,cy=r.top+r.height/2;
    let nearest=null,distance=120;
    for(const person of people){
      if(Number(person.id)===Number(config.own))continue;
      const target=runtime.state.get(Number(person.id)),image=target?.avatarEl;
      if(!image||!image.isConnected||!runtime.coordinator?.relationshipEligibility(own,target)?.allowed)continue;
      const box=image.getBoundingClientRect();if(!box.width||!box.height||getComputedStyle(image).visibility==='hidden')continue;
      const delta=Math.hypot(cx-box.left-box.width/2,cy-box.top-box.height/2);
      if(delta<distance){distance=delta;nearest=target;}
    }
    return nearest?{runtime,own,target:nearest}:null;
  }
  function end(e){
    if(!drag||drag.id!==e.pointerId)return;e.stopImmediatePropagation();const d=drag;drag=null;
    const link=e.type==='pointerup'?linkTargetAfterDrop(d):null;
    if(d.image.hasPointerCapture(e.pointerId))d.image.releasePointerCapture(e.pointerId);persist();
    if(link)requestAnimationFrame(()=>link.runtime.coordinator.requestLinkChoiceForDrag(link.own,link.target));
  }
  document.addEventListener('pointerup',end,{capture:true,signal:controller.signal});document.addEventListener('pointercancel',end,{capture:true,signal:controller.signal});
  function destroy(){if(dead)return;dead=true;active=false;closePanel();document.body.classList.remove('aa-active');controller.abort();menuObserver.disconnect();clearTimeout(pollTimer);clearInterval(paintTimer);restoreAll();weatherLayer.remove();panel.remove();entry.remove();reset.remove();}
  window.addEventListener('pagehide',destroy,{once:true});
  window.addEventListener('error',e=>{if(e.filename?.includes('/assets/js/avatar-pose/'))destroy();},events);
  // Do not activate local drag if the optional stylesheet failed to load.
  let attempts=0;const cssTimer=setInterval(()=>{if(document.getElementById('avatar-pose-style')?.sheet){clearInterval(cssTimer);paintTimer=setInterval(()=>{try{paint();}catch{destroy();}},75);void poll();}else if(++attempts>30){clearInterval(cssTimer);destroy();}},100);
}
