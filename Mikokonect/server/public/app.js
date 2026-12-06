const state={token:localStorage.getItem('miko_token')||'',role:localStorage.getItem('miko_role')||'',userId:localStorage.getItem('miko_user_id')||'',view:'dashboard',sites:[],sitesStale:false,alerts:[],devices:[],reports:[],reportFilters:{site:'',from:'',to:''},dashboardData:null,dashboardPreferences:null,drafts:[]};
let liveRefreshTimer=null;
const app=document;
const esc=s=>String(s??'').replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
const fmt=n=>Number(n||0).toLocaleString();
const date=v=>v?new Date(v).toLocaleString([],{dateStyle:'medium',timeStyle:'short'}):'No data';
const shortDate=v=>v?new Date(v).toLocaleDateString([],{month:'short',day:'numeric'}):'No data';
const defaultDashboardPreferences={mode:'auto',siteIds:null,from:'',to:'',kpis:['sites','planted','survival','alerts','plantings','checks'],charts:['temperature','level']};
function loadDashboardPreferences(role=state.role){
  try{
    const saved=JSON.parse(localStorage.getItem(`miko_dashboard_${role||'guest'}`)||'null');
    if(!saved||typeof saved!=='object')return {...defaultDashboardPreferences};
    return {...defaultDashboardPreferences,...saved,
      siteIds:Array.isArray(saved.siteIds)?saved.siteIds:null,
      kpis:Array.isArray(saved.kpis)?saved.kpis:defaultDashboardPreferences.kpis,
      charts:Array.isArray(saved.charts)?saved.charts:defaultDashboardPreferences.charts};
  }catch{return {...defaultDashboardPreferences}}
}
state.dashboardPreferences=loadDashboardPreferences();
const themeMedia=window.matchMedia('(prefers-color-scheme: dark)');
let themePreference='system';
try{const savedTheme=localStorage.getItem('miko_theme');if(['light','dark','system'].includes(savedTheme))themePreference=savedTheme}catch{}
function applyTheme(preference,persist=false){
  themePreference=preference;
  const dark=preference==='dark'||(preference==='system'&&themeMedia.matches);
  document.documentElement.dataset.theme=dark?'dark':'light';
  document.documentElement.dataset.themePreference=preference;
  document.querySelectorAll('[data-theme-choice]').forEach(button=>{
    button.setAttribute('aria-checked',String(button.dataset.themeChoice===preference));
    button.classList.toggle('selected',button.dataset.themeChoice===preference);
  });
  const meta=document.querySelector('meta[name="theme-color"]');
  if(meta)meta.content=dark?'#102f2b':'#f3f6f2';
  if(persist)try{localStorage.setItem('miko_theme',preference)}catch{toast('Could not save appearance preference on this device',true)}
}
function closeThemeMenus(){
  document.querySelectorAll('.theme-menu').forEach(menu=>menu.hidden=true);
  document.querySelectorAll('.theme-trigger').forEach(button=>button.setAttribute('aria-expanded','false'));
}
applyTheme(themePreference);
if(themeMedia.addEventListener)themeMedia.addEventListener('change',()=>{if(themePreference==='system')applyTheme('system')});
else if(themeMedia.addListener)themeMedia.addListener(()=>{if(themePreference==='system')applyTheme('system')});

async function api(path,opt={}){const headers={...(opt.headers||{})};if(state.token)headers.Authorization='Bearer '+state.token;if(opt.body&&!headers['Content-Type'])headers['Content-Type']='application/json';let r;try{r=await fetch(path,{...opt,headers})}catch(error){const networkError=new Error('The server could not be reached. Check the connection and try again.');networkError.network=true;throw networkError}const t=await r.text();if(r.headers.get('content-type')?.includes('text/csv')){if(!r.ok){const error=new Error('Report export failed');error.status=r.status;throw error}return t}let d={};if(t){try{d=JSON.parse(t)}catch{if(r.ok)throw new Error('The server returned an invalid response')}}if(!r.ok){const error=new Error(d.error||`Request failed (${r.status})`);error.status=r.status;throw error}return d}
function openDraftDatabase(){return new Promise((resolve,reject)=>{if(!('indexedDB'in window)){reject(new Error('This browser does not support offline storage'));return}const request=indexedDB.open('mikokonect-offline',2);request.onupgradeneeded=()=>{if(!request.result.objectStoreNames.contains('drafts'))request.result.createObjectStore('drafts',{keyPath:'id'});if(!request.result.objectStoreNames.contains('sites'))request.result.createObjectStore('sites',{keyPath:'id'})};request.onsuccess=()=>resolve(request.result);request.onerror=()=>reject(request.error||new Error('Offline storage could not be opened'))})}
async function cacheSites(sites){const database=await openDraftDatabase();return new Promise((resolve,reject)=>{const transaction=database.transaction('sites','readwrite'),store=transaction.objectStore('sites');store.clear();for(const site of sites)store.put({...site,cachedAt:new Date().toISOString()});transaction.oncomplete=()=>{database.close();resolve()};transaction.onerror=()=>{database.close();reject(transaction.error||new Error('Site information could not be cached for offline entry'))}})}
async function readCachedSites(){const database=await openDraftDatabase();return new Promise((resolve,reject)=>{const transaction=database.transaction('sites','readonly'),request=transaction.objectStore('sites').getAll();request.onsuccess=()=>{database.close();resolve(request.result)};request.onerror=()=>{database.close();reject(request.error||new Error('Cached site information could not be loaded'))}})}
async function saveDraft(draft){const database=await openDraftDatabase();return new Promise((resolve,reject)=>{const transaction=database.transaction('drafts','readwrite');transaction.objectStore('drafts').put(draft);transaction.oncomplete=()=>{database.close();resolve()};transaction.onerror=()=>{database.close();reject(transaction.error||new Error('Offline record could not be saved'))};transaction.onabort=()=>{database.close();reject(transaction.error||new Error('Offline record could not be saved'))}})}
async function removeDraft(id){const database=await openDraftDatabase();return new Promise((resolve,reject)=>{const transaction=database.transaction('drafts','readwrite');transaction.objectStore('drafts').delete(id);transaction.oncomplete=()=>{database.close();resolve()};transaction.onerror=()=>{database.close();reject(transaction.error||new Error('Offline record could not be updated'))}})}
async function readDrafts(){const database=await openDraftDatabase();return new Promise((resolve,reject)=>{const transaction=database.transaction('drafts','readonly'),request=transaction.objectStore('drafts').getAll();request.onsuccess=()=>{database.close();resolve(request.result.sort((a,b)=>a.created.localeCompare(b.created)))};request.onerror=()=>{database.close();reject(request.error||new Error('Offline records could not be loaded'))}})}
async function loadOfflineDrafts(){const drafts=await readDrafts();let legacy=[];try{legacy=JSON.parse(localStorage.getItem('miko_drafts')||'[]')}catch(error){throw new Error('Previously saved offline records could not be read')}if(Array.isArray(legacy)&&legacy.length){for(const draft of legacy){if(!draft||!draft.id||!draft.path||!draft.data)continue;await saveDraft({...draft,userId:draft.userId||state.userId||'',role:draft.role||state.role})}localStorage.removeItem('miko_drafts');return await readDrafts()}return drafts}
const newIdempotencyKey=()=>globalThis.crypto?.randomUUID?crypto.randomUUID():`${Date.now()}-${Math.random().toString(16).slice(2)}`;
function toast(msg,error=false){if(msg==='Data refreshed'&&state.dataError)return;const el=app.createElement('div');el.className='toast '+(error?'error':'');el.textContent=msg;app.getElementById('toastRegion').append(el);setTimeout(()=>el.remove(),4200)}
function openModal(html){app.getElementById('modalContent').innerHTML=html;app.getElementById('modal').classList.add('open');app.getElementById('modal').setAttribute('aria-hidden','false')}
function closeModal(){app.getElementById('modal').classList.remove('open');app.getElementById('modal').setAttribute('aria-hidden','true')}
function setHash(view,params=''){location.hash=params?`${view}/${params}`:view}

