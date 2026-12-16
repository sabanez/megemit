<?php

// Oculta el header de Basel en la página con slug "wiederkehrende-infektionen"
if ( ! function_exists( 'basel_needs_header' ) ) {
	function basel_needs_header() {
		if ( is_page( 'wiederkehrende-infektionen' ) ) {
			return false;
		}
		return ( ! basel_maintenance_page() );
	}
}

if (!function_exists('write_log')) {

    function write_log($log) {
        if (true === WP_DEBUG) {
            if (is_array($log) || is_object($log)) {
                error_log(print_r($log, true));
            } else {
                error_log($log);
            }
        }
    }

}

/*
// Automatische übernahme des Forum-Namen aus dem SWPM-Formular in den Display-Namen der User-Datenbank
add_action('swpm_front_end_profile_edited_fb', 'cncl_after_edit_callback');
function cncl_after_edit_callback ($member_info)
{
	write_log('************************************************************************+');
	write_log($member_info);
	$_url = "https://solve.mgm.concloo.net/editmgm&memberid=".$member_info["member_id"]."&accountstate=".$member_info["account_state"];
	$_buffer = implode('', file($_url));
	global $wpdb;
	$prefix = $wpdb->prefix;
	$fbcf = $prefix . 'swpm_form_builder_fields';
	$cf	= $wpdb-> get_row("SELECT * FROM ".$prefix."swpm_form_builder_fields WHERE field_name LIKE 'Forum-Name'");
	$fid = $cf->field_id;
	$cfs = $wpdb->get_results("SELECT * FROM ".$prefix."swpm_form_builder_custom WHERE field_id = ".$cf->field_id);
	foreach ($cfs as $post) {
		$member = $wpdb->get_row("SELECT * FROM ".$prefix."swpm_members_tbl WHERE member_id = ".$post->user_id);
		$user = $wpdb->get_row("SELECT * FROM ".$prefix."users WHERE user_login LIKE '".$member->user_name."'");
		$user_data = wp_update_user( array( 'ID' => $user->ID, 'display_name' => $post->value ) );
	};
}
*/

// Helper: ID dinámico de la página de enforcement (evita hardcodear ID que cambia entre entornos)
function mgmit_hs_forced_page_id() {
    static $pid = null;
    if ($pid === null) {
        $page = get_page_by_path('registrierungsdetails');
        $pid  = $page ? $page->ID : 21568;
    }
    return $pid;
}

// Helper: obtiene user_id pendiente. Prioridad: cookie → rtoken URL → sesión PHP
function mgmit_hs_get_pending_user_id() {
    // 1. Cookie + transient
    $token = isset($_COOKIE['mgmit_hs_reg_token']) ? sanitize_text_field($_COOKIE['mgmit_hs_reg_token']) : '';
    if ($token) {
        $uid = get_transient('mgmit_hs_reg_' . $token);
        if ($uid) return absint($uid);
    }

    // 2. rtoken en URL + transient
    $token = isset($_GET['rtoken']) ? sanitize_text_field($_GET['rtoken']) : '';
    if ($token) {
        $uid = get_transient('mgmit_hs_reg_' . $token);
        if ($uid) return absint($uid);
    }

    // 3. Sesión PHP como último recurso
    if (!session_id()) { session_start(); }
    return isset($_SESSION['mgmit_hs_user_id']) ? absint($_SESSION['mgmit_hs_user_id']) : 0;
}

// 1. Marcar usuario tras registro
add_action('user_register', 'mgmit_after_registration_mark_user', 5, 1);
function mgmit_after_registration_mark_user($user_id) {
    update_user_meta($user_id, 'mgmit_hs_details_pending', '1');

    // Token para identificación sin login
    $token = wp_generate_password(32, false);
    set_transient('mgmit_hs_reg_' . $token, $user_id, HOUR_IN_SECONDS);
    update_user_meta($user_id, 'mgmit_hs_reg_token', $token);

    // WP option para pasar el token al filtro SWPM en el mismo request
    update_option('mgmit_hs_current_reg', array('uid' => $user_id, 'token' => $token, 'ts' => time()), false);

    // Sesión PHP como respaldo para hs_finish
    if (!session_id()) { session_start(); }
    $_SESSION['mgmit_hs_user_id'] = $user_id;
    $_SESSION['mgmit_hs_pending']  = 1;
}

// 2. SWPM redirige a /registrierungsdetails/?enforced=1&rtoken=XXX tras el registro
add_filter('swpm_after_registration_redirect_url', 'mgmit_append_reg_token_to_redirect');
function mgmit_append_reg_token_to_redirect($url) {
    $reg = get_option('mgmit_hs_current_reg');
    if (empty($reg['token']) || empty($reg['uid'])) return $url;
    if ((time() - intval($reg['ts'])) > 300) return $url; // caduca tras 5 min

    return add_query_arg(
        array('enforced' => '1', 'rtoken' => $reg['token']),
        get_permalink(mgmit_hs_forced_page_id())
    );
}

// 3. Gestión de redirecciones de enforcement
add_action('template_redirect', 'mgmit_enforce_hs_form_completion', 1);
function mgmit_enforce_hs_form_completion() {
    if (is_admin() || strstr($_SERVER['REQUEST_URI'], 'action=logout')) return;
    if (is_user_logged_in()) return;

    $forced_page_id = mgmit_hs_forced_page_id();

    // En la página de enforcement: establecer cookie desde rtoken para peticiones posteriores
    if (is_page($forced_page_id) || is_page('registrierungsdetails')) {
        if (!empty($_GET['rtoken'])) {
            $token = sanitize_text_field($_GET['rtoken']);
            if (get_transient('mgmit_hs_reg_' . $token)) {
                setcookie('mgmit_hs_reg_token', $token, time() + HOUR_IN_SECONDS, '/', '', false, false);
                $_COOKIE['mgmit_hs_reg_token'] = $token;
            }
        }
        return;
    }

    // En cualquier otra página: redirigir si hay registro pendiente activo
    $user_id = mgmit_hs_get_pending_user_id();
    if ($user_id > 0 && get_user_meta($user_id, 'mgmit_hs_details_pending', true) === '1') {
        $token = get_user_meta($user_id, 'mgmit_hs_reg_token', true);
        wp_redirect(add_query_arg(
            array('enforced' => '1', 'rtoken' => $token),
            get_permalink($forced_page_id)
        ));
        exit;
    }
}

