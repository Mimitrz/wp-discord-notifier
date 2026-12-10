<?php

// =========================================================================
// 1. CARGA DEL ENTORNO DE WORDPRESS
// =========================================================================
// __DIR__ apunta a la carpeta actual (.../wp-content/plugins/wp-discord-notifier/track-discord).
// dirname( __DIR__, 4 ) sube 4 niveles de directorios hasta llegar a la raíz de WordPress (/var/www/html)
// para localizar wp-load.php.
$wp_load = dirname( __DIR__, 4 ) . '/wp-load.php';

// Comprobamos si la constante ABSPATH ya está definida:
// - Si este script se ejecuta desde WP-Cron o desde wp-admin, WordPress ya está cargado y no hace falta repetirlo.
// - Si lo lanzas aislado desde terminal, ABSPATH no existe todavía y require_once carga todo el núcleo de WordPress
//   para darnos acceso a funciones como get_option() o wp_remote_get().
if ( ! defined( 'ABSPATH' ) && file_exists( $wp_load ) ) {
	require_once $wp_load;
}


// =========================================================================
// 2. CONFIGURACIÓN, WEBHOOK Y REGLAS DE CATEGORIZACIÓN
// =========================================================================
// Recupera de la tabla wp_options el array de casillas marcadas en "Ajustes -> Tickets de Trac".
// array_values() reindexa el array (0, 1, 2...) por si quedó algún hueco tras desmarcar opciones.
// Si WordPress no estuviera disponible, usa el array de respaldo con las 4 categorías por defecto.
$enabled_filters = function_exists( 'get_option' )
	? array_values( (array) get_option( 'wpdn_selected_features', [] ) )
	: [ 'feedback', 'no_patch', 'api', 'html' ];

// Obtiene la URL del webhook de Discord siguiendo este orden de prioridad:
// 1. Variable de entorno DISCORD_WEBHOOK_URL del servidor/contenedor (si existe).
// 2. Opción 'wpdn_discord_webhook_url' guardada en Ajustes -> Discord Notifier (canal exclusivo de Trac).
// 3. Opción 'wpdn_webhook_url' como respaldo si dejaste vacío el campo específico de Trac.
// El operador Elvis (?:) pasa al siguiente valor si el anterior está vacío ('').
$webhook_url = getenv( 'DISCORD_WEBHOOK_URL' ) ?: (
	function_exists( 'get_option' )
		? trim( (string) ( get_option( 'wpdn_discord_webhook_url', '' ) ?: get_option( 'wpdn_webhook_url', '' ) ) )
		: ''
);

// Endpoint oficial RSS del timeline de WordPress Core Trac:
// - ticket=on  -> incluye únicamente actividad de tickets (ignora cambios en la wiki o commits sueltos).
// - max=25     -> limita la respuesta a los 25 eventos más recientes para que la descarga sea rápida.
// - daysback=1 -> busca actividad de las últimas 24 horas.
// - format=rss -> devuelve XML estándar (evita el bloqueo anti-bots 403 que aplica Trac al HTML y al CSV global).
$trac_url = 'https://core.trac.wordpress.org/timeline?ticket=on&max=25&daysback=1&format=rss';

// Ruta absoluta al archivo JSON local donde persistimos los IDs de tickets ya enviados a Discord.
$state_file = __DIR__ . '/sent_tickets.json';

// Límite máximo de notificaciones por cada ejecución del cron.
// Evita inundar el canal de Discord o sufrir bloqueos por rate-limit si se abren muchos tickets a la vez.
$max_per_run = 3;
$sent_count  = 0;

// Antigüedad máxima permitida en minutos desde la creación del ticket (120 min = 2 horas).
// Cualquier ticket creado hace más de ese tiempo se descarta.
$max_age_minutes = 120;

