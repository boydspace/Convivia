(() => {
    "use strict";
    const printButton = document.getElementById('cv-print-roster');
    if (printButton) printButton.addEventListener('click', () => window.print());
    const workspace = () => document.getElementById('convivia-door-workspace');
    if (!workspace()) return;
    const status = document.createElement('div');
    status.className = 'cv-door-live';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    workspace().before(status);
    let busy = false;
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    const apply = () => {
        const search = document.getElementById('convivia-arrival-search');
        const filter = document.getElementById('convivia-arrival-filter');
        const count = document.getElementById('convivia-arrival-count');
        if (!search || !filter || !count) return;
        const rows = Array.from(workspace().querySelectorAll('.convivia-arrival'));
        const query = normalize(search.value);
        let visible = 0;
        for (const row of rows) {
            const matches = normalize(row.dataset.search || '').includes(query);
            const selected = filter.value;
            const state = selected === 'all' || row.dataset.state === selected || (selected === 'waiting' && row.dataset.state === 'partial') || (selected === 'review' && row.dataset.review === '1');
            row.hidden = !(matches && state);
            if (!row.hidden) visible++;
        }
        count.textContent = visible + ' of ' + rows.length + ' registrations shown';
    };
    const notify = (message, ok) => {
        status.textContent = message;
        status.classList.toggle('is-error', !ok);
    };
    const setBusy = value => {
        busy = value;
        const el = workspace();
        if (!el) return;
        el.setAttribute('aria-busy', String(value));
        el.querySelectorAll('.cv-door-action button').forEach(button => {button.disabled = value;});
    };
    const replace = (html, entry) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const fresh = doc.getElementById('convivia-door-workspace');
        if (!fresh || !workspace()) throw new Error('No verified roster in response');
        const query = document.getElementById('convivia-arrival-search')?.value || '';
        const filter = document.getElementById('convivia-arrival-filter')?.value || 'all';
        const searchFocused = document.activeElement?.id === 'convivia-arrival-search';
        const y = window.scrollY;
        const anchor = entry ? document.getElementById('convivia-arrival-' + entry) : null;
        const anchorTop = anchor && !anchor.hidden ? anchor.getBoundingClientRect().top : null;
        workspace().replaceWith(fresh);
        const search = document.getElementById('convivia-arrival-search');
        const select = document.getElementById('convivia-arrival-filter');
        if (search) search.value = query;
        if (select) select.value = filter;
        apply();
        if (searchFocused && search) search.focus({preventScroll:true});
        window.scrollTo(0,y);
        const updated = entry ? document.getElementById('convivia-arrival-' + entry) : null;
        if (updated && !updated.hidden) {
            updated.classList.add('convivia-arrival-recent');
            if (anchorTop !== null) window.scrollBy(0,updated.getBoundingClientRect().top-anchorTop);
        }
    };
    document.addEventListener('input', e => {if (e.target.id === 'convivia-arrival-search') apply();});
    document.addEventListener('change', e => {if (e.target.id === 'convivia-arrival-filter') apply();});
    document.addEventListener('submit', async e => {
        const form = e.target;
        if (!form.matches('.cv-door-action') || !workspace()?.contains(form)) return;
        e.preventDefault();
        if (busy) return;
        const body = new FormData(form);
        const before = Number(body.get('entry_id')) || 0;
        setBusy(true);notify('Updating attendance...', true);
        try {
            const response = await fetch(form.action, {method:'POST',body,credentials:'same-origin',headers:{'X-Convivia-Ajax':'1','Accept':'application/json'},cache:'no-store'});
            const result = await response.json();
            if (result.html) replace(result.html, result.entry_id || before);
            notify(result.message || 'Action not confirmed. Refresh to verify.', response.ok && result.ok === true);
        } catch (error) {
            notify('The result is uncertain. Refresh the roster before trying again. No action was retried.', false);
        } finally {setBusy(false);}
    });
    document.addEventListener('click', async e => {
        const link = e.target.closest?.('.cv-door-refresh');
        if (!link || !workspace()?.contains(link)) return;
        e.preventDefault();if (busy) return;
        setBusy(true);notify('Refreshing roster...',true);
        try {
            const response = await fetch(link.href,{credentials:'same-origin',cache:'no-store'});
            if (!response.ok) throw new Error('Refresh failed');
            replace(await response.text(),0);notify('Roster refreshed.',true);
        } catch(error) {notify('Roster could not be refreshed. Reopen the page if your session has expired.',false);}
        finally {setBusy(false);}
    });
    apply();
    if (/^#convivia-arrival-\d+$/.test(window.location.hash)) document.getElementById(window.location.hash.slice(1))?.classList.add('convivia-arrival-recent');
})();
