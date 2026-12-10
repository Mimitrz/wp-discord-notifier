<?php
/**
 * Plugin Name: WP Discord Notifier
 * Description: Envía notificaciones de eventos de WordPress y tickets de Trac a Discord mediante Webhooks.
 * Version: 0.2.0
 * Author: Miriam Trapero
 */

// 1. SEGURIDAD: BLOQUEO DE ACCESO DIRECTO
// Impide que alguien abra este archivo PHP directamente desde el navegador fuera de WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Carga el archivo encargado de renderizar la página de configuración de Trac (Ajustes - Tickets de Trac).
require_once __DIR__ . '/trac-admin-page.php';

// 2. MENÚ DE ADMINISTRACIÓN
// Añade una entrada llamada "Discord Notifier" dentro del menú "Ajustes" de wp-admin.
add_action( 'admin_menu', function () {
	add_options_page(
		'Discord Notifier',           // Título de la pestaña del navegador (<title>)
		'Discord Notifier',           // Texto que aparece en el menú lateral de Ajustes
		'manage_options',             // Capacidad requerida (solo administradores)
		'wp-discord-notifier',        // Slug único de la página en la URL (?page=wp-discord-notifier)
		'wpdn_render_settings_page'   // Función callback que dibuja el HTML de la página
	);
} );

// 3. REGISTRO DE AJUSTES EN LA BASE DE DATOS (TABLA wp_options)
// Permite que options.php guarde y sanee automáticamente todos los campos del formulario al pulsar "Guardar ajustes".
add_action( 'admin_init', function () {
	// URL de la web externa de WordPress que el usuario quiere vigilar (ej. https://mimidev.blog)
	register_setting( 'wpdn_settings_group', 'wpdn_target_site_url', [
		'type'              => 'string',
		'sanitize_callback' => 'esc_url_raw',
		'default'           => '',
	] );

	// Webhook principal para notificaciones de entradas y comentarios
	register_setting( 'wpdn_settings_group', 'wpdn_webhook_url', [
		'type'              => 'string',
		'sanitize_callback' => 'esc_url_raw',
		'default'           => '',
	] );

	// Webhook específico para los tickets de WordPress Core Trac
	register_setting( 'wpdn_settings_group', 'wpdn_discord_webhook_url', [
		'type'              => 'string',
		'sanitize_callback' => 'esc_url_raw',
		'default'           => '',
	] );

	// Array con los checkboxes marcados (new_post, update_post, new_comment)
	register_setting( 'wpdn_settings_group', 'wpdn_events', [
		'type'              => 'array',
		'sanitize_callback' => 'wpdn_sanitize_events',
		'default'           => [],
	] );
} );

/**
 * Filtra los eventos recibidos del formulario para guardar únicamente valores permitidos.
 */
function wpdn_sanitize_events( $input ) {
	if ( ! is_array( $input ) ) {
		return [];
	}
	$allowed = [ 'new_post', 'update_post', 'new_comment' ];
	return array_values( array_intersect( $allowed, $input ) );
}

// 4. FUNCIONES DE ENVÍO A DISCORD MEDIANTE WEBHOOKS

/**
 * Envía un mensaje de texto plano al webhook principal de Discord.
 * Se usa principalmente para el botón de "Enviar mensaje de prueba".
 */
function wpdn_send_discord_message( $message ) {
	$webhook_url = get_option( 'wpdn_webhook_url', '' );

	if ( empty( $webhook_url ) ) {
		return new WP_Error( 'missing_webhook', 'No has configurado la URL del webhook de Discord.' );
	}

	$body = wp_json_encode( [
		'content' => sanitize_textarea_field( $message ),
	] );

	$response = wp_remote_post( $webhook_url, [
		'headers' => [
			'Content-Type' => 'application/json; charset=utf-8',
		],
		'body'    => $body,
		'timeout' => 10,
	] );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error( 'discord_http_error', 'Discord respondió con el código HTTP ' . $code . '.' );
	}

	return true;
}

/**
 * Envía una tarjeta enriquecida (embed) a Discord y guarda el resultado en el CPT 'wpdn_notification'.
 */
