<?php
/**
 * Live WooCommerce facts. No model-authored prices, inventory or cart commands.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Resolves public products, exact variations and comparison facts.
 */
class Virelo_Commerce {

	/**
	 * Returns live public commerce facts or rejects an ineligible product.
	 *
	 * @param int   $id Id.
	 * @param array $constraints Constraints.
	 *
	 * @return mixed Service result.
	 */
	public static function card( int $id, array $constraints = array() ): ?array {
		$p = wc_get_product( $id );
		if ( ! $p ) {
			return null;
		}
		$parent = $p->get_parent_id() ? wc_get_product( $p->get_parent_id() ) : $p;
		if ( ! Virelo_Indexer::is_indexable_product( $parent ) || 'publish' !== $p->get_status() || ! $p->is_in_stock() || ( $p->is_type( 'variation' ) && ! $p->variation_is_visible() ) ) {
			return null;
		}
		$filters = array_filter( array_diff_key( $constraints, array( 'topic' => true ) ) );
		if ( $p->is_type( 'variable' ) && $filters ) {
			// Parent attributes describe possible options, not necessarily a valid combination.
			global $wpdb;
			$cursor = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded page of public variant identities for live validation.
				$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s AND post_status = %s AND ID > %d ORDER BY ID LIMIT 100', $wpdb->posts, $id, 'product_variation', 'publish', $cursor ) );
				foreach ( $ids as $variation_id ) {
					$cursor = (int) $variation_id;
					$match  = self::card( $cursor, $constraints );
					if ( $match ) {
						return $match;
					}
				}
				$count = count( $ids );
			} while ( 100 === $count );
			return null;
		}
		$attrs = Virelo_Indexer::attributes( $p );
		$terms = Virelo_Indexer::taxonomy_terms( $p, $parent );
		$price = (float) wc_get_price_to_display( $p );
		if (
			! Virelo_Intent::eligible(
				array(
					'price'          => $price,
					'stock_status'   => $p->get_stock_status(),
					'attributes'     => $attrs,
					'taxonomy_terms' => $terms,
				),
				$constraints
			)
		) {
			return null;
		}
		$variation = array();
		$exact     = true;
		if ( $p->is_type( 'variation' ) ) {
			foreach ( $p->get_attributes() as $key => $value ) {
				$variation[] = array(
					'attribute' => $key,
					'value'     => $value,
				);
				if ( '' === $value ) {
					$exact = false;
				}
			}
		}
		$image = $p->get_image_id() ?: $parent->get_image_id();
		$can   = $p->is_purchasable() && $exact && in_array( $p->get_type(), array( 'simple', 'variation' ), true );
		$fact  = array();
		foreach ( array_slice( $attrs, 0, 3, true ) as $key => $value ) {
			if ( '' !== $value ) {
				$fact[] = $key . ': ' . $value;
			}
		}
		return array(
			'id'             => $p->get_id(),
			'product_id'     => $parent->get_id(),
			'variation_id'   => $p->is_type( 'variation' ) ? $p->get_id() : 0,
			'title'          => $p->get_name(),
			'sku'            => $p->get_sku(),
			'price'          => $price,
			'price_html'     => wp_kses_post( $p->get_price_html() ),
			'price_text'     => html_entity_decode( wp_strip_all_tags( $p->get_price_html() ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
			'currency'       => get_woocommerce_currency(),
			'stock_status'   => $p->get_stock_status(),
			'url'            => $p->get_permalink(),
			'image'          => $image ? wp_get_attachment_image_url( $image, 'woocommerce_thumbnail' ) : wc_placeholder_img_src(),
			'attributes'     => $attrs,
			'taxonomy_terms' => $terms,
			'variation'      => $variation,
			'reason'         => implode( ' · ', $fact ),
			'type'           => $p->get_type(),
			'purchasable'    => $p->is_purchasable(),
			'add_to_cart'    => $can,
			'quantity_min'   => max( 1, $p->get_min_purchase_quantity() ),
			'quantity_max'   => $p->is_sold_individually() ? 1 : $p->get_max_purchase_quantity(),
		);
	}
	/**
	 * Variants.
	 *
	 * @param int $id Id.
	 *
	 * @return array Service result.
	 */
	public static function variants( int $id ): array {
		$p = wc_get_product( $id );
		if ( ! $p || ! $p->is_type( 'variable' ) || ! Virelo_Indexer::is_indexable_product( $p ) ) {
			return array();
		}
		$out = array();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Variant picker intentionally exposes at most 100 published options.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s AND post_status = %s ORDER BY ID LIMIT 100', $wpdb->posts, $id, 'product_variation', 'publish' ) );
		foreach ( $ids as $vid ) {
			$card = self::card( (int) $vid );
			if ( $card ) {
				$out[] = $card;
			}
		}
		return $out;
	}
	/**
	 * Compare.
	 *
	 * @param array $ids Ids.
	 *
	 * @return array Service result.
	 */
	public static function compare( array $ids ): array {
		$cards = array();
		$keys  = array();
		foreach ( array_slice( array_unique( array_map( 'absint', $ids ) ), 0, 3 ) as $id ) {
			$card = self::card( $id );
			if ( $card ) {
				$cards[] = $card;
				$keys    = array_merge( $keys, array_keys( $card['attributes'] ) );
			}
		}
		return array(
			'products'   => $cards,
			'attributes' => array_values( array_unique( $keys ) ),
		);
	}
}
