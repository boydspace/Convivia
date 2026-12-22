(() => {
    'use strict';
    document.querySelectorAll('.cv-ticket-image').forEach(box=>{
        const field=box.querySelector('input'),image=box.querySelector('img');
        box.querySelector('.cv-ticket-pick').addEventListener('click',()=>{
            const picker=wp.media({title:'Choose ticket image',library:{type:'image'},multiple:false});
            picker.on('select',()=>{const item=picker.state().get('selection').first().toJSON();field.value=item.id;image.src=item.sizes?.thumbnail?.url||item.url;image.hidden=false;});
            picker.open();
        });
        box.querySelector('.cv-ticket-remove').addEventListener('click',()=>{field.value='0';image.hidden=true;image.removeAttribute('src');});
    });
    const form=document.getElementById('cv-ticket-resend');if(!form)return;
    const all=document.getElementById('cv-ticket-select-all'), count=document.getElementById('cv-ticket-selection');
    const recipients=Array.from(form.querySelectorAll('.cv-ticket-recipient'));
    const update=()=>{
        const n=recipients.filter(x=>x.checked).length;count.textContent=n+' selected';
        all.checked=n>0&&n===recipients.length;all.indeterminate=n>0&&n<recipients.length;
        form.querySelectorAll('.cv-ticket-party').forEach(p=>{const items=Array.from(p.querySelectorAll('.cv-ticket-recipient'));const t=p.querySelector('.cv-ticket-select-party');const k=items.filter(x=>x.checked).length;t.checked=k===items.length;t.indeterminate=k>0&&k<items.length;});
        const button=form.querySelector('button[type="submit"],button.button-primary');if(button)button.disabled=n===0||n>500;
    };
    all.addEventListener('change',()=>{recipients.forEach(x=>x.checked=all.checked);update();});
    form.addEventListener('change',e=>{if(e.target.matches('.cv-ticket-select-party'))e.target.closest('fieldset').querySelectorAll('.cv-ticket-recipient').forEach(x=>x.checked=e.target.checked);update();});
    update();
})();