// 4. Auto-login y limpieza al volver de HubSpot con ?hs_finish=1
add_action('init', 'mgmit_clear_hs_pending_status');
function mgmit_clear_hs_pending_status() {
    if (!isset($_GET['hs_finish']) && !isset($_GET['hs_test'])) return;

    // Legacy: usuario ya logueado vía cookie WP
    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        write_log('[MGMIT_HS] hs_finish (WP logueado): ' . $user->user_login);
        update_user_meta($user->ID, 'mgmit_hs_details_pending', '0');
        delete_user_meta($user->ID, 'mgmit_hs_legacy_pending');
        wp_redirect(home_url('/fachkreisbereich-mitglied/'));
        exit;
    }

    // Legacy: autenticado solo vía SWPM
    if (class_exists('SwpmAuth') && class_exists('SwpmMemberUtils')) {
        $swpm_auth = SwpmAuth::get_instance();
        if ($swpm_auth->is_logged_in()) {
            $member_id = $swpm_auth->get('member_id');
            $wp_user   = SwpmMemberUtils::get_wp_user_from_swpm_user_id($member_id);
            if ($wp_user && get_user_meta($wp_user->ID, 'mgmit_hs_legacy_pending', true) === '1') {
                write_log('[MGMIT_HS] hs_finish (SWPM fallback): member_id=' . $member_id);
                update_user_meta($wp_user->ID, 'mgmit_hs_details_pending', '0');
                delete_user_meta($wp_user->ID, 'mgmit_hs_legacy_pending');
                wp_redirect(home_url('/fachkreisbereich-mitglied/'));
                exit;
            }
        }
    }

    // Nuevo registro: identificar usuario (cookie → rtoken URL → sesión)
    $user_id = mgmit_hs_get_pending_user_id();
    write_log('[MGMIT_HS] hs_finish activado. user_id: ' . $user_id);

    $user = $user_id > 0 ? get_userdata($user_id) : null;

    if ($user) {
        write_log('[MGMIT_HS] Usuario: ' . $user->user_login . ' (ID: ' . $user->ID . ')');
        update_user_meta($user->ID, 'mgmit_hs_details_pending', '0');
        delete_user_meta($user->ID, 'mgmit_hs_legacy_pending');

        if (class_exists('SwpmAuth')) {
            $swpm_auth = SwpmAuth::get_instance();
            $swpm_auth->login_to_swpm_using_wp_user($user);
            write_log('[MGMIT_HS] SWPM login para: ' . $user->user_login);
        }

        wp_set_current_user($user->ID, $user->user_login);
        wp_set_auth_cookie($user->ID, true);
        write_log('[MGMIT_HS] wp_set_auth_cookie para user ID: ' . $user->ID);
    } else {
        write_log('[MGMIT_HS] ERROR: No se encontro usuario.');
    }

    // Limpiar
    $token = isset($_COOKIE['mgmit_hs_reg_token']) ? sanitize_text_field($_COOKIE['mgmit_hs_reg_token']) : '';
    if (!$token) { $token = isset($_GET['rtoken']) ? sanitize_text_field($_GET['rtoken']) : ''; }
    if ($token) { delete_transient('mgmit_hs_reg_' . $token); }

    setcookie('mgmit_hs_reg_token', '', time() - 3600, '/');
    delete_option('mgmit_hs_current_reg');

    if (!session_id()) { session_start(); }
    unset($_SESSION['mgmit_hs_user_id'], $_SESSION['mgmit_hs_pending']);

    wp_redirect(home_url('/fachkreisbereich-mitglied/'));
    exit;
}

// 4. Redirección suave post-login para usuarios legacy con formulario pendiente
// WP native login (wp-login.php)
add_filter('login_redirect', 'mgmit_legacy_login_redirect', 10, 3);
function mgmit_legacy_login_redirect($redirect_to, $requested_redirect_to, $user) {
    if (is_wp_error($user)) return $redirect_to;
    if (get_user_meta($user->ID, 'mgmit_hs_legacy_pending', true) === '1') {
        return get_permalink(21568) . '?legacy=1';
    }
    return $redirect_to;
}

// SWPM frontend login — prioridad 1 para ejecutar antes del addon ALR (prioridad 10)
add_action('swpm_after_login', 'mgmit_legacy_swpm_after_login', 1);
function mgmit_legacy_swpm_after_login() {
    $user = wp_get_current_user();
    if ($user && $user->ID && get_user_meta($user->ID, 'mgmit_hs_legacy_pending', true) === '1') {
        wp_redirect(get_permalink(21568) . '?legacy=1');
        exit;
    }
}

// --- FIN SISTEMA DE ONBOARDING ---



// Change the default "from name"
function wp_email_set_from_name( $from_name ) {
    if ( 'WordPress' === $from_name ) {
        return 'MeGeMIT';
    }
 
    return $from_name;
}
add_filter( 'wp_mail_from_name', 'wp_email_set_from_name' );
// Change the default "from email"
function wp_email_set_from_email( $from_email ) {
    if ( false !== strpos( $from_email, 'wordpress@' ) ) {
        return 'info@megemit.org';
    }
 
    return $from_email;
}
add_filter( 'wp_mail_from', 'wp_email_set_from_email' );


function add_query_vars_filter( $vars ){
  $vars[] = "termin";
  return $vars;
}
add_filter( 'query_vars', 'add_query_vars_filter' );

