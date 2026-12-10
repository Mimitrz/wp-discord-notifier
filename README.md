# WP Discord Notifier

![Estado](https://img.shields.io/badge/Estado-En%20desarrollo%20(WIP)-yellow)
![Versión](https://img.shields.io/badge/Versión-0.2.0-blue)
![WordPress](https://img.shields.io/badge/WordPress-6.x%2B-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.0%2B-777bb4?logo=php&logoColor=white)

> **Proyecto en desarrollo activo:** Este plugin se encuentra actualmente en fase de evolución (`v0.2.0`). Su arquitectura, opciones de configuración y funcionalidades principales están operativas, pero continúan ampliándose de forma iterativa.

Plugin de WordPress diseñado para centralizar y automatizar el envío de notificaciones en formato enriquecido (*embeds*) hacia canales de Discord mediante **Webhooks**, incorporando monitorización de **WordPress Core Trac**, seguimiento de **sitios externos hechos con WordPress**, eventos locales y un **historial administrativo persistente**.

---

## Características implementadas

- **Monitorización automática de WordPress Core Trac:**
  - Consulta periódicamente cada 15 minutos (`WP-Cron`) el feed RSS del timeline oficial de Trac.
  - Valida cada entrada contra su ficha individual en formato CSV (`?format=csv`) para descartar comentarios o cierres y procesar únicamente tickets abiertos recién creados.
  - Permite filtrar los avisos desde `wp-admin` por categorías (`Necesita feedback`, `Sin patch`, `API`, `HTML`).
- **Seguimiento de webs externas de WordPress:**
  - Permite configurar cualquier URL de WordPress desde el panel de ajustes para vigilar sus nuevas publicaciones y comentarios.
  - Consulta la API REST pública (`/wp-json/wp/v2/posts` y `/wp-json/wp/v2/comments`) e incluye respaldo automático para dominios alojados en WordPress.com (`public-api.wordpress.com`).
  - Mantiene control de duplicados por sitio mediante persistencia local en JSON.
- **Notificaciones de actividad local en tiempo real:**
  - Escucha hooks nativos del ciclo de vida de WordPress (`transition_post_status` y `wp_insert_comment`) para notificar al instante entradas publicadas, actualizaciones de contenido y nuevos comentarios aprobados o pendientes (ignorando revisiones, autoguardados y spam).
- **Historial de notificaciones (Custom Post Type):**
  - Registra automáticamente cada intento de envío a Discord en un Custom Post Type privado (`wpdn_notification`) accesible desde el menú **Historial Discord** del escritorio.
  - Incluye columnas personalizadas con el **origen** (WordPress Local, Web externa o WordPress Core Trac), **evento**, **estado HTTP** (`Enviado` o código de error) y **enlace directo** al recurso.
- **Panel de administración y seguridad:**
  - Configura URLs de webhooks independientes (general y Trac), sitio externo a vigilar y eventos activos mediante la **Settings API** de WordPress (`wp_options`), con saneamiento de datos (`esc_url_raw`, `sanitize_text_field`) y verificación CSRF mediante *nonces*.
  - Incluye un botón de prueba rápida para validar la conexión con Discord en un clic.

---

## Estructura del proyecto

```text
wp-discord-notifier/
├── wp-discord-notifier.php      # Núcleo del plugin: menú admin, Settings API, envío a Discord, CPT de historial y WP-Cron
├── trac-admin-page.php          # Subpágina de ajustes para filtrar categorías de tickets de Trac
├── check-external-site.php      # Tarea programada para consultar entradas y comentarios de una web externa via REST API
├── track-discord/
│   └── track-to-discord.php     # Tarea programada para analizar el RSS/CSV de WordPress Core Trac y enviar tickets nuevos
├── .gitignore                   # Exclusión de archivos de estado local (sent_external.json, sent_tickets.json)
└── README.md                    # Documentación del proyecto
```

---

## Instalación y configuración

1. Copia la carpeta `wp-discord-notifier` dentro del directorio `wp-content/plugins/` de tu instalación de WordPress.
2. Activa **WP Discord Notifier** desde el menú **Plugins** en `wp-admin`.
3. Accede a **Ajustes → Discord Notifier** y completa los siguientes campos:
   - **Web de WordPress a vigilar:** URL del sitio externo del que quieres recibir novedades (por ejemplo, `https://mimidev.blog`).
   - **URL del Webhook de Discord:** URL del webhook del canal donde se publicarán las entradas y comentarios.
   - **Webhook para tickets de Trac:** URL del webhook del canal dedicado a nuevos tickets de WordPress Core.
   - **Eventos a notificar:** marca las casillas deseadas (*Nueva entrada publicada*, *Nuevo comentario recibido*, *Entrada publicada actualizada*) y pulsa **Guardar ajustes**.
4. Accede a **Ajustes → Tickets de Trac** para seleccionar las etiquetas o estados de tickets que deseas recibir.
5. Pulsa **Enviar mensaje de prueba** en **Ajustes → Discord Notifier** para verificar la integración y revisa los registros almacenados en **Historial Discord**.

---

## Hoja de ruta (Próximas mejoras)

Al encontrarse en desarrollo continuo, las siguientes mejoras están planificadas para próximas versiones:

- [ ] **Soporte multi-sitio externo:** permitir guardar una lista de múltiples URLs de WordPress en lugar de un único sitio objetivo.
- [ ] **Interruptor para actividad local:** añadir una opción en ajustes para activar o desactivar de forma independiente las notificaciones de la instalación local.
- [ ] **Filtros avanzados en Trac:** permitir filtrar tickets por tipo (`defect (bug)`, `enhancement`, `feature request`) y componente desde `wp-admin`.
- [ ] **Estandarización HTTP completa:** migrar la petición cURL de `track-to-discord.php` a `wp_remote_post()` para depender exclusivamente de la HTTP API nativa de WordPress.
- [ ] **Internacionalización (i18n):** preparar cadenas de texto traducibles (`load_plugin_textdomain`) y archivo `.pot`.

---

## Autora

Desarrollado por **Miriam Trapero** ([@Mimitrz](https://github.com/Mimitrz)).
