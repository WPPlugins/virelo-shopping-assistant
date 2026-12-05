<?php
/**
 * Deterministic shopping preferences, independent of model instructions.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Normalizes deterministic preferences before retrieval and live validation.
 */
class Virelo_Intent {

	/**
	 * Normalize.
	 *
	 * @param string $text Text.
	 *
	 * @return string Service result.
	 */
	public static function normalize( string $text ): string {
		// Catalog text is usually plain ASCII; avoid locale and HTML work on that hot path.
		if ( ! preg_match( '/[^\x00-\x7F<>]/', $text ) ) {
			return trim( preg_replace( '/[^a-z0-9\-]+/', ' ', strtolower( $text ) ) );
		}
		$text = mb_strtolower( remove_accents( wp_strip_all_tags( $text ) ) );
		return trim( preg_replace( '/[^\p{L}\p{N}\-]+/u', ' ', $text ) );
	}
	/**
	 * Tokens.
	 *
	 * @param string $text Text.
	 *
	 * @return array Service result.
	 */
	public static function tokens( string $text ): array {
		$stop = array( 'a', 'an', 'the', 'i', 'me', 'my', 'to', 'for', 'and', 'or', 'of', 'in', 'on', 'with', 'show', 'find', 'looking', 'want', 'need', 'something', 'please', 'it', 'them', 'ones', 'one', 'some', 'that', 'those', 'can', 'you', 'have', 'do', 'any', 'under', 'below', 'less', 'than', 'up', 'max', 'maximum', 'budget', 'size', 'color', 'colour', 'not', 'without', 'except', 'instead', 'now', 'only', 'more', 'different', 'another', 'else', 'usd', 'eur', 'gbp', 'jpy', 'cad', 'aud' );
		return array_values(
			array_filter(
				explode( ' ', self::normalize( $text ) ),
				static function ( $t ) use ( $stop ) {
					return '' !== $t && ! in_array( $t, $stop, true ) && ! is_numeric( $t );
				}
			)
		);
	}
	/**
	 * Budget.
	 *
	 * @param string $query Query.
	 *
	 * @return ?float Service result.
	 */
	public static function budget( string $query ): ?float {
		if ( preg_match( '/(?:under|below|less than|maximum|max|up to|budget(?: of)?)\s*(?:[\p{Sc}]|[A-Z]{3})?\s*([0-9]+(?:[.,][0-9]{1,2})?)/iu', $query, $m ) ) {
			return (float) str_replace( ',', '.', $m[1] );
		}
		if ( preg_match( '/[\p{Sc}]\s*([0-9]+(?:[.,][0-9]{1,2})?)\s*(?:or less|max|budget)/iu', $query, $m ) ) {
			return (float) str_replace( ',', '.', $m[1] );
		}
		return null;
	}
	/**
	 * Parse.
	 *
	 * @param string $query Query.
	 * @param array  $base Base.
	 * @param array  $remove Preference keys to clear.
	 *
	 * @return mixed Service result.
	 */
	public static function parse( string $query, array $base = array(), array $remove = array() ): array {
		if ( preg_match( '/\b(start over|new search|new topic|reset preferences|clear all)\b/i', $query ) ) {
			$base = array();
		}
		foreach ( array_slice( $remove, 0, 12 ) as $key ) {
			unset( $base[ sanitize_key( $key ) ] );
		}
		if ( preg_match( '/\b(any price|no budget|remove budget|clear budget)\b/i', $query ) ) {
			unset( $base['budget'] );
		}
		if ( preg_match( '/\b(any colou?r|remove colou?r|clear colou?r)\b/i', $query ) ) {
			unset( $base['color'], $base['exclude_color'] );
		}
		if ( preg_match( '/\b(any size|remove size|clear size)\b/i', $query ) ) {
			unset( $base['size'] );
		}
		$budget = self::budget( $query );
		if ( null !== $budget ) {
			$base['budget'] = $budget;
		}
		$colors    = 'blue|red|green|black|white|navy|pink|brown|grey|gray|yellow|orange|purple|beige';
		$remainder = preg_replace( '/(?:under|below|less than|maximum|max|up to|budget(?: of)?)\s*(?:[\p{Sc}]|[A-Z]{3})?\s*[0-9]+(?:[.,][0-9]{1,2})?/iu', ' ', $query );
		if ( preg_match_all( '/\b(?:(not|without|except|no)\s+)?(' . $colors . ')\b/i', $query, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$value = strtolower( $m[2] );
				$value = 'gray' === $value ? 'grey' : $value;
				if ( ! empty( $m[1] ) ) {
					$base['exclude_color'] = array_values( array_unique( array_merge( (array) ( $base['exclude_color'] ?? array() ), array( $value ) ) ) );
					if ( ( $base['color'] ?? '' ) === $value ) {
						unset( $base['color'] );
					}
				} else {
					$base['color']         = $value;
					$base['exclude_color'] = array_values( array_diff( (array) ( $base['exclude_color'] ?? array() ), array( $value ) ) );
				}
			}
			$remainder = preg_replace( '/\b(?:(not|without|except|no)\s+)?(' . $colors . ')\b/i', ' ', $remainder );
		}
		if ( preg_match( '/\bsize\s+(xxs|xs|s|m|l|xl|xxl|small|medium|large|[0-9]{1,3})\b/i', $query, $m ) || preg_match( '/\b(small|medium|large|xxs|xs|xl|xxl)\b/i', $query, $m ) ) {
			$base['size'] = self::size( strtolower( $m[1] ) );
			$remainder    = str_ireplace( $m[0], ' ', $remainder );
		}
		$remainder = preg_replace( '/\b(?:start over|new search|new topic|clear all|any price|no budget|remove budget|clear budget|any colou?r|remove colou?r|clear colou?r|any size|remove size|clear size)\b/i', '', $remainder );
		$base      = self::taxonomy_constraints( $remainder, $base );
		$tokens    = self::tokens( $remainder );
		if ( $tokens ) {
			$base['topic'] = implode( ' ', array_slice( $tokens, 0, 12 ) );
		}
		return $base;
	}
	/**
	 * Resolve explicit category/global-attribute filters to owned term IDs.
	 *
	 * @param string $query Remaining query, with recognized filters removed.
	 * @param array  $base Existing preferences.
	 * @return array Normalized preferences.
	 */
	private static function taxonomy_constraints( string &$query, array $base ): array {
		$taxonomies = array( 'product_cat' => 'category' );
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$taxonomies[ wc_attribute_taxonomy_name( $attribute->attribute_name ) ] = $attribute->attribute_label;
		}
		foreach ( $taxonomies as $taxonomy => $label ) {
			$key     = 'taxonomy_' . $taxonomy;
			$escaped = preg_quote( $label, '/' );
			if ( preg_match( '/\b(?:any|clear|remove)\s+' . $escaped . '\b/iu', $query, $clear ) ) {
				unset( $base[ $key ] );
				$query = str_replace( $clear[0], ' ', $query );
			}
			if ( ! preg_match( '/\b(?:(not|without|except|no)\s+)?' . $escaped . '(?:\s*[:=]\s*|\s+)([^,;.!?]{1,100})/iu', $query, $match ) ) {
				continue;
			}
			$words  = preg_split( '/\s+/u', trim( $match[2] ) );
			$term   = null;
			$phrase = '';
			for ( $length = min( 5, count( $words ) ); $length > 0; --$length ) {
				$phrase = implode( ' ', array_slice( $words, 0, $length ) );
				$term   = get_term_by( 'name', $phrase, $taxonomy ) ?: get_term_by( 'slug', sanitize_title( $phrase ), $taxonomy );
				if ( $term ) {
					break;
				}
			}
			$base[ $key ] = array(
				'taxonomy' => $taxonomy,
				'label'    => $label,
				'name'     => $term ? $term->name : $phrase,
				'id'       => $term ? (int) $term->term_id : 0,
				'excluded' => ! empty( $match[1] ),
			);
			$recognized   = substr( $match[0], 0, strlen( $match[0] ) - strlen( $match[2] ) + strlen( $phrase ) );
			$query        = str_ireplace( $recognized, ' ', $query );
			if ( 'product_cat' === $taxonomy ) {
				unset( $base['topic'] );
			}
		}
		return $base;
	}
	/**
	 * Size.
	 *
	 * @param string $value Value.
	 *
	 * @return string Service result.
	 */
	public static function size( string $value ): string {
		return array(
			'small'  => 's',
			'medium' => 'm',
			'large'  => 'l',
		)[ $value ] ?? $value;
	}
	/**
	 * Eligible.
	 *
	 * @param array $row Row.
	 * @param array $c C.
	 *
	 * @return bool Service result.
	 */
	public static function eligible( array $row, array $c ): bool {
		if ( isset( $c['budget'] ) && (float) $row['price'] > (float) $c['budget'] + 0.000001 ) {
			return false;
		}
		if ( ! in_array( $row['stock_status'], array( 'instock', 'onbackorder' ), true ) ) {
			return false;
		}
		$terms = $row['taxonomy_terms'] ?? json_decode( (string) ( $row['taxonomy_terms_json'] ?? '{}' ), true ) ?: array();
		foreach ( $c as $key => $preference ) {
			if ( ! str_starts_with( $key, 'taxonomy_' ) || ! is_array( $preference ) ) {
				continue;
			}
			$found = in_array( (int) $preference['id'], array_map( 'intval', $terms[ $preference['taxonomy'] ] ?? array() ), true );
			if ( empty( $terms[ $preference['taxonomy'] ] ) || empty( $preference['id'] ) || ( ! empty( $preference['excluded'] ) ? $found : ! $found ) ) {
				return false;
			}
		}
		if ( empty( $c['color'] ) && empty( $c['size'] ) && empty( $c['exclude_color'] ) ) {
			return true;
		}
		$attrs  = $row['attributes'] ?? json_decode( (string) ( $row['attributes_json'] ?? '{}' ), true );
		$values = array(
			'color' => array(),
			'size'  => array(),
		);
		foreach ( (array) $attrs as $key => $value ) {
			$name = self::normalize( (string) $key );
			$kind = preg_match( '/color|colour/', $name ) ? 'color' : ( str_contains( $name, 'size' ) ? 'size' : '' );
			if ( $kind ) {
				foreach ( preg_split( '/[,\/|]+/', (string) $value ) as $v ) {
					$v                 = self::normalize( $v );
					$v                 = 'gray' === $v ? 'grey' : $v;
					$values[ $kind ][] = 'size' === $kind ? self::size( $v ) : $v;
				}
			}
		}
		foreach ( array( 'color', 'size' ) as $key ) {
			if ( ! empty( $c[ $key ] ) && ! in_array( $c[ $key ], $values[ $key ], true ) ) {
				return false;
			}
		}
		if ( ( ! empty( $c['exclude_color'] ) && ! $values['color'] ) || array_intersect( (array) ( $c['exclude_color'] ?? array() ), $values['color'] ) ) {
			return false;
		}
		return true;
	}
}
