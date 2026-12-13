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
	 * Register the WooCommerce REST hooks.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_fields' ), 5 );
		add_filter( 'woocommerce_rest_prepare_product_object', array( $this, 'prepare_response' ), 10, 3 );
		add_filter( 'woocommerce_rest_pre_insert_product_object', array( $this, 'prepare_product' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_product', array( $this, 'prepare_response' ), 10, 3 );
		add_filter( 'woocommerce_rest_pre_insert_product', array( $this, 'prepare_legacy_product' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'prepare_store_api_response' ), 10, 3 );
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
	 * Expose both fields in the WooCommerce product schema.
	 */
	public function register_fields() {
		if ( ! class_exists( 'WooCommerce' ) ) {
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
		if ( is_wp_error( $product ) ) {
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
