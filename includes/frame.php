<?php
/**
 * Wrapper of the theme template, used only when the core template enhancement output buffer (WordPress 6.9+) is
 * not available (see srl_af_frame() in page.php). Loaded by WordPress in place of the template, in the same scope.
 * The buffer is opened and closed here, around the template only.
 *
 * @package SeoranklinkConnector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$srl_af_level = ob_get_level();
ob_start();
include $GLOBALS['srl_af_template'];
// Closes only its own buffer: if the template closed it already, what the template printed was sent unchanged.
$srl_af_html = ob_get_level() > $srl_af_level ? (string) ob_get_clean() : '';
echo srl_af_page_html( $srl_af_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page printed by the theme template; only canonical, hreflang, JSON-LD and H1 tags are changed, each escaped where it is built.