// Concloo Service-Plattform Shortcode: [concloo]
function concloo_function(){
        global $current_user;
	wp_get_current_user();
	date_default_timezone_set("Europe/Berlin");
	$timestamp = time();
//	$key = $current_user->user_login.'concloo'.date("dmYH",$timestamp);
	$key = hash('sha256',strtolower($current_user->user_login).'concloo'.date("dmYH",$timestamp));
	$termin = '';
	if ( get_query_var('termin') ) {
		$termin = '&termin='.get_query_var('termin');
	}
	$Ausgabe = '<iframe id="superFrame" src="https://service.mgm.concloo.net/'.$key.'&user='.$current_user->user_login.'&ts='.$timestamp.$termin.'" style="width: 100%; border: none;" scrolling="no" height="100"></iframe>
<script type="text/javascript">
  window.addEventListener(\'message\', function(e) {
//    var eventName = e.data[0];
    switch(e.data[0]) {
      case \'setIframeHeight\':
        document.getElementById(\'superFrame\').height = e.data[1];
        break;
      case \'setcnclIframeHeight\':
        document.getElementById(\'superHint\').height = e.data[1];
        break;
    }
  }, false);
</script>';
                return $Ausgabe;
}
add_shortcode('concloo', 'concloo_function' );

// HelpMI Terminbuchung Shortcode: [helpmi] (sustituye a [concloo], mismo comportamiento)
function helpmi_function(){
        global $current_user;
	wp_get_current_user();
	date_default_timezone_set("Europe/Berlin");
	$timestamp = time();
	$sig = hash_hmac('sha256', $current_user->user_login.'|'.$timestamp, MGMIT_HELPMI_SHARED_SECRET);
	$termin = '';
	if ( get_query_var('termin') ) {
		$termin = '&termin='.get_query_var('termin');
	}
	$Ausgabe = '<iframe id="superFrame" src="'.MGMIT_HELPMI_URL.'/de/buchen?user='.urlencode($current_user->user_login).'&ts='.$timestamp.'&sig='.$sig.$termin.'" style="width: 100%; border: none;min-height:300px; height:100%;" scrolling="no" ></iframe>
<script type="text/javascript">
  window.addEventListener(\'message\', function(e) {
    if (!Array.isArray(e.data)) return;
    switch(e.data[0]) {
      case \'setIframeHeight\':
        document.getElementById(\'superFrame\').style.height = e.data[1] + \'px\';
        break;
    }
  }, false);
</script>';
                return $Ausgabe;
}
add_shortcode('helpmi', 'helpmi_function' );

// Concloo Service-Plattform Shortcode: [cncl]
function cncl_function(){
        global $current_user;
	wp_get_current_user();
	date_default_timezone_set("Europe/Berlin");
	$timestamp = time();

	$Ausgabe = '<iframe id="superHint" src="https://service.mgm.concloo.net/hint&user='.$current_user->user_login.'&ts='.$timestamp.'" style="width: 100%; border: none;" scrolling="no" height="201"></iframe>';
                return $Ausgabe;
}
add_shortcode('cncl', 'cncl_function' );

// Concloo Spezialistensuche Shortcode: [cnclspecial]
function cncl_special_function(){
	date_default_timezone_set("Europe/Berlin");
	$timestamp = time();
	$Ausgabe = '<iframe id="superFrame" src="https://service.mgmsolve.concloo.net/special&&ts='.$timestamp.'" style="width: 100%; border: none;" scrolling="no" height="201"></iframe>';
                return $Ausgabe;
}
add_shortcode('cnclspecial', 'cncl_special_function' );


function add_custom_role( $bbp_roles ) {
$bbp_roles['my_custom_role1'] = array(
'name' => 'Profesional',
'capabilities' => bbp_get_caps_for_role( bbp_get_participant_role() ) // the same capabilities as participants
);
$bbp_roles['my_custom_role2'] = array(
'name' => 'Socio',
'capabilities' => bbp_get_caps_for_role( bbp_get_participant_role() ) // the same capabilities as participants
);

/*
$bbp_roles['my_custom_role3'] = array(
'name' => 'name 3',
'capabilities' => bbp_get_caps_for_role( bbp_get_keymaster_role() ) // the same capabilities as keymaster
); */
return $bbp_roles;
}
add_filter( 'bbp_get_dynamic_roles', 'add_custom_role', 1 );

function basel_child_enqueue_styles() {
	$version = basel_get_theme_info( 'Version' );
	if( basel_get_opt( 'minified_css' ) ) {
		wp_enqueue_style( 'basel-style', get_template_directory_uri() . '/style.min.css', array('bootstrap'), $version );
	} else {
		wp_enqueue_style( 'basel-style', get_template_directory_uri() . '/style.css', array('bootstrap'), $version );
	}
    wp_enqueue_style( 'child-style', get_stylesheet_directory_uri() . '/style.css', array('bootstrap'), $version );
    // WP Bakery lädt auch Font Awesome, braucht sie nicht zweimal
    wp_dequeue_style( 'font-awesome' );
    wp_deregister_style( 'font-awesome' );
}
add_action( 'wp_enqueue_scripts', 'basel_child_enqueue_styles', 100000 );

function custom_thumb_size() {
    $size = array( 100, 100 );
    return $size;
}
add_filter( 'wpsl_thumb_size', 'custom_thumb_size' );

// Enqueue Google Fonts, instead of adding manually to header.php
function bg_load_google_fonts() {
	wp_enqueue_style( 'google-fonts', '//fonts.googleapis.com/css?family=Mr+Dafoe', array() );
}
add_action( 'wp_enqueue_scripts', 'bg_load_google_fonts' );

/**
 * ------------------------------------------------------------------------------------------------
 * Personalización Listado de terapeutas
 * ------------------------------------------------------------------------------------------------
 */
add_filter( 'wpsl_meta_box_fields', 'custom_meta_box_fields' );

function custom_meta_box_fields( $meta_fields ) {
    
    $meta_fields[__( 'Others', 'wpsl' )] = array(
        'specialty' => array(
            'label' => __( 'Specialty', 'wpsl' )
        )
    );

    return $meta_fields;
}

add_filter( 'wpsl_frontend_meta_fields', 'custom_frontend_meta_fields' );

function custom_frontend_meta_fields( $store_fields ) {

    $store_fields['wpsl_specialty'] = array( 
        'name' => 'specialty',
        'type' => 'text'
    );

    return $store_fields;
}
add_filter( 'wpsl_listing_template', 'custom_listing_template' );

function custom_listing_template() {

    global $wpsl_settings;

    $listing_template = '<li data-store-id="<%= id %>">' . "\r\n";
    $listing_template .= "\t\t" . '<div>' . "\r\n";
    $listing_template .= "\t\t\t" . '<p><%= thumb %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . wpsl_store_header_template( 'listing' ) . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span class="wpsl-street"><%= address %></span>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<% if ( address2 ) { %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span class="wpsl-street"><%= address2 %></span>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<% } %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span>' . wpsl_address_format_placeholders() . '</span>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span class="wpsl-country"><%= country %></span>' . "\r\n";
    $listing_template .= "\t\t\t" . '</p>' . "\r\n";
    
    // Check if the 'specialty' contains data before including it.
    $listing_template .= "\t\t\t" . '<% if ( specialty ) { %>' . "\r\n";
    $listing_template .= "\t\t\t" . '<p style="color: #f39910;"><%= specialty %></p>' . "\r\n";
    $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
    
    if ( $wpsl_settings['show_contact_details'] ) {
        $listing_template .= "\t\t\t" . '<p class="wpsl-contact-details">' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( phone ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'phone_label', __( 'Phone', 'wpsl' ) ) ) . '</strong>: <%= formatPhoneNumber( phone ) %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( fax ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'fax_label', __( 'Fax', 'wpsl' ) ) ) . '</strong>: <%= fax %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( email ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'email_label', __( 'Email', 'wpsl' ) ) ) . '</strong>: <%= email %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '</p>' . "\r\n";
    }

    $listing_template .= "\t\t\t" . wpsl_more_info_template() . "\r\n"; // Check if we need to show the 'More Info' link and info
    $listing_template .= "\t\t" . '</div>' . "\r\n";

    // Check if we need to show the distance.
    if ( !$wpsl_settings['hide_distance'] ) {
        $listing_template .= "\t\t" . '<%= distance %> ' . esc_html( $wpsl_settings['distance_unit'] ) . '' . "\r\n";
    }
 
    $listing_template .= "\t\t" . '<%= createDirectionUrl() %>' . "\r\n"; 
    $listing_template .= "\t" . '</li>' . "\r\n"; 

    return $listing_template;
}


// 1.4.2020 | Basel Theme scheint jetzt die FORM Tag im theme meta blocks zu entfernen,
// also läuft die Suchfunktion im Header direkt im functions.php
if( ! function_exists( 'basel_header_block_widget_area' ) ) {
	function basel_header_block_widget_area() { 
		$cart_count = WC()->cart->get_cart_contents_count();
    ?>
		<div class="widgetarea-head">
			<div class="cncl_cart-contents">
				<a class="cart-contents" href="<?php echo wc_get_cart_url(); ?>" title="<?php _e( 'Warenkorb ansehen' ); ?>">
                    <i class="fa fa-shopping-cart"></i>
                    <?php if ( $cart_count > 0 ) : ?>
                    <span class="cart-contents-count"><?php echo $cart_count; ?></span>
                    <?php endif; ?>
                </a>
			</div>
            <div style="float: right;">
                <div class="search-button basel-search-full-screen mobile-search-icon">
                    <a href="#"><i class="fa fa-search"></i></a>
                    <div class="basel-search-wrapper">
                        <div class="basel-search-inner">
                            <span class="basel-close-search">Schließen</span>
                            <form role="search" method="get" id="searchform" class="searchform " action="https://www.megemit.org/">
                                <div>
                                    <label class="screen-reader-text">Suche:</label>
                                    <input type="text" class="search-field" placeholder="Suche…" value="" name="s" id="s">
                                    <input type="hidden" name="post_type" id="post_type" value="post,page">
                                    <button type="submit" id="searchsubmit" value="Buscar">Suche</button>
                                </div>
                            </form>
                            <div class="search-results-wrapper">
                                <div class="basel-search-results"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
			
			<?php
				global $current_user;
//				if ($current_user->user_level == 0)
				if ($current_user->ID > 0)
				{
//					echo $current_user->ID;
					
			echo '<div style="float: right;">
                <h4 style="padding: 6px 0px; margin: 1px 10px 1px 0px; width: auto; text-align: center;"><a class="aep" style="font-weight: 400; color: #ffffff;" href="/profil-bearbeiten/"><i class="fa fa-user-md"></i></a></h4>
            </div>';
			
				}
					
			?>
            <div style="float: right;">
                <h4 style="padding: 6px 0px; margin: 1px 10px 1px 10px; width: 180px; text-align: center;"><a class="aep" style="font-weight: 400; color: #ffffff;" href="/fachkreisbereich/"><i class="fa fa-user-md"></i> Fachkreisbereich</a></h4>
            </div>
            <div style="float: right" class="idiomas">
                <a target="_blank" href="https://www.micro-immunotherapy.com/">EN</a> <a target="_blank" href="https://www.aemi.es/">ES</a> <a target="_blank" href="https://www.microimmuno.fr/">FR</a>
            </div>
		</div>
	<?php }
}

