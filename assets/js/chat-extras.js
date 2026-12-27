'use strict';
const ChatExtras = (() => {
  const byId = id => document.getElementById(id);
  const labels = {available:'Available',away:'Away',dnd:'Do not disturb'};
  const unread = new Map();
  const snoozed = new Map();
  let snapshot = {}, rendered, offset = 0, lastRequest = 0;
  const now = () => (Date.now()+offset)/1000;
  function status(uid) {
    const value = snapshot.statuses?.[uid];
    return value && (!value.until || value.until > now()) ? value : null;
  }
  function decorate(p, row) {
    const s = p.online===false || (Number(p.user_id)!==Number(cfg.myUserId) && isUserBlocked(Number(p.user_id))) ? null : status(p.user_id);
    const title = s ? [labels[s.mode],s.text].filter(Boolean).join(' · ') : '';
    for (const node of [p.avatarEl,p.labelEl,row?.querySelector('.person-name-text'),row?.querySelector('.status-dot')]) {
      if (!node) continue;
      const previous = node.dataset.chatTitle;
      if (title) {
        if(previous===title && node.title===title && node.dataset.chatStatus===s.mode)continue;
        if (!previous || previous !== node.title) node.dataset.beforeStatus = node.title;
        node.dataset.chatTitle = node.title = title;
        node.dataset.chatStatus = s.mode;
      } else if (previous) {
        if (node.title === previous) node.title = node.dataset.beforeStatus || '';
        delete node.dataset.chatTitle;
        delete node.dataset.chatStatus;
      }
    }
  }
  function refresh() {
    const rows=new Map([...userListEl.querySelectorAll('[data-participant-id]')].map(row=>[Number(row.dataset.participantId),row]));
    for (const p of participants.values()) decorate(p,rows.get(Number(p.id)));
    const bar = byId('chat-pin');
    const pin = snapshot.pin;
    bar.hidden = !(pin && activeChatKey()==='room' && messageVisible(pin) && !activeMutedPolicyFor(pin.user_id));
    const text=bar.hidden?'':pin.content;
    if(bar.querySelector('span').textContent!==text)bar.querySelector('span').textContent=text;
    bar.querySelector('button').hidden = !canPin();
    for (const tab of document.querySelectorAll('.chat-tab[data-chat-tab]')) markTab(tab);
  }
  function removed(id){
    if(!id||Number(id)===Number(snapshot.pin?.id)){snapshot.pin=null;refresh();}
  }
  function sync(data, started=Date.now()) {
    if (!data || started<lastRequest) return;
    lastRequest = started;
    snapshot = data;
    offset = data.now*1000-Date.now();
    refresh();
  }
  function canPin() {return cfg.isRoomOwner || cfg.isInstallationOwner || cfg.myRole==='admin';}
  async function post(body) {
    const started = Date.now();
    sync(await apiPost('/api/chat_extras.php',{session_id:cfg.sessionId,join_token:cfg.myJoinToken,...body}),started);
  }
  function dialog(title,html,id='') {
    const box = document.createElement('dialog');
    box.className='chat-choice';
    if(id)box.id=id;
    box.setAttribute('aria-label',title);
    box.innerHTML='<header class="cc-popup-header"><strong></strong></header><form>'+html+'<div role="alert"></div></form>';
    box.querySelector('strong').textContent=title;
    /* Shared popup manager handles keyboard focus, close confirmation and dragging. */
    document.body.append(box);
    box.showModal();
    box.onclose=()=>box.remove();
    return box;
  }
  function setStatus() {
    closeContextMenu();
    const s = status(cfg.myUserId);
    const box=dialog('Set status',
      '<label>Status<select name="mode"><option value="available">Available</option><option value="away">Away</option><option value="dnd">Do not disturb</option></select></label>'+
      '<label>Message<input name="note" placeholder="Optional · up to 100 characters" maxlength="100"></label>'+
      '<div class="chat-presets"><button type="button">Be right back</button><button type="button">At work</button><button type="button">Eating</button><button type="button">Sleeping</button></div>'+
      '<label>Clear after<select name="duration"><option value="0">Until I clear it</option><option value="900">15 minutes</option><option value="1800">30 minutes</option><option value="3600">1 hour</option><option value="14400">4 hours</option></select></label>'+
      '<small>Others can see your status. Do not disturb silences message alerts and pokes.</small>'+
      '<footer><button type="submit" class="primary">Save status</button><button type="submit" value="clear">Clear status</button></footer>','chat-status-dialog');
    const form=box.querySelector('form');
    form.elements.mode.value=s?.mode||'available';
    form.elements.note.value=s?.text||'';
    for(const b of box.querySelectorAll('.chat-presets button')) b.onclick=()=>{
      form.elements.note.value=b.textContent;
      form.elements.note.dispatchEvent(new Event('input',{bubbles:true}));
      if(form.elements.mode.value==='available')form.elements.mode.value='away';
    };
    form.onsubmit=async e=>{
      e.preventDefault();
      const clear=e.submitter?.value==='clear';
      try {
        await post({action:'status',mode:clear?'available':form.elements.mode.value,text:clear?'':form.elements.note.value,duration:clear?0:Number(form.elements.duration.value)});
        window.CoreChatPopups?.markSaved?.(box);
        box.close();
      } catch(err){box.querySelector('[role=alert]').textContent=err.message;}
    };
  }
  const storage = key => ['chat.snooze',APP_BASE,cfg.myUserId,key==='room'?cfg.roomPublicId:key].join(':');
  function muted(key) {
    const id=storage(key);
    if (!snoozed.has(id)) {
      try{snoozed.set(id, Number(localStorage.getItem(id)||0));}catch{return false;}
    }
    return snoozed.get(id)>Date.now();
  }
  function markTab(tab){tab.classList.toggle('chat-snoozed',muted(tab.dataset.chatTab));}
  function tabMenu(key) {
    const button=byId('tab-snooze');
    button.textContent=muted(key)?'Resume notifications':'Snooze notifications';
    byId('tab-clear-history').style.display=/^(dm|link):/.test(key)?'block':'none';
    button.onclick=()=>{
      closeTabContextMenu();
      function set(minutes){
        const value=minutes<0?Number.MAX_SAFE_INTEGER:minutes?Date.now()+minutes*60000:0;
        snoozed.set(storage(key),value);
        try{localStorage.setItem(storage(key),String(value));}catch{}
        refresh();
      }
      if(muted(key))return set(0);
      const box=dialog('Snooze notifications','<small>Messages and unread counts will still arrive on this device.</small><div class="chat-times"></div>');
      for(const [minutes,text] of [[15,'15 minutes'],[60,'1 hour'],[480,'8 hours'],[-1,'Until I resume']]){
        const b=document.createElement('button');
        b.type='button';b.textContent=text;
        b.onclick=()=>{set(minutes);box.close();};
        box.querySelector('.chat-times').append(b);
      }
    };
  }
  async function more(id,key) {
    const box=dialog('More reactions','<input type="search" aria-label="Find a reaction" placeholder="Search community emojis"><div class="chat-emojis"></div><small>Loading…</small>');
    const list=box.querySelector('.chat-emojis');
    function add(code,name,url) {
      const b=document.createElement('button');
      b.type='button';b.title=name;b.setAttribute('aria-label',name);
      if(url){const img=new Image();img.src=url;img.alt=name;img.loading='lazy';b.append(img);}
      else b.textContent=code;
      b.onclick=async()=>{box.close();try{await applyReaction(id,code,key);}catch(err){showWarning(err.message);}};
      list.append(b);
    }
    for(const code of ['❤️','👍','👎','😂','😌','😏','✅','⭐'])add(code,code);
    box.querySelector('form').onsubmit=e=>e.preventDefault();
    const search=box.querySelector('input');
    search.oninput=()=>{for(const b of list.children)b.hidden=!b.title.toLowerCase().includes(search.value.toLowerCase());};
    try{
      const data=await runtimeRequestClient.getJson('/api/custom_emojis.php',{operation:'reaction-choices',endpointCategory:'room'});
      for(const item of data.emojis)add('custom:'+item.id,item.name,item.url);
      box.querySelector('small').textContent=data.emojis.length?'':'No community emojis yet.';
      search.oninput();
    }catch(err){box.querySelector('small').textContent=err.message;}
  }
  function menu(msg,key) {
    const pin=byId('msg-pin-action');
    pin.style.display=key==='room' && canPin() && (msg.message_type||'text')==='text' && !msg.muted_collapsed?'block':'none';
    const on=Number(snapshot.pin?.id)===Number(msg.id);
    pin.textContent=on?'Unpin announcement':snapshot.pin?'Replace announcement':'Pin announcement';
    pin.onclick=()=>{closeMessageActionMenu();post({action:on?'unpin':'pin',message_id:msg.id}).catch(e=>showWarning(e.message));};
    byId('msg-custom-reaction').onclick=()=>{closeMessageActionMenu();more(msg.id,key);};
  }
  function atBottom(){
    return messagesEl.clientHeight>0 && messagesEl.scrollHeight-messagesEl.clientHeight-messagesEl.scrollTop<=2;
  }
  const reading = key => key===activeChatKey() && atBottom() && document.visibilityState==='visible' && document.hasFocus();
  function check() {
    if(!rendered || !reading(rendered))return;
    if(unread.has(rendered)||chatUnread().unreadCountFor(rendered)) clearUnread(rendered);
    chatRuntime?.notifications?.syncAttention();
  }
  function divider(key, jump) {
    if(!unread.has(key) || messagesEl.querySelector('.first-unread'))return;
    const row=messagesEl.querySelector('[data-message-id="'+CSS.escape(String(unread.get(key)))+'"]')||messagesEl.querySelector('[data-message-id]');
    if(!row)return;
    const label=document.createElement('div');
    label.className='first-unread';label.textContent='New messages';
    row.before(label);
    if(jump)messagesEl.scrollTop+=label.getBoundingClientRect().top-messagesEl.getBoundingClientRect().top-6;
  }
  function render(key) {
    const same=key===rendered;
    const preserve=same&&!atBottom(),top=messagesEl.scrollTop;
    rendered=key;
    chatMessageRenderer().renderActiveChat(key);
    divider(key,!same);
    if(preserve)messagesEl.scrollTop=top;
    chatMessageRenderer().syncPinnedToBottom();
    refresh();
    requestAnimationFrame(check);
  }
  function init(config){
    byId('ctx-status').onclick=setStatus;
    byId('chat-pin').querySelector('button').onclick=()=>post({action:'unpin',message_id:snapshot.pin.id}).catch(e=>showWarning(e.message));
    snapshot=config.extras||{};
    window.addEventListener('focus',check);
    document.addEventListener('visibilitychange',check);
    window.addEventListener('storage',()=>snoozed.clear());
    setInterval(refresh,15000);
    if(window.ResizeObserver)new ResizeObserver(check).observe(messagesEl);
  }
  return {init,sync,removed,decorate,markTab,menu,tabMenu,render,atBottom,reading,check,divider,
    record(key,id){if(!unread.has(key))unread.set(key,id);},
    clear(key){unread.delete(key);if(key===rendered)messagesEl.querySelector('.first-unread')?.remove();},
    quiet(key){return status(cfg.myUserId)?.mode==='dnd'||Boolean(key&&muted(key));},
    markup(code){return /^custom:[a-f0-9]{32}$/.test(code)?'<img class="chat-custom-icon" alt="Community emoji" src="'+esc(appUrl('/api/custom_emojis.php?action=image&id='+code.slice(7)))+'">':esc(code);}
  };
})();
