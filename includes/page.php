<?php
/**
 * 1.2.0: fixes applied to the page HTML — canonical, hreflang, structured data (schema), main heading (H1) — and
 * redirects for missing pages (SPEC §3). Order in the final HTML: title, desc (filters), canon, hrefl, schema in <head>;
 * alt (filters), h1 in <body>. Every step fails open: on any problem the page is shown exactly as WordPress built it.
 *
 * @package SeoranklinkConnector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ───────── redirect for a missing page ─────────
/**
 * Only when WordPress itself has decided to answer 404 (is_404 at template_redirect), only for GET/HEAD page views
 * (never admin, REST, AJAX, cron or POST: srl_af_current() returns nothing there). The target is an address of this
 * website (www-insensitive) with another path; a target that has a redirect fix itself is refused, so chains and loops
 * are impossible (a redirect fires only on a 404, and the target never redirects through this plugin).
 */
function srl_af_redirect_404() {
	try {
		if ( ! is_404() ) {
			return;
		}
		$c = srl_af_current();
		if ( empty( $c['redir'] ) ) {
			srl_af_bbl_404();   // 1.3.0: 410 or a section-wide 301.
			return;
		}
		$conn = srl_af_conn();
		$to   = $conn ? srl_af_own_url( $c['redir'], (string) $conn['h'] ) : '';
		if ( '' === $to ) {
			return;
		}
		$tk = srl_af_host( (string) wp_parse_url( $to, PHP_URL_HOST ) ) . srl_af_path_key( (string) wp_parse_url( $to, PHP_URL_PATH ) );
		if ( $tk === $c['_uk'] ) {
			return;   // Same path: would be a loop.
		}
		$row = srl_af_row( $tk );
		if ( isset( $row['redir'] ) ) {
			return;   // No chains.
		}
		if ( headers_sent() ) {
			return;
		}
		header( 'Cache-Control: no-cache', true );
		if ( wp_redirect( $to, 301, 'SEORANKLINK' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the target host was checked above to be this website (www-insensitive).
			exit;
		}
	} catch ( \Throwable $e ) {
		return;   // Fail open: WordPress shows its 404 page.
	}
}
add_action( 'template_redirect', 'srl_af_redirect_404', 5 );

/**
 * 1.3.0: the list from the account, checked: g — paths answered with 410, p — [prefix, target, keep the rest].
 *
 * @param mixed  $b    Value from the account.
 * @param string $host Connected host.
 * @return array|null Stored value or null.
 */
function srl_af_bbl_clean( $b, $host ) {
	if ( ! is_array( $b ) ) {
		return null;
	}
	$g = array();
	$p = array();
	foreach ( array_slice( isset( $b['g'] ) && is_array( $b['g'] ) ? $b['g'] : array(), 0, 1000 ) as $x ) {
		if ( ! is_string( $x ) || '' === $x || '/' !== $x[0] || strlen( $x ) > 1000 || preg_match( '~[\x00-\x1F\x7F?#]~', $x ) ) {
			continue;
		}
		$k = srl_af_path_key( $x );
		if ( '/' !== $k ) {
			$g[ $k ] = 1;
		}
	}
	foreach ( array_slice( isset( $b['p'] ) && is_array( $b['p'] ) ? $b['p'] : array(), 0, 50 ) as $x ) {
		if ( ! is_array( $x ) || count( $x ) < 3 || ! is_string( $x[0] ) || ! is_string( $x[1] ) ) {
			continue;
		}
		$src = $x[0];
		if ( '/' === $src || '/' !== $src[0] || '/' !== substr( $src, -1 ) || strlen( $src ) > 300 || preg_match( '~[\x00-\x1F\x7F?#*\s]~', $src ) ) {
			continue;
		}
		$t = srl_af_own_url( $x[1], $host );
		if ( '' === $t ) {
			continue;
		}
		$tp = rtrim( (string) wp_parse_url( $t, PHP_URL_PATH ), '/' ) . '/';
		if ( '/' === $tp || 0 === strpos( $tp, $src ) ) {
			continue;   // Never to the home page, never inside the same section (a loop).
		}
		$p[] = array( $src, $t, empty( $x[2] ) ? 0 : 1 );
	}
	return $g || $p ? array(
		'g' => $g,
		'p' => $p,
	) : null;
}

/**
 * 1.3.0: WordPress answers 404 for an address that has no fix of its own. If the owner marked it "removed for good",
 * the 404 page goes out with the status 410; if a section rule matches (the longest prefix wins), a 301 to its target.
 * Same conditions as every other fix: GET/HEAD page views on the connected host, fixes on and not paused.
 */
function srl_af_bbl_404() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || headers_sent() ) {
		return;
	}
	$rq = srl_af_req();
	if ( 'GET' !== $rq['m'] && 'HEAD' !== $rq['m'] ) {
		return;
	}
	$conn = srl_af_conn();
	$st   = srl_af_state();
	if ( ! $conn || empty( $st['on'] ) || ! empty( $st['paused'] ) || '' === $rq['host'] || (string) $conn['h'] !== $rq['host'] ) {
		return;
	}
	$b = get_option( SRL_AF_OPT_BBL );
	if ( ! is_array( $b ) ) {
		return;
	}
	$key = srl_af_path_key( $rq['path'] );
	if ( ! empty( $b['g'] ) && isset( $b['g'][ $key ] ) && false === strpos( $rq['uri'], '?' ) ) {
		status_header( 410 );
		header( 'Cache-Control: no-cache', true );
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );   // WordPress must not guess a similar post for a removed page.
		return;   // WordPress shows its 404 template with the status 410.
	}
	if ( empty( $b['p'] ) || ! is_array( $b['p'] ) ) {
		return;
	}
	$path = rawurldecode( $rq['path'] );
	$best = null;
	foreach ( $b['p'] as $x ) {
		if ( is_array( $x ) && count( $x ) >= 3 && is_string( $x[0] ) && ( 0 === strpos( $path . '/', $x[0] ) || 0 === strpos( $path, $x[0] ) ) && ( null === $best || strlen( $x[0] ) > strlen( $best[0] ) ) ) {
			$best = $x;
		}
	}
	if ( null === $best ) {
		return;
	}
	$to = srl_af_own_url( (string) $best[1], (string) $conn['h'] );
	if ( '' === $to ) {
		return;
	}
	if ( ! empty( $best[2] ) ) {
		$rest = (string) substr( $path, strlen( $best[0] ) );
		$tp   = rtrim( (string) wp_parse_url( $to, PHP_URL_PATH ), '/' );
		$to   = srl_af_own_url( preg_replace( '~^(https?://[^/?#]+)[^?#]*~i', '$1', $to ) . $tp . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $rest, '/' ) ) ) ), (string) $conn['h'] );
		if ( '' === $to ) {
			return;
		}
	}
	if ( srl_af_path_key( (string) wp_parse_url( $to, PHP_URL_PATH ) ) === srl_af_path_key( $path ) ) {
		return;   // Same path: would be a loop.
	}
	header( 'Cache-Control: no-cache', true );
	if ( wp_redirect( $to, 301, 'SEORANKLINK' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the target host was checked above to be this website (www-insensitive).
		exit;
	}
}   // Before redirect_canonical() guesses a URL (priority 10).

