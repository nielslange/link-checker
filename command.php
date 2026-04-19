<?php
/**
 * Plugin Name: WP Link Checker (WP-CLI)
 * Description: WP-CLI command to validate internal links in post content against published content on this site (Polylang-aware).
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Internal link checker (Polylang-aware).
 *
 * @package WordPress
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Check internal links in post content against published content on this site via `url_to_postid()`.
 */
class Link_Checker {

	/**
	 * Site home URL (trailing slash).
	 *
	 * @var string
	 */
	private $home = '';

	/**
	 * Check internal links in post content.
	 *
	 * ## OPTIONS
	 *
	 * [--post-type=<types>]
	 * : Comma-separated post types to scan (default: post,page).
	 *
	 * [--lang=<lang>]
	 * : Limit scanned posts to a Polylang language slug.
	 *
	 * [--format=<format>]
	 * : table, csv, or json (default: table).
	 *
	 * [--dry-run]
	 * : List internal links that would be checked.
	 *
	 * [--only-broken]
	 * : Output only non-ok rows.
	 *
	 * [--progress]
	 * : Progress bar while scanning posts.
	 *
	 * [--show-edit]
	 * : Include the wp-admin edit URL for each source post (hidden by default).
	 *
	 * [--show-details]
	 * : Include machine-readable status code and message for each link (hidden by default).
	 *
	 * ## EXAMPLES
	 *
	 *     wp link-checker
	 *     wp link-checker --lang=de --only-broken
	 *     wp link-checker --format=json
	 *     wp link-checker --show-edit --only-broken
	 *     wp link-checker --show-details --only-broken
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		$this->home = home_url( '/' );

		$post_types = $this->parse_csv_arg( WP_CLI\Utils\get_flag_value( $assoc_args, 'post-type', 'post,page' ) );
		foreach ( $post_types as $pt ) {
			if ( ! post_type_exists( $pt ) ) {
				WP_CLI::error( sprintf( 'Unknown post type: %s', $pt ) );
			}
		}

		$lang = WP_CLI\Utils\get_flag_value( $assoc_args, 'lang', null );
		$lang = is_string( $lang ) ? trim( $lang ) : null;
		if ( '' === $lang ) {
			$lang = null;
		}

		if ( null !== $lang && function_exists( 'pll_languages_list' ) ) {
			$langs = pll_languages_list( array( 'fields' => 'slug' ) );
			if ( ! is_array( $langs ) || ! in_array( $lang, $langs, true ) ) {
				WP_CLI::error( sprintf( 'Unknown Polylang language slug: %s', $lang ) );
			}
		}

		$format        = WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$dry_run       = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$only_broken   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'only-broken', false );
		$show_progress = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'progress', false );
		$show_edit     = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'show-edit', false );
		$show_details  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'show-details', false );

		$posts = $this->get_posts( $post_types, $lang );
		if ( 'json' !== $format ) {
			WP_CLI::log( sprintf( 'Checking %d posts...', count( $posts ) ) );
		} else {
			fwrite( STDERR, sprintf( "Checking %d posts...\n", count( $posts ) ) );
		}

		$results = array();
		$bar       = null;
		if ( $show_progress && ! $dry_run && count( $posts ) > 0 ) {
			$bar = WP_CLI\Utils\make_progress_bar( 'Posts', count( $posts ) );
		}

		foreach ( $posts as $post ) {
			if ( null !== $bar ) {
				$bar->tick();
			}

			$links = $this->extract_hrefs( $post->post_content );

			foreach ( $links as $link ) {
				if ( $this->should_skip_href( $link ) ) {
					continue;
				}
				if ( ! $this->is_internal( $link ) ) {
					continue;
				}
				if ( $dry_run ) {
					WP_CLI::log( sprintf( 'Would check: %s (post #%d)', $link, $post->ID ) );
					continue;
				}

				$status = $this->check_internal( $link, $lang );

				$results[] = array(
					'post_id'   => $post->ID,
					'post_type' => $post->post_type,
					'permalink' => get_permalink( $post ),
					'edit'      => admin_url( 'post.php?post=' . (int) $post->ID . '&action=edit' ),
					'url'       => $link,
					'code'      => $status['code'],
					'message'   => $status['message'],
				);
			}
		}

		if ( null !== $bar ) {
			$bar->finish();
		}

		if ( $dry_run ) {
			return;
		}

		if ( $only_broken ) {
			$results = array_values(
				array_filter(
					$results,
					function ( $r ) {
						return 'ok' !== ( $r['code'] ?? '' );
					}
				)
			);
		}

		$broken = array_filter(
			$results,
			function ( $r ) {
				return 'ok' !== ( $r['code'] ?? '' );
			}
		);

		$display = array_map(
			function ( $r ) use ( $show_edit, $show_details ) {
				$row = array(
					'result'    => ( 'ok' === ( $r['code'] ?? '' ) ? '✅' : '❌' ),
					'post_id'   => $r['post_id'],
					'post_type' => $r['post_type'],
					'permalink' => $r['permalink'],
				);
				if ( $show_edit ) {
					$row['edit'] = $r['edit'];
				}
				$row['url'] = $r['url'];
				if ( $show_details ) {
					$row['code']    = $r['code'];
					$row['message'] = $r['message'];
				}
				return $row;
			},
			$results
		);

		$columns = array( 'result', 'post_id', 'post_type', 'permalink', 'url' );
		if ( $show_edit && $show_details ) {
			$columns = array( 'result', 'post_id', 'post_type', 'permalink', 'edit', 'url', 'code', 'message' );
		} elseif ( $show_edit ) {
			$columns = array( 'result', 'post_id', 'post_type', 'permalink', 'edit', 'url' );
		} elseif ( $show_details ) {
			$columns = array( 'result', 'post_id', 'post_type', 'permalink', 'url', 'code', 'message' );
		}

		if ( 'json' === $format ) {
			fwrite(
				STDOUT,
				wp_json_encode( $display, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"
			);
			fwrite( STDERR, sprintf( "%d broken link(s) found.\n", count( $broken ) ) );
		} else {
			WP_CLI\Utils\format_items(
				$format,
				$display,
				$columns
			);
			WP_CLI::log( sprintf( '%d broken link(s) found.', count( $broken ) ) );
		}

		if ( count( $broken ) > 0 ) {
			WP_CLI::halt( 1 );
		}

		if ( 'json' !== $format ) {
			WP_CLI::success( 'Link check finished.' );
		}
	}

	/**
	 * @param array<int, string> $post_types Post types to scan.
	 * @param string|null        $lang       Polylang slug or null.
	 * @return array<int, \WP_Post>
	 */
	private function get_posts( array $post_types, $lang ) {
		$args = array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		if ( null !== $lang && '' !== $lang ) {
			$args['lang'] = $lang;
		}
		return get_posts( $args );
	}

