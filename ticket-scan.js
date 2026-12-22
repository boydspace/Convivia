(() => {
    'use strict';
    const form = document.getElementById('cv-ticket-scan-form');
    if (!form) return;
    const input = document.getElementById('cv-ticket-code'), video = document.getElementById('cv-ticket-video');
    const start = document.getElementById('cv-ticket-camera'), stop = document.getElementById('cv-ticket-stop');
    const status = document.getElementById('cv-ticket-camera-status');
    const canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', {willReadFrequently:true});
    let stream = null, timer = null, generation = 0, last = '', lastSeen = 0;
    const message = (text, error=false) => {status.textContent=text;status.classList.toggle('is-error',error);};
    const end = () => {
        generation++;clearTimeout(timer);timer=null;
        if (stream) stream.getTracks().forEach(track=>track.stop());
        stream=null;video.srcObject=null;video.hidden=true;stop.hidden=true;start.disabled=false;last='';
    };
    const frame = () => {
        if (!stream) return;
        const welcome=document.getElementById('cv-door-welcome');
        if (video.readyState>=2 && video.videoWidth && form.getAttribute('aria-busy')!=='true' && (!welcome||welcome.hidden)) {
            try {
                const scale=Math.min(1,800/Math.max(video.videoWidth,video.videoHeight));
                canvas.width=Math.max(1,Math.round(video.videoWidth*scale));canvas.height=Math.max(1,Math.round(video.videoHeight*scale));
                ctx.drawImage(video,0,0,canvas.width,canvas.height);
                const qr=window.jsQR(ctx.getImageData(0,0,canvas.width,canvas.height).data,canvas.width,canvas.height);
                const code=qr?.data || '';
                if (/^cv1\.[1-9]\d{0,11}\.[1-9]\d{0,11}\.[1-9]\d{0,11}\.(?:0|[1-9]\d{0,2})\.[a-f0-9]{32}$/.test(code)) {
                    if (code!==last) {
                        last=code;input.value=code;form.requestSubmit();
                    }
                    lastSeen=Date.now();
                } else if (Date.now()-lastSeen>1500) last='';
            } catch (error) {end();message('Camera scan failed. Enter the ticket code manually.',true);return;}
        }
        timer=setTimeout(frame,220);
    };
    form.addEventListener('cv-ticket-result',e=>message(e.detail.message,!e.detail.ok));
    start.addEventListener('click',async()=>{
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.jsQR || !ctx) {
            message('Camera unavailable. Use HTTPS, allow camera access, or enter the ticket code manually.',true);return;
        }
        start.disabled=true;stop.hidden=false;
        const request=++generation;
        try {
            const media=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false});
            if (request!==generation) {media.getTracks().forEach(track=>track.stop());return;}
            stream=media;video.srcObject=media;video.hidden=false;await video.play();
            if(request!==generation)return;
            media.getVideoTracks().forEach(track=>track.addEventListener('ended',()=>{if(stream===media){end();message('Camera disconnected. Start it again or enter a code.',true);}}));
            message('Point the camera at an admission ticket.');frame();
        } catch(error) {if(request===generation){end();message('Camera access unavailable. Check permissions or enter the code manually.',true);}}
    });
    stop.addEventListener('click',()=>{end();message('Camera stopped. Manual check-in is available.');});
    window.addEventListener('pagehide',end);
    document.addEventListener('visibilitychange',()=>{if(document.hidden){end();message('Camera paused. Start it again when ready.');}});
})();
