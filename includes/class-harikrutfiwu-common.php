<?php
/**
 * Common functions class for Featured Image with URL.
 *
 * @link       http://harikrut.com/
 * @since      1.0.0
 *
 * @package    HARIKRUTFIWU
 * @subpackage HARIKRUTFIWU/includes
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Common functions class for Featured Image with URL.
 *
 * @since      1.0.0
 */
class HARIKRUTFIWU_Common {
	/**
	 * Numeric IDs assigned to external gallery images during this request.
	 *
	 * @var array
	 */
	private $gallery_image_ids = array();

	/**
	 * External gallery image keys indexed by their temporary numeric IDs.
	 *
	 * @var array
	 */
	private $gallery_image_keys = array();

	/**
	 * Next candidate for an ID that fits in both PHP and the browser.
	 *
	 * @var int
	 */
	private $next_gallery_image_id = 2147483647;

	/**
	 * Highest post ID of each posts table (one per site on multisite), read once per request.
	 *
	 * @var array
	 */
	private $highest_post_ids = array();

	/**
	 * Whether external images are reported through WooCommerce image IDs.
	 *
	 * @var bool
	 */
	private $use_external_image_ids = true;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {

		add_filter( 'post_thumbnail_html', array( $this, 'harikrutfiwu_overwrite_thumbnail_with_url' ), 999, 5 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'harikrutfiwu_woo_structured_data_product_support' ), 99, 2 );
		add_filter( 'facebook_for_woocommerce_integration_prepare_product', array( $this, 'harikrutfiwu_facebook_for_woocommerce_support' ), 99, 2 );
		add_filter( 'shopzio_product_image_from_id', array( $this, 'harikrutfiwu_shopzio_product_image_url' ), 10, 2 );
		add_filter( 'woocommerce_store_api_cart_item_images', array( $this, 'harikrutfiwu_store_api_cart_item_images' ), 10, 2 );

		if ( ! is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			add_action( 'init', array( $this, 'harikrutfiwu_set_thumbnail_id_true' ) );
			add_filter( 'wp_get_attachment_image_src', array( $this, 'harikrutfiwu_replace_attachment_image_src' ), 10, 4 );
			add_filter( 'woocommerce_product_get_gallery_image_ids', array( $this, 'harikrutfiwu_set_customized_gallary_ids' ), 99, 2 );

			// Product Variation image Support.
			add_filter( 'woocommerce_available_variation', array( $this, 'harikrutfiwu_woocommerce_available_variation' ), 99, 3 );
			add_filter( 'render_block_woocommerce/product-gallery', array( $this, 'harikrutfiwu_product_gallery_variation_fallback' ), 10, 3 );
			add_filter( 'render_block_woocommerce/product-gallery', array( $this, 'harikrutfiwu_lazy_load_gallery_dialog' ) );
			add_filter( 'woocommerce_gallery_image_html_attachment_image_params', array( $this, 'harikrutfiwu_gallery_loading_attributes' ), 10, 4 );
		}

		// Add WooCommerce Product listable Thumbnail Support for Woo 3.5 or greater.
		add_action( 'admin_init', array( $this, 'harikrutfiwu_woo_thumb_support' ) );

		$options       = get_option( HARIKRUTFIWU_OPTIONS );
		$resize_images = isset( $options['harikrutfiwu_resize_images'] ) ? $options['harikrutfiwu_resize_images'] : false;
		if ( ! $resize_images ) {
			add_filter( 'harikrutfiwu_user_resized_images', '__return_false' );
		}

