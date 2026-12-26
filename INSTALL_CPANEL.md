# InnovaOS v1.0.0 — Instalación en cPanel

El paquete `innovaos-cpanel-v1.0.0.zip` instala los 12 especialistas y el Orquestador. No requiere Node, npm, Composer ni compilación. Todos los agentes empiezan apagados y sin modelo. Necesitas tus propias credenciales y tarifas para los servicios que decidas utilizar.

## 1. Preparar el hosting

1. Activa SSL del dominio/subdominio y selecciona PHP **8.2 o superior** en cPanel.
2. Habilita **PDO MySQL, cURL, OpenSSL, ZipArchive/zip, DOM, mbstring, GD, fileinfo, iconv, zlib y SimpleXML**. El PHP de consola/cron necesita las mismas extensiones.
3. Necesitas **MySQL 8+ o MariaDB 10.4+**, InnoDB, soporte JSON y Apache con `mod_rewrite` y `AllowOverride` habilitados. El instalador verifica las extensiones, permisos, versión SQL y que la base esté vacía. Revisa con el hosting la reescritura de Apache y los tiempos máximos PHP.
4. En **Bases de datos MySQL** crea una base **vacía**, un usuario y asígnalo con **Todos los privilegios** sobre esa base. Conserva los nombres completos con prefijo cPanel.
5. Usa inicialmente `upload_max_filesize=2M`, `post_max_size=3M` o mayores; `display_errors=Off`. Permite tiempo suficiente para importar 12 migraciones pequeñas durante la instalación. El resto de tareas pesadas se procesa por cola.

## 2. Subir y extraer el ZIP

1. En **Administrador de Archivos**, sube el ZIP a `/home/USUARIO/innovaos/` y elige **Extraer** en esa misma carpeta. El ZIP no tiene una carpeta contenedora adicional.
2. Comprueba que existen `public/`, `config/`, `src/`, `database/migrations/`, `cron/` y `storage/`.
3. En **Dominios**, configura la raíz documental del dominio/subdominio como **`/home/USUARIO/innovaos/public`**. Si cPanel fija otra ubicación, extrae dentro de una carpeta apropiada y apunta el dominio a su subcarpeta `public/`, o solicita ese ajuste al hosting.
4. **No expongas la raíz completa del proyecto dentro de public_html**. `config/`, `storage/`, `database/`, `src/` y `scripts/` deben quedar fuera de la raíz pública. Se incluye una protección `.htaccess` adicional en la raíz por si se configura por error, pero no sustituye el DocumentRoot correcto.
5. Activa «Mostrar archivos ocultos» para comprobar `public/.htaccess` y `storage/.htaccess`. No deben perderse al extraer.
6. Da escritura al usuario PHP en `config/`, `storage/`, `storage/logs/` y `storage/media/`. Normalmente bastan carpetas 755 con el propietario correcto y archivos 644. **No uses 777**; el hosting puede requerir ajustar grupo/propietario.
7. El paquete no contiene `.env`, `config/env.php`, datos de clientes, medios generados, logs ni bloqueos de una instalación anterior.

## 3. Abrir el instalador

1. Abre **`https://TU-DOMINIO/install.php`**.
2. **Paso 1 — Requisitos:** corrige cualquier comprobación pendiente y recarga. ZipArchive debe estar activo también en PHP web. El instalador no confía en cabeceras HTTPS enviadas por el visitante: si hay proxy inverso, el servidor debe pasar correctamente la indicación HTTPS a PHP.
3. **Paso 2 — Datos:** introduce host y puerto MySQL, nombre completo de base y usuario, contraseña, URL base HTTPS, nombre/correo/contraseña del SuperAdmin y nombre del negocio inicial. La URL no termina en `/install.php`; con DocumentRoot correcto tampoco incluye `/public`. SuperAdmin es la cuenta administradora inicial (ID 1), con los permisos de propiedad existentes; no se incorpora otro sistema de roles.
4. La contraseña del SuperAdmin debe tener **12–72 bytes**. Se almacena mediante `password_hash()`. No hay contraseña pública predeterminada. Confirma que la base está vacía y pulsa **Instalar InnovaOS**.
5. **Paso 3 — Resultado:** el instalador genera una APP_KEY de 32 bytes aleatorios, escribe `config/env.php` de forma exclusiva, importa `001`–`012` en orden, configura el SuperAdmin, deja 13 entradas de catálogo apagadas y crea `storage/installed.lock`.
6. El instalador queda deshabilitado si existe el bloqueo **o** `config/env.php` **o** un marcador de instalación incompleta. Puedes eliminar `public/install.php` tras guardar el resultado como protección adicional.
7. Guarda una copia privada de **`config/env.php` y APP_KEY**. Cambiar APP_KEY impide leer credenciales cifradas previamente. Nunca los subas a Git ni los incluyas en un ZIP de distribución.