// ───────── canonical through the SEO plugins' own filters (the buffer below is the fallback) ─────────
/**
 * Canonical address through the SEO plugins' own filters (the output buffer is the fallback).
 *
 * @param string $url Canonical address.
 * @return string Canonical address.
 */
function srl_af_canon_url( $url ) {
	try {
		$c = srl_af_current();
		return isset( $c['canon'] ) ? $c['canon'] : $url;
	} catch ( \Throwable $e ) {
		return $url;
	}
}
add_filter( 'get_canonical_url', 'srl_af_canon_url', 9999 );                // WordPress core (rel_canonical on singular pages).
add_filter( 'wpseo_canonical', 'srl_af_canon_url', 9999 );                  // Yoast SEO.
add_filter( 'rank_math/frontend/canonical', 'srl_af_canon_url', 9999 );     // Rank Math.
add_filter( 'aioseo_canonical_url', 'srl_af_canon_url', 9999 );             // All in One SEO.
add_filter(
	'seopress_titles_canonical',   // SEOPress filters the whole tag.
	function ( $html ) {
		try {
			$c = srl_af_current();
			return isset( $c['canon'] ) ? '<link rel="canonical" href="' . esc_url( $c['canon'] ) . '">' : $html;
		} catch ( \Throwable $e ) {
			return $html;
		}
	},
	9999
);
add_filter(
	'the_seo_framework_meta_render_data',   // The SEO Framework 5.
	function ( $tags ) {
		try {
			$c = srl_af_current();
			if ( isset( $c['canon'] ) && is_array( $tags ) && isset( $tags['canonical']['attributes']['href'] ) ) {
				$tags['canonical']['attributes']['href'] = $c['canon'];
			}
		} catch ( \Throwable $e ) {
			return $tags;
		}
		return $tags;
	},
	9999
);
add_filter( 'the_seo_framework_rel_canonical_output', 'srl_af_canon_url', 9999 );   // The SEO Framework 4.

// ───────── structured data ─────────
/**
 *  Types of a JSON-LD node: ['Product'] / ['WebPage', 'FAQPage'].
 *
 * @param mixed $node JSON-LD node.
 * @return array Types.
 */
function srl_af_types( $node ) {
	if ( ! is_array( $node ) || ! isset( $node['@type'] ) ) {
		return array();
	}
	return array_values( array_filter( array_map( 'strval', (array) $node['@type'] ) ) );
}
/**
 *  Nodes of our schema fix: the @graph list or the object itself.
 *
 * @param string $json Schema fix.
 * @return array Nodes.
 */