// Basel Theme Cookie Banner entfernen
function basel_cookies_popup() {
    // Nichts
}
add_action( 'basel_after_footer', 'basel_cookies_popup', 300 );

// Die normale Mitgliedsseite weiterleiten, falls Besucher eingeloggt ist
function add_login_check() {
    if ( is_user_logged_in() && is_page( 2534 ) ) {
        wp_redirect( get_permalink( 5665 ) );
        exit;
    }
}
add_action('wp', 'add_login_check');
#WP Store Locator Settings
add_filter( 'wpsl_geocode_components', 'custom_geocode_components' );

function custom_geocode_components( $geocode_components ) {

    if ( is_page( 'store-locations-austria' ) ) {
        $geocode_components['country'] = 'at';
    } else if ( is_page( 'store-locations-germany') ) {
        $geocode_components['country'] = 'de';
    }

    return $geocode_components;
}	

#Arreglar desactivación de All-in-One Event Calendar Extended Views
if ( !is_plugin_active( 'all-in-one-event-calendar-extended-views/all-in-one-event-calendar-extended-views.php' ) ) {
	activate_plugin('all-in-one-event-calendar-extended-views/all-in-one-event-calendar-extended-views.php');
}	

// Text vor und nach den Produkten der Online-Akademie
function cncl_content_above() {
    if (is_product_category('online')) { 
        echo '<div class="custom-content-above">';
		echo '<a href="/online-akademie/" class="cncl_wiederholer">Mehr über die Online-Akademie</a><br /><br />';
//        echo '<a href="/produktkategorie/wiederholer/" class="cncl_wiederholer">Ich möchte einen Kurs wiederholen*</a><br /><br />';
        echo '</div>';
    }
}
add_action('woocommerce_before_main_content', 'cncl_content_above', 5);

function cncl_content_below() {
    if (is_product_category('online')) { 
        echo '<div class="custom-content-below">';
		echo '<a href="/produktkategorie/wiederholer/" class="cncl_wiederholer">Ich möchte einen Kurs wiederholen*</a><br /><br />';
        echo '<p style="font-size:0.9em;">*Wenn Sie bereits einen Kurs online oder präsenziell abgelegt haben, können Sie diesen gegen einen kleinen Aufpreis in der interaktiven Online-Akademie wiederholen. Sollte Ihnen noch ein Kursteil fehlen, müssten Sie diesen gesondert zum regulären Tarif kaufen. Wenn Sie das A1 oder A2 online oder präsenziell abgelegt haben, können Sie den reduzierten Preis des Aufbaukurs der Online-Akademie in Anspruch nehmen. Wenn Sie weitere Fragen haben, wenden Sie sich bitte an: <a href="mailto:akademie@megemit.org">akademie@megemit.org</a></p>';
        echo '</div>';
    }
}
add_action('woocommerce_after_main_content', 'cncl_content_below', 5);

// Hinzufügen eines benutzerdefinierten Feldes im Produkt-Bearbeitungsbildschirm
add_action('woocommerce_product_options_general_product_data', 'add_custom_date_field');
function add_custom_date_field() {
    global $post;
    woocommerce_wp_checkbox(array(
        'id'          => '_mgmit_outside_fachkreis',
        'label'       => __('Außerhalb des Fachkreisbereichs', 'woocommerce'),
        'description' => __('Dieses Produkt kann ohne Registrierung im Fachkreisbereich bestellt werden.', 'woocommerce'),
        'value'       => get_post_meta($post->ID, '_mgmit_outside_fachkreis', true),
    ));
    woocommerce_wp_text_input(
        array(
            'id' => 'veranstaltungsdatum',
            'label' => __('Veranstaltungsdatum', 'woocommerce'),
            'type' => 'date',
            'desc_tip' => 'true',
            'description' => __('Datum der Veranstaltung eingeben.', 'woocommerce')
        )
    );
	woocommerce_wp_text_input(
        array(
            'id' => 'veranstaltungsort',
            'label' => __('Veranstaltungsort', 'woocommerce'),
            'placeholder' => 'Veranstaltungsort',
            'desc_tip' => 'true',
            'description' => __('Hier Veranstaltungsort eingeben.', 'woocommerce'),
            'type' => 'text'
        )
    );
}

// Speichern des benutzerdefinierten Feldes
add_action('woocommerce_process_product_meta', 'save_custom_date_field');
function save_custom_date_field($post_id) {
    $date = $_POST['veranstaltungsdatum'];
    if (!empty($date)) {
        update_post_meta($post_id, 'veranstaltungsdatum', esc_attr($date));
    }
	$veranstaltungsort = isset($_POST['veranstaltungsort']) ? sanitize_text_field($_POST['veranstaltungsort']) : '';

    update_post_meta($post_id, 'veranstaltungsort', $veranstaltungsort);

    $outside = isset($_POST['_mgmit_outside_fachkreis']) ? 'yes' : 'no';
    update_post_meta($post_id, '_mgmit_outside_fachkreis', $outside);
}


// Hinzufügen des Datums zur Produktliste
//add_action('woocommerce_shop_loop_item_title', 'show_event_date_in_product_list', 15);
add_action('woocommerce_before_shop_loop_item_title', 'show_event_date_in_product_list', 15);
function show_event_date_in_product_list() {
    global $product;
    $event_date = get_post_meta($product->get_id(), 'veranstaltungsdatum', true);
	$event_ort = get_post_meta($product->get_id(), 'veranstaltungsort', true);
    if (!empty($event_date)) {
		$dateTime = new DateTime($event_date);
		$formatter = new IntlDateFormatter(
	    'de_DE',
	    IntlDateFormatter::LONG,
	    IntlDateFormatter::NONE
		);

		$formattedDate = $formatter->format($dateTime);
		echo '<p class="event-date">' . esc_html($event_ort) . ': ' . esc_html($formattedDate) . '</p>';
    }
}

function cncl_display_event_date() {
    global $product;
    if (has_term('cncl-praesenziell', 'product_cat', $product->get_id())) {
        $event_date = get_post_meta($product->get_id(), 'veranstaltungsdatum', true);
        $dateTime = new DateTime($event_date);
        if ($event_date) {
			$dateTime = new DateTime($event_date);
			$formatter = new IntlDateFormatter('de_DE', IntlDateFormatter::LONG, IntlDateFormatter::NONE);
			$formattedDate = $formatter->format($dateTime);
            echo '<p class="event-date">Veranstaltungsdatum: ' . esc_html($formattedDate) . '</p>';
        }
    }
}

// Haken, um das Datum nach dem Produkt-Titel anzuzeigen
add_action('woocommerce_single_product_summary', 'cncl_display_event_date', 6);

// Hinzufügen einer benutzerdefinierten Sortieroption für das Veranstaltungsdatum
add_filter('woocommerce_get_catalog_ordering_args', 'custom_woocommerce_get_catalog_ordering_args');
function custom_woocommerce_get_catalog_ordering_args($args) {
    if (isset($_GET['orderby']) && 'event_date' === $_GET['orderby']) {
        $args['orderby'] = 'meta_value';
        $args['order'] = 'asc';
        $args['meta_key'] = 'veranstaltungsdatum';
    }
    return $args;
}

// Hinzufügen der Sortieroption zur Dropdown-Liste der Sortierung
add_filter('woocommerce_default_catalog_orderby_options', 'custom_woocommerce_catalog_orderby');
add_filter('woocommerce_catalog_orderby', 'custom_woocommerce_catalog_orderby');
function custom_woocommerce_catalog_orderby($sortby) {
    $sortby['event_date'] = __('nach Veranstaltungsdatum', 'woocommerce');
    return $sortby;
}