function wpdn_send_discord_embed( $embed, $content = '', array $context = [] ) {
	$webhook_url = get_option( 'wpdn_webhook_url', '' );

	if ( empty( $webhook_url ) ) {
		return new WP_Error( 'missing_webhook', 'No has configurado la URL del webhook de Discord.' );
	}

	if ( ! is_array( $embed ) || empty( $embed ) ) {
		return new WP_Error( 'invalid_embed', 'El formato del embed no es válido.' );
	}

	$payload = [
		'embeds' => [ $embed ],
	];

	if ( '' !== trim( (string) $content ) ) {
		$payload['content'] = sanitize_textarea_field( $content );
	}

	$response = wp_remote_post( $webhook_url, [
		'headers' => [
			'Content-Type' => 'application/json; charset=utf-8',
		],
		'body'    => wp_json_encode( $payload ),
		'timeout' => 10,
	] );

	// Prepara los datos base para el histórico tomando el título, descripción y URL del propio embed
	$log_data = [
		'title'   => $embed['title'] ?? '(Sin título)',
		'content' => $embed['description'] ?? '',
		'source'  => $context['source'] ?? 'WordPress Local',
		'event'   => $context['event'] ?? ( $embed['fields'][0]['value'] ?? 'Notificación' ),
		'url'     => $embed['url'] ?? '',
	];

	if ( is_wp_error( $response ) ) {
		if ( function_exists( 'wpdn_log_notification' ) ) {
			$log_data['status'] = 'Error: ' . $response->get_error_message();
			wpdn_log_notification( $log_data );
		}
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		if ( function_exists( 'wpdn_log_notification' ) ) {
			$log_data['status'] = 'Error HTTP ' . $code;
			wpdn_log_notification( $log_data );
		}
		return new WP_Error( 'discord_http_error', 'Discord respondió con el código HTTP ' . $code . '.' );
	}

	// Registra el envío exitoso en el historial
	if ( function_exists( 'wpdn_log_notification' ) ) {
		$log_data['status'] = 'Enviado';
		wpdn_log_notification( $log_data );
	}

	return true;
}

// 5. CONSTRUCTORES DE TARJETAS (EMBEDS) PARA ENTRADAS Y COMENTARIOS LOCALES

/**
 * Construye la estructura JSON de un embed de Discord a partir de un objeto WP_Post.
 */
function wpdn_build_post_embed( WP_Post $post, $action_label, $color_hex ) {
	$title   = wp_strip_all_tags( get_the_title( $post ) );
	$url     = get_permalink( $post );
	$excerpt = wp_trim_words( wp_strip_all_tags( get_the_excerpt( $post ) ), 28, '...' );
	$author  = get_the_author_meta( 'display_name', $post->post_author );
	$avatar  = get_avatar_url( $post->post_author, [ 'size' => 64 ] );
	$thumb   = get_the_post_thumbnail_url( $post->ID, 'medium_large' );

	$embed = [
		'author'      => [
			'name'     => sanitize_text_field( $author ?: 'Anónimo' ),
			'icon_url' => esc_url_raw( $avatar ),
		],
		'title'       => mb_substr( $title !== '' ? $title : '(Sin título)', 0, 256 ),
		'url'         => esc_url_raw( $url ),
		'description' => mb_substr( $excerpt, 0, 300 ),
		'color'       => (int) $color_hex,
		'timestamp'   => gmdate( 'c' ),
		'fields'      => [
			[
				'name'   => 'Evento',
				'value'  => sanitize_text_field( $action_label ),
				'inline' => true,
			],
			[
				'name'   => 'Web',
				'value'  => sanitize_text_field( get_bloginfo( 'name' ) ),
				'inline' => true,
			],
		],
		'footer'      => [
			'text' => 'WP Discord Notifier',
		],
	];

	if ( ! empty( $thumb ) && wp_http_validate_url( $thumb ) ) {
		$embed['thumbnail'] = [
			'url' => esc_url_raw( $thumb ),
		];
	}

	return $embed;
}

/**
 * Construye la estructura JSON de un embed de Discord a partir de un objeto WP_Comment.
 */