function srl_af_schema_nodes( $json ) {
	$d = json_decode( (string) $json, true );
	if ( ! is_array( $d ) ) {
		return array();
	}
	if ( isset( $d['@graph'] ) && is_array( $d['@graph'] ) ) {
		$nodes = array_values( array_filter( $d['@graph'], 'is_array' ) );
	} elseif ( isset( $d['@type'] ) ) {
		unset( $d['@context'] );
		$nodes = array( $d );
	} else {
		$nodes = array_values( array_filter( $d, 'is_array' ) );
	}
	return $nodes;
}
/**
 *  Drops our nodes whose type the page already has (from Yoast, WooCommerce, another plugin or the theme).
 *
 * @param array $nodes Our nodes.
 * @param array $have  Types the page already has.
 * @return array Nodes to add.
 */
function srl_af_schema_dedupe( array $nodes, array $have ) {
	$have = array_flip( array_map( 'strtolower', $have ) );
	// An article of any kind counts as an article (Yoast: Article, Rank Math: BlogPosting / NewsArticle).
	$arts = array( 'article', 'blogposting', 'newsarticle', 'techarticle', 'scholarlyarticle', 'report' );
	if ( array_intersect( $arts, array_keys( $have ) ) ) {
		foreach ( $arts as $a ) {
			$have[ $a ] = 1;
		}
	}
	$out = array();
	foreach ( $nodes as $n ) {
		$t = srl_af_types( $n );
		if ( ! $t ) {
			continue;
		}
		foreach ( $t as $x ) {
			if ( isset( $have[ strtolower( $x ) ] ) ) {
				continue 2;
			}
		}
		$out[] = $n;
		foreach ( $t as $x ) {
			$have[ strtolower( $x ) ] = 1;
		}
	}
	return $out;
}
/**
 *  WooCommerce product page: the live price and stock of the product, read once at template_redirect.
 *
 * @return array|null Price, currency, stock and address, or null.
 */
function srl_af_wc_offer() {
	if ( ! function_exists( 'is_product' ) || ! function_exists( 'wc_get_product' ) || ! is_product() ) {
		return null;
	}
	$p = wc_get_product( get_queried_object_id() );
	if ( ! $p ) {
		return null;
	}
	$o    = array(
		'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
		'price'    => (string) $p->get_price(),
		'min'      => '',
		'max'      => '',
		'stock'    => (string) $p->get_stock_status(),
		'url'      => (string) get_permalink( $p->get_id() ),
	);
	$decs = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
	if ( $p->is_type( 'variable' ) && method_exists( $p, 'get_variation_price' ) ) {
		$o['min'] = (string) $p->get_variation_price( 'min' );
		$o['max'] = (string) $p->get_variation_price( 'max' );
	}
	foreach ( array( 'price', 'min', 'max' ) as $k ) {
		if ( '' !== $o[ $k ] && function_exists( 'wc_format_decimal' ) ) {
			$o[ $k ] = (string) wc_format_decimal( $o[ $k ], $decs );
		}
	}
	return $o;
}
/**
 *  Puts the live price and availability into the offers of Product nodes.
 *
 * @param array      $nodes Nodes.
 * @param array|null $o     Live offer.
 * @return array Nodes.
 */
function srl_af_schema_offer( array $nodes, $o ) {
	if ( ! is_array( $o ) || '' === $o['price'] ) {
		return $nodes;
	}
	$avail = array(
		'instock'     => 'https://schema.org/InStock',
		'outofstock'  => 'https://schema.org/OutOfStock',
		'onbackorder' => 'https://schema.org/BackOrder',
	);
	foreach ( $nodes as $i => $n ) {
		if ( ! in_array( 'product', array_map( 'strtolower', srl_af_types( $n ) ), true ) ) {
			continue;
		}
		$offers = isset( $n['offers'] ) && is_array( $n['offers'] ) ? $n['offers'] : array( '@type' => 'Offer' );
		$list   = isset( $offers['@type'] ) || ! isset( $offers[0] ) ? array( $offers ) : $offers;
		foreach ( $list as $j => $of ) {
			if ( ! is_array( $of ) ) {
				continue;
			}
			$agg = in_array( 'aggregateoffer', array_map( 'strtolower', srl_af_types( $of ) ), true );
			if ( $agg && '' !== $o['min'] ) {
				$of['lowPrice']  = $o['min'];
				$of['highPrice'] = $o['max'];
			} else {
				if ( ! isset( $of['@type'] ) ) {
					$of['@type'] = 'Offer';
				}
				$of['price'] = $o['price'];
			}
			if ( '' !== $o['currency'] ) {
				$of['priceCurrency'] = $o['currency'];
			}
			if ( isset( $avail[ $o['stock'] ] ) ) {
				$of['availability'] = $avail[ $o['stock'] ];
			}
			if ( empty( $of['url'] ) && '' !== $o['url'] ) {
				$of['url'] = $o['url'];
			}
			$list[ $j ] = $of;
		}
		$nodes[ $i ]['offers'] = isset( $offers['@type'] ) || ! isset( $offers[0] ) ? $list[0] : $list;
	}
	return $nodes;
}
/**
 *  WooCommerce prints its own Product JSON-LD in the footer (after Yoast's graph is built).
 *
 * @return bool True when WooCommerce prints a Product.
 */
