# InnovaOS — Plataforma Multi-Agente IA para Negocios (cPanel Ready)

## Stack y Reglas de Arquitectura
- Backend: PHP 8.2+ nativo, arquitectura MVC ligera, PDO con prepared statements, autoload PSR-4 propio (`src/`).
- Sin dependencias pesadas: NO usar Node.js, npm, Vite ni Composer obligatorio para producción (usar cURL nativo y ZipArchive nativo de PHP).
- Base de datos: MySQL 8 / MariaDB con soporte multi-negocio (`business_id` obligatorio en tablas operativas).
- Frontend: HTML5 + Tailwind CSS (CDN) + Alpine.js (CDN) + Chart.js (CDN, solo en Analítica). Interfaz limpia, moderna, amigable y 100% en español.
- Tareas pesadas: Siempre vía cola `agent_jobs` procesada por `cron/worker.php` (evitar timeouts de cPanel).
- Seguridad: API Keys cifradas con AES-256-CBC usando `APP_KEY` en `config/env.php`, CSRF en formularios, contraseñas con `password_hash()`.

## Reglas Anti-Desperdicio de Créditos (ESTRICTAS)
1. Trabaja SOLO en el alcance exacto de la fase solicitada.
2. NO refactorices, renombres ni reescribas archivos de fases anteriores salvo para registrar el nuevo agente o ruta.
3. NO generes archivos `.zip` ni instaladores hasta la Fase 12.
4. NO ejecutes escaneos completos innecesarios del repo; lee solo `AGENTS.md`, `PROJECT_STATUS.md`, el router, `AgentInterface.php` y los archivos directos que necesites.
5. Verifica sintaxis ejecutando `php -l` únicamente sobre los archivos PHP creados o modificados en la fase actual.
6. Cierra tu respuesta con un resumen breve: archivos creados/editados, migración SQL añadida y resultado de `php -l`.

## Reglas Funcionales Inquebrantables
- Human-in-the-Loop: Ningún agente publica en WordPress, envía correos masivos ni dispara acciones externas sin estado `approved` en `approvals_queue`.
- Multi-LLM: Toda llamada a IA pasa por `src/Services/LLMClient.php` (soporte OpenAI + Anthropic Claude + Model ID libre por agente + log de tokens/costos).
- Modularidad: Todo agente vive en `src/Agents/` e implementa `AgentInterface` (`getMetadata()`, `checkRequirements()`, `run(array $payload)`).
- Migraciones incrementales: Cada fase agrega su SQL en `database/migrations/NNN_nombre.sql` sin alterar migraciones previas.

## Control de Versiones (GitHub) y Continuidad Multi-PC
- Mantener `.gitignore` estricto excluyendo SIEMPRE `.env`, `config/env.php`, `storage/installed.lock`, `storage/logs/*`, `storage/media/*`, `dist/*.zip` y archivos temporales (conservar carpetas vacías con `.gitkeep`).
- Nunca subir contraseñas, API Keys ni dumps de base de datos al repositorio.
- Mantener `config/env.example.php` actualizado si se añade alguna variable nueva.
- Al terminar cada fase, actualizar `PROJECT_STATUS.md` con: última fase completada, migración SQL más reciente, agentes activos y nota breve de qué sigue.
- NO ejecutar `git push` desde Codex; el usuario sincroniza manualmente con GitHub.
