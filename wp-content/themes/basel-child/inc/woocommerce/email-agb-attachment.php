<?php
/**
 * Adjunta el PDF de condiciones (AGB) a todos los emails de cliente de WooCommerce.
 *
 * Se ejecuta con prioridad 100, después del plugin de facturas (prioridad 99),
 * por lo que no interfiere con los adjuntos existentes. Los emails de administración
 * no llevan el adjunto. Si el fichero no existe, se registra y el email se envía igual.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * @param array|mixed $attachments Rutas de adjuntos actuales.
 * @param string      $email_id    ID del email de WooCommerce.
 * @param mixed       $object      Objeto del email (pedido, usuario, producto...).
 * @param mixed       $email       Instancia WC_Email (puede faltar en algunos orígenes).
 * @return array
 */
function mgmit_wc_email_attach_agb( $attachments, $email_id = '', $object = null, $email = null ): array {
    $attachments = is_array( $attachments ) ? $attachments : array();

    if ( ! $email instanceof WC_Email || ! $email->is_customer_email() ) {
        return $attachments;
    }

    $uploads = wp_get_upload_dir();
    $file    = trailingslashit( $uploads['basedir'] ) . MGMIT_AGB_ATTACHMENT_FILE;

    if ( ! is_readable( $file ) ) {
        error_log( '[mgmit] AGB no adjuntado, fichero no encontrado: ' . $file );
        return $attachments;
    }

    if ( ! in_array( $file, $attachments, true ) ) {
        $attachments[] = $file;
    }

    return $attachments;
}
add_filter( 'woocommerce_email_attachments', 'mgmit_wc_email_attach_agb', 100, 4 );
