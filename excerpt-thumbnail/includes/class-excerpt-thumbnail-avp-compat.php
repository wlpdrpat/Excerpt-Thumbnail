<?php
/**
 * Cached-thumbnail compatibility for Automatic Video Posts 5.2.7.
 *
 * AVP's legacy renderer assumes image sizes are strings and can probe YouTube
 * before establishing that the requested post is a video. Replace only its
 * thumbnail filters; video content, imports and scheduling remain AVP's own.
 *
 * @package Excerpt_Thumbnail
 * @since 1.0.2
 */

defined( 'ABSPATH' ) || exit;

class Excerpt_Thumbnail_AVP_Compat {

	/** @var bool Whether replacement filters are already attached. */
	private $registered = false;

	/** @var int Blog whose AVP options were loaded into the global. */
	private $blog_id = 0;

	/**
	 * AVP registers its public callbacks at init priority zero.
	 * A second call on wp_loaded catches a renderer initialized later.
	 *
	 * @return void
	 */
	public function boot() {
		if ( is_admin() || wp_doing_cron() || ! class_exists( 'AYVPP_video', false ) ) {
			return;
		}

		$version = defined( 'AYVPP_VERSION' ) ? AYVPP_VERSION : '';
		$enabled = apply_filters( 'excerpt_thumbnail_avp_compatibility_enabled', '5.2.7' === $version, $version );
		if ( ! $enabled ) {
			return;
		}

		global $wp_filter;
		$methods = array(
			'has_post_thumbnail'  => 'filter_has_post_thumbnail',
			'post_thumbnail_size' => 'filter_thumbnail_size',
			'post_thumbnail_html' => 'thumbnail',
		);
		$removed = false;
		foreach ( $methods as $hook => $method ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && isset( $function[0], $function[1] ) && is_object( $function[0] )
						&& 'AYVPP_video' === get_class( $function[0] ) && $method === $function[1] ) {
						$removed = remove_filter( $hook, $function, $priority ) || $removed;
					}
				}
			}
		}

		if ( $removed && ! $this->registered ) {
			$this->blog_id = get_current_blog_id();
			add_filter( 'has_post_thumbnail', array( $this, 'has_post_thumbnail' ), 99, 3 );
			add_filter( 'post_thumbnail_html', array( $this, 'thumbnail_html' ), 0, 5 );
			$this->registered = true;
		}
	}

	/**
	 * Advertise only a real cached video fallback, using the explicit post.
	 *
	 * @param bool         $has          Native/previous thumbnail result.
	 * @param WP_Post|null $post         Requested post.
	 * @param int          $thumbnail_id Native attachment ID.
	 * @return bool
	 */
	public function has_post_thumbnail( $has, $post, $thumbnail_id ) {
		if ( $has || ! $this->remote_thumbnails_enabled() ) {
			return $has;
		}
		$post = get_post( $post );
		return $post && $this->cached_thumbnail_url( $post->ID ) ? true : $has;
	}

	/**
	 * Preserve native image HTML; never discover/download an image on rendering.
	 *
	 * @param string       $html         Existing image HTML.
	 * @param int          $post_id      Requested post ID.
	 * @param int          $thumbnail_id Native attachment ID.
	 * @param string|int[] $size         WordPress size name or dimensions.
	 * @param string|array $attr         Requested image attributes.
	 * @return string
	 */
	public function thumbnail_html( $html, $post_id, $thumbnail_id, $size, $attr ) {
		if ( '' !== $html || ! $this->remote_thumbnails_enabled() ) {
			return $html;
		}
		$url = $this->cached_thumbnail_url( $post_id );
		if ( '' === $url ) {
			return $html;
		}

		list( $width, $height ) = $this->dimensions( $size );
		if ( $width > 0 && $height > 0 ) {
			// Retain AVP's existing fixed-size, centered crop presentation.
			$style = sprintf(
				'box-sizing:border-box;width:%dpx;max-width:100%%;height:%dpx;background-image:url(%s);background-size:cover;background-position:center center;',
				$width,
				$height,
				wp_json_encode( $url, JSON_UNESCAPED_SLASHES )
			);
			return '<div class="excerpt-thumbnail-avp-fallback" style="' . esc_attr( $style ) . '"></div>';
		}

		// Full/unregistered/unconstrained sizes can use the image's intrinsic size
		// without a server-side image fetch or an invisible zero-height background.
		$attr = wp_parse_args( $attr );
		$attributes = array(
			'src'      => $url,
			'alt'      => isset( $attr['alt'] ) && is_scalar( $attr['alt'] ) ? $attr['alt'] : get_the_title( $post_id ),
			'class'    => isset( $attr['class'] ) && is_scalar( $attr['class'] ) ? $attr['class'] : 'wp-post-image excerpt-thumbnail-avp-fallback',
			'loading'  => 'lazy',
			'decoding' => 'async',
			'style'    => $height > 0 && 0 === $width ? 'max-width:100%;width:auto;height:' . $height . 'px;' : 'max-width:100%;height:auto;',
		);
		if ( $width > 0 ) {
			$attributes['width'] = $width;
		}
		if ( $height > 0 ) {
			$attributes['height'] = $height;
		}
		$parts = array();
		foreach ( $attributes as $name => $value ) {
			$parts[] = $name . '="' . ( 'src' === $name ? esc_url( $value ) : esc_attr( $value ) ) . '"';
		}
		return '<img ' . implode( ' ', $parts ) . ' />';
	}

	/** @return bool */
	private function remote_thumbnails_enabled() {
		global $ayvpp_options;
		$options = $ayvpp_options;
		if ( get_current_blog_id() !== $this->blog_id ) {
			// switch_to_blog() changes metadata/options, but not plugin globals.
			$network = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();
			if ( ! isset( $network['automatic-video-posts/init.php'] )
				&& ! in_array( 'automatic-video-posts/init.php', (array) get_option( 'active_plugins', array() ), true ) ) {
				return false;
			}
			$options = get_option( 'ayvpp_settings', array() );
		}
		return is_array( $options )
			&& isset( $options['thumbs_show'], $options['import_thumbnails'] )
			&& 1 === (int) $options['thumbs_show']
			&& 0 === (int) $options['import_thumbnails'];
	}

	/**
	 * WordPress caches these metadata reads; do not persist rendered HTML or use
	 * a global-post cache that could leak a different blog/post's video.
	 *
	 * @param int $post_id Requested post ID.
	 * @return string Validated cached URL, or empty when unavailable.
	 */
	private function cached_thumbnail_url( $post_id ) {
		$video_id = get_post_meta( $post_id, '_ayvpp_video', true );
		if ( ! is_string( $video_id ) || ! preg_match( '/^[A-Za-z0-9_-]{11}$/D', $video_id ) ) {
			return '';
		}
		$thumbnails = get_post_meta( $post_id, '_ayvpp_thumbs', true );
		if ( ! is_array( $thumbnails ) ) {
			return '';
		}
		foreach ( array( 'maxres', 'high', 'medium', 'default', 'standard' ) as $key ) {
			$url = isset( $thumbnails[ $key ] ) ? $thumbnails[ $key ] : '';
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] )
				|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] )
				|| ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
				|| ! in_array( strtolower( $parts['host'] ), array( 'i.ytimg.com', 'img.youtube.com' ), true ) ) {
				continue;
			}
			return esc_url_raw( preg_replace( '/^http:/i', 'https:', $url ), array( 'https' ) );
		}
		return '';
	}

	/**
	 * @param string|int[] $size Requested size.
	 * @return int[] Width/height; zero means unconstrained/intrinsic.
	 */
	private function dimensions( $size ) {
		if ( is_array( $size ) ) {
			$width  = $size[0] ?? 0;
			$height = $size[1] ?? 0;
		} else {
			$sizes = wp_get_registered_image_subsizes();
			$width  = is_string( $size ) && isset( $sizes[ $size ] ) ? $sizes[ $size ]['width'] : 0;
			$height = is_string( $size ) && isset( $sizes[ $size ] ) ? $sizes[ $size ]['height'] : 0;
		}
		return array(
			is_numeric( $width ) ? max( 0, (int) $width ) : 0,
			is_numeric( $height ) ? max( 0, (int) $height ) : 0,
		);
	}
}
