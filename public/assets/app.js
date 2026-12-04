/* 调香迭代助手前端（原生 JS，零依赖） */
'use strict';

const state = {
    catalog: null,
    projects: [],
    current: null,
    busy: false,
    catFilter: '',
    theme: localStorage.getItem('perfume-theme') || '',
};

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

function esc(v) {
    return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function fmt(v, digits = 2) {
    if (v === null || v === undefined || Number.isNaN(Number(v))) return '—';
    return Number(v).toFixed(digits);
}
function pct(v) { return fmt(Number(v), 2) + '%'; }
function timeShort(iso) {
    try { const d = new Date(iso); return `${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`; }
    catch { return ''; }
}

let toastTimer = null;
function toast(msg, type = '') {
    const el = $('#toast');
    el.textContent = msg;
    el.className = 'toast' + (type ? ' ' + type : '');
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 3600);
}

async function api(path, options = {}) {
    const opts = { headers: { 'Content-Type': 'application/json' }, ...options };
    if (opts.body && typeof opts.body !== 'string') opts.body = JSON.stringify(opts.body);
    const res = await fetch(path, opts);
    let data = null;
    try { data = await res.json(); } catch { /* non-json */ }
    if (!res.ok) {
        throw new Error(data?.error || `HTTP ${res.status}`);
    }
    return data;
}

/* ---------------- 主题 ---------------- */
function initTheme() {
    const root = document.documentElement;
    if (state.theme) root.dataset.theme = state.theme;
    $('#themeBtn')?.addEventListener('click', () => {
        const cur = root.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        const next = cur === 'dark' ? 'light' : 'dark';
        root.dataset.theme = next;
        localStorage.setItem('perfume-theme', next);
        state.theme = next;
        updateThemeBtn();
    });
    updateThemeBtn();
}
function updateThemeBtn() {
    const btn = $('#themeBtn');
    if (!btn) return;
    const dark = document.documentElement.dataset.theme === 'dark'
        || (!document.documentElement.dataset.theme && matchMedia('(prefers-color-scheme: dark)').matches);
    btn.textContent = dark ? '☀️' : '🌙';
    btn.title = dark ? '切换到浅色' : '切换到深色';
}

/* ---------------- 启动 / 路由 ---------------- */
async function boot() {
    try {
        const [cat, list] = await Promise.all([api('/api/catalog'), api('/api/projects')]);
        state.catalog = cat;
        state.projects = list.projects || [];
    } catch (e) {
        $('#app').innerHTML = `<div class="boot"><div class="boot-logo">🌿 调香迭代助手</div>
            <div class="boot-sub" style="color:var(--danger)">加载失败：${esc(e.message)}<br>请确认通过 <code>php -S 127.0.0.1:8080 public/index.php</code> 启动。</div></div>`;
        return;
    }
    renderShell();
    window.addEventListener('hashchange', route);
    route();
}

