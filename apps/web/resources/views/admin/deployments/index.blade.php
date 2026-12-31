@extends('layouts/contentNavbarLayout')
@section('title', 'Deployment Center')
@section('content')
<style>
  .deploy-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr));gap:14px}
  .deploy-card {border:1px solid #dfe4ee;border-radius:14px;padding:16px;background:#fff;min-width:0}
  .deploy-card h5 {overflow-wrap:anywhere;margin-bottom:6px}
  .deploy-card code {font-size:.78rem;overflow-wrap:anywhere}
  .deploy-card .deploy-revision {display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:14px 0}
  .deploy-dialog {width:min(540px,calc(100% - 24px));max-height:90dvh;overflow:auto;border:0;border-radius:18px;padding:24px;box-shadow:0 16px 60px #12213b44}
  .deploy-dialog::backdrop {background:#10203880}
  .deploy-pill {display:inline-block;border-radius:30px;background:#edf1f7;color:#354767;padding:5px 10px;font-size:.75rem;font-weight:700}
  .deploy-pill.warn {background:#fff0d5;color:#8c5600}
  .deploy-pill.ok {background:#dff7e9;color:#19643d}
  .deploy-actions {display:flex;flex-wrap:wrap;gap:8px;align-items:center}
  .deploy-jobs li {padding:12px 0;border-bottom:1px solid #e9edf4;overflow-wrap:anywhere}
  .deploy-job-steps {font-size:.8rem;color:#52627b}
  .deploy-dialog input[type=password], .deploy-dialog select {width:100%}
  @media(max-width:575px){.deploy-dialog{padding:18px}.deploy-actions .btn{flex-grow:1}}
</style>
<div class="admin-page">
  <div class="page-heading">
    <div><span class="eyebrow">Hosting &amp; operations</span><h1>Deployment Center</h1><p>Discover hosted checkouts, review revisions and run approved workflows from your phone.</p></div>
    <div class="deploy-actions"><button type="button" class="btn btn-outline-primary" id="deploy-refresh">Check for updates</button><button type="button" class="btn btn-outline-secondary" id="deploy-preferences">Scan settings</button></div>
  </div>
  <div class="alert alert-info" id="deploy-notice" role="status">Loading hosting status…</div>
  <div class="deploy-actions mb-3">
    <button type="button" class="btn btn-sm btn-outline-primary" data-filter="updates">Updates</button>
    <button type="button" class="btn btn-sm btn-primary" data-filter="all">All checkouts</button>
    <button type="button" class="btn btn-sm btn-outline-primary" data-filter="attention">Needs attention</button>
    <span class="text-muted small" id="deploy-count"></span>
    <input id="deploy-search" type="search" class="form-control form-control-sm" style="max-width:220px" placeholder="Find a project" aria-label="Find a project">
  </div>
  <div id="deploy-grid" class="deploy-grid mb-4"></div>
  <div class="card admin-card"><div class="card-body">
    <h4>Deployment history</h4><p class="text-muted">The worker reports each completed step; failed workflows are never automatically retried.</p>
    <ul id="deploy-jobs" class="list-unstyled deploy-jobs mb-0"></ul>
  </div></div>
  <div class="card admin-card mt-3"><div class="card-body"><h4>Project settings history</h4><ul id="deploy-settings-history" class="list-unstyled deploy-jobs mb-0"></ul></div></div>
</div>
<dialog id="deploy-project-dialog" class="deploy-dialog" aria-labelledby="deploy-project-title">
  <div class="d-flex justify-content-between align-items-start mb-3"><h4 id="deploy-project-title">Project settings</h4><button type="button" id="deploy-project-close" class="btn btn-sm btn-outline-secondary">Close</button></div>
  <p id="deploy-project-context" class="text-muted"></p>
  <form id="deploy-project-form">
    <div class="mb-3"><label class="form-label" for="deploy-app-path">Laravel application folder</label>
      <select class="form-select" id="deploy-app-path" required></select>
      <small class="text-muted">Relative to the detected Git checkout. Choose <code>apps/web</code>, <code>web</code>, or another detected application. This does not change its public document root.</small></div>
    <div class="mb-3"><label class="form-label" for="deploy-runtime">Server runtime</label><select class="form-select" id="deploy-runtime" required></select></div>
    <fieldset class="mb-3"><legend class="fs-6">Allow actions</legend><div id="deploy-permitted-actions" class="row g-2"></div></fieldset>
    <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="deploy-enable-project"><label class="form-check-label" for="deploy-enable-project">Register and monitor this checkout</label></div>
    <label class="form-label" for="deploy-project-secret">Deployment passphrase</label>
    <input id="deploy-project-secret" type="password" maxlength="1024" autocomplete="off" class="form-control mb-3" required>
    <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="deploy-project-confirm" required><label class="form-check-label" for="deploy-project-confirm">I authorize these exact project settings. This does not run a deployment.</label></div>
    <div id="deploy-project-error" role="alert" class="text-danger mb-2"></div>
    <button class="btn btn-primary w-100" id="deploy-project-save" type="submit">Save project settings</button>
  </form>
</dialog>
<dialog id="deploy-preferences-dialog" class="deploy-dialog" aria-labelledby="deploy-preferences-title">
  <div class="d-flex justify-content-between align-items-start mb-3"><h4 id="deploy-preferences-title">Scan settings</h4><button type="button" id="deploy-preferences-close" class="btn btn-sm btn-outline-secondary">Close</button></div>
  <form id="deploy-preferences-form">
    <label for="deploy-scan-minutes" class="form-label">Check GitHub every</label>
    <select id="deploy-scan-minutes" class="form-select mb-3">@foreach([1,5,10,15,30,60] as $minute)<option value="{{ $minute }}">{{ $minute }} minute(s)</option>@endforeach</select>
    <p class="text-muted small">One-minute checks suit a small inventory; five or fifteen minutes use fewer network requests. The dashboard still refreshes its display every ten seconds.</p>
    <label class="form-label" for="deploy-preferences-secret">Deployment passphrase</label>
    <input id="deploy-preferences-secret" type="password" maxlength="1024" autocomplete="off" class="form-control mb-3" required>
    <div id="deploy-preferences-error" role="alert" class="text-danger mb-2"></div>
    <button class="btn btn-primary w-100" id="deploy-preferences-save" type="submit">Save scan settings</button>
  </form>
</dialog>
<dialog id="deploy-dialog" class="deploy-dialog" aria-labelledby="deploy-dialog-title">
  <div class="d-flex justify-content-between align-items-start mb-3"><h4 id="deploy-dialog-title">Deployment action</h4>
    <button class="btn btn-sm btn-outline-secondary" type="button" id="deploy-close">Close</button></div>
  <p id="deploy-context" class="text-muted"></p>
  <form id="deploy-form">
    <label class="form-label" for="deploy-action">Action</label><div id="deploy-action-buttons" class="deploy-actions mb-2"></div><select class="form-select mb-3" id="deploy-action" required aria-label="Selected deployment action"></select>
    <div id="deploy-plan" class="alert alert-secondary small"></div>
    <label class="form-label" for="deploy-secret">Deployment passphrase</label>
    <input id="deploy-secret" type="password" maxlength="1024" autocomplete="off" class="form-control mb-3" required>
    <div id="deploy-backup-row" class="form-check mb-3" hidden>
      <input type="checkbox" class="form-check-input" id="deploy-backup">
      <label class="form-check-label" for="deploy-backup">I have created and verified a current database backup for this application.</label>
    </div>
    <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="deploy-confirm" required>
      <label for="deploy-confirm" class="form-check-label">I authorize this exact action and revision on this production checkout.</label></div>
    <div id="deploy-error" role="alert" class="text-danger mb-2"></div>
    <button class="btn btn-primary w-100" type="submit" id="deploy-submit">Queue action</button>
  </form>
</dialog>
<script>
(() => {
  const dataUrl = @json(route('admin.deployments.data'));
  const queueUrl = @json(route('admin.deployments.queue'));
  const scanUrl = @json(route('admin.deployments.scan'));
  const settingsUrl = @json(route('admin.deployments.settings'));
  const preferencesUrl = @json(route('admin.deployments.preferences'));
  const csrf = @json(csrf_token());
  const labels = @json($actions);
  const scanMinutes = @json($scanMinutes);
  const $ = id => document.getElementById(id);
  const dialog = $('deploy-dialog');
  let state = {projects: [], jobs: [], execution_enabled: false, runtime_profiles: {}, registration_enabled:false};
  let settingsProject=null;
  let filter = 'all', selection = null, busy = false, loading = false;
  const pulls = a => ['pull','deploy','deploy_migrate'].includes(a);
  const migrates = a => ['migrate','deploy_migrate'].includes(a);
  const short = s => s ? s.slice(0, 8) : '—';
  const labelStatus = p => ({current:'Up to date',update_or_divergence:'Remote revision differs',dirty:'Local changes – blocked',
    unregistered:'Discovered – approval required',unavailable:'Cannot verify',missing:'Checkout missing',refresh_required:'Awaiting scan'})[p.status] || p.status;
  function node(tag, text, classes) {const el = document.createElement(tag); if(text !== undefined) el.textContent = text; if(classes) el.className = classes; return el;}
  function render() {
    const grid = $('deploy-grid'); grid.replaceChildren();
    const projects = state.projects;
    const q=$('deploy-search').value.trim().toLowerCase();
    const list = projects.filter(p => (filter === 'all' || (filter === 'updates' && p.status === 'update_or_divergence') || (filter === 'attention' && (p.stale || !['current','update_or_divergence'].includes(p.status)))) && (!q || [p.relative_path,p.repository,p.branch].filter(Boolean).join(' ').toLowerCase().includes(q))).sort((a,b)=>Number(b.status==='update_or_divergence')-Number(a.status==='update_or_divergence'));
    const updateCount=projects.filter(p=>p.status==='update_or_divergence').length;
    document.querySelector('[data-filter="updates"]').textContent='Updates ('+updateCount+')';
    $('deploy-count').textContent = list.length + ' of ' + projects.length + ' projects';
    list.forEach(p => {
      const card = node('article',undefined,'deploy-card');
      card.append(node('span', p.stale ? 'Stale · '+labelStatus(p) : labelStatus(p), 'deploy-pill '+(p.status === 'current' && !p.stale ? 'ok' : 'warn')),
        node('h5',p.relative_path,'mt-3'),node('div', [p.repository,p.branch].filter(Boolean).join(' · ') || 'Awaiting checkout metadata; request a scan.','text-muted small'));
      const revision=node('div',undefined,'deploy-revision');
      ['local_sha','remote_sha'].forEach((key,i)=>{const block=node('div'); block.append(node('small',i===0?'Live revision':'Remote revision','text-muted'),node('div',short(p[key]),'font-monospace'));revision.append(block);});
      card.append(revision,node('div',p.application_path?'Application: '+(p.application_path==='.'?'Repository root':p.application_path):'Application not configured','small mb-1'),
        node('div',p.checked_at?'Checked: '+p.checked_at:'Awaiting scan','text-muted small mb-3'));
      const pending=state.jobs.some(j=>j.project_id===p.id && ['queued','running'].includes(j.status));
      const allowed=Array.isArray(p.actions)?p.actions.filter(a=>!pulls(a)||p.status==='update_or_divergence'):[];
      const button=node('button',pending?'Action pending':'Deployment actions','btn btn-sm btn-outline-primary w-100');
      button.type='button'; button.disabled=pending||!allowed.length||p.stale||!['current','update_or_divergence'].includes(p.status);
      button.addEventListener('click',()=>open(p,allowed)); card.append(button);
      const settings=node('button',p.registration||p.approved?'Project settings':'Register project','btn btn-sm btn-outline-secondary w-100 mt-2');
      settings.type='button';settings.disabled=pending||!state.registration_enabled||!p.settings_ready;
      settings.addEventListener('click',()=>openProject(p));card.append(settings);
      if(p.self_locked)card.append(node('small','Dashboard self-deployment is locked.','text-muted'));
      grid.append(card);
    });
    if (!list.length) grid.append(node('div',projects.length?'No projects in this view. Select All checkouts to see the inventory.':'No checkouts reported yet. Configure and run the server scanner.','deploy-card text-muted'));
    const jobs=$('deploy-jobs'); jobs.replaceChildren();
    state.jobs.forEach(j=>{
      const row=node('li'); row.append(node('strong',j.project_path+(j.application_path&&j.application_path!=='.'?'/'+j.application_path:'')+' · '+(labels[j.action]||j.action)),node('div',j.status.toUpperCase()+' · Request #'+j.id+' · '+j.created_at,'small text-muted'));
      if(j.result) row.append(node('div',j.result,'small'));
      if(Array.isArray(j.steps)) j.steps.forEach(s=>row.append(node('div',s.step+' — '+s.status,'deploy-job-steps')));
      jobs.append(row);
    });
    if(!state.jobs.length) jobs.append(node('li','No deployment requests yet.','text-muted'));
    const audit=$('deploy-settings-history');audit.replaceChildren();
    (state.settings_history||[]).forEach(item=>{
      const details=item.details||{};
      audit.append(node('li',(item.action==='scan_interval'?'Scan every '+details.minutes+' minute(s)':(item.action==='disable_project'?'Disabled ':'Registered ')+(details.checkout||'')+' · '+(details.application_path||''))+' · '+item.created_at,'small'));
    });
    if(!audit.children.length)audit.append(node('li','No settings changes yet.','text-muted'));
    $('deploy-notice').textContent=(state.execution_enabled?'Server status is refreshed about every '+(state.scan_minutes||scanMinutes)+' minute(s).':'Preview only — deployment execution is disabled on this host.')+' The list checks for changes automatically; production actions always require approval.'+(state.scan?.status==='failed'?' Last scanner run failed. Check configuration.':state.scan?.last_completed_at?' Last scan: '+state.scan.last_completed_at:' Awaiting the first scan.');
  }
  function open(project, allowed) {
    selection = project; $('deploy-form').reset(); $('deploy-error').textContent='';
    $('deploy-context').textContent=project.relative_path+' · '+project.branch+' · Live '+short(project.local_sha)+' → GitHub '+short(project.remote_sha);
    const select=$('deploy-action'); select.replaceChildren();
    const buttons=$('deploy-action-buttons');buttons.replaceChildren();
    allowed.forEach(a=>{
      const option=node('option',labels[a]||a);option.value=a;select.append(option);
      const choice=node('button',labels[a]||a,'btn btn-sm btn-outline-primary');choice.type='button';choice.dataset.action=a;
      choice.addEventListener('click',()=>{select.value=a;updatePlan();});buttons.append(choice);
    });
    updatePlan(); dialog.showModal();
  }
  function updatePlan() {
    const a=$('deploy-action').value;
    $('deploy-action-buttons').querySelectorAll('button').forEach(b=>{b.classList.toggle('btn-primary',b.dataset.action===a);b.classList.toggle('btn-outline-primary',b.dataset.action!==a);});
    $('deploy-backup-row').hidden=!migrates(a); $('deploy-backup').required=migrates(a); $('deploy-backup').checked=false;
    $('deploy-confirm').checked=false;
    $('deploy-plan').textContent=(labels[a]||a)+(pulls(a)?'. Fast-forward only to the exact reviewed commit '+short(selection?.remote_sha)+'.':'. Uses the current reviewed checkout.')+(migrates(a)?' Migrations require a verified backup and may be irreversible.':'')+' The worker stops on the first failed step.';
  }
  async function refresh() {
    if(loading || document.visibilityState==='hidden') return;
    loading=true;
    try {
      const r=await fetch(dataUrl,{headers:{Accept:'application/json'},cache:'no-store'});
      if(!r.ok) throw Error('Unable to read deployment status (HTTP '+r.status+').');
      state=await r.json();render();
    } catch(e) {$('deploy-notice').textContent=e.message;} finally {loading=false;}
  }
  document.querySelectorAll('[data-filter]').forEach(button=>button.addEventListener('click',()=>{
    filter=button.dataset.filter;document.querySelectorAll('[data-filter]').forEach(b=>{b.classList.toggle('btn-primary',b===button);b.classList.toggle('btn-outline-primary',b!==button);});render();
  }));
  $('deploy-search').addEventListener('input',render);
  $('deploy-refresh').addEventListener('click',async()=>{
    const button=$('deploy-refresh');button.disabled=true;
    try {
      const r=await fetch(scanUrl,{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':csrf}});
      if(!r.ok)throw Error('Scan request rejected (HTTP '+r.status+').');
      $('deploy-notice').textContent='Scan requested. The host scheduler will pick it up on its next minute.';
    }catch(e){$('deploy-notice').textContent=e.message;}finally{button.disabled=false;}
  });
  $('deploy-close').addEventListener('click',()=>{if(!busy) dialog.close();});
  dialog.addEventListener('cancel',event=>{if(busy) event.preventDefault();});
  dialog.addEventListener('close',()=>{$('deploy-secret').value='';selection=null;});
  $('deploy-action').addEventListener('change',updatePlan);
  $('deploy-form').addEventListener('submit',async event=>{
    event.preventDefault(); if(busy||!selection)return;
    busy=true;$('deploy-submit').disabled=true;$('deploy-error').textContent='';
    const payload={project_id:selection.id,action:$('deploy-action').value,local_sha:selection.local_sha,config_revision:selection.config_revision,remote_sha:selection.remote_sha,password:$('deploy-secret').value,backup_confirmed:$('deploy-backup').checked,confirm:$('deploy-confirm').checked};
    $('deploy-secret').value='';
    try {
      const r=await fetch(queueUrl,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(payload)});
      const result=await r.json();
      if(!r.ok)throw Error(result.message||'Request rejected.');
      dialog.close();await refresh();
    }catch(e){$('deploy-error').textContent=e.message;}finally{busy=false;$('deploy-submit').disabled=false;}
  });

  function allowedSettings(root,profile) {
    const allowed=['pull'];
    if(root?.laravel&&profile?.php){
      allowed.push('clear','optimize','migrate','queue_restart');
      if(profile.composer&&root.composer_lock)allowed.push('composer','deploy','deploy_migrate');
      if(profile.npm&&root.package_lock)allowed.push('build');
    }
    return allowed;
  }
  function actionDeps(a){
    return a==='deploy'?['pull','composer','clear','optimize']:a==='deploy_migrate'?['pull','composer','clear','migrate','optimize']:[];
  }
  function checkedSettings(){return Array.from($('deploy-permitted-actions').querySelectorAll('input:checked')).map(c=>c.value);}
  function updateSettingsActions(previous=checkedSettings()){
    if(!settingsProject)return;
    const root=settingsProject.application_roots.find(r=>r.path===$('deploy-app-path').value);
    const profile=state.runtime_profiles[$('deploy-runtime').value];
    const allowed=allowedSettings(root,profile);
    const selected=new Set(previous.filter(a=>allowed.includes(a)));
    if(!selected.size)selected.add('pull');
    const box=$('deploy-permitted-actions');box.replaceChildren();
    allowed.forEach(a=>{
      const wrapper=node('div',undefined,'col-6');const field=node('div',undefined,'form-check');
      const input=node('input',undefined,'form-check-input');input.type='checkbox';input.value=a;input.id='deploy-permit-'+a;input.checked=selected.has(a);
      const label=node('label',labels[a]||a,'form-check-label small');label.htmlFor=input.id;
      input.addEventListener('change',()=>{
        const selection=new Set(checkedSettings());
        if(input.checked)actionDeps(a).forEach(v=>selection.add(v));
        else ['deploy','deploy_migrate'].forEach(v=>{if(actionDeps(v).includes(a))selection.delete(v);});
        box.querySelectorAll('input').forEach(c=>{c.checked=selection.has(c.value);});
        $('deploy-project-confirm').checked=false;
      });
      field.append(input,label);wrapper.append(field);box.append(wrapper);
    });
    $('deploy-project-confirm').checked=false;
  }
  function openProject(p){
    settingsProject=p;$('deploy-project-form').reset();$('deploy-project-error').textContent='';
    $('deploy-project-context').textContent=p.relative_path+' · '+p.detected_repository+' · '+p.detected_branch;
    const roots=$('deploy-app-path');roots.replaceChildren();
    p.application_roots.forEach(r=>{const option=node('option',(r.path==='.'?'Repository root':r.path)+(r.laravel?' · Laravel':' · Git only'));option.value=r.path;roots.append(option);});
    const preferred=p.registration?.application_path||p.application_path||p.application_roots.find(r=>r.laravel)?.path||'.';
    if(p.application_roots.some(r=>r.path===preferred))roots.value=preferred;
    const runtimes=$('deploy-runtime');runtimes.replaceChildren();
    Object.entries(state.runtime_profiles||{}).forEach(([id,profile])=>{const option=node('option',profile.label+(profile.composer?' · Composer':'')+(profile.npm?' · npm':''));option.value=id;runtimes.append(option);});
    const selectedProfile=p.registration?.runtime_profile|| (state.runtime_profiles.php84?'php84':Object.keys(state.runtime_profiles).find(k=>state.runtime_profiles[k].php))||'git-only';
    if(state.runtime_profiles[selectedProfile])runtimes.value=selectedProfile;
    $('deploy-enable-project').checked=p.registration?.enabled??true;
    updateSettingsActions(p.registration?.actions||['pull']);
    $('deploy-project-dialog').showModal();
  }
  async function postSettings(url,payload){
    const r=await fetch(url,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(payload)});
    const result=await r.json();if(!r.ok)throw Error(result.message||'Request rejected.');return result;
  }
  $('deploy-app-path').addEventListener('change',()=>updateSettingsActions());
  $('deploy-runtime').addEventListener('change',()=>updateSettingsActions());
  $('deploy-enable-project').addEventListener('change',()=>{$('deploy-project-confirm').checked=false;});
  $('deploy-project-close').addEventListener('click',()=>{$('deploy-project-dialog').close();});
  $('deploy-project-dialog').addEventListener('close',()=>{$('deploy-project-secret').value='';settingsProject=null;});
  $('deploy-project-form').addEventListener('submit',async event=>{
    event.preventDefault();if(!settingsProject)return;
    const p=settingsProject;
    const payload={project_id:p.id,repository:p.detected_repository,branch:p.detected_branch,application_path:$('deploy-app-path').value,
      runtime_profile:$('deploy-runtime').value,actions:checkedSettings(),enabled:$('deploy-enable-project').checked,
      password:$('deploy-project-secret').value,confirm:$('deploy-project-confirm').checked};
    $('deploy-project-secret').value='';$('deploy-project-save').disabled=true;
    try{await postSettings(settingsUrl,payload);$('deploy-project-dialog').close();await refresh();}
    catch(e){$('deploy-project-error').textContent=e.message;}finally{$('deploy-project-save').disabled=false;}
  });
  $('deploy-preferences').addEventListener('click',()=>{
    const select=$('deploy-scan-minutes');const minutes=state.scan_minutes||scanMinutes;
    if(!Array.from(select.options).some(o=>Number(o.value)===minutes)){const opt=node('option',minutes+' minute(s)');opt.value=String(minutes);select.append(opt);}
    select.value=String(minutes);$('deploy-preferences-error').textContent='';$('deploy-preferences-dialog').showModal();
  });
  $('deploy-preferences-close').addEventListener('click',()=>{$('deploy-preferences-dialog').close();});
  $('deploy-preferences-dialog').addEventListener('close',()=>{$('deploy-preferences-secret').value='';});
  $('deploy-preferences-form').addEventListener('submit',async event=>{
    event.preventDefault();const payload={scan_minutes:Number($('deploy-scan-minutes').value),password:$('deploy-preferences-secret').value};
    $('deploy-preferences-secret').value='';$('deploy-preferences-save').disabled=true;
    try{await postSettings(preferencesUrl,payload);$('deploy-preferences-dialog').close();await refresh();}
    catch(e){$('deploy-preferences-error').textContent=e.message;}finally{$('deploy-preferences-save').disabled=false;}
  });

  refresh(); setInterval(refresh,10000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
})();
</script>
@endsection
