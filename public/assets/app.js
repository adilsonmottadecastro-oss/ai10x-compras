/* AI10x Compras — app (PWA). Sem build: JavaScript puro. */
'use strict';

const $ = (s, el = document) => el.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const brl = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const num = (v, d = 1) => (Number(v) || 0).toLocaleString('pt-BR', { maximumFractionDigits: d });
const km = (v) => (v === null || v === undefined || v === '' ? '' : `${num(v, 1)} km`);
const MESES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const DIAS = ['', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
const dateBR = (s) => new Date(s).toLocaleDateString('pt-BR', { day: '2-digit', month: 'short' });

const S = {
  token: localStorage.getItem('token') || '',
  me: null, config: {}, tab: 'lista', list: null, suggestions: [], offers: null, offerTab: 'suas_marcas',
  stores: [], dash: null, months: 6, receipts: [],
  cart: JSON.parse(localStorage.getItem('cart') || '[]'),
  compare: [null, null],
};

/* ---------------- API ---------------- */
async function api(path, opts = {}) {
  const headers = { ...(opts.headers || {}) };
  if (S.token) headers.Authorization = 'Bearer ' + S.token;
  let body = opts.body;
  if (body && !(body instanceof FormData)) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
  const res = await fetch('/api' + path, { method: opts.method || (body ? 'POST' : 'GET'), headers, body, credentials: 'include' });
  let data = null;
  try { data = await res.json(); } catch { data = null; }
  if (res.status === 401 && !path.startsWith('/auth')) { logout(true); throw new Error('Sessão expirada'); }
  if (!res.ok) throw new Error(data?.error || 'Falha na conexão. Tente de novo.');
  return data;
}

function toast(msg, ms = 2600) {
  document.querySelectorAll('.toast').forEach((t) => t.remove());
  const t = document.createElement('div');
  t.className = 'toast';
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), ms);
}

async function run(btn, fn) {
  const el = btn instanceof Element ? btn : null;
  const old = el?.innerHTML;
  if (el) { el.disabled = true; el.innerHTML = '<span class="spinner" style="width:16px;height:16px;border-width:2px"></span>'; }
  try { return await fn(); } catch (e) { toast(e.message || String(e), 4000); } finally { if (el) { el.disabled = false; el.innerHTML = old; } }
}

/* ---------------- Imagens ---------------- */
function pickFile(accept = 'image/*', capture = true) {
  return new Promise((resolve) => {
    const i = document.createElement('input');
    i.type = 'file'; i.accept = accept;
    if (capture) i.capture = 'environment';
    i.onchange = () => resolve(i.files[0] || null);
    i.click();
  });
}

async function toJpeg(file, max = 1800, q = 0.85) {
  if (!file.type.startsWith('image/') || file.type === 'image/heic') return file;
  const img = await createImageBitmap(file).catch(() => null);
  if (!img) return file;
  const s = Math.min(1, max / Math.max(img.width, img.height));
  const c = document.createElement('canvas');
  c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
  c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
  return new Promise((r) => c.toBlob((b) => r(b || file), 'image/jpeg', q));
}

async function upload(path, file, extra = {}) {
  const fd = new FormData();
  fd.append('file', await toJpeg(file), 'foto.jpg');
  Object.entries(extra).forEach(([k, v]) => v !== null && v !== undefined && fd.append(k, v));
  return api(path, { body: fd });
}

async function qrFromImage(file) {
  const img = await createImageBitmap(file);
  const c = document.createElement('canvas');
  const s = Math.min(1, 1400 / Math.max(img.width, img.height));
  c.width = img.width * s; c.height = img.height * s;
  const ctx = c.getContext('2d');
  ctx.drawImage(img, 0, 0, c.width, c.height);
  if ('BarcodeDetector' in window) {
    try { const r = await new BarcodeDetector({ formats: ['qr_code'] }).detect(c); if (r[0]) return r[0].rawValue; } catch {}
  }
  const d = ctx.getImageData(0, 0, c.width, c.height);
  return window.jsQR ? jsQR(d.data, d.width, d.height)?.data || null : null;
}

/* ---------------- Modal ---------------- */
function sheet(title, html, onMount) {
  closeSheet();
  const bg = document.createElement('div');
  bg.className = 'sheet-bg';
  bg.innerHTML = `<div class="sheet"><div class="grab"></div><div class="sheet-head"><h2>${title}</h2><button class="icon-btn" onclick="closeSheet()">✕</button></div><div class="sheet-body">${html}</div></div>`;
  bg.addEventListener('click', (e) => { if (e.target === bg) closeSheet(); });
  document.body.appendChild(bg);
  onMount && onMount($('.sheet-body', bg));
  return bg;
}
function closeSheet() { stopCamera(); document.querySelectorAll('.sheet-bg').forEach((b) => b.remove()); }

/* ---------------- Início ---------------- */
async function boot() {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});
  S.config = await api('/config').catch(() => ({}));
  if (!S.token) return renderAuth();
  try { S.me = await api('/me'); } catch { return renderAuth(); }
  const hash = location.hash.replace('#', '');
  S.tab = ['lista', 'ofertas', 'loja', 'gastos', 'mais'].includes(hash.split('/')[0]) ? hash.split('/')[0] : 'lista';
  renderShell();
  go(S.tab, hash.split('/')[1]);
}

function logout(silent) {
  if (!silent) api('/auth/logout').catch(() => {});
  localStorage.removeItem('token');
  S.token = '';
  renderAuth();
}

/* ---------------- Login ---------------- */
function renderAuth(mode = 'login') {
  const invite = new URLSearchParams(location.search).get('convite') || '';
  if (invite) mode = 'register';
  $('#app').innerHTML = `
  <div class="auth">
    <div class="hero"><div class="brand-logo">AI10x</div><h1>AI10x Compras</h1>
      <p class="muted">Sua lista de compras inteligente: ofertas dos mercados perto de casa, histórico de preços e controle de gastos.</p></div>
    <div class="tabs"><button class="${mode === 'login' ? 'on' : ''}" onclick="renderAuth('login')">Entrar</button><button class="${mode === 'register' ? 'on' : ''}" onclick="renderAuth('register')">Criar conta</button></div>
    <form class="stack" onsubmit="return submitAuth(event, '${mode}')">
      ${mode === 'register' ? `<div class="field"><label>Seu nome</label><input class="input" name="name" required autocomplete="name"></div>
        <div class="field"><label>WhatsApp (para usar a lista pelo WhatsApp)</label><input class="input" name="phone" inputmode="tel" placeholder="(21) 99999-9999"></div>` : ''}
      <div class="field"><label>E-mail</label><input class="input" name="email" type="email" required autocomplete="email"></div>
      <div class="field"><label>Senha</label><input class="input" name="password" type="password" required minlength="6" autocomplete="${mode === 'login' ? 'current-password' : 'new-password'}"></div>
      ${mode === 'register' ? `<div class="field"><label>Código de convite da família (opcional)</label><input class="input" name="invite_code" value="${esc(invite)}" placeholder="Deixe em branco para criar uma casa nova" style="text-transform:uppercase"></div>` : ''}
      <button class="btn primary block" type="submit">${mode === 'login' ? 'Entrar' : 'Criar conta'}</button>
    </form>
  </div>`;
}

