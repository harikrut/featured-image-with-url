<?php
/**
 * External image fields for the WooCommerce products REST API.
 *
 * @package HARIKRUTFIWU
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds URL-based images to WooCommerce product requests and responses.
 */
class HARIKRUTFIWU_REST {
	/** Featured image URL field. */
	const FEATURED_FIELD = 'featured_image_url';

	/** Gallery image URLs field. */
	const GALLERY_FIELD = 'gallery_image_urls';

	/**
	 * WooCommerce product routes whose `images` field must list only Media Library attachments.
	 */
	const NATIVE_IMAGES_ROUTE = '#^/wc/v[1-3]/products(?:/\d+(?:/duplicate)?|/batch)?/?$#';

	/**
	 * Previous external image ID state, indexed by the request that changed it.
	 *
	 * @var array
	 */
	private $suspended_requests = array();

	/**
	 * Register the WooCommerce REST hooks.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_fields' ), 5 );
		add_filter( 'woocommerce_rest_prepare_product_object', array( $this, 'prepare_response' ), 10, 3 );
		add_filter( 'woocommerce_rest_pre_insert_product_object', array( $this, 'prepare_product' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_product', array( $this, 'prepare_response' ), 10, 3 );
		add_filter( 'woocommerce_rest_pre_insert_product', array( $this, 'prepare_legacy_product' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'prepare_store_api_response' ), 10, 3 );

		// The fields are registered for the product type, so the core /wp/v2/product route exposes them too.
		add_filter( 'rest_prepare_product', array( $this, 'prepare_response' ), 10, 3 );
		add_action( 'rest_after_insert_product', array( $this, 'save_core_product_fields' ), 10, 2 );

		add_filter( 'rest_request_before_callbacks', array( $this, 'use_native_image_ids' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_external_image_ids' ), 10, 3 );
	}

	/**
	 * Populate the standard Store API images field before WordPress filters response fields.
	 *
	 * @param WP_REST_Response|WP_Error $response Route response.
	 * @param array                     $handler  Matched route handler.
	 * @param WP_REST_Request           $request  Product request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function prepare_store_api_response( $response, $handler, $request ) {
		if ( ! $response instanceof WP_REST_Response || $response->is_error() || 'GET' !== $request->get_method() || ! preg_match( '#^/wc/store(?:/v1)?/products(?:/[^/]+)?/?$#', $request->get_route() ) || ! function_exists( 'wc_get_product' ) ) {
			return $response;
		}

		$fields = wp_parse_list( $request->get_param( '_fields' ) ?? '' );
		if ( $fields && ! rest_is_field_included( 'images', $fields ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		if ( isset( $data['id'], $data['images'] ) ) {
			$data = $this->prepare_store_api_product( $data );
		} else {
			foreach ( $data as $index => $item ) {
				if ( is_array( $item ) && isset( $item['id'], $item['images'] ) ) {
					$data[ $index ] = $this->prepare_store_api_product( $item );
				}
			}
		}
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Resolve one product's images using its saved external URLs.
	 *
	 * @param array $data Store API product data.
	 * @return array
	 */
	private function prepare_store_api_product( $data ) {
		global $harikrutfiwu;
		$product = wc_get_product( $data['id'] );
		if ( $product instanceof WC_Product && is_array( $data['images'] ) ) {
			$data['images'] = $harikrutfiwu->common->harikrutfiwu_store_api_product_images( $data['images'], $product );
		}
		return $data;
	}

	/**
	 * Report only Media Library attachments in WooCommerce's `images` field.
	 *
	 * The plugin normally reports the product's own ID as its featured image and hides Media Library
	 * gallery images behind external ones. In `images` that makes a read-then-write request fail on
	 * the product ID or drop attachments, so external images are reported only in this class's fields.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response Result to send to the client.
	 * @param array                           $handler  Route handler.
	 * @param WP_REST_Request                 $request  Request.
	 * @return WP_REST_Response|WP_Error|mixed
	 */
	public function use_native_image_ids( $response, $handler, $request ) {
		global $harikrutfiwu;
		if ( isset( $harikrutfiwu->common ) && preg_match( self::NATIVE_IMAGES_ROUTE, $request->get_route() ) ) {
			$this->suspended_requests[ spl_object_id( $request ) ] = $harikrutfiwu->common->harikrutfiwu_use_external_image_ids( false );
		}
		return $response;
	}

	/**
	 * Restore external image IDs after a WooCommerce product request.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response Result to send to the client.
	 * @param array                           $handler  Route handler.
	 * @param WP_REST_Request                 $request  Request.
	 * @return WP_REST_Response|WP_Error|mixed
	 */
	public function restore_external_image_ids( $response, $handler, $request ) {
		global $harikrutfiwu;
		$request_id = spl_object_id( $request );
		if ( array_key_exists( $request_id, $this->suspended_requests ) ) {
			$harikrutfiwu->common->harikrutfiwu_use_external_image_ids( $this->suspended_requests[ $request_id ] );
			unset( $this->suspended_requests[ $request_id ] );
		}
		return $response;
	}