// Diccionario asociativo de categorías:
// - La clave ('feedback', 'api', 'html') debe coincidir exactamente con el value de los checkboxes del panel.
// - 'label': texto legible que se mostrará dentro de la tarjeta de Discord.
// - 'color': color lateral del embed en formato hexadecimal convertido a entero (0xRRGGBB).
// - 'keywords': lista de términos que se buscarán en el título, componente, etiquetas y descripción del ticket.
$category_rules = [
	'feedback' => [
		'label'    => 'Necesita feedback',
		'color'    => 0xeab308, // Amarillo
		'keywords' => [ 'needs-feedback', 'feedback', 'reporter-feedback', 'clarification' ],
	],
	'api' => [
		'label'    => 'API',
		'color'    => 0x8b5cf6, // Morado
		'keywords' => [ 'rest api', 'rest-api', 'wp-api', 'interactivity api', 'block api', 'hooks api', 'api' ],
	],
	'html' => [
		'label'    => 'HTML',
		'color'    => 0x06b6d4, // Cian
		'keywords' => [ 'html', 'html api', 'wp_html_tag_processor', 'markup', 'semantic' ],
	],
];


// =========================================================================
// 3. VALIDACIONES INICIALES (FAIL-FAST)
// =========================================================================
// Si no hay ningún webhook guardado en WordPress ni en variables de entorno, detenemos el script.
// Usamos 'return;' en lugar de 'exit;' porque este archivo se ejecuta dentro de WP-Cron:
// 'exit;' mataría todo el proceso de PHP e impediría que WordPress ejecutase otras tareas programadas pendientes.
if ( '' === $webhook_url || 'TU_WEBHOOK_AQUI' === $webhook_url ) {
	fwrite( STDERR, "Configura el webhook de Discord en Ajustes -> Discord Notifier.\n" );
	return;
}

// Si el usuario desmarcó todas las casillas en Ajustes -> Tickets de Trac, salimos sin gastar peticiones HTTP.
if ( empty( $enabled_filters ) ) {
	echo "No hay categorías marcadas en Ajustes -> Tickets de Trac.\n";
	return;
}


// =========================================================================
// 4. FUNCIONES AUXILIARES DE CONSULTA Y CLASIFICACIÓN
// =========================================================================
// Envolvemos cada función en if ( ! function_exists(...) ) porque si WP-Cron o una prueba manual
// incluyen este archivo dos veces en la misma ejecución de PHP, declarar una función repetida lanzaría un Fatal Error.

if ( ! function_exists( 'wpdn_fetch_ticket_details' ) ) {
	/**
	 * Descarga la ficha individual de un ticket en formato CSV desde Trac.
	 *
	 * ¿Por qué lo hacemos? El feed RSS del timeline solo contiene el texto del evento inicial,
	 * pero no trae siempre el estado actual (por si se cerró 2 minutos después), ni el componente exacto,
	 * ni las keywords oficiales (como 'has-patch' o 'needs-feedback').
	 *
	 * @param string $ticket_id Número del ticket (ej. "66931").
	 * @return array|null Array asociativo ['status' => ..., 'type' => ..., 'keywords' => ...] o null si falla.
	 */
	function wpdn_fetch_ticket_details( string $ticket_id ): ?array {
		$url      = "https://core.trac.wordpress.org/ticket/{$ticket_id}?format=csv";
		$response = wp_remote_get(
			$url,
			[
				'timeout' => 10,
				'headers' => [
					'Accept' => 'text/csv,text/plain,*/*',
				],
			]
		);

		// Si hay error de conexión o Trac no responde con HTTP 200 OK, devolvemos null para usar los datos del RSS.
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$csv = wp_remote_retrieve_body( $response );

		// Si el cuerpo llega vacío o empieza por '<' (señal de que devolvió una página HTML de error/bloqueo), lo descartamos.
		if ( '' === trim( $csv ) || str_starts_with( ltrim( $csv ), '<' ) ) {
			return null;
		}

		// fgetcsv() necesita un puntero de archivo (resource), no un string.
		// Abrimos 'php://temp', un flujo temporal en memoria RAM, escribimos el texto CSV y rebobinamos al principio.
		$stream = fopen( 'php://temp', 'r+' );
		fwrite( $stream, $csv );
		rewind( $stream );

		// Leemos la primera línea (nombres de columnas: id, summary, status, type, component, keywords...)
		// y la segunda línea (valores reales de este ticket).
		$headers = fgetcsv( $stream, 0, ',', '"', '\\' );
		$row     = fgetcsv( $stream, 0, ',', '"', '\\' );
		fclose( $stream );

		// Validamos que ambas filas sean arrays con exactamente la misma cantidad de elementos.
		if ( ! is_array( $headers ) || ! is_array( $row ) || count( $headers ) !== count( $row ) ) {
			return null;
		}

		// Une ambos arrays usando $headers como claves y $row como valores.
		return array_combine( $headers, $row );
	}
}