// Füge eine benutzerdefinierte CSS-Klasse zu Produkten einer bestimmten Kategorie hinzu
/* function add_custom_css_class_to_product_group($classes, $class, $post_id) {
    if ('product' == get_post_type($post_id)) {
        $terms = get_the_terms($post_id, 'product_cat');
        if ($terms && !is_wp_error($terms)) {
            foreach ($terms as $term) {
                // Überprüfe den Slug oder die ID der Kategorie und füge die Klasse hinzu
                if ($term->slug == 'praesenziell' || $term->term_id == 932) {
                    $classes[] = 'cncl_event';
                    break;
                }
            }
        }
    }
    return $classes;
}
add_filter('post_class', 'add_custom_css_class_to_product_group', 10, 3);
*/

/*function custom_add_to_wishlist_text($text) {
    return str_replace('Add to wishlist', 'Zu meiner Wunschliste hinzufügen', $text);
}
add_filter('the_content', 'custom_add_to_wishlist_text');*/


// Entfernt den Standardpreis-Hook
remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_price', 10);

// Fügt den Preis unter der Kurzbeschreibung ein
add_action('woocommerce_single_product_summary', 'woocommerce_template_single_price', 25);

function my_custom_cart_icon() {
    ?>
    <a class="cart-contents" href="<?php echo wc_get_cart_url(); ?>" title="<?php _e( 'View your shopping cart' ); ?>">
        <i class="fa fa-shopping-cart"></i>
        <span class="cart-contents-count"><?php echo WC()->cart->get_cart_contents_count(); ?></span>
    </a>
    <?php
}

function add_cart_icon_to_header() {
    add_action( 'wp_head', 'my_custom_cart_icon' );
}
add_action( 'init', 'add_cart_icon_to_header' );

add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );

// Zustimmung zum Newsletter an der Kasse hinzufügen
add_action('woocommerce_review_order_before_submit', 'cncl_add_newsletter_checkbox', 10);
function cncl_add_newsletter_checkbox() {
    woocommerce_form_field('newsletter_optin', array(
        'type' => 'checkbox',
        'class' => array('form-row newsletter'),
        'label_class' => array('woocommerce-form__label woocommerce-form__label-for-checkbox checkbox'),
        'input_class' => array('woocommerce-form__input woocommerce-form__input-checkbox input-checkbox'),
        'required' => false,
        'label' => 'Ich möchte den Newsletter abonnieren',
    ));
}

// Zustimmung zum Newsletter zur Bestellung hinzufügen
add_action('woocommerce_checkout_update_order_meta', 'cncl_add_newsletter_checkbox_order_meta');
function cncl_add_newsletter_checkbox_order_meta( $order_id ) {
    if ( isset( $_POST['newsletter_optin'] ) ) {
        update_post_meta( $order_id, 'newsletter_optin', esc_attr( $_POST['newsletter_optin'] ) );
    }
}

// Anzeige der Zustimmung zum Newsletter im Admin-Bereich der Bestellung
add_action('woocommerce_admin_order_data_after_billing_address', 'cncl_display_newsletter_optin_in_admin_order_meta', 10, 1);
function cncl_display_newsletter_optin_in_admin_order_meta($order){
    $newsletter_optin = get_post_meta($order->get_id(), 'newsletter_optin', true);
    if ($newsletter_optin) {
        echo '<p><strong>' . __('Newsletter Opt-in') . ':</strong> ' . __('Yes') . '</p>';
    }
}

// Zustimmung zur Datenschutzerklärung an der Kasse hinzufügen
add_action('woocommerce_review_order_before_submit', 'cncl_add_privacy_policy_checkbox', 9);
function cncl_add_privacy_policy_checkbox() {
    woocommerce_form_field('privacy_policy', array(
        'type' => 'checkbox',
        'class' => array('form-row privacy'),
        'label_class' => array('woocommerce-form__label woocommerce-form__label-for-checkbox checkbox'),
        'input_class' => array('woocommerce-form__input woocommerce-form__input-checkbox input-checkbox'),
        'required' => true,
        'label' => 'Ich habe die <strong><a href="' . get_privacy_policy_url() . '" target="_blank">Datenschutzerklärung</a></strong> gelesen und stimme zu',
    ));
}

// Validierung der Zustimmung zur Datenschutzerklärung
add_action('woocommerce_checkout_process', 'cncl_privacy_policy_checkbox_validation');
function cncl_privacy_policy_checkbox_validation() {
    if ( ! (int) isset( $_POST['privacy_policy'] ) ) {
        wc_add_notice(__('Bitte stimmen Sie der Datenschutzerklärung zu, um fortzufahren.'), 'error');
    }
}

// Zustimmung zur Datenschutzerklärung zur Bestellung hinzufügen
add_action('woocommerce_checkout_update_order_meta', 'cncl_add_privacy_policy_checkbox_order_meta');
function cncl_add_privacy_policy_checkbox_order_meta( $order_id ) {
    if ( isset( $_POST['privacy_policy'] ) ) {
        update_post_meta( $order_id, 'privacy_policy', esc_attr( $_POST['privacy_policy'] ) );
    }
}

// Anrede und Titel zum Checkout
add_filter( 'woocommerce_checkout_fields' , 'cncl_add_custom_checkout_field' );
function cncl_add_custom_checkout_field( $fields ) {
    $fields['billing']['billing_anrede'] = array(
        'type'        => 'select', 
        'label'       => __('Anrede', 'woocommerce'),
        'placeholder' => _x('Bitte auswählen', 'placeholder', 'woocommerce'),
        'required'    => true,
        'class'       => array('form-row-wide'),
        'clear'       => true,
        'options'     => array(
            'frau'       => __('Frau', 'woocommerce'),
            'herr'      => __('Herr', 'woocommerce'),
        ),
    );
	$fields['billing']['billing_titel'] = array(
        'type'        => 'select', 
        'label'       => __('Titel', 'woocommerce'),
        'placeholder' => _x('Bitte auswählen', 'placeholder', 'woocommerce'),
        'required'    => false,
        'class'       => array('form-row-wide'),
        'clear'       => true,
        'options'     => array(
            ''         => __('-', 'woocommerce'),
            'prof'       => __('Prof.', 'woocommerce'),
            'dr'      => __('Dr.', 'woocommerce'),
            'mag'      => __('Mag.', 'woocommerce'),
            'diplmed'      => __('Dipl. Med.', 'woocommerce'),
        ),
    );
    return $fields;
}

add_filter('woocommerce_admin_billing_fields', 'cncl_custom_admin_billing_fields');
function cncl_custom_admin_billing_fields($fields) {
    $fields['billing_anrede'] = array(
        'label' => __('Anrede', 'woocommerce'),
        'type'  => 'select',
        'options' => array(
            'frau'       => __('Frau', 'woocommerce'),
            'herr'      => __('Herr', 'woocommerce'),
        ),
        'show'  => true,
    );

    $fields['billing_titel'] = array(
        'label' => __('Titel', 'woocommerce'),
        'type'  => 'select',
        'options' => array(
            ''         => __('-', 'woocommerce'),
            'prof'       => __('Prof.', 'woocommerce'),
            'dr'      => __('Dr.', 'woocommerce'),
            'mag'      => __('Mag.', 'woocommerce'),
            'diplmed'      => __('Dipl. Med.', 'woocommerce'),
        ),
        'show'  => true,
    );

    return $fields;
}


// Speichern des benutzerdefinierten Feldes
add_action('woocommerce_checkout_update_order_meta', 'cncl_save_custom_checkout_field');

function cncl_save_custom_checkout_field( $order_id ) {
    if ( ! empty( $_POST['billing_anrede'] ) ) {
        update_post_meta( $order_id, '_anrede', sanitize_text_field( $_POST['billing_anrede'] ) );
    }
	if ( ! empty( $_POST['billing_titel'] ) ) {
        update_post_meta( $order_id, '_titel', sanitize_text_field( $_POST['billing_titel'] ) );
    }
}

