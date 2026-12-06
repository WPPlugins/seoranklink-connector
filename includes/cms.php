<?php
/**
 * 1.2.0: "Write to WordPress" (SPEC §4). The account sends a list `w` in the answer to a signed sync; each entry is written
 * into the site's own field (SEO plugin field, image alt text, redirect plugin, post title) and the result goes back with
 * the next sync as `wd`. Nothing here runs in a visitor's request: srl_af_cms_run() is called only from srl_af_sync()
 * after the answer's HMAC signature was verified.
 *
 * @package SeoranklinkConnector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 *  Redirect plugin the site has: 'redirection' (John Godley's Redirection), 'rankmath' (Rank Math Redirections module) or ''.
 *
 * @return string redirection, rankmath or ''.
 */
function srl_af_redirect_plugin() {
	if ( class_exists( 'Red_Item' ) && defined( 'REDIRECTION_VERSION' ) ) {
		return 'redirection';
	}
	if ( class_exists( '\RankMath\Redirections\Redirection' ) && class_exists( '\RankMath\Helper' ) && \RankMath\Helper::is_module_active( 'redirections' ) ) {
		return 'rankmath';
	}
	return '';
}

/**
 *  Runs up to 50 writes, stores their results for the next sync and clears the page cache of the changed pages.
 *
 * @param array $writes Writes from the account.
 * @param array $conn   Connection.
 */
function srl_af_cms_run( array $writes, array $conn ) {
	$pend = get_option( SRL_AF_OPT_WD );
	$pend = is_array( $pend ) ? array_values( $pend ) : array();
	$have = array();
	foreach ( $pend as $x ) {
		if ( is_array( $x ) && isset( $x['i'] ) ) {
			$have[ (int) $x['i'] ] = true;
		}
	}
	$keys = array();
	$ok   = 0;
	foreach ( array_slice( array_values( $writes ), 0, 50 ) as $w ) {
		if ( ! is_array( $w ) || ! isset( $w['i'] ) || (int) $w['i'] <= 0 || isset( $have[ (int) $w['i'] ] ) ) {
			continue;   // Already done, waiting to be reported.
		}
		$i = (int) $w['i'];
		try {
			$r = srl_af_cms_write( $w, $conn );
		} catch ( \Throwable $e ) {
			$r = array(
				'ok' => 0,
				'e'  => 'error',
			);
		}
		if ( ! empty( $r['ok'] ) ) {
			++$ok;
			if ( isset( $w['u'] ) && is_string( $w['u'] ) ) {
				$keys[] = $w['u'];
			}
		}
		if ( isset( $r['o'] ) ) {
			$r['o'] = srl_af_cut( (string) $r['o'], 1000 );
		}
		$pend[]     = array( 'i' => $i ) + $r;
		$have[ $i ] = true;
	}
	if ( count( $pend ) > 300 ) {
		$pend = array_slice( $pend, -300 );   // The account repeats a write until it gets its result.
	}
	update_option( SRL_AF_OPT_WD, $pend, false );
	if ( $ok ) {
		$st = srl_af_state();
		srl_af_state_set( array( 'nw' => (int) ( isset( $st['nw'] ) ? $st['nw'] : 0 ) + $ok ) );
		srl_af_purge( $keys, (string) $conn['h'] );
	}
	if ( ! wp_next_scheduled( 'srl_af_cron_once' ) ) {
		wp_schedule_single_event( time() + 60, 'srl_af_cron_once' );   // Report the results soon.
	}
}

/**
 *  Plain text value of a write (title, desc, alt, h1).
 *
 * @param string $v   Value.
 * @param int    $max Characters.
 * @return string Plain text.
 */
function srl_af_cms_text( $v, $max ) {
	$v = trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_strip_all_tags( (string) $v ) ) );
	return srl_af_cut( $v, $max );
}

/**
 *  One write. Returns ['ok'=>1, 'f'=>field owner, 'o'=>old value] or ['ok'=>0, 'e'=>no_field|not_found|denied|error].
 *
 * @param array $w    One write.
 * @param array $conn Connection.
 * @return array Result.
 */