function srl_af_wc_prints_product() {
	return function_exists( 'is_product' ) && is_product() && function_exists( 'WC' ) && isset( WC()->structured_data )
		&& false !== has_action( 'wp_footer', array( WC()->structured_data, 'output_structured_data' ) );
}
// Yoast SEO: our nodes go into Yoast's own graph (no second script).
add_filter(
	'wpseo_schema_graph',
	function ( $graph ) {
		try {
			$c = srl_af_current();
			if ( empty( $c['schema'] ) || ! is_array( $graph ) ) {
				return $graph;
			}
			$have = array();
			foreach ( $graph as $n ) {
				$have = array_merge( $have, srl_af_types( $n ) );
			}
			if ( srl_af_wc_prints_product() ) {
				$have[] = 'Product';
			}
			$nodes                         = srl_af_schema_dedupe( srl_af_schema_nodes( $c['schema'] ), $have );
			$nodes                         = srl_af_schema_offer( $nodes, isset( $GLOBALS['srl_af_ctx']['offer'] ) ? $GLOBALS['srl_af_ctx']['offer'] : null );
			$GLOBALS['srl_af_schema_done'] = true;
			return array_merge( $graph, $nodes );
		} catch ( \Throwable $e ) {
			return $graph;
		}
	},
	9999
);
/**
 *  Types of every JSON-LD block already in the page.
 *
 * @param string $html Page.
 * @return array Types.
 */
function srl_af_page_types( $html ) {
	$out = array();
	if ( ! preg_match_all( '~<script\b[^>]*\btype\s*=\s*["\']?application/ld\+json["\']?[^>]*>(.*?)</script\s*>~is', $html, $m ) ) {
		return $out;
	}
	foreach ( $m[1] as $js ) {
		$d = json_decode( trim( $js ), true );
		if ( ! is_array( $d ) ) {
			continue;
		}
		$list = isset( $d['@graph'] ) && is_array( $d['@graph'] ) ? $d['@graph'] : ( isset( $d['@type'] ) ? array( $d ) : $d );
		foreach ( (array) $list as $n ) {
			$out = array_merge( $out, srl_af_types( $n ) );
		}
	}
	return $out;
}

// ───────── the page HTML ─────────
// 1.2.2: a page that has a canonical, hreflang, schema or H1 fix is changed once, after the template has printed it.
// WordPress 6.9+: through the core template enhancement output buffer (filter wp_template_enhancement_output_buffer).
// Older WordPress (or the core buffer turned off): the template is wrapped (filter template_include) in includes/frame.php, which opens and closes
// its own buffer around the template. The plugin never leaves a buffer open.
add_action(
	'template_redirect',
	function () {
		try {
			$c = srl_af_current();
			if ( ! $c || ( empty( $c['canon'] ) && empty( $c['hrefl'] ) && empty( $c['schema'] ) && empty( $c['h1'] ) && empty( $c['link'] ) ) ) {
				return;
			}
			if ( is_404() || is_feed() || is_robots() || is_embed() || is_trackback() || ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
				return;
			}
			$GLOBALS['srl_af_ctx'] = array(
				'name'  => srl_af_page_name(),
				'offer' => empty( $c['schema'] ) ? null : srl_af_wc_offer(),
			);
			if ( function_exists( 'wp_should_output_buffer_template_for_enhancement' ) ) {
				add_filter( 'wp_template_enhancement_output_buffer', 'srl_af_page_html', 20 );
				if ( wp_should_output_buffer_template_for_enhancement() ) {
					return;
				}
				remove_filter( 'wp_template_enhancement_output_buffer', 'srl_af_page_html', 20 );   // The site turned the core buffer off.
			}
			add_filter( 'template_include', 'srl_af_frame', PHP_INT_MAX );
		} catch ( \Throwable $e ) {
			return;   // Fail open.
		}
	},
	9999
);
/**
 *  WordPress before 6.9: remembers the template and returns the wrapper that renders it.
 *
 * @param string $template Template chosen by WordPress and the theme.
 * @return string Template to load.
 */
function srl_af_frame( $template ) {
	if ( ! is_string( $template ) || '' === $template || ! is_file( $template ) ) {
		return $template;
	}
	$GLOBALS['srl_af_template'] = $template;
	return __DIR__ . '/frame.php';
}
/**
 *  The changed page, or the page as it was when nothing applies or anything fails.
 *
 * @param string $html Page.
 * @return string Page.
 */
function srl_af_page_html( $html ) {
	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}
	try {
		$c = srl_af_current();
		if ( ! $c || ! srl_af_is_html() ) {
			return $html;
		}
		$out = srl_af_apply_html( $html, $c, isset( $GLOBALS['srl_af_ctx'] ) ? $GLOBALS['srl_af_ctx'] : array() );
		return is_string( $out ) && '' !== $out ? $out : $html;
	} catch ( \Throwable $e ) {
		return $html;
	}
}
/**
 *  Name of the page from WordPress: post / product title, term name, archive title. '' when unknown.
 *
 * @return string Name.
 */
