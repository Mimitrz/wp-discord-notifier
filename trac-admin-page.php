<?php

if ( ! defined( 'ABSPATH' ) ) {
	$wp_load = dirname( __DIR__, 4 ) . '/wp-load.php';
	if ( file_exists( $wp_load ) ) {
		require_once $wp_load;
	}
}

$enabled_filters = function_exists( 'get_option' )
	? array_values( (array) get_option( 'wpdn_selected_features', [] ) )
	: [];

if ( empty( $enabled_filters ) ) {
	return;
}

add_action( 'admin_menu', function () {
	add_submenu_page(
		'options-general.php',
		'Tickets de Trac',
		'Tickets de Trac',
		'manage_options',
		'wpdn-trac-tickets',
		'wpdn_render_tickets_page'
	);
} );

if ( ! function_exists( 'wpdn_render_tickets_page' ) ) {
	function wpdn_render_tickets_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$available_features = [
			'no_patch' => 'Sin patch',
			'feedback' => 'Necesita feedback',
			'api'      => 'API',
			'html'     => 'HTML',
		];

		$saved_notice = false;

		if (
			isset( $_POST['wpdn_save_preferences'] ) &&
			check_admin_referer( 'wpdn_save_preferences_action', 'wpdn_save_preferences_nonce' )
		) {
			$raw_features      = isset( $_POST['features'] ) && is_array( $_POST['features'] )
				? wp_unslash( $_POST['features'] )
				: [];
			$selected_features = [];

			foreach ( $raw_features as $feat ) {
				$key = sanitize_key( (string) $feat );
				if ( isset( $available_features[ $key ] ) && ! in_array( $key, $selected_features, true ) ) {
					$selected_features[] = $key;
				}
			}

			update_option( 'wpdn_selected_features', $selected_features );
			$saved_notice = true;
		} else {
			$saved             = get_option( 'wpdn_selected_features', [] );
			$selected_features = [];

			if ( is_array( $saved ) ) {
				foreach ( $saved as $feat ) {
					$key = sanitize_key( (string) $feat );
					if ( isset( $available_features[ $key ] ) && ! in_array( $key, $selected_features, true ) ) {
						$selected_features[] = $key;
					}
				}
			}
		}

		echo '<div class="wrap">';
		echo '<h1>Preferencias de notificación de Trac</h1>';
		echo '<p>Marca las categorías de tickets de las que quieres recibir avisos en Discord.</p>';

		if ( $saved_notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Preferencias guardadas.</p></div>';
		}

		echo '<form method="post" style="margin-top: 16px;">';
		wp_nonce_field( 'wpdn_save_preferences_action', 'wpdn_save_preferences_nonce' );
		echo '<fieldset>';

		foreach ( $available_features as $slug => $label ) {
			$checked = in_array( $slug, $selected_features, true ) ? ' checked="checked"' : '';
			echo '<p><label>';
			echo '<input type="checkbox" name="features[]" value="' . esc_attr( $slug ) . '"' . $checked . ' /> ';
			echo esc_html( $label );
			echo '</label></p>';
		}

		echo '</fieldset>';
		echo '<p style="margin-top: 16px;">';
		echo '<button type="submit" name="wpdn_save_preferences" value="1" class="button button-primary">Guardar preferencias</button>';
		echo '</p>';
		echo '</form>';
		echo '</div>';
	}
}