function srl_af_cms_write( array $w, array $conn ) {
	$k   = isset( $w['k'] ) && is_string( $w['k'] ) ? $w['k'] : '';
	$op  = isset( $w['o'] ) && 'restore' === $w['o'] ? 'restore' : 'set';
	$u   = isset( $w['u'] ) && is_string( $w['u'] ) ? $w['u'] : '';
	$url = isset( $w['url'] ) && is_string( $w['url'] ) ? trim( $w['url'] ) : '';
	$raw = isset( $w['v'] ) && is_scalar( $w['v'] ) ? (string) $w['v'] : '';
	$h   = (string) $conn['h'];
	$no  = array(
		'ok' => 0,
		'e'  => 'denied',
	);
	if ( ! in_array( $k, array( 'title', 'desc', 'alt', 'canon', 'redir', 'h1' ), true ) || 0 !== strpos( $u, $h . '/' ) || '' === srl_af_own_url( $url, $h ) ) {
		return $no;
	}
	// The value: plain text, or an address of this website for canonical / redirect ('' on restore = remove the value).
	if ( 'canon' === $k || 'redir' === $k ) {
		// 1.2.1: the old value on restore is also only an address of this website (as on OpenCart, PrestaShop and Drupal).
		$v = '' === trim( $raw ) ? '' : srl_af_own_url( $raw, $h );
		if ( '' !== trim( $raw ) && '' === $v ) {
			return $no;
		}
	} else {
		$v = srl_af_cms_text( $raw, 'desc' === $k ? 500 : 300 );
	}
	if ( 'set' === $op && '' === $v ) {
		return $no;
	}
	// 1.2.1: no variables of SEO plugin templates (%%var%%, %var(…)%, [token:…]) in a new title, description or heading: the plugin would replace them with hidden data.
	if ( 'set' === $op && in_array( $k, array( 'title', 'desc', 'h1' ), true ) && preg_match( '~%%[a-z_]+%%|%[a-z_]+(\([^)]*\))?%|\[[a-z_-]+:[^\]]+\]~i', $v ) ) {
		return $no;
	}
	if ( 'redir' === $k ) {
		// 1.2.1: a redirect plugin redirects always, not only when the page is missing — never for an address that is a live post, page or term.
		if ( 'set' === $op && srl_af_cms_object( $url ) ) {
			return $no;
		}
		return srl_af_cms_redirect( $url, $v );
	}
	if ( 'alt' === $k ) {
		$t = isset( $w['t'] ) && is_string( $w['t'] ) ? $w['t'] : '';
		return srl_af_cms_alt( $t, $v );
	}
	if ( 'h1' === $k && empty( $w['h1'] ) ) {
		return $no;   // The post title is changed only when the owner switched this on.
	}
	$obj = srl_af_cms_object( $url );
	if ( ! $obj ) {
		return array(
			'ok' => 0,
			'e'  => 'not_found',
		);
	}
	if ( 'h1' === $k ) {
		return srl_af_cms_h1( $obj, $v );
	}
	return srl_af_cms_seo_field( $obj, $k, $v );
}

/**
 *  A public post or term at this address: ['post', WP_Post] / ['term', WP_Term] / null.
 *
 * @param string $url Address of the page.
 * @return array|null [post|term, object] or null.
 */
