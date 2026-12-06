<?php
/**
 * Plugin Name:       SEORANKLINK Connector
 * Description:       Applies SEO fixes approved in your SEORANKLINK account (page title, meta description, H1, image alt text, canonical, structured data, hreflang, redirects for missing pages, 410 for removed pages) without editing theme files. Deactivating the plugin removes the fixes it applies; values you chose to write into WordPress fields stay until you undo them in your account.
 * Version:           1.4.0
 * Requires at least: 5.5
 * Requires PHP:      7.2
 * Author:            SEORANKLINK
 * Author URI:        https://seoranklink.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       seoranklink-connector
 *
 * @package SeoranklinkConnector
 *
 * How it works:
 *  - Fixes are stored in your SEORANKLINK account. The plugin downloads them (signed with your site's secret, HMAC-SHA256)
 *    and applies them while WordPress renders a page, through standard WordPress and SEO plugin filters.
 *  - Nothing in the theme or other plugins is changed. Deactivating the plugin removes every fix that the plugin applies
 *    while pages are built (values written into WordPress on the owner's request stay until undone in the account).
 *  - Only when the owner chooses "Write to WordPress" in the account, a fix is saved into the site's own fields
 *    (SEO plugin fields, image alt text, redirect plugin); this happens only inside a signed sync request.
 *  - Only the page a fix was made for is affected. Pages with unknown query parameters are left as they are
 *    (canonical and redirect fixes are looked up by the address without parameters).
 *  - Drafts are visible only through a preview link from your account (valid until the end of the day, never indexed).
 *  - If a value is later changed in WordPress admin (for example in the SEO plugin), the plugin tells your account, and you choose there which text to keep.
 *  - Nothing is sent anywhere until the owner pastes a connection code (Settings → SEORANKLINK).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SRL_AF_VER', '1.4.0' );
if ( ! defined( 'SRL_AF_API' ) ) {
	define( 'SRL_AF_API', 'https://api.seoranklink.com/api.php' );   // The only server the plugin talks to.
}
const SRL_AF_OPT_CONN   = 'srl_af_conn';     // Connection: s (site key), k (secret), h (host).
const SRL_AF_OPT_STATE  = 'srl_af_state';    // v, on, every, last, n, err, paused, nw.
const SRL_AF_OPT_BUCKET = 'srl_af_b_';       // 16 buckets of fixes: url key => [kind => [v, d] | alt => [image key => [v, d]]].
const SRL_AF_OPT_BASE   = 'srl_af_base';     // Site's own value when a fix was first applied: 'url key|kind|image key' => [b => md5, r => md5 of a reported change].
const SRL_AF_OPT_CF     = 'srl_af_cf';       // Changes made in admin after a fix, sent with the next sync: [[u, k, t, v]].
const SRL_AF_OPT_BBL    = 'srl_af_bbl';      // 1.3.0: g (paths answered with 410) and p (section rules [prefix, target, keep the rest]); used only on a 404.
const SRL_AF_OPT_WD     = 'srl_af_wd';       // 1.2.0: results of writes into WordPress, sent with the next sync: [[i, ok, f|e, o?]].
// Kinds of fixes and the longest value of each (SPEC §1).
const SRL_AF_KINDS = array(
	'title'  => 200,
	'desc'   => 500,
	'alt'    => 300,
	'h1'     => 200,
	'canon'  => 1000,
	'schema' => 20000,
	'redir'  => 1000,
	'hrefl'  => 4000,
	'link'   => 80,
);
const SRL_AF_CAPS  = array( 'h1', 'canon', 'schema', 'redir', 'hrefl', 'w', 'bbl', 'link' );
const SRL_AF_QS_OK = array( 'gclid', 'fbclid', 'yclid', 'msclkid', 'srl_af_pv', 'srl_af_chk' );

require_once __DIR__ . '/includes/page.php';
require_once __DIR__ . '/includes/cms.php';

/**
 *  Error codes of a download, in words.
 *
 * @param string $e Error code.
 * @return string Text for the owner.
 */
function srl_af_err_text( $e ) {
	$e = (string) $e;
	if ( 'clock' === $e ) {
		return __( 'The clock on this server is more than 5 minutes off. Ask your hosting provider to correct the server time.', 'seoranklink-connector' );
	}
	if ( 'bad_sig' === $e ) {
		return __( 'The answer from SEORANKLINK could not be verified. Create a new code in your account and paste it here.', 'seoranklink-connector' );
	}
	if ( 'not_found' === $e ) {
		return __( 'This website is no longer connected in your account. Create a new code in your account and paste it here.', 'seoranklink-connector' );
	}
	if ( 'network' === $e || 0 === strpos( $e, 'http_' ) ) {
		// Translators: %s: error code.
		return sprintf( __( 'SEORANKLINK did not answer (%s). The plugin will try again within an hour.', 'seoranklink-connector' ), $e );
	}
	// Translators: %s: error code.
	return sprintf( __( 'Could not download fixes (%s). The plugin will try again within an hour.', 'seoranklink-connector' ), $e );
}

// ───────── keys (same rules as the server: lib/autofix.php af_url_key / af_img_key) ─────────
/**
 * Host without www, in lower case (the same rule as the server).
 *
 * @param string $h Host name.
 * @return string Lower-case host without www.
 */
function srl_af_host( $h ) {
	return preg_replace( '/^www\./', '', strtolower( trim( (string) $h, " .\t\r\n" ) ) );
}
/**
 * Path part of a page key.
 *
 * @param string $path URL path.
 * @return string Decoded path without the trailing slash.
 */
function srl_af_path_key( $path ) {
	$path = rawurldecode( (string) $path );
	if ( '' === $path || '/' !== $path[0] ) {
		$path = '/' . $path;
	}
	if ( '/' !== $path ) {
		$path = rtrim( $path, '/' );
	}
	return '' === $path ? '/' : $path;
}
/**
 * Image key: lower-case path without the size suffix.
 *
 * @param string $src Image address.
 * @return string Image key.
 */
function srl_af_img_key( $src ) {
	$p    = wp_parse_url( trim( (string) $src ) );
	$path = is_array( $p ) && isset( $p['path'] ) ? $p['path'] : (string) $src;
	$path = strtolower( rawurldecode( $path ) );
	for ( $i = 0; $i < 2; $i++ ) {
		$path = preg_replace( '~-(\d{1,5}x\d{1,5}|scaled)(?=\.[a-z0-9]{2,5}$)~', '', $path );
	}
	return srl_af_cut( $path, 300 );
}
/**
 * Bucket (option) that stores the fixes of a page key.
 *
 * @param string $uk Page key.
 * @return string One hex digit.
 */
function srl_af_bucket_of( $uk ) {
	return substr( md5( $uk ), 0, 1 );
}
/**
 * Shortens a text to $n characters.
 *
 * @param string $s Text.
 * @param int    $n Characters to keep.
 * @return string Shortened text.
 */
function srl_af_cut( $s, $n ) {
	return function_exists( 'mb_substr' ) ? mb_substr( (string) $s, 0, $n ) : substr( (string) $s, 0, $n );
}

// ───────── storage ─────────
/**
 * Connection saved from the connection code.
 *
 * @return array|null Connection [s, k, h] or null.
 */
function srl_af_conn() {
	$c = get_option( SRL_AF_OPT_CONN );
	return is_array( $c ) && ! empty( $c['s'] ) && ! empty( $c['k'] ) ? $c : null;
}
/**
 * Plugin state: version of the fixes, switches, last sync and error.
 *
 * @return array State of the plugin.
 */
