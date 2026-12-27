
(() => {
    function initDesigner() {
        const root=document.querySelector('[data-convivia-design]');
        if (!root || root.dataset.ready) return;
        root.dataset.ready='1';
        const config=JSON.parse(root.dataset.conviviaDesign);
        const form=root.querySelector('form');
        const field=name=>form.elements.namedItem(name);
        const frame=root.querySelector('iframe');
        const status=root.querySelector('[role=status]');
        const subject=root.querySelector('.cvd-subject');
        const controls=root.querySelectorAll('button[type=submit],[data-test-design],[data-copy-design]');
        function values() {
            return Object.fromEntries(Object.keys(config.defaults).concat(config.scope==='event'?['style']:[]).map(name=>{
                const input=field(name);
                return [name,input.type==='checkbox'?Number(input.checked):input.value];
            }));
        }
        let saved=JSON.stringify(values()), timer, preview, saving=false;
        root.conviviaDirty=()=>saved!==JSON.stringify(values());
        function show(text,error=false) {
            status.textContent=text;
            status.classList.toggle('vacant',error);
        }
        async function request(mode) {
            const design=values();
            const source=field('source')?.value;
            if (mode==='copy') {
                if (!source) return show('Choose an event to copy from.',true);
                if (root.conviviaDirty() && !confirm('Replace your unsaved design changes with the selected design?')) return;
                clearTimeout(timer);
                preview?.abort();
            }
            if (mode==='preview') {
                preview?.abort();
                preview=new AbortController();
            } else {
                if (saving) return;
                saving=true;
                controls.forEach(b=>b.disabled=true);
                show(mode==='copy'?'Loading design…':mode==='test'?'Sending test…':'Saving…');
            }
            const body=new URLSearchParams({action:'convivia_email_design',mode,event:config.event,scope:config.scope,style:design.style||'default',nonce:config.nonce,revision:config.revision,sample:field('sample').value});
            if (mode==='copy') body.set('source',source);
            for (const [key,value] of Object.entries(design)) body.set('design['+key+']',value);
            const signal=mode==='preview'?preview.signal:undefined;
            try {
                const response=await fetch(config.url,{method:'POST',body,signal,credentials:'same-origin',mode:'same-origin'});
                const result=await response.json();
                if (signal?.aborted || !root.isConnected) return;
                if (!result.success) throw new Error(typeof result.data==='string'?result.data:'Reload the designer and try again.');
                if (mode==='preview') {
                    subject.textContent=result.data.subject;
                    frame.srcdoc=result.data.html;
                } else {
                    if (mode==='copy') {
                        if (source!==field('source').value || JSON.stringify(values())!==JSON.stringify(design))
                            return show('Your selection changed. Click Copy design again.',true);
                        apply({...result.data.design,style:'custom'});
                        root.querySelectorAll('[data-art]').forEach(row=>{
                            const url=result.data.thumbs[row.dataset.art];
                            const image=row.querySelector('img');
                            if (url) image.src=url;
                            else image.removeAttribute('src');
                            image.hidden=!url;
                        });
                        return show('Design copied into preview. Review the heading and footer, then save to apply.');
                    }
                    if (mode==='save') {
                        saved=JSON.stringify(design);
                        config.revision=result.data.revision;
                    }
                    show(result.data.message);
                }
            } catch (error) {
                if (!signal?.aborted) show(error.message || 'Unable to contact WordPress.',true);
            } finally {
                if (mode!=='preview') {
                    saving=false;
                    controls.forEach(b=>b.disabled=false);
                }
            }
        }
        function refresh() {
            const editing=config.scope==='default'||field('style').value==='custom';
            root.querySelector('[data-editor]').hidden=!editing;
            root.querySelector('[data-restore-design]').hidden=!editing;
            clearTimeout(timer);
            preview?.abort();
            root.querySelectorAll('input[type=range]').forEach(i=>i.parentNode.querySelector('output').textContent=i.value+' px');
            root.querySelectorAll('[data-art]').forEach(row=>{
                const key=row.dataset.art;
                row.hidden=key==='image' && field('logo').value!=='custom';
                row.querySelector('[data-clear-art]').hidden=!Number(field(key).value);
                if (!Number(field(key).value)) row.querySelector('img').hidden=true;
            });
            if (!saving) show(root.conviviaDirty()?'Unsaved changes':'');
            timer=setTimeout(()=>request('preview'),280);
        }
        function apply(settings) {
            for (const [name,value] of Object.entries(settings)) {
                const input=field(name);
                if (input.type==='checkbox') input.checked=value;
                else input.value=value;
            }
            refresh();
        }
        const changed=e=>{if(e.target.name!=='source') refresh();};
        form.addEventListener('input',changed);
        form.addEventListener('change',changed);
        form.addEventListener('submit',e=>{e.preventDefault();request('save');});
        form.addEventListener('click',e=>{
            const b=e.target.closest('button');
            if (!b) return;
            if (b.hasAttribute('data-copy-design')) return request('copy');
            if (b.dataset.preset) apply(config.presets[b.dataset.preset]);
            if (b.hasAttribute('data-restore-design') && confirm('Reset the design controls? Save to apply.')) apply(config.defaults);
            if (b.hasAttribute('data-test-design')) request('test');
            if (b.dataset.width) {
                frame.classList.toggle('cvd-mobile',b.dataset.width==='mobile');
                root.querySelectorAll('[data-width]').forEach(item=>item.setAttribute('aria-pressed',item===b?'true':'false'));
            }
            const row=b.closest('[data-art]');
            if (!row) return;
            const input=field(row.dataset.art);
            if (b.hasAttribute('data-clear-art')) {
                input.value=0;
                if (row.dataset.art==='image') field('logo').value='none';
                refresh();
                return;
            }
            if (!window.wp?.media) return show('Reload this page to open the Media Library.',true);
            const picker=wp.media({title:'Choose an email image',library:{type:'image'},multiple:false,button:{text:'Use image'}});
            picker.on('select',()=>{
                const image=picker.state().get('selection').first();
                input.value=image.id;
                const thumb=row.querySelector('img');
                thumb.src=image.get('sizes')?.thumbnail?.url || image.get('url');
                thumb.hidden=false;
                refresh();
            });
            picker.open();
        });
        refresh();
    }
    window.addEventListener('beforeunload',event=>{
        if(document.querySelector('[data-convivia-design]')?.conviviaDirty?.()){
            event.preventDefault();
            event.returnValue='';
        }
    });
    initDesigner();
})();
