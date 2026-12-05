<?php
/**
 * Indexed lexical search and bounded-memory vector ranking.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Ranks eligible catalog rows with lexical and compatible vector scores.
 */
class Virelo_Retrieval {

	/**
	 * Retrieves bounded ranked candidates for the current preferences.
	 *
	 * @param string $query Query.
	 * @param array  $session Session.
	 *
	 * @return mixed Service result.
	 */
	public static function search( string $query, array $session = array() ) {
		global $wpdb;
		$c          = Virelo_Intent::parse( $query, $session['constraints'] ?? array(), $session['remove_constraints'] ?? array() );
		$topic      = $c['topic'] ?? '';
		$tokens     = Virelo_Intent::tokens( $topic );
		$tokens     = self::synonyms( $tokens );
		$table      = Virelo_Installer::table_name();
		$generation = get_option( 'virelo_active_generation', 'legacy' );
		$budget     = isset( $c['budget'] ) ? (float) $c['budget'] : 999999999999;
		$limit      = (int) Virelo_Settings::get( 'top_n', 12 );
		$scored     = array();
		$threshold  = (float) Virelo_Settings::get( 'similarity_threshold', 0.3 );
		$add        = static function ( array $row, float $semantic = 0 ) use ( &$scored, $tokens, $topic, $c, $session, $query, $limit, $threshold ) {
			if ( ! Virelo_Intent::eligible( $row, $c ) ) {
				return;
			}
			$id = (int) ( $row['variation_id'] ?: $row['product_id'] );
			if ( preg_match( '/\b(not that|something else|different|another)\b/i', $query ) && in_array( $id, $session['shown_product_ids'] ?? array(), true ) ) {
				return;
			}
			$lexical = self::lexical_score( $row, $tokens, $topic );
			if ( $tokens && $lexical <= 0 && $semantic < $threshold ) {
				return;
			}
			$row['score']      = $lexical + max( 0, $semantic ) * 3;
			$row['attributes'] = json_decode( (string) $row['attributes_json'], true ) ?: array();
			unset( $row['embedding'], $row['summary_text'] );
			if ( ! isset( $scored[ $id ] ) || $row['score'] > $scored[ $id ]['score'] ) {
				$scored[ $id ] = $row;
			}
			if ( count( $scored ) > $limit * 3 ) {
				uasort(
					$scored,
					static function ( $a, $b ) {
							return $b['score'] <=> $a['score'];
					}
				);
				$scored = array_slice( $scored, 0, $limit * 2, true );
			}
		};
		// An exact SKU is an explicit identity lookup, including short MySQL stop words.
		if ( $topic ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed exact SKU lookup uses current catalog state.
			$exact = $wpdb->get_results( $wpdb->prepare( 'SELECT id,product_id,variation_id,sku,title,summary_text,price,stock_status,attributes_json,taxonomy_terms_json,category_names,product_url FROM %i WHERE generation = %s AND sku = %s LIMIT 20', $table, $generation, $topic ), ARRAY_A ) ?: array();
			foreach ( $exact as $row ) {
				$add( $row );
			}
			if ( $scored ) {
				return array_values( $scored );
			}
		}
		$terms = implode(
			' ',
			array_map(
				static function ( $t ) {
					return preg_replace( '/[^\p{L}\p{N}]/u', '', $t ) . '*';
				},
				$tokens
			)
		);
		if ( $terms && get_option( 'virelo_fulltext', false ) ) {
			// Placeholder order follows SQL expression, table, then predicates.
			$sql = $wpdb->prepare( "SELECT id,product_id,variation_id,sku,title,summary_text,price,stock_status,attributes_json,taxonomy_terms_json,category_names,product_url, MATCH(summary_text) AGAINST (%s IN BOOLEAN MODE) AS ft_score FROM %i WHERE generation = %s AND price <= %f AND stock_status IN ('instock','onbackorder') AND MATCH(summary_text) AGAINST (%s IN BOOLEAN MODE) ORDER BY ft_score DESC LIMIT 300", $terms, $table, $generation, $budget, $terms );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared catalog search is bounded and varies by shopper preferences.
			foreach ( $wpdb->get_results( $sql, ARRAY_A ) ?: array() as $row ) {
				$add( $row );
			}
		}
		$vector = self::query_vector( trim( $topic . ' ' . ( $c['color'] ?? '' ) . ' ' . ( $c['size'] ?? '' ) ) );
		$vector = self::unit_vector( $vector );
		$space  = $vector ? Virelo_Http_Client::space( count( $vector ) ) : '';
		// Scan only when semantic ranking is enabled or lexical/short-word/typo fallback is needed.
		if ( $vector || count( $scored ) < $limit ) {
			$cursor = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The optional embedding column is a fixed literal; all request values are prepared.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,product_id,variation_id,sku,title,summary_text,price,stock_status,attributes_json,taxonomy_terms_json,category_names,product_url,embedding_space,dimensions' . ( $vector ? ',embedding' : '' ) . " FROM %i WHERE generation = %s AND id > %d AND price <= %f AND stock_status IN ('instock','onbackorder') ORDER BY id LIMIT 128", $table, $generation, $cursor, $budget ), ARRAY_A ) ?: array();
				foreach ( $rows as $row ) {
					$cursor   = (int) $row['id'];
					$semantic = 0;
					if ( $vector && hash_equals( $space, $row['embedding_space'] ) && count( $vector ) === (int) $row['dimensions'] ) {
						$semantic = self::packed_similarity( $vector, (string) $row['embedding'] );
					}
					$add( $row, $semantic );
				}
				$row_count = count( $rows );
			} while ( 128 === $row_count );
		}
		uasort(
			$scored,
			static function ( $a, $b ) {
				return ( $b['score'] <=> $a['score'] ) ?: ( $a['product_id'] <=> $b['product_id'] );
			}
		);
		return array_values( array_slice( $scored, 0, $limit ) );
	}
	/**
	 * Query vector.
	 *
	 * @param string $query Query.
	 *
	 * @return array Service result.
	 */
	private static function query_vector( string $query ): array {
		if ( '' === $query || Virelo_Http_Client::use_local_embeddings() ) {
			return array();
		}
		$v = Virelo_Http_Client::embed( $query );
		return is_wp_error( $v ) ? array() : $v;
	}
	/**
	 * Synonyms.
	 *
	 * @param array $tokens Tokens.
	 *
	 * @return array Service result.
	 */
	private static function synonyms( array $tokens ): array {
		foreach ( explode( "\n", Virelo_Settings::get( 'synonyms', '' ) ) as $line ) {
			// Split the original line to preserve merchant-defined term groups.
			$parts = array_map( array( 'Virelo_Intent', 'normalize' ), preg_split( '/[=,]/', $line ) );
			if ( array_intersect( $tokens, $parts ) ) {
				$tokens = array_merge( $tokens, $parts );
			}
		}
		return array_slice( array_values( array_unique( array_filter( $tokens ) ) ), 0, 24 );
	}
	/**
	 * Lexical score.
	 *
	 * @param array  $row Row.
	 * @param array  $tokens Tokens.
	 * @param string $topic Topic.
	 *
	 * @return float Service result.
	 */
	public static function lexical_score( array $row, array $tokens, string $topic ): float {
		$sku = Virelo_Intent::normalize( $row['sku'] ?? '' );
		if ( $sku && Virelo_Intent::normalize( $topic ) === $sku ) {
			return 100;
		}
		$title = Virelo_Intent::normalize( $row['title'] );
		$text  = Virelo_Intent::normalize( $row['summary_text'] );
		$words = explode( ' ', $title );
		$score = 0;
		foreach ( $tokens as $token ) {
			if ( str_contains( ' ' . $title, ' ' . $token ) ) {
				$score += 5;
			} elseif ( str_contains( $text, $token ) ) {
				++$score;
			} elseif ( strlen( $token ) > 4 && strlen( $token ) < 40 ) {
				foreach ( $words as $word ) {
					if ( abs( strlen( $word ) - strlen( $token ) ) <= 1 && levenshtein( $token, $word ) <= 1 ) {
								$score += 2;
								break;
					}
				}
			}
		}
		return $tokens ? $score / count( $tokens ) : 1;
	}
	/**
	 * Normalize a validated query vector once per search.
	 *
	 * @param array $vector Query vector.
	 * @return array Unit vector or empty array.
	 */
	public static function unit_vector( array $vector ): array {
		if ( ! Virelo_Http_Client::valid_vector( $vector ) ) {
			return array();
		}
		$norm = sqrt( array_sum( array_map( static fn( $v ) => $v * $v, $vector ) ) );
		return array_map( static fn( $v ) => $v / $norm, $vector );
	}
	/**
	 * Dot product of normalized, dimension-checked vectors from our index.
	 *
	 * @param array  $unit Normalized query vector.
	 * @param string $blob Normalized float32 index vector.
	 * @return float Similarity. Corrupt or legacy rows are not ranked.
	 */
	public static function packed_similarity( array $unit, string $blob ): float {
		if ( ! $unit || strlen( $blob ) !== 3 + 4 * count( $unit ) || ! str_starts_with( $blob, 'V2F' ) ) {
			return 0;
		}
		$dot = 0;
		foreach ( unpack( 'g*', substr( $blob, 3 ) ) as $i => $value ) {
			$dot += $unit[ $i - 1 ] * $value;
		}
		return is_finite( $dot ) ? max( -1, min( 1, $dot ) ) : 0;
	}
	/**
	 * Cosine similarity.
	 *
	 * @param array $a A.
	 * @param array $b B.
	 *
	 * @return float Service result.
	 */
	public static function cosine_similarity( array $a, array $b ): float {
		if ( ! $a || count( $a ) !== count( $b ) ) {
			return 0;
		}
		$dot = 0;
		$na  = 0;
		$nb  = 0;
		foreach ( $a as $i => $v ) {
			if ( ! is_numeric( $v ) || ! is_numeric( $b[ $i ] ) || ! is_finite( (float) $v ) || ! is_finite( (float) $b[ $i ] ) ) {
				return 0;
			} $dot += $v * $b[ $i ];
			$na    += $v * $v;
			$nb    += $b[ $i ] * $b[ $i ];
		}
		return $na > 0 && $nb > 0 ? max( -1, min( 1, $dot / sqrt( $na * $nb ) ) ) : 0;
	}
	/**
	 * Extract budget.
	 *
	 * @param string $query Query.
	 *
	 * @return ?float Service result.
	 */
	public static function extract_budget( string $query ): ?float {
		return Virelo_Intent::budget( $query );
	}
}