function srl_af_state() {
	$s = get_option( SRL_AF_OPT_STATE );
	return is_array( $s ) ? $s : array();
}
/**
 * Merges values into the plugin state.
 *
 * @param array $patch Values to change.
 */
function srl_af_state_set( array $patch ) {
	update_option( SRL_AF_OPT_STATE, array_merge( srl_af_state(), $patch ), true );
}
/**
 * Removes all stored fixes.
 */
function srl_af_clear_data() {
	foreach ( str_split( '0123456789abcdef' ) as $b ) {
		delete_option( SRL_AF_OPT_BUCKET . $b );
	}
	delete_option( SRL_AF_OPT_BBL );
}
/**
 *  Fixes of one page key straight from storage (also used to refuse redirect chains).
 *
 * @param string $uk Page key.
 * @return array Fixes of the page by kind.
 */
function srl_af_row( $uk ) {
	$b = get_option( SRL_AF_OPT_BUCKET . srl_af_bucket_of( $uk ) );
	return is_array( $b ) && isset( $b[ $uk ] ) && is_array( $b[ $uk ] ) ? $b[ $uk ] : array();
}

// ───────── current request ─────────
/**
 *  Request facts, sanitized.
 *
 * @return array Method, host, URI and path of the request.
 */
function srl_af_req() {
	$m    = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
	$uri  = '' === $uri ? '/' : $uri;
	return array(
		'm'    => $m,
		'host' => srl_af_host( $host ),
		'uri'  => $uri,
		'path' => (string) wp_parse_url( $uri, PHP_URL_PATH ),
	);
}
/**
 * Fixes for this request, or null. Computed once. Applies only on the connected host, only for a GET (or HEAD) page view.
 * All kinds apply only when every query parameter is a tracking or SEORANKLINK one (other parameters mean other content).
 * 1.2.0: canonical and redirect fixes are looked up by the address without parameters; canonical is never applied to
 * paginated requests (page, paged, p, pg, PAGEN_N, /page/N/).
 *
 * @return array|null Fixes by kind plus _uk, or null.
 */