function route() {
    const hash = location.hash || '#/';
    const m = hash.match(/^#\/p\/([A-Za-z0-9_-]+)$/);
    if (m) {
        openProject(m[1]);
    } else {
        state.current = null;
        renderSidebar();
        renderHome();
    }
}

function go(hash) { location.hash = hash; }

/* ---------------- 外壳 / 侧栏 ---------------- */
function renderShell() {
    $('#app').innerHTML = `
    <div class="shell">
      <aside class="sidebar">
        <div class="brand">
          <div class="brand-mark">🌿</div>
          <div>
            <h1>调香迭代助手</h1>
            <div class="sub">PHP · 评语驱动的配方求解</div>
          </div>
          <button class="theme-btn" id="themeBtn" title="切换主题">🌙</button>
        </div>

        <form class="card" id="createForm" style="padding:14px">
          <div class="card-title" style="margin-bottom:10px">新建迭代项目</div>
          <div class="field">
            <label>项目名称</label>
            <input class="input" id="newName" placeholder="例：雾林晨露 · 木质柑橘 EDP" maxlength="60">
          </div>
          <div class="field">
            <label>产品类别（法规框架）</label>
            <select class="select" id="newCategory">
              ${state.catalog.categories.map(c => `<option value="${c.id}">${esc(c.name)}（香精 ${c.dose}%）</option>`).join('')}
            </select>
          </div>
          <div class="field">
            <label>致敏声明策略</label>
            <select class="select" id="newPolicy">
              ${state.catalog.policies.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}
            </select>
          </div>
          <button class="btn btn-primary btn-block" type="submit" id="createBtn">＋ 从手工小样 V0 建项</button>
          <button class="btn btn-amber btn-block mt8" type="button" id="demoBtn">▶ 一键载入四轮演示场景</button>
        </form>

        <div>
          <div class="section-label" style="margin:2px 2px 8px">项目（${state.projects.length}）</div>
          <div class="proj-list" id="projList"></div>
        </div>

        <div class="small muted" style="margin-top:auto; padding-top:10px">
          原料与法规参数均为<span style="color:var(--amber);font-weight:600">虚构演示数据</span>，<br>
          引擎：${esc(state.catalog.interpreter.engine)}
        </div>
      </aside>
      <main class="main" id="main"></main>
    </div>`;

    initTheme();
    $('#createForm').addEventListener('submit', onCreate);
    $('#demoBtn').addEventListener('click', onDemo);
    renderSidebar();
}

function renderSidebar() {
    const list = $('#projList');
    if (!list) return;
    if (!state.projects.length) {
        list.innerHTML = `<div class="small muted" style="padding:6px 4px">还没有项目。新建一个，或载入演示场景查看完整四轮收敛。</div>`;
        return;
    }
    const catMap = Object.fromEntries(state.catalog.categories.map(c => [c.id, c]));
    list.innerHTML = state.projects.map(p => `
      <div class="proj-item ${state.current?.id === p.id ? 'active' : ''}" data-id="${esc(p.id)}" role="button" tabindex="0">
        <button class="btn btn-danger-ghost p-del" data-del="${esc(p.id)}" title="删除项目">删除</button>
        <div class="p-name">${esc(p.name)}</div>
        <div class="p-meta">
          <span class="mini-badge">${esc(catMap[p.category]?.name || p.category)}</span>
          <span class="mini-badge">${p.round_count} 轮</span>
          ${p.declaration_count === null ? '' : p.declaration_count > 0
            ? `<span class="mini-badge" style="color:var(--danger)">声明 ${p.declaration_count}</span>`
            : `<span class="mini-badge" style="color:var(--ok)">零声明</span>`}
          ${p.current_cost != null ? `<span class="mini-badge">${fmt(p.current_cost, 0)} 元/kg</span>` : ''}
        </div>
      </div>`).join('');

    $$('.proj-item', list).forEach(item => {
        item.addEventListener('click', (e) => {
            if (e.target.closest('[data-del]')) return;
            go(`#/p/${item.dataset.id}`);
        });
        item.addEventListener('keydown', (e) => { if (e.key === 'Enter') go(`#/p/${item.dataset.id}`); });
    });
    $$('[data-del]', list).forEach(btn => btn.addEventListener('click', (e) => {
        e.stopPropagation();
        twoClickDelete(btn, btn.dataset.del);
    }));
}

function twoClickDelete(btn, id) {
    if (btn.dataset.confirm !== '1') {
        btn.dataset.confirm = '1';
        btn.textContent = '确认删除？';
        setTimeout(() => { btn.dataset.confirm = ''; btn.textContent = '删除'; }, 3000);
        return;
    }
    api(`/api/projects/${id}`, { method: 'DELETE' }).then(async () => {
        state.projects = (await api('/api/projects')).projects;
        if (state.current?.id === id) { state.current = null; location.hash = '#/'; }
        renderSidebar();
        toast('项目已删除', 'ok');
    }).catch(e => toast(e.message, 'err'));
}

async function onCreate(e) {
    e.preventDefault();
    const btn = $('#createBtn');
    const name = $('#newName').value.trim();
    const category = $('#newCategory').value;
    const policy = $('#newPolicy').value;
    btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> 建项中…';
    try {
        const { project } = await api('/api/projects', { method: 'POST', body: { name, category, policy, seed_id: 'seed_natural' } });
        state.projects = (await api('/api/projects')).projects;
        renderSidebar();
        $('#newName').value = '';
        toast('项目已创建：V0 手工小样已载入', 'ok');
        go(`#/p/${project.id}`);
    } catch (err) {
        toast(err.message, 'err');
    } finally {
        btn.disabled = false;
        btn.textContent = '＋ 从手工小样 V0 建项';
    }
}

async function onDemo(e) {
    const btn = e?.currentTarget || $('#demoBtn');
    const oldHTML = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> 正在跑四轮迭代…';
    try {
        const { project } = await api('/api/demo/scenario', { method: 'POST' });
        state.projects = (await api('/api/projects')).projects;
        renderSidebar();
        toast('演示场景已生成：4 轮迭代 + 锁定保持', 'ok');
        go(`#/p/${project.id}`);
    } catch (err) {
        toast(err.message, 'err');
        btn.disabled = false;
        btn.innerHTML = oldHTML;
    } finally {
        // 成功跳转后侧栏按钮仍需复位（主视图切换不重绘侧栏表单）
        if (btn.isConnected) { btn.disabled = false; btn.innerHTML = oldHTML; }
    }
}

/* ---------------- 首页 ---------------- */
function renderHome() {
    const main = $('#main');
    const matCount = state.catalog.materials.length;
    const allergenCount = Object.keys(state.catalog.allergens).length;
    main.innerHTML = `
    <div class="hero">
      <h2>评香师写下评语，<br>系统把它变成配方里的每一滴调整。</h2>
      <p class="lead">调香部的迭代助手：自由评语经中文语义模型转成各香调的调整方向，
      求解器在虚构原料库中重新求解比例——同时满足按产品类别的法规限量、致敏成分标签声明阈值、
      挥发度与留香的权衡、以及原料替代的成本差异，并在多轮评香中锁定已满意的方面不被改坏。</p>

      <div class="pipeline">
        <div class="pipe-step"><div class="num">1</div><h3>评语结构化</h3>
          <p>“前调太冲、木香偏干、留香不够”→ 香调/手感指标的增量指令，附命中证据；可切换 LLM 解析。</p></div>
        <div class="pipe-step"><div class="num">2</div><h3>约束求解</h3>
          <p>有界配比 + 类别限量 + 致敏声明阈值 + 锁定硬约束；成对迁移精确线搜索，确定性可复现。</p></div>
        <div class="pipe-step"><div class="num">3</div><h3>合规与成本</h3>
          <p>逐原料限量校验、逐致敏物成品浓度测算；同气味替代链与成本对比，avoid/minimize/allow 三策略。</p></div>
        <div class="pipe-step"><div class="num">4</div><h3>多轮收敛</h3>
          <p>每轮保留前后配方、指标轨迹与差异；满意维度一键锁定，下一轮只改该改的。</p></div>
      </div>

      <div class="hero-actions">
        <button class="btn btn-primary" id="homeDemo">▶ 载入四轮演示场景</button>
        <button class="btn btn-ghost" id="homeNew">＋ 新建空白项目</button>
      </div>

      <div class="card example-comments">
        <div class="card-title">📝 演示评语脚本（点击可复制体验）</div>
        <ol style="margin:0; padding-left:20px">
          <li>“前调太冲，橘子皮味刺鼻，像削下来的橙皮水；其他先还行。”</li>
          <li>“木香偏干，像铅笔屑和干木头，希望润一点、暖一点，能带点檀香和奶香。”</li>
          <li>“留香还是不够，下午三点左右就没味道了，尾调太薄。”</li>
          <li>“成本还是太高，客户预算砍了两成；尾调可以再厚一点，但前调、木香这些已经满意的地方别给我动。”</li>
        </ol>
        <div class="small muted mt12">原料库含 <b>${matCount}</b> 种虚构原料、<b>${allergenCount}</b> 类致敏组分编码、4 个产品类别框架；
        可运行 <code>php bin/demo.php</code> 看完整文本报告与断言，<code>php bin/selftest.php</code> 跑 28 项自测。</div>
      </div>
    </div>`;
    $('#homeDemo').addEventListener('click', onDemo);
    $('#homeNew').addEventListener('click', () => { $('#newName')?.focus(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
}

/* ---------------- 项目工作区 ---------------- */
async function openProject(id) {
    try {
        const { project } = await api(`/api/projects/${id}`);
        state.current = project;
        renderSidebar();
        renderProject();
        window.scrollTo({ top: 0 });
    } catch (e) {
        toast(e.message, 'err');
        location.hash = '#/';
    }
}

function catOf(p) { return state.catalog.categories.find(c => c.id === p.category) || state.catalog.categories[0]; }

function renderProject() {
    const p = state.current;
    if (!p) return renderHome();
    const cat = catOf(p);
    const rep = p.current_report || p.rounds?.at(-1)?.after;
    const main = $('#main');
    const policy = state.catalog.policies.find(x => x.id === p.policy) || state.catalog.policies[0];

    main.innerHTML = `
    <div class="ws-head">
      <div class="ws-title">
        <h2>${esc(p.name)}</h2>
        <div class="meta">
          <span class="badge accent">${esc(cat.name)} · ${cat.kind_label}</span>
          <span class="badge">香精添加 ${cat.dose}%</span>
          <span class="badge">声明阈值 ${cat.decl_threshold_pct}%</span>
          <span class="badge amber">策略：${esc(policy.name)}</span>
          <span class="badge">${p.rounds.length} 轮迭代</span>
          <span class="badge">创建 ${timeShort(p.created_at)}</span>
        </div>
      </div>
      <div class="flex">
        <button class="btn btn-ghost btn-sm" id="backHome">← 项目列表</button>
      </div>
    </div>

    <div class="kpi-grid mb16" id="kpiRow">
      ${kpiCards(rep)}
    </div>

    <div class="ws-grid">
      <div class="ws-col" id="leftCol">
        ${iterateCard(p, policy)}
        ${lockCard(p)}
        ${radarCard(p)}
        <div class="timeline" id="timeline">
          ${p.rounds.length ? p.rounds.map((r, i) => roundCard(r, i, p)).join('') : emptyRound()}
        </div>
      </div>
      <div class="side-col">
        ${catalogCard(p)}
      </div>
    </div>`;

    $('#backHome').addEventListener('click', () => { location.hash = '#/'; });
    bindIterate(p);
    bindLocks(p);
    bindCatalog(p);
}

function kpiCards(rep) {
    if (!rep) return '';
    const decl = rep.declaration_count ?? 0;
    const capOk = rep.cap_ok;
    return `
      <div class="kpi"><div class="k-label">💰 配方成本</div><div class="k-value">${fmt(rep.cost_per_kg, 0)}</div>
        <div class="k-sub">元/kg 香精 ｜ 折算成品 ${fmt(rep.cost_finished_per_kg, 1)} 元/kg</div></div>
      <div class="kpi ${rep.longevity_index >= 80 ? 'good' : rep.longevity_index >= 65 ? 'warn' : 'bad'}">
        <div class="k-label">⏳ 留香指数</div><div class="k-value">${rep.longevity_index}</div>
        <div class="k-sub">挥发指数 ${fmt(rep.metrics.vol_index, 3)}（越低越持久）</div></div>
      <div class="kpi ${decl === 0 ? 'good' : 'bad'}"><div class="k-label">🏷️ 致敏声明项</div>
        <div class="k-value">${decl}</div><div class="k-sub">${decl === 0 ? '零声明 · 标签最干净' : '超过阈值须标签声明'}</div></div>
      <div class="kpi ${capOk ? 'good' : 'bad'}"><div class="k-label">⚖️ 类别限量</div>
        <div class="k-value" style="font-size:18px;padding-top:6px">${capOk ? '全部通过' : '存在超限'}</div>
        <div class="k-sub">${(rep.cap_violations || []).length} 条超限</div></div>`;
}

function emptyRound() {
    return `<div class="card"><div class="card-title">🧪 V0 手工小样已载入</div>
      <p class="small muted" style="margin:0">当前配方是评香师的第一版手工小样（天然原料为主）。在上方写下第一条评语，
      系统将完成首次“评语→方向→求解”，并自动处理致敏声明与类别限量。</p></div>`;
}

/* ---------- 发起迭代 ---------- */
function iterateCard(p, policy) {
    return `
    <div class="card" id="iterateCard">
      <div class="card-title">✍️ 新一轮评香评语 <span class="hint">自由文本，例如“前调太冲、木香偏干、留香不够”</span></div>
      <textarea class="input" id="commentInput" rows="3" placeholder="写下闻香后的真实感受：哪里冲、哪里干、留香多久、成本压力……"></textarea>
      <div class="flex mt12 run-row">
        <select class="select" id="runPolicy" style="width:auto; min-width:190px">
          ${state.catalog.policies.map(x => `<option value="${x.id}" ${x.id === p.policy ? 'selected' : ''} title="${esc(x.desc)}">${esc(x.name)}</option>`).join('')}
        </select>
        <button class="btn btn-primary" id="runBtn">🚀 解析评语并重新求解</button>
        <span class="small muted" id="runHint"></span>
      </div>
      <div class="small muted mt8">策略说明：${esc(policy.desc)}</div>
    </div>`;
}

function bindIterate(p) {
    const input = $('#commentInput');
    const btn = $('#runBtn');
    // 填入示例（点击示例 chip）
    $$('[data-example]').forEach(c => c.addEventListener('click', () => { input.value = c.dataset.example; input.focus(); }));
    btn.addEventListener('click', async () => {
        const comment = input.value.trim();
        if (!comment) { toast('请先写下评语', 'err'); input.focus(); return; }
        const policy = $('#runPolicy').value;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner"></span> 解析+求解中…';
        $('#runHint').textContent = '成对线搜索 + 多起点，通常 < 1 秒';
        try {
            const { project, round } = await api(`/api/projects/${p.id}/iterate`, {
                method: 'POST', body: { comment, policy },
            });
            state.current = project;
            state.projects = (await api('/api/projects')).projects;
            renderSidebar();
            renderProject();
            $('#round-' + round.no)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            toast(`第 ${round.no} 轮完成：目标值 ${round.solver.objective}，声明 ${round.after.declaration_count} 项`, 'ok');
        } catch (e) {
            toast(e.message, 'err');
            btn.disabled = false;
            btn.textContent = '🚀 解析评语并重新求解';
        }
    });
    input.addEventListener('keydown', (e) => {
        if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') btn.click();
    });
}

/* ---------- 锁定维度 ---------- */
const LOCK_KEYS = ['sharp', 'acc_citrus', 'acc_green', 'acc_floral', 'acc_fruity', 'acc_woody_dry',
    'acc_woody_cream', 'acc_musk', 'acc_sweet', 'acc_spicy', 'acc_aldehyde', 'creaminess',
    'vol_index', 'top_strength', 'heart_strength', 'base_strength', 'impact'];

function lockCard(p) {
    const lockMap = Object.fromEntries((p.locks || []).map(l => [l.metric, l]));
    const metrics = p.current_report?.metrics || p.rounds?.at(-1)?.after?.metrics || {};
    return `
    <div class="card" id="lockCard">
      <div class="card-title">🔒 已满意维度锁定 <span class="hint">点击切换；锁定后成为求解器硬约束（容差内不得改坏）</span></div>
      <div class="lock-grid" id="lockGrid">
        ${LOCK_KEYS.map(k => {
            const meta = state.catalog.metrics[k] || { label: k };
            const on = !!lockMap[k];
            const v = metrics[k];
            return `<button type="button" class="lock-chip ${on ? 'on' : ''}" data-lock="${k}" aria-pressed="${on}">
                ${on ? '🔒' : '🔓'} ${esc(meta.label)} <span class="lv">${v != null ? fmt(v, meta.digits ?? 2) : ''}</span></button>`;
        }).join('')}
      </div>
      <div class="small muted mt8">当前锁定 ${p.locks.length} 项：${p.locks.length ? p.locks.map(l => esc(l.label)).join('、') : '无（所有维度仅软保持上一轮水平）'}</div>
    </div>`;
}

function bindLocks(p) {
    $$('[data-lock]').forEach(chip => chip.addEventListener('click', async () => {
        const key = chip.dataset.lock;
        const current = new Set((state.current.locks || []).map(l => l.metric));
        if (current.has(key)) current.delete(key); else current.add(key);
        chip.disabled = true;
        try {
            const { project } = await api(`/api/projects/${p.id}/locks`, { method: 'POST', body: { metrics: [...current] } });
            state.current = project;
            $('#lockCard').outerHTML = lockCard(project);
            bindLocks(project);
            renderSidebar();
            toast(current.has(key) ? `已锁定「${state.catalog.metrics[key]?.label || key}」` : `已解除锁定`, 'ok');
        } catch (e) { toast(e.message, 'err'); chip.disabled = false; }
    }));
}

/* ---------- 雷达图 ---------- */
function radarCard(p) {
    const rounds = p.rounds;
    let afterM, beforeM, title;
    if (rounds.length) {
        const last = rounds.at(-1);
        afterM = last.after.metrics;
        beforeM = last.before.metrics;
        title = `香调雷达：第 ${last.no} 轮 前（灰）→ 后（绿）`;
    } else {
        afterM = p.current_report?.metrics || {};
        beforeM = null;
        title = 'V0 手工小样香调轮廓';
    }
    return `<div class="card">
      <div class="card-title">🕸️ ${title}</div>
      <div class="radar-wrap">
        ${radarSVG(beforeM, afterM)}
        <div class="radar-legend">
          ${beforeM ? `<div class="lg"><i style="background:var(--line-strong)"></i>本轮之前</div>` : ''}
          <div class="lg"><i style="background:var(--accent)"></i>当前配方</div>
          <div class="small muted" style="margin-top:4px">10 个香调维度，半径为指标强度</div>
        </div>
      </div>
    </div>`;
}

function radarSVG(before, after) {
    const keys = Object.keys(state.catalog.accords);
    const labels = state.catalog.accords;
    const S = 320, C = 160, R = 104, MAX = 0.24;
    const pt = (i, v) => {
        const ang = -Math.PI / 2 + (i / keys.length) * Math.PI * 2;
        const r = Math.max(0, Math.min(1, (v || 0) / MAX)) * R;
        return [C + r * Math.cos(ang), C + r * Math.sin(ang)];
    };
    const poly = (m) => keys.map((k, i) => pt(i, m?.['acc_' + k] ?? 0).map(n => n.toFixed(1)).join(',')).join(' ');
    let grid = '';
    for (const ring of [0.33, 0.66, 1]) {
        const pts = keys.map((k, i) => pt(i, MAX * ring).map(n => n.toFixed(1)).join(',')).join(' ');
        grid += `<polygon points="${pts}" fill="none" stroke="var(--line)" stroke-width="1"/>`;
    }
    let axes = '', labs = '';
    keys.forEach((k, i) => {
        const [x, y] = pt(i, MAX);
        axes += `<line x1="${C}" y1="${C}" x2="${x.toFixed(1)}" y2="${y.toFixed(1)}" stroke="var(--line)"/>`;
        const ang = -Math.PI / 2 + (i / keys.length) * Math.PI * 2;
        const lx = C + (R + 18) * Math.cos(ang);
        const ly = C + (R + 18) * Math.sin(ang);
        labs += `<text x="${lx.toFixed(1)}" y="${ly.toFixed(1)}" text-anchor="middle" dominant-baseline="middle"
            font-size="12" fill="var(--fg-soft)">${labels[k]}</text>`;
    });
    return `<svg viewBox="0 0 ${S} ${S}" style="width:100%;max-width:380px;height:auto" role="img" aria-label="香调雷达图">
      ${grid}${axes}
      ${before ? `<polygon points="${poly(before)}" fill="var(--line-strong)" fill-opacity="0.28" stroke="var(--fg-faint)" stroke-width="1.5"/>` : ''}
      <polygon points="${poly(after)}" fill="var(--accent)" fill-opacity="0.28" stroke="var(--accent)" stroke-width="2"/>
      ${labs}
    </svg>`;
}

/* ---------- 轮次卡片 ---------- */
function roundCard(r, idx, p) {
    const effects = r.directive_effects || [];
    const diffMap = Object.fromEntries((r.diff || []).map(d => [d.id, d]));
    return `
    <article class="card round-card" id="round-${r.no}">
      <div class="round-head">
        <div class="round-no">${r.no}</div>
        <div>
          <h3>第 ${r.no} 轮迭代</h3>
          <div class="small muted">${timeShort(r.created_at)} ｜ 解析引擎：${esc(r.engine)} ｜ 策略：${esc(r.policy)}</div>
        </div>
        <div class="spacer"></div>
        <span class="badge ${r.solver.feasible ? 'ok' : 'danger'}">${r.solver.feasible ? '✓ 求解可行' : '✗ 不可行'}</span>
        <span class="badge ${r.after.declaration_count === 0 ? 'ok' : 'danger'}">声明 ${r.after.declaration_count}</span>
      </div>

      <div class="comment-quote">💬 ${esc(r.comment)}</div>

      <div class="directive-list">
        ${(r.interpretation.directives || []).map(d => directiveHTML(d)).join('') || '<div class="small muted">（本轮无结构化指令，按保持现状求解）</div>'}
      </div>
      ${(r.interpretation.evidence || []).length ? `<div class="evidence-line">🔎 命中依据：${r.interpretation.evidence.map(esc).join('；')}</div>` : ''}
      ${(r.interpretation.praise || []).length ? `<div class="praise-box">👏 解析到满意/锁定线索：${r.interpretation.praise.map(x => `「${esc(x.label)}」${esc(x.evidence)}`).join('；')}</div>` : ''}
      ${(r.interpretation.warnings || []).map(w => `<div class="warn-box">⚠ ${esc(w)}</div>`).join('')}

      <div class="section-label">关键指标变化（灰线=之前，绿条=求解后，琥珀刻度=目标，🔒=锁定）</div>
      <div class="metric-bars">${effects.map(e => metricBarHTML(e)).join('')}</div>

      <div class="section-label">合规测算（${esc(catOf(p).name)}）</div>
      ${complianceHTML(r.after)}

      ${(r.substitutions || []).length ? `
        <div class="section-label">同气味替代链（成本 / 致敏差异）</div>
        <div class="sub-chain">${r.substitutions.map(subHTML).join('')}</div>` : ''}

      <details class="more" open>
        <summary>配方表（${r.after.rows.length} 种已用原料，含份额/限量/成本/Δ）</summary>
        <div class="table-wrap mt8">${formulaTableHTML(r.after, diffMap)}</div>
      </details>

      <details class="more">
        <summary>求解器轨迹与差异明细</summary>
        <div class="solver-stats">
          <span>objective=${r.solver.objective}</span><span>sweeps=${r.solver.sweeps}</span>
          <span>starts=${r.solver.starts}</span><span>pairEvals=${r.solver.pairEvals}</span><span>seed=${r.solver.seed}</span>
          ${r.cost_boost ? '<span>成本强化权重</span>' : ''}
          ${(r.solver.violations || []).map(v => `<span style="color:var(--danger)">violation:${esc(v.tag)} +${fmt(v.excess, 5)}</span>`).join('')}
        </div>
        ${(r.diff || []).length ? `
          <div class="table-wrap mt8"><table class="data">
            <thead><tr><th>原料</th><th>之前%</th><th>之后%</th><th>Δ 百分点</th></tr></thead>
            <tbody>${r.diff.map(d => `<tr><td><span class="mat-name">${esc(d.name)}</span></td>
              <td>${fmt(d.before_pct, 2)}</td><td>${fmt(d.after_pct, 2)}</td>
              <td class="${d.delta_pct >= 0 ? 'delta-pos' : 'delta-neg'}">${d.delta_pct >= 0 ? '+' : ''}${fmt(d.delta_pct, 2)}</td></tr>`).join('')}</tbody>
          </table></div>` : '<div class="small muted mt8">无显著配方变动。</div>'}
      </details>
    </article>`;
}

function directiveHTML(d) {
    const down = d.delta < 0;
    const deltaText = d.metric === 'formula_cost' ? `${d.delta > 0 ? '+' : ''}${fmt(d.delta, 0)} 元/kg`
        : `${d.delta > 0 ? '+' : ''}${fmt(d.delta, 2)}`;
    return `<div class="directive ${down ? 'down' : 'up'}">
      <div class="d-arrow">${down ? '↓ 下调' : '↑ 上调'}</div>
      <div class="d-body">
        <div class="d-line1">${esc(d.label)}<span class="d-delta">${deltaText} · 权重 ${fmt(d.weight, 1)}</span></div>
        <div class="d-note">${esc(d.note || '')}</div>
        <div class="d-ev">证据：${(d.evidence || []).map(esc).join(' / ')}</div>
      </div>
    </div>`;
}

function metricBarHTML(e) {
    const meta = state.catalog.metrics[e.metric] || { scale: 0.2, digits: 2 };
    const vals = [e.before, e.after, e.target].map(v => Number(v) || 0);
    const max = Math.max(1e-6, ...vals.map(Math.abs)) * 1.15;
    const w = (v) => Math.max(0, Math.min(100, Math.abs(v) / max * 100));
    const digits = meta.digits ?? 2;
    return `<div class="mbar ${e.locked ? 'locked' : ''}">
      <div class="m-name" title="${esc(meta.higher || '')}">${esc(e.label)}</div>
      <div class="track">
        <div class="fill before" style="width:${w(e.before)}%"></div>
        <div class="fill" style="width:${w(e.after)}%"></div>
        <div class="marker" style="left:${w(e.target)}%"></div>
      </div>
      <div class="m-vals">${fmt(e.before, digits)} → <b style="color:var(--fg)">${fmt(e.after, digits)}</b>
        <span class="m-target">/ 目标 ${fmt(e.target, digits)}</span></div>
    </div>`;
}

function complianceHTML(rep) {
    const decls = rep.declarations || [];
    let html = `<div class="comp-list">`;
    html += `<div class="comp-row ${rep.cap_ok ? '' : 'declared'}">
        <span class="ic">${rep.cap_ok ? '✅' : '🚫'}</span>
        <div class="comp-main"><b>原料类别限量</b>：${rep.cap_ok ? '全部原料份额在该类别法规限量以内' : '存在超限原料'}</div>
      </div>`;
    if (!decls.length) {
        html += `<div class="comp-row"><span class="ic">🏷️</span><div class="comp-main"><b>致敏成分标签声明</b>：
          配方中受管致敏组分成品浓度均低于阈值（或不存在）→ <b style="color:var(--ok)">零声明</b></div></div>`;
    } else {
        decls.forEach(d => {
            html += `<div class="comp-row ${d.declared ? 'declared' : 'under'}">
              <span class="ic">${d.declared ? '🚨' : '○'}</span>
              <div class="comp-main"><b>${esc(d.name)}</b>
                <div class="comp-sub">成品 ${fmt(d.finished_pct, 6)}% ｜ 阈值 ${fmt(d.threshold_pct, 3)}% ｜ ${d.declared ? '超过阈值 → 必须标签声明' : '线下（余量 ' + fmt(d.margin_ratio, 1) + '×）'}</div></div>
              <span class="badge ${d.declared ? 'danger' : 'ok'}">${d.declared ? '需声明' : '免声明'}</span>
            </div>`;
        });
    }
    return html + `</div>`;
}

function subHTML(s) {
    return `<div class="sub-item">
      <div class="sub-side"><div class="sub-name">${esc(s.from_name)}</div>
        <div class="sub-meta">Δ ${s.from_delta >= 0 ? '+' : ''}${fmt(s.from_delta, 1)}% ｜ ${s.from_cost} 元/kg
          ${s.from_allergens.length ? '｜<span class="allergen-tag">' + s.from_allergens.map(esc).join('</span><span class="allergen-tag">') + '</span>' : '｜<span class="clean-tag">无致敏标记</span>'}</div></div>
      <div class="arrow">→<br><span class="sub-sim">相似 ${fmt(s.similarity, 2)}</span></div>
      <div class="sub-side"><div class="sub-name">${esc(s.to_name)}</div>
        <div class="sub-meta">Δ +${fmt(s.to_delta, 1)}% ｜ ${s.to_cost} 元/kg
          ${s.to_allergens.length ? '｜<span class="allergen-tag">' + s.to_allergens.map(esc).join('</span><span class="allergen-tag">') + '</span>' : '｜<span class="clean-tag">免声明</span>'}</div></div>
    </div>`;
}

function formulaTableHTML(rep, diffMap) {
    const catId = state.current.category;
    return `<table class="data">
      <thead><tr><th>原料</th><th>份额</th><th>类别限量</th><th>限量使用</th><th>成本贡献</th><th>致敏</th><th>Δ 轮次</th></tr></thead>
      <tbody>
      ${rep.rows.map(r => {
        const d = diffMap[r.id];
        const delta = d ? d.delta_pct : 0;
        const over = !r.cap_ok;
        return `<tr>
          <td><span class="mat-name">${esc(r.name)}</span><span class="mat-role">${esc(r.kind)} · ${esc(r.role)}</span></td>
          <td><b>${fmt(r.share_pct, 2)}%</b></td>
          <td>${fmt(r.cap_pct, 1)}%</td>
          <td><span class="cap-bar ${over ? 'over' : ''}"><i style="width:${Math.min(100, r.cap_usage_pct)}%"></i></span>${fmt(r.cap_usage_pct, 0)}%</td>
          <td>${fmt(r.cost_contrib, 1)} 元</td>
          <td>${Object.keys(r.allergens || {}).length
              ? Object.entries(r.allergens).map(([code, a]) => `<span class="allergen-tag" title="成品浓度 ${a.finished_pct}%">${esc((state.catalog.allergens[code] || code).split(' ')[0])}</span>`).join('')
              : '<span class="clean-tag">洁净</span>'}</td>
          <td class="${delta > 0.05 ? 'delta-pos' : delta < -0.05 ? 'delta-neg' : ''}">${delta ? (delta > 0 ? '+' : '') + fmt(delta, 2) : '—'}</td>
        </tr>`;
      }).join('')}
      </tbody></table>`;
}

/* ---------- 原料库 ---------- */
function catalogCard(p) {
    const catId = p.category;
    return `
    <div class="card" id="catalogCard">
      <div class="card-title">🧺 虚构原料库 <span class="hint">${state.catalog.materials.length} 种 · 点击检索</span></div>
      <input class="input catalog-search" id="catSearch" placeholder="搜索名称 / 香调 / 角色 / 致敏原…">
      <div class="catalog-list" id="catalogList">${catalogListHTML(catId, '')}</div>
    </div>`;
}

function catalogListHTML(catId, q) {
    const kw = q.trim().toLowerCase();
    const mats = state.catalog.materials.filter(m => {
        if (!kw) return true;
        const hay = [m.id, m.name, m.en, m.kind, m.role, m.desc, ...Object.keys(m.allergens || {}),
            ...Object.values(state.catalog.accords)].join(' ').toLowerCase();
        return hay.includes(kw);
    });
    if (!mats.length) return '<div class="small muted" style="padding:10px">没有匹配的原料。</div>';
    return mats.map(m => {
        const cap = m.limits[catId] ?? 100;
        const al = Object.keys(m.allergens || {});
        return `<div class="mat-card">
          <div class="mc-head">
            <div><span class="mc-name">${esc(m.name)}</span> <span class="mc-en">${esc(m.id)} · ${esc(m.en || '')}</span></div>
            <span class="mc-cost">${m.cost} 元/kg</span>
          </div>
          <div class="mc-tags">
            <span class="mini-badge">${esc(m.kind)}</span>
            <span class="mini-badge">挥发 ${fmt(m.volatility, 2)}</span>
            <span class="mini-badge">强度 ${fmt(m.intensity, 2)}</span>
            <span class="mini-badge">${esc(m.role)}</span>
            ${al.length ? al.map(c => `<span class="allergen-tag">${esc((state.catalog.allergens[c] || c).split(' ')[0])}</span>`).join('') : '<span class="clean-tag">无致敏标记</span>'}
          </div>
          <div class="mc-limits">${esc(catName(catId))} 限量 ≤ ${cap}%（配方份额）｜ 香调向量 ${Object.entries(m.vector).filter(([, v]) => v > 0.3).map(([k]) => state.catalog.accords[k]).join('·') || '弱香'}</div>
          <div class="mc-desc">${esc(m.desc)}</div>
        </div>`;
    }).join('');
}
function catName(id) { return state.catalog.categories.find(c => c.id === id)?.name || id; }

function bindCatalog(p) {
    const search = $('#catSearch');
    const list = $('#catalogList');
    search.addEventListener('input', () => {
        state.catFilter = search.value;
        list.innerHTML = catalogListHTML(p.category, search.value);
    });
}

/* ---------------- 启动 ---------------- */
boot();