async function submitAuth(e, mode) {
  e.preventDefault();
  const data = Object.fromEntries(new FormData(e.target));
  await run(e.target.querySelector('button[type=submit]'), async () => {
    const r = await api(mode === 'login' ? '/auth/login' : '/auth/register', { body: data });
    S.token = r.token;
    localStorage.setItem('token', r.token);
    history.replaceState(null, '', '/');
    await boot();
  });
  return false;
}

/* ---------------- Estrutura ---------------- */
function renderShell() {
  $('#app').innerHTML = `
  <header class="topbar"><div class="brand"><div class="brand-logo">AI10x</div><div>Compras<small>${esc(S.me.household?.name || '')}</small></div></div>
    <div class="grow"></div><button class="icon-btn" onclick="shareList()" title="Enviar lista">📤</button></header>
  <main id="view"></main>
  <nav class="nav">
    ${[['lista', '📝', 'Lista'], ['ofertas', '🔥', 'Ofertas'], ['loja', '📷', 'Na loja'], ['gastos', '📊', 'Gastos'], ['mais', '⚙️', 'Mais']]
      .map(([k, i, l]) => `<button data-tab="${k}" class="${k === 'loja' ? 'fab' : ''}" onclick="go('${k}')"><span class="ni">${i}</span>${l}</button>`).join('')}
  </nav>`;
}

function go(tab, sub) {
  S.tab = tab;
  history.replaceState(null, '', '#' + tab);
  document.querySelectorAll('.nav button').forEach((b) => b.classList.toggle('on', b.dataset.tab === tab));
  window.scrollTo(0, 0);
  ({ lista: viewList, ofertas: viewOffers, loja: viewStore, gastos: viewDash, mais: viewMore })[tab](sub);
}
const V = () => $('#view');
const loading = (msg = 'Carregando...') => `<div class="loading"><span class="spinner"></span>${msg}</div>`;

/* ================= LISTA ================= */
async function viewList() {
  V().innerHTML = `<div class="view">
    <form class="composer" onsubmit="return addItems(event)">
      <input id="newItem" placeholder="Ex.: arroz, 2 leites, café Pilão" autocomplete="off" enterkeyhint="done">
      ${('webkitSpeechRecognition' in window || 'SpeechRecognition' in window) ? '<button type="button" class="icon-btn" onclick="voiceAdd(this)" title="Falar">🎤</button>' : ''}
      <button class="icon-btn primary" type="submit">＋</button>
    </form>
    <div id="sugg"></div>
    <div id="listActions" class="row wrap"></div>
    <div id="items">${loading()}</div>
  </div>`;
  await Promise.all([loadList(), loadSuggestions()]);
}

async function loadList() {
  S.list = await api('/list');
  renderItems();
}
async function loadSuggestions() {
  S.suggestions = await api('/list/suggestions').catch(() => []);
  const el = $('#sugg');
  if (!el) return;
  el.innerHTML = S.suggestions.length ? `<div class="section-title"><h2>✨ Pelo seu consumo</h2><button class="btn ghost sm" onclick="addAllSuggestions(this)">Adicionar todas</button></div>
    <div class="chips">${S.suggestions.map((s, i) => `<button class="chip sugg" title="${esc(s.motivo)}" onclick="addSuggestion(${i}, this)">＋ ${esc(s.name)}${s.melhor_preco ? ` <span class="tag orange">${brl(s.melhor_preco.price)}</span>` : ''}</button>`).join('')}</div>` : '';
}

function renderItems() {
  const items = S.list.items;
  const open = items.filter((i) => !i.checked);
  const done = items.filter((i) => i.checked);
  const est = open.reduce((t, i) => t + (i.melhor_preco ? Number(i.melhor_preco.price) * Number(i.quantity) : 0), 0);
  $('#listActions').innerHTML = items.length ? `
    <button class="btn primary sm" onclick="whereToBuy()">🧭 Onde comprar</button>
    <button class="btn sm" onclick="tips(this)">💡 Dicas da IA</button>
    ${done.length ? '<button class="btn sm" onclick="finishList(this)">✔️ Finalizar compra</button>' : ''}
    <span class="grow"></span>${est ? `<span class="small muted">Estimado <b class="num">${brl(est)}</b></span>` : ''}` : '';
  if (!items.length) {
    $('#items').innerHTML = `<div class="empty"><div class="big">🛒</div><h3>Lista vazia</h3><p>Digite acima, fale pelo 🎤, ou mande pelo WhatsApp:<br><i>"acabou o café e 2kg de batata"</i></p></div>`;
    return;
  }
  const groups = {};
  open.forEach((i) => (groups[i.category || 'Outros'] ||= { icon: i.icon || '🛒', items: [] }).items.push(i));
  let html = Object.entries(groups).map(([cat, g]) => `<div class="group-title">${g.icon} ${esc(cat)}</div>${g.items.map(itemHtml).join('')}`).join('');
  if (done.length) html += `<div class="group-title">✅ No carrinho (${done.length})</div>${done.map(itemHtml).join('')}`;
  $('#items').innerHTML = html;
}

function itemHtml(i) {
  const q = Number(i.quantity);
  const best = i.melhor_preco;
  return `<div class="item ${i.checked ? 'done' : ''}">
    <div class="check ${i.checked ? 'on' : ''}" onclick="toggleItem(${i.id}, ${!i.checked})">${i.checked ? '✓' : ''}</div>
    <div class="thumb" ${i.product_id ? `onclick="productSheet(${i.product_id})"` : ''}>${i.image_url ? `<img src="${esc(i.image_url)}" loading="lazy" alt="">` : (i.icon || '🛒')}</div>
    <div class="grow">
      <div class="item-name ellipsis">${esc(i.product_name || i.text)}</div>
      <div class="small muted ellipsis">${i.brand ? esc(i.brand) + ' · ' : ''}${i.source === 'whatsapp' ? '💬 ' : ''}${esc(i.added_by_name || '')}</div>
      ${best ? `<div class="tiny"><span class="tag ${best.source === 'encarte' ? 'orange' : 'green'}">${best.source === 'encarte' ? '🔥' : '🧾'} ${brl(best.price)} · ${esc(best.store_name)}</span></div>` : ''}
    </div>
    <div class="qty"><button onclick="qty(${i.id}, ${Math.max(0, q - 1)})">−</button><span>${num(q, 2)}${i.unit !== 'un' ? esc(i.unit) : ''}</span><button onclick="qty(${i.id}, ${q + 1})">+</button></div>
  </div>`;
}

async function addItems(e) {
  e.preventDefault();
  const input = $('#newItem');
  const text = input.value.trim();
  if (!text) return false;
  input.value = '';
  await run(null, async () => {
    const r = await api('/list/items', { body: { text } });
    S.list = r.list;
    renderItems();
    toast('Anotado: ' + r.added.join(', '));
  });
  return false;
}

function voiceAdd(btn) {
  const R = window.SpeechRecognition || window.webkitSpeechRecognition;
  const rec = new R();
  rec.lang = 'pt-BR';
  rec.interimResults = false;
  btn.textContent = '🔴';
  rec.onresult = (e) => { $('#newItem').value = e.results[0][0].transcript; $('.composer').requestSubmit(); };
  rec.onend = () => { btn.textContent = '🎤'; };
  rec.start();
}