## 4. Configurar Cron Jobs

El último paso muestra la línea con la **ruta absoluta real del servidor**. Su forma habitual es:

```cron
* * * * * /usr/local/bin/php /home/USUARIO/innovaos/cron/worker.php >/dev/null 2>&1
```

En **cPanel → Cron Jobs**, selecciona **Una vez por minuto** (los cinco campos `*`) y pega **solo este comando** en el campo Comando:

```sh
/usr/local/bin/php /home/USUARIO/innovaos/cron/worker.php >/dev/null 2>&1
```

Sustituye USUARIO/ruta por los reales o copia el comando del instalador. Verifica con Terminal que `/usr/local/bin/php -v` usa PHP 8.2+ y que `-m` incluye las extensiones. Si el hosting usa un binario PHP por versión, reemplaza `/usr/local/bin/php` por el indicado por el proveedor. El worker procesa hasta cinco trabajos por ejecución y evita ejecuciones simultáneas.

Opcionalmente, tras configurar CRM, programa el análisis de la última semana completa los lunes; este script encola y el worker procesa:

```cron
0 6 * * 1 /usr/local/bin/php /home/USUARIO/innovaos/cron/crm_weekly.php >/dev/null 2>&1
```

## 5. Primer acceso y comprobación

1. Entra en `/login` con el SuperAdmin creado y completa la Guía de inicio.
2. Configura integraciones y prueba sus conexiones mediante la cola. Añade en `config/env.php` las tarifas `LLM_PRICES` y, si utilizarás generación multimedia, `MEDIA_PRICES`; se bloquean llamadas sin tarifa explícita.
3. En Mis 12 agentes configura modelo y presupuesto y activa únicamente los necesarios. Orquestador coordina eventos sin necesitar un modelo IA propio.
4. Crea un trabajo de prueba, ejecuta el cron y verifica su resultado. No configures envíos/publicaciones reales hasta revisar las aprobaciones y destinatarios.
5. Las rutas principales son `/orquestador`, `/noticias`, `/seo`, `/parrilla`, `/copywriting`, `/diseno`, `/ads`, `/email`, `/estrategia`, `/crm` y `/analitica`, además de Inicio, Aprobaciones y Guía de inicio.
6. El paquete no llama automáticamente a servicios de pago al instalar. Los límites funcionales de CSV, proveedores, tracking Email y estimaciones de Analítica están documentados en `PROJECT_STATUS.md` y las pantallas respectivas.

## Recuperar una instalación fallida

El DDL MySQL/MariaDB hace commits implícitos: **no existe rollback de toda la importación**. No se borran tablas automáticamente ni se ofrece reinstalación sobre datos existentes.

1. Si falló la conexión o la comprobación de base vacía, corrige esos datos y vuelve a intentar; todavía no se escribió la configuración.
2. Si ya existen `config/env.php` o `storage/install.inprogress`, el instalador se bloquea. Revisa qué falló (permisos, extensión, versión SQL o etapa mostrada) y conserva los archivos/tablas para diagnóstico privado.
3. **Solo si era una instalación nueva sin datos que debas conservar:** crea otra base vacía en cPanel y, después de corregir el problema, elimina manualmente la configuración y los marcadores creados por ese intento: `config/env.php`, `storage/install.inprogress` y, si llegó a existir, `storage/installed.lock`. No hagas esto sobre una instalación operativa.
4. Reabre `/install.php` e indica la base nueva. No importes de nuevo las migraciones sobre una base parcialmente creada.
5. Para una instalación existente usa una copia de seguridad y un procedimiento de actualización; este instalador es exclusivamente para instalación limpia. No elimina configuraciones históricas al navegar por el panel.

## Generar de nuevo el instalable

Desde la raíz del proyecto:

```sh
php scripts/build_cpanel_zip.php
```

En Windows, si la extensión está instalada pero no habilitada en el PHP de consola:

```sh
php -d extension=zip scripts/build_cpanel_zip.php
```

Se genera **`dist/innovaos-cpanel-v1.0.0.zip`**, con exclusiones, verificación de integridad/contenido y SHA-256 en consola. El build usa exclusivamente ZipArchive nativo; no modifica `php.ini`. No versiona ni publica el ZIP: súbelo manualmente como activo de un Release en GitHub. Antes de sincronizar revisa `git status` y que `git ls-files .env config/env.php storage/installed.lock 'dist/*.zip'` no muestre resultados. Codex no ejecuta git push.