const modalBrandMark='<svg class="brand-symbol" viewBox="0 0 44 44" aria-hidden="true"><rect class="brand-symbol-bg" x="1" y="1" width="42" height="42" rx="13"/><path class="brand-symbol-line" d="M22 29V17m0 7c-5 0-8-3-9-7 5 0 8 2 9 7Zm0-4c0-5 3-8 8-9 0 5-2 8-8 9Zm0 9-5 4m5-4 5 4m-13-7c2 1 4 1 6 1m10-1c-2 1-4 1-6 1M10 37c2 1 4 1 6 0m2 0c2 1 4 1 6 0m2 0c2 1 4 1 6 0"/></svg>';
function loginModal(){openModal(`<div class="auth-brand">${modalBrandMark}<span><strong>Mikokonect</strong><small>Restoration intelligence</small></span></div><h2>Welcome back</h2><p>Sign in with your account or configured local role PIN.</p><form id="loginForm"><div class="field"><label for="loginEmail">Email</label><input id="loginEmail" name="email" type="email" autocomplete="username"></div><div class="field"><label for="loginPassword">Password</label><input id="loginPassword" name="password" type="password" autocomplete="current-password"></div><div class="field"><label for="pinInput">Local role PIN</label><div style="display:flex;gap:8px"><input id="pinInput" name="pin" type="password" inputmode="numeric" autocomplete="off" maxlength="6"><button id="pinToggle" class="btn btn-secondary" type="button" data-action="toggle-pin">Show</button></div></div><button id="loginSubmit" class="btn btn-primary" type="submit" style="width:100%">Sign in</button></form><button class="btn btn-secondary form-submit" type="button" data-action="open-signup">Create volunteer account</button>`);setTimeout(()=>app.getElementById('loginEmail')?.focus(),50);app.getElementById('loginForm').onsubmit=async e=>{e.preventDefault();const btn=app.getElementById('loginSubmit'),email=app.getElementById('loginEmail').value.trim(),password=app.getElementById('loginPassword').value,pin=app.getElementById('pinInput').value.trim();let credentials;if(email||password){if(!email||!password){toast('Enter both email and password',true);return}credentials={email,password}}else if(/^\d{4,6}$/.test(pin))credentials={pin};else{toast('Enter account credentials or a valid configured PIN',true);return}btn.disabled=true;btn.textContent='Signing in…';try{const r=await api('/api/login',{method:'POST',body:JSON.stringify(credentials)});state.token=r.token;state.role=r.role;state.userId=r.member?.id||'';localStorage.setItem('miko_token',r.token);localStorage.setItem('miko_role',r.role);if(state.userId)localStorage.setItem('miko_user_id',state.userId);else localStorage.removeItem('miko_user_id');closeModal();await showApp();toast(`Signed in as ${r.role}`)}catch(err){toast(err.message,true);btn.disabled=false;btn.textContent='Sign in'}}}
function signupModal(){openModal(`<h2>Create a volunteer account</h2><p>New self-registered accounts receive volunteer permissions. Administrators assign elevated access.</p><form id="signupForm"><div class="field"><label>Name</label><input name="name" maxlength="120" required></div><div class="field"><label>Email</label><input name="email" type="email" required></div><div class="field"><label>Password (12+ characters)</label><input name="password" type="password" minlength="12" autocomplete="new-password" required></div><div class="field"><label>Organization</label><input name="organization" required></div><div class="field"><label>Plantation name</label><input name="plantationName" required></div><div class="field"><label>Plantation location</label><input name="plantationLocation" required></div><button class="btn btn-primary form-submit" type="submit">Create account</button></form>`);app.getElementById('signupForm').onsubmit=async event=>{event.preventDefault();const form=event.currentTarget,button=form.querySelector('button[type="submit"]');button.disabled=true;try{const data=Object.fromEntries(new FormData(form));await api('/api/signup',{method:'POST',body:JSON.stringify(data)});loginModal();toast('Account created. Sign in with your email and password.')}catch(error){toast(error.message,true);button.disabled=false}}}

function showPublic(){app.getElementById('publicNav').hidden=false;app.getElementById('publicView').hidden=false;app.getElementById('appShell').hidden=true}
async function showApp(){app.getElementById('publicNav').hidden=true;app.getElementById('publicView').hidden=true;app.getElementById('appShell').hidden=false;app.getElementById('roleLabel').textContent=state.role.charAt(0).toUpperCase()+state.role.slice(1);app.getElementById('avatarText').textContent=state.role[0].toUpperCase();state.dashboardPreferences=loadDashboardPreferences();try{state.drafts=await loadOfflineDrafts()}catch(error){toast(error.message,true)}applyRole();await loadData();navigateFromHash();if(!liveRefreshTimer)liveRefreshTimer=setInterval(()=>{if(navigator.onLine)loadData(false)},60000);updateNetwork(false)}
function applyRole(){document.querySelectorAll('[data-role]').forEach(el=>{el.hidden=!el.dataset.role.split(',').includes(state.role)})}
async function loadData(render=true){
  try{
    const reportQuery=new URLSearchParams(Object.fromEntries(Object.entries(state.reportFilters).filter(([,value])=>value)));
    const [sites,alerts,devices,reports]=await Promise.all([
      api('/api/sites'),api('/api/alerts'),api('/api/devices'),
      api(`/api/reports${reportQuery.toString()?`?${reportQuery}`:''}`)
    ]);
    state.sites=sites;state.alerts=alerts;state.devices=devices;state.reports=reports;state.sitesStale=false;state.dataError=null;
    try{await cacheSites(sites)}catch(error){toast(error.message,true)}
    app.getElementById('alertCount').textContent=alerts.length;app.getElementById('notificationDot').hidden=!alerts.length;
    if(render||!app.querySelector('#dashboardSettings[open]'))await renderView();
    return true;
  }catch(error){
    state.dataError=error.message;
    if(error.network||error.status>=500){
      try{const cached=await readCachedSites();if(cached.length){state.sites=cached;state.sitesStale=true}}
      catch(cacheError){toast(cacheError.message,true)}
    }
    if(!error.message.includes('role')&&!error.message.includes('allowed'))toast(error.message,true);
    if(render)await renderView();
    return false;
  }
}

function shellHead(title,sub,actions=''){return `<div class="page-head"><div><span class="eyebrow">Mikokonect workspace</span><h1>${title}</h1><p>${sub}</p></div><div class="page-actions">${actions}</div></div>`}
function statusClass(status){return status==='red'?'red':status==='amber'?'amber':'green'}

function chartSvg(readings,key,color='#1d9b70',label='Index'){const vals=(readings||[]).filter(r=>r[key]!=null).map(r=>Number(r[key])).filter(Number.isFinite);if(!vals.length)return'<div class="empty-state">No historical readings for this measure</div>';const w=700,h=220,p=18,min=Math.min(...vals),max=Math.max(...vals),span=max-min||1,pts=vals.map((v,i)=>[p+i*(w-p*2)/Math.max(vals.length-1,1),h-p-(v-min)/span*(h-p*2)]);const line=pts.map(p=>p.join(',')).join(' ');const area=`${pts[0][0]},${h-p} ${line} ${pts.at(-1)[0]},${h-p}`;let grids='';for(let i=0;i<5;i++){const y=p+i*(h-p*2)/4;grids+=`<line class="chart-grid" x1="${p}" y1="${y}" x2="${w-p}" y2="${y}"/>`}return`<svg class="chart-svg" viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" aria-label="${esc(label)} trend"><defs><linearGradient id="areaFade" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${color}" stop-opacity=".25"/><stop offset="1" stop-color="${color}" stop-opacity="0"/></linearGradient></defs>${grids}<polygon points="${area}" fill="url(#areaFade)"/><polyline class="chart-line" points="${line}" stroke="${color}"/></svg>`}

function readingState(reading){
  if(!reading) return {label:'Unavailable',className:'unavailable-note'};
  const age=(Date.now()-new Date(reading.ts).getTime())/36e5;
  if(!Number.isFinite(age)) return {label:'Unavailable',className:'unavailable-note'};
  if(age>6) return {label:'Stale',className:'stale-note'};
  return {label:'Current',className:''};
}
function dataModeBadge(site){
  const demo=site?.dataMode==='demonstration'||/\(demo\)/i.test(site?.name||'');
  return `<span class="data-badge ${demo?'demo':'field'}">${demo?'Demonstration':'Field data'}</span>`;
}