async function toggleItem(id, checked) {
  const it = S.list.items.find((i) => i.id === id);
  if (it) { it.checked = checked; renderItems(); }
  await run(null, async () => { S.list = await api('/list/items/' + id, { method: 'PATCH', body: { checked } }); renderItems(); });
}
async function qty(id, q) {
  await run(null, async () => {
    S.list = q <= 0 ? await api('/list/items/' + id, { method: 'DELETE', body: {} }) : await api('/list/items/' + id, { method: 'PATCH', body: { quantity: q } });
    renderItems();
  });
}
async function addSuggestion(i, btn) {
  const s = S.suggestions[i];
  await run(btn, async () => {
    const r = await api('/list/items', { body: { items: [{ text: s.name, product_id: s.product_id, quantity: s.quantidade_sugerida }], source: 'sugestao' } });
    S.list = r.list; renderItems(); btn.remove();
  });
}
async function addAllSuggestions(btn) {
  await run(btn, async () => {
    const r = await api('/list/items', { body: { items: S.suggestions.map((s) => ({ text: s.name, product_id: s.product_id, quantity: s.quantidade_sugerida })), source: 'sugestao' } });
    S.list = r.list; renderItems(); $('#sugg').innerHTML = '';
  });
}
async function finishList(btn) {
  if (!confirm('Finalizar a compra? Os itens marcados saem da lista e os que faltam passam para a próxima.')) return;
  await run(btn, async () => { S.list = await api('/list/finish', { body: {} }); renderItems(); toast('Compra finalizada! Registre o cupom em "Na loja" para guardar os preços.'); });
}

async function whereToBuy() {
  sheet('🧭 Onde comprar', loading('Comparando mercados...'));
  const w = await api('/list/where').catch((e) => ({ erro: e.message }));
  const body = $('.sheet-body');
  if (!body) return;
  if (w.erro) { body.innerHTML = `<p>${esc(w.erro)}</p>`; return; }
  if (!w.mercados.length) {
    body.innerHTML = `<div class="empty"><div class="big">🔎</div><p>Ainda não tenho preços dos itens da sua lista nos mercados perto de você.</p><p class="small">Cadastre o endereço e busque os mercados em <b>Mais</b>, e registre seus cupons. Os encartes são lidos todo dia.</p></div>`;
    return;
  }
  body.innerHTML = `<p class="small muted">${w.total_itens} itens na lista · ${w.itens_sem_preco} ainda sem preço conhecido</p>
    <div class="stack">${w.mercados.map((m, i) => `<div class="card flat store-row"><div class="rank ${i === 0 ? 'r1' : ''}">${i + 1}</div>
      <div class="grow"><h3>${esc(m.name)}</h3><div class="small muted">${km(m.distance_km)} · ${m.itens_com_preco} de ${w.total_itens} itens com preço · ${m.itens_mais_baratos} mais baratos aqui</div></div>
      <div class="num" style="font-weight:800">${brl(m.total_estimado)}</div></div>`).join('')}</div>
    ${w.mercados.length > 1 ? `<p class="small muted center">Comprando cada item onde está mais barato: <b>${brl(w.total_ideal_dividindo)}</b></p>` : ''}`;
}

async function tips(btn) {
  if (!S.config.ia) return toast('Configure a chave da OpenAI no servidor para usar as dicas.');
  await run(btn, async () => {
    const t = await api('/list/tips');
    sheet('💡 Dicas para sua lista', `${t.nota_saude !== undefined ? `<div class="card flat row"><div style="font-size:30px;font-weight:900;color:var(--primary)">${num(t.nota_saude, 0)}<span class="small muted">/10</span></div><div class="small">${esc(t.comentario_saude || '')}</div></div>` : ''}
      <div class="stack" style="margin-top:12px">${(t.dicas || []).map((d) => `<div class="card flat">${esc(d)}</div>`).join('')}</div>`);
  });
}

async function shareList() {
  const r = await api('/list/whatsapp-text').catch(() => null);
  if (!r) return;
  const text = r.text.replace(/\*/g, '');
  if (navigator.share) navigator.share({ text }).catch(() => {});
  else window.open('https://wa.me/?text=' + encodeURIComponent(r.text), '_blank');
}

async function productSheet(id) {
  sheet('Produto', loading());
  const p = await api('/products/' + id);
  const hist = p.historico || [];
  const pts = hist.filter((h) => h.source !== 'encarte' || true).slice(0, 30).reverse();
  const max = Math.max(...pts.map((h) => Number(h.price)), 1);
  $('.sheet-body').innerHTML = `<div class="row"><div class="thumb" style="width:72px;height:72px">${p.image_url ? `<img src="${esc(p.image_url)}">` : p.icon || '🛒'}</div>
    <div class="grow"><h2>${esc(p.name)}</h2><div class="small muted">${esc(p.brand || '')} ${p.category ? '· ' + esc(p.category) : ''} ${p.nutriscore ? `· Nutri-Score <b>${p.nutriscore}</b>` : ''}</div>
    ${p.preco_unitario ? `<div class="small">≈ ${brl(p.preco_unitario.valor)}/${p.preco_unitario.unidade}</div>` : ''}</div></div>
    ${pts.length > 1 ? `<div class="card flat" style="margin-top:12px"><h3>Preço ao longo do tempo</h3><div class="bars" style="height:110px">${pts.map((h) => `<div class="bar"><div class="fill" style="height:${(Number(h.price) / max) * 100}%;background:${h.source === 'encarte' ? 'var(--accent)' : 'var(--primary)'}"></div></div>`).join('')}</div>
      <div class="tiny muted">🟩 pago (nota) · 🟧 encarte</div></div>` : ''}
    <div class="list-plain" style="margin-top:8px">${hist.slice(0, 25).map((h) => `<div class="row between"><div><b class="num">${brl(h.price)}</b> <span class="small muted">${esc(h.store_name || '—')}</span></div><div class="small muted">${h.source === 'nota' ? '🧾' : h.source === 'encarte' ? '🔥' : '🏷️'} ${dateBR(h.observed_at)}</div></div>`).join('') || '<div class="muted">Sem histórico ainda.</div>'}</div>`;
}

