<?php

// =========================================================================
// 1. CARGA DEL ENTORNO DE WORDPRESS
// =========================================================================
// Sube 3 niveles desde wp-content/plugins/wp-discord-notifier hasta la raíz (/var/www/html).
$wp_load = dirname( __DIR__, 3 ) . '/wp-load.php';
if ( ! defined( 'ABSPATH' ) && file_exists( $wp_load ) ) {
	require_once $wp_load;
}

// =========================================================================
// 2. LECTURA DE AJUSTES GUARDADOS EN WORDPRESS
// =========================================================================
$webhook_url = trim( (string) get_option( 'wpdn_webhook_url', '' ) );
$target_site = untrailingslashit( trim( (string) get_option( 'wpdn_target_site_url', '' ) ) );
$events      = (array) get_option( 'wpdn_events', [] );
$state_file  = __DIR__ . '/sent_external.json';

if ( '' === $webhook_url ) {
	echo "Falta configurar la URL del Webhook de Discord en Ajustes -> Discord Notifier.\n";
	return;
}

if ( '' === $target_site ) {
	echo "Falta indicar la Web de WordPress a vigilar en Ajustes -> Discord Notifier.\n";
	return;
}

if ( empty( $events ) ) {
	echo "No hay eventos marcados (Nueva entrada / Nuevo comentario) en Ajustes -> Discord Notifier.\n";
	return;
}

// Extrae solo el dominio limpio (ej. "mimidev.blog") para mostrarlo tanto en Discord como en el historial CPT
$site_host = sanitize_text_field( wp_parse_url( $target_site, PHP_URL_HOST ) ?: $target_site );

// =========================================================================
// 3. FUNCIÓN AUXILIAR PARA CONSULTAR LA API REST (PROPIA O WORDPRESS.COM)
// =========================================================================
if ( ! function_exists( 'wpdn_fetch_wp_rest_items' ) ) {
	/**
	 * Descarga elementos desde la API REST pública de un sitio WordPress.
	 * Si el sitio devuelve 404 en /wp-json/wp/v2/ (habitual en dominios .blog de WordPress.com),
	 * prueba automáticamente el endpoint público de WordPress.com.
	 */
	function wpdn_fetch_wp_rest_items( string $site_url, string $resource, string $query = '' ): ?array {
		$primary_url = "{$site_url}/wp-json/wp/v2/{$resource}{$query}";
		$response    = wp_remote_get( $primary_url, [ 'timeout' => 15 ] );

		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			return is_array( $data ) ? $data : null;
		}

		// Respaldo para sitios alojados en WordPress.com (ej. dominios .blog)
		$host = wp_parse_url( $site_url, PHP_URL_HOST );
		if ( ! empty( $host ) ) {
			$wpcom_url = "https://public-api.wordpress.com/wp/v2/sites/{$host}/{$resource}{$query}";
			$fallback  = wp_remote_get( $wpcom_url, [ 'timeout' => 15 ] );

			if ( ! is_wp_error( $fallback ) && 200 === wp_remote_retrieve_response_code( $fallback ) ) {
				$data = json_decode( wp_remote_retrieve_body( $fallback ), true );
				return is_array( $data ) ? $data : null;
			}
		}

		return null;
	}
}

// =========================================================================
// 4. CARGA DEL HISTORIAL DE IDS YA NOTIFICADOS POR SITIO WEB
// =========================================================================
$all_state = [];
if ( file_exists( $state_file ) ) {
	$decoded = json_decode( (string) file_get_contents( $state_file ), true );
	if ( is_array( $decoded ) ) {
		$all_state = $decoded;
	}
}

$is_first_run = ! isset( $all_state[ $target_site ] );
$site_state   = $all_state[ $target_site ] ?? [
	'posts'    => [],
	'comments' => [],
];

echo "Consultando novedades en {$target_site}...\n";