function dashboardSettings(data,prefs){
  if(state.role!=='lead')return '';
  const source=prefs.mode==='live'?'field':prefs.mode==='demonstration'?'demonstration':data.sourceMode==='demonstration'?'demonstration':'field';
  const options=state.sites.filter(site=>site.dataMode===source);
  const chosen=prefs.siteIds===null?null:new Set(prefs.siteIds);
  const allChecked=chosen===null;
  const siteChecks=options.map(site=>`<label class="dashboard-check"><input type="checkbox" name="siteIds" value="${esc(site.id)}" ${chosen===null||chosen.has(site.id)?'checked':''}><span>${esc(site.name)}</span></label>`).join('');
  const kpis=[['sites','Monitoring sites'],['planted','Seedlings planted'],['survival','Recorded survival'],['alerts','Active alerts'],['plantings','Planting records'],['checks','Condition checks']];
  const charts=[['temperature','Temperature trend'],['level','Water-level trend']];
  return `<details class="dashboard-settings" id="dashboardSettings"><summary class="btn btn-secondary">Dashboard settings</summary><form id="dashboardFilters"><div class="dashboard-settings-grid"><label class="field"><span>Data source</span><select name="mode" class="search-input"><option value="auto" ${prefs.mode==='auto'?'selected':''}>Automatic fallback</option><option value="live" ${prefs.mode==='live'?'selected':''}>Live field data</option><option value="demonstration" ${prefs.mode==='demonstration'?'selected':''}>Demonstration data</option></select></label><div class="field"><span>Monitoring sites</span><label class="dashboard-check"><input type="checkbox" name="allSites" ${allChecked?'checked':''}><span>All sites in this source</span></label><div id="dashboardSiteOptions" class="dashboard-site-options">${siteChecks||'<small class="muted">No sites available for this source.</small>'}</div></div><label class="field"><span>From</span><input class="search-input" type="date" name="from" value="${esc(prefs.from)}"></label><label class="field"><span>To</span><input class="search-input" type="date" name="to" value="${esc(prefs.to)}"></label></div><fieldset class="dashboard-visible"><legend>Visible KPI cards</legend>${kpis.map(([key,label])=>`<label class="dashboard-check"><input type="checkbox" name="kpis" value="${key}" ${prefs.kpis.includes(key)?'checked':''}><span>${label}</span></label>`).join('')}</fieldset><fieldset class="dashboard-visible"><legend>Visible charts</legend>${charts.map(([key,label])=>`<label class="dashboard-check"><input type="checkbox" name="charts" value="${key}" ${prefs.charts.includes(key)?'checked':''}><span>${label}</span></label>`).join('')}</fieldset><div class="dashboard-settings-actions"><button class="btn btn-primary" type="submit">Apply filters</button></div></form></details>`;
}
function dashboardMetricCard(label,value,note){return `<div class="card stat-card"><span class="stat-label">${label}</span><strong>${value}</strong><small>${note}</small></div>`}
function metricReadingCard(title,metric,unit,isDemo){
  const reading=metric?{ts:metric.reportedAt}:null,stateText=readingState(reading);
  const status=isDemo?'SIMULATED · DEMONSTRATION DATA':reading?(stateText.label==='Stale'?'OFFLINE / STALE':'LIVE DATA'):'NO DATA';
  const value=metric?Number(metric.value).toLocaleString([],{maximumFractionDigits:2}):'—';
  const coverage=metric&&metric.siteCount>1?`${metric.sitesReporting} of ${metric.siteCount} selected sites reporting`:metric?'Latest available measurement':'No suitable sensor records';
  return `<div class="card stat-card reading-card"><div class="reading-card-top"><span class="stat-label">${title}</span><span class="data-badge ${isDemo?'demo':'field'}">${isDemo?'SIMULATED':'FIELD'}</span></div><div class="reading-value"><strong>${value}</strong><span>${metric?unit:''}</span></div><div class="reading-meta ${reading?stateText.className:'unavailable-note'}">${status} · ${metric?date(metric.reportedAt):'No reading available'}</div><small class="reading-coverage">${coverage}</small></div>`;
}
function recentActivity(data){
  const items=[
    ...data.plantings.map(item=>({site:item.site,ts:`${item.date}T00:00:00Z`,text:`${fmt(item.number)} ${item.species||'unidentified'} seedlings planted`})),
    ...data.visits.map(item=>({site:item.site,ts:item.ts,text:`Condition check: ${fmt(item.alive)} alive of ${fmt(item.checked)} checked${item.notes?` · ${item.notes}`:''}`} )),
    ...(data.reports||[]).map(item=>({site:item.site,ts:item.ts,text:`${item.type||'Field'} report${item.observations?`: ${item.observations}`:''}`}))
  ].sort((a,b)=>new Date(b.ts)-new Date(a.ts)).slice(0,5);
  if(!items.length)return '<div class="empty-state">No field activities in this selection and date range.</div>';
  return items.map(item=>`<div class="activity-row"><span class="activity-dot"></span><div><strong>${esc(item.text)}</strong><small>${esc(data.sites.find(site=>site.id===item.site)?.name||item.site)} · ${date(item.ts)}</small></div></div>`).join('');
}
async function dashboard(){
  const prefs=state.dashboardPreferences||loadDashboardPreferences();
  const params=new URLSearchParams({mode:prefs.mode||'auto'});
  if(prefs.siteIds!==null)params.set('siteIds',prefs.siteIds.join(','));
  if(prefs.from)params.set('from',prefs.from);
  if(prefs.to)params.set('to',prefs.to);
  let data;
  try{data=await api(`/api/dashboard?${params}`);if(!data||!data.summary||!Array.isArray(data.sites)||!Array.isArray(data.readings))throw new Error('The dashboard response is incomplete');state.dashboardData=data;state.dataError=null}
  catch(error){state.dataError=error.message;return shellHead('Monitoring overview','Live field data, clearly separated from demonstration information.',`<button class="btn btn-secondary" type="button" data-action="refresh">Retry</button>`)+`<div class="card dashboard-error" role="alert"><strong>Dashboard data could not be loaded.</strong><span>${esc(error.message)}</span><small>Values are not being replaced with zeros. Check the connection and retry.</small></div>`}
  const summary=data.summary,sites=data.sites,alerts=data.alerts,devices=data.devices;
  const isDemo=data.sourceMode==='demonstration';
  const hasRecords=data.readings.length+data.plantings.length+data.visits.length+(data.reports||[]).length>0;
  const sourceLabel=!hasRecords?'NO DATA':isDemo?'DEMONSTRATION DATA · SIMULATED':'LIVE DATA';
  const sourceClass=!hasRecords?'none':isDemo?'demo':'field';
  const visible=prefs.kpis;
  const cards=[];
  if(visible.includes('sites'))cards.push(dashboardMetricCard('Monitoring sites',fmt(summary.siteCount),'In the selected site scope'));
  if(visible.includes('planted'))cards.push(dashboardMetricCard('Seedlings planted',summary.plantingRecords?fmt(summary.planted):'—',summary.plantingRecords?`Across ${fmt(summary.plantingRecords)} planting records`:'No planting records available'));
  if(visible.includes('survival'))cards.push(dashboardMetricCard('Recorded survival',summary.survivalRate==null?'—':`${summary.survivalRate}%`,summary.checked?`${fmt(summary.alive)} alive / ${fmt(summary.checked)} checked`:'No condition checks available'));
  if(visible.includes('alerts'))cards.push(dashboardMetricCard('Active alerts',fmt(alerts.length),`${alerts.filter(alert=>alert.level==='red').length} critical · selected sites`));
  if(visible.includes('plantings'))cards.push(dashboardMetricCard('Planting records',summary.plantingRecords?fmt(summary.plantingRecords):'—',summary.plantingRecords?`${Object.keys(summary.speciesDistribution).length} species represented`:'No planting records available'));
  if(visible.includes('checks'))cards.push(dashboardMetricCard('Condition checks',summary.conditionChecks?fmt(summary.conditionChecks):'—',summary.conditionChecks?'Within the selected date range':'No condition checks available'));
  const kpiMarkup=cards.length?`<section class="grid-4 dashboard-kpis">${cards.join('')}</section>`:'';
  const chartMarkup=[];
  if(prefs.charts.includes('temperature'))chartMarkup.push(`<div class="card chart-card"><div class="card-head"><div><h2>Water temperature trend</h2><small>${esc(data.sites.length===1?data.sites[0].name:'Selected monitoring sites')}</small></div><span class="data-badge ${isDemo?'demo':'field'}">${isDemo?'SIMULATED':'FIELD'}</span></div><div class="chart-wrap">${chartSvg(data.readings,'temp_c','#1d9b70','Water temperature')}</div><small class="chart-caption">${summary.readingCounts?.temperature??data.readings.filter(reading=>reading.temp_c!=null).length} historical measurements in range</small></div>`);
  if(prefs.charts.includes('level'))chartMarkup.push(`<div class="card chart-card"><div class="card-head"><div><h2>Water-level trend</h2><small>${esc(data.sites.length===1?data.sites[0].name:'Selected monitoring sites')}</small></div><span class="data-badge ${isDemo?'demo':'field'}">${isDemo?'SIMULATED':'FIELD'}</span></div><div class="chart-wrap">${chartSvg(data.readings,'level_cm','#18384a','Water level')}</div><small class="chart-caption">${summary.readingCounts?.waterLevel??data.readings.filter(reading=>reading.level_cm!=null).length} historical measurements in range</small></div>`);
  const period=prefs.from||prefs.to?`${prefs.from||'Beginning'} — ${prefs.to||'Today'}`:'All available dates';
  const connected=devices.filter(device=>device.lastSeen&&device.hoursAgo<=6).length;
  const species=Object.entries(summary.speciesDistribution).sort((a,b)=>b[1]-a[1]).slice(0,4);
  const speciesContent=species.length?species.map(([name,count])=>`<div class="species-row"><span>${esc(name)}</span><strong>${fmt(count)}</strong></div>`).join(''):'<div class="empty-state">No species records available.</div>';
  const summaryMode=isDemo?'<span class="data-badge demo">DEMO · SIMULATED</span>':'<span class="data-badge field">LIVE FIELD DATA</span>';
  return shellHead('Monitoring overview','Environmental conditions and restoration progress from a consistent site and date selection.',`<span class="dashboard-source ${sourceClass}">${sourceLabel}</span>${dashboardSettings(data,prefs)}<button class="btn btn-secondary" type="button" data-action="refresh">Refresh</button>`)+
    `<div class="dashboard-context">${summaryMode}<span>${fmt(sites.length)} selected site${sites.length===1?'':'s'} · ${esc(period)}</span>${!hasRecords?'<span class="no-data-label">No suitable records are available for this selection.</span>':''}</div>`+
    `${kpiMarkup}<section class="reading-grid dashboard-readings">${metricReadingCard('Latest water temperature',summary.temperature,'°C',isDemo)}${metricReadingCard('Latest water level',summary.waterLevel,'cm',isDemo)}</section>`+
    `${chartMarkup.length?`<section class="grid-2 dashboard-charts">${chartMarkup.join('')}</section>`:''}`+
    `<section class="grid-2 dashboard-lower"><div class="card"><div class="card-head"><div><h2>Recent alerts</h2><small>Current conditions across selected sites</small></div><button class="btn btn-secondary" type="button" data-view="alerts">View all</button></div><div class="card-body">${renderAlerts(alerts.slice(0,5))}</div></div><div class="card"><div class="card-head"><div><h2>Recent field activity</h2><small>Records in the selected date range</small></div><span class="status-pill status-${connected?'green':'amber'}">${connected} devices reporting</span></div><div class="card-body">${recentActivity(data)}</div></div></section>`+
    `<section class="grid-2 dashboard-lower"><div class="card"><div class="card-head"><h2>Selected monitoring sites</h2><button class="btn btn-secondary" type="button" data-view="sites">View sites</button></div><div class="card-body">${renderMiniSites(sites.slice(0,6))}</div></div><div class="card"><div class="card-head"><h2>Species distribution</h2><small>Seedlings planted in the selected date range</small></div><div class="card-body">${speciesContent}</div></div></section>`;
}

