<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Acceder · InnovaOS</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-6">
<main class="w-full max-w-md"><div class="text-3xl font-bold mb-2">Innova<span class="text-teal-400">OS</span></div><p class="text-slate-400 mb-8">Tu equipo de inteligencia para hacer crecer tu negocio.</p>
<form method="post" action="<?= e(url('login')) ?>" class="bg-white text-slate-900 rounded-3xl p-8 shadow-xl space-y-5">
<h1 class="text-2xl font-semibold">Te damos la bienvenida</h1><?= csrf() ?>
<?php if (isset($_SESSION['flash'])): ?><p role="alert" class="bg-amber-50 text-amber-900 rounded-xl p-3"><?= e($_SESSION['flash']) ?></p><?php unset($_SESSION['flash']); endif ?>
<label class="block">Correo electrónico<input class="block w-full mt-2 border rounded-xl p-3" type="email" name="email" autocomplete="username" required maxlength="190"></label>
<label class="block">Contraseña<input class="block w-full mt-2 border rounded-xl p-3" type="password" name="password" autocomplete="current-password" required maxlength="1000"></label>
<button class="bg-teal-700 text-white rounded-xl p-3 w-full font-semibold">Entrar a mi espacio</button>
</form><p class="text-xs text-slate-500 mt-6">Acceso privado · Credenciales cifradas · Control humano</p></main></body></html>
