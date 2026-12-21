(function(){
  'use strict';
  const c=JAMBManual,t=(en,es)=>c.es?es:en,$=id=>document.getElementById(id);
  const status=$('jamb-status');if(!status)return;
  const progress=$('jamb-progress-dialog'),restore=$('jamb-restore-dialog'),bar=$('jamb-progress-bar');
  const controls=[...document.querySelectorAll('.jamb button:not([data-dialog-control])')];
  let busy=false,cancelRequested=false,elapsedTimer=null,start=0,restoreBusy=false,backupFailed=false;
  async function call(action,data={}){
    const controller=typeof AbortController==='function'?new AbortController():null;
    const timeout=controller?setTimeout(()=>controller.abort(),120000):null;
    try{
      const r=await fetch(c.url,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'jamb_manual_'+action,nonce:c.nonce,...data}),...(controller?{signal:controller.signal}:{})});
      let j;try{j=await r.json();}catch(e){if(controller&&controller.signal.aborted)throw e;throw Error(t('The server returned an invalid response. Refresh to resume.','El servidor devolvió una respuesta inválida. Actualiza para reanudar.'));}
      if(!j.success)throw Error(typeof j.data==='string'?j.data:t('Request failed','Error de solicitud'));
      return j.data;
    }catch(e){
      if(controller&&controller.signal.aborted)throw Error(t('The server did not respond in time. Its current batch may still be running; refresh or retry cancellation.','El servidor no respondió a tiempo. El lote actual puede seguir ejecutándose; actualiza o reintenta cancelar.'));
      throw e;
    }finally{if(timeout!==null)clearTimeout(timeout);}
  }
  function show(dialog){if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');}
  function close(dialog){if(typeof dialog.close==='function')dialog.close();else dialog.removeAttribute('open');}
  function bytes(n){n=Number(n)||0;return n>=1073741824?(n/1073741824).toFixed(2)+' GB':(n/1048576).toFixed(1)+' MB';}
  function meter(value,max){if(Number(max)>0){bar.max=Number(max);bar.value=Math.min(Number(value)||0,bar.max);}else{bar.removeAttribute('value');bar.max=1;}}
  function clock(){const n=Math.max(0,Math.floor((Date.now()-start)/1000));$('jamb-progress-time').textContent=String(Math.floor(n/60)).padStart(2,'0')+':'+String(n%60).padStart(2,'0');}
  function update(s){
    $('jamb-progress-tables').textContent=s.table+'/'+s.total_tables;
    $('jamb-progress-files').textContent=String(s.count||0);
    $('jamb-progress-bytes').textContent=bytes(s.bytes);
    let msg;
    if(s.phase==='db'){
      msg=t('Exporting database: ','Exportando base de datos: ')+s.table+'/'+s.total_tables+' · '+(s.rows||0)+' '+t('rows','filas');
      meter(s.table,s.total_tables);
    }else if(s.phase==='files'){
      msg=t('Packaging files: ','Empaquetando archivos: ')+(s.count||0);
      if(s.entry_write){msg+=' · '+bytes(s.entry_write.offset)+' / '+bytes(s.entry_write.size);meter(s.entry_write.offset,s.entry_write.size);}else meter(0,0);
    }else{
      msg=t('Verifying SHA-256 integrity…','Verificando integridad SHA-256…');
      if(s.integrity_total>0)msg+=' '+s.integrity_index+'/'+s.integrity_total;
      meter(s.integrity_index,s.integrity_total);
    }
    $('jamb-progress-status').textContent=cancelRequested?t('Cancelling after the current batch…','Cancelando al terminar el lote actual…'):msg;
    status.textContent=msg;
  }
  async function run(fn){
    if(busy||restoreBusy)return;
    busy=true;const states=controls.map(b=>b.disabled);controls.forEach(b=>b.disabled=true);
    try{await fn();}catch(e){status.textContent=e.message+' — '+t('Refresh to resume or cancel if needed.','Actualiza para reanudar o cancelar si es necesario.');}
    finally{busy=false;controls.forEach((b,i)=>b.disabled=states[i]);$('jamb-refresh').disabled=false;}
  }
  async function loop(create){
    return run(async()=>{
      cancelRequested=false;backupFailed=false;
      $('jamb-progress-title').textContent=create?t('Creating manual backup','Creando copia manual'):t('Resuming manual backup','Reanudando copia manual');
      $('jamb-progress-status').textContent=t('Preparing your backup…','Preparando tu copia…');
      for(const id of ['jamb-progress-tables','jamb-progress-files','jamb-progress-bytes'])$(id).textContent='—';
      $('jamb-progress-cancel').disabled=false;$('jamb-progress-close').disabled=true;meter(0,0);
      start=Date.now();clock();show(progress);elapsedTimer=setInterval(clock,1000);
      try{
        if(create){const s=await call('create');update(s);}
        while(true){
          if(cancelRequested){
            await call('cancel');
            $('jamb-progress-status').textContent=t('Incomplete backup cancelled. Completed backups were preserved.','Copia incompleta cancelada. Se conservaron las copias terminadas.');
            meter(0,1);break;
          }
          const s=await call('step');
          if(s.phase==='done'){
            $('jamb-progress-title').textContent=t('Backup finished','Copia finalizada');
            $('jamb-progress-status').textContent=t('Backup created and verified by SHA-256.','Copia creada y verificada mediante SHA-256.');
            meter(1,1);break;
          }
          update(s);
        }
      }catch(e){backupFailed=true;$('jamb-progress-status').textContent=e.message+' — '+t('Close and refresh to resume or cancel the pending job.','Cierra y actualiza para reanudar o cancelar la operación pendiente.');meter(0,1);}
      finally{clearInterval(elapsedTimer);clock();$('jamb-progress-cancel').disabled=!backupFailed;$('jamb-progress-close').disabled=false;}
    });
  }
  $('jamb-create').onclick=()=>loop(true);
  $('jamb-resume').onclick=()=>loop(false);
  $('jamb-refresh').onclick=()=>location.reload();
  $('jamb-cancel').onclick=()=>{
    const b=$('jamb-cancel');
    if(b.dataset.restoreFile){openRestore(b.dataset.restoreFile,b.dataset.restorePhase,true);rDiscard.onclick();return;}
    if(confirm(t('Delete the unfinished backup?','¿Eliminar la copia incompleta?')))run(async()=>{await call('cancel');location.reload();});
  };
  $('jamb-progress-cancel').onclick=()=>{
    if((!busy&&!backupFailed)||(busy&&cancelRequested)||!confirm(t('Cancel the unfinished backup?','¿Cancelar la copia incompleta?')))return;
    if(backupFailed&&!busy){
      run(async()=>{
        $('jamb-progress-cancel').disabled=true;$('jamb-progress-close').disabled=true;
        try{await call('cancel');backupFailed=false;$('jamb-progress-status').textContent=t('Incomplete backup cancelled. Completed backups were preserved.','Copia incompleta cancelada. Se conservaron las copias terminadas.');}
        catch(e){$('jamb-progress-status').textContent=e.message;$('jamb-progress-cancel').disabled=false;}
        finally{$('jamb-progress-close').disabled=false;}
      });return;
    }
    cancelRequested=true;$('jamb-progress-cancel').disabled=true;$('jamb-progress-status').textContent=t('Cancelling after the current batch…','Cancelando al terminar el lote actual…');
  };
  $('jamb-progress-close').onclick=()=>{if(!$('jamb-progress-close').disabled){close(progress);location.reload();}};
  progress.addEventListener('cancel',e=>{e.preventDefault();if(!$('jamb-progress-close').disabled){close(progress);location.reload();}});
  let restoreFile=null,restorePhase=null,restoreResume=false,restoreFinished=false,restoreCanCancel=false,restoreCancelRequested=false,importedPendingRefresh=false;
  const rStart=$('jamb-restore-start'),rClose=$('jamb-restore-close'),rDiscard=$('jamb-restore-discard'),rBar=$('jamb-restore-bar'),rStatus=$('jamb-restore-status'),rWarning=$('jamb-restore-warning');
  const preparatory=phase=>['verify','scan','db','db_working','cancelling'].includes(phase);
  function openRestore(file,phase=null,canCancel=null){
    if(busy||restoreBusy)return;
    restoreFile=file;restorePhase=phase;restoreResume=!!phase;restoreFinished=false;restoreCancelRequested=false;
    restoreCanCancel=canCancel===null?preparatory(phase):canCancel;
    $('jamb-restore-file').textContent=file;
    $('jamb-restore-title').textContent=t('Restore backup','Restaurar copia');
    rWarning.hidden=restoreResume;
    rStatus.textContent=phase==='db_working'?t('Database preparation was interrupted. Cancel and restart.','La preparación de la base de datos se interrumpió. Cancela y vuelve a iniciar.'):phase==='cancelling'?t('Continue reverting the restoration.','Continúa deshaciendo la restauración.'):phase?t('Choose resume or cancel.','Puedes reanudar o cancelar la operación.'): '';
    rBar.hidden=true;rClose.disabled=false;
    rStart.textContent=restoreResume?t('Resume restoration','Reanudar restauración'):t('Restore','Restaurar');
    rStart.hidden=phase==='cancelling';rStart.disabled=phase==='db_working';
    rDiscard.hidden=!restoreCanCancel;rDiscard.disabled=false;
    rDiscard.textContent=phase==='cancelling'?t('Continue cancellation','Continuar cancelación'):t('Cancel restoration','Cancelar restauración');
    show(restore);
  }
  function restoreUpdate(s){
    restorePhase=s.phase;restoreCanCancel=typeof s.can_cancel==='boolean'?s.can_cancel:preparatory(s.phase);
    rDiscard.hidden=!restoreCanCancel;rDiscard.disabled=restoreCancelRequested||s.phase==='cancelling';
    let msg='',n=0,max=0;
    if(s.phase==='verify'){msg=t('Verifying and preparing files…','Verificando y preparando archivos…');n=s.index;max=s.total;}
    else if(s.phase==='scan'){msg=t('Checking database structure…','Comprobando estructura de la base de datos…');n=s.sql_pos;max=s.sql_size;}
    else if(s.phase==='db'||s.phase==='db_working'){msg=t('Restoring database to temporary tables…','Restaurando base de datos en tablas temporales…')+' '+(s.rows||0)+' '+t('rows','filas');n=s.sql_pos;max=s.sql_size;}
    else if(s.phase==='files'){msg=t('Restoring files…','Restaurando archivos…');n=s.apply;max=s.total;}
    else if(s.phase==='cancelling'){msg=t('Reverting changes and clearing temporary data…','Deshaciendo cambios y limpiando datos temporales…');}
    else{msg=t('Applying the restored database…','Aplicando la base de datos restaurada…');}
    rStatus.textContent=restoreCancelRequested&&s.phase!=='cancelling'?t('Cancelling after the current batch…','Cancelando al terminar el lote actual…'):msg+(max>0?' '+Math.min(100,Math.floor(100*n/max))+'%':'');
    if(max>0){rBar.max=max;rBar.value=Math.min(n,max);}else{rBar.removeAttribute('value');rBar.max=1;}
  }
  function cancelled(){
    restoreFinished=true;restoreCanCancel=false;restorePhase='cancelled';restoreResume=true;
    $('jamb-restore-title').textContent=t('Restoration cancelled','Restauración cancelada');
    rStatus.textContent=t('Restoration changes reverted. The saved backup was preserved.','Cambios de la restauración deshechos. Se conservó la copia guardada.');
    rBar.max=1;rBar.value=1;rDiscard.hidden=true;rStart.hidden=true;
  }
  async function cancelRestore(){
    rWarning.hidden=true;rStart.hidden=true;rDiscard.disabled=true;rBar.hidden=false;
    rStatus.textContent=t('Reverting restoration…','Deshaciendo la restauración…');rBar.removeAttribute('value');
    while(true){
      const s=await call('restore_cancel');
      if(s===true||s.phase==='cancelled'){cancelled();return;}
      if(s.phase!=='cancelling')throw Error(t('Unexpected cancellation response.','Respuesta inesperada al cancelar.'));
      restoreUpdate(s);
    }
  }
  async function restoreError(e){
    rBar.hidden=true;rStart.hidden=true;restoreCancelRequested=false;
    try{
      const s=await call('restore_status');
      restorePhase=s.phase;restoreCanCancel=!!s.can_cancel;restoreResume=s.phase!=='idle';
      rDiscard.hidden=!restoreCanCancel;rDiscard.disabled=false;
      rDiscard.textContent=s.phase==='cancelling'?t('Continue cancellation','Continuar cancelación'):t('Cancel restoration','Cancelar restauración');
    }catch(ignore){rDiscard.hidden=!restoreCanCancel;rDiscard.disabled=false;}
    rStatus.textContent=e.message+' — '+(restoreCanCancel?t('You can cancel and revert the operation.','Puedes cancelar y deshacer la operación.'):t('Close and refresh to check the operation.','Cierra y actualiza para comprobar la operación.'));
  }
  rStart.onclick=async()=>{
    if(restoreBusy||busy||!restoreFile)return;
    restoreBusy=true;restoreCancelRequested=false;rStart.disabled=true;rClose.disabled=true;rDiscard.hidden=false;rDiscard.disabled=false;rWarning.hidden=true;rBar.hidden=false;
    rBar.removeAttribute('value');rStatus.textContent=t('Preparing restoration…','Preparando restauración…');
    try{
      if(!restoreResume){const s=await call('restore_start',{file:restoreFile});restoreResume=true;restoreUpdate(s);}
      while(true){
        if(restoreCancelRequested||restorePhase==='cancelling'){await cancelRestore();break;}
        // No interruption once the final atomic database publication request starts.
        if(['commit','committing','published'].includes(restorePhase)){restoreCanCancel=false;rDiscard.hidden=true;}
        const s=await call('restore_step');
        if(s.phase==='cancelled'){cancelled();break;}
        if(s.phase==='done'){
          restoreFinished=true;$('jamb-restore-title').textContent=t('Restoration complete','Restauración finalizada');
          rStatus.textContent=t('Backup restored. You may need to sign in again.','Copia restaurada. Puede que debas iniciar sesión de nuevo.');
          rBar.max=1;rBar.value=1;rStart.hidden=true;rDiscard.hidden=true;break;
        }
        restoreUpdate(s);
      }
    }catch(e){
      if(restoreCancelRequested){try{await cancelRestore();}catch(cancelError){await restoreError(cancelError);}}else await restoreError(e);
    }
    finally{restoreBusy=false;rClose.disabled=false;}
  };
  rDiscard.onclick=async()=>{
    if(busy||rDiscard.disabled||!confirm(t('Cancel restoration and revert its changes?','¿Cancelar la restauración y deshacer sus cambios?')))return;
    if(restoreBusy){
      restoreCancelRequested=true;rDiscard.disabled=true;
      rStatus.textContent=t('Cancelling after the current batch…','Cancelando al terminar el lote actual…');return;
    }
    restoreBusy=true;restoreCancelRequested=true;rClose.disabled=true;
    try{await cancelRestore();}catch(e){await restoreError(e);}finally{restoreBusy=false;rClose.disabled=false;}
  };
  rClose.onclick=()=>{if(!restoreBusy){close(restore);if(restoreResume||restoreFinished||rStart.hidden||importedPendingRefresh)location.reload();}};
  restore.addEventListener('cancel',e=>{e.preventDefault();if(!restoreBusy)rClose.onclick();});
  document.querySelectorAll('[data-restore-resume]').forEach(b=>b.onclick=()=>{
    openRestore(b.dataset.file,b.dataset.phase,b.dataset.canCancel==='1');
    if(b.dataset.phase==='cancelling')rDiscard.onclick();
  });
  document.querySelectorAll('[data-restore-cancel]').forEach(b=>b.onclick=()=>{openRestore(b.dataset.file,b.dataset.phase,true);rDiscard.onclick();});
  const importButton=$('jamb-import'),importFile=$('jamb-import-file');
  if(importButton&&importFile){
    importButton.onclick=()=>importFile.click();
    importFile.onchange=async()=>{
      const file=importFile.files[0];if(!file)return;
      if(!/\.jam$/i.test(file.name)||!file.size){status.textContent=t('Select a valid .jam archive.','Selecciona una copia .jam válida.');return;}
      let imported=null;
      await run(async()=>{
        const id=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
        const chunk=Math.min(1048576,Number(c.uploadMax)||1048576);let offset=0;
        try{
          while(offset<file.size){
            const form=new FormData();form.append('action','jamb_manual_import_chunk');form.append('nonce',c.nonce);form.append('id',id);form.append('offset',String(offset));form.append('total',String(file.size));form.append('chunk',file.slice(offset,offset+chunk),'chunk.bin');
            const response=await fetch(c.url,{method:'POST',credentials:'same-origin',body:form});const j=await response.json();
            if(!j.success||!j.data||!(j.data.offset>offset))throw Error(typeof j.data==='string'?j.data:t('Import failed.','Falló la importación.'));
            offset=j.data.offset;if(j.data.file)imported=j.data.file;status.textContent=t('Importing backup… ','Importando copia… ')+Math.floor(100*offset/file.size)+'%';
          }
          if(!imported)throw Error(t('Upload did not return a backup name.','La importación no devolvió el nombre de la copia.'));
          status.textContent=t('Backup imported.','Copia importada.');
        }catch(e){imported=null;try{await call('import_cancel',{id});}catch(ignore){}throw e;}finally{importFile.value='';}
      });
      if(imported){importedPendingRefresh=true;openRestore(imported);}
    };
  }
  document.querySelectorAll('.jamb [data-action]').forEach(b=>{b.onclick=()=>{
    const action=b.dataset.action,row=b.closest('tr'),file=row.dataset.file;
    if(action==='restore'){if(!busy)openRestore(file);return;}
    if(action==='delete'&&!confirm(t('Permanently delete this backup?','¿Eliminar definitivamente esta copia?')))return;
    run(async()=>{
      status.textContent=t('Working…','Procesando…');const v=await call(action,{file});
      if(action==='details')status.textContent=t('Created: ','Creada: ')+v.created+' | '+t('Tables: ','Tablas: ')+v.tables+' | '+t('Files: ','Archivos: ')+v.files+' | '+t('Uncompressed size: ','Tamaño sin comprimir: ')+v.bytes;
      else if(action==='verify'){row.cells[3].textContent=t('Verified','Correcta');if(row.cells[3].classList)row.cells[3].classList.add('jamb-integrity-ok');status.textContent=t('SHA-256 verified.','SHA-256 verificado.');}
      else location.reload();
    });
  };});
})();