function renderAlerts(alerts){if(!alerts.length)return'<div class="empty-state">No active alerts</div>';return alerts.map(a=>`<div class="alert-row"><div class="alert-icon ${a.level}">${a.level==='red'?'!':'i'}</div><div><button class="alert-site-link" type="button" data-site="${esc(a.site)}">${esc(a.name)}</button><small>${esc(a.text)}</small></div><span class="status-pill status-${a.level}">${a.level==='red'?'Critical':'Watch'}</span>${state.role==='lead'&&a.id?`<button class="btn btn-secondary" type="button" data-resolve-alert="${esc(a.id)}">Resolve</button>`:''}</div>`).join('')}
function renderMiniSites(sites){if(!sites.length)return'<div class="empty-state">No sites available</div>';return sites.map(s=>`<div class="mini-site-row"><button type="button" class="mini-site-link" data-site="${esc(s.id)}">${esc(s.name)}</button><span class="status-pill status-${statusClass(s.status)}">${s.status==='green'?'Healthy':s.status==='amber'?'Watch':'Critical'}</span></div>`).join('')}

async function sitesView(){
  const q=(app.getElementById('siteSearch')?.value||'').toLowerCase();
  const status=app.getElementById('siteFilter')?.value||'';
  const filtered=state.sites.filter(s=>(!q||`${s.id} ${s.name}`.toLowerCase().includes(q))&&(!status||s.status===status));
  const actions=state.role==='lead'?'<button class="btn btn-primary" type="button" data-action="add-site">Add monitoring site</button>':'';
  return shellHead('Monitoring sites','Explore registered restoration sites and their latest reported conditions.',actions)+
  `<div class="toolbar site-toolbar"><input id="siteSearch" class="search-input" value="${esc(q)}" aria-label="Search monitoring sites" placeholder="Search sites"><select id="siteFilter" class="search-input" aria-label="Filter sites by status"><option value="">All statuses</option><option value="green" ${status==='green'?'selected':''}>Healthy</option><option value="amber" ${status==='amber'?'selected':''}>Watch</option><option value="red" ${status==='red'?'selected':''}>Critical</option></select></div>
  <section class="site-list">${filtered.length?filtered.map(s=>{
    const rate=s.survival?.rate,reading=readingState(s.latest);
    return `<article class="card site-card"><div class="site-card-head"><div><h3>${esc(s.name)}</h3><small class="record-id">${esc(s.id)}</small></div><span class="status-pill status-${statusClass(s.status)}">${s.status==='green'?'Healthy':s.status==='amber'?'Watch':'Critical'}</span></div><div class="site-card-tags">${dataModeBadge(s)}<span class="reading-meta ${reading.className}">${reading.label}</span></div><div class="site-meta"><div><span>Field survival</span><strong>${rate??'—'}${rate!=null?'%':''}</strong></div><div><span>Seedlings planted</span><strong>${fmt(s.survival?.planted)}</strong></div><div><span>Water temperature</span><strong>${s.latest?.temp_c!=null?`${s.latest.temp_c} °C`:'—'}</strong></div><div><span>Water level</span><strong>${s.latest?.level_cm!=null?`${s.latest.level_cm} cm`:'—'}</strong></div></div><div class="site-progress-label"><span>Latest check survival</span><strong>${rate==null?'No check':`${rate}%`}</strong></div><div class="progress"><i style="width:${Math.max(0,Math.min(100,rate||0))}%"></i></div><div class="site-card-actions"><button class="btn btn-secondary site-open-btn" type="button" data-site="${esc(s.id)}">View site details <span aria-hidden="true">→</span></button>${state.role==='lead'?`<button class="btn btn-secondary" type="button" data-action="edit-site" data-site="${esc(s.id)}">Edit</button><button class="btn btn-danger" type="button" data-delete-site="${esc(s.id)}">Delete</button>`:''}</div></article>`
  }).join(''):'<div class="card empty-state">No matching monitoring sites</div>'}</section>`
}

async function siteDetail(id){
const site=state.sites.find(s=>s.id===id);
if(!site){toast('Site not found',true);return shellHead('Site details','The requested site is unavailable','')}
let readings=[],records={plantings:[],visits:[]};
try{[readings,records]=await Promise.all([api(`/api/sites/${encodeURIComponent(id)}/readings?days=14`),api(`/api/sites/${encodeURIComponent(id)}/records`)])}catch(e){toast(e.message,true)}
const edit=state.role==='lead'?`<button class="btn btn-secondary" type="button" data-action="edit-site" data-site="${esc(id)}">Edit site</button>`:'';
const latlon=state.role==='lead'?`${site.lat}, ${site.lon}`:`${site.lat}, ${site.lon} (rounded)`;
const dotStyle=`left:${30+(Math.abs(site.lon)%15)*2.5}%;top:${25+(Math.abs(site.lat)%12)*3}%`;
const stateText=readingState(site.latest);
return shellHead(site.name,`${site.id} · ${latlon}`,edit)+`<div style="margin-bottom:14px">${dataModeBadge(site)} <span class="reading-meta ${stateText.className}">${stateText.label} reading · ${site.latest?.ts?date(site.latest.ts):'No sensor reading available'}</span></div><section class="grid-4"><div class="card stat-card"><span class="stat-label">Field survival</span><strong>${site.survival?.rate??'—'}${site.survival?.rate!=null?'%':''}</strong><small>${site.survival?.alive!=null?`${fmt(site.survival.alive)} alive / ${fmt(site.survival.checked)} checked`:'No field check yet'}</small></div><div class="card stat-card"><span class="stat-label">Planted</span><strong>${fmt(site.survival?.planted)}</strong><small>Planting records</small></div><div class="card stat-card"><span class="stat-label">Latest temperature</span><strong>${site.latest?.temp_c!=null?site.latest.temp_c+' °C':'—'}</strong><small>${stateText.label}</small></div><div class="card stat-card"><span class="stat-label">Latest water level</span><strong>${site.latest?.level_cm!=null?site.latest.level_cm+' cm':'—'}</strong><small>${stateText.label}</small></div></section><section class="grid-2" style="margin-top:14px"><div class="card"><div class="card-head"><h2>Temperature trend</h2>${dataModeBadge(site)}</div><div class="chart-wrap">${chartSvg(readings,'temp_c','#1d9b70','Water temperature')}<small class="reading-meta">Unit: degrees Celsius</small></div></div><div class="card"><div class="card-head"><h2>Water-level trend</h2>${dataModeBadge(site)}</div><div class="chart-wrap">${chartSvg(readings,'level_cm','#18384a','Water level')}<small class="reading-meta">Unit: centimetres</small></div></div></section><section class="grid-2" style="margin-top:14px"><div class="card"><div class="card-head"><h2>Location</h2></div><div class="map"><i class="map-dot ${statusClass(site.status)}" style="${dotStyle}"></i></div></div><div class="card"><div class="card-head"><h2>Device status</h2></div><div class="card-body"><dl class="device-card" style="padding:0"><dt>Battery</dt><dd>${site.latest?.batt_pct!=null?site.latest.batt_pct+'%':'—'}</dd><dt>Last reading</dt><dd>${site.latest?.ts?date(site.latest.ts):'No data'}</dd></dl></div></div></section><section class="grid-2" style="margin-top:14px"><div class="card"><div class="card-head"><h2>Planting records</h2></div><div class="table-wrap">${recordsTable(records.plantings,'plantings')}</div></div><div class="card"><div class="card-head"><h2>Condition checks</h2></div><div class="table-wrap">${recordsTable(records.visits,'visits')}</div></div></section>`}

async function plantingsView(){
  const all=[];
  if(!navigator.onLine||state.sitesStale){const actions=state.role==='guide'?'':`<button class="btn btn-primary" type="button" data-action="add-planting">Add planting</button>`;return shellHead('Planting records','Historical records are unavailable offline; new entries can be queued on this device.',actions)+'<div class="card empty-state">Connect to the database to view planting history. Offline submissions remain pending until confirmed by the server.</div>'}
  for(const s of state.sites){const r=await api(`/api/sites/${encodeURIComponent(s.id)}/records`);r.plantings.forEach(p=>all.push({...p,siteName:s.name}))}
  const total=all.reduce((sum,p)=>sum+(Number(p.number)||0),0);
  const speciesCount=new Set(all.map(p=>p.species).filter(Boolean)).size;
  const siteCount=new Set(all.map(p=>p.site)).size;
  const actions=state.role==='guide'?'':`<button class="btn btn-primary" type="button" data-action="add-planting"><span aria-hidden="true">+</span> Add planting</button>`;
  const dateLabel=value=>value?new Date(`${value}T00:00:00`).toLocaleDateString([],{year:'numeric',month:'short',day:'numeric'}):'—';
  return shellHead('Planting records','A field ledger of restoration work recorded across monitored sites.',actions)+
  `<section class="grid-3 records-summary"><div class="card stat-card"><span class="stat-label">Seedlings recorded</span><strong>${fmt(total)}</strong><small>From ${fmt(all.length)} planting entries</small></div><div class="card stat-card"><span class="stat-label">Species documented</span><strong>${fmt(speciesCount)}</strong><small>Distinct recorded species</small></div><div class="card stat-card"><span class="stat-label">Sites represented</span><strong>${fmt(siteCount)}</strong><small>Sites with planting records</small></div></section>
  <section class="records-panel card"><div class="records-panel-head"><div><h2>Planting ledger</h2><p>Search by site, species or planting method.</p></div><div class="toolbar"><input id="recordSearch" class="search-input" aria-label="Search planting records" placeholder="Search records"><select id="speciesFilter" class="search-input" aria-label="Filter by species"><option value="">All species</option>${[...new Set(all.map(x=>x.species).filter(Boolean))].map(v=>`<option>${esc(v)}</option>`).join('')}</select></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Monitoring site</th><th>Date planted</th><th>Species</th><th>Quantity</th><th>Method</th>${state.role==='lead'?'<th>Actions</th>':''}</tr></thead><tbody>${all.length?all.map(p=>`<tr><td><button class="record-site-link" type="button" data-site="${esc(p.site)}">${esc(p.siteName)}</button><small class="record-id">${esc(p.site)}</small></td><td>${esc(dateLabel(p.date))}</td><td><span class="species-name">${esc(p.species||'Unspecified')}</span></td><td><strong class="quantity-cell">${fmt(p.number)}</strong></td><td>${esc(p.method||'—')}</td>${state.role==='lead'?`<td><button class="btn btn-secondary" type="button" data-edit-record="plantings" data-id="${esc(p.id)}">Edit</button> <button class="btn btn-danger" type="button" data-delete="plantings" data-id="${esc(p.id)}">Delete</button></td>`:''}</tr>`).join(''):`<tr><td colspan="${state.role==='lead'?6:5}"><div class="empty-state">No planting records yet. Recorded planting entries will appear here.</div></td></tr>`}</tbody></table></div></section>`
}

