# WP Discord Notifier

Plugin de WordPress para enviar notificaciones automatizadas en formato enriquecido (*embeds*) a Discord mediante Webhooks, con panel de configuración en `wp-admin` e historial persistente basado en Custom Post Types.

## Funcionalidades principales

- **Monitorización de WordPress Core Trac:** consulta cada 15 minutos mediante `WP-Cron` el feed RSS del timeline oficial de Trac y valida cada ticket nuevo contra su ficha CSV (`?format=csv`) para filtrar por estado abierto, ventana temporal y categorías seleccionadas (`Necesita feedback`, `Sin patch`, `API`, `HTML`).
- **Seguimiento de webs externas de WordPress:** consulta periódicamente la API REST pública (`/wp-json/wp/v2/posts` y `/comments`, con respaldo automático para sitios alojados en WordPress.com) de cualquier URL configurada desde el panel de ajustes.
- **Notificaciones de actividad local:** soporta avisos en tiempo real mediante hooks nativos (`transition_post_status` y `wp_insert_comment`) al publicar entradas, actualizarlas o recibir comentarios.
- **Historial de notificaciones (CPT):** registra cada envío y su estado HTTP en un Custom Post Type privado (`wpdn_notification`) accesible desde el menú **Historial Discord** del escritorio con columnas personalizadas de origen, evento, estado y enlace directo.
- **Gestión segura desde `wp-admin`:** todas las URLs de webhooks, filtros y sitios vigilados se almacenan saneados en la tabla `wp_options` mediante la Settings API de WordPress, sin credenciales escritas en el código fuente.

## Estructura del plugin

```text
wp-discord-notifier/
├── wp-discord-notifier.php      # Archivo principal: ajustes, hooks, envío a Discord, CPT de historial y WP-Cron
├── trac-admin-page.php          # Página de configuración de categorías de Trac (Ajustes -> Tickets de Trac)
├── check-external-site.php      # Tarea programada para consultar entradas y comentarios de una web externa
├── track-discord/
│   └── track-to-discord.php     # Tarea programada para filtrar y enviar tickets nuevos de WordPress Core Trac
├── .gitignore                   # Exclusión de archivos locales de estado (sent_tickets.json, sent_external.json)
└── README.md