	/**
	 * @param string $value Comma-separated.
	 * @return array<int, string>
	 */
	private function parse_csv_arg( $value ) {
		if ( ! is_string( $value ) ) {
			return array();
		}
		$parts = array_map( 'trim', explode( ',', $value ) );
		return array_values( array_filter( $parts ) );
	}

	/**
	 * @return array<int, string>
	 */
	private function extract_hrefs( $content ) {
		if ( '' === $content || ! is_string( $content ) ) {
			return array();
		}
		$hrefs = array();
		if ( preg_match_all( '/href\s*=\s*(["\'])(.*?)\1/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$hrefs[] = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		$hrefs = array_map( 'trim', $hrefs );
		$hrefs = array_filter( $hrefs );
		return array_values( array_unique( $hrefs ) );
	}

	/**
	 * @param string $href Raw href.
	 */
	private function should_skip_href( $href ) {
		$href = trim( $href );
		if ( '' === $href || '#' === $href ) {
			return true;
		}
		if ( 0 === strpos( $href, '#' ) ) {
			return true;
		}
		$lower    = strtolower( $href );
		$prefixes = array( 'mailto:', 'tel:', 'sms:', 'fax:', 'javascript:', 'data:' );
		foreach ( $prefixes as $p ) {
			if ( 0 === strpos( $lower, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $href Raw href.
	 */
	private function is_internal( $href ) {
		$href = trim( $href );
		if ( '' === $href || '#' === $href || 0 === strpos( $href, '#' ) ) {
			return false;
		}
		$lower = strtolower( $href );
		if ( 0 === strpos( $lower, 'mailto:' ) || 0 === strpos( $lower, 'tel:' ) || 0 === strpos( $lower, 'javascript:' ) || 0 === strpos( $lower, 'data:' ) ) {
			return false;
		}
		if ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
			return true;
		}
		$absolute = $this->normalize_to_absolute_url( $href );
		if ( null === $absolute ) {
			return false;
		}
		$parsed = wp_parse_url( $absolute );
		$home_p = wp_parse_url( $this->home );
		if ( ! is_array( $parsed ) || ! is_array( $home_p ) || empty( $parsed['host'] ) || empty( $home_p['host'] ) ) {
			return false;
		}
		return $this->normalize_host( (string) $parsed['host'] ) === $this->normalize_host( (string) $home_p['host'] );
	}

	/**
	 * @param string      $href          Raw href.
	 * @param string|null $expected_lang Polylang slug when validating target language.
	 * @return array{code: string, message: string}
	 */
	private function check_internal( $href, $expected_lang ) {
		$absolute = $this->normalize_to_absolute_url( $href );
		if ( null === $absolute ) {
			return array(
				'code'    => 'skipped',
				'message' => 'Not an HTTP(S) link',
			);
		}

		if ( $this->urls_are_same_front_page( $this->without_fragment( $absolute ), $this->home ) ) {
			return array( 'code' => 'ok', 'message' => '' );
		}

		$path = (string) ( wp_parse_url( $absolute, PHP_URL_PATH ) ?? '/' );
		if ( $this->should_skip_path( $path ) ) {
			return array( 'code' => 'ok', 'message' => 'Skipped path' );
		}

		foreach ( $this->url_candidates( $absolute ) as $candidate ) {
			$post_id = url_to_postid( $candidate );
			if ( $post_id > 0 ) {
				$post = get_post( $post_id );
				if ( ! $post || 'publish' !== $post->post_status ) {
					return array(
						'code'    => 'broken',
						'message' => 'Post not published or missing',
					);
				}

				if ( null !== $expected_lang && '' !== $expected_lang ) {
					if ( function_exists( 'pll_get_post_language' ) ) {
						$actual_lang = pll_get_post_language( $post_id );
						if ( false !== $actual_lang && null !== $actual_lang && '' !== $actual_lang && $actual_lang !== $expected_lang ) {
							return array(
								'code'    => 'lang_mismatch',
								'message' => sprintf( "Expected lang '%s', got '%s'", $expected_lang, (string) $actual_lang ),
							);
						}
					}
				}

				return array( 'code' => 'ok', 'message' => '' );
			}
		}

		return array(
			'code'    => 'broken',
			'message' => 'No published content on this site matches this path (wrong slug or missing)',
		);
	}

	/**
	 * @param string $host Hostname.
	 */
	private function normalize_host( $host ) {
		$host = strtolower( $host );
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * @param string $href Raw href.
	 * @return string|null Absolute URL on this site, or null.
	 */
	private function normalize_to_absolute_url( $href ) {
		$href = trim( $href );
		if ( '' === $href ) {
			return null;
		}
		if ( 0 === strpos( $href, '//' ) ) {
			$scheme = is_ssl() ? 'https' : 'http';
			$href   = $scheme . ':' . $href;
		}
		if ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
			$href = home_url( $href );
		}
		$parsed = wp_parse_url( $href );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || ! in_array( strtolower( (string) $parsed['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$home_p = wp_parse_url( $this->home );
		if ( ! is_array( $home_p ) || empty( $home_p['host'] ) ) {
			return null;
		}
		$host = (string) ( $parsed['host'] ?? '' );
		if ( $this->normalize_host( $host ) !== $this->normalize_host( (string) $home_p['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		$port   = isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';
		$path   = $parsed['path'] ?? '/';
		$query  = isset( $parsed['query'] ) && '' !== $parsed['query'] ? '?' . $parsed['query'] : '';
		return $scheme . '://' . $host . $port . $path . $query;
	}

	/**
	 * @param string $url Full URL.
	 */
	private function without_fragment( $url ) {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) ) {
			return $url;
		}
		unset( $p['fragment'] );
		return $this->build_url( $p );
	}

	/**
	 * @param array<string, mixed> $parts Parsed URL parts.
	 */
	private function build_url( array $parts ) {
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$host   = $parts['host'] ?? '';
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$user   = $parts['user'] ?? '';
		$pass   = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$pass  .= ( '' !== $user || '' !== $pass ) ? '@' : '';
		$path   = $parts['path'] ?? '';
		$query  = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		return $scheme . $user . $pass . $host . $port . $path . $query;
	}

	/**
	 * @param string $url  URL without fragment.
	 * @param string $home Home URL.
	 */
	private function urls_are_same_front_page( $url, $home ) {
		$a = wp_parse_url( $url );
		$b = wp_parse_url( $home );
		if ( ! is_array( $a ) || ! is_array( $b ) ) {
			return false;
		}
		if ( $this->normalize_host( (string) ( $a['host'] ?? '' ) ) !== $this->normalize_host( (string) ( $b['host'] ?? '' ) ) ) {
			return false;
		}
		$path_a = $a['path'] ?? '/';
		$path_b = $b['path'] ?? '/';
		if ( '' === $path_a ) {
			$path_a = '/';
		}
		if ( '' === $path_b ) {
			$path_b = '/';
		}
		$path_a = user_trailingslashit( $path_a );
		$path_b = user_trailingslashit( $path_b );
		return rtrim( $path_a, '/' ) === rtrim( $path_b, '/' ) && ( ( $a['query'] ?? '' ) === ( $b['query'] ?? '' ) );
	}

	/**
	 * @param string $path URL path.
	 */
	private function should_skip_path( $path ) {
		$path = '/' . trim( $path, '/' );
		if ( '//' === $path ) {
			$path = '/';
		}
		$prefixes = array( '/wp-admin', '/wp-json', '/wp-includes', '/wp-content' );
		foreach ( $prefixes as $p ) {
			if ( 0 === strpos( $path . '/', $p . '/' ) ) {
				return true;
			}
		}
		if ( '/wp-login.php' === $path || 0 === strpos( $path . '/', '/wp-login.php/' ) ) {
			return true;
		}
		return '/xmlrpc.php' === $path || 0 === strpos( $path . '/', '/xmlrpc.php/' );
	}

	/**
	 * @param string $url Full URL.
	 * @return array<int, string>
	 */
	private function url_candidates( $url ) {
		$base = $this->without_fragment( $url );
		$list = array( $base );
		$parsed = wp_parse_url( $base );
		if ( ! is_array( $parsed ) ) {
			return $list;
		}
		$path = $parsed['path'] ?? '/';
		if ( '/' !== $path && '/' === substr( $path, -1 ) ) {
			$parsed['path'] = rtrim( $path, '/' );
			if ( '' === $parsed['path'] ) {
				$parsed['path'] = '/';
			}
			$list[] = $this->build_url( $parsed );
		} elseif ( '/' !== $path && '/' !== substr( $path, -1 ) ) {
			$parsed['path'] = trailingslashit( $path );
			$list[]         = $this->build_url( $parsed );
		}
		return array_values( array_unique( $list ) );
	}
}

WP_CLI::add_command( 'link-checker', new Link_Checker() );