/* add_action( 'woocommerce_admin_order_data_after_billing_address', 'cncl_display_custom_field_in_admin_order_meta', 13, 1 );
function cncl_display_custom_field_in_admin_order_meta($order){
    echo '<p><strong>'.__('Anrede').':</strong> ' . get_post_meta( $order->get_id(), '_billing_anrede', true ) . '</p>';
	echo '<p><strong>'.__('Titel').':</strong> ' . get_post_meta( $order->get_id(), '_billing_titel', true ) . '</p>';
} */

// Reihenfolge der Felder ändern.
add_filter('woocommerce_checkout_fields', 'cncl_move_anrede_to_top_checkout');

function cncl_move_anrede_to_top_checkout($fields) {
    // Speichere das "Anrede"-Feld und entferne es aus der aktuellen Position
    $anrede_field = $fields['billing']['billing_anrede'];
	$titel_field = $fields['billing']['billing_titel'];
    unset($fields['billing']['billing_anrede']);
	unset($fields['billing']['billing_titel']);

    // Füge das "Anrede"-Feld an der ersten Position hinzu
    $fields['billing'] = array_merge(['billing_titel' => $titel_field], $fields['billing']);
	$fields['billing'] = array_merge(['billing_anrede' => $anrede_field], $fields['billing']);

    return $fields;
}

// "Ähnliche Produkte" entfernen
remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );

// Sortierung entfernen
add_action( 'woocommerce_before_shop_loop', 'cncl_remove_sorting_dropdown' );
function cncl_remove_sorting_dropdown() {
    if ( is_product_category() ) {
        remove_action( 'woocommerce_before_shop_loop', 'woocommerce_catalog_ordering', 30 );
    }
}

function cncl_wc_ajax_variation_threshold( $qty, $product ) {
return 100;
}
add_filter( 'woocommerce_ajax_variation_threshold', 'cncl_wc_ajax_variation_threshold', 10, 2 );

add_filter('woocommerce_dropdown_variation_attribute_options_args', 'cncl_variation_dropdown_per_attribute');
function cncl_variation_dropdown_per_attribute($args) {
    if ($args['attribute'] === 'Mein Grundlagenseminar') { 
        $args['show_option_none'] = 'Wählen Sie einen Grundkurs';
    } elseif ($args['attribute'] === 'Grundkurs') { 
        $args['show_option_none'] = 'Wählen Sie einen Grundkurs';
    } elseif ($args['attribute'] === 'Aufbaukurs Teil 1') { 
        $args['show_option_none'] = 'Wählen Sie Teil 1 Aufbaukurs';
    } elseif ($args['attribute'] === 'Aufbaukurs Teil 2') { 
        $args['show_option_none'] = 'Wählen Sie Teil 2 Aufbaukurs';
    }
    return $args;
}


add_filter( 'wpsl_meta_box_fields', 'cncl_custom_meta_box_fields' );
function cncl_custom_meta_box_fields( $meta_fields ) {
    $meta_fields[__( 'Zertifikat…', 'wpsl' )] = array(
        'certcheckbox' => array(
            'label' => __( 'Zertifikat', 'wpsl' ),
		'type'  => 'checkbox'
        ),
		'onlinecheckbox' => array(
            'label' => __( 'Online-Therapie', 'wpsl' ),
		'type'  => 'checkbox'
        ),
		'sprachen' => array(
            'label' => __( 'Angebotene Sprachen', 'wpsl' )
        )
    );

    return $meta_fields;
}

add_filter( 'wpsl_frontend_meta_fields', 'cncl_custom_frontend_meta_fields' );
function cncl_custom_frontend_meta_fields( $store_fields ) {
    $store_fields['wpsl_certcheckbox'] = array( 
        'name' => 'certcheckbox'
    );  
	$store_fields['wpsl_onlinecheckbox'] = array( 
        'name' => 'onlinecheckbox'
    );
	$store_fields['wpsl_sprachen'] = array( 
        'name' => 'sprachen' 
    );
    return $store_fields;
}

add_filter( 'wpsl_listing_template', 'cncl_custom_listing_template' );

function cncl_custom_listing_template() {

    global $wpsl, $wpsl_settings;
    
    $listing_template = '<li data-store-id="<%= id %>">' . "\r\n";
    $listing_template .= "\t\t" . '<div class="wpsl-store-location ' . "\r\n";
	$listing_template .= "\t\t" . '<% if ( certcheckbox ) { %>' . 'cnclcert' . '<% } %>' . "\r\n";
	$listing_template .= '">' . "\r\n";
    $listing_template .= "\t\t\t" . '<p><%= thumb %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . wpsl_store_header_template( 'listing' ) . "\r\n"; // Check which header format we use
    $listing_template .= "\t\t\t\t" . '<span class="wpsl-street"><%= address %></span>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<% if ( address2 ) { %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span class="wpsl-street"><%= address2 %></span>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<% } %>' . "\r\n";
    $listing_template .= "\t\t\t\t" . '<span>' . wpsl_address_format_placeholders() . '</span>' . "\r\n"; // Use the correct address format

    if ( !$wpsl_settings['hide_country'] ) {
        $listing_template .= "\t\t\t\t" . '<span class="wpsl-country"><%= country %></span>' . "\r\n";
    }

    $listing_template .= "\t\t\t" . '</p>' . "\r\n";
    
    // Show the phone, fax or email data if they exist.
    if ( $wpsl_settings['show_contact_details'] ) {
        $listing_template .= "\t\t\t" . '<p class="wpsl-contact-details">' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( phone ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'phone_label', __( 'Phone', 'wpsl' ) ) ) . '</strong>: <%= formatPhoneNumber( phone ) %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( fax ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'fax_label', __( 'Fax', 'wpsl' ) ) ) . '</strong>: <%= fax %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% if ( email ) { %>' . "\r\n";
        $listing_template .= "\t\t\t" . '<span><strong>' . esc_html( $wpsl->i18n->get_translation( 'email_label', __( 'Email', 'wpsl' ) ) ) . '</strong>: <%= email %></span>' . "\r\n";
        $listing_template .= "\t\t\t" . '<% } %>' . "\r\n";
        $listing_template .= "\t\t\t" . '</p>' . "\r\n";
    }

    $listing_template .= "\t\t\t" . wpsl_more_info_template() . "\r\n"; // Check if we need to show the 'More Info' link and info
    $listing_template .= "\t\t" . '</div>' . "\r\n";
    $listing_template .= "\t\t" . '<div class="wpsl-direction-wrap">' . "\r\n";

    if ( !$wpsl_settings['hide_distance'] ) {
        $listing_template .= "\t\t\t" . '<%= distance %> ' . esc_html( $wpsl_settings['distance_unit'] ) . '' . "\r\n";
    }

    $listing_template .= "\t\t\t" . '<%= createDirectionUrl() %>' . "\r\n"; 
    $listing_template .= "\t\t" . '</div>' . "\r\n";
    $listing_template .= "\t" . '</li>';

    return $listing_template;
}

add_filter( 'wpsl_more_info_template', 'custom_more_info_template' );