if ( ! function_exists( 'wpdn_ticket_has_patch_indicator' ) ) {
	/**
	 * Comprueba si en las etiquetas o descripción del ticket aparece algún rastro de parche o commit.
	 *
	 * @param string $haystack Texto combinado donde buscar.
	 * @return bool true si ya tiene parche/commit; false si no tiene ninguno.
	 */
	function wpdn_ticket_has_patch_indicator( string $haystack ): bool {
		// mb_strtolower() convierte a minúsculas respetando tildes y caracteres multibyte UTF-8.
		$text = mb_strtolower( $haystack );

		return str_contains( $text, 'has-patch' )
			|| str_contains( $text, 'commit' )
			|| str_contains( $text, '.patch' )
			|| str_contains( $text, '.diff' );
	}
}

if ( ! function_exists( 'wpdn_match_ticket_categories' ) ) {
	/**
	 * Evalúa qué categorías de $category_rules encajan con el ticket y determina si le falta parche ('no_patch').
	 *
	 * @param array $ticket Datos recopilados del ticket (RSS + CSV).
	 * @param array $rules  Reglas definidas en $category_rules.
	 * @return array Array asociativo con todas las categorías que ha cumplido el ticket.
	 */
	function wpdn_match_ticket_categories( array $ticket, array $rules ): array {
		// Unimos todos los campos textuales del ticket en una única cadena en minúsculas
		// para hacer una búsqueda global rápida con str_contains().
		$searchable = mb_strtolower(
			implode(
				' ',
				[
					$ticket['summary'] ?? $ticket['title'] ?? '',
					$ticket['component'] ?? '',
					$ticket['keywords'] ?? '',
					$ticket['focuses'] ?? '',
					$ticket['raw_html'] ?? '',
				]
			)
		);

		$matched = [];

		// Recorremos cada categoría ('feedback', 'api', 'html') y sus palabras clave.
		foreach ( $rules as $key => $rule ) {
			foreach ( $rule['keywords'] as $kw ) {
				if ( '' !== $kw && str_contains( $searchable, mb_strtolower( $kw ) ) ) {
					$matched[ $key ] = $rule;
					// Con que coincida una sola keyword de esa categoría basta; pasamos a la siguiente categoría.
					break;
				}
			}
		}

		// Comprobación especial para la categoría 'no_patch' (Sin patch):
		// Si tenemos los metadatos CSV oficiales ('has_full_details'), miramos sus keywords oficiales;
		// si falló la descarga CSV, usamos el texto disponible del RSS como respaldo.
		$keywords_lower = mb_strtolower( $ticket['keywords'] ?? '' );

		if ( ! empty( $ticket['has_full_details'] ) ) {
			if ( ! wpdn_ticket_has_patch_indicator( $keywords_lower . ' ' . ( $ticket['raw_html'] ?? '' ) ) ) {
				$matched['no_patch'] = [
					'label' => 'Sin patch',
					'color' => 0xef4444, // Rojo
				];
			}
		} else {
			if ( ! wpdn_ticket_has_patch_indicator( $searchable ) ) {
				$matched['no_patch'] = [
					'label' => 'Sin patch',
					'color' => 0xef4444, // Rojo
				];
			}
		}

		return $matched;
	}
}


// =========================================================================
// 5. CARGA DEL HISTORIAL DE TICKETS YA NOTIFICADOS
// =========================================================================
// Leemos sent_tickets.json para recordar qué IDs ya hemos enviado en ejecuciones anteriores.
$sent = [];
if ( file_exists( $state_file ) ) {
	$decoded = json_decode( (string) file_get_contents( $state_file ), true );
	if ( is_array( $decoded ) ) {
		// Convertimos todos los IDs a string ('strval') para que la comparación estricta in_array(..., true) nunca falle por tipos.
		$sent = array_map( 'strval', $decoded );
	}
}


// =========================================================================
// 6. DESCARGA Y PARSEO DEL FEED RSS DE WORDPRESS CORE TRAC
// =========================================================================
echo "Descargando tickets nuevos desde Trac (RSS)...\n";

$response = wp_remote_get(
	$trac_url,
	[
		'timeout' => 15,
		'headers' => [
			'Accept' => 'application/rss+xml, application/xml, text/xml;q=0.9, */*;q=0.8',
		],
	]
);

