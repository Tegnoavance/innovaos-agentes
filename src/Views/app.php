<?php use App\Core\Auth; ?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>InnovaOS · <?= e($business['name']) ?></title>
<script src="https://cdn.tailwindcss.com"></script><script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.8/dist/cdn.min.js"></script>
<style>[x-cloak]{display:none!important}input:not([type=checkbox]),textarea,select{border:1px solid #cbd5e1;border-radius:.75rem;padding:.65rem;width:100%;background:white}label{display:block;font-size:.875rem}textarea{min-height:100px}summary{cursor:pointer}button:focus-visible,a:focus-visible{outline:3px solid #14b8a6;outline-offset:3px}</style></head>
<body class="bg-slate-50 text-slate-800" x-data="{menu:false,create:false}">
<div class="min-h-screen lg:flex">
<aside class="lg:w-60 bg-slate-950 text-slate-300 p-6 lg:fixed lg:inset-y-0">
<div class="flex justify-between items-center"><a href="<?= e(url()) ?>" class="text-white text-2xl font-bold">Innova<span class="text-teal-400">OS</span></a><button class="lg:hidden" @click="menu=!menu" aria-label="Abrir menú">☰</button></div>
<p class="text-xs uppercase tracking-widest text-slate-500 mt-2 mb-8">Centro de operaciones</p>
<nav class="space-y-2" :class="menu ? 'block' : 'hidden lg:block'">
<?php foreach (['' => 'Inicio', 'onboarding' => 'Guía de inicio', 'agents' => 'Mis 12 agentes', 'approvals' => 'Aprobaciones', 'orquestador' => 'Orquestador', 'noticias' => 'Radar de Noticias', 'seo' => 'Redactor SEO', 'parrilla' => 'Parrilla FB/IG', 'diseno' => 'Diseñador Multimedia', 'email' => 'Email Marketing', 'estrategia' => 'Estrategia comercial', 'copywriting' => 'Copywriter de Conversión', 'ads' => 'Meta / Google Ads', 'crm' => 'Inteligencia Comercial / CRM', 'analitica' => 'Analítica del negocio'] as $route => $label): ?>
<a class="block rounded-xl px-4 py-3 <?= ($page === $route || ($route === '' && $page === 'dashboard')) ? 'bg-teal-800 text-white' : 'hover:bg-slate-800' ?>" href="<?= e(url($route)) ?>"><?= e($label) ?></a>
<?php endforeach ?>
<div class="mt-8 p-4 border border-slate-800 rounded-xl text-xs leading-relaxed">Tú tienes el control.<br>Las acciones externas requieren tu aprobación.</div></nav></aside>
<div class="flex-1 min-w-0 lg:ml-60">
<header class="bg-white border-b px-4 md:px-8 py-4 flex flex-wrap gap-4 items-center justify-between">
<div class="flex gap-2 items-center flex-wrap"><form method="post" action="<?= e(url('business')) ?>" class="flex gap-2 items-center"><?= csrf() ?><input type="hidden" name="action" value="switch"><label class="sr-only" for="business-select">Negocio actual</label><select id="business-select" name="business_id" aria-label="Negocio actual"><?php foreach (Auth::businesses() as $item): ?><option value="<?= (int) $item['id'] ?>" <?= $business['id'] === $item['id'] ? 'selected' : '' ?>><?= e($item['name']) ?></option><?php endforeach ?></select><button class="text-sm text-teal-800 px-2">Cambiar</button></form><button @click="create=!create" class="text-sm bg-slate-100 rounded-xl p-2">+ Nuevo negocio</button></div>
<form method="post" action="<?= e(url('logout')) ?>"><?= csrf() ?><span class="text-sm text-slate-500 mr-3"><?= e(Auth::requireUser()['name']) ?></span><button class="text-sm">Salir</button></form>
<form x-cloak x-show="create" method="post" action="<?= e(url('business')) ?>" class="w-full flex gap-3"><?= csrf() ?><input type="hidden" name="action" value="create"><label class="sr-only" for="new-business">Nombre del nuevo negocio</label><input id="new-business" name="name" placeholder="Nombre del nuevo negocio" required maxlength="150"><button class="bg-teal-700 text-white px-5 rounded-xl">Crear</button></form>
</header>
<main class="p-4 md:p-8 max-w-7xl mx-auto">
<?php if (isset($_SESSION['flash'])): ?><div role="status" class="bg-teal-50 border border-teal-200 text-teal-900 rounded-xl p-4 mb-6"><?= e($_SESSION['flash']) ?></div><?php unset($_SESSION['flash']); endif ?>
<?php if ($page === 'onboarding'): require __DIR__ . '/onboarding.php'; ?>
<?php elseif ($page === 'orquestador'): require __DIR__ . '/orchestrator.php'; ?>
<?php elseif ($page === 'noticias'): require __DIR__ . '/news.php'; ?>
<?php elseif ($page === 'diseno'): require __DIR__ . '/media_designer.php'; ?>
<?php elseif ($page === 'parrilla'): require __DIR__ . '/social_grid.php'; ?>
<?php elseif ($page === 'seo'): require __DIR__ . '/seo.php'; ?>
<?php elseif ($page === 'estrategia'): require __DIR__ . '/strategy.php'; ?>
<?php elseif ($page === 'copywriting'): require __DIR__ . '/copywriting.php'; ?>
<?php elseif ($page === 'ads'): require __DIR__ . '/ads.php'; ?>
<?php elseif ($page === 'analitica'): require __DIR__ . '/analytics.php'; ?>
<?php elseif ($page === 'crm'): require __DIR__ . '/crm.php'; ?>
<?php elseif ($page === 'crm_integrations'): require __DIR__ . '/crm_integrations.php'; ?>
<?php elseif ($page === 'email'): require __DIR__ . '/email.php'; ?>
<?php else: ?>
<div class="mb-7"><p class="uppercase tracking-widest text-xs text-teal-700 font-semibold">Tu espacio de trabajo</p><h1 class="text-3xl font-bold mt-2"><?= e(match ($page) {'agents' => 'Tu equipo de agentes', 'approvals' => 'Bandeja de aprobación', default => 'Hola, vamos a construir algo grande.'}) ?></h1><p class="text-slate-500 mt-2"><?= e($business['name']) ?> · Cada paso, bajo tu control.</p></div>
<?php if ($page === 'dashboard'): ?>
<div class="grid md:grid-cols-3 gap-4 mb-7">
<?php $active = count(array_filter($agents, static fn(array $a): bool => (bool) $a['is_active'])); foreach ([['Pendientes por aprobar', $pending], ['Agentes activados', $active . ' / 13'], ['Gasto estimado del mes · USD', '$' . number_format((float) $spend, 4)]] as [$label,$value]): ?><div class="bg-white border rounded-2xl p-6"><p class="text-sm text-slate-500"><?= e($label) ?></p><p class="text-3xl font-bold mt-3"><?= e($value) ?></p></div><?php endforeach ?></div>
<div class="bg-teal-900 text-white rounded-2xl p-7 mb-7 flex flex-wrap gap-5 justify-between items-center"><div><h2 class="text-xl font-semibold">Un buen inicio hace la diferencia</h2><p class="text-teal-100 mt-2">Cuéntanos de tu negocio y conecta tus herramientas en seis pasos.</p></div><a class="bg-white text-teal-900 px-5 py-3 rounded-xl" href="<?= e(url('onboarding')) ?>"><?= (int) $business['onboarding_step'] > 6 ? 'Revisar configuración' : 'Continuar mi guía' ?></a></div>
<p class="text-sm text-slate-500 mb-5">12 especialistas y el Orquestador disponibles. Configura y activa solo los que necesites; los trabajos se procesan por cron y las acciones externas requieren aprobación. El gasto incluye reservas de solicitudes inciertas.</p>
<?php endif ?>
<?php if ($page !== 'approvals'): require __DIR__ . '/agents.php'; endif ?>
<?php if ($page !== 'agents'): require __DIR__ . '/approvals.php'; endif ?>
<?php if ($page === 'dashboard'): ?>
<section class="mt-8 bg-white border rounded-2xl p-6"><h2 class="text-xl font-semibold mb-4">Actividad de la cola</h2><p class="text-sm text-slate-500 mb-4">Las extracciones y pruebas se ejecutan con el cron. Recarga esta página para ver resultados.</p>
<?php if (!$jobs): ?><p class="text-slate-500">Todavía no hay trabajos.</p><?php endif ?>
<?php foreach ($jobs as $job): $result = $job['result'] ? json_decode($job['result'], true) : []; ?><div class="border-t py-3 text-sm"><strong>#<?= (int) $job['id'] ?></strong> · <?= e(['knowledge_pdf'=>'Extracción PDF','knowledge_url'=>'Extracción URL','connection_test'=>'Prueba de conexión','agent'=>'Agente'][$job['job_type']] ?? $job['job_type']) ?> · <?= e(['pending'=>'Pendiente','processing'=>'En proceso','completed'=>'Completado','failed'=>'Fallido'][$job['status']]) ?><p class="text-slate-500 mt-1"><?= e($result['message'] ?? '') ?></p></div><?php endforeach ?></section>
<?php endif; endif ?>
</main></div></div></body></html>
