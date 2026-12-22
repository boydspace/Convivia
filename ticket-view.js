(() => {
    'use strict';
    const target=document.getElementById('cv-ticket-qr');
    if (!target) return;
    try {
        const qr=qrcodegen.QrCode.encodeText(target.dataset.ticketCode,qrcodegen.QrCode.Ecc.MEDIUM);
        const scale=6, quiet=4, canvas=document.createElement('canvas');
        canvas.width=canvas.height=(qr.size+2*quiet)*scale;
        canvas.setAttribute('aria-label','Admission ticket QR code');
        const ctx=canvas.getContext('2d');
        ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
        ctx.fillStyle='#000';
        for(let y=0;y<qr.size;y++) for(let x=0;x<qr.size;x++) if(qr.getModule(x,y)) ctx.fillRect((x+quiet)*scale,(y+quiet)*scale,scale,scale);
        target.replaceChildren(canvas);
    } catch(error) {target.textContent='QR code unavailable. Use the manual ticket code below.';document.querySelector('details').open=true;}
    document.querySelector('.cv-ticket-print')?.addEventListener('click',()=>window.print());
})();