// Comprobamos si falló la conexión a nivel de red (sin internet, DNS caído, timeout, etc.).
if ( is_wp_error( $response ) ) {
	echo 'Error al conectar con Trac: ' . $response->get_error_message() . "\n";
	return;
}

// Comprobamos que el servidor respondió con código HTTP 200 OK.
$status_code = wp_remote_retrieve_response_code( $response );
if ( 200 !== $status_code ) {
	echo 'Trac devolvió código HTTP inesperado: ' . $status_code . "\n";
	return;
}

$xml_body = wp_remote_retrieve_body( $response );
if ( empty( $xml_body ) ) {
	echo "La respuesta RSS de Trac llegó vacía.\n";
	return;
}

// Activamos el manejo interno de errores de libxml para que un XML mal formado no lance Warnings sueltos en consola,
// y convertimos el texto XML en un objeto navegable SimpleXMLElement.
libxml_use_internal_errors( true );
$rss = simplexml_load_string( $xml_body );
if ( false === $rss || ! isset( $rss->channel->item ) ) {
	echo "No se pudo interpretar el XML del feed RSS de Trac.\n";
	return;
}

echo 'Items recibidos del RSS: ' . count( $rss->channel->item ) . "\n";


// =========================================================================
// 7. EXTRACCIÓN Y FILTRADO INICIAL DE EVENTOS DEL RSS
// =========================================================================
// El timeline RSS mezcla tickets creados, comentarios añadidos y tickets cerrados.
// Aquí filtramos para quedarnos ÚNICAMENTE con los eventos de creación de ticket.
$found      = [];
$closed_ids = [];