	/**
	 * Save the fields sent to the core /wp/v2/product route.
	 *
	 * The route has already rejected invalid values through the fields' sanitize callbacks.
	 *
	 * @param WP_Post         $post    Saved product post.
	 * @param WP_REST_Request $request Request.
	 */
	public function save_core_product_fields( $post, $request ) {
		if ( ! $this->is_enabled() || ( ! $request->has_param( self::FEATURED_FIELD ) && ! $request->has_param( self::GALLERY_FIELD ) ) ) {
			return;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null;
		if ( ! $product ) {
			return;
		}
		$product = $this->prepare_product( $product, $request );
		if ( ! is_wp_error( $product ) ) {
			$product->save();
		}
	}

	/**
	 * Whether external images are enabled for products in the plugin settings.
	 *
	 * While they are disabled the fields are not registered, read or saved, as in the product editor.
	 *
	 * @return bool
	 */
	private function is_enabled() {
		global $harikrutfiwu;
		return isset( $harikrutfiwu->common ) && ! $harikrutfiwu->common->harikrutfiwu_is_disallow_posttype( 'product' );
	}

	/**
	 * Expose both fields in the product schema of the WooCommerce and core REST routes.
	 */
	public function register_fields() {
		if ( ! class_exists( 'WooCommerce' ) || ! $this->is_enabled() ) {
			return;
		}

		register_rest_field(
			'product',
			self::FEATURED_FIELD,
			array(
				'schema' => array(
					'description' => __( 'External featured image URL. Use an empty string to clear it.', 'featured-image-with-url' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'arg_options' => array( 'sanitize_callback' => array( $this, 'sanitize_field' ) ),
				),
			)
		);

		register_rest_field(
			'product',
			self::GALLERY_FIELD,
			array(
				'schema' => array(
					'description' => __( 'Ordered external gallery image URLs. Use an empty array to clear them.', 'featured-image-with-url' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'context'     => array( 'view', 'edit' ),
					'arg_options' => array( 'sanitize_callback' => array( $this, 'sanitize_field' ) ),
				),
			)
		);
	}

	/**
	 * Read external URLs using the product ID even if _fields excludes id.
	 *
	 * @param WP_REST_Response   $response Product response.
	 * @param WC_Product|WP_Post $product  Product being read.
	 * @param WP_REST_Request    $request  Product request.
	 * @return WP_REST_Response
	 */
	public function prepare_response( $response, $product, $request ) {
		if ( ! $this->is_enabled() ) {
			return $response;
		}

		$data       = $response->get_data();
		$fields     = wp_parse_list( $request->get_param( '_fields' ) ?? '' );
		$product_id = $product instanceof WP_Post ? $product->ID : $product->get_id();

		if ( ! $fields || rest_is_field_included( self::FEATURED_FIELD, $fields ) ) {
			$featured                     = $this->get_featured_meta( $product_id );
			$data[ self::FEATURED_FIELD ] = esc_url_raw( $featured['img_url'] ?? '', array( 'http', 'https' ) );
		}
		if ( ! $fields || rest_is_field_included( self::GALLERY_FIELD, $fields ) ) {
			$urls = array();
			foreach ( $this->get_gallery_meta( $product_id ) as $image ) {
				$url = esc_url_raw( $image['url'], array( 'http', 'https' ) );
				if ( '' !== $url ) {
					$urls[] = $url;
				}
			}
			$data[ self::GALLERY_FIELD ] = $urls;
		}

		$response->set_data( $data );
		return $response;
	}

	/**
	 * Validate and stage changes for WooCommerce to save with the product.
	 *
	 * @param WC_Product|WP_Error $product Product being saved.
	 * @param WP_REST_Request     $request Product request.
	 * @return WC_Product|WP_Error
	 */
	public function prepare_product( $product, $request ) {
		if ( is_wp_error( $product ) || ! $this->is_enabled() ) {
			return $product;
		}

		// WooCommerce batch items can reach this hook without route argument sanitization.
		$featured_url = null;
		$gallery_urls = null;
		if ( $request->has_param( self::FEATURED_FIELD ) ) {
			$featured_url = $this->sanitize_field( $request->get_param( self::FEATURED_FIELD ), $request, self::FEATURED_FIELD );
			if ( is_wp_error( $featured_url ) ) {
				return $featured_url;
			}
		}
		if ( $request->has_param( self::GALLERY_FIELD ) ) {
			$gallery_urls = $this->sanitize_field( $request->get_param( self::GALLERY_FIELD ), $request, self::GALLERY_FIELD );
			if ( is_wp_error( $gallery_urls ) ) {
				return $gallery_urls;
			}
		}

		/*
		 * New URLs are saved without width and height so the plugin looks up their real size
		 * the first time the image is displayed, as it does for URLs saved by older versions.
		 * Unchanged URLs keep the dimensions already stored for them.
		 */
		if ( '' === $featured_url ) {
			$product->delete_meta_data( '_harikrutfiwu_url' );
			$product->delete_meta_data( '_harikrutfiwu_alt' );
			$product->delete_meta_data( '_knawatfibu_url' );
			$product->delete_meta_data( '_knawatfibu_alt' );
		} elseif ( null !== $featured_url ) {
			$old_image = $this->get_featured_meta( $product->get_id() );
			if ( ( $old_image['img_url'] ?? '' ) !== $featured_url ) {
				$product->update_meta_data( '_harikrutfiwu_url', $featured_url );
				// The saved alt text describes the previous image.
				$product->delete_meta_data( '_harikrutfiwu_alt' );
				$product->delete_meta_data( '_knawatfibu_alt' );
			}
		}

		if ( array() === $gallery_urls ) {
			$product->delete_meta_data( HARIKRUTFIWU_WCGALLARY );
			$product->delete_meta_data( '_knawatfibu_wcgallary' );
		} elseif ( null !== $gallery_urls ) {
			$old_images = array_column( $this->get_gallery_meta( $product->get_id() ), null, 'url' );
			$gallery    = array();
			foreach ( $gallery_urls as $url ) {
				$gallery[] = $old_images[ $url ] ?? array( 'url' => $url );
			}
			$product->update_meta_data( HARIKRUTFIWU_WCGALLARY, $gallery );
		}

		return $product;
	}

	/**
	 * Adapt validation errors for the v1 controller, which calls save() directly.
	 *
	 * @param WC_Product      $product Product being saved.
	 * @param WP_REST_Request $request Product request.
	 * @return WC_Product
	 * @throws WC_REST_Exception If a submitted value is invalid.
	 */
	public function prepare_legacy_product( $product, $request ) {
		$product = $this->prepare_product( $product, $request );
		if ( is_wp_error( $product ) ) {
			$error_data = $product->get_error_data();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as a JSON REST error, not printed as HTML.
			throw new WC_REST_Exception( $product->get_error_code(), $product->get_error_message(), $error_data['status'] ?? 400 );
		}
		return $product;
	}

	/**
	 * Read featured image metadata without migrating older records.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function get_featured_meta( $product_id ) {
		$image = get_post_meta( $product_id, '_harikrutfiwu_url', true );
		if ( empty( $image ) ) {
			$image = get_post_meta( $product_id, '_knawatfibu_url', true );
		}
		if ( is_array( $image ) ) {
			return isset( $image['img_url'] ) && is_string( $image['img_url'] ) ? $image : array();
		}
		return is_string( $image ) ? array( 'img_url' => $image ) : array();
	}

	/**
	 * Read current, legacy, and comma-separated gallery metadata without migrating it.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function get_gallery_meta( $product_id ) {
		$gallery = get_post_meta( $product_id, HARIKRUTFIWU_WCGALLARY, true );
		if ( empty( $gallery ) ) {
			$gallery = get_post_meta( $product_id, '_knawatfibu_wcgallary', true );
		}
		if ( is_string( $gallery ) && '' !== $gallery ) {
			$gallery = array_map(
				static function ( $url ) {
					return array( 'url' => trim( $url ) );
				},
				explode( ',', $gallery )
			);
		}
		return array_filter(
			(array) $gallery,
			static function ( $image ) {
				return isset( $image['url'] ) && is_string( $image['url'] ) && '' !== $image['url'];
			}
		);
	}

	/**
	 * Sanitize an external image field before WordPress can coerce its value.
	 *
	 * @param mixed           $value   Submitted value.
	 * @param WP_REST_Request $request Product request.
	 * @param string          $field   Field name.
	 * @return string|array|WP_Error
	 */
	public function sanitize_field( $value, $request, $field ) {
		if ( self::FEATURED_FIELD === $field ) {
			if ( '' === $value ) {
				return '';
			}
			$url = $this->sanitize_url( $value );
			return '' === $url ? $this->invalid_field( $field ) : $url;
		}
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return $this->invalid_field( $field );
		}
		$urls = array();
		foreach ( $value as $entry ) {
			$url = $this->sanitize_url( $entry );
			if ( '' === $url ) {
				return $this->invalid_field( $field );
			}
			$urls[] = $url;
		}
		return $urls;
	}

	/**
	 * Validate an absolute HTTP(S) image URL.
	 *
	 * @param mixed $value Submitted value.
	 * @return string Sanitized URL, or an empty string for invalid input.
	 */
	private function sanitize_url( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '#^https?://#i', $value ) ) {
			return '';
		}
		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		return wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * Format an invalid parameter error.
	 *
	 * @param string $field Field name.
	 * @return WP_Error
	 */
	private function invalid_field( $field ) {
		return new WP_Error(
			'harikrutfiwu_invalid_image_url',
			sprintf(
				/* translators: %s: REST API field name. */
				__( 'Invalid value for %s. Supply absolute HTTP or HTTPS image URLs.', 'featured-image-with-url' ),
				$field
			),
			array( 'status' => 400 )
		);
	}
}