function srl_af_cms_object( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$id   = (int) url_to_postid( $url );
	if ( ! $id && '/' === srl_af_path_key( $path ) && 'page' === get_option( 'show_on_front' ) ) {
		$id = (int) get_option( 'page_on_front' );
	}
	if ( ! $id && function_exists( 'wc_get_page_id' ) && srl_af_path_key( $path ) !== '/' ) {
		$shop = (int) wc_get_page_id( 'shop' );
		if ( $shop > 0 && srl_af_path_key( (string) wp_parse_url( (string) get_permalink( $shop ), PHP_URL_PATH ) ) === srl_af_path_key( $path ) ) {
			$id = $shop;
		}
	}
	if ( $id ) {
		$p = get_post( $id );
		if ( $p && 'publish' === $p->post_status && is_post_type_viewable( $p->post_type ) && '' === (string) $p->post_password ) {
			return array( 'post', $p );
		}
		return null;
	}
	$segs = array_values( array_filter( explode( '/', srl_af_path_key( $path ) ), 'strlen' ) );
	if ( ! $segs ) {
		return null;
	}
	$slug = sanitize_title( end( $segs ) );
	foreach ( get_taxonomies( array( 'public' => true ) ) as $tax ) {
		$t = get_term_by( 'slug', $slug, $tax );
		if ( ! $t || is_wp_error( $t ) ) {
			continue;
		}
		$link = get_term_link( $t );
		if ( is_wp_error( $link ) ) {
			continue;
		}
		if ( srl_af_path_key( (string) wp_parse_url( $link, PHP_URL_PATH ) ) === srl_af_path_key( $path ) ) {
			return array( 'term', $t );
		}
	}
	return null;
}

/**
 *  Meta keys of each SEO plugin: [post meta key, term meta key] by kind.
 *
 * @param string $plugin SEO plugin.
 * @param string $k      Kind.
 * @return array|null [post meta key, term meta key] or null.
 */
function srl_af_cms_keys( $plugin, $k ) {
	$map = array(
		'yoast'    => array(
			'title' => array( '_yoast_wpseo_title', 'wpseo_title' ),
			'desc'  => array( '_yoast_wpseo_metadesc', 'wpseo_desc' ),
			'canon' => array( '_yoast_wpseo_canonical', 'wpseo_canonical' ),
		),
		'rankmath' => array(
			'title' => array( 'rank_math_title', 'rank_math_title' ),
			'desc'  => array( 'rank_math_description', 'rank_math_description' ),
			'canon' => array( 'rank_math_canonical_url', 'rank_math_canonical_url' ),
		),
		'seopress' => array(
			'title' => array( '_seopress_titles_title', '_seopress_titles_title' ),
			'desc'  => array( '_seopress_titles_desc', '_seopress_titles_desc' ),
			'canon' => array( '_seopress_robots_canonical', '_seopress_robots_canonical' ),
		),
		'tsf'      => array(
			'title' => array( '_genesis_title', 'doctitle' ),
			'desc'  => array( '_genesis_description', 'description' ),
			'canon' => array( '_genesis_canonical_uri', 'canonical' ),
		),
		'aioseo'   => array(
			'title' => array( 'title', '' ),
			'desc'  => array( 'description', '' ),
			'canon' => array( 'canonical_url', '' ),
		),
	);
	return isset( $map[ $plugin ][ $k ] ) ? $map[ $plugin ][ $k ] : null;
}

/**
 * Writes title / desc / canon into the field of the active SEO plugin.
 *
 * @param array  $obj Post or term.
 * @param string $k   Kind.
 * @param string $v   Value ('' removes it).
 * @return array Result.
 */