function wpdn_build_comment_embed( WP_Comment $comment, $color_hex = 0x5865f2 ) {
	$post_id      = (int) $comment->comment_post_ID;
	$post_title   = wp_strip_all_tags( get_the_title( $post_id ) );
	$comment_link = get_comment_link( $comment );
	$author       = sanitize_text_field( $comment->comment_author );
	$clean_text   = wp_strip_all_tags( $comment->comment_content );
	$excerpt      = wp_trim_words( $clean_text, 35, '...' );

	if ( '' === trim( $excerpt ) ) {
		$excerpt = '(Sin texto)';
	}

	$title = 'Nuevo comentario en: ' . ( $post_title !== '' ? $post_title : 'Entrada #' . $post_id );

	return [
		'title'       => mb_substr( $title, 0, 256 ),
		'url'         => esc_url_raw( $comment_link ),
		'description' => $excerpt,
		'color'       => (int) $color_hex,
		'timestamp'   => gmdate( 'c' ),
		'fields'      => [
			[
				'name'   => 'Autor',
				'value'  => $author !== '' ? $author : 'Anónimo',
				'inline' => true,
			],
			[
				'name'   => 'Estado',
				'value'  => '1' === (string) $comment->comment_approved ? 'Aprobado' : 'Pendiente',
				'inline' => true,
			],
		],
		'footer'      => [
			'text' => sanitize_text_field( get_bloginfo( 'name' ) ),
		],
	];
}

// 6. HOOKS DE EVENTOS DE WORDPRESS LOCAL (ENTRADAS Y COMENTARIOS)

add_action( 'transition_post_status', 'wpdn_notify_new_post', 10, 3 );

function wpdn_notify_new_post( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status ) {
		return;
	}

	if ( ! $post instanceof WP_Post || 'post' !== $post->post_type ) {
		return;
	}

	$events = get_option( 'wpdn_events', [] );
	if ( ! is_array( $events ) || ! in_array( 'new_post', $events, true ) ) {
		return;
	}

	$embed = wpdn_build_post_embed( $post, 'Nueva entrada publicada', 0x2ea043 );
	wpdn_send_discord_embed( $embed, '', [
		'source' => 'WordPress Local',
		'event'  => 'Nueva entrada',
	] );
}

add_action( 'transition_post_status', 'wpdn_notify_updated_post', 10, 3 );

function wpdn_notify_updated_post( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' !== $old_status ) {
		return;
	}

	if ( ! $post instanceof WP_Post || 'post' !== $post->post_type ) {
		return;
	}

	if ( wp_is_post_autosave( $post->ID ) || wp_is_post_revision( $post->ID ) ) {
		return;
	}

	$events = get_option( 'wpdn_events', [] );
	if ( ! is_array( $events ) || ! in_array( 'update_post', $events, true ) ) {
		return;
	}

	$embed = wpdn_build_post_embed( $post, 'Entrada actualizada', 0xd29922 );
	wpdn_send_discord_embed( $embed, '', [
		'source' => 'WordPress Local',
		'event'  => 'Entrada actualizada',
	] );
}

add_action( 'wp_insert_comment', 'wpdn_notify_new_comment', 10, 2 );

function wpdn_notify_new_comment( $comment_id, $comment ) {
	if ( ! $comment instanceof WP_Comment ) {
		return;
	}

	if ( 'spam' === $comment->comment_approved || 'trash' === $comment->comment_approved ) {
		return;
	}

	$events = get_option( 'wpdn_events', [] );
	if ( ! is_array( $events ) || ! in_array( 'new_comment', $events, true ) ) {
		return;
	}

	$embed = wpdn_build_comment_embed( $comment, 0x5865f2 );
	wpdn_send_discord_embed( $embed, '', [
		'source' => 'WordPress Local',
		'event'  => 'Nuevo comentario',
	] );
}

// 7. GESTIÓN DEL BOTÓN DE PRUEBA Y RENDERIZADO DE LA PÁGINA DE AJUSTES

/**
 * Procesa el envío del formulario secundario "Enviar mensaje de prueba" verificando permisos y nonce CSRF.
 */
function wpdn_handle_test_button() {
	if ( ! isset( $_POST['wpdn_send_test'] ) ) {
		return null;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'forbidden', 'No tienes permisos para realizar esta acción.' );
	}

	check_admin_referer( 'wpdn_test_action', 'wpdn_test_nonce' );

	$site_name = get_bloginfo( 'name' );
	$text      = 'Prueba de conexión desde WordPress (' . $site_name . ').';

	return wpdn_send_discord_message( $text );
}

/**
 * Dibuja el HTML de la página Ajustes - Discord Notifier en wp-admin.
 */
