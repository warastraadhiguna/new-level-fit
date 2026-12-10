document.addEventListener('DOMContentLoaded',function(){
    const form=document.getElementById('employeeCalendarForm');
    if(!form)return;
    const choices=Array.from(document.querySelectorAll('.calendar-date-choice'));
    const operation=document.getElementById('calendarOperation');
    const selected=()=>choices.filter(choice=>choice.checked && !choice.disabled);
    const leaveOperations=['izin','cuti','sakit'];
    const permission=value=>leaveOperations.includes(value) ? 'canLeave' : (value==='libur' ? 'canDayOff' : 'canShift');
    function update(){
        const selection=selected();
        const dates=selection.map(choice=>choice.value);
        const options=Array.from(operation.options);
        options.forEach(option=>option.disabled=selection.some(choice=>choice.dataset[permission(option.value)]!=='1'));
        if (operation.selectedIndex<0 || operation.options[operation.selectedIndex].disabled) {
            operation.selectedIndex=options.findIndex(option=>!option.disabled);
        }
        const valid=dates.length>0 && operation.selectedIndex>=0;
        choices.forEach(choice=>choice.closest('.calendar-day').classList.toggle('is-selected',choice.checked && !choice.disabled));
        document.getElementById('calendarSelectionCount').textContent=dates.length+' tanggal dipilih';
        document.getElementById('calendarSelectedDates').textContent=dates.join(', ');
        document.getElementById('calendarOpenAction').disabled=!dates.length;
        document.getElementById('calendarSave').disabled=!valid;
        const leave=leaveOperations.includes(operation.value);
        form.setAttribute('action',leave ? employeeCalendarConfig.leaveUrl : employeeCalendarConfig.scheduleUrl);
        document.getElementById('calendarTemplateField').hidden=operation.value!=='shift';
        document.getElementById('calendarTemplate').required=operation.value==='shift';
        document.getElementById('calendarTemplate').disabled=operation.value!=='shift';
        document.getElementById('calendarNote').required=leave;
        document.getElementById('calendarActionHint').textContent=operation.selectedIndex<0
            ? 'Tidak ada aksi yang berlaku untuk seluruh tanggal pilihan.'
            : operation.value==='shift' ? 'Jam absen tetap. Keterlambatan dan pulang awal dihitung dari shift yang dipilih.' : '';
    }
    choices.forEach(choice=>choice.addEventListener('change',update));
    operation.addEventListener('change',update);
    document.getElementById('calendarSelectAll').addEventListener('click',()=>{choices.forEach(choice=>{if(!choice.disabled)choice.checked=true;});update();});
    document.getElementById('calendarClear').addEventListener('click',()=>{choices.forEach(choice=>choice.checked=false);update();});
    form.addEventListener('submit',event=>{
        if(!selected().length || operation.selectedIndex<0){event.preventDefault();return;}
        if(!window.confirm('Simpan aksi untuk '+selected().length+' tanggal pilihan?'))event.preventDefault();
    });
    update();
    if(employeeCalendarConfig.reopen)new bootstrap.Modal(document.getElementById('calendarActionModal')).show();
});