function srl_af_cms_seo_field( array $obj, $k, $v ) {
	$plugin = srl_af_seo_plugin();
	$keys   = srl_af_cms_keys( $plugin, $k );
	$nf     = array(
		'ok' => 0,
		'e'  => 'no_field',
	);
	if ( ! $keys ) {
		return $nf;
	}
	if ( 'post' === $obj[0] ) {
		$id = (int) $obj[1]->ID;
		if ( 'aioseo' === $plugin ) {
			return srl_af_cms_aioseo( $id, $keys[0], $v );
		}
		$old = (string) get_post_meta( $id, $keys[0], true );
		if ( '' === $v ) {
			delete_post_meta( $id, $keys[0] );
		} else {
			update_post_meta( $id, $keys[0], wp_slash( $v ) );
		}
		clean_post_cache( $id );
		return array(
			'ok' => 1,
			'f'  => $plugin,
			'o'  => $old,
		);
	}
	// Terms.
	$t = $obj[1];
	if ( '' === $keys[1] ) {
		return $nf;   // AIOSEO keeps term fields only in its Pro version.
	}
	$tid = (int) $t->term_id;
	if ( 'yoast' === $plugin ) {
		if ( ! class_exists( 'WPSEO_Taxonomy_Meta' ) ) {
			return $nf;
		}
		$old = (string) WPSEO_Taxonomy_Meta::get_term_meta( $tid, $t->taxonomy, str_replace( 'wpseo_', '', $keys[1] ) );
		WPSEO_Taxonomy_Meta::set_value( $tid, $t->taxonomy, $keys[1], $v );
		// Yoast reads terms from its indexables: rebuilt on edited_term (its form handler listens to edit_term, not fired here).
		do_action( 'edited_term', $tid, (int) $t->term_taxonomy_id, $t->taxonomy, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook: the term's SEO fields were edited.
	} elseif ( 'tsf' === $plugin ) {
		$all = get_term_meta( $tid, 'autodescription-term-settings', true );
		$all = is_array( $all ) ? $all : array();
		$old = isset( $all[ $keys[1] ] ) ? (string) $all[ $keys[1] ] : '';
		if ( '' === $v ) {
			unset( $all[ $keys[1] ] );
		} else {
			$all[ $keys[1] ] = $v;
		}
		update_term_meta( $tid, 'autodescription-term-settings', $all );
	} else {
		$old = (string) get_term_meta( $tid, $keys[1], true );
		if ( '' === $v ) {
			delete_term_meta( $tid, $keys[1] );
		} else {
			update_term_meta( $tid, $keys[1], wp_slash( $v ) );
		}
	}
	clean_term_cache( $tid, $t->taxonomy );
	return array(
		'ok' => 1,
		'f'  => $plugin,
		'o'  => $old,
	);
}

/**
 *  All in One SEO keeps post fields in its own table (wp_aioseo_posts); its model is used when available.
 *
 * @param int    $id  Post ID.
 * @param string $col Column.
 * @param string $v   Value ('' removes it).
 * @return array Result.
 */
function srl_af_cms_aioseo( $id, $col, $v ) {
	if ( ! in_array( $col, array( 'title', 'description', 'canonical_url' ), true ) ) {
		return array(
			'ok' => 0,
			'e'  => 'no_field',
		);
	}
	if ( class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) && function_exists( 'aioseo' ) ) {
		$m       = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
		$old     = isset( $m->$col ) ? (string) $m->$col : '';
		$m->$col = '' === $v ? null : $v;
		$m->save();
		if ( isset( aioseo()->core->cache ) && method_exists( aioseo()->core->cache, 'clear' ) ) {
			aioseo()->core->cache->clear();
		}
		return array(
			'ok' => 1,
			'f'  => 'aioseo',
			'o'  => $old,
		);
	}
	global $wpdb;
	$table = $wpdb->prefix . 'aioseo_posts';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- AIOSEO's own table, its model is not loaded.
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
		return array(
			'ok' => 0,
			'e'  => 'no_field',
		);
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- AIOSEO's own table; $col is one of three fixed names (checked above).
	$old = $wpdb->get_var( $wpdb->prepare( "SELECT `$col` FROM `$table` WHERE post_id = %d", $id ) );
	if ( null === $old ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- AIOSEO's own table.
		$wpdb->insert(
			$table,
			array(
				'post_id' => $id,
				$col      => '' === $v ? null : $v,
				'created' => current_time( 'mysql', true ),
				'updated' => current_time( 'mysql', true ),
			)
		);
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- AIOSEO's own table.
		$wpdb->update(
			$table,
			array(
				$col      => '' === $v ? null : $v,
				'updated' => current_time( 'mysql', true ),
			),
			array( 'post_id' => $id )
		);
	}
	return array(
		'ok' => 1,
		'f'  => 'aioseo',
		'o'  => (string) $old,
	);
}