async function conditionsView(){
  const all=[];
  if(!navigator.onLine||state.sitesStale){const actions=state.role==='guide'?'':`<button class="btn btn-primary" type="button" data-action="add-condition">Add condition check</button>`;return shellHead('Condition checks','Historical records are unavailable offline; new observations can be queued on this device.',actions)+'<div class="card empty-state">Connect to the database to view condition-check history. Offline submissions remain pending until confirmed by the server.</div>'}
  for(const s of state.sites){const r=await api(`/api/sites/${encodeURIComponent(s.id)}/records`);r.visits.forEach(v=>all.push({...v,siteName:s.name}))}
  const checked=all.reduce((sum,v)=>sum+(Number(v.checked)||0),0);
  const alive=all.reduce((sum,v)=>sum+(Number(v.alive)||0),0);
  const actions=state.role==='guide'?'':`<button class="btn btn-primary" type="button" data-action="add-condition"><span aria-hidden="true">+</span> Add condition check</button>`;
  return shellHead('Condition checks','Field observations and survival counts submitted by restoration teams.',actions)+
  `<section class="grid-3 records-summary"><div class="card stat-card"><span class="stat-label">Field checks</span><strong>${fmt(all.length)}</strong><small>Recorded visits</small></div><div class="card stat-card"><span class="stat-label">Seedlings checked</span><strong>${fmt(checked)}</strong><small>Sum of reported checked counts</small></div><div class="card stat-card"><span class="stat-label">Reported alive</span><strong>${fmt(alive)}</strong><small>Across recorded visits</small></div></section>
  <section class="records-panel card"><div class="records-panel-head"><div><h2>Field observations</h2><p>Survival counts and notes from site visits.</p></div><div class="toolbar"><input id="recordSearch" class="search-input" aria-label="Search condition records" placeholder="Search observations"></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Monitoring site</th><th>Visit date</th><th>Checked</th><th>Alive</th><th>Dead</th><th>Observations</th>${state.role==='lead'?'<th>Actions</th>':''}</tr></thead><tbody>${all.length?all.map(v=>`<tr><td><button class="record-site-link" type="button" data-site="${esc(v.site)}">${esc(v.siteName)}</button><small class="record-id">${esc(v.site)}</small></td><td>${date(v.ts)}</td><td>${fmt(v.checked)}</td><td><strong class="quantity-cell">${fmt(v.alive)}</strong></td><td>${fmt(v.dead)}</td><td class="observation-cell">${esc(v.notes||'—')}</td>${state.role==='lead'?`<td><button class="btn btn-secondary" type="button" data-edit-record="visits" data-id="${esc(v.id)}">Edit</button> <button class="btn btn-danger" type="button" data-delete="visits" data-id="${esc(v.id)}">Delete</button></td>`:''}</tr>`).join(''):`<tr><td colspan="${state.role==='lead'?7:6}"><div class="empty-state">No condition checks yet. Submitted field visits will appear here.</div></td></tr>`}</tbody></table></div></section>`
}

function recordsTable(rows,kind){if(!rows?.length)return'<div class="empty-state">No records</div>';if(kind==='plantings')return`<table class="data-table"><thead><tr><th>Date</th><th>Species</th><th>Qty</th></tr></thead><tbody>${rows.map(r=>`<tr><td>${esc(r.date)}</td><td>${esc(r.species)}</td><td>${fmt(r.number)}</td></tr>`).join('')}</tbody></table>`;return`<table class="data-table"><thead><tr><th>Date</th><th>Checked</th><th>Alive</th></tr></thead><tbody>${rows.map(r=>`<tr><td>${shortDate(r.ts)}</td><td>${fmt(r.checked)}</td><td>${fmt(r.alive)}</td></tr>`).join('')}</tbody></table>`}

function alertsView(){const critical=state.alerts.filter(a=>a.level==='red').length,watch=state.alerts.filter(a=>a.level==='amber').length;return shellHead('Alerts','Current sensor and restoration conditions that may need attention.',`<button class="btn btn-secondary" type="button" data-action="refresh">Refresh</button>`)+`<section class="grid-2 alert-summary"><div class="card stat-card alert-stat"><span class="stat-label">Critical</span><strong>${critical}</strong><small>Requires prompt review</small></div><div class="card stat-card alert-stat"><span class="stat-label">Watch</span><strong>${watch}</strong><small>Conditions to monitor</small></div></section><div class="card alert-list-card"><div class="card-head"><div><h2>Active conditions</h2><span class="reading-meta">Generated from the latest available records</span></div><span class="status-pill ${critical?'status-red':'status-green'}">${state.alerts.length} active</span></div><div class="card-body">${renderAlerts(state.alerts)}</div></div>`}
async function devicesView(){
  const ds=state.devices;
  return shellHead('Devices','Connectivity and battery status from the latest sensor reports.',state.role==='lead'?'<button class="btn btn-primary" type="button" data-action="add-device">Register device</button>':'')+
  `<section class="device-grid">${ds.length?ds.map(d=>{
    const recent=d.lastSeen&&d.hoursAgo<=6;
    return `<article class="card device-card"><div class="device-card-title"><div><span class="device-kicker">Site-linked hardware</span><h3>${esc(d.name)}</h3></div><span class="status-pill status-${recent?'green':d.lastSeen?'amber':'red'}">${recent?'Reporting':d.lastSeen?'Stale':'No data'}</span></div><div class="device-identifier">Device ID <strong>${esc(d.id)}</strong> · Site <strong>${esc(d.site)}</strong></div><dl><dt>Last communication</dt><dd>${d.lastSeen?date(d.lastSeen):'No report received'}</dd><dt>Battery</dt><dd>${d.batt_pct!=null?`${d.batt_pct}%`:'Not reported'}</dd></dl><button class="btn btn-secondary" type="button" data-site="${esc(d.site)}">View site readings <span aria-hidden="true">→</span></button>${state.role==='lead'?`<button class="btn btn-secondary" type="button" data-action="rotate-device" data-device-id="${esc(d.id)}">Rotate credential</button>`:''}</article>`
  }).join(''):'<div class="card empty-state">No monitoring sites or device reports available.</div>'}</section>`
}
function addDeviceForm(){openModal(`<h2>Register sensor device</h2><p>Create a site-linked device and generate a credential for the ESP32.</p><form id="deviceForm"><div class="field"><label>Monitoring site</label><select name="site" required><option value="">Choose site</option>${state.sites.map(site=>`<option value="${esc(site.id)}">${esc(site.name)}</option>`).join('')}</select></div><div class="field"><label>Device ID (optional)</label><input name="id" maxlength="64" placeholder="Generated if blank"></div><div class="field"><label>Device name</label><input name="name" maxlength="190" value="ESP32 sensor" required></div><button class="btn btn-primary form-submit" type="submit">Register device</button></form>`);app.getElementById('deviceForm').onsubmit=async event=>{event.preventDefault();const form=event.currentTarget,button=form.querySelector('button[type="submit"]');button.disabled=true;try{const result=await api('/api/devices',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form)))});await loadData();showDeviceCredential(result)}catch(error){toast(error.message,true);button.disabled=false}}}
function showDeviceCredential(result){openModal(`<h2>Device credential</h2><p>This credential is shown once. Store it securely in the device configuration; do not share it publicly.</p><div class="field"><label>Device ID</label><input readonly value="${esc(result.device_id)}"></div><div class="field"><label>Credential</label><textarea readonly rows="3">${esc(result.credential)}</textarea></div><p class="reading-meta">${esc(result.warning||'Save this value now. It cannot be retrieved later.')}</p><button class="btn btn-primary form-submit" type="button" data-action="close-modal">Done</button>`)}

