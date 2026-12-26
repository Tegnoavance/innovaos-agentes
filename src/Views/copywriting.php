<?php use App\Services\CopyAsset; ?>
<div class="mb-6"><p class="text-teal-700 text-sm">Agente 5 · Respuesta directa</p><h1 class="text-3xl font-bold">Copywriter de Conversión</h1><p class="text-slate-500 mt-2">Crea borradores con la oferta aprobada y el contexto de tu negocio.</p></div>
<section class="bg-white border rounded-2xl p-6 mb-6">
<?php if($offer): ?><p class="mb-4"><strong>Oferta activa · <?= e($offer['month']) ?>:</strong> <?= e($offer['hook_offer']) ?></p><?php else: ?><p class="mb-4 text-amber-800">Aprueba un plan del mes actual en <a class="underline" href="<?= e(url('estrategia?tab=plan')) ?>">Estrategia comercial</a> para generar piezas.</p><?php endif ?>
<form method="post" action="<?= e(url('copywriting')) ?>" class="space-y-4" x-data="{type:'landing_page'}"><?= csrf() ?><input type="hidden" name="action" value="generate">
<label>Tipo de pieza<select name="type" x-model="type"><?php foreach(CopyAsset::TYPES as $key=>$label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach ?></select></label>
<p class="text-sm text-slate-500" x-show="type==='landing_page'">Indica el público, objetivo y CTA. Incluye Hero, problema, solución, beneficios, paquetes y FAQ.</p>
<p class="text-sm text-slate-500" x-show="type==='ads_ab'" x-cloak>Indica el canal, público y objetivo para contrastar al menos dos ganchos con cuerpo y CTA.</p>
<p class="text-sm text-slate-500" x-show="type==='video_script'" x-cloak>Indica plataforma y duración deseada: gancho de 3 segundos, desarrollo y cierre.</p>
<p class="text-sm text-slate-500" x-show="type==='whatsapp_followup'" x-cloak>Indica etapa comercial, objeciones y cadencia deseada. Los mensajes se generan para revisión manual.</p>
<label>Instrucciones de la pieza<textarea name="brief" required maxlength="4000" placeholder="Público, objetivo, tono, canal y acción que deseas obtener"></textarea></label>
<button class="bg-teal-700 text-white px-5 py-3 rounded-xl" <?= !$offer?'disabled':'' ?>>Generar mediante cola</button></form></section>
<div class="grid lg:grid-cols-3 gap-6"><aside class="space-y-4"><section class="bg-white border rounded-2xl p-5"><h2 class="font-semibold mb-3">Piezas recientes</h2>
<?php if(!$assets): ?><p>Todavía no hay piezas.</p><?php endif ?>
<?php foreach($assets as $item): ?><a class="block border-t py-3 text-teal-800" href="<?= e(url('copywriting?id='.(int)$item['id'])) ?>"><?= e($item['title']) ?><small class="block text-slate-500"><?= e(CopyAsset::TYPES[$item['type']]) ?> · <?= $item['status']==='reviewed'?'Revisada':'Borrador' ?></small></a><?php endforeach ?></section>
<section class="bg-white border rounded-2xl p-5"><h2 class="font-semibold mb-3">Trabajos recientes</h2><p class="text-sm mb-3">Recarga para consultar los resultados del cron.</p><?php foreach($jobs as $job): $result=$job['result']?json_decode($job['result'],true):[]; ?><p class="border-t py-2 text-sm">#<?= (int)$job['id'] ?> · <?= e(['pending'=>'Pendiente','processing'=>'En proceso','completed'=>'Completado','failed'=>'Fallido'][$job['status']]??$job['status']) ?><span class="block text-slate-500"><?= e($result['message']??'') ?></span></p><?php endforeach ?></section></aside>
<section class="lg:col-span-2 bg-white border rounded-2xl p-6">
<?php if(!$asset): ?><p>Selecciona una pieza para editar y exportar.</p><?php else: ?>
<h2 class="text-xl font-semibold mb-4"><?= e($asset['title']) ?></h2>
<form method="post" action="<?= e(url('copywriting')) ?>" class="space-y-4" id="copy-editor"><?= csrf() ?><input type="hidden" name="action" value="save"><input type="hidden" name="asset_id" value="<?= (int)$asset['id'] ?>"><input type="hidden" name="version" value="<?= (int)$asset['version'] ?>">
<p class="text-sm text-slate-500">Edita cada sección y guarda para actualizar la vista previa y los tres formatos de exportación.</p>
<label>Título<input name="piece[title]" required maxlength="190" value="<?= e($data['title']) ?>"></label>
<?php $labels=['benefit'=>'Beneficio','name'=>'Paquete','price'=>'Precio','includes'=>'Incluye','question'=>'Pregunta','answer'=>'Respuesta','hook'=>'Gancho','body'=>'Cuerpo','cta'=>'Llamada a la acción','timing'=>'Momento sugerido','message'=>'Mensaje']; foreach(CopyAsset::fields($asset['type']) as $field=>$label): ?>
<fieldset class="border rounded-xl p-4 space-y-3"><legend class="font-semibold px-2"><?= e($label) ?></legend>
<?php if(is_array($data[$field])): foreach($data[$field] as $index=>$row): ?>
<div class="border-t pt-3 space-y-2"><p class="text-sm text-slate-500">Elemento <?= $index+1 ?></p>
<?php foreach($row as $key=>$value): ?><label><?= e($labels[$key]??$key) ?><textarea name="piece[<?= e($field) ?>][<?= (int)$index ?>][<?= e($key) ?>]" required maxlength="4000"><?= e($value) ?></textarea></label><?php endforeach ?></div>
<?php endforeach; else: ?><label><span class="sr-only"><?= e($label) ?></span><textarea name="piece[<?= e($field) ?>]" required maxlength="8000"><?= e($data[$field]) ?></textarea></label><?php endif ?></fieldset>
<?php endforeach ?>
<label>Estado<select name="status"><option value="draft">Borrador</option><option value="reviewed" <?= $asset['status']==='reviewed'?'selected':'' ?>>Revisada</option></select></label><p class="text-sm text-slate-500">Marcar como revisada guarda tu revisión local; la pieza no se publica ni envía.</p><button class="bg-teal-700 text-white rounded-xl px-5 py-3">Guardar y actualizar vista previa</button></form>
<h3 class="font-semibold mt-6 mb-3">Vista previa guardada</h3><iframe title="Vista previa de la pieza" sandbox referrerpolicy="no-referrer" class="w-full h-96 border rounded-xl bg-white" srcdoc="<?= e('<!doctype html><html lang="es"><meta charset="utf-8"><body>'.$exports['html'].'</body></html>') ?>"></iframe>
<div class="flex flex-wrap gap-3 mt-4"><?php foreach(['text'=>'Texto plano','markdown'=>'Markdown','html'=>'HTML para Elementor'] as $format=>$label): ?><button type="button" class="border rounded-xl px-4 py-2" data-copy="<?= e($format) ?>">Copiar <?= e($label) ?></button><textarea hidden id="export-<?= e($format) ?>"><?= e($exports[$format]) ?></textarea><?php endforeach ?></div><p id="copy-feedback" role="status" class="text-sm mt-3"></p>
<script>
(()=>{let dirty=false;const form=document.getElementById('copy-editor');form.addEventListener('input',()=>{dirty=true});document.querySelectorAll('[data-copy]').forEach(button=>button.addEventListener('click',async()=>{const message=document.getElementById('copy-feedback');if(dirty){message.textContent='Guarda los cambios antes de copiar.';return}const field=document.getElementById('export-'+button.dataset.copy);try{await navigator.clipboard.writeText(field.value);message.textContent='Contenido copiado.'}catch(error){field.hidden=false;field.focus();field.select();message.textContent='Selecciona el contenido y pulsa Ctrl+C o Cmd+C para copiar.'}}))})();
</script>
<?php endif ?></section></div>