/**
 *  Main heading = the post title / term name (only when the owner switched this on).
 *
 * @param array  $obj Post or term.
 * @param string $v   New title.
 * @return array Result.
 */
function srl_af_cms_h1( array $obj, $v ) {
	if ( '' === $v ) {
		return array(
			'ok' => 0,
			'e'  => 'denied',   // A title is never removed.
		);
	}
	if ( 'post' === $obj[0] ) {
		$old = (string) $obj[1]->post_title;
		$r   = wp_update_post(
			wp_slash(
				array(
					'ID'         => (int) $obj[1]->ID,
					'post_title' => $v,
				)
			),
			true
		);
		if ( is_wp_error( $r ) || ! $r ) {
			return array(
				'ok' => 0,
				'e'  => 'error',
			);
		}
		return array(
			'ok' => 1,
			'f'  => 'post_title',
			'o'  => $old,
		);
	}
	$t   = $obj[1];
	$old = (string) $t->name;
	$r   = wp_update_term( (int) $t->term_id, $t->taxonomy, array( 'name' => $v ) );
	if ( is_wp_error( $r ) ) {
		return array(
			'ok' => 0,
			'e'  => 'error',
		);
	}
	return array(
		'ok' => 1,
		'f'  => 'term_name',
		'o'  => $old,
	);
}

/**
 *  Attachment of an image key (lower-case path without size suffix), or 0.
 *
 * @param string $t Image key.
 * @return int Attachment ID or 0.
 */
function srl_af_cms_attachment( $t ) {
	$t = (string) $t;
	if ( '' === $t || '/' !== $t[0] ) {
		return 0;
	}
	$hu = wp_parse_url( home_url( '/' ) );
	$id = (int) attachment_url_to_postid( ( isset( $hu['scheme'] ) ? $hu['scheme'] : 'https' ) . '://' . ( isset( $hu['host'] ) ? $hu['host'] : '' ) . $t );
	if ( $id ) {
		return $id;
	}
	// The key is lower-case and without "-scaled": compare with the stored file path in the same form.
	$up   = wp_get_upload_dir();
	$base = strtolower( rawurldecode( (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ) ) );
	if ( '' === $base || 0 !== strpos( $t, rtrim( $base, '/' ) . '/' ) ) {
		return 0;
	}
	$rel = ltrim( substr( $t, strlen( rtrim( $base, '/' ) ) ), '/' );
	$alt = preg_replace( '~(\.[a-z0-9]{2,5})$~', '-scaled$1', $rel );
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup inside a signed sync; core has no case-insensitive attachment search.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND LOWER(meta_value) IN (%s, %s) LIMIT 1", $rel, $alt ) );
}

/**
 *  Image alt text of the media library item.
 *
 * @param string $t Image key.
 * @param string $v Alt text ('' removes it).
 * @return array Result.
 */
function srl_af_cms_alt( $t, $v ) {
	$id = srl_af_cms_attachment( $t );
	if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
		return array(
			'ok' => 0,
			'e'  => 'not_found',
		);
	}
	$old = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
	if ( '' === $v ) {
		delete_post_meta( $id, '_wp_attachment_image_alt' );
	} else {
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $v ) );
	}
	clean_post_cache( $id );
	return array(
		'ok' => 1,
		'f'  => 'media',
		'o'  => $old,
	);
}

/**
 *  301 from the missing address $url to $to in the Redirection plugin or Rank Math ('' $to on restore = remove it).
 *
 * @param string $url Missing address.
 * @param string $to  Target ('' removes the redirect).
 * @return array Result.
 */
function srl_af_cms_redirect( $url, $to ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$path = '' === $path ? '/' : $path;
	$plug = srl_af_redirect_plugin();
	if ( '/' === $path || '' === $plug ) {
		return array(
			'ok' => 0,
			'e'  => '' === $plug ? 'no_field' : 'denied',
		);
	}
	if ( '' !== $to && srl_af_path_key( (string) wp_parse_url( $to, PHP_URL_PATH ) ) === srl_af_path_key( $path ) ) {
		return array(
			'ok' => 0,
			'e'  => 'denied',   // Would be a loop.
		);
	}
	if ( 'redirection' === $plug ) {
		return srl_af_cms_redirection( $path, $to );
	}
	return srl_af_cms_rankmath_redirect( $path, $to );
}
/**
 * Redirect in the Redirection plugin.
 *
 * @param string $path Missing path.
 * @param string $to   Target ('' removes the redirect).
 * @return array Result.
 */