function srl_af_current() {
	static $memo = array();
	try {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		$rq = srl_af_req();
		if ( 'GET' !== $rq['m'] && 'HEAD' !== $rq['m'] ) {
			return null;
		}
		$conn = srl_af_conn();
		$st   = srl_af_state();
		// Once per request and version of fixes (get_option is cached by WordPress, so this lookup is cheap).
		$mk = $rq['host'] . '|' . $rq['uri'] . '|' . (int) ( isset( $st['v'] ) ? $st['v'] : 0 ) . '|' . ( empty( $st['paused'] ) ? 0 : 1 ) . '|' . ( empty( $st['on'] ) ? 0 : 1 );
		if ( array_key_exists( $mk, $memo ) ) {
			return $memo[ $mk ];
		}
		$memo = array( $mk => null );
		if ( ! $conn || empty( $st['on'] ) || ! empty( $st['paused'] ) ) {
			return null;
		}
		if ( '' === $rq['host'] || (string) $conn['h'] !== $rq['host'] ) {
			return null;
		}
		$clean = true;
		$paged = (bool) preg_match( '~/page/\d+(/|$)~', $rq['path'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the names of public query parameters of a page view are read.
		foreach ( array_keys( $_GET ) as $q ) {
			$q = (string) $q;
			if ( in_array( $q, array( 'page', 'paged', 'p', 'pg' ), true ) || preg_match( '/^PAGEN_\d+$/', $q ) ) {
				$paged = true;
			}
			if ( 0 !== strpos( $q, 'utm_' ) && ! in_array( $q, SRL_AF_QS_OK, true ) ) {
				$clean = false;
			}
		}
		$uk  = $rq['host'] . srl_af_path_key( $rq['path'] );
		$row = srl_af_row( $uk );
		if ( ! $row ) {
			return null;   // Nothing for this page (the memo keeps null).
		}
		$pv  = srl_af_preview_ok( $conn );
		$out = array();
		foreach ( $row as $kind => $x ) {
			if ( ! $clean && 'canon' !== $kind && 'redir' !== $kind ) {
				continue;
			}
			if ( 'canon' === $kind && $paged ) {
				continue;
			}
			if ( ( 'alt' === $kind || 'link' === $kind ) && is_array( $x ) ) {
				foreach ( $x as $tk => $y ) {
					if ( is_array( $y ) && ( empty( $y['d'] ) || $pv ) ) {
						$out[ $kind ][ (string) $tk ] = (string) $y['v'];
					}
				}
			} elseif ( isset( SRL_AF_KINDS[ $kind ] ) && is_array( $x ) && ( empty( $x['d'] ) || $pv ) ) {
				$out[ $kind ] = (string) $x['v'];
			}
		}
		if ( $out ) {
			$out['_uk'] = $uk;
		}
		$memo[ $mk ] = $out ? $out : null;
		return $memo[ $mk ];
	} catch ( \Throwable $e ) {
		return null;
	}
}
/**
 * The request carries a valid preview link (valid until the end of the day).
 *
 * @param array $conn Connection.
 * @return bool True for a valid preview link.
 */
function srl_af_preview_ok( $conn ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the preview token is an HMAC signed with the site's secret, checked below.
	if ( ! isset( $_GET['srl_af_pv'] ) || ! is_string( $_GET['srl_af_pv'] ) ) {
		return false;
	}
	$t = sanitize_text_field( wp_unslash( $_GET['srl_af_pv'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed preview token, see above.
	// 1.2.1: the token is valid only for the page it was made for (the key of this page is part of the signed text).
	$rq = srl_af_req();
	$uk = (string) $conn['h'] . srl_af_path_key( $rq['path'] );
	foreach ( array( gmdate( 'Ymd' ), gmdate( 'Ymd', time() - 3600 ) ) as $day ) {
		if ( hash_equals( substr( hash_hmac( 'sha256', 'pv' . "\n" . $day . "\n" . $uk, (string) $conn['k'] ), 0, 20 ), $t ) ) {
			return true;
		}
	}
	return false;
}

// Preview of drafts: never indexed, never cached.
add_action(
	'template_redirect',
	function () {
		try {
			$conn = srl_af_conn();
			if ( ! $conn || ! srl_af_preview_ok( $conn ) ) {
				return;
			}
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared "do not cache this page" constant of WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed.
			}
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow', true );
		} catch ( \Throwable $e ) {
			return;   // Fail open: the page is shown as it is.
		}
	},
	0
);
// Preview banner: tells the owner that only they see the new text, with a link back to the account.
add_action(
	'wp_footer',
	function () {
		try {
			$conn = srl_af_conn();
			if ( ! $conn || ! srl_af_preview_ok( $conn ) ) {
				return;
			}
			$st   = srl_af_state();
			$cab  = (string) ( isset( $st['cab'] ) ? $st['cab'] : '' );
			echo '<div role="status" style="position:fixed;left:12px;right:12px;bottom:12px;z-index:2147483647;display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:space-between;padding:12px 16px;border-radius:12px;background:#0B1220;color:#fff;font:600 14px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;box-shadow:0 12px 32px rgba(0,0,0,.35)">'
				. '<span>SEORANKLINK · ' . esc_html__( 'Preview: only you see this page with the new text.', 'seoranklink-connector' ) . '</span>';
			if ( '' !== $cab ) {
				echo '<a href="' . esc_url( $cab ) . '" style="padding:8px 14px;border-radius:999px;background:#4C6FFF;color:#fff;text-decoration:none;white-space:nowrap">' . esc_html__( 'Back to approve', 'seoranklink-connector' ) . '</a>';
			}
			echo '</div>';
		} catch ( \Throwable $e ) {
			return;   // Fail open.
		}
	},
	9999
);

// ───────── changes made in admin after a fix ─────────
/**
 * The first time a fix is applied the site's own value is remembered (as a hash). If the site's own value changes later and is not empty,
 * the change is reported once with the next sync; the account asks the owner which text to keep. Options are written only on a change.
 *
 * @param array  $c    Fixes of the page.
 * @param string $kind Kind of the fix.
 * @param string $tk   Image key or empty.
 * @param string $own  The site's own value.
 */
function srl_af_seen( $c, $kind, $tk, $own ) {
	try {
		if ( empty( $c['_uk'] ) ) {
			return;
		}
		$own  = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $own ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );   // «&amp;» from an SEO plugin is not a change.
		$key  = $c['_uk'] . '|' . $kind . '|' . $tk;
		$base = get_option( SRL_AF_OPT_BASE );
		$base = is_array( $base ) ? $base : array();
		$h    = md5( $own );
		if ( ! isset( $base[ $key ] ) ) {
			if ( count( $base ) >= 5000 ) {
				return;
			}
			$base[ $key ] = array(
				'b' => 'alt' === $kind ? md5( '' ) : $h,   // Alt fixes are made only for images without alt: an alt found here was added in admin.
				'r' => '',
			);
			update_option( SRL_AF_OPT_BASE, $base, false );
			if ( 'alt' !== $kind ) {
				return;
			}
		}
		if ( '' === $own || $h === $base[ $key ]['b'] || $h === $base[ $key ]['r'] ) {
			return;
		}
		$fix = 'alt' === $kind ? (string) ( isset( $c['alt'][ $tk ] ) ? $c['alt'][ $tk ] : '' ) : (string) ( isset( $c[ $kind ] ) ? $c[ $kind ] : '' );
		if ( trim( html_entity_decode( $fix, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) === $own ) {
			return;   // The admin value is now the same as the fix (also after "Write to WordPress").
		}
		$base[ $key ]['r'] = $h;
		update_option( SRL_AF_OPT_BASE, $base, false );
		$cf = get_option( SRL_AF_OPT_CF );
		$cf = is_array( $cf ) ? $cf : array();
		if ( count( $cf ) < 50 ) {
			$cf[] = array(
				'u' => $c['_uk'],
				'k' => $kind,
				't' => $tk,
				'v' => srl_af_cut( $own, 300 ),
			);
			update_option( SRL_AF_OPT_CF, $cf, false );
		}
	} catch ( \Throwable $e ) {
		return;   // Fail open.
	}
}

// ───────── title ─────────
// Pre_get_document_title: a non-empty value is returned by wp_get_document_title() as is, without escaping — so it is escaped here.
add_filter(
	'pre_get_document_title',
	function ( $title ) {
		static $inner = false;
		if ( $inner ) {
			return $title;
		}
		try {
			$c = srl_af_current();
			if ( ! isset( $c['title'] ) ) {
				return $title;
			}
			// The site's own title: given by an SEO plugin, or built by WordPress (our filter is skipped while it is built).
			$own = (string) $title;
			if ( '' === $own ) {
				$inner = true;
				try {
					$own = (string) wp_get_document_title();
				} finally {
					$inner = false;
				}
				$own = html_entity_decode( $own, ENT_QUOTES, 'UTF-8' );
			}
			srl_af_seen( $c, 'title', '', $own );
			return esc_html( $c['title'] );
		} catch ( \Throwable $e ) {
			return $title;
		}
	},
	9999
);
// SEO plugins that print the title themselves get the same value through their own filters (they escape it on output).
$srl_af_title = function ( $title ) {
	try {
		$c = srl_af_current();
		if ( ! isset( $c['title'] ) ) {
			return $title;
		}
		srl_af_seen( $c, 'title', '', (string) $title );
		return $c['title'];
	} catch ( \Throwable $e ) {
		return $title;
	}
};
add_filter( 'wpseo_title', $srl_af_title, 9999 );                 // Yoast SEO.
add_filter( 'rank_math/frontend/title', $srl_af_title, 9999 );    // Rank Math.
add_filter( 'aioseo_title', $srl_af_title, 9999 );                // All in One SEO.
add_filter( 'seopress_titles_title', $srl_af_title, 9999 );       // SEOPress.
foreach ( array( 'the_seo_framework_title_from_generation', 'the_seo_framework_title_from_custom_field' ) as $srl_af_f ) {   // The SEO Framework.
	add_filter(
		$srl_af_f,
		function ( $t, $args = null ) {
			try {
				if ( null !== $args ) {
					return $t;
				}
				$c = srl_af_current();
				return isset( $c['title'] ) ? $c['title'] : $t;
			} catch ( \Throwable $e ) {
				return $t;
			}
		},
		9999,
		2
	);
}
// TSF adds « - Site name» to the title it builds; our text is already complete, so branding is off on pages with a title fix.
add_filter(
	'the_seo_framework_use_title_branding',
	function ( $use_branding, $args = null ) {
		try {
			if ( null !== $args ) {
				return $use_branding;
			}
			$c = srl_af_current();
			return isset( $c['title'] ) ? false : $use_branding;
		} catch ( \Throwable $e ) {
			return $use_branding;
		}
	},
	9999,
	2
);
add_filter(
	'the_seo_framework_pre_get_document_title',
	function ( $t ) {
		try {
			$c = srl_af_current();
			return isset( $c['title'] ) ? $c['title'] : $t;   // TSF escapes it on output.
		} catch ( \Throwable $e ) {
			return $t;
		}
	},
	9999
);
// Yoast SEO builds Open Graph and X (Twitter) texts separately — they repeat the fix, as with the other SEO plugins.
foreach ( array(
	'wpseo_opengraph_title'     => 'title',
	'wpseo_twitter_title'       => 'title',
	'wpseo_opengraph_desc'      => 'desc',
	'wpseo_twitter_description' => 'desc',
) as $srl_af_f => $srl_af_k ) {
	add_filter(
		$srl_af_f,
		function ( $v ) use ( $srl_af_k ) {
			try {
				$c = srl_af_current();
				return isset( $c[ $srl_af_k ] ) && is_string( $v ) && '' !== $v ? $c[ $srl_af_k ] : $v;
			} catch ( \Throwable $e ) {
				return $v;
			}
		},
		9999
	);
}

// ───────── meta description ─────────
/**
 * The active SEO plugin.
 *
 * @return string yoast, rankmath, aioseo, seopress, tsf or ''.
 */
function srl_af_seo_plugin() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return 'yoast';
	}
	if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
		return 'rankmath';
	}
	if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
		return 'aioseo';
	}
	if ( defined( 'SEOPRESS_VERSION' ) ) {
		return 'seopress';
	}
	if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		return 'tsf';
	}
	return '';
}
$GLOBALS['srl_af_desc_done'] = false;   // An SEO plugin asked for the description in this request.
$srl_af_desc                 = function ( $d ) {
	try {
		$c = srl_af_current();
		if ( ! isset( $c['desc'] ) ) {
			return $d;
		}
		$GLOBALS['srl_af_desc_done'] = true;
		srl_af_seen( $c, 'desc', '', (string) $d );
		return $c['desc'];
	} catch ( \Throwable $e ) {
		return $d;
	}
};
add_filter( 'wpseo_metadesc', $srl_af_desc, 9999 );                    // Yoast SEO.
add_filter( 'rank_math/frontend/description', $srl_af_desc, 9999 );    // Rank Math.
add_filter( 'aioseo_description', $srl_af_desc, 9999 );                // All in One SEO.
add_filter( 'seopress_titles_desc', $srl_af_desc, 9999 );              // SEOPress.
// The SEO Framework (names differ between versions; several may run, so no change tracking here).
foreach ( array( 'the_seo_framework_description_output', 'the_seo_framework_generated_description', 'the_seo_framework_custom_field_description' ) as $srl_af_f ) {
	add_filter(
		$srl_af_f,
		function ( $d ) {
			try {
				$c = srl_af_current();
				if ( ! isset( $c['desc'] ) ) {
					return $d;
				}
				$GLOBALS['srl_af_desc_done'] = true;
				return $c['desc'];
			} catch ( \Throwable $e ) {
				return $d;
			}
		},
		9999
	);
}