function reportsView(){const total=state.sites.reduce((n,s)=>n+(s.survival?.planted||0),0),filters=state.reportFilters;const reportRows=state.reports.length?state.reports.map(report=>`<tr><td>${esc(state.sites.find(site=>site.id===report.site)?.name||report.site)}</td><td>${esc(report.type)}</td><td>${esc(report.observations)}</td><td>${date(report.ts)}</td><td><span class="status-pill status-${report.status==='resolved'?'green':report.status==='reviewed'?'amber':'red'}">${esc(report.status)}</span></td><td>${state.role==='lead'?`<button class="btn btn-secondary" type="button" data-report-status="${esc(report.id)}" data-status="${report.status==='open'?'reviewed':report.status==='reviewed'?'resolved':'open'}">${report.status==='open'?'Review':report.status==='reviewed'?'Resolve':'Reopen'}</button>`:''}</td></tr>`).join(''):'<tr><td colspan="6"><div class="empty-state">No field reports match these filters.</div></td></tr>';return shellHead('Reports & analytics','Review field submissions and compare restoration records.',`<button class="btn btn-primary" type="button" data-action="add-report">Submit field report</button><button class="btn btn-secondary" type="button" data-action="download-csv">Download CSV</button><button class="btn btn-secondary" type="button" onclick="window.print()">Print / PDF</button>`)+`<section class="grid-3"><div class="card stat-card"><span class="stat-label">Planted</span><strong>${fmt(total)}</strong></div><div class="card stat-card"><span class="stat-label">Monitored sites</span><strong>${state.sites.length}</strong></div><div class="card stat-card"><span class="stat-label">Active alerts</span><strong>${state.alerts.length}</strong></div></section><section class="card report-panel"><div class="card-head"><h2>Field reports</h2></div><form id="reportFilters" class="form-grid"><div class="field"><label>Monitoring site</label><select name="site"><option value="">All sites</option>${state.sites.map(site=>`<option value="${esc(site.id)}" ${filters.site===site.id?'selected':''}>${esc(site.name)}</option>`).join('')}</select></div><div class="field"><label>From</label><input type="date" name="from" value="${esc(filters.from)}"></div><div class="field"><label>To</label><input type="date" name="to" value="${esc(filters.to)}"></div><button class="btn btn-secondary" type="submit">Apply filters</button></form><div class="table-wrap"><table class="data-table"><thead><tr><th>Site</th><th>Type</th><th>Observations</th><th>Reported</th><th>Status</th><th>Action</th></tr></thead><tbody>${reportRows}</tbody></table></div></section><section class="card report-panel"><div class="card-head"><h2>Site comparison</h2></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Site</th><th>Planted</th><th>Survival</th><th>Estimated carbon potential</th></tr></thead><tbody>${state.sites.map(s=>`<tr><td>${esc(s.name)}</td><td>${fmt(s.survival?.planted)}</td><td>${s.survival?.rate??'—'}${s.survival?.rate!=null?'%':''}</td><td>${s.carbon?s.carbon.low+' – '+s.carbon.high+' kg CO2e*':'Not enough data'}</td></tr>`).join('')}</tbody></table></div><div class="card-body carbon-note"><small>* Potential estimate only. Placeholder values are not verified, are not a tradable carbon credit, and exclude important soil-carbon and local ecological measurements.</small></div></section>`}
async function adminView(){const [stats,users]=await Promise.all([api('/api/admin/stats'),api('/api/admin/users')]);const cards=Object.entries({users:'Active users',sites:'Monitoring sites',plantings:'Planting records',conditionChecks:'Condition checks',readings:'Sensor readings',devices:'Devices',activeAlerts:'Active alerts',reports:'Field reports'}).map(([key,label])=>`<div class="card stat-card"><span class="stat-label">${label}</span><strong>${fmt(stats[key])}</strong></div>`).join('');const rows=users.map(user=>`<tr><td>${esc(user.name)}</td><td>${esc(user.email||'—')}</td><td><select class="search-input" data-user-role="${esc(user.id)}" ${user.id===state.userId?'disabled':''}><option value="volunteer" ${user.role==='volunteer'?'selected':''}>Volunteer</option><option value="guide" ${user.role==='guide'?'selected':''}>Guide</option><option value="lead" ${user.role==='lead'?'selected':''}>Lead</option></select></td><td><input type="checkbox" data-user-active="${esc(user.id)}" ${Number(user.is_active)?'checked':''} ${user.id===state.userId?'disabled':''} aria-label="Active status for ${esc(user.name)}"></td><td>${date(user.created_at)}</td><td><button class="btn btn-secondary" type="button" data-save-user="${esc(user.id)}" ${user.id===state.userId?'disabled':''}>Save</button></td></tr>`).join('');return shellHead('Administration','Operational statistics and account access management.',`<button class="btn btn-primary" type="button" data-action="add-user">Create account</button>`)+`<section class="grid-4">${cards}</section><section class="card report-panel"><div class="card-head"><h2>User accounts</h2></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Active</th><th>Created</th><th>Action</th></tr></thead><tbody>${rows||'<tr><td colspan="6"><div class="empty-state">No user accounts registered.</div></td></tr>'}</tbody></table></div></section>`}
function addUserForm(){openModal(`<h2>Create account</h2><p>Assign only the access level required for the account.</p><form id="adminUserForm"><div class="field"><label>Name</label><input name="name" maxlength="120" required></div><div class="field"><label>Email</label><input name="email" type="email" required></div><div class="field"><label>Password (12+ characters)</label><input name="password" type="password" minlength="12" required></div><div class="field"><label>Role</label><select name="role"><option value="volunteer">Volunteer</option><option value="guide">Guide</option><option value="lead">Lead</option></select></div><button class="btn btn-primary form-submit" type="submit">Create account</button></form>`);app.getElementById('adminUserForm').onsubmit=async event=>{event.preventDefault();const form=event.currentTarget,button=form.querySelector('button[type="submit"]');button.disabled=true;try{await api('/api/admin/users',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form)))});closeModal();setHash('admin');toast('Account created')}catch(error){toast(error.message,true);button.disabled=false}}}
function addReportForm(){openModal(`<h2>Submit field report</h2><p>Reports are saved to Mikokonect or held securely on this device until connection returns.</p><form id="reportForm"><div class="field"><label>Monitoring site</label><select name="site" required><option value="">Choose site</option>${state.sites.map(site=>`<option value="${esc(site.id)}">${esc(site.name)}</option>`).join('')}</select></div><div class="field"><label>Report type</label><select name="type" required><option value="observation">Observation</option><option value="mortality">Mortality</option><option value="flooding">Flooding</option><option value="environment">Environment</option><option value="challenge">Challenge</option><option value="other">Other</option></select></div><div class="field"><label>Observations</label><textarea name="observations" maxlength="10000" required></textarea></div><button class="btn btn-primary form-submit" type="submit">Submit report</button></form>`);bindOfflineForm('reportForm','report','/api/reports')}

function profileView(){const appearance=themePreference==='system'?'System default':themePreference==='dark'?'Dark':'Light';openModal(`<h2>Account & settings</h2><p>Your current role-based session and appearance preference on this device.</p><div class="profile-details"><div><span>Role</span><strong>${esc(state.role)}</strong></div><div><span>Session</span><strong>${state.token?'Active':'No session'}</strong></div><div><span>Offline drafts</span><strong>${state.drafts.length}</strong></div><div><span>Appearance</span><strong>${appearance}</strong></div></div><button class="btn btn-danger" type="button" data-action="logout" style="width:100%;margin-top:18px">Sign out</button>`)}

function addSiteForm(site=null){openModal(`<h2>${site?'Update':'Add'} monitoring site</h2><p>${site?'Changes will update the existing site.':'Create a site before a device can send readings.'}</p><form id="siteForm"><div class="form-grid"><div class="field"><label for="siteId">Site ID</label><input id="siteId" name="id" value="${esc(site?.id||'')}" ${site?'readonly':''} required></div><div class="field"><label for="siteName">Site name</label><input id="siteName" name="name" value="${esc(site?.name||'')}" required></div><div class="field"><label for="siteLat">Latitude</label><input id="siteLat" name="lat" type="number" step="any" value="${esc(site?.lat||'')}" required></div><div class="field"><label for="siteLon">Longitude</label><input id="siteLon" name="lon" type="number" step="any" value="${esc(site?.lon||'')}" required></div></div><button class="btn btn-primary form-submit" type="submit">${site?'Save changes':'Create site'}</button></form>`);app.getElementById('siteForm').onsubmit=async e=>{e.preventDefault();const b=Object.fromEntries(new FormData(e.target));b.lat=Number(b.lat);b.lon=Number(b.lon);const button=e.target.querySelector('button[type="submit"]');button.disabled=true;try{await api(site?`/api/sites/${encodeURIComponent(site.id)}`:'/api/sites',{method:site?'PUT':'POST',body:JSON.stringify(b)});closeModal();await loadData();toast(site?'Site updated':'Site created')}catch(err){toast(err.message,true);button.disabled=false}}}

function addPlantingForm(){openModal(`<h2>Add planting record</h2><p>Records are saved to the server when connected.</p><form id="plantingForm"><div class="field"><label>Monitoring site</label><select name="site" required><option value="">Choose site</option>${state.sites.map(s=>`<option value="${esc(s.id)}">${esc(s.name)}</option>`).join('')}</select></div><div class="form-grid"><div class="field"><label>Date</label><input name="date" type="date" value="${new Date().toISOString().slice(0,10)}" required></div><div class="field"><label>Seedling quantity</label><input name="number" type="number" min="1" required></div></div><div class="form-grid"><div class="field"><label>Species</label><input name="species" placeholder="e.g. Rhizophora mucronata"></div><div class="field"><label>Planting method</label><input name="method" placeholder="Propagules by hand"></div></div><button class="btn btn-primary form-submit" type="submit">Save planting record</button></form>`);bindOfflineForm('plantingForm','planting','/api/plantings')}
function addConditionForm(){openModal(`<h2>Add condition check</h2><p>Use the latest field count; this check will be compared with planting totals.</p><form id="conditionForm"><div class="field"><label>Monitoring site</label><select name="site" required><option value="">Choose site</option>${state.sites.map(s=>`<option value="${esc(s.id)}">${esc(s.name)}</option>`).join('')}</select></div><div class="form-grid"><div class="field"><label>Checked count</label><input name="checked" type="number" min="0" required></div><div class="field"><label>Alive count</label><input name="alive" type="number" min="0" required></div><div class="field"><label>Dead count</label><input name="dead" type="number" min="0"></div><div class="field"><label>Average height (cm)</label><input name="height_cm" type="number" min="0"></div></div><div class="field"><label>Observations</label><textarea name="notes" placeholder="Weather, damage, growth or field conditions"></textarea></div><button class="btn btn-primary form-submit" type="submit">Save condition check</button></form>`);bindOfflineForm('conditionForm','visit','/api/visits')}

