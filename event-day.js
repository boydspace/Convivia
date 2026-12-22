(() => {
    "use strict";
    // Pairing secrets travel in the URL fragment (never in the request URL).
    const fragment = /^#pair=([a-f0-9]{32})$/.exec(window.location.hash);
    if (fragment) {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
        const token = document.getElementById('cv-qr-token');
        if (token) {
            token.value = fragment[1];
            const pin = document.getElementById('cv-code');
            pin.required = false; pin.disabled = true;
            document.getElementById('cv-pin-field').hidden = true;
            document.getElementById('cv-pair-instructions').textContent = 'QR code scanned. Name this device if you wish, then pair it to open the check-in roster.';
        }
    }
    const renderQR = () => {
        const target = document.getElementById('cv-pair-qr');
        if (!target) return;
        try {
            const qr = qrcodegen.QrCode.encodeText(target.dataset.pairUrl, qrcodegen.QrCode.Ecc.MEDIUM);
            const scale = 6, quiet = 4, canvas = document.createElement('canvas');
            canvas.width = canvas.height = (qr.size + 2 * quiet) * scale;
            canvas.setAttribute('aria-label', 'QR code for pairing one check-in device');
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.fillStyle = '#000';
            for (let y=0;y<qr.size;y++) for (let x=0;x<qr.size;x++) if (qr.getModule(x,y)) ctx.fillRect((x+quiet)*scale,(y+quiet)*scale,scale,scale);
            target.replaceChildren(canvas);
        } catch (error) {target.textContent = 'QR code unavailable. Use the six-digit PIN.';}
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', renderQR);
    else renderQR();
    document.addEventListener('click', e => {
        const button = e.target.closest?.('[data-confirm]');
        if (button && !window.confirm(button.dataset.confirm)) e.preventDefault();
    });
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
    let welcomeTimer;
    const welcome = name => {
        let overlay = document.getElementById('cv-door-welcome');
        if (!overlay) {
            overlay=document.createElement('div');overlay.id='cv-door-welcome';overlay.className='cv-door-welcome';overlay.setAttribute('role','status');overlay.setAttribute('aria-live','assertive');
            document.body.append(overlay);
        }
        overlay.textContent='Welcome '+name;
        overlay.hidden=false;clearTimeout(welcomeTimer);
        welcomeTimer=setTimeout(()=>{overlay.hidden=true;},2500);
    };
    const setBusy = value => {
        busy = value;
        const el = workspace();
        if (!el) return;
        el.setAttribute('aria-busy', String(value));
        el.querySelectorAll('.cv-door-action button').forEach(button => {button.disabled = value;});
        const scanner = document.getElementById('cv-ticket-scan-form');
        if (scanner) {
            scanner.setAttribute('aria-busy', String(value));
            scanner.querySelectorAll('button').forEach(button => {button.disabled = value;});
        }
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
        const ticket = form.id === 'cv-ticket-scan-form';
        if (!form.matches('.cv-door-action') || (!ticket && !workspace()?.contains(form))) return;
        e.preventDefault();
        if (busy) return;
        const body = new FormData(form);
        const before = Number(body.get('entry_id')) || 0;
        const report = (message, ok) => {
            notify(message, ok);
            if (ticket) form.dispatchEvent(new CustomEvent('cv-ticket-result', {detail:{message,ok}}));
        };
        setBusy(true);report('Updating attendance...', true);
        try {
            const response = await fetch(form.action, {method:'POST',body,credentials:'same-origin',headers:{'X-Convivia-Ajax':'1','Accept':'application/json'},cache:'no-store'});
            const result = await response.json();
            if (result.html) replace(result.html, result.entry_id || before);
            report(result.message || 'Action not confirmed. Refresh to verify.', response.ok && result.ok === true);
            if (ticket && response.ok && result.ok===true && typeof result.welcome_name==='string' && result.welcome_name) welcome(result.welcome_name);
        } catch (error) {
            report('The result is uncertain. Refresh the roster before trying again. No action was retried.', false);
        } finally {setBusy(false);if(ticket) form.querySelector('input[name="ticket_code"]').value='';}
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