/* ================= OFERTAS ================= */
async function viewOffers() {
  V().innerHTML = `<div class="view">
    <div class="row"><h1 class="grow">Ofertas</h1></div>
    <form class="composer" onsubmit="event.preventDefault();loadOffers(this.q.value)"><input name="q" placeholder="Buscar oferta (ex.: café, Omo)"><button class="icon-btn primary">🔎</button></form>
    <div class="chips" id="offerTabs"></div>
    <div id="offerList">${loading('Buscando ofertas...')}</div>
  </div>`;
  await loadOffers();
}
async function loadOffers(q = '') {
  S.offers = await api('/offers' + (q ? '?q=' + encodeURIComponent(q) : ''));
  renderOffers();
}
function renderOffers() {
  const labels = { suas_marcas: '⭐ Suas marcas', similares: '🔁 Similares', outras: '🛍️ Outras' };
  $('#offerTabs').innerHTML = Object.entries(labels).map(([k, l]) => `<button class="chip ${S.offerTab === k ? 'on' : ''}" onclick="S.offerTab='${k}';renderOffers()">${l} (${S.offers[k].length})</button>`).join('');
  const list = S.offers[S.offerTab];
  if (!list.length) {
    $('#offerList').innerHTML = `<div class="empty"><div class="big">🔥</div><p>${S.offerTab === 'suas_marcas' ? 'Nenhuma oferta das marcas que você compra agora. Registre seus cupons para eu aprender seu consumo.' : S.offerTab === 'similares' ? 'Nenhum similar compatível com seu perfil agora.' : 'Ainda não li encartes dos mercados perto de você. Configure em Mais › Mercados.'}</p></div>`;
    return;
  }
  $('#offerList').innerHTML = `<div class="offers">${list.map((o) => `<div class="offer">
      ${o.desconto_pct > 0 ? `<span class="badge tag red">-${o.desconto_pct}%</span>` : ''}
      <div class="pic" onclick="productSheet(${o.product_id})">${o.image_url ? `<img src="${esc(o.image_url)}" loading="lazy">` : o.icon || '🛒'}</div>
      <div class="name">${esc(o.name)}${o.brand ? ` <span class="muted">${esc(o.brand)}</span>` : ''}</div>
      <div class="price num">${brl(o.price)}</div>
      ${o.preco_unitario ? `<div class="tiny muted">${brl(o.preco_unitario.valor)}/${o.preco_unitario.unidade}</div>` : ''}
      <div class="tiny muted ellipsis">📍 ${esc(o.store_name)} ${km(o.distance_km) ? '· ' + km(o.distance_km) : ''}</div>
      ${o.menor_que_paguei && Number(o.price) < Number(o.menor_que_paguei) ? `<span class="tag green">Menor que você já pagou</span>` : ''}
      ${o.similar_de ? `<div class="tiny muted">Similar a ${esc(o.similar_de)}</div>` : ''}
      ${o.na_lista ? '<span class="tag green">✅ Na sua lista</span>' : `<button class="btn sm primary" onclick="addOffer(${o.product_id}, '${esc(o.name).replace(/'/g, '')}', this, ${o.similar_de ? 'true' : 'false'})">＋ Lista</button>`}
      ${o.similar_de && !o.na_lista ? `<button class="btn sm ghost" onclick="rejectSimilar(${o.product_id}, this)">Não quero similar</button>` : ''}
    </div>`).join('')}</div>`;
}
async function addOffer(pid, name, btn, similar) {
  await run(btn, async () => {
    await api('/list/items', { body: { items: [{ text: name, product_id: pid, quantity: 1 }], source: 'manual' } });
    if (similar) api('/offers/feedback', { body: { product_id: pid, accepted: true } });
    btn.outerHTML = '<span class="tag green">✅ Na sua lista</span>';
  });
}
async function rejectSimilar(pid, btn) {
  await api('/offers/feedback', { body: { product_id: pid, accepted: false } }).catch(() => {});
  btn.closest('.offer').remove();
  toast('Entendido. Vou priorizar suas marcas.');
}

/* ================= NA LOJA ================= */
function viewStore(sub) {
  const total = S.cart.reduce((t, i) => t + i.price * i.qty, 0);
  V().innerHTML = `<div class="view">
    <h1>Na loja</h1>
    <div class="tiles">
      <button class="tile" onclick="scanReceipt()"><div class="ic">🧾</div><h3>Ler cupom fiscal</h3><div class="small muted">QR Code da nota: guarda produtos e preços</div></button>
      <button class="tile" onclick="labelToCart()"><div class="ic">🏷️</div><h3>Etiqueta → carrinho</h3><div class="small muted">Foto da etiqueta e quantidade, eu somo</div></button>
      <button class="tile" onclick="compareSheet()"><div class="ic">⚖️</div><h3>Comparar preços</h3><div class="small muted">Qual compensa: por kg, litro ou unidade</div></button>
      <button class="tile" onclick="receiptPhoto()"><div class="ic">📸</div><h3>Foto do cupom</h3><div class="small muted">Quando o QR Code não funcionar</div></button>
    </div>
    <div class="card"><div class="row between"><div><div class="small muted">Carrinho agora</div><div class="cart-total num">${brl(total)}</div></div>
      <div class="row"><button class="btn sm" onclick="manualCart()">＋ Manual</button>${S.cart.length ? '<button class="btn sm danger" onclick="clearCart()">Limpar</button>' : ''}</div></div>
      ${S.cart.length ? `<div class="list-plain" style="margin-top:8px">${S.cart.map((c, i) => `<div class="row"><div class="grow"><div class="ellipsis" style="font-weight:600">${esc(c.name)}</div><div class="small muted">${num(c.qty, 3)} × ${brl(c.price)}</div></div><b class="num">${brl(c.price * c.qty)}</b><button class="icon-btn" style="width:30px;height:30px" onclick="S.cart.splice(${i},1);saveCart();viewStore()">✕</button></div>`).join('')}</div>` : '<p class="small muted">Tire foto das etiquetas enquanto pega os produtos e veja o total sem calculadora.</p>'}
    </div>
    <div class="section-title"><h2>Compras registradas</h2></div>
    <div id="receipts">${loading()}</div>
  </div>`;
  loadReceipts();
  if (sub === 'qr') scanReceipt();
}
const saveCart = () => localStorage.setItem('cart', JSON.stringify(S.cart));
function clearCart() { if (confirm('Limpar o carrinho?')) { S.cart = []; saveCart(); viewStore(); } }

async function loadReceipts() {
  S.receipts = await api('/receipts').catch(() => []);
  const el = $('#receipts');
  if (!el) return;
  el.innerHTML = S.receipts.length ? `<div class="card list-plain">${S.receipts.map((r) => `<div class="row" onclick="receiptSheet(${r.id})" style="cursor:pointer"><div class="thumb">🧾</div><div class="grow"><div style="font-weight:650" class="ellipsis">${esc(r.store_name || 'Mercado')}</div><div class="small muted">${new Date(r.purchased_at).toLocaleDateString('pt-BR')} · ${r.itens} itens</div></div><b class="num">${brl(r.total)}</b></div>`).join('')}</div>`
    : `<div class="empty"><div class="big">🧾</div><p>Nenhum cupom registrado. Depois de cada compra, leia o QR Code do cupom: é assim que eu monto seu histórico de preços.</p></div>`;
}

let camStream = null;
let camLoop = null;
function stopCamera() { if (camLoop) cancelAnimationFrame(camLoop); camLoop = null; if (camStream) camStream.getTracks().forEach((t) => t.stop()); camStream = null; }

function scanReceipt() {
  sheet('🧾 Ler QR Code do cupom', `<div class="video-wrap"><video id="cam" playsinline muted></video><div class="frame"></div></div>
    <p class="small muted center">Aponte para o QR Code no rodapé do cupom.</p>
    <div class="row"><button class="btn block" onclick="qrPhoto()">📷 Tirar foto do QR</button><button class="btn block" onclick="pasteUrl()">🔗 Colar link</button></div>`, startScanner);
}