/*
 * Without an SEO plugin WordPress prints no description: the plugin adds one tag. Your account checks the page after publishing
 * and removes the fix if the theme already prints its own description (two tags).
 */
add_action(
	'wp_head',
	function () {
		try {
			if ( '' !== srl_af_seo_plugin() ) {
				return;
			}
			$c = srl_af_current();
			if ( isset( $c['desc'] ) ) {
				echo '<meta name="description" content="' . esc_attr( $c['desc'] ) . '" />' . "\n";
			}
		} catch ( \Throwable $e ) {
			return;   // Fail open.
		}
	},
	1
);
// An SEO plugin is installed but printed no description (Rank Math before its setup wizard does this): the tag is added late.
add_action(
	'wp_head',
	function () {
		try {
			if ( '' === srl_af_seo_plugin() || ! empty( $GLOBALS['srl_af_desc_done'] ) ) {
				return;
			}
			$c = srl_af_current();
			if ( isset( $c['desc'] ) ) {
				echo '<meta name="description" content="' . esc_attr( $c['desc'] ) . '" />' . "\n";
			}
		} catch ( \Throwable $e ) {
			return;   // Fail open.
		}
	},
	9998
);

// ───────── image alt (only when the image has no alt text) ─────────
// Wp_get_attachment_image(): attribute values are passed through esc_attr after this filter.
add_filter(
	'wp_get_attachment_image_attributes',
	function ( $attr ) {
		try {
			if ( ! is_array( $attr ) || empty( $attr['src'] ) ) {
				return $attr;
			}
			$c = srl_af_current();
			if ( empty( $c['alt'] ) ) {
				return $attr;
			}
			$k = srl_af_img_key( $attr['src'] );
			if ( ! isset( $c['alt'][ $k ] ) ) {
				return $attr;
			}
			$own = isset( $attr['alt'] ) ? trim( (string) $attr['alt'] ) : '';
			srl_af_seen( $c, 'alt', $k, $own );
			if ( '' === $own ) {
				$attr['alt'] = $c['alt'][ $k ];   // An alt added in admin always wins.
			}
		} catch ( \Throwable $e ) {
			return $attr;
		}
		return $attr;
	},
	9999
);
// Images inside post content (WordPress 6.0+). WP_HTML_Tag_Processor (6.2+) escapes the value it sets.
add_filter(
	'wp_content_img_tag',
	function ( $html ) {
		try {
			if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! is_string( $html ) ) {
				return $html;
			}
			$c = srl_af_current();
			if ( empty( $c['alt'] ) ) {
				return $html;
			}
			$p = new WP_HTML_Tag_Processor( $html );
			if ( ! $p->next_tag( 'img' ) ) {
				return $html;
			}
			$alt = $p->get_attribute( 'alt' );
			$src = $p->get_attribute( 'src' );
			if ( ! is_string( $src ) || '' === $src ) {
				return $html;
			}
			$k = srl_af_img_key( $src );
			if ( ! isset( $c['alt'][ $k ] ) ) {
				return $html;
			}
			$own = is_string( $alt ) ? trim( $alt ) : '';
			srl_af_seen( $c, 'alt', $k, $own );
			if ( '' !== $own ) {
				return $html;   // An alt added in admin always wins.
			}
			$p->set_attribute( 'alt', $c['alt'][ $k ] );
			return $p->get_updated_html();
		} catch ( \Throwable $e ) {
			return $html;
		}
	},
	9999
);

// ───────── sync with the account ─────────
/**
 * Technical details sent with a sync (used by the account to choose a safe way to apply fixes).
 *
 * @return array Technical details of the site.
 */
function srl_af_env() {
	$cache = array();
	if ( defined( 'WP_ROCKET_VERSION' ) ) {
		$cache[] = 'wp-rocket';
	}
	if ( defined( 'LSCWP_V' ) ) {
		$cache[] = 'litespeed';
	}
	if ( defined( 'W3TC' ) ) {
		$cache[] = 'w3-total-cache';
	}
	if ( defined( 'WPCACHEHOME' ) ) {
		$cache[] = 'wp-super-cache';
	}
	if ( defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
		$cache[] = 'autoptimize';
	}
	if ( class_exists( 'WpFastestCache' ) ) {
		$cache[] = 'wp-fastest-cache';
	}
	if ( defined( 'SiteGround_Optimizer\VERSION' ) ) {
		$cache[] = 'sg-optimizer';
	}
	if ( defined( 'BREEZE_VERSION' ) ) {
		$cache[] = 'breeze';
	}
	$theme = wp_get_theme();
	return array(
		'cms'       => 'wordpress',
		'cms_ver'   => get_bloginfo( 'version' ),
		'php'       => PHP_VERSION,
		'theme'     => $theme ? (string) $theme->get( 'Name' ) : '',
		'seo'       => srl_af_seo_plugin(),
		'cache'     => $cache,
		'title_tag' => current_theme_supports( 'title-tag' ) ? 1 : 0,
		'wc'        => class_exists( 'WooCommerce' ) ? 1 : 0,
		'tag_proc'  => class_exists( 'WP_HTML_Tag_Processor' ) ? 1 : 0,
		'apply'     => empty( srl_af_state()['paused'] ) ? 1 : 0,
		'redir'     => srl_af_redirect_plugin(),
	);
}
/**
 *  Drops the first $n entries of a list option (they reached the account).
 *
 * @param string $opt Option name.
 * @param int    $n   Entries to drop.
 */
function srl_af_list_shift( $opt, $n ) {
	$all = get_option( $opt );
	$all = is_array( $all ) ? array_slice( array_values( $all ), (int) $n ) : array();
	if ( $all ) {
		update_option( $opt, $all, false );
	} else {
		delete_option( $opt );
	}
}
/**
 *  The first entries of a list option that fit into $max bytes (and $cnt entries).
 *
 * @param string $opt Option name.
 * @param int    $max Bytes.
 * @param int    $cnt Entries.
 * @return array First entries.
 */