function custom_more_info_template() {

    // WPSL 3.x: el JS siempre despliega .wpsl-more-info-listings dentro del <li>, sin depender de more_info_location.
    global $wpsl_settings;

    $show_contact = empty( $wpsl_settings['show_contact_details'] ); // Si ya se muestra en el listado, no se duplica
    $show_hours   = empty( $wpsl_settings['hide_hours'] );

    $t  = '<% if ( hasMoreInfoData || obj.sprachen || obj.onlinecheckbox ) { %>' . "\r\n";
    $t .= "\t\t\t" . '<p class="wpsl-more-info"><a class="wpsl-store-details wpsl-store-listing" aria-expanded="false" href="#wpsl-id-<%= id %>">' . esc_html__( 'More info', 'wp-store-locator' ) . '</a></p>' . "\r\n";
    $t .= "\t\t\t" . '<div id="wpsl-id-<%= id %>" class="wpsl-more-info-listings">' . "\r\n";
    $t .= "\t\t\t\t" . '<% if ( obj.description ) { %>' . "\r\n";
    $t .= "\t\t\t\t" . '<%= description %>' . "\r\n";
    $t .= "\t\t\t\t" . '<% } %>' . "\r\n";

    if ( $show_contact ) {
        $t .= "\t\t\t\t" . '<% if ( obj.phone || obj.fax || obj.email ) { %>' . "\r\n";
        $t .= "\t\t\t\t" . '<p>' . "\r\n";
        $t .= "\t\t\t\t" . '<% if ( obj.phone ) { %>' . "\r\n";
        $t .= "\t\t\t\t" . '<span><strong>' . esc_html__( 'Phone', 'wp-store-locator' ) . '</strong>: <%= formatPhoneNumber( phone ) %></span>' . "\r\n";
        $t .= "\t\t\t\t" . '<% } %>' . "\r\n";
        $t .= "\t\t\t\t" . '<% if ( obj.fax ) { %>' . "\r\n";
        $t .= "\t\t\t\t" . '<span><strong>' . esc_html__( 'Fax', 'wp-store-locator' ) . '</strong>: <%= fax %></span>' . "\r\n";
        $t .= "\t\t\t\t" . '<% } %>' . "\r\n";
        $t .= "\t\t\t\t" . '<% if ( obj.email ) { %>' . "\r\n";
        $t .= "\t\t\t\t" . '<span><strong>' . esc_html__( 'Email', 'wp-store-locator' ) . '</strong>: <a href="mailto:<%= email %>"><%= email %></a></span>' . "\r\n";
        $t .= "\t\t\t\t" . '<% } %>' . "\r\n";
        $t .= "\t\t\t\t" . '</p>' . "\r\n";
        $t .= "\t\t\t\t" . '<% } %>' . "\r\n";
    }

    if ( $show_hours ) {
        $t .= "\t\t\t\t" . '<% if ( obj.hours ) { %>' . "\r\n";
        $t .= "\t\t\t\t" . '<div class="wpsl-store-hours"><strong>' . esc_html__( 'Hours', 'wp-store-locator' ) . '</strong><%= hours %></div>' . "\r\n";
        $t .= "\t\t\t\t" . '<% } %>' . "\r\n";
    }

    $t .= '<% if ( obj.sprachen ) { %>' . "\r\n";
    $t .= '<p><strong>Weitere Sprachen: </strong><%= sprachen %></p>' . "\r\n";
    $t .= '<% } %>' . "\r\n";
    $t .= '<% if ( obj.onlinecheckbox ) { %>' . "\r\n";
    $t .= '<p><strong>Online-Sprechstunde wird angeboten</strong></p>' . "\r\n";
    $t .= '<% } %>' . "\r\n";
    $t .= "\t\t\t" . '</div>' . "\r\n";
    $t .= "\t\t\t" . '<% } %>';

    return $t;
}

add_filter('action_scheduler_queue_runner_interval', function() {
    return 120; // alle 120 Sekunden statt jede Minute
});

add_filter('action_scheduler_queue_runner_concurrent_batches', function() {
    return 1; // nur ein Batch gleichzeitig
});

function mgmit_enqueue_onboarding_scripts_only() {
    $enforce_js = '/inc/onboarding-enforcement.js';

    wp_enqueue_script(
        'mgmit-onboarding-enforcement',
        get_stylesheet_directory_uri() . $enforce_js,
        array('jquery'),
        filemtime(get_stylesheet_directory() . $enforce_js),
        true
    );

    $forced_pid      = mgmit_hs_forced_page_id();
    $pending_user_id = mgmit_hs_get_pending_user_id();
    $is_enforced     = $pending_user_id > 0 && get_user_meta($pending_user_id, 'mgmit_hs_details_pending', true) === '1';

    wp_localize_script('mgmit-onboarding-enforcement', 'MGMIT_ONBOARDING', array(
        'isEnforcedPage' => (is_page($forced_pid) || is_page('registrierungsdetails')) ? '1' : '0',
        'isEnforced'     => $is_enforced ? '1' : '0',
        'enforcedUrl'    => add_query_arg('enforced', '1', get_permalink($forced_pid)),
    ));
}
add_action('wp_enqueue_scripts', 'mgmit_enqueue_onboarding_scripts_only', 20);

require_once get_stylesheet_directory() . '/inc/membership-woo-bridge.php';
require_once get_stylesheet_directory() . '/inc/hubspot-sync/loader.php';
require_once get_stylesheet_directory() . '/inc/woocommerce/loader.php';
require_once get_stylesheet_directory() . '/inc/hubspot-swpm-stripe-bridge/loader.php';

/**
 * Guarda en el line item del pedido el precio regular, precio rebajado y
 * fechas de la oferta activa en el momento de la compra.
 */
function mgmit_save_sale_price_on_order_item( $item, $cart_item_key, $values ) {
    $product = $values['data'];

    if ( ! ( $product instanceof WC_Product ) ) {
        return;
    }

    $regular_price = $product->get_regular_price();
    $sale_price    = $product->get_sale_price();
    $is_on_sale    = $product->is_on_sale() ? 'yes' : 'no';

    $date_from_raw = get_post_meta( $product->get_id(), '_sale_price_dates_from', true );
    $date_to_raw   = get_post_meta( $product->get_id(), '_sale_price_dates_to', true );

    $date_from = ( $date_from_raw ) ? date( 'Y-m-d', (int) $date_from_raw ) : '';
    $date_to   = ( $date_to_raw )   ? date( 'Y-m-d', (int) $date_to_raw )   : '';

    $item->add_meta_data( '_regular_price',        $regular_price, true );
    $item->add_meta_data( '_sale_price',            $sale_price,    true );
    $item->add_meta_data( '_is_on_sale',            $is_on_sale,    true );
    $item->add_meta_data( '_sale_price_dates_from', $date_from,     true );
    $item->add_meta_data( '_sale_price_dates_to',   $date_to,       true );
}
add_action( 'woocommerce_checkout_create_order_line_item', 'mgmit_save_sale_price_on_order_item', 10, 3 );

// --- CHECKOUT-SPERRE FÜR NICHT EINGELOGGTE NUTZER ---

// Devuelve true solo si TODOS los productos del carrito están marcados como "fuera del Fachkreisbereich"
function mgmit_cart_all_outside_fachkreis() {
    $cart = WC()->cart;
    if ( ! $cart || $cart->is_empty() ) {
        return true;
    }
    foreach ( $cart->get_cart() as $item ) {
        $product_id = isset( $item['variation_id'] ) && $item['variation_id'] ? $item['variation_id'] : $item['product_id'];
        $outside    = get_post_meta( $product_id, '_mgmit_outside_fachkreis', true );
        if ( $outside !== 'yes' ) {
            return false;
        }
    }
    return true;
}

// Checkout-Seite blockieren: Weiterleitung zum Warenkorb
add_action( 'template_redirect', 'mgmit_block_checkout_for_guests', 5 );
function mgmit_block_checkout_for_guests() {
    if ( is_checkout() && ! is_user_logged_in() && ! is_wc_endpoint_url() && ! mgmit_cart_all_outside_fachkreis() ) {
        wp_redirect( wc_get_cart_url() );
        exit;
    }
}

