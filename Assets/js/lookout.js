/* Lookout's pages work without this. With it, pasted sites answer one by one and the overview keeps itself current. */
(function (window, document) {
  'use strict';

  const root = document.getElementById('lookout');
  const find = id => document.getElementById(id);
  const AT_ONCE = 4;

  async function send(url, body) {
    const response = await fetch(url, { method: body ? 'POST' : 'GET', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!response.ok) throw new Error(String(response.status));
    return response.json();
  }

  // --- The overview, kept current -------------------------------------------------------------------------------------

  let asked = 0;
  async function refresh() {
    if (!root || !root.dataset.live) return;
    const turn = ++asked;
    try {
      const now = await send(root.dataset.live);
      if (turn !== asked) return; // a later question was answered already
      const swap = (box, html) => {
        // Someone on a button or a row there keeps their place.
        const held = box.contains(document.activeElement) ? [...box.querySelectorAll('a, button')].indexOf(document.activeElement) : -1;
        if (box.innerHTML === html) return;
        box.innerHTML = html;
        if (held >= 0) (box.querySelectorAll('a, button')[held] || box).focus();
      };
      swap(find('lk-say'), now.say);
      swap(find('lk-roster'), now.roster);
      swap(find('lk-origin'), now.origin);
      find('lk-card').hidden = !now.any;
      if (find('lk-export')) find('lk-export').hidden = !now.any;
    } catch {
      // The next turn tries again. What is on the page says when it was true.
    }
  }

  if (root && root.dataset.live) {
    window.setInterval(() => document.hidden || refresh(), 60000);
    let left = 0;
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) left = Date.now();
      else if (Date.now() - left > 60000) refresh();
    });

    const search = find('lk-search');
    let wait = 0;
    const look = () => {
      const url = new URL(root.dataset.live, location.href);
      const words = search.elements.q.value.trim();
      const here = new URL(location.href);
      for (const address of [url, here]) words ? address.searchParams.set('q', words) : address.searchParams.delete('q');
      root.dataset.live = url.href;
      history.replaceState(history.state, '', here);
      refresh();
    };
    search.addEventListener('input', () => { clearTimeout(wait); wait = setTimeout(look, 200); });
    search.addEventListener('submit', event => { event.preventDefault(); clearTimeout(wait); look(); });
  }

  // --- Adding sites ---------------------------------------------------------------------------------------------------

  const watch = find('lk-watch');
  if (watch) {
    const field = watch.elements.addresses;
    const button = watch.querySelector('button');
    const receipts = find('lk-receipts');
    const size = () => {
      const lines = field.value.split('\n').length;
      field.rows = Math.min(6, lines);
      field.classList.toggle('lk-many', lines > 1);
    };
    const say = text => {
      const box = document.createElement('div');
      box.className = 'lk-receipt';
      box.setAttribute('role', 'alert');
      box.textContent = text;
      receipts.replaceChildren(box);
    };

    field.addEventListener('input', size);
    field.addEventListener('keydown', event => {
      if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        watch.requestSubmit();
      }
    });
    watch.addEventListener('submit', async event => {
      event.preventDefault();
      if (button.disabled || field.value.trim() === '') return;
      const label = button.textContent;
      button.disabled = true;
      button.textContent = watch.dataset.wait;
      try {
        const answer = await send(watch.action, new FormData(watch));
        if (answer.error) {
          say(answer.error);
          return;
        }
        field.value = '';
        size();
        const boxes = answer.items.map(item => {
          const box = document.createElement('div');
          box.innerHTML = item.html;
          return [box, item.id];
        });
        receipts.replaceChildren(...boxes.map(([box]) => box));
        refresh();
        const queue = boxes.filter(([, id]) => id > 0);
        const work = async () => {
          for (let next = queue.shift(); next; next = queue.shift()) {
            const [box, id] = next;
            const body = new FormData();
            body.set('csrf_token', watch.elements.csrf_token.value);
            body.set('id', id);
            try {
              box.innerHTML = (await send(watch.dataset.first, body)).html;
            } catch {
              // It was added all the same, and the next run checks it. The list below shows that.
              box.remove();
            }
          }
        };
        await Promise.all(Array.from({ length: AT_ONCE }, work));
        refresh();
      } catch {
        say(watch.dataset.fail);
      } finally {
        button.disabled = false;
        button.textContent = label;
        field.focus();
      }
    });
    receipts.addEventListener('submit', async event => {
      if (!event.target.matches('[data-undo]')) return;
      event.preventDefault();
      try {
        const gone = await send(event.target.action, new FormData(event.target));
        if (gone.removed) event.target.closest('.lk-receipt').parentElement.remove();
        refresh();
        field.focus();
      } catch {
        say(watch.dataset.fail);
      }
    });
  }

  // --- Small things ---------------------------------------------------------------------------------------------------

  document.addEventListener('change', event => {
    if (event.target.id === 'lk-every' && event.target.type === 'checkbox') {
      for (const box of document.querySelectorAll('#lk-roster input[name="ids[]"]')) box.checked = event.target.checked;
    }
  });
  document.addEventListener('click', async event => {
    for (const menu of document.querySelectorAll('.lk-menu[open]')) if (!menu.contains(event.target)) menu.open = false;
    const copy = event.target.closest && event.target.closest('[data-copy]');
    if (!copy) return;
    const field = find(copy.dataset.copy);
    field.select();
    try {
      await navigator.clipboard.writeText(field.value);
    } catch {
      document.execCommand('copy'); // Kanboard on plain http has no clipboard
    }
    copy.textContent = copy.dataset.done;
  });
  document.addEventListener('keydown', event => {
    const menu = event.key === 'Escape' && document.querySelector('.lk-menu[open]');
    if (menu) {
      menu.open = false;
      menu.querySelector('summary').focus();
    }
  });
}(window, document));