async function startScanner() {
  const video = $('#cam');
  try {
    camStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } } });
  } catch {
    $('.video-wrap').innerHTML = '<div class="empty" style="color:#fff">Não consegui abrir a câmera. Use "Tirar foto do QR".</div>';
    return;
  }
  video.srcObject = camStream;
  await video.play();
  const c = document.createElement('canvas');
  const ctx = c.getContext('2d', { willReadFrequently: true });
  const detector = 'BarcodeDetector' in window ? new BarcodeDetector({ formats: ['qr_code'] }) : null;
  let busy = false;
  const tick = async () => {
    if (!camStream) return;
    if (!busy && video.readyState >= 2) {
      busy = true;
      let val = null;
      try {
        if (detector) { const r = await detector.detect(video); val = r[0]?.rawValue; }
        else if (window.jsQR) {
          c.width = video.videoWidth; c.height = video.videoHeight;
          ctx.drawImage(video, 0, 0);
          val = jsQR(ctx.getImageData(0, 0, c.width, c.height).data, c.width, c.height)?.data;
        }
      } catch {}
      busy = false;
      if (val) { stopCamera(); navigator.vibrate?.(80); return importReceiptUrl(val); }
    }
    camLoop = requestAnimationFrame(tick);
  };
  tick();
}

async function qrPhoto() {
  const f = await pickFile();
  if (!f) return;
  const val = await qrFromImage(f).catch(() => null);
  if (val) return importReceiptUrl(val);
  if (confirm('Não achei o QR Code na foto. Quer que eu leia o cupom inteiro pela foto?')) sendReceiptPhoto(f);
}
function pasteUrl() {
  const u = prompt('Cole o link do QR Code do cupom:');
  if (u) importReceiptUrl(u.trim());
}
async function receiptPhoto() { const f = await pickFile(); if (f) sendReceiptPhoto(f); }
async function sendReceiptPhoto(f) {
  sheet('🧾 Lendo cupom', loading('Lendo a foto com IA...'));
  try { showReceiptResult(await upload('/receipts/photo', f)); } catch (e) { $('.sheet-body').innerHTML = `<p>⚠️ ${esc(e.message)}</p>`; }
}
async function importReceiptUrl(url) {
  sheet('🧾 Lendo cupom', loading('Consultando a Sefaz...'));
  try { showReceiptResult(await api('/receipts/url', { body: { url } })); } catch (e) {
    $('.sheet-body').innerHTML = `<p>⚠️ ${esc(e.message)}</p><button class="btn block" onclick="receiptPhoto()">📸 Enviar foto do cupom</button>`;
  }
}
function showReceiptResult(r) {
  if (S.tab === 'loja') loadReceipts();
  receiptSheet(r.receipt.id, r.duplicado ? 'Este cupom já estava registrado.' : '✅ Compra registrada!', r.receipt);
}
async function receiptSheet(id, banner = '', data = null) {
  if (!data) { sheet('Compra', loading()); data = await api('/receipts/' + id); }
  const items = data.items || [];
  const html = `${banner ? `<div class="card flat" style="margin-bottom:10px"><b>${banner}</b></div>` : ''}
    <div class="row between"><div><h2>${esc(data.store_name || 'Mercado')}</h2><div class="small muted">${new Date(data.purchased_at).toLocaleString('pt-BR')} · ${items.length} itens</div></div><div class="cart-total num" style="font-size:22px">${brl(data.total)}</div></div>
    <div class="list-plain" style="margin-top:8px">${items.map((it) => {
      const prev = it.preco_anterior !== null ? Number(it.preco_anterior) : null;
      const cur = Number(it.unit_price);
      const diff = prev ? ((cur / prev) - 1) * 100 : null;
      return `<div class="row"><div class="thumb" style="width:38px;height:38px;font-size:18px">${it.image_url ? `<img src="${esc(it.image_url)}">` : it.icon || '🛒'}</div>
        <div class="grow"><div class="ellipsis" style="font-weight:600">${esc(it.product_name || it.raw_name)}</div><div class="small muted">${num(it.quantity, 3)} × ${brl(cur)} ${diff !== null && Math.abs(diff) >= 1 ? `<span class="tag ${diff > 0 ? 'red' : 'green'}">${diff > 0 ? '▲' : '▼'} ${num(Math.abs(diff), 0)}%</span>` : ''}</div></div>
        <b class="num">${brl(it.total)}</b></div>`;
    }).join('')}</div>
    <button class="btn danger block" style="margin-top:12px" onclick="deleteReceipt(${data.id})">Excluir este cupom</button>`;
  const body = $('.sheet-body');
  if (body) { body.innerHTML = html; $('.sheet-head h2').textContent = 'Compra'; } else sheet('Compra', html);
}
async function deleteReceipt(id) {
  if (!confirm('Excluir o cupom e os preços registrados por ele?')) return;
  await run(null, async () => { await api('/receipts/' + id, { method: 'DELETE', body: {} }); closeSheet(); loadReceipts(); });
}

async function labelToCart() {
  if (!S.config.ia) return toast('A leitura de etiqueta precisa da chave da OpenAI no servidor.');
  const f = await pickFile();
  if (!f) return;
  sheet('🏷️ Etiqueta', loading('Lendo etiqueta...'));
  try {
    const l = await upload('/tools/label', f);
    const others = l.outros_mercados || [];
    $('.sheet-body').innerHTML = `<div class="card flat"><h3>${esc(l.name || 'Produto')}</h3><div class="small muted">${esc(l.brand || '')} ${esc(l.size || '')}</div>
      <div class="cart-total num" style="color:var(--accent)">${brl(l.price)}</div>${l.preco_unitario ? `<div class="small muted">${brl(l.preco_unitario.valor)}/${l.preco_unitario.unidade}</div>` : ''}
      ${l.promo ? `<span class="tag orange">${esc(l.promo)}</span>` : ''}
      ${l.menor_que_ja_paguei && Number(l.menor_que_ja_paguei) < Number(l.price) ? `<div class="small" style="margin-top:6px">Você já pagou <b>${brl(l.menor_que_ja_paguei)}</b> nele.</div>` : ''}</div>
      ${others.length ? `<div class="card flat" style="margin-top:10px;border-color:var(--accent)"><b>⚠️ Mais barato perto de você:</b>${others.slice(0, 3).map((o) => `<div class="small">${brl(o.price)} no ${esc(o.store_name)} ${km(o.distance_km) ? '(' + km(o.distance_km) + ')' : ''}</div>`).join('')}</div>` : ''}
      <form class="stack" style="margin-top:12px" onsubmit="return confirmCart(event)">
        <input type="hidden" name="name" value="${esc((l.name || 'Produto') + (l.size ? ' ' + l.size : ''))}"><input type="hidden" name="price" value="${Number(l.price) || 0}">
        <div class="field"><label>Quantidade (ou peso em kg)</label><input class="input" name="qty" type="number" step="0.001" min="0.001" value="1" inputmode="decimal"></div>
        <button class="btn primary block">Adicionar ao carrinho</button></form>`;
  } catch (e) { $('.sheet-body').innerHTML = `<p>⚠️ ${esc(e.message)}</p>`; }
}
function confirmCart(e) {
  e.preventDefault();
  const d = Object.fromEntries(new FormData(e.target));
  S.cart.push({ name: d.name, price: Number(d.price), qty: Number(d.qty) || 1 });
  saveCart(); closeSheet(); viewStore(); toast('Adicionado ao carrinho');
  return false;
}
function manualCart() {
  sheet('＋ Item no carrinho', `<form class="stack" onsubmit="return confirmCart(event)">
    <div class="field"><label>Produto</label><input class="input" name="name" required></div>
    <div class="row"><div class="field grow"><label>Preço (R$)</label><input class="input" name="price" type="number" step="0.01" required inputmode="decimal"></div>
    <div class="field grow"><label>Quantidade</label><input class="input" name="qty" type="number" step="0.001" value="1" inputmode="decimal"></div></div>
    <button class="btn primary block">Adicionar</button></form>`);
}