// =========================================================================
// 5. REVISIÓN DE NUEVAS ENTRADAS
// =========================================================================
if ( in_array( 'new_post', $events, true ) ) {
	$posts = wpdn_fetch_wp_rest_items( $target_site, 'posts', '?per_page=5&_embed=1' );

	if ( null === $posts ) {
		echo "No se pudieron obtener entradas desde la API REST de {$target_site}.\n";
	} else {
		echo 'Entradas recibidas: ' . count( $posts ) . "\n";

		// En la primera ejecución marcamos las entradas anteriores como vistas y enviamos solo la más reciente
		if ( $is_first_run && count( $posts ) > 1 ) {
			foreach ( array_slice( $posts, 1 ) as $old_post ) {
				$site_state['posts'][] = (int) ( $old_post['id'] ?? 0 );
			}
		}

		foreach ( array_reverse( $posts ) as $post ) {
			$post_id = (int) ( $post['id'] ?? 0 );
			if ( 0 === $post_id || in_array( $post_id, $site_state['posts'], true ) ) {
				echo "Saltado post #{$post_id} (ya enviado previamente)\n";
				continue;
			}

			$title   = html_entity_decode( wp_strip_all_tags( $post['title']['rendered'] ?? '(Sin título)' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$url     = esc_url_raw( $post['link'] ?? $target_site );
			$excerpt = wp_trim_words( wp_strip_all_tags( $post['excerpt']['rendered'] ?? '' ), 28, '...' );
			$author  = sanitize_text_field( $post['_embedded']['author'][0]['name'] ?? 'Autor' );
			$thumb   = $post['_embedded']['wp:featuredmedia'][0]['source_url'] ?? '';

			$embed = [
				'author'      => [ 'name' => $author ],
				'title'       => mb_substr( $title, 0, 256 ),
				'url'         => $url,
				'description' => mb_substr( $excerpt, 0, 300 ),
				'color'       => 0x2ea043,
				'timestamp'   => gmdate( 'c' ),
				'fields'      => [
					[
						'name'   => 'Evento',
						'value'  => 'Nueva entrada publicada',
						'inline' => true,
					],
					[
						'name'   => 'Web',
						'value'  => $site_host,
						'inline' => true,
					],
				],
				'footer'      => [ 'text' => 'WP Discord Notifier' ],
			];

			if ( ! empty( $thumb ) && wp_http_validate_url( $thumb ) ) {
				$embed['thumbnail'] = [ 'url' => esc_url_raw( $thumb ) ];
			}

			// Envía el embed a Discord y pasa el contexto para registrarlo en el CPT 'wpdn_notification'
			$sent_ok = function_exists( 'wpdn_send_discord_embed' ) && true === wpdn_send_discord_embed(
				$embed,
				'',
				[
					'source' => "Web externa ({$site_host})",
					'event'  => 'Nueva entrada',
				]
			);

			if ( $sent_ok ) {
				$site_state['posts'][] = $post_id;
				echo "Enviado post externo #{$post_id}: {$title}\n";
			}
		}
	}
}

// =========================================================================
// 6. REVISIÓN DE NUEVOS COMENTARIOS
// =========================================================================
if ( in_array( 'new_comment', $events, true ) ) {
	$comments = wpdn_fetch_wp_rest_items( $target_site, 'comments', '?per_page=5' );

	if ( null === $comments ) {
		echo "No se pudieron obtener comentarios desde la API REST de {$target_site}.\n";
	} else {
		echo 'Comentarios recibidos: ' . count( $comments ) . "\n";

		if ( $is_first_run && count( $comments ) > 1 ) {
			foreach ( array_slice( $comments, 1 ) as $old_comment ) {
				$site_state['comments'][] = (int) ( $old_comment['id'] ?? 0 );
			}
		}

		foreach ( array_reverse( $comments ) as $comment ) {
			$comment_id = (int) ( $comment['id'] ?? 0 );
			if ( 0 === $comment_id || in_array( $comment_id, $site_state['comments'], true ) ) {
				echo "Saltado comentario #{$comment_id} (ya enviado previamente)\n";
				continue;
			}

			$author       = sanitize_text_field( $comment['author_name'] ?? 'Anónimo' );
			$comment_link = esc_url_raw( $comment['link'] ?? $target_site );
			$clean_text   = wp_strip_all_tags( $comment['content']['rendered'] ?? '' );
			$excerpt      = wp_trim_words( $clean_text, 35, '...' );

			$embed = [
				'title'       => mb_substr( 'Nuevo comentario en entrada #' . (int) ( $comment['post'] ?? 0 ), 0, 256 ),
				'url'         => $comment_link,
				'description' => '' !== trim( $excerpt ) ? $excerpt : '(Sin texto)',
				'color'       => 0x5865f2,
				'timestamp'   => gmdate( 'c' ),
				'fields'      => [
					[
						'name'   => 'Autor',
						'value'  => $author,
						'inline' => true,
					],
					[
						'name'   => 'Web',
						'value'  => $site_host,
						'inline' => true,
					],
				],
				'footer'      => [ 'text' => 'WP Discord Notifier' ],
			];

			// Envía el embed a Discord y pasa el contexto para registrarlo en el CPT 'wpdn_notification'
			$sent_ok = function_exists( 'wpdn_send_discord_embed' ) && true === wpdn_send_discord_embed(
				$embed,
				'',
				[
					'source' => "Web externa ({$site_host})",
					'event'  => 'Nuevo comentario',
				]
			);

			if ( $sent_ok ) {
				$site_state['comments'][] = $comment_id;
				echo "Enviado comentario externo #{$comment_id} de {$author}\n";
			}
		}
	}
}

// =========================================================================
// 7. GUARDADO DEL ESTADO ACTUALIZADO
// =========================================================================
$site_state['posts']       = array_values( array_unique( $site_state['posts'] ) );
$site_state['comments']    = array_values( array_unique( $site_state['comments'] ) );
$all_state[ $target_site ] = $site_state;

file_put_contents( $state_file, wp_json_encode( $all_state, JSON_PRETTY_PRINT ) );