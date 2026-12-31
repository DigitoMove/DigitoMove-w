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
    <button type="button" class="btn btn-outline-primary" id="deploy-refresh">Check for updates</button>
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
</div>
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
  const csrf = @json(csrf_token());
  const labels = @json($actions);
  const scanMinutes = @json($scanMinutes);
  const $ = id => document.getElementById(id);
  const dialog = $('deploy-dialog');
  let state = {projects: [], jobs: [], execution_enabled: false};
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
        node('h5',p.relative_path,'mt-3'),node('div', [p.repository,p.branch].filter(Boolean).join(' · ') || 'Register this path in the private project manifest.','text-muted small'));
      const revision=node('div',undefined,'deploy-revision');
      ['local_sha','remote_sha'].forEach((key,i)=>{const block=node('div'); block.append(node('small',i===0?'Live revision':'Remote revision','text-muted'),node('div',short(p[key]),'font-monospace'));revision.append(block);});
      card.append(revision,node('div',p.checked_at?'Checked: '+p.checked_at:'Awaiting scan','text-muted small mb-3'));
      const pending=state.jobs.some(j=>j.project_id===p.id && ['queued','running'].includes(j.status));
      const allowed=Array.isArray(p.actions)?p.actions.filter(a=>!pulls(a)||p.status==='update_or_divergence'):[];
      const button=node('button',pending?'Action pending':'Deployment actions','btn btn-sm btn-outline-primary w-100');
      button.type='button'; button.disabled=pending||!allowed.length||p.stale||!['current','update_or_divergence'].includes(p.status);
      button.addEventListener('click',()=>open(p,allowed)); card.append(button); grid.append(card);
    });
    if (!list.length) grid.append(node('div',projects.length?'No projects in this view. Select All checkouts to see the inventory.':'No checkouts reported yet. Configure and run the server scanner.','deploy-card text-muted'));
    const jobs=$('deploy-jobs'); jobs.replaceChildren();
    state.jobs.forEach(j=>{
      const row=node('li'); row.append(node('strong',j.project_path+' · '+(labels[j.action]||j.action)),node('div',j.status.toUpperCase()+' · Request #'+j.id+' · '+j.created_at,'small text-muted'));
      if(j.result) row.append(node('div',j.result,'small'));
      if(Array.isArray(j.steps)) j.steps.forEach(s=>row.append(node('div',s.step+' — '+s.status,'deploy-job-steps')));
      jobs.append(row);
    });
    if(!state.jobs.length) jobs.append(node('li','No deployment requests yet.','text-muted'));
    $('deploy-notice').textContent=(state.execution_enabled?'Server status is refreshed about every '+scanMinutes+' minute(s).':'Preview only — deployment execution is disabled on this host.')+' The list checks for changes automatically; production actions always require approval.'+(state.scan?.status==='failed'?' Last scanner run failed. Check configuration.':state.scan?.last_completed_at?' Last scan: '+state.scan.last_completed_at:' Awaiting the first scan.');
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
    const payload={project_id:selection.id,action:$('deploy-action').value,local_sha:selection.local_sha,remote_sha:selection.remote_sha,password:$('deploy-secret').value,backup_confirmed:$('deploy-backup').checked,confirm:$('deploy-confirm').checked};
    $('deploy-secret').value='';
    try {
      const r=await fetch(queueUrl,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(payload)});
      const result=await r.json();
      if(!r.ok)throw Error(result.message||'Request rejected.');
      dialog.close();await refresh();
    }catch(e){$('deploy-error').textContent=e.message;}finally{busy=false;$('deploy-submit').disabled=false;}
  });
  refresh(); setInterval(refresh,10000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
})();
</script>
@endsection