function compareSheet() {
  const slot = (i) => {
    const c = S.compare[i];
    return `<div class="card flat stack"><div class="row between"><h3>Produto ${i + 1}</h3>${S.config.ia ? `<button class="btn sm" onclick="compareLabel(${i}, this)">📷 Etiqueta</button>` : ''}</div>
      <input class="input" placeholder="Nome (opcional)" value="${esc(c?.name || '')}" onchange="setCmp(${i},'name',this.value)">
      <div class="row"><input class="input" placeholder="Preço R$" type="number" step="0.01" inputmode="decimal" value="${c?.price ?? ''}" onchange="setCmp(${i},'price',this.value)">
      <input class="input" placeholder="Tamanho: 800g, 1,2kg, 2L" value="${esc(c?.size || '')}" onchange="setCmp(${i},'size',this.value)"></div></div>`;
  };
  sheet('⚖️ Comparar preços', `<div class="stack">${slot(0)}${slot(1)}<button class="btn primary block" onclick="doCompare(this)">Comparar</button><div id="cmpResult"></div></div>`);
}
function setCmp(i, k, v) { S.compare[i] = { ...(S.compare[i] || {}), [k]: v }; }
async function compareLabel(i, btn) {
  const f = await pickFile();
  if (!f) return;
  await run(btn, async () => {
    const l = await upload('/tools/label', f);
    S.compare[i] = { name: l.name, price: l.price, size: l.size || '' };
    compareSheet();
  });
}
async function doCompare(btn) {
  await run(btn, async () => {
    const r = await api('/tools/compare', { body: { items: S.compare.filter(Boolean).map((c) => ({ ...c, price: Number(String(c.price).replace(',', '.')) })) } });
    $('#cmpResult').innerHTML = `<div class="card highlight"><h2>${esc(r.veredito)}</h2>${r.itens.map((it) => it.preco_unitario ? `<div class="small">${esc(it.name)}: ${brl(it.preco_unitario.valor)}/${it.preco_unitario.unidade}</div>` : '').join('')}</div>`;
  });
}

/* ================= GASTOS ================= */
async function viewDash() {
  V().innerHTML = `<div class="view"><div class="row"><h1 class="grow">Gastos</h1>
    <select class="input" style="width:auto" onchange="S.months=+this.value;viewDash()">${[1, 3, 6, 12].map((m) => `<option value="${m}" ${S.months === m ? 'selected' : ''}>${m === 1 ? 'Este mês' : m + ' meses'}</option>`).join('')}</select></div>
    <div id="dash">${loading()}</div></div>`;
  const d = await api('/dashboard?months=' + S.months);
  S.dash = d;
  if (!d.mensal.length) {
    $('#dash').innerHTML = `<div class="empty"><div class="big">📊</div><h3>Sem compras registradas</h3><p>Leia o QR Code dos seus cupons em <b>Na loja</b> e eu monto seus gastos por categoria, mês e dia, e mostro se você está economizando.</p><button class="btn primary" onclick="go('loja','qr')">Ler cupom agora</button></div>`;
    return;
  }
  const maxM = Math.max(...d.mensal.map((m) => Number(m.total)));
  const curMonth = new Date().toISOString().slice(0, 7);
  const maxC = Math.max(...d.categorias.map((c) => Number(c.total)), 1);
  const neutral = Math.max(0, 100 - d.saudavel_pct - d.pouco_saudavel_pct);
  const maxD = Math.max(...d.dia_semana.map((x) => Number(x.total)), 1);
  $('#dash').innerHTML = `
    <div class="kpis">
      <div class="kpi"><div class="l">Total no período</div><div class="v num">${brl(d.total_periodo)}</div></div>
      <div class="kpi"><div class="l">Ticket médio</div><div class="v num">${brl(d.ticket_medio)}</div></div>
      <div class="kpi"><div class="l">${d.economia >= 0 ? 'Economia vs. média' : 'Pagou acima da média'}</div><div class="v num" style="color:${d.economia >= 0 ? 'var(--primary)' : 'var(--danger)'}">${brl(Math.abs(d.economia))}</div></div>
      <div class="kpi"><div class="l">Compras</div><div class="v num">${d.mensal.reduce((t, m) => t + Number(m.compras), 0)}</div></div>
    </div>
    <div class="card"><h3>Por mês</h3><div class="bars">${d.mensal.map((m) => `<div class="bar ${m.mes === curMonth ? 'cur' : ''}"><div class="vl">${Number(m.total) >= 1000 ? num(Number(m.total) / 1000, 1) + 'k' : num(m.total, 0)}</div><div class="fill" style="height:${(Number(m.total) / maxM) * 100}%"></div><div class="lb">${MESES[+m.mes.slice(5) - 1]}</div></div>`).join('')}</div></div>
    <div class="card"><div class="row between"><h3>Alimentação saudável</h3><b>${d.saudavel_pct}%</b></div>
      <div class="meter" style="margin:10px 0 6px"><div class="good" style="width:${d.saudavel_pct}%"></div><div class="neutral" style="width:${neutral}%"></div><div class="bad" style="width:${d.pouco_saudavel_pct}%"></div></div>
      <div class="tiny muted">🟩 saudável (hortifrúti, carnes, laticínios) · 🟧 pouco saudável ${d.pouco_saudavel_pct}% (doces, refrigerantes, congelados, frios, álcool)</div></div>
    <div class="card"><h3 style="margin-bottom:12px">Por categoria</h3>${d.categorias.map((c) => `<div class="hbar"><span>${c.icon}</span><div><div class="small row between"><span>${esc(c.categoria)}</span><span class="muted">${num((Number(c.total) / d.total_periodo) * 100, 0)}%</span></div><div class="track"><div style="width:${(Number(c.total) / maxC) * 100}%"></div></div></div><b class="small num">${brl(c.total)}</b></div>`).join('')}</div>
    ${d.variacao_precos.length ? `<div class="card"><h3>Preços que mais mudaram</h3><div class="list-plain">${d.variacao_precos.map((v) => `<div class="row" onclick="productSheet(${v.id})" style="cursor:pointer"><div class="grow ellipsis">${esc(v.name)}</div><span class="small muted num">${brl(v.primeiro)} → ${brl(v.ultimo)}</span><span class="tag ${Number(v.variacao_pct) > 0 ? 'red' : 'green'}">${Number(v.variacao_pct) > 0 ? '▲' : '▼'} ${num(Math.abs(v.variacao_pct), 0)}%</span></div>`).join('')}</div></div>` : ''}
    <div class="card"><h3>Mais gastos</h3><div class="list-plain">${d.top_produtos.map((p) => `<div class="row" onclick="productSheet(${p.id})" style="cursor:pointer"><div class="thumb" style="width:36px;height:36px;font-size:16px">${p.image_url ? `<img src="${esc(p.image_url)}">` : '🛒'}</div><div class="grow ellipsis">${esc(p.name)}</div><b class="small num">${brl(p.total)}</b></div>`).join('')}</div></div>
    <div class="card"><h3>Dia da semana</h3><div class="bars" style="height:110px">${[1, 2, 3, 4, 5, 6, 7].map((dd) => { const x = d.dia_semana.find((y) => Number(y.dia) === dd); const v = x ? Number(x.total) : 0; return `<div class="bar"><div class="fill" style="height:${(v / maxD) * 100}%"></div><div class="lb">${DIAS[dd]}</div></div>`; }).join('')}</div></div>`;
}