function srl_af_list_head( $opt, $max, $cnt ) {
	$all = get_option( $opt );
	$all = is_array( $all ) ? array_values( $all ) : array();
	$out = array();
	$sz  = 0;
	foreach ( $all as $x ) {
		$l = strlen( (string) wp_json_encode( $x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( $sz + $l > $max || count( $out ) >= $cnt ) {
			break;
		}
		$out[] = $x;
		$sz   += $l;
	}
	return $out;
}
/**
 *  1.2.2: the server could not read the reports sent with a sync (HTTP 400, an unsigned answer).
 *  Nothing is deleted at once: only after three such answers in a row the first queued report of each list
 *  (the one most likely to be unreadable) is skipped, so a single bad report cannot block every next sync.
 *
 * @return bool True when the first queued reports should be skipped now.
 */
function srl_af_400_thrice() {
	$n = (int) get_option( 'srl_af_400', 0 ) + 1;
	if ( $n >= 3 ) {
		delete_option( 'srl_af_400' );
		return true;
	}
	update_option( 'srl_af_400', $n, false );
	return false;
}
/**
 *  One fix from the account, checked by its kind. Returns the value to store or '' (the fix is skipped).
 *
 * @param string $k    Kind.
 * @param string $v    Value from the account.
 * @param string $host Host of the site.
 * @return string Value to store or ''.
 */
function srl_af_clean_value( $k, $v, $host ) {
	$v = (string) $v;
	if ( 'canon' === $k || 'redir' === $k ) {
		return srl_af_own_url( $v, $host );
	}
	if ( 'schema' === $k ) {
		$d = json_decode( $v, true );
		if ( ! is_array( $d ) || ! $d ) {
			return '';
		}
		$s = (string) wp_json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return strlen( $s ) <= SRL_AF_KINDS['schema'] ? $s : '';
	}
	if ( 'hrefl' === $k ) {
		$pairs = srl_af_hreflang_pairs( $v );
		return $pairs ? (string) wp_json_encode( $pairs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
	}
	// Title, desc, alt, h1, link (the anchor phrase): plain text only — no tags, no line breaks.
	$v = trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_strip_all_tags( $v ) ) );
	if ( '' === $v || false !== strpbrk( $v, '<>"' ) ) {
		return '';
	}
	return srl_af_cut( $v, SRL_AF_KINDS[ $k ] );
}
/**
 *  An absolute http(s) address of this website (www-insensitive), or ''.
 *
 * @param string $v    Address.
 * @param string $host Host of the site.
 * @return string The address or ''.
 */
function srl_af_own_url( $v, $host ) {
	$v = trim( (string) $v );
	if ( '' === $v || strlen( $v ) > 1000 || preg_match( '/[\x00-\x20\x7F"<>\\\\]/', $v ) ) {
		return '';
	}
	$p = wp_parse_url( $v );
	if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
		return '';
	}
	return srl_af_host( $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) ) === (string) $host ? $v : '';
}
/**
 * Hreflang pairs from JSON: [[code, url]…], ≤20, code ^[a-z]{2,3}(-[A-Za-z]{2,4})?$ or x-default, url http(s).
 *
 * @param string|array $json Pairs as JSON or array.
 * @return array Valid [code, url] pairs.
 */
function srl_af_hreflang_pairs( $json ) {
	$d   = is_array( $json ) ? $json : json_decode( (string) $json, true );
	$out = array();
	if ( ! is_array( $d ) ) {
		return $out;
	}
	foreach ( array_slice( $d, 0, 20 ) as $p ) {
		if ( ! is_array( $p ) || ! isset( $p[0], $p[1] ) || ! is_string( $p[0] ) || ! is_string( $p[1] ) ) {
			continue;
		}
		$code = trim( $p[0] );
		$url  = trim( $p[1] );
		if ( ! preg_match( '/^([a-z]{2,3}(-[A-Za-z]{2,4})?|x-default)$/', $code ) || strlen( $url ) > 1000 || preg_match( '/[\x00-\x20\x7F"<>\\\\]/', $url ) || ! preg_match( '~^https?://[^/?#]+~i', $url ) ) {
			continue;
		}
		$out[] = array( $code, $url );
	}
	return $out;
}
/**
 *  Downloads fixes, reports and performs writes into WordPress. Returns '' on success or an error code.
 *
 * @return string '' on success or an error code.
 */