function srl_af_cms_redirection( $path, $to ) {
	$old  = '';
	$item = null;
	foreach ( (array) Red_Item::get_for_matched_url( $path ) as $it ) {
		if ( is_object( $it ) && method_exists( $it, 'get_match_type' ) && 'url' === $it->get_match_type() && srl_af_path_key( $it->get_url() ) === srl_af_path_key( $path ) ) {
			$item = $it;
			$ad   = $it->get_action_data();
			$old  = is_string( $ad ) ? $ad : '';
			break;
		}
	}
	if ( '' === $to ) {
		if ( $item ) {
			$item->delete();
		}
		return array(
			'ok' => 1,
			'f'  => 'redirection',
			'o'  => $old,
		);
	}
	$details = array(
		'url'         => $path,
		'action_data' => array( 'url' => $to ),
		'action_type' => 'url',
		'action_code' => 301,
		'match_type'  => 'url',
		'title'       => 'SEORANKLINK',
		'group_id'    => srl_af_redirection_group(),
	);
	$r       = $item ? $item->update( $details ) : Red_Item::create( $details );
	if ( is_wp_error( $r ) || ! $details['group_id'] ) {
		return array(
			'ok' => 0,
			'e'  => 'error',
		);
	}
	return array(
		'ok' => 1,
		'f'  => 'redirection',
		'o'  => $old,
	);
}
/**
 *  Group 1 (Redirections) of the Redirection plugin, or its first WordPress group.
 *
 * @return int Group ID or 0.
 */
function srl_af_redirection_group() {
	if ( class_exists( 'Red_Group' ) ) {
		if ( Red_Group::get( 1 ) ) {
			return 1;
		}
		$all = Red_Group::get_all_for_module( 1 );
		if ( is_array( $all ) && $all ) {
			$g = reset( $all );
			return (int) ( is_array( $g ) && isset( $g['id'] ) ? $g['id'] : 0 );
		}
	}
	return 0;
}
/**
 * Redirect in Rank Math Redirections.
 *
 * @param string $path Missing path.
 * @param string $to   Target ('' removes the redirect).
 * @return array Result.
 */
function srl_af_cms_rankmath_redirect( $path, $to ) {
	$uri = trim( $path, '/' );
	$old = '';
	$cur = \RankMath\Redirections\DB::match_redirections( $uri );
	$id  = 0;
	if ( is_array( $cur ) && ! empty( $cur['id'] ) ) {
		$exact = false;
		foreach ( (array) maybe_unserialize( $cur['sources'] ) as $s ) {
			if ( is_array( $s ) && isset( $s['comparison'], $s['pattern'] ) && 'exact' === $s['comparison'] && trim( (string) $s['pattern'], '/' ) === $uri ) {
				$exact = true;
			}
		}
		if ( $exact ) {
			$id  = (int) $cur['id'];
			$old = (string) $cur['url_to'];
		}
	}
	if ( $id ) {
		\RankMath\Redirections\DB::delete( array( $id ) );
	}
	if ( '' !== $to ) {
		$r   = \RankMath\Redirections\Redirection::from(
			array(
				'sources'     => array(
					array(
						'pattern'    => $uri,
						'comparison' => 'exact',
					),
				),
				'url_to'      => $to,
				'header_code' => 301,
			)
		);
		$new = $r->save();
		if ( ! $new ) {
			return array(
				'ok' => 0,
				'e'  => 'error',
			);
		}
	}
	return array(
		'ok' => 1,
		'f'  => 'rankmath',
		'o'  => $old,
	);
}