foreach ( $rss->channel->item as $item ) {
	// Convertimos cada nodo XML a string limpio y decodificamos entidades HTML (ej. &quot; -> ", &#039; -> ').
	$link     = trim( (string) $item->link );
	$title    = html_entity_decode( trim( (string) $item->title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$raw_desc = html_entity_decode( trim( (string) $item->description ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$pub_date = trim( (string) $item->pubDate );
	$rss_cat  = mb_strtolower( trim( (string) $item->category ) );

	// Extraemos el número del ticket de la URL usando una expresión regular:
	// '#/ticket/(\d+)#' busca '/ticket/' seguido de uno o más dígitos (\d+) y los captura en $matches[1].
	if ( ! preg_match( '#/ticket/(\d+)#', $link, $matches ) ) {
		continue;
	}

	$ticket_id = $matches[1];

	// Si este item del RSS indica que el ticket se cerró, guardamos su ID en $closed_ids.
	// Así, si en el mismo lote aparece también su creación, sabremos que ya está cerrado y lo descartaremos.
	if ( 'closed_ticket' === $rss_cat || preg_match( '/\bclosed\s+by\b/i', $title ) ) {
		$closed_ids[ $ticket_id ] = true;
		continue;
	}

	// Comprobamos si el evento corresponde realmente a la apertura de un ticket nuevo:
	// Trac suele marcarlo con categoría 'newticket', etiqueta 'new defect (bug)' o título '... created by ...'.
	$is_created = ( 'newticket' === $rss_cat )
		|| str_starts_with( $rss_cat, 'new ' )
		|| str_contains( mb_strtolower( $raw_desc ), 'new defect (bug)' )
		|| (bool) preg_match( '/\bcreated\s+by\b/i', $title );

	// Si es un comentario, cambio de versión o subida de parche sobre un ticket antiguo, lo saltamos.
	if ( ! $is_created ) {
		echo "Saltado #{$ticket_id} (no es creación de ticket)\n";
		continue;
	}

	// Limpiamos el título del RSS:
	// De "Ticket #66931 (Resumen del problema) created by autor" extraemos solo "Resumen del problema".
	$clean_summary = $title;
	if ( preg_match( '/^Ticket\s+#\d+\s+\((.+)\)\s+created\s+by\b/i', $title, $title_matches ) ) {
		$clean_summary = $title_matches[1];
	}

	// Almacenamos el ticket candidato indexado por su ID para evitar duplicados dentro del mismo feed.
	$found[ $ticket_id ] = [
		'id'         => $ticket_id,
		'title'      => $clean_summary,
		'url'        => 'https://core.trac.wordpress.org/ticket/' . $ticket_id,
		'raw_html'   => $raw_desc,
		'pub_date'   => $pub_date,
		'rss_cat'    => $rss_cat,
		'is_created' => true,
	];
}


// =========================================================================
// 8. EVALUACIÓN DE REGLAS, VERIFICACIÓN CSV Y ENVÍO A DISCORD
// =========================================================================
$now             = time();
$max_age_seconds = $max_age_minutes * 60;

// El RSS viene ordenado del evento más nuevo al más antiguo.
// Usamos array_reverse( $found, true ) para recorrerlos en orden cronológico (del más antiguo al más reciente).
foreach ( array_reverse( $found, true ) as $ticket ) {
	// Si ya hemos enviado el máximo permitido en esta ronda ($max_per_run = 3), salimos del bucle.
	if ( $sent_count >= $max_per_run ) {
		break;
	}

	// 1er filtro: descartar si se cerró poco después de crearse en el mismo feed.
	if ( isset( $closed_ids[ $ticket['id'] ] ) ) {
		echo "Saltado #{$ticket['id']} (cerrado poco después de crearse)\n";
		continue;
	}

	// 2º filtro: descartar si su ID ya está guardado en sent_tickets.json.
	if ( in_array( (string) $ticket['id'], $sent, true ) ) {
		echo "Saltado #{$ticket['id']} (ya enviado previamente)\n";
		continue;
	}

	// 3er filtro: comprobar la antigüedad del ticket convirtiendo su pubDate a timestamp Unix con strtotime().
	$timestamp = strtotime( $ticket['pub_date'] );
	if ( false === $timestamp || ( $now - $timestamp ) > $max_age_seconds ) {
		echo "Saltado #{$ticket['id']} (creado hace más de {$max_age_minutes} min)\n";
		continue;
	}

	// 4º filtro y enriquecimiento: consultamos la ficha CSV individual en Trac para confirmar
	// que el ticket sigue abierto ('status' !== 'closed') y obtener sus metadatos reales.
	$details = wpdn_fetch_ticket_details( (string) $ticket['id'] );
	if ( is_array( $details ) ) {
		$status_lower = mb_strtolower( trim( $details['status'] ?? '' ) );
		if ( 'closed' === $status_lower ) {
			echo "Saltado #{$ticket['id']} (estado cerrado en Trac)\n";
			continue;
		}

		$ticket['has_full_details'] = true;
		$ticket['summary']          = trim( $details['summary'] ?? $ticket['title'] );
		$ticket['type']             = trim( $details['type'] ?? '' );
		$ticket['component']        = trim( $details['component'] ?? '' );
		$ticket['keywords']         = trim( $details['keywords'] ?? '' );
		$ticket['focuses']          = trim( $details['focuses'] ?? '' );
	}

	// 5º filtro: calculamos qué categorías cumple el ticket y las cruzamos con las activadas en WordPress.
	$matched = wpdn_match_ticket_categories( $ticket, $category_rules );

	if ( ! empty( $enabled_filters ) ) {
		// array_intersect() devuelve las claves que están tanto en tus ajustes como en las categorías detectadas.
		$intersection = array_intersect( $enabled_filters, array_keys( $matched ) );
		if ( empty( $intersection ) ) {
			echo "Saltado #{$ticket['id']} (sin categoría coincidente)\n";
			continue;
		}
		// Conservamos únicamente las categorías que el usuario realmente tiene activadas.
		$active_cats = array_intersect_key( $matched, array_flip( $intersection ) );
	} else {
		$active_cats = $matched;
	}

	if ( empty( $active_cats ) ) {
		continue;
	}

	// Extraemos la primera categoría coincidente para dar color al borde izquierdo del embed,
	// y unimos todas las etiquetas coincidentes separadas por coma (ej. "API, Sin patch").
	$first_cat   = reset( $active_cats );
	$labels      = implode( ', ', array_column( $active_cats, 'label' ) );
	$clean_title = $ticket['summary'] ?? $ticket['title'];

	// Construimos las columnas (fields) de la tarjeta de Discord.
	// mb_substr(..., 0, 256) asegura que nunca superemos el límite de 256 caracteres que impone la API de Discord.
	$fields = [
		[
			'name'   => 'Categoría',
			'value'  => mb_substr( $labels, 0, 256 ),
			'inline' => true,
		],
		[
			'name'   => 'Ticket',
			'value'  => '#' . $ticket['id'],
			'inline' => true,
		],
	];

	// Si el CSV devolvió el tipo de ticket (ej. "defect (bug)" o "enhancement"), lo añadimos como campo.
	if ( ! empty( $ticket['type'] ) ) {
		$fields[] = [
			'name'   => 'Tipo',
			'value'  => mb_substr( $ticket['type'], 0, 256 ),
			'inline' => true,
		];
	}

	// Si el CSV devolvió el componente de WordPress Core (ej. "REST API", "Editor"), lo añadimos también.
	if ( ! empty( $ticket['component'] ) ) {
		$fields[] = [
			'name'   => 'Componente',
			'value'  => mb_substr( $ticket['component'], 0, 256 ),
			'inline' => true,
		];
	}

	// Estructura final del objeto Embed según la documentación oficial de Discord Webhooks.
	$embed = [
		'title'     => mb_substr( "#{$ticket['id']}: {$clean_title}", 0, 256 ),
		'url'       => $ticket['url'],
		'color'     => (int) $first_cat['color'],
		'timestamp' => gmdate( 'c' ), // Fecha actual en formato ISO 8601 UTC (ej. 2026-12-04T18:50:00+00:00)
		'fields'    => $fields,
		'footer'    => [
			'text' => 'Track Notifier',
		],
	];

	// Convertimos el array PHP a cadena JSON y lo enviamos mediante cURL por HTTP POST al webhook de Discord.
	$payload = json_encode( [ 'embeds' => [ $embed ] ] );

	$req = curl_init( $webhook_url );
	curl_setopt_array( $req, [
		CURLOPT_POST           => true, // Petición HTTP POST
		CURLOPT_POSTFIELDS     => $payload, // Cuerpo JSON con el embed
		CURLOPT_RETURNTRANSFER => true, // Devuelve la respuesta en lugar de imprimirla directamente
		CURLOPT_TIMEOUT        => 10, // Tiempo máximo de espera de 10 segundos
		CURLOPT_HTTPHEADER     => [ 'Content-Type: application/json; charset=utf-8' ],
	] );
	curl_exec( $req );
	$status = curl_getinfo( $req, CURLINFO_HTTP_CODE );
	curl_close( $req );

	// Discord devuelve HTTP 204 No Content (o 200 OK) cuando el mensaje se publica correctamente.
	if ( $status >= 200 &&$status < 300 ) {
		// Guardamos el ID inmediatamente en sent_tickets.json por si el script se interrumpe en el siguiente ticket.
		$sent[] = (string)$ticket['id'];
		$sent   = array_values( array_unique($sent ) );
		file_put_contents( $state_file, json_encode($sent, JSON_PRETTY_PRINT ) );

		// Registra el ticket enviado en el CPT 'wpdn_notification' (Historial Discord)
		if ( function_exists( 'wpdn_log_notification' ) ) {
			wpdn_log_notification( [
				'title'   => "#{$ticket['id']}: {$clean_title}",
				'content' => wp_strip_all_tags( $ticket['raw_html'] ?? '' ),
				'source'  => 'WordPress Core Trac',
				'event'   => $labels,
				'url'     => $ticket['url'],
				'status'  => 'Enviado',
			] );
		}

		$sent_count++;
		// Pausa de medio segundo (500.000 microsegundos) para evitar el límite de peticiones por segundo de Discord.
		usleep( 500000 );
		echo "Enviado #{$ticket['id']} ({$labels})\n";
	} else {
		// Registra también el fallo en el historial si Discord devuelve un error HTTP
		if ( function_exists( 'wpdn_log_notification' ) ) {
			wpdn_log_notification( [
				'title'  => "#{$ticket['id']}: {$clean_title}",
				'source' => 'WordPress Core Trac',
				'event'  => $labels,
				'url'    => $ticket['url'],
				'status' => "Error HTTP {$status}",
			] );
		}
		fwrite( STDERR, "Error enviando ticket #{$ticket['id']} a Discord (HTTP {$status}).\n" );
	}
}


// =========================================================================
// 9. GUARDADO FINAL DEL ESTADO
// =========================================================================
// Asegura que el archivo sent_tickets.json quede limpio, formateado y sin duplicados al terminar la ejecución.
file_put_contents( $state_file, json_encode( array_values( array_unique( $sent ) ), JSON_PRETTY_PRINT ) );