/* ================= MAIS ================= */
async function viewMore() {
  S.me = await api('/me');
  const h = S.me.household || {};
  const u = S.me.user;
  const invite = `${location.origin}/?convite=${h.invite_code}`;
  V().innerHTML = `<div class="view"><h1>Mais</h1>
    <div class="card stack"><h2>🏠 Casa</h2>
      <form class="stack" onsubmit="return saveHouse(event)">
        <div class="field"><label>Nome</label><input class="input" name="name" value="${esc(h.name)}"></div>
        <div class="field"><label>Endereço de casa (para achar mercados perto)</label><input class="input" name="home_address" placeholder="Rua, número, bairro, cidade" value="${esc(h.home_address || '')}"></div>
        <div class="field"><label>Raio de busca: <b id="rv">${num(h.radius_km)} km</b></label><input type="range" name="radius_km" min="1" max="20" step="0.5" value="${h.radius_km || 5}" oninput="$('#rv').textContent=this.value.replace('.',',')+' km'"></div>
        <button class="btn primary">Salvar</button></form></div>
    <div class="card stack"><div class="row between"><h2>🏪 Mercados</h2><button class="btn sm primary" onclick="discoverStores(this)">🔎 Buscar perto de casa</button></div>
      <div id="stores">${loading()}</div></div>
    <div class="card stack"><h2>👨‍👩‍👧 Família</h2>
      <div class="small">Código de convite: <b style="font-size:18px;letter-spacing:.1em">${esc(h.invite_code)}</b></div>
      <div class="row wrap"><button class="btn sm" onclick="navigator.share ? navigator.share({text:'Entra na nossa lista de compras no AI10x Compras: ${invite}'}) : (navigator.clipboard.writeText('${invite}'), toast('Link copiado'))">Convidar</button></div>
      <div class="list-plain">${S.me.members.map((m) => `<div class="row"><div class="grow"><b>${esc(m.name)}</b><div class="small muted">${esc(m.email)}${m.phone ? ' · ' + esc(m.phone) : ''}</div></div><span class="tag">${esc(m.role)}</span></div>`).join('')}</div></div>
    <div class="card stack"><h2>💬 WhatsApp</h2>
      ${S.config.whatsapp_number ? `<p class="small">1. Adicione o número <b>${esc(S.config.whatsapp_number)}</b> no grupo da família.<br>2. No grupo, mande: <b>vincular ${esc(h.invite_code)}</b><br>3. Pronto: mandem os itens no grupo e eles caem na lista.</p>
        <p class="small muted">Também dá para falar direto com o número, desde que o seu WhatsApp esteja no seu perfil abaixo.</p>
        <div>${h.grupo_vinculado ? '<span class="tag green">✅ Grupo vinculado</span>' : '<span class="tag">Grupo ainda não vinculado</span>'}</div>` : '<p class="small muted">O número do sistema ainda não foi configurado no servidor.</p>'}</div>
    <div class="card stack"><h2>👤 Meu perfil</h2>
      <form class="stack" onsubmit="return saveProfile(event)">
        <div class="field"><label>Nome</label><input class="input" name="name" value="${esc(u.name)}"></div>
        <div class="field"><label>WhatsApp</label><input class="input" name="phone" inputmode="tel" value="${esc(u.phone || '')}" placeholder="(21) 99999-9999"></div>
        <div class="field"><label>Nova senha (opcional)</label><input class="input" name="password" type="password" minlength="6" autocomplete="new-password"></div>
        <button class="btn primary">Salvar</button></form></div>
    <div class="card stack"><h2>🔔 Notificações</h2><p class="small muted">Avisos de promoção dos produtos que você compra e dos itens da sua lista.</p>
      <div class="row wrap"><button class="btn sm primary" onclick="enablePush(this)">Ativar notificações</button><button class="btn sm" onclick="run(this, async()=>toast('Enviadas: '+(await api('/push/test',{body:{}})).enviados))">Testar</button></div></div>
    ${u.is_admin ? `<div class="card stack"><h2>🛠️ Administração</h2>
      <p class="small muted">Chaves da OpenAI, Google Maps e WhatsApp, e os grupos de mercado que mandam encarte.</p>
      <div class="row wrap"><button class="btn sm primary" onclick="adminSettings()">🔑 Configurações do sistema</button><button class="btn sm" onclick="adminSources()">📢 Grupos de encarte</button></div></div>` : ''}
    ${S.config.apk_url ? `<a class="btn block" href="${esc(S.config.apk_url)}">🤖 Baixar app Android (APK)</a>` : ''}
    <button class="btn danger block" onclick="logout()">Sair</button>
    <p class="tiny muted center">AI10x Compras · v1.0</p></div>`;
  loadStores();
}