async function editPlantingRecord(id){
  for(const site of state.sites){
    try{
      const records=await api(`/api/sites/${encodeURIComponent(site.id)}/records`);
      const record=records.plantings.find(p=>p.id===id);
      if(!record)continue;
      openModal(`<h2>Edit planting record</h2><form id="editPlantingForm"><div class="field"><label>Monitoring site</label><select name="site" required>${state.sites.map(s=>`<option value="${esc(s.id)}" ${s.id===record.site?'selected':''}>${esc(s.name)}</option>`).join('')}</select></div><div class="form-grid"><div class="field"><label>Date</label><input name="date" type="date" value="${esc(record.date)}" required></div><div class="field"><label>Seedling quantity</label><input name="number" type="number" min="1" value="${esc(record.number)}" required></div></div><div class="form-grid"><div class="field"><label>Species</label><input name="species" value="${esc(record.species||'')}"></div><div class="field"><label>Planting method</label><input name="method" value="${esc(record.method||'')}"></div></div><button class="btn btn-primary form-submit" type="submit">Save changes</button></form>`);
      app.getElementById('editPlantingForm').onsubmit=async e=>{
        e.preventDefault();const b=Object.fromEntries(new FormData(e.target));b.number=Number(b.number);
        try{await api(`/api/records/plantings/${encodeURIComponent(id)}`,{method:'PUT',body:JSON.stringify(b)});closeModal();await loadData();await renderView();toast('Planting record updated')}catch(err){toast(err.message,true)}
      };return;
    }catch(error){toast(error.message,true);return}
  }
  toast('Record not found',true);
}

async function editConditionRecord(id){
  for(const site of state.sites){
    try{
      const records=await api(`/api/sites/${encodeURIComponent(site.id)}/records`);
      const record=records.visits.find(v=>v.id===id);
      if(!record)continue;
      const dateValue=record.ts?new Date(record.ts).toISOString().slice(0,10):new Date().toISOString().slice(0,10);
      openModal(`<h2>Edit condition check</h2><form id="editConditionForm"><div class="field"><label>Monitoring site</label><select name="site" required>${state.sites.map(s=>`<option value="${esc(s.id)}" ${s.id===record.site?'selected':''}>${esc(s.name)}</option>`).join('')}</select></div><div class="form-grid"><div class="field"><label>Date</label><input name="ts" type="date" value="${dateValue}" required></div><div class="field"><label>Checked count</label><input name="checked" type="number" min="0" value="${esc(record.checked)}" required></div><div class="field"><label>Alive count</label><input name="alive" type="number" min="0" value="${esc(record.alive)}" required></div><div class="field"><label>Dead count</label><input name="dead" type="number" min="0" value="${esc(record.dead||0)}"></div></div><div class="field"><label>Observations</label><textarea name="notes">${esc(record.notes||'')}</textarea></div><button class="btn btn-primary form-submit" type="submit">Save changes</button></form>`);
      app.getElementById('editConditionForm').onsubmit=async e=>{
        e.preventDefault();const b=Object.fromEntries(new FormData(e.target));b.checked=Number(b.checked);b.alive=Number(b.alive);b.dead=Number(b.dead);b.ts=`${b.ts}T12:00:00.000Z`;
        if(b.alive>b.checked){toast('Alive count cannot exceed checked count',true);return}
        try{await api(`/api/records/visits/${encodeURIComponent(id)}`,{method:'PUT',body:JSON.stringify(b)});closeModal();await loadData();await renderView();toast('Condition check updated')}catch(err){toast(err.message,true)}
      };return;
    }catch(error){toast(error.message,true);return}
  }
  toast('Record not found',true);
}

function bindOfflineForm(id,type,path){const form=app.getElementById(id);form.onsubmit=async e=>{e.preventDefault();const data=Object.fromEntries(new FormData(e.target));for(const k of ['number','checked','alive','dead','height_cm'])if(data[k])data[k]=Number(data[k]);if(type==='visit'&&Number(data.alive)>Number(data.checked)){toast('Alive count cannot exceed checked count',true);return}const idempotencyKey=newIdempotencyKey();data.idempotencyKey=idempotencyKey;const button=form.querySelector('button[type="submit"]');button.disabled=true;try{if(!navigator.onLine){await savePendingDraft({id:idempotencyKey,type,path,data});closeModal();toast('Saved on this device. Pending synchronization.',false);await renderView();return}await api(path,{method:'POST',body:JSON.stringify(data)});closeModal();await loadData();await renderView();toast('Record uploaded successfully')}catch(error){if(error.network||error.status>=500){try{await savePendingDraft({id:idempotencyKey,type,path,data});closeModal();await renderView();toast('Server unavailable. Record saved on this device for synchronization.',false)}catch(storageError){toast(storageError.message,true)}}else{toast(error.message,true);button.disabled=false}}}}
async function savePendingDraft(draft){const stored={...draft,userId:state.userId||'',role:state.role,created:new Date().toISOString(),status:'pending'};await saveDraft(stored);state.drafts.push(stored)}
async function syncDrafts(){if(!navigator.onLine||!state.token||!state.drafts.length)return;let synced=0;for(const draft of state.drafts){if(draft.role!==state.role||(draft.userId||'')!==(state.userId||''))continue;try{await api(draft.path,{method:'POST',body:JSON.stringify(draft.data)});await removeDraft(draft.id);state.drafts=state.drafts.filter(item=>item.id!==draft.id);synced++}catch(error){if(error.network||error.status>=500)break;if(error.status===401||error.status===403)break;toast(`A saved offline record could not be synchronized: ${error.message}`,true);break}}if(synced){await loadData();await renderView();toast(`${synced} offline record${synced===1?'':'s'} synchronized`)}}

async function renderView(){const hash=location.hash.replace('#','')||state.view;const [view,param]=hash.split('/');state.view=view;document.querySelectorAll('.nav-item').forEach(n=>n.classList.toggle('active',n.dataset.view===view));const main=app.getElementById('appMain');let html='';try{switch(view){case 'dashboard':html=await dashboard();break;case 'sites':html=await sitesView();break;case 'site':html=await siteDetail(param);break;case 'plantings':html=await plantingsView();break;case 'conditions':html=await conditionsView();break;case 'alerts':html=alertsView();break;case 'devices':html=await devicesView();break;case 'reports':html=reportsView();break;case 'admin':html=state.role==='lead'?await adminView():await dashboard();break;default:html=await dashboard()}const banners=(state.sitesStale?'<div class="offline-drafts" role="status">Showing cached site information. Current database information is unavailable; new entries will sync when reconnected.</div>':'')+(state.drafts.length?`<div class="offline-drafts" role="status">${state.drafts.length} record(s) saved on this device and pending synchronization.</div>`:'');main.innerHTML=banners+html;applyRole();bindViewControls(view)}catch(err){main.innerHTML=`<div class="card empty-state">${esc(err.message)}</div>`}}
function bindDashboardFilters(){
  const form=app.getElementById('dashboardFilters');
  if(!form)return;
  const allSites=form.elements.namedItem('allSites');
  const optionHost=app.getElementById('dashboardSiteOptions');
  const selectedMode=()=>form.elements.namedItem('mode').value;
  const setSiteAvailability=()=>optionHost.querySelectorAll('input[name="siteIds"]').forEach(input=>input.disabled=allSites.checked);
  const refreshSiteOptions=(selectAll=false)=>{
    const mode=selectedMode()==='live'?'field':selectedMode()==='demonstration'?'demonstration':state.dashboardData?.sourceMode==='demonstration'?'demonstration':'field';
    const choices=state.sites.filter(site=>site.dataMode===mode);
    optionHost.innerHTML=choices.length?choices.map(site=>`<label class="dashboard-check"><input type="checkbox" name="siteIds" value="${esc(site.id)}" checked><span>${esc(site.name)}</span></label>`).join(''):'<small class="muted">No sites available for this source.</small>';
    if(selectAll)allSites.checked=true;
    setSiteAvailability();
  };
  setSiteAvailability();
  allSites.onchange=setSiteAvailability;
  form.elements.namedItem('mode').onchange=()=>refreshSiteOptions(true);
  optionHost.onchange=()=>{const checks=[...optionHost.querySelectorAll('input[name="siteIds"]')];allSites.checked=checks.length>0&&checks.every(input=>input.checked);setSiteAvailability()};
  form.onsubmit=event=>{
    event.preventDefault();
    const from=form.elements.namedItem('from').value,to=form.elements.namedItem('to').value;
    if(from&&to&&from>to){toast('The start date must be on or before the end date',true);return}
    const next={
      mode:selectedMode(),
      siteIds:allSites.checked?null:[...optionHost.querySelectorAll('input[name="siteIds"]:checked')].map(input=>input.value),
      from,to,
      kpis:[...form.querySelectorAll('input[name="kpis"]:checked')].map(input=>input.value),
      charts:[...form.querySelectorAll('input[name="charts"]:checked')].map(input=>input.value)
    };
    state.dashboardPreferences=next;
    try{localStorage.setItem(`miko_dashboard_${state.role}`,JSON.stringify(next))}
    catch{toast('Could not save dashboard preferences on this device',true)}
    renderView();
  };
}
function bindViewControls(view){const filterRows=()=>{const search=app.getElementById('recordSearch')?.value.toLowerCase()||'';const species=app.getElementById('speciesFilter')?.value||'';app.querySelectorAll('.data-table tbody tr').forEach(row=>{const text=row.textContent.toLowerCase();const matchText=!search||text.includes(search);const matchSpecies=!species||text.includes(species.toLowerCase());row.hidden=!(matchText&&matchSpecies)})};const search=app.getElementById('recordSearch');if(search){search.oninput=filterRows}const species=app.getElementById('speciesFilter');if(species){species.onchange=filterRows}if(view==='dashboard')bindDashboardFilters();if(view==='reports'){const form=app.getElementById('reportFilters');form.onsubmit=async event=>{event.preventDefault();const values=Object.fromEntries(new FormData(form));if(values.from&&values.to&&values.from>values.to){toast('The start date must be on or before the end date',true);return}state.reportFilters=values;await loadData()}}if(view==='sites'){const rerender=()=>renderView();const siteSearch=app.getElementById('siteSearch');if(siteSearch)siteSearch.oninput=rerender;const siteFilter=app.getElementById('siteFilter');if(siteFilter)siteFilter.onchange=rerender}}
function navigateFromHash(){renderView()}

