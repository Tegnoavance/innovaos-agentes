<?php use App\Agents\AgentRegistry; ?>
<section class="mb-8"><h2 class="text-xl font-semibold mb-4">12 especialistas + Orquestador</h2><div class="grid md:grid-cols-2 xl:grid-cols-3 gap-4">
<?php foreach ($agents as $agent): $instance=AgentRegistry::get($agent['agent_key'], (int) $business['id']); $requirements=$instance->checkRequirements(); ?>
<article class="bg-white rounded-2xl border p-5"><div class="flex justify-between gap-2"><h3 class="font-semibold"><?= e($agent['display_name']) ?></h3><span class="text-xs rounded-full px-2 py-1 <?= $agent['is_active'] ? 'bg-teal-50 text-teal-800' : 'bg-slate-100 text-slate-600' ?>"><?= $agent['is_active'] ? 'ON' : 'OFF' ?></span></div>
<p class="text-sm text-slate-500 mt-2"><?= e($instance->getMetadata()['status']) ?></p><p class="text-xs mt-3 <?= $requirements['ready'] ? 'text-emerald-700' : 'text-amber-800' ?>"><?= $requirements['ready'] ? '● Requisitos listos' : '● Falta: ' . e(implode(', ', $requirements['missing'])) ?></p>
<details class="mt-4"><summary class="text-teal-800 text-sm font-medium">Configurar agente</summary><form class="space-y-3 mt-4" method="post" action="<?= e(url('agent')) ?>"><?= csrf() ?><input type="hidden" name="agent_key" value="<?= e($agent['agent_key']) ?>"><?php if ($page === 'onboarding'): ?><input type="hidden" name="onboarding" value="1"><?php endif ?>
<label class="flex gap-2 items-center"><input type="checkbox" name="is_active" value="1" <?= $agent['is_active'] ? 'checked' : '' ?>> Activar configuración</label>
<label>Proveedor<select name="provider"><option value="openai" <?= $agent['provider'] === 'openai' ? 'selected' : '' ?>>OpenAI</option><option value="anthropic" <?= $agent['provider'] === 'anthropic' ? 'selected' : '' ?>>Anthropic Claude</option></select></label>
<label>Modelo (ID libre)<input name="model_id" maxlength="190" value="<?= e($agent['model_id']) ?>" placeholder="ID exacto del proveedor"></label>
<label>Instrucciones del agente<textarea name="system_prompt" maxlength="20000"><?= e($agent['system_prompt']) ?></textarea></label>
<label>Límite mensual USD<input type="number" name="max_monthly_usd" min="0" max="999999" step="0.000001" required value="<?= e($agent['max_monthly_usd']) ?>"></label><button class="bg-teal-700 text-white rounded-xl px-4 py-2 w-full">Guardar configuración</button></form></details></article>
<?php endforeach ?></div></section>