function srl_af_sync() {
	$conn = srl_af_conn();
	if ( ! $conn ) {
		return 'not_connected';
	}
	if ( get_transient( 'srl_af_lock' ) ) {
		return 'busy';
	}
	set_transient( 'srl_af_lock', 1, 60 );
	try {
		$st = srl_af_state();
		// Changes made in admin and results of writes: at most ~16 KB each per sync (the server takes bodies up to 40 KB); the rest goes with the next sync.
		$cf    = srl_af_list_head( SRL_AF_OPT_CF, 16000, 30 );
		$wd    = srl_af_list_head( SRL_AF_OPT_WD, 16000, 100 );
		$body0 = array(
			's'    => (string) $conn['s'],
			'ts'   => time(),
			'have' => (int) ( isset( $st['v'] ) ? $st['v'] : 0 ),
			'on'   => empty( $st['on'] ) ? 0 : 1,
			'env'  => srl_af_env(),
			'pv'   => SRL_AF_VER,
			'caps' => SRL_AF_CAPS,
		);
		if ( $cf ) {
			$body0['cf'] = $cf;
		}
		if ( $wd ) {
			$body0['wd'] = $wd;
		}
		$raw = wp_json_encode( $body0, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$r   = wp_remote_post(
			SRL_AF_API . '/af/sync',
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'X-SRL-Sig'    => hash_hmac( 'sha256', $raw, (string) $conn['k'] ),
				),
				'body'        => $raw,
			)
		);
		if ( is_wp_error( $r ) ) {
			srl_af_state_set(
				array(
					'err'    => 'network',
					'err_ts' => time(),
				)
			);
			return 'network';
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = (string) wp_remote_retrieve_body( $r );
		// 1.2.1: the answer is signed together with the time of this request (X-SRL-Sig2), so an older signed answer cannot be sent again.
		$sig2 = (string) wp_remote_retrieve_header( $r, 'x-srl-sig2' );
		$sok  = '' !== $sig2 && hash_equals( hash_hmac( 'sha256', $body0['ts'] . "\n" . $body, (string) $conn['k'] ), $sig2 );
		if ( 400 === $code ) {
			if ( srl_af_400_thrice() ) {
				if ( $cf ) {
					srl_af_list_shift( SRL_AF_OPT_CF, 1 );
				}
				if ( $wd ) {
					srl_af_list_shift( SRL_AF_OPT_WD, 1 );
				}
			}
			srl_af_state_set(
				array(
					'err'    => 'http_400',
					'err_ts' => time(),
				)
			);
			return 'http_400';
		}
		delete_option( 'srl_af_400' );
		// 1.2.2: an unsigned "not found" never deletes anything. Fixes are removed only after a "not found" answer
		// signed with this site's secret together with the time of this request (the account disconnected the site).
		if ( 404 === $code && ! $sok ) {
			srl_af_state_set(
				array(
					'err'    => 'not_found',
					'err_ts' => time(),
				)
			);
			return 'not_found';
		}
		if ( 404 === $code ) {   // Signed: disconnected in the account, remove all fixes.
			srl_af_clear_data();
			delete_option( SRL_AF_OPT_WD );
			srl_af_state_set(
				array(
					'on'     => 0,
					'v'      => 0,
					'n'      => 0,
					'err'    => 'not_found',
					'err_ts' => time(),
				)
			);
			return 'not_found';
		}
		if ( ! $sok ) {
			$e = 409 === $code ? 'clock' : 'bad_sig';
			srl_af_state_set(
				array(
					'err'    => $e,
					'err_ts' => time(),
				)
			);
			return $e;
		}
		$j = json_decode( $body, true );
		if ( 200 !== $code || ! is_array( $j ) || empty( $j['ok'] ) ) {
			srl_af_state_set(
				array(
					'err'    => 'http_' . $code,
					'err_ts' => time(),
				)
			);
			return 'http_' . $code;
		}
		$patch = array(
			'on'    => ! empty( $j['on'] ) ? 1 : 0,
			'every' => max( 300, (int) ( isset( $j['every'] ) ? $j['every'] : 3600 ) ),
			'last'  => time(),
			'err'   => '',
		);
		if ( isset( $j['cab'] ) && is_string( $j['cab'] ) && preg_match( '~^https://([a-z0-9-]+\.)?seoranklink\.com/[A-Za-z0-9/_.-]{0,200}$~', $j['cab'] ) ) {
			$patch['cab'] = $j['cab'];
		}
		if ( $cf ) {
			srl_af_list_shift( SRL_AF_OPT_CF, count( $cf ) );   // The account has them now.
		}
		if ( $wd ) {
			srl_af_list_shift( SRL_AF_OPT_WD, count( $wd ) );
		}
		// 1.2.0: writes into WordPress asked by the account (SPEC §4) — only here, inside the signed sync, at most 50.
		if ( isset( $j['w'] ) && is_array( $j['w'] ) && $j['w'] ) {
			srl_af_cms_run( $j['w'], $conn );
		}
		if ( ! empty( $j['same'] ) ) {
			srl_af_state_set( $patch );
			return '';
		}
		$new = array();
		$n   = 0;
		$nd  = 0;
		foreach ( ( isset( $j['items'] ) && is_array( $j['items'] ) ? $j['items'] : array() ) as $it ) {
			if ( ! is_array( $it ) || ! isset( $it['u'], $it['k'], $it['v'] ) || ! is_string( $it['k'] ) || ! isset( SRL_AF_KINDS[ $it['k'] ] ) ) {
				continue;
			}
			$u = (string) $it['u'];
			$k = (string) $it['k'];
			if ( strlen( $u ) > 1200 || 0 !== strpos( $u, (string) $conn['h'] . '/' ) || ! is_scalar( $it['v'] ) ) {
				continue;
			}
			$v = srl_af_clean_value( $k, $it['v'], (string) $conn['h'] );
			if ( '' === $v ) {
				continue;
			}
			$b   = srl_af_bucket_of( $u );
			$row = array(
				'v' => $v,
				'd' => ! empty( $it['d'] ) ? 1 : 0,
			);
			if ( 'alt' === $k ) {
				if ( empty( $it['t'] ) ) {
					continue;
				}
				$new[ $b ][ $u ]['alt'][ (string) $it['t'] ] = $row;
			} elseif ( 'link' === $k ) {
				// 1.4.0: internal link — t is the target, an address of this site; at most 10 per page.
				$lt = empty( $it['t'] ) || ! is_string( $it['t'] ) ? '' : srl_af_own_url( $it['t'], (string) $conn['h'] );
				if ( '' === $lt || ( isset( $new[ $b ][ $u ]['link'] ) && count( $new[ $b ][ $u ]['link'] ) >= 10 ) ) {
					continue;
				}
				$new[ $b ][ $u ]['link'][ $lt ] = $row;
			} else {
				$new[ $b ][ $u ][ $k ] = $row;
			}
			if ( $row['d'] ) {
				++$nd;
			} else {
				++$n;
			}
		}
		$changed = array();
		foreach ( str_split( '0123456789abcdef' ) as $b ) {
			$old = get_option( SRL_AF_OPT_BUCKET . $b );
			$old = is_array( $old ) ? $old : array();
			$nb  = isset( $new[ $b ] ) ? $new[ $b ] : array();
			foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $nb ) ) ) as $u ) {
				if ( ( isset( $old[ $u ] ) ? $old[ $u ] : null ) !== ( isset( $nb[ $u ] ) ? $nb[ $u ] : null ) ) {
					$changed[] = $u;
				}
			}
			if ( $nb ) {
				update_option( SRL_AF_OPT_BUCKET . $b, $nb, false );
			} else {
				delete_option( SRL_AF_OPT_BUCKET . $b );
			}
		}
		// 1.3.0: 410 for removed pages and section-wide 301 ("Broken backlinks" in the account).
		if ( array_key_exists( 'bbl', $j ) ) {
			$ob = get_option( SRL_AF_OPT_BBL );
			$nb = srl_af_bbl_clean( $j['bbl'], (string) $conn['h'] );
			if ( wp_json_encode( $ob ) !== wp_json_encode( $nb ) ) {
				if ( $nb ) {
					update_option( SRL_AF_OPT_BBL, $nb, false );
				} else {
					delete_option( SRL_AF_OPT_BBL );
				}
				$gk = array_keys( array_merge( is_array( $ob ) && isset( $ob['g'] ) ? (array) $ob['g'] : array(), is_array( $nb ) && isset( $nb['g'] ) ? (array) $nb['g'] : array() ) );
				foreach ( array_slice( $gk, 0, 200 ) as $k ) {
					$changed[] = (string) $conn['h'] . $k;
				}
			}
		}
		srl_af_state_set(
			$patch + array(
				'v'  => (int) ( isset( $j['v'] ) ? $j['v'] : 0 ),
				'n'  => $n,
				'nd' => $nd,
			)
		);
		// Remembered own values: keep only the pages and images that still have a fix.
		$base = get_option( SRL_AF_OPT_BASE );
		if ( is_array( $base ) && $base ) {
			$keep = array();
			foreach ( $base as $key => $x ) {
				$p = explode( '|', $key, 3 );
				if ( 3 === count( $p ) && isset( $new[ srl_af_bucket_of( $p[0] ) ][ $p[0] ][ $p[1] ] ) && ( 'alt' !== $p[1] || isset( $new[ srl_af_bucket_of( $p[0] ) ][ $p[0] ]['alt'][ $p[2] ] ) ) ) {
					$keep[ $key ] = $x;
				}
			}
			if ( count( $keep ) !== count( $base ) ) {
				if ( $keep ) {
					update_option( SRL_AF_OPT_BASE, $keep, false );
				} else {
					delete_option( SRL_AF_OPT_BASE );
				}
			}
		}
		srl_af_purge( $changed, (string) $conn['h'] );
		return '';
	} catch ( \Throwable $e ) {
		srl_af_state_set(
			array(
				'err'    => 'php',
				'err_ts' => time(),
			)
		);
		return 'php';
	} finally {
		delete_transient( 'srl_af_lock' );
	}
}
/**
 *  Clear page cache for the pages whose fixes changed (only plugins with a documented per-URL purge).
 *
 * @param array  $keys Page keys.
 * @param string $host Host of the site.
 */
function srl_af_purge( array $keys, $host ) {
	if ( ! $keys ) {
		return;
	}
	$hu   = wp_parse_url( home_url( '/' ) );
	$base = ( is_array( $hu ) && ! empty( $hu['scheme'] ) ? $hu['scheme'] : 'https' ) . '://' . ( is_array( $hu ) && ! empty( $hu['host'] ) ? $hu['host'] : $host );
	$urls = array();
	foreach ( array_slice( array_unique( $keys ), 0, 200 ) as $k ) {
		if ( 0 !== strpos( $k, $host . '/' ) ) {
			continue;
		}
		$path   = implode( '/', array_map( 'rawurlencode', explode( '/', substr( $k, strlen( $host ) ) ) ) );
		$urls[] = $base . ( '/' === $path ? '/' : user_trailingslashit( $path ) );
	}
	try {
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( $urls );
		}
		if ( defined( 'LSCWP_V' ) ) {
			foreach ( $urls as $u ) {
				do_action( 'litespeed_purge_url', $u ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge hook.
			}
		}
		do_action( 'srl_af_purge_urls', $urls );
	} catch ( \Throwable $e ) {
		return;   // Cache purge is best effort.
	}
}