function srl_af_page_name() {
	$n = '';
	if ( is_singular() ) {
		$n = get_the_title( get_queried_object_id() );
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$n = single_term_title( '', false );
	} elseif ( is_post_type_archive() ) {
		$n = post_type_archive_title( '', false );
	} elseif ( is_home() && get_option( 'page_for_posts' ) ) {
		$n = get_the_title( (int) get_option( 'page_for_posts' ) );
	}
	return trim( html_entity_decode( wp_strip_all_tags( (string) $n ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}
/**
 *  The response is an HTML page (no other Content-Type was sent).
 *
 * @return bool True for HTML.
 */
function srl_af_is_html() {
	foreach ( headers_list() as $h ) {
		if ( 0 === stripos( $h, 'content-type:' ) ) {
			return false !== stripos( $h, 'text/html' );
		}
	}
	return true;
}
/**
 *  Applies canon, hrefl, schema (head) and h1 (body) to the page.
 *
 * @param string $html Page.
 * @param array  $c    Fixes.
 * @param array  $ctx  Name of the page and live offer.
 * @return string Page.
 */
function srl_af_apply_html( $html, array $c, array $ctx ) {
	$hp = stripos( $html, '</head>' );
	if ( false === $hp || false === stripos( $html, '<html' ) ) {
		return $html;
	}
	$head = substr( $html, 0, $hp );
	$rest = substr( $html, $hp );
	$add  = '';
	if ( ! empty( $c['canon'] ) ) {
		$tag = '<link rel="canonical" href="' . esc_url( $c['canon'] ) . '" />';
		$n   = 0;
		$new = preg_replace_callback(
			'~<link\b[^>]*\brel\s*=\s*["\']?\s*canonical\s*["\']?[^>]*>[ \t]*\n?~i',
			function () use ( &$n, $tag ) {
				++$n;
				return 1 === $n ? $tag . "\n" : '';
			},
			$head
		);
		if ( is_string( $new ) ) {
			$head = $new;
			if ( 0 === $n ) {
				$add .= $tag . "\n";
			}
		}
	}
	if ( ! empty( $c['hrefl'] ) ) {
		$pairs = srl_af_hreflang_pairs( $c['hrefl'] );
		if ( $pairs ) {
			$new = preg_replace( '~<link\b(?=[^>]*\bhreflang\s*=)(?=[^>]*\brel\s*=\s*["\']?\s*alternate\b)[^>]*>[ \t]*\n?~i', '', $head );
			if ( is_string( $new ) ) {
				$head = $new;
				foreach ( $pairs as $p ) {
					$add .= '<link rel="alternate" hreflang="' . esc_attr( $p[0] ) . '" href="' . esc_url( $p[1] ) . '" />' . "\n";
				}
			}
		}
	}
	if ( ! empty( $c['schema'] ) && empty( $GLOBALS['srl_af_schema_done'] ) ) {
		$nodes = srl_af_schema_dedupe( srl_af_schema_nodes( $c['schema'] ), srl_af_page_types( $html ) );
		$nodes = srl_af_schema_offer( $nodes, isset( $ctx['offer'] ) ? $ctx['offer'] : null );
		if ( $nodes ) {
			$json = wp_json_encode(
				array(
					'@context' => 'https://schema.org',
					'@graph'   => $nodes,
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			if ( is_string( $json ) && '' !== $json ) {
				$add .= srl_af_script_tag(
					$json,
					array(
						'type'  => 'application/ld+json',
						'class' => 'srl-schema',
					)
				) . "\n";
			}
		}
	}
	if ( ! empty( $c['h1'] ) ) {
		$name = isset( $ctx['name'] ) ? (string) $ctx['name'] : '';
		if ( '' === $name && preg_match( '~<title\b[^>]*>(.*?)</title>~is', $head, $tm ) ) {
			$t     = trim( html_entity_decode( wp_strip_all_tags( $tm[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$parts = preg_split( '/\s*[|·]\s*|\s+[—–-]\s+/u', $t );
			$name  = is_array( $parts ) ? trim( (string) $parts[0] ) : '';
		}
		$new = srl_af_h1( $rest, $c['h1'], $name );
		if ( is_string( $new ) ) {
			$rest = $new;
		}
	}
	if ( ! empty( $c['link'] ) && is_array( $c['link'] ) ) {
		$new = srl_af_links( $rest, $c['link'] );
		if ( is_string( $new ) ) {
			$rest = $new;
		}
	}
	return $head . $add . $rest;
}

// ───────── internal links (1.4.0) ─────────
/**
 *  Ranges [start, end] of all elements with this tag (the same tag nested inside is counted). $m is the masked HTML.
 *
 * @param string $m   Masked HTML.
 * @param string $tag Tag name.
 * @return array Ranges.
 */
function srl_af_tag_ranges( $m, $tag ) {
	$r = array();
	if ( ! preg_match_all( '~<(/?)' . $tag . '\b[^>]*>~i', $m, $x, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
		return $r;
	}
	$depth = 0;
	$start = 0;
	foreach ( $x as $y ) {
		if ( '/' === $y[1][0] ) {
			if ( $depth > 0 && 0 === --$depth ) {
				$r[] = array( $start, $y[0][1] + strlen( $y[0][0] ) );
			}
		} elseif ( 0 === $depth++ ) {
			$start = $y[0][1];
		}
	}
	return $r;
}
/**
 *  Internal links: [target address => anchor phrase]. The first place in the text of <body> where the phrase stands as whole words
 *  becomes a link to the target. Never inside links, buttons, headings, navigation, header, footer, side columns, forms or code;
 *  never across tags; nothing when the page already links to the target; at most 10 per page. Returns the changed HTML or null.
 *
 * @param string $html  Page from </head> on.
 * @param array  $links Target => anchor.
 * @return string|null Changed HTML or null.
 */
function srl_af_links( $html, array $links ) {
	if ( strlen( $html ) > 3000000 || false === stripos( $html, '<body' ) ) {
		return null;
	}
	$m = preg_replace_callback(
		array( '~<!--.*?-->~s', '~<(script|style|template|noscript|svg|textarea)\b.*?</\1\s*>~is' ),
		function ( $x ) {
			return str_repeat( ' ', strlen( $x[0] ) );
		},
		$html
	);
	if ( ! is_string( $m ) || strlen( $m ) !== strlen( $html ) ) {
		return null;
	}
	$bp = stripos( $m, '<body' );
	$m  = str_repeat( ' ', $bp ) . substr( $m, $bp );
	foreach ( array( 'a', 'button', 'header', 'nav', 'footer', 'aside', 'form', 'select', 'label', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figcaption', 'pre', 'code' ) as $tag ) {
		foreach ( srl_af_tag_ranges( $m, $tag ) as $r ) {
			$m = substr_replace( $m, str_repeat( ' ', $r[1] - $r[0] ), $r[0], $r[1] - $r[0] );
		}
	}
	$hrefs = array();
	if ( preg_match_all( '~<a\b[^>]*\shref\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $html, $x, PREG_SET_ORDER ) ) {
		foreach ( $x as $y ) {
			$hv = isset( $y[4] ) && '' !== $y[4] ? $y[4] : ( isset( $y[3] ) && '' !== $y[3] ? $y[3] : $y[2] );
			$hp = rtrim( (string) wp_parse_url( html_entity_decode( $hv, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), PHP_URL_PATH ), '/' );
			$hrefs[ '' === $hp ? '/' : $hp ] = 1;
		}
	}
	$t = preg_replace_callback(
		'~<[^>]*>~',
		function ( $x ) {
			return str_repeat( ' ', strlen( $x[0] ) );
		},
		$m
	);
	if ( ! is_string( $t ) || strlen( $t ) !== strlen( $html ) ) {
		return null;
	}
	$put = array();
	foreach ( array_slice( $links, 0, 10, true ) as $target => $anchor ) {
		$target = (string) $target;
		$anchor = trim( (string) $anchor );
		if ( '' === $anchor || false !== strpbrk( $anchor, '<>"' ) ) {
			continue;
		}
		$tp = rtrim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' );
		$tp = '' === $tp ? '/' : $tp;
		if ( isset( $hrefs[ $tp ] ) ) {
			continue;
		}
		$re = array();
		foreach ( preg_split( '/\s+/u', $anchor ) as $one ) {
			$re[] = str_replace( array( '&', "'" ), array( '(?:&|&amp;)', "(?:'|&\\#0?39;|&apos;|&\\#x27;)" ), preg_quote( $one, '~' ) );
		}
		if ( ! preg_match_all( '~(?<![\p{L}\p{N}&])' . implode( '(?:\s|&nbsp;|&\#160;)+', $re ) . '(?![\p{L}\p{N}])~iu', $t, $mm, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}
		foreach ( $mm[0] as $hit ) {
			$at  = $hit[1];
			$len = strlen( $hit[0] );
			$raw = substr( $html, $at, $len );
			if ( $raw !== $hit[0] || false !== strpos( $raw, '<' ) ) {
				continue;
			}
			$busy = false;
			foreach ( $put as $q ) {
				if ( $at < $q[0] + $q[1] && $q[0] < $at + $len ) {
					$busy = true;
					break;
				}
			}
			if ( $busy ) {
				continue;
			}
			$put[]          = array( $at, $len, '<a href="' . esc_url( $target ) . '">' . $raw . '</a>' );
			$hrefs[ $tp ] = 1;
			break;
		}
	}
	if ( ! $put ) {
		return null;
	}
	usort(
		$put,
		function ( $a, $b ) {
			return $b[0] - $a[0];
		}
	);
	foreach ( $put as $q ) {
		$html = substr_replace( $html, $q[2], $q[0], $q[1] );
	}
	return $html;
}
/**
 *  An inline <script>: through wp_get_inline_script_tag() (WordPress 5.7+), so CSP plugins can add their nonce.
 *
 * @param string $code Script.
 * @param array  $attr Attributes.
 * @return string Tag.
 */
function srl_af_script_tag( $code, array $attr = array() ) {
	if ( function_exists( 'wp_get_inline_script_tag' ) ) {
		return trim( wp_get_inline_script_tag( $code, $attr ) );
	}
	$a = '';
	foreach ( $attr as $k => $v ) {
		$a .= ' ' . $k . '="' . esc_attr( $v ) . '"';
	}
	return '<script' . $a . '>' . $code . '</script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- inline JSON-LD / 1 small inline script for WordPress < 5.7.
}

// ───────── H1 ─────────
/**
 *  Text for comparing names: no tags, entities, case, punctuation or extra spaces.
 *
 * @param string $s Text or HTML.
 * @return string Normalized text.
 */
function srl_af_norm( $s ) {
	$s = html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	$s = preg_replace( '/[\p{P}\p{S}]+/u', ' ', $s );
	return trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) );
}
/**
 *  [start, end] ranges of elements matched by $re in $html.
 *
 * @param string $re   Regular expression.
 * @param string $html HTML.
 * @return array Ranges.
 */
function srl_af_ranges( $re, $html ) {
	$r = array();
	if ( preg_match_all( $re, $html, $m, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $m[0] as $x ) {
			$r[] = array( $x[1], $x[1] + strlen( $x[0] ) );
		}
	}
	return $r;
}
/**
 * The offset is inside one of the ranges.
 *
 * @param int   $pos    Offset.
 * @param array $ranges Ranges.
 * @return bool True inside a range.
 */
function srl_af_in( $pos, array $ranges ) {
	foreach ( $ranges as $r ) {
		if ( $pos >= $r[0] && $pos < $r[1] ) {
			return true;
		}
	}
	return false;
}
/**
 *  New inner HTML of the heading: the escaped text; a link inside is kept (its text is replaced).
 *
 * @param string $inner Old inner HTML.
 * @param string $v     Text.
 * @return string New inner HTML.
 */
function srl_af_h1_inner( $inner, $v ) {
	if ( preg_match( '~<a\b[^>]*>~i', $inner, $m ) ) {
		return $m[0] . esc_html( $v ) . '</a>';
	}
	return esc_html( $v );
}
/**
 * The main heading (SPEC §3, h1). $html is the page from </head> on. Returns the changed HTML or null (no change).
 *  - one <h1>: its text becomes $v;
 *  - none: the element showing the page name becomes the heading without changing its look;
 *  - several: the one with the page name (or the first in <main>) gets $v, the others become <h2 data-srl-h1="1">
 *    and a small script gives them back the look of an h1.
 *
 * @param string $html Page from </head> on.
 * @param string $v    Heading text.
 * @param string $name Name of the page.
 * @return string|null Changed HTML or null.
 */
function srl_af_h1( $html, $v, $name ) {
	$bs = stripos( $html, '<body' );
	if ( false === $bs ) {
		return null;
	}
	// Template, noscript, svg, script, style, textarea are blanked out (same length) so their text never counts as markup.
	$mask = $html;
	foreach ( srl_af_ranges( '~<(template|noscript|svg|script|style|textarea)\b.*?</\1\s*>~is', $html ) as $r ) {
		$mask = substr_replace( $mask, str_repeat( ' ', $r[1] - $r[0] ), $r[0], $r[1] - $r[0] );
	}
	if ( ! preg_match_all( '~<h1\b([^>]*)>(.*?)</h1\s*>~is', $mask, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $bs ) ) {
		$m = array();
	}
	$h1 = array();
	foreach ( $m as $x ) {
		$h1[] = array(
			'pos'   => $x[0][1],
			'len'   => strlen( $x[0][0] ),
			'attr'  => $x[1][0],
			'inner' => substr( $html, $x[2][1], strlen( $x[2][0] ) ),
			'text'  => $x[2][0],
		);
	}
	$want  = srl_af_norm( $name );
	$main  = srl_af_ranges( '~<main\b.*?</main\s*>~is', $mask );
	$moved = false;
	if ( 1 === count( $h1 ) ) {
		$e    = $h1[0];
		$html = substr_replace( $html, '<h1' . $e['attr'] . '>' . srl_af_h1_inner( $e['inner'], $v ) . '</h1>', $e['pos'], $e['len'] );
	} elseif ( count( $h1 ) > 1 ) {
		$keep = -1;
		if ( '' !== $want ) {
			foreach ( $h1 as $i => $e ) {
				if ( srl_af_norm( $e['text'] ) === $want ) {
					$keep = $i;
					break;
				}
			}
		}
		if ( $keep < 0 ) {
			foreach ( $h1 as $i => $e ) {
				if ( srl_af_in( $e['pos'], $main ) ) {
					$keep = $i;
					break;
				}
			}
		}
		if ( $keep < 0 ) {
			$keep = 0;
		}
		for ( $i = count( $h1 ) - 1; $i >= 0; $i-- ) {   // From the end: earlier offsets stay valid.
			$e = $h1[ $i ];
			if ( $i === $keep ) {
				$rep = '<h1' . $e['attr'] . '>' . srl_af_h1_inner( $e['inner'], $v ) . '</h1>';
			} else {
				$rep   = '<h2' . $e['attr'] . ' data-srl-h1="1">' . $e['inner'] . '</h2>';
				$moved = true;
			}
			$html = substr_replace( $html, $rep, $e['pos'], $e['len'] );
		}
	} else {
		if ( '' === $want ) {
			return null;
		}
		$found = srl_af_h1_candidate( $mask, $bs, $want, $main );
		if ( ! $found ) {
			return null;
		}
		$inner = srl_af_h1_inner( substr( $html, $found['ipos'], $found['ilen'] ), $v );
		if ( 'p' === $found['tag'] || 'h' === $found['tag'][0] ) {
			// <h1> inside <p> or <h2>…<h6> is closed early by HTML parsers: the element itself becomes the h1, the script keeps its look.
			$rep   = '<h1' . $found['attr'] . ' data-srl-h1="' . esc_attr( $found['tag'] ) . '">' . $inner . '</h1>';
			$moved = true;
		} else {
			$rep = '<' . $found['tag'] . $found['attr'] . '><h1 class="srl-h1" style="all:unset">' . $inner . '</h1></' . $found['tag'] . '>';
		}
		$html = substr_replace( $html, $rep, $found['pos'], $found['len'] );
	}
	if ( $moved ) {
		$js   = srl_af_script_tag( 'document.querySelectorAll("[data-srl-h1]").forEach(function(e){var g=e.getAttribute("data-srl-h1"),t=document.createElement(g=="1"?"h1":g),s;t.className=e.className;t.style.cssText="position:absolute;visibility:hidden";e.parentNode.insertBefore(t,e);s=getComputedStyle(t);["fontSize","fontWeight","lineHeight","letterSpacing","textTransform","fontFamily","color","marginTop","marginBottom","textAlign"].forEach(function(k){e.style[k]=s[k]});t.remove()});', array( 'id' => 'srl-h1-js' ) );
		$end  = strripos( $html, '</body>' );
		$html = false === $end ? $html . $js : substr_replace( $html, $js . "\n", $end, 0 );
	}
	return $html;
}
/**
 * No <h1>: the first element (h2–h6, p, div, span, strong) whose text is the page name — searched in <main>, then
 * <article>, then the whole body outside header, nav, footer and aside. Elements with nested blocks are skipped,
 * and so are span/strong inside a paragraph (an h1 there would break the paragraph).
 *
 * @param string $mask Page with blanked scripts.
 * @param int    $bs   Offset of <body.
 * @param string $want Normalized name.
 * @param array  $main Ranges of <main>.
 * @return array|null Element or null.
 */
function srl_af_h1_candidate( $mask, $bs, $want, array $main ) {
	$art     = srl_af_ranges( '~<article\b.*?</article\s*>~is', $mask );
	$chrome  = srl_af_ranges( '~<(header|nav|footer|aside)\b.*?</\1\s*>~is', $mask );
	$side    = srl_af_ranges( '~<(nav|aside)\b.*?</\1\s*>~is', $mask );
	$regions = array(
		array( $main, $side ),
		array( $art, $side ),
		array( array( array( $bs, strlen( $mask ) ) ), $chrome ),
	);
	if ( ! preg_match_all( '~<(h[2-6]|p|div|span|strong)\b([^>]*)>~i', $mask, $open, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $bs ) ) {
		return null;
	}
	$cands = array();
	foreach ( array_slice( $open, 0, 4000 ) as $o ) {
		$tag   = strtolower( $o[1][0] );
		$pos   = $o[0][1];
		$after = $pos + strlen( $o[0][0] );
		if ( ! preg_match( '~\G(.{0,2000}?)</' . $tag . '\s*>~is', $mask, $cm, 0, $after ) ) {
			continue;
		}
		$inner = $cm[1];
		if ( preg_match( '~<(' . $tag . '|h[1-6]|p|div|section|article|header|footer|ul|ol|li|table|form|main|nav|aside)\b~i', $inner ) ) {
			continue;
		}
		if ( srl_af_norm( $inner ) !== $want ) {
			continue;
		}
		if ( ( 'span' === $tag || 'strong' === $tag ) && srl_af_in_p( $mask, $pos ) ) {
			continue;
		}
		$cands[] = array(
			'pos'  => $pos,
			'len'  => $after - $pos + strlen( $cm[0] ),
			'tag'  => $tag,
			'attr' => $o[2][0],
			'ipos' => $after,
			'ilen' => strlen( $inner ),
		);
	}
	foreach ( $regions as $rg ) {
		foreach ( $cands as $cd ) {
			if ( srl_af_in( $cd['pos'], $rg[0] ) && ! srl_af_in( $cd['pos'], $rg[1] ) ) {
				return $cd;
			}
		}
	}
	return null;
}
/**
 *  The position is inside an open <p>.
 *
 * @param string $html HTML.
 * @param int    $pos  Offset.
 * @return bool True inside a paragraph.
 */
function srl_af_in_p( $html, $pos ) {
	$before = substr( $html, 0, $pos );
	$open   = preg_match_all( '~<p[\s>]~i', $before, $mo, PREG_OFFSET_CAPTURE ) ? end( $mo[0] )[1] : -1;
	$close  = strripos( $before, '</p>' );
	return $open >= 0 && ( false === $close || $open > $close );
}