function wpdn_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// Ejecuta la prueba si se pulsó el botón y recupera todas las opciones guardadas
	$test_result      = wpdn_handle_test_button();
	$target_site_url  = get_option( 'wpdn_target_site_url', '' );
	$webhook_url      = get_option( 'wpdn_webhook_url', '' );
	$trac_webhook_url = get_option( 'wpdn_discord_webhook_url', '' );
	$events           = get_option( 'wpdn_events', [] );
	?>
	<div class="wrap">
		<h1>WP Discord Notifier</h1>

		<?php if ( is_wp_error( $test_result ) ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $test_result->get_error_message() ); ?></p></div>
		<?php elseif ( true === $test_result ) : ?>
			<div class="notice notice-success"><p>Mensaje de prueba enviado a Discord.</p></div>
		<?php endif; ?>

		<!-- Formulario principal: envía los datos a options.php para que WordPress los guarde -->
		<form method="post" action="options.php">
			<?php settings_fields( 'wpdn_settings_group' ); ?>
			<table class="form-table">
				<tr>
					<th scope="row"><label for="wpdn_target_site_url">Web de WordPress a vigilar</label></th>
					<td>
						<input type="url" id="wpdn_target_site_url" name="wpdn_target_site_url"
							   value="<?php echo esc_attr( $target_site_url ); ?>" class="regular-text"
							   placeholder="https://mimidev.blog" />
						<p class="description">URL de cualquier sitio hecho con WordPress para recibir sus nuevas entradas y comentarios.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpdn_webhook_url">URL del Webhook de Discord</label></th>
					<td>
						<input type="url" id="wpdn_webhook_url" name="wpdn_webhook_url"
							   value="<?php echo esc_attr( $webhook_url ); ?>" class="regular-text" required />
						<p class="description">Canal donde se enviarán las notificaciones de entradas y comentarios.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpdn_discord_webhook_url">Webhook para tickets de Trac</label></th>
					<td>
						<input type="url" id="wpdn_discord_webhook_url" name="wpdn_discord_webhook_url"
							   value="<?php echo esc_attr( $trac_webhook_url ); ?>" class="regular-text code"
							   placeholder="https://discord.com/api/webhooks/..." />
						<p class="description">URL del webhook del canal de Discord donde llegarán los tickets nuevos de Trac.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Eventos a notificar</th>
					<td>
						<label>
							<input type="checkbox" name="wpdn_events[]" value="new_post"
								<?php checked( in_array( 'new_post', $events, true ) ); ?> />
							Nueva entrada publicada
						</label><br />
						<label>
							<input type="checkbox" name="wpdn_events[]" value="new_comment"
								<?php checked( in_array( 'new_comment', $events, true ) ); ?> />
							Nuevo comentario recibido
						</label><br />
						<label>
							<input type="checkbox" name="wpdn_events[]" value="update_post"
								<?php checked( in_array( 'update_post', $events, true ) ); ?> />
							Entrada publicada actualizada
						</label>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Guardar ajustes' ); ?>
		</form>

		<hr />

		<!-- Formulario secundario independiente para enviar un mensaje de verificación -->
		<h2>Probar conexión</h2>
		<form method="post">
			<?php wp_nonce_field( 'wpdn_test_action', 'wpdn_test_nonce' ); ?>
			<input type="hidden" name="wpdn_send_test" value="1" />
			<?php submit_button( 'Enviar mensaje de prueba', 'secondary' ); ?>
		</form>
	</div>
	<?php
}

// =========================================================================
// 8. HISTÓRICO DE NOTIFICACIONES EN CUSTOM POST TYPE (wpdn_notification)
// =========================================================================

// Registra el CPT en WordPress
add_action( 'init', function () {
	register_post_type( 'wpdn_notification', [
		'labels' => [
			'name'               => 'Historial Discord',
			'singular_name'      => 'Notificación',
			'menu_name'          => 'Historial Discord',
			'all_items'          => 'Todas las notificaciones',
			'search_items'       => 'Buscar en el historial',
			'not_found'          => 'No hay notificaciones registradas todavía.',
			'not_found_in_trash' => 'No hay notificaciones en la papelera.',
		],
		'public'          => false, // No tiene URL pública ni aparece en búsquedas del frontal
		'show_ui'         => true,  // Muestra la interfaz de gestión dentro de wp-admin
		'show_in_menu'    => true,  // Crea un menú propio en la barra lateral de wp-admin
		'menu_icon'       => 'dashicons-megaphone',
		'supports'        => [ 'title', 'editor' ],
		'capability_type' => 'post',
		'capabilities'    => [
			'create_posts' => 'do_not_allow', // Bloquea el botón "Añadir nueva" para que solo se creen por código
		],
		'map_meta_cap'    => true,
	] );
} );

