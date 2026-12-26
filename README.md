# InnovaOS — Fase 0

Base MVC en PHP 8.2+, sin Composer, Node ni compilación. Interfaz en español con Tailwind y Alpine por CDN. Los 12 agentes y el Orquestador solo exponen configuración y estado «Próximamente»; no generan ni publican contenido en esta fase.

## Instalación en cPanel

1. Requisitos: PHP 8.2+ con PDO MySQL, cURL, OpenSSL, DOM, zlib, iconv y fileinfo; MySQL 8 o MariaDB con InnoDB y JSON. Apache con mod_rewrite y AllowOverride habilitado. ZipArchive se utilizará en fases futuras; no se genera ningún ZIP aquí.
2. Crear una base vacía e importar **una sola vez** `database/migrations/001_core.sql` mediante phpMyAdmin. No importar encima de una instalación existente. El DDL MySQL no es transaccional: si una importación falla, revisar antes de repetirla.
3. Copiar `config/env.example.php` a `config/env.php`. Completar acceso a base de datos, APP_URL y APP_KEY. Generar APP_KEY con `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"`. Conservar esta clave de forma segura: cambiarla impide descifrar las conexiones existentes.
4. Establecer el DocumentRoot del dominio/subdominio a **public/**. El código, config y storage deben quedar fuera del directorio público. No copiar todo el proyecto a public_html sin cambiar el DocumentRoot. APP_URL debe ser la URL HTTPS final, sin `/public` si el DocumentRoot está configurado correctamente.
5. Dar escritura al usuario PHP en `storage/`, `storage/logs/` y `storage/media/`, sin permisos 777. Configurar `upload_max_filesize=2M`, `post_max_size=3M` o superiores. Mantener `display_errors=Off` en producción.
6. Desde Terminal de cPanel ejecutar `php cron/worker.php --set-admin-password`. Solicita correo y contraseña de 12–72 bytes por entrada estándar; la entrada es visible en esa consola y no queda en los argumentos del comando. El seed crea el usuario 1 con contraseña inutilizable, por lo que no existe contraseña pública inicial. Este comando requiere acceso local autorizado y también permite restablecer ese administrador.
7. Configurar cron cada minuto con el binario PHP 8.2+ de tu hosting:

   ```cron
   * * * * * /usr/local/bin/php /home/USUARIO/innovaos/cron/worker.php >> /home/USUARIO/innovaos/storage/logs/cron.log 2>&1
   ```

8. Iniciar sesión y completar la Guía de inicio. El negocio inicial es **Innovasistems**. Los negocios nuevos pertenecen al usuario que los crea. La Fase 0 permite aislamiento por propietario; membresías/equipos no forman parte de esta fase.

Para desarrollo local usar HTTPS o, solo en local, `SESSION_SECURE=false` y `php -S localhost:8080 -t public public/index.php` con APP_URL `http://localhost:8080`. Mantener SESSION_SECURE=true en producción.

## Conexiones, cola y presupuesto

- Credenciales completas cifradas con AES-256-CBC, IV aleatorio y HMAC-SHA-256 verificado antes de descifrar. Los formularios nunca devuelven secretos al navegador. Un campo de conexión vacío conserva su valor anterior; guardar invalida la prueba anterior.
- Probar conexión guarda y encola una prueba real. Recargar Guía de inicio o Inicio después de ejecutar el cron para ver el resultado. OpenAI y Claude consultan modelos; WordPress consulta usuario autenticado; Freepik consulta recursos; CRM usa el endpoint GET autenticado que proporcione el usuario; SMTP negocia TLS y autentica sin enviar correo. Una prueba exitosa no garantiza cuotas ni permiso para usar cualquier modelo.
- HTTP saliente exige HTTPS público, limita tamaño y tiempo y no sigue redirecciones. Para una URL redirigida, introducir su URL final. SMTP admite 465 TLS o 587 STARTTLS con AUTH LOGIN.
- TXT debe ser UTF-8, hasta 2 MB. El extractor PDF nativo admite texto sencillo Tj/TJ y FlateDecode. No interpreta mapas de fuentes, OCR, cifrado ni todos los formatos PDF: informa incompatibilidad y pide exportar a TXT. Los PDF temporales se borran después del intento; archivos huérfanos tras interrupciones deben eliminarse manualmente de storage/media.
- El worker procesa hasta cinco trabajos por ejecución, uno por uno, con flock y GET_LOCK. Un trabajo interrumpido pasa a fallido en la siguiente ejecución, sin reintentar automáticamente acciones inciertas. La cola solo se alimenta con acciones de onboarding en esta fase. No hay programación de reglas ni lógica interna de agentes.
- Toda generación futura debe llamar `LLMClient::generate()` desde un trabajo. Acepta proveedor y model_id libre desde agents_config; JSON estricto opcional mediante un esquema compatible con el modelo (OpenAI response_format/json_schema, Claude herramienta estricta). Un modelo incompatible devuelve un error; no hay degradación silenciosa.
- Completar LLM_PRICES por `proveedor:model_id` con tarifas USD por millón de tokens vigentes según contrato. Sin tarifas, la generación se bloquea. Antes de llamar se reserva un costo conservador dentro de una transacción con bloqueo del agente; se registra el uso informado. Los timeouts o respuestas inciertas conservan la reserva y aparecen como estimación. Revisar esas reservas contra la factura antes de corregirlas administrativamente. Ningún costo estimado equivale a facturación definitiva.
- Ningún agente implementa acciones externas en Fase 0. Cambiar una aprobación a approved solo registra la decisión humana. Las futuras integraciones que publiquen/envíen deberán comprobar ese estado, el business_id y la correspondencia del contenido aprobado inmediatamente antes de ejecutar.

## Catálogo provisional

No se proporcionó una lista nominal anterior. Se registraron estos doce roles con claves estables: Contenido (`content`), SEO (`seo`), WordPress (`wordpress`), Redes sociales (`social`), Diseño (`design`), Email marketing (`email`), WhatsApp (`whatsapp`), Ventas (`sales`), Atención al cliente (`support`), Analítica (`analytics`), Investigación (`research`) y Estrategia (`strategy`), además del Orquestador (`orchestrator`). Todos se precargan apagados, provider openai, model_id vacío, prompt inicial y límite mensual USD 10. No se elige un modelo que pueda generar costos sin configuración.

## Continuidad y validación

Versionar código, migraciones y PROJECT_STATUS.md. Mantener fuera de Git config/env.php, archivos .env, medios, logs, respaldos y dumps. Para cambiar de PC, copiar secretos por un canal seguro e importar la misma migración en una base vacía; no subir bases de datos. Codex no ejecuta git push.

La validación de esta entrega cubre sintaxis PHP de los archivos creados. Para una comprobación funcional en hosting: importar SQL, habilitar administrador, iniciar/cerrar sesión, crear/cambiar negocios, guardar los seis pasos, ejecutar cron y verificar resultados de conexión y extracción. Se requieren una base de datos configurada y credenciales propias para probar servicios externos.
