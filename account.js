// =====================================================
// Bruno TV Control - Cuenta de usuario y selección de player
// Se carga en el panel de control (index.html / index2.html) antes del script principal.
// =====================================================
(function () {
  const API = 'api.php';

  // Cualquier 401 del API manda al login
  const nativeFetch = window.fetch.bind(window);
  window.fetch = async (...args) => {
    const res = await nativeFetch(...args);
    const url = String(args[0] && args[0].url ? args[0].url : args[0]);
    if (res.status === 401 && url.includes(API)) {
      location.replace('login.html');
    }
    return res;
  };

  async function post(action, data = {}) {
    const res = await nativeFetch(`${API}?action=${action}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action, ...data })
    });
    return res.json();
  }

  function esc(s) {
    return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  const Account = {
    user: null,
    players: [],
    player: null,

    // URL del API con el player activo (para get_state / set_state)
    apiUrl(action) {
      return `${API}?action=${action}&player_id=${this.player ? this.player.id : 0}`;
    },
    // Enlace del visor para la TV (no requiere iniciar sesión en la TV)
    playerUrl(player = this.player) {
      return new URL(`player.html?k=${player.key}`, location.href).href;
    },
    // Canal / claves locales separados por player, para no mezclar pantallas
    get channelName() { return `youtube_remote_control:${this.player ? this.player.key : ''}`; },
    localKey(base) { return `${base}:${this.player ? this.player.key : ''}`; },
  };
  window.Account = Account;

  function selectedKey() { return `bt_player_${Account.user.id}`; }

  function choosePlayer() {
    const saved = parseInt(localStorage.getItem(selectedKey()));
    Account.player = Account.players.find(p => p.id === saved) || Account.players[0] || null;
    if (Account.player) localStorage.setItem(selectedKey(), Account.player.id);
  }

  function clearLocalQueue() {
    localStorage.removeItem('yt_active_queue');
    localStorage.removeItem('yt_queue_index');
  }

  function renderBar() {
    const bar = document.getElementById('account-bar');
    if (!bar) return;
    const options = Account.players.map(p =>
      `<option value="${p.id}" ${Account.player && p.id === Account.player.id ? 'selected' : ''}>${p.online ? '● ' : ''}${esc(p.name)}</option>`
    ).join('');

    bar.innerHTML = `
      <div class="account-user">
        <span title="${esc(Account.user.email)}"><i class="fa-solid fa-circle-user"></i> ${esc(Account.user.name || Account.user.email)}</span>
        <button class="btn account-mini" id="acc-tvapp" title="App para Android TV: cómo instalarla"><i class="fa-brands fa-android"></i></button>
        <button class="btn account-mini" id="acc-logout" title="Cerrar sesión"><i class="fa-solid fa-right-from-bracket"></i></button>
      </div>
      <label class="account-label">Player que controlas</label>
      <div class="account-players">
        <select id="acc-player-select" ${Account.players.length ? '' : 'disabled'}>${options || '<option>Sin players</option>'}</select>
        <button class="btn account-mini" id="acc-player-add" title="Nuevo player"><i class="fa-solid fa-plus"></i></button>
        <button class="btn account-mini" id="acc-player-menu" title="Opciones del player"><i class="fa-solid fa-ellipsis"></i></button>
      </div>
      <button class="btn account-mini account-wm-btn" id="acc-watermark" ${Account.player ? '' : 'disabled'}><i class="fa-solid fa-stamp"></i> Marca de agua del player</button>
      <button class="btn account-mini account-wm-btn" id="acc-pair" ${Account.player ? '' : 'disabled'}><i class="fa-solid fa-tv"></i> Vincular TV con código</button>
      <div class="account-menu" id="acc-menu" hidden>
        <button class="btn account-mini" id="acc-copy"><i class="fa-solid fa-link"></i> Copiar enlace del visor</button>
        <button class="btn account-mini" id="acc-rename"><i class="fa-solid fa-pen"></i> Renombrar</button>
        <button class="btn account-mini" id="acc-reset"><i class="fa-solid fa-key"></i> Nuevo enlace</button>
        <button class="btn account-mini btn-danger" id="acc-delete"><i class="fa-solid fa-trash"></i> Eliminar</button>
      </div>`;

    bar.querySelector('#acc-logout').onclick = async () => {
      await post('logout');
      clearLocalQueue();
      location.replace('login.html');
    };

    bar.querySelector('#acc-player-select').onchange = (e) => {
      localStorage.setItem(selectedKey(), e.target.value);
      location.reload();
    };

    bar.querySelector('#acc-player-add').onclick = async () => {
      const name = prompt('Nombre del nuevo player (ej. "TV Sala")');
      if (!name || !name.trim()) return;
      const r = await post('create_player', { name: name.trim() });
      if (r.success) {
        localStorage.setItem(selectedKey(), r.player.id);
        location.reload();
      } else alert(r.error || 'No se pudo crear el player');
    };

    const menu = bar.querySelector('#acc-menu');
    bar.querySelector('#acc-player-menu').onclick = () => { menu.hidden = !menu.hidden; };

    bar.querySelector('#acc-copy').onclick = async () => {
      if (!Account.player) return;
      const url = Account.playerUrl();
      try {
        await navigator.clipboard.writeText(url);
        alert('Enlace copiado. Ábrelo en la TV o pantalla:\n\n' + url);
      } catch (e) {
        prompt('Copia este enlace y ábrelo en la TV:', url);
      }
      menu.hidden = true;
    };

    bar.querySelector('#acc-watermark').onclick = () => {
      menu.hidden = true;
      openWatermark();
    };

    bar.querySelector('#acc-tvapp').onclick = openTvApp;

    bar.querySelector('#acc-pair').onclick = async () => {
      if (!Account.player) return;
      const code = prompt(`Escribe el código que aparece en la TV.\nQuedará vinculada al player "${Account.player.name}".`);
      if (!code || !code.trim()) return;
      const r = await post('pair_claim', { player_id: Account.player.id, code: code.trim() });
      if (r.success) alert(`Listo. La TV ya está vinculada a "${r.player.name}" y empezará a reproducir en unos segundos.`);
      else alert(r.message || r.error || 'No se pudo vincular la TV');
    };

    bar.querySelector('#acc-rename').onclick = async () => {
      if (!Account.player) return;
      const name = prompt('Nuevo nombre del player', Account.player.name);
      if (!name || !name.trim()) return;
      await post('rename_player', { player_id: Account.player.id, name: name.trim() });
      location.reload();
    };

    bar.querySelector('#acc-reset').onclick = async () => {
      if (!Account.player) return;
      if (!confirm('Se creará un enlace nuevo y el anterior dejará de funcionar. Tendrás que abrir el nuevo enlace en la TV. ¿Continuar?')) return;
      await post('reset_player_key', { player_id: Account.player.id });
      location.reload();
    };

    bar.querySelector('#acc-delete').onclick = async () => {
      if (!Account.player) return;
      if (!confirm(`¿Eliminar el player "${Account.player.name}"?`)) return;
      await post('delete_player', { player_id: Account.player.id });
      localStorage.removeItem(selectedKey());
      location.reload();
    };
  }

  // ── Instrucciones para instalar la app de Android TV ──
  const APK_PATH = 'app/BrunoTV.apk';
  let tvModal = null;

  function openTvApp() {
    const apkUrl = new URL(APK_PATH, location.href).href;
    const shortUrl = apkUrl.replace(/^https?:\/\//, '');
    if (!tvModal) {
      tvModal = document.createElement('div');
      tvModal.className = 'wm-modal';
      tvModal.innerHTML = `
        <div class="wm-card" role="dialog" aria-label="App para Android TV" style="max-width:520px;">
          <h3><i class="fa-brands fa-android"></i> App para Android TV</h3>
          <p class="wm-sub">Para Android TV, Google TV y Fire TV. La TV reproduce sola lo que mandes desde este panel.</p>
          <ol style="margin:0;padding-left:20px;line-height:1.55;font-size:0.88rem;display:flex;flex-direction:column;gap:6px;">
            <li>En la TV, instala la app <b>Downloader</b> desde la Play Store (o la Appstore en Fire TV).</li>
            <li>Activa las opciones de desarrollador: <b>Ajustes › Sistema › Información</b> y pulsa 7 veces en <b>Compilación</b>.</li>
            <li>Permite instalar apps de fuentes desconocidas a <b>Downloader</b> (Ajustes › Apps › Seguridad, o Opciones para desarrolladores en Fire TV).</li>
            <li>Abre Downloader, escribe <b id="tv-apk-short"></b> y pulsa <b>Instalar</b>.</li>
            <li>Abre la app <b>Bruno TV</b>: verás un código de 6 letras.</li>
            <li>Aquí en el panel elige el player y pulsa <b>“Vincular TV con código”</b>. Escribe el código y listo.</li>
          </ol>
          <p class="wm-sub" style="margin:0;">Con el botón <b>Menú</b> del mando puedes vincular la TV a otro player. Para salir, pulsa <b>Atrás</b> dos veces.</p>
          <div class="wm-actions">
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <button class="btn account-mini" id="tv-copy"><i class="fa-solid fa-link"></i> Copiar enlace</button>
              <a class="btn account-mini" id="tv-download" download style="text-decoration:none;"><i class="fa-solid fa-download"></i> Descargar APK</a>
            </div>
            <button class="btn btn-primary account-mini" id="tv-close">Listo</button>
          </div>
        </div>`;
      document.body.appendChild(tvModal);
      const close = () => { tvModal.hidden = true; };
      tvModal.addEventListener('click', (ev) => { if (ev.target === tvModal) close(); });
      tvModal.querySelector('#tv-close').onclick = close;
    }
    tvModal.querySelector('#tv-apk-short').textContent = shortUrl;
    tvModal.querySelector('#tv-download').href = apkUrl;
    tvModal.querySelector('#tv-copy').onclick = async (ev) => {
      try { await navigator.clipboard.writeText(apkUrl); ev.currentTarget.innerHTML = '<i class="fa-solid fa-check"></i> Copiado'; }
      catch (e) { prompt('Enlace de la app:', apkUrl); }
    };
    tvModal.hidden = false;
  }

  // ── Marca de agua (PNG sobre el video del player activo) ──
  const WM_POS = [
    ['top-left', '↖'], null, ['top-right', '↗'],
    null, ['center', '•'], null,
    ['bottom-left', '↙'], null, ['bottom-right', '↘'],
  ];
  let wmModal = null;
  let wm = null;
  let wmSaveTimer = null;
  let wmThumb = '';

  function wmEls() {
    const q = (sel) => wmModal.querySelector(sel);
    return {
      preview: q('.wm-preview'), img: q('.wm-preview .watermark'), empty: q('.wm-empty'),
      file: q('#wm-file'), enabled: q('#wm-enabled'), size: q('#wm-size'), sizeVal: q('#wm-size-val'),
      opacity: q('#wm-opacity'), opacityVal: q('#wm-opacity-val'), status: q('.wm-status'),
      remove: q('#wm-remove'), controls: q('.wm-controls'),
    };
  }

  function buildWatermarkModal() {
    wmModal = document.createElement('div');
    wmModal.className = 'wm-modal';
    wmModal.hidden = true;
    wmModal.innerHTML = `
      <div class="wm-card" role="dialog" aria-label="Marca de agua">
        <h3><i class="fa-solid fa-stamp"></i> Marca de agua</h3>
        <p class="wm-sub" id="wm-player-name"></p>
        <div class="wm-preview">
          <img class="watermark" alt="" hidden>
          <div class="wm-empty">Sube un PNG (mejor con fondo transparente) para mostrarlo sobre el video.</div>
        </div>
        <div class="wm-row">
          <label class="btn account-mini" style="cursor:pointer;">
            <i class="fa-solid fa-upload"></i> <span id="wm-file-label">Subir PNG</span>
            <input type="file" id="wm-file" accept="image/png" hidden>
          </label>
          <button class="btn account-mini btn-danger" id="wm-remove"><i class="fa-solid fa-trash"></i> Quitar imagen</button>
        </div>
        <div class="wm-controls">
          <div class="wm-row" style="margin-bottom:10px;">
            <label for="wm-enabled">Mostrar</label>
            <input type="checkbox" id="wm-enabled">
            <span class="wm-sub" style="margin:0;">en el player</span>
          </div>
          <div class="wm-row" style="margin-bottom:10px;">
            <label>Posición</label>
            <div class="wm-positions">${WM_POS.map(p => p
              ? `<button type="button" data-pos="${p[0]}" title="${p[0]}">${p[1]}</button>`
              : '<span></span>').join('')}</div>
          </div>
          <div class="wm-row" style="margin-bottom:10px;">
            <label for="wm-size">Tamaño</label>
            <input type="range" id="wm-size" min="3" max="60" step="1">
            <span class="wm-val" id="wm-size-val"></span>
          </div>
          <div class="wm-row">
            <label for="wm-opacity">Opacidad</label>
            <input type="range" id="wm-opacity" min="5" max="100" step="5">
            <span class="wm-val" id="wm-opacity-val"></span>
          </div>
        </div>
        <div class="wm-actions">
          <span class="wm-status"></span>
          <button class="btn btn-primary account-mini" id="wm-close">Listo</button>
        </div>
      </div>`;
    document.body.appendChild(wmModal);

    const e = wmEls();
    wmModal.addEventListener('click', (ev) => { if (ev.target === wmModal) closeWatermark(); });
    wmModal.querySelector('#wm-close').onclick = closeWatermark;
    e.enabled.onchange = () => { wm.enabled = e.enabled.checked; renderWatermark(); queueSave(); };
    e.size.oninput = () => { wm.size = +e.size.value; renderWatermark(); queueSave(); };
    e.opacity.oninput = () => { wm.opacity = +e.opacity.value; renderWatermark(); queueSave(); };
    wmModal.querySelectorAll('[data-pos]').forEach(b => {
      b.onclick = () => { wm.position = b.dataset.pos; renderWatermark(); queueSave(); };
    });
    e.file.onchange = () => { if (e.file.files[0]) uploadWatermark(e.file.files[0]); e.file.value = ''; };
    e.remove.onclick = async () => {
      if (!confirm('¿Quitar la marca de agua de este player?')) return;
      setStatus('Quitando…');
      const r = await post('delete_watermark', { player_id: Account.player.id });
      if (r.success) { wm = r.watermark; renderWatermark(); setStatus('Imagen quitada'); }
      else setStatus(r.error || 'No se pudo quitar', true);
    };
  }

  function setStatus(text, isError = false) {
    const st = wmEls().status;
    st.textContent = text;
    st.classList.toggle('error', isError);
  }

  function renderWatermark() {
    const e = wmEls();
    const has = !!wm.url;
    e.preview.style.backgroundImage = wmThumb ? `url("${wmThumb}")` : '';
    e.empty.hidden = has;
    e.img.hidden = !has || !wm.enabled;
    if (has && e.img.getAttribute('src') !== wm.url) e.img.src = wm.url;
    e.img.className = `watermark wm-${wm.position}`;
    e.img.style.width = `${wm.size}%`;
    e.img.style.opacity = wm.opacity / 100;
    e.controls.style.opacity = has ? '' : '0.4';
    e.controls.style.pointerEvents = has ? '' : 'none';
    e.remove.hidden = !has;
    wmModal.querySelector('#wm-file-label').textContent = has ? 'Cambiar PNG' : 'Subir PNG';
    e.enabled.checked = wm.enabled;
    e.size.value = wm.size;
    e.sizeVal.textContent = `${wm.size}%`;
    e.opacity.value = wm.opacity;
    e.opacityVal.textContent = `${wm.opacity}%`;
    wmModal.querySelectorAll('[data-pos]').forEach(b => b.classList.toggle('active', b.dataset.pos === wm.position));
  }

  function queueSave() {
    clearTimeout(wmSaveTimer);
    setStatus('Guardando…');
    wmSaveTimer = setTimeout(async () => {
      const r = await post('set_watermark', {
        player_id: Account.player.id, enabled: wm.enabled, position: wm.position, size: wm.size, opacity: wm.opacity
      });
      setStatus(r.success ? 'Guardado. El player se actualiza en unos segundos.' : (r.error || 'No se pudo guardar'), !r.success);
    }, 400);
  }

  async function uploadWatermark(file) {
    if (file.type && file.type !== 'image/png') return setStatus('El archivo debe ser PNG', true);
    if (file.size > 3 * 1024 * 1024) return setStatus('La imagen no puede pasar de 3 MB', true);
    setStatus('Subiendo…');
    const fd = new FormData();
    fd.append('player_id', Account.player.id);
    fd.append('file', file);
    try {
      const res = await nativeFetch(`${API}?action=upload_watermark`, { method: 'POST', body: fd });
      const r = await res.json();
      if (r.success) {
        wm = r.watermark;
        renderWatermark();
        setStatus('Imagen subida y activada.');
      } else setStatus(r.error || 'No se pudo subir', true);
    } catch (err) {
      setStatus('No se pudo subir la imagen', true);
    }
  }

  async function openWatermark() {
    if (!Account.player) return;
    if (!wmModal) buildWatermarkModal();
    wmModal.querySelector('#wm-player-name').textContent = `Player: ${Account.player.name}`;
    setStatus('Cargando…');
    wm = { enabled: false, url: '', position: 'top-right', size: 15, opacity: 80 };
    wmThumb = '';
    renderWatermark();
    wmModal.hidden = false;
    try {
      const res = await nativeFetch(Account.apiUrl('get_state'), { cache: 'no-store' });
      const r = await res.json();
      if (r.success && r.state) {
        if (r.state.watermark) wm = r.state.watermark;
        if (r.state.video_id) wmThumb = r.state.thumbnail || `https://img.youtube.com/vi/${r.state.video_id}/hqdefault.jpg`;
      }
      setStatus('');
    } catch (err) {
      setStatus('No se pudo cargar la configuración', true);
    }
    renderWatermark();
  }

  function closeWatermark() {
    wmModal.hidden = true;
  }

  Account.ready = (async () => {
    let data;
    try {
      const res = await nativeFetch(`${API}?action=me`, { cache: 'no-store' });
      data = await res.json();
    } catch (e) {
      data = null;
    }
    if (!data || !data.user) {
      location.replace('login.html');
      return new Promise(() => { }); // detiene la carga del panel
    }
    Account.user = data.user;
    Account.players = data.players || [];

    // Si cambió el usuario en este navegador, no heredar la cola del anterior
    if (localStorage.getItem('bt_last_user') !== String(Account.user.id)) {
      clearLocalQueue();
      localStorage.setItem('bt_last_user', Account.user.id);
    }

    choosePlayer();
    if (document.readyState === 'loading') {
      await new Promise(r => document.addEventListener('DOMContentLoaded', r, { once: true }));
    }
    renderBar();
    return Account;
  })();
})();