// Define las columnas personalizadas de la tabla en wp-admin
add_filter( 'manage_wpdn_notification_posts_columns', function ( array $columns ): array {
	return [
		'cb'          => $columns['cb'],
		'title'       => 'Notificación',
		'wpdn_source' => 'Origen',
		'wpdn_event'  => 'Evento',
		'wpdn_status' => 'Estado',
		'wpdn_url'    => 'Enlace',
		'date'        => 'Fecha de envío',
	];
} );

// Rellena cada celda de las columnas personalizadas leyendo sus post_meta
add_action( 'manage_wpdn_notification_posts_custom_column', function ( string $column, int $post_id ) {
	switch ( $column ) {
		case 'wpdn_source':
			echo esc_html( get_post_meta( $post_id, '_wpdn_source', true ) ?: '—' );
			break;

		case 'wpdn_event':
			echo esc_html( get_post_meta( $post_id, '_wpdn_event', true ) ?: '—' );
			break;

		case 'wpdn_status':
			$status = (string) get_post_meta( $post_id, '_wpdn_status', true );
			$color  = str_starts_with( $status, 'Error' ) ? '#d63638' : '#00a32a';
			echo '<strong style="color:' . esc_attr( $color ) . ';">' . esc_html( $status ?: 'Enviado' ) . '</strong>';
			break;

		case 'wpdn_url':
			$url = get_post_meta( $post_id, '_wpdn_url', true );
			if ( ! empty( $url ) ) {
				echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">Abrir recurso</a>';
			} else {
				echo '—';
			}
			break;
	}
}, 10, 2 );

/**
 * Guarda un registro en el CPT 'wpdn_notification' cada vez que se intenta enviar un aviso a Discord.
 *
 * @param array $args Datos de la notificación ('title', 'content', 'source', 'event', 'url', 'status').
 */
function wpdn_log_notification( array $args ) {
	if ( ! post_type_exists( 'wpdn_notification' ) ) {
		return 0;
	}

	return wp_insert_post( [
		'post_type'    => 'wpdn_notification',
		'post_status'  => 'publish',
		'post_title'   => sanitize_text_field( $args['title'] ?? '(Sin título)' ),
		'post_content' => wp_kses_post( $args['content'] ?? '' ),
		'meta_input'   => [
			'_wpdn_source' => sanitize_text_field( $args['source'] ?? 'General' ),
			'_wpdn_event'  => sanitize_text_field( $args['event'] ?? 'Notificación' ),
			'_wpdn_url'    => esc_url_raw( $args['url'] ?? '' ),
			'_wpdn_status' => sanitize_text_field( $args['status'] ?? 'Enviado' ),
		],
	] );
}

// =========================================================================
// 9. PROGRAMACIÓN AUTOMÁTICA CON WP-CRON (TRAC Y WEB EXTERNA)
// =========================================================================

add_filter( 'cron_schedules', function ( array $schedules ): array {
	$schedules['wpdn_every_15_minutes'] = [
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => 'Cada 15 minutos (WPDN)',
	];
	return $schedules;
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'wpdn_check_trac_tickets_event' ) ) {
		wp_schedule_event( time(), 'wpdn_every_15_minutes', 'wpdn_check_trac_tickets_event' );
	}

	if ( ! wp_next_scheduled( 'wpdn_check_external_site_event' ) ) {
		wp_schedule_event( time(), 'wpdn_every_15_minutes', 'wpdn_check_external_site_event' );
	}
} );

add_action( 'wpdn_check_trac_tickets_event', function () {
	$script = __DIR__ . '/track-discord/track-to-discord.php';
	if ( file_exists( $script ) ) {
		require_once $script;
	}
} );

add_action( 'wpdn_check_external_site_event', function () {
	$script = __DIR__ . '/check-external-site.php';
	if ( file_exists( $script ) ) {
		require_once $script;
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'wpdn_check_trac_tickets_event' );
	wp_clear_scheduled_hook( 'wpdn_check_external_site_event' );
} );