// Hourly sync (and on request from the account through the signed ping below). Scheduled only while connected.
add_action( 'srl_af_cron', 'srl_af_sync' );
add_action( 'srl_af_cron_once', 'srl_af_sync' );   // 1.2.0: reports the results of writes soon after they are made.
register_activation_hook(
	__FILE__,
	function () {
		if ( srl_af_conn() && ! wp_next_scheduled( 'srl_af_cron' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'srl_af_cron' );
		}
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'srl_af_cron' );
		wp_clear_scheduled_hook( 'srl_af_cron_once' );
	}
);

/*
 * Ping from the account: GET /?rest_route=/seoranklink/v1/ping&s=&ts=&sig= — only asks the plugin to download fixes now.
 * Public route (permission_callback __return_true, as WordPress recommends for public routes); the HMAC signature is checked inside.
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'seoranklink/v1',
			'/ping',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					's'   => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'ts'  => array( 'sanitize_callback' => 'absint' ),
					'sig' => array( 'sanitize_callback' => 'sanitize_text_field' ),
				),
				'callback'            => 'srl_af_rest_ping',
			)
		);
	}
);
/**
 * Signed ping from the account: downloads fixes now.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response Result.
 */
function srl_af_rest_ping( $req ) {
	$conn = srl_af_conn();
	$s    = (string) $req->get_param( 's' );
	$ts   = (int) $req->get_param( 'ts' );
	$sig  = (string) $req->get_param( 'sig' );
	if ( ! $conn || ! hash_equals( (string) $conn['s'], $s ) || abs( time() - $ts ) > 300
		|| ! hash_equals( hash_hmac( 'sha256', 'ping' . "\n" . $s . "\n" . $ts, (string) $conn['k'] ), $sig ) ) {
		return new WP_REST_Response( array( 'ok' => false ), 403 );
	}
	$n = (int) get_transient( 'srl_af_pings' );
	if ( $n >= 60 ) {
		return new WP_REST_Response(
			array(
				'ok'    => false,
				'error' => 'rate_limited',
			),
			429
		);
	}
	set_transient( 'srl_af_pings', $n + 1, HOUR_IN_SECONDS );
	$e   = srl_af_sync();
	$st  = srl_af_state();
	$res = new WP_REST_Response(
		array(
			'ok'    => '' === $e,
			'error' => $e,
			'v'     => (int) ( isset( $st['v'] ) ? $st['v'] : 0 ),
			'ver'   => SRL_AF_VER,
		),
		200
	);
	$res->header( 'Cache-Control', 'no-store' );
	return $res;
}

// ───────── settings page (Settings → SEORANKLINK) ─────────
/**
 * Reads the connection code pasted on the settings page.
 *
 * @param string $code Connection code.
 * @return array|null Connection or null.
 */
