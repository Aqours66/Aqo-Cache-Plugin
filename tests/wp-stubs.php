<?php
/**
 * Plain stand-ins for WordPress functions the tested classes call. Each does as little as possible; a test that
 * depends on a result should give the function a real behaviour. StandinsTest fails when one is missing.
 */

if ( ! function_exists( '__' ) ) {
	function __( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( ...$args ) {
		$add = is_array( $args[0] ) ? $args[0] : array( $args[0] => $args[1] );
		$url = (string) ( is_array( $args[0] ) ? ( isset( $args[1] ) ? $args[1] : '' ) : ( isset( $args[2] ) ? $args[2] : '' ) );
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $add );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'http://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer() {
		return true;
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer() {
		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta() {
		return true;
	}
}

if ( ! function_exists( 'do_action_ref_array' ) ) {
	function do_action_ref_array() {
		
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_sql' ) ) {
	function esc_sql( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'Test site';
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return $GLOBALS['slc_user'] ?? 0;
	}
}


if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id = 0, $key = '' ) {
		return $GLOBALS['slc_meta'][ $id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts() {
		return isset( $GLOBALS['slc_test_posts'] ) ? $GLOBALS['slc_test_posts'] : array();
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta() {
		return '';
	}
}

if ( ! function_exists( 'get_users' ) ) {
	function get_users() {
		return array();
	}
}

if ( ! function_exists( 'has_action' ) ) {
	function has_action() {
		return false;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter() {
		return false;
	}
}

if ( ! function_exists( 'imagecolorallocate' ) ) {
	function imagecolorallocate() {
		return false;
	}
}

if ( ! function_exists( 'imagedestroy' ) ) {
	function imagedestroy() {
		return false;
	}
}

if ( ! function_exists( 'imageellipse' ) ) {
	function imageellipse() {
		return false;
	}
}

if ( ! function_exists( 'imagefilledrectangle' ) ) {
	function imagefilledrectangle() {
		return false;
	}
}

if ( ! function_exists( 'is_404' ) ) {
	function is_404() {
		return false;
	}
}




if ( ! function_exists( 'is_customize_preview' ) ) {
	function is_customize_preview() {
		return false;
	}
}

if ( ! function_exists( 'is_embed' ) ) {
	function is_embed() {
		return false;
	}
}


if ( ! function_exists( 'is_preview' ) ) {
	function is_preview() {
		return false;
	}
}

if ( ! function_exists( 'is_robots' ) ) {
	function is_robots() {
		return false;
	}
}



if ( ! function_exists( 'is_trackback' ) ) {
	function is_trackback() {
		return false;
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return false;
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists() {
		return false;
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() {
		
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	function plugins_url( $path = '' ) {
		return 'http://example.test/wp-content/plugins/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'post_password_required' ) ) {
	function post_password_required() {
		return false;
	}
}

if ( ! function_exists( 'post_type_supports' ) ) {
	function post_type_supports() {
		return false;
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	function remove_action() {
		return true;
	}
}

if ( ! function_exists( 'remove_query_arg' ) ) {
	function remove_query_arg( $keys, $url = '' ) {
		$parts = explode( '?', (string) $url, 2 );
		parse_str( isset( $parts[1] ) ? $parts[1] : '', $query );
		foreach ( (array) $keys as $key ) {
			unset( $query[ $key ] );
		}
		return $parts[0] . ( $query ? '?' . http_build_query( $query ) : '' );
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'http://example.test/wp-json/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $value ) {
		return trim( (string) $value );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
}

if ( ! function_exists( 'status_header' ) ) {
	function status_header() {
		
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $id = 0, $key = '', $value = '' ) {
		$GLOBALS['slc_meta'][ $id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta() {
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete() {
		return true;
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get() {
		return false;
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set() {
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook() {
		return true;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce() {
		return 'test-nonce';
	}
}

if ( ! function_exists( 'wp_delete_attachment' ) ) {
	function wp_delete_attachment() {
		return false;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post() {
		return false;
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die() {
		throw new RuntimeException( 'wp_die() was called' ); // These end the request in WordPress.
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return false;
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script() {
		
	}
}

if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
	function wp_generate_attachment_metadata() {
		return array();
	}
}

if ( ! function_exists( 'wp_html_excerpt' ) ) {
	function wp_html_excerpt( $text, $count, $more = '' ) {
		$text = (string) $text;
		return strlen( $text ) > $count ? substr( $text, 0, $count ) . $more : $text;
	}
}

if ( ! function_exists( 'wp_insert_attachment' ) ) {
	function wp_insert_attachment() {
		return 0;
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post() {
		return 0;
	}
}


if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script() {
		return true;
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail() {
		return true;
	}
}

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 4294967295 ) {
		return random_int( $min, $max );
	}
}

if ( ! function_exists( 'wp_remote_head' ) ) {
	function wp_remote_head( $url, $args = array() ) {
		return wp_remote_get( $url, $args );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		return wp_remote_get( $url, $args );
	}
}

if ( ! function_exists( 'wp_revisions_to_keep' ) ) {
	function wp_revisions_to_keep() {
		return 0;
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect() {
		throw new RuntimeException( 'wp_safe_redirect() was called' ); // These end the request in WordPress.
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		return wp_remote_get( $url, $args );
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event() {
		return true;
	}
}

if ( ! function_exists( 'wp_script_is' ) ) {
	function wp_script_is() {
		return false;
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error() {
		throw new RuntimeException( 'wp_send_json_error() was called' ); // These end the request in WordPress.
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success() {
		throw new RuntimeException( 'wp_send_json_success() was called' ); // These end the request in WordPress.
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quotes = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( (string) $text, $quotes );
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event() {
		return true;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_update_attachment_metadata' ) ) {
	function wp_update_attachment_metadata() {
		return true;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post() {
		return 0;
	}
}

if ( ! function_exists( 'wp_upload_bits' ) ) {
	function wp_upload_bits() {
		return array( 'error' => 'Not available in the unit tests.' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $res, $name ) {
		return is_array( $res ) && isset( $res['headers'][ $name ] ) ? $res['headers'][ $name ] : '';
	}
}
if ( ! function_exists( 'wp_scripts' ) ) {
	function wp_scripts() {
		return (object) array( 'registered' => $GLOBALS['slc_registered_scripts'] ?? array() );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_feed' ) ) {
	function is_feed() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_search' ) ) {
	function is_search() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_singular' ) ) {
	function is_singular() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_checkout' ) ) {
	function is_checkout() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_account_page' ) ) {
	function is_account_page() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_woocommerce' ) ) {
	function is_woocommerce() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_cart' ) ) {
	function is_cart() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_home' ) ) {
	function is_home() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_category' ) ) {
	function is_category() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_tag' ) ) {
	function is_tag() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_author' ) ) {
	function is_author() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'is_date' ) ) {
	function is_date() {
		return ! empty( $GLOBALS['slc_is'][ __FUNCTION__ ] );
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		return $GLOBALS['slc_posts'][ (int) $id ] ?? null;
	}
}
if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $id ) {
		return isset( $GLOBALS['slc_posts'][ (int) $id ] ) ? $GLOBALS['slc_posts'][ (int) $id ]->post_type : false;
	}
}
if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
	function wp_get_post_parent_id( $id ) {
		return isset( $GLOBALS['slc_posts'][ (int) $id ] ) ? (int) $GLOBALS['slc_posts'][ (int) $id ]->post_parent : 0;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		$post = is_object( $post ) ? $post : get_post( $post );
		return $post && ! empty( $post->link ) ? $post->link : false;
	}
}
if ( ! function_exists( 'wp_is_post_revision' ) ) {
	function wp_is_post_revision( $post ) {
		$post = is_object( $post ) ? $post : get_post( $post );
		return $post && 'revision' === $post->post_type;
	}
}
if ( ! function_exists( 'wp_is_post_autosave' ) ) {
	function wp_is_post_autosave( $post ) {
		return false;
	}
}
if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( $type ) {
		return (object) array( 'public' => in_array( $type, array( 'post', 'page', 'product' ), true ) );
	}
}
if ( ! function_exists( 'get_post_type_archive_link' ) ) {
	function get_post_type_archive_link( $type ) {
		return 'product' === $type ? home_url( '/shop/' ) : false;
	}
}
if ( ! function_exists( 'get_object_taxonomies' ) ) {
	function get_object_taxonomies( $type, $output = null ) {
		return 'post' === $type ? array( (object) array( 'name' => 'category', 'public' => true ) ) : array();
	}
}
if ( ! function_exists( 'wp_get_object_terms' ) ) {
	function wp_get_object_terms( $id, $taxonomy ) {
		return array( 'news' );
	}
}
if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term, $taxonomy = null ) {
		return home_url( '/category/' . ( is_string( $term ) ? $term : 'news' ) . '/' );
	}
}
if ( ! function_exists( 'get_author_posts_url' ) ) {
	function get_author_posts_url( $id ) {
		return home_url( '/author/' . (int) $id . '/' );
	}
}
if ( ! function_exists( 'get_year_link' ) ) {
	function get_year_link( $y ) {
		return home_url( "/$y/" );
	}
}
if ( ! function_exists( 'get_month_link' ) ) {
	function get_month_link( $y, $m ) {
		return home_url( sprintf( '/%d/%02d/', $y, $m ) );
	}
}
if ( ! function_exists( 'get_day_link' ) ) {
	function get_day_link( $y, $m, $d ) {
		return home_url( sprintf( '/%d/%02d/%02d/', $y, $m, $d ) );
	}
}
if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( $hook = null ) {
		return false;
	}
}
if ( ! function_exists( 'wp_dequeue_script' ) ) {
	function wp_dequeue_script( $handle ) {
		$GLOBALS['slc_dequeued']['script'][] = $handle;
	}
}
if ( ! function_exists( 'wp_dequeue_style' ) ) {
	function wp_dequeue_style( $handle ) {
		$GLOBALS['slc_dequeued']['style'][] = $handle;
	}
}
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['slc_requests'][] = array( 'url' => $url ) + $args;
		$next = ! empty( $GLOBALS['slc_replies'] ) ? array_shift( $GLOBALS['slc_replies'] ) : array( 200, array( 'success' => true ) );
		return array( 'response' => array( 'code' => $next[0] ), 'body' => json_encode( $next[1] ) );
	}
}
if ( ! function_exists( 'get_comment' ) ) {
	function get_comment( $id ) {
		return null;
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return 1 === (int) $number ? $single : $plural;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'delete_post_meta_by_key' ) ) {
	function delete_post_meta_by_key( $key ) {
		return true;
	}
}
if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( $id ) {
		return false;
	}
}
if ( ! function_exists( 'get_edit_post_link' ) ) {
	function get_edit_post_link( $id = 0, $context = 'display' ) {
		return '';
	}
}
if ( ! function_exists( 'get_post_mime_type' ) ) {
	function get_post_mime_type( $id = 0 ) {
		return false;
	}
}
if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $id = 0 ) {
		return '';
	}
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $data ) {
		return $data;
	}
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}
if ( ! function_exists( 'wp_basename' ) ) {
	function wp_basename( $path, $suffix = '' ) {
		return basename( $path, $suffix );
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
		return false;
	}
}
if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( $id = 0 ) {
		return false;
	}
}
if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id = 0 ) {
		return false;
	}
}
if ( ! function_exists( 'checked' ) ) {
	function checked() {
		return '';
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field() {}
}
if ( ! function_exists( 'wp_styles' ) ) {
	function wp_styles() {
		return (object) array( 'done' => array(), 'registered' => array() );
	}
}
if ( ! function_exists( 'wp_scripts' ) ) {
	function wp_scripts() {
		return (object) array( 'done' => array(), 'registered' => array() );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term() {
		return null;
	}
}
if ( ! function_exists( 'post_type_exists' ) ) {
	function post_type_exists() {
		return false;
	}
}
if ( ! function_exists( 'add_meta_box' ) ) {
	function add_meta_box() {}
}
if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $id = 0, $key = '' ) {
		unset( $GLOBALS['slc_meta'][ $id ][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $id = 0 ) {
		return isset( $GLOBALS['slc_posts'][ (int) $id ] ) ? $GLOBALS['slc_posts'][ (int) $id ]->post_status : false;
	}
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types() {
		return array( 'post' => 'post', 'page' => 'page' );
	}
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id() {
		return 0;
	}
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route() {
		return true;
	}
}
if ( ! function_exists( 'wp_cache_flush' ) ) {
	function wp_cache_flush() {
		return true;
	}
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce = '' ) {
		return 'test-nonce' === $nonce;
	}
}
