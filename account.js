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
        <button class="btn account-mini" id="acc-logout" title="Cerrar sesión"><i class="fa-solid fa-right-from-bracket"></i></button>
      </div>
      <label class="account-label">Player que controlas</label>
      <div class="account-players">
        <select id="acc-player-select" ${Account.players.length ? '' : 'disabled'}>${options || '<option>Sin players</option>'}</select>
        <button class="btn account-mini" id="acc-player-add" title="Nuevo player"><i class="fa-solid fa-plus"></i></button>
        <button class="btn account-mini" id="acc-player-menu" title="Opciones del player"><i class="fa-solid fa-ellipsis"></i></button>
      </div>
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