		// Fix the issue of images not appearing.
		// Solved here : https://wordpress.org/support/topic/doesnt-work-with-woocommerce-3-6-0/#post-11490338.
		add_filter( 'woocommerce_product_get_image_id', array( $this, 'harikrutfiwu_woocommerce_36_support' ), 99, 2 );
	}

	/**
	 * Fix getting the correct url for product image.
	 *
	 * @since 1.0.0
	 * @param int    $value   Image value.
	 * @param object $product WC Product.
	 * @return value
	 */
	public function harikrutfiwu_woocommerce_36_support( $value, $product ) {
		global $harikrutfiwu;
		if ( ! $this->use_external_image_ids ) {
			return $value;
		}
		$product_id = $product->get_id();
		if ( ! empty( $product_id ) && ! empty( $harikrutfiwu ) ) {
			$post_type  = get_post_type( $product_id );
			$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $product_id );
			if ( isset( $image_data['img_url'] ) && ! empty( $image_data['img_url'] ) ) {
				return $product_id;
			}
		}
		return $value;
	}

	/**
	 * Supply external featured images to the Mini-Cart, Cart and Checkout blocks.
	 *
	 * @param array $product_images Store API image objects.
	 * @param array $cart_item       Cart item data.
	 * @return array
	 */
	public function harikrutfiwu_store_api_cart_item_images( $product_images, $cart_item ) {
		$featured = $this->harikrutfiwu_get_store_api_featured_image( $cart_item['data'] ?? null );
		return $this->harikrutfiwu_prepend_store_api_image( $product_images, $featured );
	}

	/**
	 * Resolve the external featured image, including a variation's parent fallback.
	 *
	 * @param WC_Product|null $product Product instance.
	 * @return object|null
	 */
	private function harikrutfiwu_get_store_api_featured_image( $product ) {
		if ( ! $product instanceof WC_Product || $this->harikrutfiwu_is_disallow_posttype( 'product' ) ) {
			return null;
		}

		global $harikrutfiwu;
		$image_id   = $product->get_id();
		$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $image_id );
		if ( $product instanceof WC_Product_Variation ) {
			if ( $this->harikrutfiwu_is_disallow_posttype( 'product_variation' ) ) {
				$image_data = array();
			}
			if ( empty( $image_data['img_url'] ) && ! $product->get_image_id( 'edit' ) ) {
				$image_id   = $product->get_parent_id();
				$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $image_id );
			}
		}

		if ( empty( $image_data['img_url'] ) ) {
			return null;
		}

		return $this->harikrutfiwu_get_store_api_image( $image_id, $image_data['img_url'], get_the_title( $image_id ), $image_data['img_alt'] ?? '' );
	}

	/**
	 * Format an external image using the Store API image schema.
	 *
	 * @param int    $image_id  Image ID.
	 * @param string $image_url External image URL.
	 * @param string $name      Image name.
	 * @param string $alt       Alternative text.
	 * @return object|null
	 */
	private function harikrutfiwu_get_store_api_image( $image_id, $image_url, $name, $alt = '' ) {
		$image_url = esc_url_raw( $image_url );
		if ( ! wp_parse_url( $image_url, PHP_URL_HOST ) ) {
			return null;
		}

		$thumbnail = $image_url;
		if ( apply_filters( 'harikrutfiwu_user_resized_images', true ) ) {
			$thumbnail = $this->harikrutfiwu_resize_image_on_the_fly( $image_url, 'woocommerce_thumbnail' );
		}

		return (object) array(
			'id'               => (int) $image_id,
			'src'              => $image_url,
			'thumbnail'        => $thumbnail,
			'srcset'           => '',
			'sizes'            => '',
			'thumbnail_srcset' => '',
			'thumbnail_sizes'  => '',
			'name'             => $name,
			'alt'              => $alt,
		);
	}

	/**
	 * Keep an external featured image first without duplicating an existing entry.
	 *
	 * @param array       $product_images Store API image objects.
	 * @param object|null $featured       External featured image.
	 * @return array
	 */
	private function harikrutfiwu_prepend_store_api_image( $product_images, $featured ) {
		if ( ! $featured ) {
			return $product_images;
		}

		// Keep the featured image first and avoid duplicating an already resolved URL.
		foreach ( $product_images as $index => $image ) {
			$image = (object) $image;
			if ( (int) $image->id === $featured->id || $image->src === $featured->src ) {
				unset( $product_images[ $index ] );
			}
		}

		array_unshift( $product_images, $featured );

		return $product_images;
	}

	/**
	 * Supply external featured and gallery images to the Store API products routes.
	 *
	 * @param array      $product_images Store API image objects.
	 * @param WC_Product $product        Product instance.
	 * @return array
	 */
	public function harikrutfiwu_store_api_product_images( $product_images, $product ) {
		if ( $this->harikrutfiwu_is_disallow_posttype( 'product' ) ) {
			return $product_images;
		}

		$featured = $this->harikrutfiwu_get_store_api_featured_image( $product );
		if ( $product instanceof WC_Product_Variation && $this->harikrutfiwu_is_disallow_posttype( 'product_variation' ) ) {
			return $this->harikrutfiwu_prepend_store_api_image( $product_images, $featured );
		}

		$gallery_ids    = $this->harikrutfiwu_set_customized_gallary_ids( array(), $product );
		$gallery_images = array();
		foreach ( $gallery_ids as $gallery_id ) {
			$source = $this->harikrutfiwu_replace_attachment_image_src( false, $gallery_id, 'full', false );
			if ( ! empty( $source[0] ) ) {
				$image = $this->harikrutfiwu_get_store_api_image( $gallery_id, $source[0], $product->get_name() );
				if ( $image ) {
					$gallery_images[] = $image;
				}
			}
		}

		if ( ! $gallery_images ) {
			return $this->harikrutfiwu_prepend_store_api_image( $product_images, $featured );
		}

		// External galleries take precedence, as they do on the product page.
		if ( ! $featured ) {
			$featured_id = (int) $product->get_image_id();
			foreach ( $product_images as $image ) {
				if ( (int) ( (object) $image )->id === $featured_id ) {
					$featured = $image;
					break;
				}
			}
		}

		return $featured ? array_merge( array( $featured ), $gallery_images ) : $gallery_images;
	}

	/**
	 * Add filters for set '_thubmnail_id' true if post has external featured image.
	 *
	 * @since 1.0
	 * @return void
	 */
	public function harikrutfiwu_set_thumbnail_id_true() {
		global $harikrutfiwu;
		foreach ( $harikrutfiwu->admin->harikrutfiwu_get_posttypes() as $post_type ) {
			add_filter( "get_{$post_type}_metadata", array( $this, 'harikrutfiwu_set_thumbnail_true' ), 10, 4 );
		}
	}

	/**
	 * Set '_thubmnail_id' true if post has external featured image.
	 *
	 * @param mixed  $value     Meta Value.
	 * @param int    $object_id Object ID.
	 * @param string $meta_key  Meta Key.
	 * @param bool   $single    Single.
	 * @since 1.0
	 * @return mixed
	 */
	public function harikrutfiwu_set_thumbnail_true( $value, $object_id, $meta_key, $single ) {
		global $harikrutfiwu;
		$post_type = get_post_type( $object_id );
		if ( $this->harikrutfiwu_is_disallow_posttype( $post_type ) ) {
			return $value;
		}

		if ( '_thumbnail_id' === $meta_key && $this->use_external_image_ids ) {
			$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $object_id );
			if ( isset( $image_data['img_url'] ) && ! empty( $image_data['img_url'] ) ) {
				if ( 'product_variation' === $post_type ) {
					if ( ! is_admin() ) {
						return $object_id;
					} else {
						return $value;
					}
				}
				return $object_id;
			}
		}
		return $value;
	}

	/**
	 * Get Overwrited Post Thumbnail HTML with External Image URL
	 *
	 * @param string $html          Post Thumbnail HTML.
	 * @param int    $post_id       Post ID.
	 * @param int    $post_image_id Post Image ID.
	 * @param string $size          Image Size.
	 * @param array  $attr          Image Attributes.
	 * @since 1.0.0
	 * @return string
	 */
	public function harikrutfiwu_overwrite_thumbnail_with_url( $html, $post_id, $post_image_id, $size, $attr ) {
		global $harikrutfiwu;
		if ( $this->harikrutfiwu_is_disallow_posttype( get_post_type( $post_id ) ) ) {
			return $html;
		}

		if ( is_singular( 'product' ) && ( 'product' === get_post_type( $post_id ) || 'product_variation' === get_post_type( $post_id ) ) ) {
			return $html;
		}

		$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $post_id );

		if ( ! empty( $image_data['img_url'] ) ) {
			$image_url = $image_data['img_url'];

			// Run Photon Resize Magic.
			if ( apply_filters( 'harikrutfiwu_user_resized_images', true ) ) {
				$image_url = $this->harikrutfiwu_resize_image_on_the_fly( $image_url, $size );
			}

			// Preserve core loading, decoding, dimensions and theme attributes.
			if ( class_exists( 'WP_HTML_Tag_Processor' ) && $html ) {
				$processor = new WP_HTML_Tag_Processor( $html );
				if ( $processor->next_tag( 'IMG' ) && $processor->get_attribute( 'src' ) === $image_url ) {
					// Core fills these in from the registered image size, not from the external image.
					$processor->remove_attribute( 'width' );
					$processor->remove_attribute( 'height' );
					$processor->set_attribute( 'alt', $image_data['img_alt'] ?? '' );
					$processor->add_class( 'external-img' );
					$processor->add_class( 'wp-post-image' );
					return $processor->get_updated_html();
				}
			}

			$attr      = wp_parse_args( $attr );
			$image_alt = ( $image_data['img_alt'] ) ? 'alt="' . esc_attr( $image_data['img_alt'] ) . '"' : '';
			$classes   = 'external-img wp-post-image ';
			$classes  .= ( isset( $attr['class'] ) ) ? $attr['class'] : '';
			$style     = ( isset( $attr['style'] ) ) ? 'style="' . esc_attr( $attr['style'] ) . '"' : '';

			$main_image = is_singular() && get_queried_object_id() === $post_id;
			$loading    = $attr['loading'] ?? ( $main_image || ! wp_lazy_loading_enabled( 'img', 'wp_get_attachment_image' ) ? 'eager' : 'lazy' );
			$priority   = $attr['fetchpriority'] ?? '';
			if ( 'high' === $priority && 'lazy' === $loading ) {
				$loading = 'eager';
			}
			$loading  = in_array( $loading, array( 'lazy', 'eager' ), true ) ? ' loading="' . esc_attr( $loading ) . '"' : '';
			$priority = in_array( $priority, array( 'high', 'low', 'auto' ), true ) ? ' fetchpriority="' . esc_attr( $priority ) . '"' : '';
			$html     = sprintf( '<img src="%s" %s class="%s" %s%s%s decoding="async" />', esc_url( $image_url ), $image_alt, esc_attr( $classes ), $style, $loading, $priority );
		}
		return $html;
	}

	/**
	 * Get Resized Image URL based on main Image URL & size
	 *
	 * @since 1.0.0
	 * @param string $image_url Full image URL.
	 * @param string $size      Image Size.
	 *
	 * @return string
	 */
	public function harikrutfiwu_resize_image_on_the_fly( $image_url, $size = 'full' ) {
		if ( 'full' === $size || empty( $image_url ) ) {
			return $image_url;
		}

		if ( ! class_exists( 'Jetpack_PostImages' ) || ! defined( 'JETPACK__VERSION' ) ) {
			return $image_url;
		}

		/**
		 * Photon doesn't support query strings so we ignore image url with query string.
		 */
		$parsed = wp_parse_url( $image_url );
		if ( isset( $parsed['query'] ) && ! empty( $parsed['query'] ) ) {
			return $image_url;
		}

		$image_size = $this->harikrutfiwu_get_image_size( $size );

		if ( ! empty( $image_size ) && ! empty( $image_size['width'] ) ) {
			$width  = (int) $image_size['width'];
			$height = (int) $image_size['height'];

			if ( $width < 1 || $height < 1 ) {
				return $image_url;
			}

			// If WPCOM hosted image use native transformations.
			$img_host = wp_parse_url( $image_url, PHP_URL_HOST );
			if ( '.files.wordpress.com' === substr( $img_host, -20 ) ) {
				return add_query_arg(
					array(
						'w'    => $width,
						'h'    => $height,
						'crop' => 1,
					),
					set_url_scheme( $image_url )
				);
			}

			// Use Photon magic.
			if ( function_exists( 'jetpack_photon_url' ) ) {
				if ( isset( $image_size['crop'] ) && 1 === (int) $image_size['crop'] ) {
					return jetpack_photon_url( $image_url, array( 'resize' => "$width,$height" ) );
				} else {
					return jetpack_photon_url( $image_url, array( 'fit' => "$width,$height" ) );
				}
			}
		}

		// Return it.
		return $image_url;
	}

	/**
	 * Get size information for all currently-registered image sizes.
	 *
	 * @global $_wp_additional_image_sizes
	 * @uses   get_intermediate_image_sizes()
	 * @return array $sizes Data for all currently-registered image sizes.
	 */
	public function harikrutfiwu_get_image_sizes() {
		global $_wp_additional_image_sizes;
		$sizes = array();
		foreach ( get_intermediate_image_sizes() as $_size ) {
			if ( in_array( $_size, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
				$sizes[ $_size ]['width']  = get_option( "{$_size}_size_w" );
				$sizes[ $_size ]['height'] = get_option( "{$_size}_size_h" );
				$sizes[ $_size ]['crop']   = (bool) get_option( "{$_size}_crop" );
			} elseif ( isset( $_wp_additional_image_sizes[ $_size ] ) ) {
				$sizes[ $_size ] = array(
					'width'  => $_wp_additional_image_sizes[ $_size ]['width'],
					'height' => $_wp_additional_image_sizes[ $_size ]['height'],
					'crop'   => $_wp_additional_image_sizes[ $_size ]['crop'],
				);
			}
		}
		return $sizes;
	}

	/**
	 * Get WC gallary data.
	 *
	 * @param  int $post_id Post ID.
	 * @since 1.0
	 * @return array
	 */
	public function harikrutfiwu_get_wcgallary_meta( $post_id ) {
		$gallary_images = get_post_meta( $post_id, HARIKRUTFIWU_WCGALLARY, true );

		// Compatibility with "Featured Image by URL" plugin.
		if ( empty( $gallary_images ) ) {
			$old_gallary_images = get_post_meta( $post_id, '_knawatfibu_wcgallary', true );
			if ( ! empty( $old_gallary_images ) ) {
				$gallary_images = $old_gallary_images;
				update_post_meta( $post_id, HARIKRUTFIWU_WCGALLARY, $old_gallary_images );
			}
		}

		// Normalize legacy URL lists.
		$need_update = false;
		if ( is_string( $gallary_images ) && '' !== $gallary_images ) {
			$gallary_images = array_map(
				static function ( $url ) {
					return array( 'url' => trim( $url ) );
				},
				explode( ',', $gallary_images )
			);
			$need_update    = true;
		}

		// Look up the real size of images saved without one the first time they are read, and keep it.
		if ( is_array( $gallary_images ) ) {
			foreach ( $gallary_images as $key => $gallary_image ) {
				if ( is_array( $gallary_image ) && ! isset( $gallary_image['width'] ) && ! empty( $gallary_image['url'] ) ) {
					$imagesizes                       = $this->get_image_sizes( $gallary_image['url'] );
					$gallary_images[ $key ]['width']  = isset( $imagesizes[0] ) ? $imagesizes[0] : '';
					$gallary_images[ $key ]['height'] = isset( $imagesizes[1] ) ? $imagesizes[1] : '';
					$need_update                      = true;
				}
			}
			if ( $need_update ) {
				update_post_meta( $post_id, HARIKRUTFIWU_WCGALLARY, $gallary_images );
			}
		}
		return $gallary_images;
	}

	/**
	 * Provide numeric gallery IDs that WooCommerce can resolve to external images.
	 *
	 * @param  array  $value   Default product gallery IDs.
	 * @param  object $product WC Product.
	 *
	 * @return array
	 */
	public function harikrutfiwu_set_customized_gallary_ids( $value, $product ) {

		if ( ! $this->use_external_image_ids || $this->harikrutfiwu_is_disallow_posttype( 'product' ) ) {
			return $value;
		}

		$product_id = $product->get_id();
		if ( empty( $product_id ) ) {
			return $value;
		}
		$gallery_images = $this->harikrutfiwu_get_wcgallary_meta( $product_id );
		if ( ! empty( $gallery_images ) ) {
			$gallery_ids = array();
			foreach ( $gallery_images as $index => $gallery_image ) {
				if ( empty( $gallery_image['url'] ) ) {
					continue;
				}
				$image_key = '_harikrutfiwu_wcgallary__' . $index . '__' . $product_id;
				if ( ! isset( $this->gallery_image_ids[ $image_key ] ) ) {
					// WooCommerce normalizes these IDs to integers. Reserve an unused post ID.
					$image_id                              = $this->harikrutfiwu_reserve_gallery_image_id();
					$this->gallery_image_ids[ $image_key ] = $image_id;
					$this->gallery_image_keys[ $image_id ] = $image_key;
				}
				$gallery_ids[] = $this->gallery_image_ids[ $image_key ];
			}
			return $gallery_ids ? $gallery_ids : $value;
		}
		return $value;
	}

	/**
	 * Reserve a numeric ID that no post uses, counting down from the largest 32-bit integer.
	 *
	 * Reads the highest post ID once per request instead of looking up every candidate ID,
	 * because WordPress does not cache lookups of posts that do not exist.
	 *
	 * @return int
	 */
	private function harikrutfiwu_reserve_gallery_image_id() {
		global $wpdb;
		if ( ! isset( $this->highest_post_ids[ $wpdb->posts ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per request; the result is kept on this object.
			$this->highest_post_ids[ $wpdb->posts ] = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
		}
		$highest_post_id = $this->highest_post_ids[ $wpdb->posts ];
		do {
			$image_id = $this->next_gallery_image_id--;
		} while ( $image_id <= $highest_post_id && get_post( $image_id ) );
		return $image_id;
	}

	/**
	 * Turn reporting external images through WooCommerce image IDs on or off.
	 *
	 * While it is off, products report only their Media Library featured and gallery image IDs.
	 *
	 * @param bool $enabled Whether to report external images through image IDs.
	 * @return bool The previous setting.
	 */
	public function harikrutfiwu_use_external_image_ids( $enabled ) {
		$previous                     = $this->use_external_image_ids;
		$this->use_external_image_ids = (bool) $enabled;
		return $previous;
	}

	/**
	 * Get image src if attachement id contains '_harikrutfiwu_wcgallary' or '_harikrutfiwu_fimage_url'
	 *
	 * @uses   get_image_sizes()
	 * @param  string $image         Image Src.
	 * @param  int    $attachment_id Attachment ID.
	 * @param  string $size          Size.
	 * @param  string $icon          Icon.
	 *
	 * @return bool|array|string $image Image Src
	 */
	public function harikrutfiwu_replace_attachment_image_src( $image, $attachment_id, $size, $icon ) {
		global $harikrutfiwu;
		$attachment_id = $this->gallery_image_keys[ $attachment_id ] ?? $attachment_id;
		if ( false !== strpos( $attachment_id, '_harikrutfiwu_wcgallary' ) ) {
			$attachment = explode( '__', $attachment_id );
			$image_num  = $attachment[1];
			$product_id = $attachment[2];
			if ( $product_id > 0 ) {

				$gallery_images = $harikrutfiwu->common->harikrutfiwu_get_wcgallary_meta( $product_id );
				if ( ! empty( $gallery_images ) ) {
					if ( ! isset( $gallery_images[ $image_num ]['url'] ) ) {
						return false;
					}
					$url = $gallery_images[ $image_num ]['url'];

					if ( apply_filters( 'harikrutfiwu_user_resized_images', true ) ) {
						$url = $harikrutfiwu->common->harikrutfiwu_resize_image_on_the_fly( $url, $size );
					}
					$image_size = $harikrutfiwu->common->harikrutfiwu_get_image_size( $size );
					if ( $url ) {
						if ( $image_size ) {
							if ( ! isset( $image_size['crop'] ) ) {
								$image_size['crop'] = '';
							}
							return array(
								$url,
								$image_size['width'],
								$image_size['height'],
								$image_size['crop'],
							);
						} else {
							if ( ! empty( $gallery_images[ $image_num ]['width'] ) && ! empty( $gallery_images[ $image_num ]['height'] ) ) {
								return array( $url, $gallery_images[ $image_num ]['width'], $gallery_images[ $image_num ]['height'], false );
							} else {
								return array( $url, 800, 600, false );
							}
						}
					}
				}
			}
		}

		if ( is_numeric( $attachment_id ) && $attachment_id > 0 ) {
			$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $attachment_id, true );

			if ( isset( $image_data['img_url'] ) && ! empty( $image_data['img_url'] ) ) {

				$image_url = $image_data['img_url'];
				$width     = isset( $image_data['width'] ) ? $image_data['width'] : '';
				$height    = isset( $image_data['height'] ) ? $image_data['height'] : '';

				// Run Photon Resize Magic.
				if ( apply_filters( 'harikrutfiwu_user_resized_images', true ) ) {
					$image_url = $harikrutfiwu->common->harikrutfiwu_resize_image_on_the_fly( $image_url, $size );
				}

				$image_size = $harikrutfiwu->common->harikrutfiwu_get_image_size( $size );
				if ( $image_url ) {
					if ( $image_size ) {
						if ( ! isset( $image_size['crop'] ) ) {
							$image_size['crop'] = '';
						}
						return array(
							$image_url,
							$image_size['width'],
							$image_size['height'],
							$image_size['crop'],
						);
					} else {
						if ( ! empty( $width ) && ! empty( $height ) ) {
							return array( $image_url, $width, $height, false );
						}
						return array( $image_url, 800, 600, false );
					}
				}
			}
		}

		return $image;
	}

	/**
	 * Get size information for a specific image size.
	 *
	 * @uses   get_image_sizes()
	 * @param  string $size The image size for which to retrieve data.
	 * @return bool|array $size Size data about an image size or false if the size doesn't exist.
	 */
	public function harikrutfiwu_get_image_size( $size ) {
		$sizes = $this->harikrutfiwu_get_image_sizes();

		if ( is_array( $size ) ) {
			$woo_size           = array();
			$woo_size['width']  = $size[0];
			$woo_size['height'] = $size[1];
			return $woo_size;
		}
		if ( isset( $sizes[ $size ] ) ) {
			return $sizes[ $size ];
		}

		return false;
	}

	/**
	 * Get if Is current posttype is active to show featured image by url or not.
	 *
	 * @param  string $posttype Post type.
	 * @return bool
	 */
	public function harikrutfiwu_is_disallow_posttype( $posttype ) {
		$options            = get_option( HARIKRUTFIWU_OPTIONS );
		$disabled_posttypes = isset( $options['harikrutfiwu_disabled_posttypes'] ) ? $options['harikrutfiwu_disabled_posttypes'] : array();

		return in_array( $posttype, $disabled_posttypes, true );
	}

	/**
	 * Add WooCommerce Product listable Thumbnail Support for Woo 3.5 or greater
	 *
	 * @since 1.0
	 * @return void
	 */
	public function harikrutfiwu_woo_thumb_support() {
		global $pagenow;
		if ( 'edit.php' === $pagenow ) {
			global $typenow;
			if ( 'product' === $typenow && isset( $_GET['post_type'] ) && 'product' === sanitize_text_field( wp_unslash( $_GET['post_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				add_filter( 'wp_get_attachment_image_src', array( $this, 'harikrutfiwu_replace_attachment_image_src' ), 10, 4 );
			}
		}
	}

	/**
	 * Add Support for WooCommerce Product Structured Data.
	 *
	 * @since 1.0
	 * @param array  $markup  Structured Data Markup.
	 * @param object $product WC Product.
	 * @return array $markup
	 */
	public function harikrutfiwu_woo_structured_data_product_support( $markup, $product ) {
		if ( isset( $markup['image'] ) && empty( $markup['image'] ) ) {
			global $harikrutfiwu;
			$product_id = $product->get_id();
			if ( ! $this->harikrutfiwu_is_disallow_posttype( 'product' ) && $product_id > 0 ) {
				$image_data = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $product_id );
				if ( ! empty( $image_data ) && isset( $image_data['img_url'] ) && ! empty( $image_data['img_url'] ) ) {
					$markup['image'] = $image_data['img_url'];
				}
			}
		}
		return $markup;
	}

	/**
	 * Add support for "Facebook for WooCommerce" plugin.
	 *
	 * @param array $product_data Product data for Facebook feed.
	 * @param int   $product_id   Product ID.
	 * @return array $product_data Altered product data for Facebook feed.
	 */
	public function harikrutfiwu_facebook_for_woocommerce_support( $product_data, $product_id ) {
		if ( empty( $product_data ) || empty( $product_id ) ) {
			return $product_data;
		}

		global $harikrutfiwu;
		// Product Image.
		$product_image = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $product_id );
		if ( isset( $product_image['img_url'] ) && ! empty( $product_image['img_url'] ) ) {
			$product_data['image_url'] = $product_image['img_url'];
			$image_override            = get_post_meta( $product_id, 'fb_product_image', true );
			if ( ! empty( $image_override ) ) {
				$product_data['image_url'] = $image_override;
			}
		}

		// Product Gallery Images.
		$product_gallery_images = $harikrutfiwu->common->harikrutfiwu_get_wcgallary_meta( $product_id );
		if ( ! empty( $product_gallery_images ) ) {
			$gallery_images = array();
			foreach ( $product_gallery_images as $wc_gimage ) {
				if ( isset( $wc_gimage['url'] ) ) {
					$gallery_images[] = $wc_gimage['url'];
				}
			}
			if ( ! empty( $gallery_images ) ) {
				$product_data['additional_image_urls'] = $gallery_images;
			}
		}

		return $product_data;
	}

	/**
	 * Add Support for Shopz.io WC GraphQL Support.
	 *
	 * @since 1.0
	 * @param array|string $image          Image.
	 * @param string       $attachment_id  Attachment ID.
	 * @return string|array Altered Image.
	 */
	public function harikrutfiwu_shopzio_product_image_url( $image, $attachment_id ) {
		if ( empty( $attachment_id ) || ! empty( $image ) ) {
			return $image;
		}

		$image_data = $this->harikrutfiwu_replace_attachment_image_src( $image, $attachment_id, 'full', false );
		if ( ! empty( $image_data ) && isset( $image_data[0] ) && ! empty( $image_data[0] ) ) {
			$image = $image_data[0];
		}

		return $image;
	}

	/**
	 * Add Support for Product Variation Image.
	 *
	 * @since 1.0
	 * @param array  $value            Variation data.
	 * @param object $variable_product WC Product.
	 * @param object $variation        WC Product Variation.
	 * @return array $value
	 */
	public function harikrutfiwu_woocommerce_available_variation( $value, $variable_product, $variation ) {
		$variation_id = $variation->get_id();
		if ( empty( $variation_id ) ) {
			return $value;
		}

		global $harikrutfiwu;
		$variation_image = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $variation_id, true );
		if ( empty( $variation_image['img_url'] ) && isset( $value['image'] ) ) {
			// View context can return the parent's image ID even when this variation has no image.
			if ( $variation->get_image_id( 'edit' ) || ! empty( $value['gallery_images_html'] ) || $this->harikrutfiwu_is_disallow_posttype( 'product' ) ) {
				return $value;
			}

			$parent_id       = $variable_product->get_id();
			$variation_image = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $parent_id, true );
			if ( ! empty( $variation_image['img_url'] ) ) {
				$value['image_id']         = $parent_id;
				$value['image']['alt']     = $variation_image['img_alt'] ?? '';
				$value['image']['title']   = '';
				$value['image']['caption'] = '';
				$value['image']['srcset']  = false;
				$value['image']['sizes']   = false;
			}
		}

		if ( isset( $variation_image['img_url'] ) && ! empty( $variation_image['img_url'] ) && isset( $value['image'] ) ) {
			$image_url = $variation_image['img_url'];
			$width     = ( isset( $variation_image['width'] ) && ! empty( $variation_image['width'] ) ) ? $variation_image['width'] : '';
			$height    = ( isset( $variation_image['height'] ) && ! empty( $variation_image['height'] ) ) ? $variation_image['height'] : '';

			$value['image']['url'] = $image_url;
			// Large version.
			$value['image']['full_src']   = $image_url;
			$value['image']['full_src_w'] = $width;
			$value['image']['full_src_h'] = $height;

			// Gallery thumbnail.
			$value['image']['gallery_thumbnail_src']   = $image_url;
			$value['image']['gallery_thumbnail_src_w'] = $width;
			$value['image']['gallery_thumbnail_src_h'] = $height;

			// Thumbnail version.
			$value['image']['thumb_src']   = $image_url;
			$value['image']['thumb_src_w'] = $width;
			$value['image']['thumb_src_h'] = $height;

			// Image version.
			$value['image']['src']   = $image_url;
			$value['image']['src_w'] = $width;
			$value['image']['src_h'] = $height;
		}
		return $value;
	}

	/**
	 * Keep the parent's external images available in the Product Gallery block on variation selection.
	 *
	 * @param string   $block_content Rendered gallery markup.
	 * @param array    $parsed_block  Parsed block data.
	 * @param WP_Block $block         Block instance.
	 * @return string
	 */
	public function harikrutfiwu_product_gallery_variation_fallback( $block_content, $parsed_block, $block ) {
		$product_id = (int) ( $block->context['postId'] ?? 0 );
		if ( ! $product_id || ! function_exists( 'wp_interactivity_config' ) || $this->harikrutfiwu_is_disallow_posttype( 'product' ) ) {
			return $block_content;
		}

		$gallery = wp_interactivity_config( 'woocommerce' )['products'][ $product_id ] ?? array();
		if ( empty( $gallery['variations'] ) || empty( $gallery['image_ids'] ) ) {
			return $block_content;
		}

		global $harikrutfiwu;
		$parent_image      = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $product_id );
		$default_image_id  = (int) $gallery['image_ids'][0];
		$external_gallery  = array_intersect( $gallery['image_ids'], array_keys( $this->gallery_image_keys ) );
		$external_featured = $default_image_id === $product_id && ! empty( $parent_image['img_url'] );
		if ( ! $external_featured && ! $external_gallery ) {
			return $block_content;
		}

		// WooCommerce builds this list separately from woocommerce_available_variation.
		$fallbacks = array();
		foreach ( $gallery['variations'] as $variation_id => $images ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof WC_Product_Variation || $variation->get_gallery_image_ids() ) {
				continue;
			}

			$variation_image = $harikrutfiwu->admin->harikrutfiwu_get_image_meta( $variation_id );
			if ( ! empty( $variation_image['img_url'] ) ) {
				continue;
			}
			if ( ! $variation->get_image_id( 'edit' ) ) {
				$fallbacks[ $variation_id ] = array(
					'image_id'  => $default_image_id,
					'image_ids' => $gallery['image_ids'],
				);
			} elseif ( $external_gallery && ! empty( $images['image_ids'] ) ) {
				$fallbacks[ $variation_id ]['image_ids'] = array_values( array_unique( array_merge( $images['image_ids'], $external_gallery ) ) );
			}
		}

		if ( $fallbacks ) {
			wp_interactivity_config( 'woocommerce', array( 'products' => array( $product_id => array( 'variations' => $fallbacks ) ) ) );
		}

		return $block_content;
	}

	/**
	 * Check whether an image ID represents an external product image.
	 *
	 * @param int $image_id Image ID.
	 * @return bool
	 */
	private function harikrutfiwu_is_external_product_image( $image_id ) {
		return $image_id > 0 && ( isset( $this->gallery_image_keys[ $image_id ] ) || in_array( get_post_type( $image_id ), array( 'product', 'product_variation' ), true ) );
	}

	/**
	 * Defer external images in the closed Product Gallery lightbox.
	 *
	 * @param string $block_content Rendered gallery markup.
	 * @return string
	 */
	public function harikrutfiwu_lazy_load_gallery_dialog( $block_content ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $block_content;
		}

		$processor = new WP_HTML_Tag_Processor( $block_content );
		if ( ! $processor->next_tag(
			array(
				'tag_name'   => 'DIALOG',
				'class_name' => 'wc-block-product-gallery-dialog',
			)
		) ) {
			return $block_content;
		}

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'DIALOG' === $processor->get_tag() && $processor->is_tag_closer() ) {
				break;
			}
			if ( 'IMG' === $processor->get_tag() && $this->harikrutfiwu_is_external_product_image( (int) $processor->get_attribute( 'data-image-id' ) ) ) {
				$processor->set_attribute( 'loading', 'lazy' );
				$processor->set_attribute( 'fetchpriority', 'low' );
				$processor->set_attribute( 'decoding', 'async' );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Lazy-load secondary external images in the classic product gallery.
	 *
	 * @param array  $attributes Image attributes.
	 * @param int    $image_id   Image ID.
	 * @param string $image_size Image size.
	 * @param bool   $main_image Whether the image is the main gallery image.
	 * @return array
	 */
	public function harikrutfiwu_gallery_loading_attributes( $attributes, $image_id, $image_size, $main_image ) {
		if ( $this->harikrutfiwu_is_external_product_image( $image_id ) ) {
			$attributes['loading']  = $attributes['loading'] ?? ( $main_image ? 'eager' : 'lazy' );
			$attributes['decoding'] = $attributes['decoding'] ?? 'async';
		}
		return $attributes;
	}

	/**
	 * Get image size from image url.
	 *
	 * @param string $image_url Image URL.
	 * @return array
	 */
	public function get_image_sizes( $image_url ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$size = @getimagesize( $image_url );
		return $size;
	}
}
