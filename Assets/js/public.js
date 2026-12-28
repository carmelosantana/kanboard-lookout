// The uptime page works without this. With it: the reader's own time zone, a clock that moves, a look at each day,
// a page that keeps itself fresh, and one report for two clicks.
(() => {
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const forms = {
        time: { hour: '2-digit', minute: '2-digit' }, day: { weekday: 'short', day: 'numeric', month: 'short' }, date: { day: 'numeric', month: 'short', year: 'numeric' },
        full: { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }, short: { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' },
    };
    const write = (at, form) => new Intl.DateTimeFormat('en-GB', { timeZone: zone, hourCycle: 'h23', ...forms[form] }).format(new Date(at));
    const say = (n, what) => `${n} ${what}${n === 1 ? '' : 's'}`;
    /** The same words as the server's. */
    const span = (seconds) => {
        const m = Math.floor(Math.max(0, seconds) / 60);
        const [d, h, r] = [Math.floor(m / 1440), Math.floor((m % 1440) / 60), m % 60];
        if (m === 0) return 'less than a minute';
        if (d >= 2) return say(d, 'day');
        if (d === 1) return '1 day' + (h ? ' ' + say(h, 'hour') : '');
        return h ? say(h, 'hour') + (r ? ' ' + say(r, 'minute') : '') : say(m, 'minute');
    };

    // A reader's clock may be wrong by hours, a kept page by a minute.
    let off = 0;
    const now = () => Date.now() + off;
    const said = document.querySelector('[data-said]');

    const times = (root) => {
        const today = write(now(), 'date');
        for (const t of root.querySelectorAll('time')) {
            const form = t.dataset.form;
            t.textContent = write(t.dateTime, form === 'short' && write(t.dateTime, 'date') === today ? 'time' : form);
        }
        for (const range of root.querySelectorAll('[data-range]')) {
            const [from, to] = range.querySelectorAll('time');
            to.textContent = write(to.dateTime, write(from.dateTime, 'date') === write(to.dateTime, 'date') ? 'time' : 'full');
        }
        for (const mark of root.querySelectorAll('[data-zone]')) mark.textContent = '';
    };

    const tick = () => {
        for (const box of document.querySelectorAll('[data-due]')) {
            const left = Math.floor((Date.parse(box.dataset.due) - now()) / 1000);
            const text = left < 0 ? span(-left) + ' late' : 'in ' + span(left);
            const label = box.querySelector('[data-left]');
            if (label.textContent !== text) label.textContent = text;
            if (left < 0 && !box.classList.contains('late')) {
                box.classList.add('late');
                box.querySelector('[data-says]').textContent = box.dataset.late;
                box.querySelector('.up-sorry').hidden = false;
                if (said) said.textContent = 'The promised update is late.';
            }
        }
    };

    const charts = (root) => {
        for (const input of root.querySelectorAll('.up-chart input')) {
            const days = input.previousElementSibling.children;
            const out = input.nextElementSibling;
            const hide = () => { days[input.value].classList.remove('now'); out.hidden = true; };
            const show = () => {
                input.parentElement.querySelector('.now')?.classList.remove('now');
                const day = days[input.value];
                day.classList.add('now');
                out.textContent = day.dataset.day;
                input.setAttribute('aria-valuetext', day.dataset.day);
                out.hidden = false;
                const at = day.offsetLeft + day.offsetWidth / 2 - out.offsetWidth / 2;
                out.style.left = Math.max(0, Math.min(at, input.parentElement.offsetWidth - out.offsetWidth)) + 'px';
            };
            input.setAttribute('aria-valuetext', days[input.value].dataset.day);
            input.hidden = false;
            for (const type of ['focus', 'input', 'click']) input.addEventListener(type, show);
            input.addEventListener('blur', hide);
            input.addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });
            input.addEventListener('pointermove', (e) => {
                if (e.pointerType !== 'mouse') return;
                const place = e.clientX - input.getBoundingClientRect().left;
                input.value = Math.min(days.length - 1, Math.max(0, Math.floor(place * days.length / input.clientWidth)));
                show();
            });
            input.addEventListener('pointerleave', (e) => { if (e.pointerType === 'mouse' && document.activeElement !== input) hide(); });
        }
    };

    const dress = (root) => { times(root); charts(root); tick(); };

    let main = document.querySelector('main');
    if (main.dataset.now) {
        const apart = Date.parse(main.dataset.now) - Date.now();
        off = Math.abs(apart) < 180000 ? 0 : apart;
    }
    dress(main);
    const zones = document.querySelector('[data-zones]');
    if (zones) zones.textContent = 'Times are in your time zone, ' + zone.split('/').pop().replaceAll('_', ' ');
    setInterval(tick, 1000);

    // Every minute, while somebody looks: put the new page in place when it says something new, and say so once.
    const look = async () => {
        if (document.hidden) return;
        const lost = main.querySelector('.up-lost');
        try {
            const answer = await fetch(location.pathname, { cache: 'no-cache', headers: { Accept: 'text/html' }, signal: AbortSignal.timeout(15000) });
            if (!answer.ok) throw new Error(answer.status);
            const next = new DOMParser().parseFromString(await answer.text(), 'text/html').querySelector('main[data-same]');
            if (!next) throw new Error('no page');
            lost.hidden = true;
            const news = next.dataset.same !== main.dataset.same;
            if (!news) {
                const [to, from] = [main, next].map((m) => m.querySelector('[data-checked]'));
                if (to && from) { to.replaceWith(from); times(from); }
                return;
            }
            if (main.contains(document.activeElement) || !getSelection().isCollapsed) return; // not under somebody's hands
            main.replaceWith(next);
            main = next;
            dress(main);
            if (said) said.textContent = 'This page has changed. ' + main.querySelector('h1').textContent;
        } catch { lost.hidden = false; }
    };
    if (main.dataset.same) {
        setInterval(look, 60000);
        document.addEventListener('visibilitychange', look);
    }

    for (const button of document.querySelectorAll('[data-copy]')) {
        if (!navigator.clipboard) continue;
        button.hidden = false;
        button.addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(button.previousElementSibling.textContent); button.textContent = 'Copied'; } catch { button.textContent = 'Copy it by hand'; }
        });
    }

    const form = document.querySelector('.pp-form');
    if (form) {
        const button = form.querySelector('[data-busy]');
        const words = button.textContent;
        form.addEventListener('submit', (e) => {
            if (button.disabled) { e.preventDefault(); return; }
            button.disabled = true;
            button.textContent = button.dataset.busy;
        });
        // Back from the next page: the form is ready again.
        addEventListener('pageshow', () => { button.disabled = false; button.textContent = words; });
    }
})();