function srl_af_parse_code( $code ) {
	$code = trim( (string) $code );
	if ( 0 !== strpos( $code, 'srl1.' ) ) {
		return null;
	}
	// The connection code is base64url-encoded JSON {a, s, k, h} shown in the SEORANKLINK account: data only, never executed.
	$j = json_decode( (string) base64_decode( strtr( substr( $code, 5 ), '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the connection code the owner pasted (JSON data).
	if ( ! is_array( $j ) || ! isset( $j['a'], $j['s'], $j['k'], $j['h'] ) ) {
		return null;
	}
	if ( rtrim( (string) $j['a'], '/' ) !== rtrim( SRL_AF_API, '/' ) ) {
		return null;   // Fixes come only from the SEORANKLINK server.
	}
	if ( ! preg_match( '/^[a-f0-9]{16}$/', (string) $j['s'] ) || ! preg_match( '/^[A-Za-z0-9_-]{40,64}$/', (string) $j['k'] ) ) {
		return null;
	}
	return array(
		's' => (string) $j['s'],
		'k' => (string) $j['k'],
		'h' => srl_af_host( (string) $j['h'] ),
	);
}
add_action(
	'admin_menu',
	function () {
		add_options_page( 'SEORANKLINK', 'SEORANKLINK', 'manage_options', 'seoranklink-connector', 'srl_af_admin_page' );
	}
);
add_action( 'admin_post_srl_af', 'srl_af_admin_post' );
/**
 * Handles the buttons of the settings page.
 */
function srl_af_admin_post() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Not allowed.', 'seoranklink-connector' ), 403 );
	}
	check_admin_referer( 'srl_af' );
	$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
	$msg = '';
	if ( 'connect' === $do ) {
		$c    = srl_af_parse_code( isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '' );
		$site = srl_af_host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( ! $c ) {
			$msg = 'bad_code';
		} elseif ( $c['h'] !== $site ) {
			$msg = 'other_site';
		} else {
			update_option( SRL_AF_OPT_CONN, $c, false );
			srl_af_clear_data();
			delete_option( SRL_AF_OPT_WD );
			update_option( SRL_AF_OPT_STATE, array(), true );
			if ( ! wp_next_scheduled( 'srl_af_cron' ) ) {
				wp_schedule_event( time() + 3600, 'hourly', 'srl_af_cron' );
			}
			$e   = srl_af_sync();
			$msg = '' === $e ? 'connected' : 'sync_' . $e;
		}
	} elseif ( 'sync' === $do ) {
		$e   = srl_af_sync();
		$msg = '' === $e ? 'synced' : 'sync_' . $e;
	} elseif ( 'apply' === $do || 'pause' === $do || 'resume' === $do ) {
		$on = 'resume' === $do || ( 'apply' === $do && ! empty( $_POST['apply'] ) );
		srl_af_state_set( array( 'paused' => $on ? 0 : 1 ) );
		$conn = srl_af_conn();
		srl_af_purge( srl_af_all_keys(), (string) ( $conn ? $conn['h'] : '' ) );
		srl_af_sync();   // The account shows whether fixes are applied.
		$msg = $on ? 'resumed' : 'paused';
	} elseif ( 'disconnect' === $do ) {
		$k    = srl_af_all_keys();
		$conn = srl_af_conn();
		$h    = (string) ( $conn ? $conn['h'] : '' );
		srl_af_clear_data();
		foreach ( array( SRL_AF_OPT_CONN, SRL_AF_OPT_STATE, SRL_AF_OPT_WD, SRL_AF_OPT_CF, SRL_AF_OPT_BASE, 'srl_af_404', 'srl_af_400' ) as $o ) {
			delete_option( $o );
		}
		wp_clear_scheduled_hook( 'srl_af_cron' );
		wp_clear_scheduled_hook( 'srl_af_cron_once' );
		srl_af_purge( $k, $h );
		$msg = 'disconnected';
	}
	wp_safe_redirect(
		add_query_arg(
			array(
				'page'        => 'seoranklink-connector',
				'srl_msg'     => $msg,
				'srl_msg_key' => wp_create_nonce( 'srl_af_msg' ),
			),
			admin_url( 'options-general.php' )
		)
	);
	exit;
}
/**
 * Page keys of all stored fixes.
 *
 * @return array Page keys of all fixes.
 */
function srl_af_all_keys() {
	$k = array();
	foreach ( str_split( '0123456789abcdef' ) as $b ) {
		$x = get_option( SRL_AF_OPT_BUCKET . $b );
		if ( is_array( $x ) ) {
			$k = array_merge( $k, array_keys( $x ) );
		}
	}
	return $k;
}
/**
 *  One small form of the settings page (each action has its own nonce-protected form).
 *
 * @param string $action_name Action of the form.
 * @param bool   $block       Full-width form.
 */
function srl_af_form_open( $action_name, $block = false ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="' . ( $block ? 'max-width:640px' : 'display:inline-block;margin:0 8px 8px 0' ) . '">';
	wp_nonce_field( 'srl_af' );
	echo '<input type="hidden" name="action" value="srl_af"><input type="hidden" name="do" value="' . esc_attr( $action_name ) . '">';
}
/**
 * Closes a form of the settings page.
 *
 * @param string $label Button text.
 * @param string $cls   Button class.
 */
function srl_af_form_close( $label, $cls ) {
	submit_button( $label, $cls, 'submit', false, array( 'style' => 'white-space:nowrap' ) );
	echo '</form>';
}
/**
 * Settings → SEORANKLINK.
 */
function srl_af_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$conn = srl_af_conn();
	$st   = srl_af_state();
	$msgs = array(
		'connected'    => __( 'Connected. Fixes were downloaded.', 'seoranklink-connector' ),
		'synced'       => __( 'Fixes were downloaded.', 'seoranklink-connector' ),
		'paused'       => __( 'All fixes are paused. Your pages show their original values.', 'seoranklink-connector' ),
		'resumed'      => __( 'Fixes are applied again.', 'seoranklink-connector' ),
		'disconnected' => __( 'Disconnected. All fixes were removed.', 'seoranklink-connector' ),
		'bad_code'     => __( 'This is not a SEORANKLINK connection code. Copy it again from your account: Site → Auto-fix.', 'seoranklink-connector' ),
		'other_site'   => __( 'This code was created for another website. Create the code in the project of this website.', 'seoranklink-connector' ),
	);
	$m    = '';
	if ( isset( $_GET['srl_msg'], $_GET['srl_msg_key'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['srl_msg_key'] ) ), 'srl_af_msg' ) ) {
		$m = sanitize_key( wp_unslash( $_GET['srl_msg'] ) );
	}
	$text = isset( $msgs[ $m ] ) ? $msgs[ $m ] : ( 0 === strpos( $m, 'sync_' ) ? srl_af_err_text( substr( $m, 5 ) ) : '' );
	echo '<div class="wrap"><h1>SEORANKLINK Connector</h1>';
	if ( '' !== $text ) {
		echo '<div class="notice ' . esc_attr( in_array( $m, array( 'bad_code', 'other_site' ), true ) || 0 === strpos( $m, 'sync_' ) ? 'notice-error' : 'notice-success' ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}
	echo '<p style="max-width:760px">' . esc_html__( 'Applies the SEO fixes you approve in your SEORANKLINK account: page title, meta description, main heading (H1), image alt text, canonical address, structured data, language versions and redirects for missing pages. Theme files are not changed. Deactivate this plugin to remove the fixes it applies to your pages; values you chose to write into WordPress stay until you undo them in your account.', 'seoranklink-connector' ) . '</p>';
	echo '<p style="max-width:760px">' . esc_html__( 'Fixes you choose to save into WordPress are written to the fields of your SEO plugin and stay there.', 'seoranklink-connector' ) . '</p>';
	if ( ! $conn ) {
		echo '<h2>' . esc_html__( 'Connect', 'seoranklink-connector' ) . '</h2><p>' . esc_html__( 'Paste the connection code from your SEORANKLINK account (Site → Auto-fix).', 'seoranklink-connector' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The plugin contacts SEORANKLINK only after you paste a connection code here.', 'seoranklink-connector' ) . '</p>';
		srl_af_form_open( 'connect', true );
		echo '<p><textarea name="code" rows="3" class="large-text code" required autocomplete="off" spellcheck="false"></textarea></p>';
		srl_af_form_close( __( 'Save and connect', 'seoranklink-connector' ), 'button-primary' );
	} else {
		$rows = array(
			array( __( 'Website', 'seoranklink-connector' ), (string) $conn['h'] ),
			array( __( 'Status', 'seoranklink-connector' ), ! empty( $st['paused'] ) ? __( 'Paused', 'seoranklink-connector' ) : ( ! empty( $st['on'] ) ? __( 'Fixes are applied', 'seoranklink-connector' ) : __( 'Fixes are switched off in the account', 'seoranklink-connector' ) ) ),
			array( __( 'Active fixes', 'seoranklink-connector' ), (string) (int) ( isset( $st['n'] ) ? $st['n'] : 0 ) ),
			array( __( 'Drafts for preview', 'seoranklink-connector' ), (string) (int) ( isset( $st['nd'] ) ? $st['nd'] : 0 ) ),
			array( __( 'Saved to WordPress', 'seoranklink-connector' ), (string) (int) ( isset( $st['nw'] ) ? $st['nw'] : 0 ) ),
			array( __( 'Waiting to be reported to the account', 'seoranklink-connector' ), (string) ( count( (array) get_option( SRL_AF_OPT_CF, array() ) ) + count( (array) get_option( SRL_AF_OPT_WD, array() ) ) ) ),
			array( __( 'Last download', 'seoranklink-connector' ), ! empty( $st['last'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $st['last'] ) : '—' ),
			array( __( 'Last error', 'seoranklink-connector' ), ! empty( $st['err'] ) ? srl_af_err_text( (string) $st['err'] ) : '—' ),
		);
		echo '<table class="widefat striped" style="max-width:640px;margin:12px 0"><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><th style="width:40%">' . esc_html( $r[0] ) . '</th><td>' . esc_html( $r[1] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		srl_af_form_open( 'apply' );
		echo '<p><label><input type="checkbox" name="apply" value="1"' . checked( empty( $st['paused'] ), true, false ) . '> <b>' . esc_html__( 'Apply fixes', 'seoranklink-connector' ) . '</b></label><br><span class="description">' . esc_html__( 'Untick to show the original values of your pages. Fixes are kept.', 'seoranklink-connector' ) . '</span></p>';
		srl_af_form_close( __( 'Save', 'seoranklink-connector' ), 'button' );
		echo '<p>';
		srl_af_form_open( 'sync' );
		srl_af_form_close( __( 'Sync now', 'seoranklink-connector' ), 'button-primary' );
		if ( ! empty( $st['cab'] ) ) {
			echo '<a class="button" href="' . esc_url( (string) $st['cab'] ) . '" target="_blank" rel="noopener" style="margin:0 8px 8px 0;white-space:nowrap">' . esc_html__( 'Open in SEORANKLINK', 'seoranklink-connector' ) . '</a>';
		}
		srl_af_form_open( 'disconnect' );
		srl_af_form_close( __( 'Disconnect', 'seoranklink-connector' ), 'button-link-delete' );
		echo '</p>';
	}
	echo '</div>';
}
// Installed but not connected: a reminder on the Dashboard and Plugins screens only.
add_action(
	'admin_notices',
	function () {
		try {
			if ( ! current_user_can( 'manage_options' ) || srl_af_conn() ) {
				return;
			}
			$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $sc || ! in_array( $sc->id, array( 'dashboard', 'plugins' ), true ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'SEORANKLINK is installed but not connected. Paste the connection code from your account.', 'seoranklink-connector' ) . ' <a class="button button-primary" style="white-space:nowrap" href="' . esc_url( admin_url( 'options-general.php?page=seoranklink-connector' ) ) . '">' . esc_html__( 'Paste the code', 'seoranklink-connector' ) . '</a></p></div>';
		} catch ( \Throwable $e ) {
			return;   // Fail open.
		}
	}
);
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=seoranklink-connector' ) ) . '">' . esc_html__( 'Settings', 'seoranklink-connector' ) . '</a>' );
		return $links;
	}
);
