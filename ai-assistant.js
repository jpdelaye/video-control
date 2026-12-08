// =====================================================
// Bruno TV Control - Columna del asistente IA
// Chat que busca videos de YouTube y arma listas. Usa api.php?action=ai_chat.
// Se carga después del script principal de index.html y usa sus funciones
// (addToQueue, playVideoNow, openPlaylistPicker, showToast, customPlaylists...).
// =====================================================
(function () {
  const STORE_KEY = 'brunotv_ai_chat';
  const OPEN_KEY = 'brunotv_ai_open';
  const MAX_SAVED = 40;

  const app = document.querySelector('.app-container');
  const panel = document.getElementById('ai-panel');
  const list = document.getElementById('ai-messages');
  const form = document.getElementById('ai-form');
  const input = document.getElementById('ai-input');
  const sendBtn = document.getElementById('ai-send');
  const clearBtn = document.getElementById('ai-clear');
  const closeBtn = document.getElementById('ai-close');
  const toggleBtn = document.getElementById('btn-toggle-ai');
  if (!panel || !list || !form) return;

  // Cada entrada: { role: 'user'|'assistant', content: 'texto', suggestions?: [...], added?: [...], error?: bool }
  let chat = [];
  try { chat = JSON.parse(localStorage.getItem(STORE_KEY)) || []; } catch (e) { chat = []; }
  let busy = false;

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  function save() {
    localStorage.setItem(STORE_KEY, JSON.stringify(chat.slice(-MAX_SAVED)));
  }

  // ── Abrir / cerrar la columna ─────────────────────
  function setOpen(open) {
    app.classList.toggle('ai-open', open);
    localStorage.setItem(OPEN_KEY, open ? '1' : '0');
    if (toggleBtn) toggleBtn.classList.toggle('btn-primary', open);
    if (open && window.innerWidth > 768) setTimeout(() => input.focus(), 50);
  }
  const savedOpen = localStorage.getItem(OPEN_KEY);
  setOpen(savedOpen === null ? window.innerWidth > 1280 : savedOpen === '1');
  if (toggleBtn) toggleBtn.addEventListener('click', () => setOpen(!app.classList.contains('ai-open')));
  if (closeBtn) closeBtn.addEventListener('click', () => {
    if (window.innerWidth <= 768) {
      const t = document.getElementById('tab-descubrir');
      if (t) t.click();
    } else {
      setOpen(false);
    }
  });

  // ── Render ────────────────────────────────────────
  function videoCard(v) {
    return `
      <div class="ai-video" data-id="${esc(v.id)}">
        <div class="ai-thumb">
          <img src="${esc(v.thumbnail)}" alt="" loading="lazy">
          ${v.duration ? `<span>${esc(v.duration)}</span>` : ''}
        </div>
        <div class="ai-video-info">
          <div class="ai-video-title" title="${esc(v.title)}">${esc(v.title)}</div>
          <div class="ai-video-channel">${esc(v.channel)}</div>
          <div class="ai-video-actions">
            <button class="btn btn-primary" data-act="play" title="Reproducir ahora"><i class="fa-solid fa-play"></i></button>
            <button class="btn" data-act="queue" title="Añadir a la cola"><i class="fa-solid fa-list-ul"></i></button>
            <button class="btn" data-act="save" title="Guardar en una lista"><i class="fa-solid fa-folder-plus"></i></button>
          </div>
        </div>
      </div>`;
  }

  function groupHtml(g, mi, gi) {
    return `
      <div class="ai-group" data-m="${mi}" data-g="${gi}">
        <div class="ai-group-head">
          <span><i class="fa-solid fa-wand-magic-sparkles"></i> ${esc(g.title)}</span>
          <small>${g.videos.length} videos</small>
        </div>
        ${g.videos.map(videoCard).join('')}
        <div class="ai-group-actions">
          <button class="btn" data-act="queue-all"><i class="fa-solid fa-list-ul"></i> Todo a la cola</button>
          <div class="ai-save-row">
            <input type="text" value="${esc(g.title)}" maxlength="120" aria-label="Nombre de la lista">
            <button class="btn btn-primary" data-act="save-all" title="Guardar todo como lista"><i class="fa-solid fa-floppy-disk"></i> Guardar lista</button>
          </div>
        </div>
      </div>`;
  }

  function render() {
    if (chat.length === 0) {
      list.innerHTML = `
        <div class="ai-empty">
          <i class="fa-solid fa-robot"></i>
          <p>Pídeme videos o una lista y te la armo.</p>
          <div class="ai-chips">
            <button class="ai-chip">Canciones de cuna para dormir</button>
            <button class="ai-chip">Hazme una lista de 10 canciones infantiles en español</button>
            <button class="ai-chip">Videos para aprender los colores y los números</button>
            <button class="ai-chip">Música relajante para la tarde</button>
          </div>
        </div>`;
      list.querySelectorAll('.ai-chip').forEach(b => b.addEventListener('click', () => send(b.textContent)));
      return;
    }

    list.innerHTML = chat.map((m, mi) => {
      if (m.role === 'user') return `<div class="ai-msg ai-user">${esc(m.content)}</div>`;
      let html = '';
      if (m.content) html += `<div class="ai-msg ai-bot ${m.error ? 'ai-error' : ''}">${esc(m.content)}</div>`;
      (m.added || []).forEach(a => {
        const txt = a.added > 0
          ? `${a.added} video${a.added === 1 ? '' : 's'} añadido${a.added === 1 ? '' : 's'} a "${esc(a.playlist)}"`
          : `Esos videos ya estaban en "${esc(a.playlist)}"`;
        html += `<div class="ai-note"><i class="fa-solid fa-circle-check"></i> ${txt}</div>`;
      });
      (m.suggestions || []).forEach((g, gi) => { html += groupHtml(g, mi, gi); });
      return html;
    }).join('') + (busy ? `<div class="ai-msg ai-bot ai-typing"><span></span><span></span><span></span></div>` : '');

    list.scrollTop = list.scrollHeight;
  }

  // Acciones de las tarjetas (delegadas)
  list.addEventListener('click', async e => {
    const btn = e.target.closest('button[data-act]');
    if (!btn) return;
    const groupEl = btn.closest('.ai-group');
    if (!groupEl) return;
    const group = chat[groupEl.dataset.m]?.suggestions?.[groupEl.dataset.g];
    if (!group) return;
    const toVideo = v => ({ id: v.id, title: v.title, channel: v.channel, thumbnail: v.thumbnail });
    const act = btn.dataset.act;

    if (act === 'play' || act === 'queue' || act === 'save') {
      const id = btn.closest('.ai-video').dataset.id;
      const v = group.videos.find(x => x.id === id);
      if (!v) return;
      if (act === 'play') { playVideoNow(toVideo(v)); showToast('▶ Reproduciendo en la TV'); }
      if (act === 'queue') { addToQueue(toVideo(v)); showToast('✓ Añadido a la cola'); }
      if (act === 'save') openPlaylistPicker(toVideo(v));
    }

    if (act === 'queue-all') {
      group.videos.forEach(v => addToQueue(toVideo(v)));
      showToast(`✓ ${group.videos.length} videos añadidos a la cola`);
    }

    if (act === 'save-all') {
      const name = groupEl.querySelector('.ai-save-row input').value.trim();
      if (!name) { showToast('Escribe un nombre para la lista', 'error'); return; }
      btn.disabled = true;
      let n = 0;
      for (const v of group.videos) {
        try {
          const r = await apiCall('add_video', { playlist: name, video_id: v.id, title: v.title, channel: v.channel || '', thumbnail: v.thumbnail });
          if (r.success) n++;
        } catch (err) { /* sigue con el resto */ }
      }
      btn.disabled = false;
      await refreshPlaylists();
      showToast(n ? `✓ ${n} videos guardados en "${name}"` : `Ya estaban todos en "${name}"`, n ? 'success' : 'error');
    }
  });

  // Recarga las listas de la barra lateral tras cambios hechos por la IA
  async function refreshPlaylists() {
    try {
      const res = await fetch(`${API_URL}?action=get_playlists`, { cache: 'no-store' });
      const data = await res.json();
      if (data.success) {
        customPlaylists = data.playlists;
        renderCustomPlaylists();
        if (customPlaylists[currentPlaylist]) loadPlaylist(currentPlaylist);
      }
    } catch (e) { /* sin cambios */ }
  }

  // ── Enviar ────────────────────────────────────────
  async function send(text) {
    text = (text || '').trim();
    if (!text || busy) return;
    chat.push({ role: 'user', content: text });
    busy = true;
    input.value = '';
    autosize();
    sendBtn.disabled = true;
    render();

    // Al servidor solo va el texto de la conversación
    const history = chat.filter(m => !m.error).map(m => {
      let content = m.content || '';
      if (m.role === 'assistant' && m.suggestions && m.suggestions.length) {
        content += '\n\n[Videos que mostré: ' + m.suggestions.map(g =>
          g.title + ': ' + g.videos.map(v => `${v.title} (${v.id})`).join('; ')).join(' | ') + ']';
      }
      return { role: m.role, content };
    });

    try {
      const res = await fetch(`${API_URL}?action=ai_chat`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'ai_chat', messages: history })
      });
      const data = await res.json().catch(() => ({ error: 'Respuesta no válida del servidor.' }));
      if (!data.success) {
        chat.push({ role: 'assistant', content: data.message || data.error || 'Algo falló. Prueba de nuevo.', error: true });
      } else {
        chat.push({ role: 'assistant', content: data.reply || '', suggestions: data.suggestions || [], added: data.added || [] });
        if (data.added && data.added.length) refreshPlaylists();
      }
    } catch (e) {
      chat.push({ role: 'assistant', content: 'No hay conexión con el servidor. Prueba de nuevo.', error: true });
    }
    busy = false;
    sendBtn.disabled = false;
    save();
    render();
  }

  function autosize() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 140) + 'px';
  }

  form.addEventListener('submit', e => { e.preventDefault(); send(input.value); });
  input.addEventListener('input', autosize);
  input.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(input.value); }
  });
  clearBtn.addEventListener('click', () => { chat = []; save(); render(); });

  render();
})();