app.addEventListener('click',async e=>{
  const themeChoice=e.target.closest('[data-theme-choice]');
  if(themeChoice){applyTheme(themeChoice.dataset.themeChoice,true);closeThemeMenus();return}
  const nav=e.target.closest('[data-view]');
  if(nav){e.preventDefault();setHash(nav.dataset.view);closeSidebar();return}
  const site=e.target.closest('[data-site]');
  if(site){e.preventDefault();setHash('site',site.dataset.site);return}
  const resolveAlert=e.target.closest('[data-resolve-alert]');
  if(resolveAlert&&state.role==='lead'){try{await api(`/api/alerts/${encodeURIComponent(resolveAlert.dataset.resolveAlert)}/resolve`,{method:'PUT',body:JSON.stringify({})});await loadData();toast('Alert resolved')}catch(error){toast(error.message,true)}return}
  const reportStatus=e.target.closest('[data-report-status]');
  if(reportStatus&&state.role==='lead'){try{await api(`/api/reports/${encodeURIComponent(reportStatus.dataset.reportStatus)}/status`,{method:'PUT',body:JSON.stringify({status:reportStatus.dataset.status})});await loadData();toast('Report status updated')}catch(error){toast(error.message,true)}return}
  const saveUser=e.target.closest('[data-save-user]');
  if(saveUser&&state.role==='lead'){const userId=saveUser.dataset.saveUser,role=app.querySelector(`[data-user-role="${CSS.escape(userId)}"]`),active=app.querySelector(`[data-user-active="${CSS.escape(userId)}"]`);try{await api(`/api/admin/users/${encodeURIComponent(userId)}`,{method:'PUT',body:JSON.stringify({role:role.value,is_active:active.checked})});await renderView();toast('Account access updated')}catch(error){toast(error.message,true)}return}
  const editRecord=e.target.closest('[data-edit-record]');
  if(editRecord&&state.role==='lead'){
    if(editRecord.dataset.editRecord==='plantings')await editPlantingRecord(editRecord.dataset.id);
    else await editConditionRecord(editRecord.dataset.id);
    return;
  }
  const deleteSite=e.target.closest('[data-delete-site]');
  if(deleteSite&&state.role==='lead'){
    openModal(`<h2>Delete monitoring site?</h2><p>This permanently removes the site and its associated field records.</p><button class="btn btn-danger form-submit" type="button" id="confirmDeleteSite">Delete site</button>`);
    app.getElementById('confirmDeleteSite').onclick=async()=>{
      try{await api(`/api/sites/${encodeURIComponent(deleteSite.dataset.deleteSite)}`,{method:'DELETE'});closeModal();await loadData();await renderView();toast('Site deleted')}
      catch(err){toast(err.message,true)}
    };return;
  }
  const action=e.target.closest('[data-action]')?.dataset.action;
  if(action){
    if(action==='open-login')loginModal();
    if(action==='open-signup')signupModal();
    if(action==='open-profile')profileView();
    if(action==='open-notifications')setHash('alerts');
    if(action==='toggle-theme-menu'){const trigger=e.target.closest('.theme-trigger'),menu=trigger.parentElement.querySelector('.theme-menu'),shouldOpen=menu.hidden;closeThemeMenus();menu.hidden=!shouldOpen;trigger.setAttribute('aria-expanded',String(shouldOpen))}
    if(action==='close-modal')closeModal();
    if(action==='toggle-pin'){const input=app.getElementById('pinInput'),button=app.getElementById('pinToggle');if(input&&button){input.type=input.type==='password'?'text':'password';button.textContent=input.type==='password'?'Show':'Hide'}}
    if(action==='logout'){try{if(navigator.onLine)await api('/api/logout',{method:'POST',body:JSON.stringify({})})}catch(error){toast('Signed out on this device. The server session could not be revoked while offline.',true)}state.token='';state.role='';state.userId='';localStorage.removeItem('miko_token');localStorage.removeItem('miko_role');localStorage.removeItem('miko_user_id');closeModal();showPublic();location.hash='landing';toast('Signed out')}
    if(action==='refresh'){await loadData();toast('Data refreshed')}
    if(action==='add-site')addSiteForm();
    if(action==='edit-site')addSiteForm(state.sites.find(s=>s.id===e.target.closest('[data-site]')?.dataset.site));
    if(action==='add-device')addDeviceForm();
    if(action==='rotate-device'){const deviceId=e.target.closest('[data-device-id]')?.dataset.deviceId;if(deviceId)try{const result=await api(`/api/devices/${encodeURIComponent(deviceId)}/rotate`,{method:'POST',body:JSON.stringify({})});showDeviceCredential(result)}catch(error){toast(error.message,true)}}
    if(action==='add-planting')addPlantingForm();
    if(action==='add-condition')addConditionForm();
    if(action==='add-report')addReportForm();
    if(action==='add-user'&&state.role==='lead')addUserForm();
    if(action==='download-csv'){const query=new URLSearchParams(Object.fromEntries(Object.entries(state.reportFilters).filter(([,value])=>value)));api(`/api/report.csv${query.toString()?`?${query}`:''}`,{headers:{Accept:'text/csv'}}).then(csv=>{if(typeof csv==='string'){const blob=new Blob([csv],{type:'text/csv'});const a=app.createElement('a');a.href=URL.createObjectURL(blob);a.download='mikokonect-report.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000)}}).catch(err=>toast(err.message,true))}
    return;
  }
  const del=e.target.closest('[data-delete]');
  if(del&&state.role==='lead'){
    openModal(`<h2>Delete record?</h2><p>This removes the record permanently.</p><button class="btn btn-danger form-submit" type="button" id="confirmDelete">Delete record</button>`);
    app.getElementById('confirmDelete').onclick=async()=>{
      try{await api(`/api/records/${del.dataset.delete}/${del.dataset.id}`,{method:'DELETE'});closeModal();await loadData();await renderView();toast('Record deleted')}
      catch(err){toast(err.message,true)}
    };
  }
});

app.getElementById('modal').addEventListener('click',e=>{if(e.target===e.currentTarget)closeModal()});document.addEventListener('click',e=>{if(!e.target.closest('.theme-control'))closeThemeMenus()});document.addEventListener('keydown',e=>{if(e.key==='Escape'){closeModal();closeThemeMenus()}});
function closeSidebar(){app.getElementById('sidebar').classList.remove('open');app.getElementById('menuBtn').setAttribute('aria-expanded','false');app.getElementById('menuBtn').setAttribute('aria-label','Open navigation')}app.getElementById('menuBtn').onclick=()=>{const s=app.getElementById('sidebar'),open=s.classList.toggle('open');app.getElementById('menuBtn').setAttribute('aria-expanded',String(open));app.getElementById('menuBtn').setAttribute('aria-label',open?'Close navigation':'Open navigation')};

function updateNetwork(refresh=true){const el=app.getElementById('deviceStatus'),bar=app.getElementById('onlineBar');el.className='device-status '+(navigator.onLine?'online':'offline');el.querySelector('span').textContent=navigator.onLine?'Browser online':'Browser offline';bar.className=navigator.onLine?'connection-bar':'connection-bar offline';bar.textContent=navigator.onLine?'':'You are offline. Field drafts will remain on this device.';if(!navigator.onLine&&state.token){state.sitesStale=state.sites.length>0;renderView()}if(navigator.onLine&&refresh&&state.token)syncDrafts().then(()=>loadData()).catch(error=>toast(error.message,true))}window.addEventListener('online',updateNetwork);window.addEventListener('offline',updateNetwork);window.addEventListener('hashchange',()=>{if(state.token)renderView()});

if(state.token){showApp()}else{showPublic();updateNetwork()}

if('serviceWorker' in navigator){
  window.addEventListener('load',()=>navigator.serviceWorker.register('/sw.js').catch(()=>{}));
}