async function saveHouse(e) {
  e.preventDefault();
  await run(e.target.querySelector('button'), async () => { await api('/household', { body: Object.fromEntries(new FormData(e.target)) }); toast('Casa salva'); viewMore(); });
  return false;
}
async function saveProfile(e) {
  e.preventDefault();
  await run(e.target.querySelector('button'), async () => { await api('/profile', { body: Object.fromEntries(new FormData(e.target)) }); toast('Perfil salvo'); });
  return false;
}
async function loadStores() {
  S.stores = await api('/stores').catch(() => []);
  const el = $('#stores');
  if (!el) return;
  const st = { whatsapp: ['green', 'Encarte pelo WhatsApp'], ativo: ['green', 'Encarte ativo'], encontrado: ['blue', 'Encarte encontrado'], manual: ['blue', 'Link manual'], pendente: ['', 'A verificar'], sem_site: ['', 'Sem site'], sem_encarte_no_site: ['orange', 'Sem encarte no site'], site_fora: ['red', 'Site fora do ar'] };
  el.innerHTML = S.stores.length ? `<div class="list-plain">${S.stores.map((s) => `<div class="stack" style="gap:6px">
      <div class="row"><button class="icon-btn" style="width:30px;height:30px" onclick="favStore(${s.id}, ${!s.favorite})">${s.favorite ? '⭐' : '☆'}</button><div class="grow"><b>${esc(s.name)}</b><div class="small muted ellipsis">${km(s.distance_km)} ${s.address ? '· ' + esc(s.address) : ''}</div></div></div>
      <div class="row wrap"><span class="tag ${(st[s.flyer_status] || [''])[0]}">${(st[s.flyer_status] || ['', s.flyer_status])[1]}</span>${Number(s.ofertas_ativas) ? `<span class="tag orange">🔥 ${s.ofertas_ativas} ofertas</span>` : ''}${s.instagram ? `<a class="tag blue" href="https://instagram.com/${esc(s.instagram)}" target="_blank">@${esc(s.instagram)}</a>` : ''}</div>
      <div class="row wrap"><button class="btn sm" onclick="editFlyer(${s.id})">🔗 Link do encarte</button><button class="btn sm" onclick="processFlyer(${s.id}, this)">⚡ Ler encarte</button><button class="btn sm" onclick="uploadFlyer(${s.id}, this)">📤 Enviar encarte</button></div>
    </div>`).join('')}</div>` : '<p class="small muted">Salve o endereço da casa e toque em "Buscar perto de casa". Mercados dos seus cupons também aparecem aqui.</p>';
}
async function discoverStores(btn) {
  await run(btn, async () => { const r = await api('/stores/discover', { body: {} }); toast(`${r.novos} mercados novos encontrados`); loadStores(); });
}
async function favStore(id, fav) { await api('/stores/' + id, { method: 'PATCH', body: { favorite: fav } }); loadStores(); }
async function editFlyer(id) {
  const s = S.stores.find((x) => x.id === id);
  const url = prompt('Link da página ou PDF do encarte deste mercado:', s.flyer_url || '');
  if (url === null) return;
  await run(null, async () => { await api('/stores/' + id, { method: 'PATCH', body: { flyer_url: url } }); loadStores(); });
}
async function processFlyer(id, btn) {
  toast('Lendo o encarte com IA. Pode levar 1 a 2 minutos...', 5000);
  await run(btn, async () => {
    const s = S.stores.find((x) => x.id === id);
    if (!s.flyer_url) { const d = await api(`/stores/${id}/discover-flyer`, { body: {} }); if (!d.url) throw new Error('Não achei encarte no site. Cole o link ou envie a imagem/PDF.'); }
    const r = await api(`/stores/${id}/process-flyer`, { body: {} });
    toast(r.novo ? `${r.ofertas} ofertas lidas!` : 'Esse encarte já foi lido.');
    loadStores();
  });
}
async function uploadFlyer(id, btn) {
  const f = await pickFile('image/*,application/pdf', false);
  if (!f) return;
  toast('Lendo o encarte com IA...', 5000);
  await run(btn, async () => {
    const fd = new FormData();
    fd.append('file', f.type === 'application/pdf' ? f : await toJpeg(f, 2400, 0.9), f.name);
    const r = await api(`/stores/${id}/upload-flyer`, { body: fd });
    toast(r.novo ? `${r.ofertas} ofertas lidas!` : 'Esse encarte já foi lido.');
    loadStores();
  });
}

async function enablePush(btn) {
  await run(btn, async () => {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) throw new Error('Este aparelho não suporta notificações web. Use o app instalado pelo Chrome.');
    if (!S.config.vapid_public_key) throw new Error('Notificações ainda não configuradas no servidor.');
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') throw new Error('Permissão de notificação negada.');
    const reg = await navigator.serviceWorker.ready;
    const key = Uint8Array.from(atob(S.config.vapid_public_key.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (S.config.vapid_public_key.length % 4)) % 4)), (c) => c.charCodeAt(0));
    const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
    await api('/push/subscribe', { body: sub.toJSON() });
    toast('Notificações ativadas!');
  });
}

/* ================= ADMINISTRAÇÃO ================= */
async function adminSettings() {
  sheet('🔑 Configurações do sistema', loading());
  const d = await api('/admin/settings');
  $('.sheet-body').innerHTML = `<form class="stack" onsubmit="return saveSettings(event)" autocomplete="off">
    ${d.fields.map((f) => `<div class="field"><label>${esc(f.label)} ${f.configured ? `<span class="tag green">✓ configurado${f.origin === '.env' ? ' no .env' : ''}</span>` : '<span class="tag">vazio</span>'}</label>
      <input class="input" name="${f.key}" ${f.secret ? 'type="password" autocomplete="new-password"' : ''} value="${esc(f.value)}" placeholder="${f.secret && f.configured ? 'Deixe como está para manter' : ''}">
      ${f.help ? `<span class="tiny muted">${esc(f.help)}</span>` : ''}</div>`).join('')}
    <button class="btn primary block">Salvar</button>
    <button type="button" class="btn block" onclick="run(this, async()=>{const r=await api('/admin/test-openai',{body:{}});toast((r.ok?'✅ ':'⚠️ ')+r.msg,5000)})">Testar chave da OpenAI</button>
    <div class="card flat"><div class="small"><b>Webhook para a Evolution API</b> (evento MESSAGES_UPSERT):</div><div class="tiny" style="word-break:break-all">${esc(d.webhook_url)}</div></div>
  </form>`;
}
async function saveSettings(e) {
  e.preventDefault();
  await run(e.target.querySelector('button.primary'), async () => {
    await api('/admin/settings', { body: Object.fromEntries(new FormData(e.target)) });
    S.config = await api('/config');
    toast('Configurações salvas');
    adminSettings();
  });
  return false;
}
async function adminSources() {
  sheet('📢 Grupos de encarte', loading());
  const d = await api('/admin/flyer-sources');
  const opts = (sel) => `<option value="">— escolher mercado —</option>${d.stores.map((s) => `<option value="${s.id}" ${s.id === sel ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}<option value="novo">＋ Novo mercado…</option>`;
  $('.sheet-body').innerHTML = `<div class="card flat small">Para receber encartes automaticamente:<br>
      1. Entre com o número do sistema${S.config.whatsapp_number ? ` (<b>${esc(S.config.whatsapp_number)}</b>)` : ''} nos grupos de ofertas dos mercados, ou peça para o mercado salvar o número na lista de transmissão.<br>
      2. Quando chegar o primeiro encarte, o grupo aparece aqui. Escolha de qual mercado ele é.<br>
      3. A partir daí, toda imagem, PDF ou mensagem de oferta vira oferta no app. O sistema nunca responde nesses grupos.</div>
    <div class="list-plain" style="margin-top:8px">${d.sources.length ? d.sources.map((s) => `<div class="stack" style="gap:6px">
      <div class="row"><div class="grow"><b>${esc(s.name || (s.jid.endsWith('@g.us') ? 'Grupo sem nome' : 'Contato'))}</b><div class="tiny muted">${s.jid.endsWith('@g.us') ? 'Grupo' : 'Contato'} · ${s.media_count} encartes recebidos${s.last_media_at ? ' · último ' + dateBR(s.last_media_at) : ''}</div></div>
      <span class="tag ${s.store_id && s.active ? 'green' : ''}">${s.store_id ? (s.active ? 'Lendo' : 'Pausado') : 'Sem mercado'}</span></div>
      <div class="row"><select class="input" onchange="mapSource(${s.id}, this.value)">${opts(s.store_id)}</select>
      ${s.store_id ? `<button class="btn sm" onclick="mapSource(${s.id}, ${s.store_id}, ${!s.active})">${s.active ? 'Pausar' : 'Ativar'}</button>` : ''}</div></div>`).join('')
      : '<div class="muted small">Nenhum grupo ainda. Assim que o número do sistema receber um encarte num grupo de mercado, ele aparece aqui.</div>'}</div>`;
}
async function mapSource(id, storeId, active = true) {
  const body = { active };
  if (storeId === 'novo') { const n = prompt('Nome do mercado:'); if (!n) return adminSources(); body.new_store_name = n; }
  else body.store_id = storeId ? Number(storeId) : null;
  await run(null, async () => { await api('/admin/flyer-sources/' + id, { method: 'PATCH', body }); toast('Salvo'); adminSources(); });
}

window.addEventListener('DOMContentLoaded', boot);