// Weiter-zur-Kasse-Button ersetzen durch Hinweismeldung
remove_action( 'woocommerce_proceed_to_checkout', 'woocommerce_button_proceed_to_checkout', 20 );
add_action( 'woocommerce_proceed_to_checkout', 'mgmit_guest_checkout_notice', 20 );
function mgmit_guest_checkout_notice() {
    if ( is_user_logged_in() || mgmit_cart_all_outside_fachkreis() ) {
        woocommerce_button_proceed_to_checkout();
        return;
    }
    echo '<div class="mgmit-guest-notice" style="background:#fff8e1;border-left:4px solid #f39c12;padding:16px 20px;margin:16px 0;border-radius:3px;font-size:0.97em;line-height:1.6;">';
    echo 'Unsere Aus- und Fortbildungsangebote richten sich exklusiv an Angehörige aus dem Gesundheitsbereich. Bitte registrieren Sie sich vorab in unserem Fachkreisbereich um eine Bestellung abschließen zu können.';
    echo '<a href="/fachkreisbereich" class="btn btn-primary btn-color-alt" style="margin-top: 10px;border-radius:6px">Registrieren</a>';
    echo '</div>';
}

// =============================================================================
// SWPM: registro para clientes WooCommerce (email existe en WP pero no en SWPM)
//
// Contexto: clientes que compraron en WooCommerce tienen cuenta en wp_users
// pero no en swpm_members_tbl. El form builder de SWPM (plugin swpm-form-builder)
// tiene un bug en su validación de email: usa "AND user_name != ''" en la query,
// lo que permite registrar emails duplicados si el miembro SWPM tiene username
// vacío. Además, cuando el email existe en wp_users, create_wp_user() devuelve
// el ID del usuario existente sin actualizar ningún dato.
//
// Solución en dos partes:
// 1. Reemplazar la validación de email duplicado en SWPM con una query correcta.
// 2. Tras el registro exitoso, sobreescribir el WP user con los datos del form.
// =============================================================================

/**
 * Bloquea el registro si el email ya existe en SWPM.
 *
 * Sustituye la validación nativa del form builder que usa "AND user_name != ''"
 * y puede pasar por alto miembros con username vacío (registros incompletos).
 * Se engancha en swpm_validate_registration_form_submission, que el form builder
 * ejecuta antes de guardar (class.swpm-fb-form.php, validate_and_save(), línea 728).
 *
 * El form builder genera campos con name="swpm-{id}" dinámico, así que se
 * detecta el campo email buscando el primer valor válido con prefijo "swpm-".
 */
function mgmit_swpm_validate_email_not_in_swpm( $error ) {
    if ( ! empty( $error ) ) {
        return $error; // otro filtro previo ya devolvió error, no pisar
    }

    $email = '';
    foreach ( $_POST as $key => $value ) {
        if ( strpos( $key, 'swpm-' ) === 0 && is_email( sanitize_email( $value ) ) ) {
            $email = sanitize_email( $value );
            break;
        }
    }

    if ( empty( $email ) ) {
        return $error;
    }

    global $wpdb;
    $exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(member_id) FROM {$wpdb->prefix}swpm_members_tbl WHERE email = %s",
        $email
    ) );

    if ( $exists > 0 ) {
        return SwpmUtils::_( 'Email is already used.' ) . ' (' . $email . ')';
    }

    return $error;
}
add_filter( 'swpm_validate_registration_form_submission', 'mgmit_swpm_validate_email_not_in_swpm' );

/**
 * Sobreescribe el WP user existente con los datos introducidos en el form SWPM.
 *
 * Cuando el email pertenece a un cliente WooCommerce (existe en wp_users pero no
 * en swpm_members_tbl), SwpmUtils::create_wp_user() devuelve el ID del usuario
 * existente sin modificarlo. Esta función completa el proceso actualizando:
 * - user_login y user_nicename: via $wpdb->update directo porque wp_update_user()
 *   no permite cambiar user_login (campo protegido en el core de WordPress).
 *   Se llama clean_user_cache() para invalidar el object cache del usuario.
 * - user_pass, first_name, last_name, display_name: via wp_update_user().
 *
 * Se engancha en los dos hooks de fin de registro posibles:
 * - swpm_front_end_registration_complete_fb   → form builder (plugin swpm-form-builder)
 * - swpm_front_end_registration_complete_user_data → formulario estándar SWPM
 */
function mgmit_swpm_sync_wp_user_on_registration( $data ) {
    if ( empty( $data['email'] ) ) {
        return;
    }

    $wp_user = get_user_by( 'email', sanitize_email( $data['email'] ) );
    if ( ! $wp_user ) {
        return; // email nuevo, WP user lo acaba de crear SWPM, nada que sincronizar
    }

    if ( in_array( 'administrator', (array) $wp_user->roles, true ) ) {
        return; // nunca tocar administradores
    }

    global $wpdb;

    // user_login requiere update directo en wp_users (wp_update_user no lo permite)
    if ( ! empty( $data['user_name'] ) ) {
        $new_login = sanitize_user( $data['user_name'], true );
        if ( $new_login !== $wp_user->user_login ) {
            $wpdb->update(
                $wpdb->users,
                array( 'user_login' => $new_login, 'user_nicename' => sanitize_title( $new_login ) ),
                array( 'ID' => $wp_user->ID )
            );
            clean_user_cache( $wp_user->ID );
        }
    }

    $update = array( 'ID' => $wp_user->ID );

    if ( ! empty( $data['plain_password'] ) ) {
        $update['user_pass'] = $data['plain_password'];
    }
    if ( ! empty( $data['first_name'] ) ) {
        $update['first_name'] = sanitize_text_field( $data['first_name'] );
    }
    if ( ! empty( $data['last_name'] ) ) {
        $update['last_name'] = sanitize_text_field( $data['last_name'] );
    }
    if ( ! empty( $data['first_name'] ) || ! empty( $data['last_name'] ) ) {
        $update['display_name'] = trim(
            ( ! empty( $data['first_name'] ) ? $data['first_name'] : '' ) .
            ' ' .
            ( ! empty( $data['last_name'] ) ? $data['last_name'] : '' )
        );
    }

    if ( count( $update ) > 1 ) {
        wp_update_user( $update );
    }
}
add_action( 'swpm_front_end_registration_complete_fb', 'mgmit_swpm_sync_wp_user_on_registration' );
add_action( 'swpm_front_end_registration_complete_user_data', 'mgmit_swpm_sync_wp_user_on_registration' );


/**
 * Repara las clases del <body> si se pierden al cargar la página (23.11.2026).
 *
 * Revolution Slider carga tptools.js con `async` en el <head>. En recargas con el script en caché
 * (típico de Chrome en Android) puede ejecutarse cuando el <body> ya existe pero aún no se ha
 * procesado la etiqueta <body class="...">: escribe body.className = " rs-ISM" y el parser descarta
 * después el atributo class real. El <body> se queda sin `mobile-nav-from-left` y el panel del menú
 * móvil deja de esconderse (queda visible y no se puede cerrar).
 *
 * Este script se ejecuta justo tras abrirse el <body> y reaplica las clases que faltan.
 *
 * @return void
 */
function mgmit_restore_body_classes(): void {
	$classes = array_values( array_filter( array_map( 'sanitize_html_class', get_body_class() ) ) );
	if ( empty( $classes ) ) {
		return;
	}
	?>
<script id="mgmit-body-class-guard">
(function(){var b=document.body;if(!b){return;}var w=<?php echo wp_json_encode( $classes ); ?>;for(var i=0;i<w.length;i++){if(!b.classList.contains(w[i])){b.classList.add(w[i]);}}})();
</script>
	<?php
}
add_action( 'wp_body_open', 'mgmit_restore_body_classes', 1 );
