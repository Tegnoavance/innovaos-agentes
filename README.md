# InnovaOS v1.0.0

Plataforma multiagente para negocios, preparada para cPanel: PHP 8.2+ nativo, MySQL 8 / MariaDB, MVC ligero, PDO y frontend en español con Tailwind/Alpine por CDN. Chart.js se carga únicamente en Analítica. No requiere Node, npm, Composer ni compilación para producción.

## Instalar en cPanel

Sigue **[INSTALL_CPANEL.md](INSTALL_CPANEL.md)**. Sube y extrae `dist/innovaos-cpanel-v1.0.0.zip`, apunta el DocumentRoot del dominio a `public/`, abre `/install.php` y configura el cron mostrado al terminar. El instalador requiere una base vacía, genera APP_KEY, importa `001`–`012`, crea el SuperAdmin y se deshabilita al finalizar. No lo uses para actualizar instalaciones existentes.

```cron
* * * * * /usr/local/bin/php /home/USUARIO/innovaos/cron/worker.php >/dev/null 2>&1
```

El PHP del hosting y el del cron deben ser 8.2+ y disponer de las extensiones indicadas en la guía. Todos los agentes empiezan apagados. Las credenciales, modelos y tarifas pertenecen al usuario y deben configurarse antes de generar contenido.

## 12 especialistas y Orquestador

| N.º | Agente | Clave | Pantalla |
| --- | --- | --- | --- |
| 1 | Estratega Comercial | strategy | /estrategia |
| 2 | Investigador de Mercado | research | /estrategia |
| 3 | Redactor SEO Rank Math | seo | /seo |
| 4 | Parrilla Mensual FB/IG | social | /parrilla |
| 5 | Copywriter de Conversión | content | /copywriting |
| 6 | Diseñador Multimedia | design | /diseno |
| 7 | Meta Ads | meta_ads | /ads |
| 8 | Google Ads | google_ads | /ads |
| 9 | Email Marketing | email | /email |
| 10 | Inteligencia Comercial / CRM Dual | sales | /crm |
| 11 | Analista de Métricas | analytics | /analitica |
| 12 | Radar de Noticias | news_radar | /noticias |
| — | Orquestador | orchestrator | /orquestador |

Las claves históricas wordpress/whatsapp/support permanecen compatibles con lecturas antiguas; no son especialistas adicionales ni aparecen como agentes implementados. Las instalaciones nuevas registran únicamente los 13 componentes de la tabla.

## Operación y seguridad

- Toda llamada IA utiliza LLMClient y toda tarea pesada pasa por agent_jobs / cron. Configura LLM_PRICES y MEDIA_PRICES según el contrato del proveedor: no se inventan tarifas ni se llama sin presupuesto/configuración.
- Las credenciales de integraciones se cifran con AES-256-CBC más HMAC mediante APP_KEY. Guarda una copia privada de config/env.php; cambiar APP_KEY impide descifrar conexiones guardadas.
- Publicaciones y envíos externos exigen aprobación humana vigente y snapshot verificado. CRM produce seguimientos para entrega manual; Ads genera propuestas y auditorías, no publica campañas. El Orquestador registra encolado/omisiones, no garantiza ejecución de sus destinos.
- Aislamiento por business_id, autorización por propietario, CSRF, contraseñas con password_hash, consultas preparadas y escape HTML. DocumentRoot debe ser public/; los datos privados quedan fuera de la raíz web.
- Los webhooks CRM requieren HTTPS, secreto por negocio/fuente e identificador de evento; los CSV tienen límites y validación. Consulta cada pantalla para formatos.
- Email no incorpora tracking local de aperturas/clics; esos datos se cargan manualmente/CSV en Analítica. Las métricas CRM usan cohortes locales y estado actual; ROAS es una estimación sobre totales, sin atribución publicitaria demostrada.
- Las APIs de proveedores necesitan credenciales y pruebas en tu hosting. Los contratos, límites y verificaciones de cada fase están en [PROJECT_STATUS.md](PROJECT_STATUS.md).

## Empaquetar y sincronizar

```sh
php scripts/build_cpanel_zip.php
```

Si ZipArchive está instalado pero deshabilitado en Windows, usa `php -d extension=zip scripts/build_cpanel_zip.php`. El build excluye secretos y datos de ejecución y verifica el contenido del ZIP. No modifica php.ini.

`.gitignore` excluye .env, config/env.php, storage/installed.lock, logs, medios, temporales y dist/*.zip. No subas bases, claves ni contraseñas. Verifica `git status` antes de sincronizar. El usuario publica el código y adjunta el ZIP como activo de Release; Codex no ejecuta git push.