<?php
/**
 * Resumable catalog generations, synchronized by Action Scheduler.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Builds replacement catalog generations without interrupting the active index.
 */
class Virelo_Indexer {

	const BATCH_SIZE           = 10;
	const ACTION_REINDEX_BATCH = 'virelo_reindex_batch';
	const ACTION_INDEX_ONE     = 'virelo_reindex_product';
	const ACTION_REMOVE_ONE    = 'virelo_remove_product';
	const ACTION_STOCK_UPDATE  = 'virelo_update_stock';
	const ACTION_VARIATIONS    = 'virelo_index_variations';

	/**
	 * Indexed count.
	 *
	 * @return int Service result.
	 */
	public static function indexed_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE generation = %s', Virelo_Installer::table_name(), get_option( 'virelo_active_generation', 'legacy' ) ) );
	}
	/**
	 * Bust indexed count cache.
	 */
	public static function bust_indexed_count_cache(): void {
	}
	/**
	 * Enqueue action.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 *
	 * @return mixed Service result.
	 */
	public static function enqueue_action( string $hook, array $args = array() ): bool {
		return function_exists( 'as_enqueue_async_action' ) && (bool) as_enqueue_async_action( $hook, $args, 'virelo', true );
	}
	/**
	 * Signature.
	 *
	 * @return string Service result.
	 */
	public static function signature(): string {
		return hash( 'sha256', wp_json_encode( array( Virelo_Http_Client::space(), Virelo_Settings::get( 'index_mode' ), Virelo_Settings::get( 'excluded_products' ) ) ) );
	}
	/**
	 * Queue full reindex.
	 *
	 * @return bool Service result.
	 */
	public static function queue_full_reindex(): bool {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		$lease = Virelo_Guard::acquire( 'index-start' );
		if ( ! $lease ) {
			return false;
		}
		try {
			$old = (array) get_option( 'virelo_reindex_state', array() );
			if ( 'running' === ( $old['status'] ?? '' ) ) {
				return true;
			}
			global $wpdb;
			$run = wp_generate_uuid4();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type IN ('product','product_variation') AND post_status = %s", $wpdb->posts, 'publish' ) );
			$state = array(
				'run_id'     => $run,
				'status'     => 'running',
				'cursor'     => 0,
				'total'      => $total,
				'done'       => 0,
				'failed'     => 0,
				'skipped'    => 0,
				'retries'    => 0,
				'failed_ids' => array(),
				'signature'  => self::signature(),
				'started_at' => gmdate( 'c' ),
				'updated_at' => time(),
			);
			update_option( 'virelo_reindex_state', $state, false );
			return self::enqueue_action( self::ACTION_REINDEX_BATCH, array( 'job' => $run ) );
		} finally {
			Virelo_Guard::release( $lease );
		}
	}
	/**
	 * Cancel.
	 */
	public static function cancel(): void {
		$state           = (array) get_option( 'virelo_reindex_state', array() );
		$state['status'] = 'cancelled';
		update_option( 'virelo_reindex_state', $state, false );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ACTION_REINDEX_BATCH, null, 'virelo' );
		}
	}
	/**
	 * Resume.
	 *
	 * @return bool Service result.
	 */
	public static function resume(): bool {
		$state = (array) get_option( 'virelo_reindex_state', array() );
		if ( empty( $state['run_id'] ) || self::signature() !== ( $state['signature'] ?? '' ) || 'done' === ( $state['status'] ?? '' ) ) {
			return self::queue_full_reindex();
		}
		if ( ! empty( $state['failed'] ) ) {
			$state['cursor']     = 0;
			$state['done']       = 0;
			$state['failed']     = 0;
			$state['skipped']    = 0;
			$state['failed_ids'] = array();
		}
		$state['status']  = 'running';
		$state['retries'] = 0;
		update_option( 'virelo_reindex_state', $state, false );
		return self::enqueue_action( self::ACTION_REINDEX_BATCH, array( 'job' => $state['run_id'] ) );
	}
	/**
	 * Processes a resumable batch for the identified index generation.
	 *
	 * @param mixed $job Job.
	 */
	public static function process_batch( $job ): void {
		if ( ! is_string( $job ) ) {
			return;
		} // Obsolete 1.x batch arguments cannot mutate a new run.
		$lease = Virelo_Guard::acquire( 'index-run', 600 );
		if ( ! $lease ) {
			as_schedule_single_action( time() + 5, self::ACTION_REINDEX_BATCH, array( 'job' => $job ), 'virelo' );
			return;
		}
		try {
			$state = (array) get_option( 'virelo_reindex_state', array() );
			if ( ( $state['run_id'] ?? '' ) !== $job || 'running' !== ( $state['status'] ?? '' ) ) {
				return;
			}
			if ( self::signature() !== $state['signature'] ) {
				$state['status'] = 'configuration_changed';
				update_option( 'virelo_reindex_state', $state, false );
				return;
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
			$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ('product','product_variation') AND post_status = %s AND ID > %d ORDER BY ID LIMIT %d", $wpdb->posts, 'publish', $state['cursor'], self::BATCH_SIZE ) );
			$started = microtime( true );
			foreach ( $ids as $id ) {
				$result = self::index_row( (int) $id, $job );
				if ( is_wp_error( $result ) && $state['retries'] < 2 ) {
					++$state['retries'];
					$state['last_error'] = $result->get_error_code();
					break;
				}
				if ( is_wp_error( $result ) ) {
					++$state['failed'];
					$state['failed_ids'][] = (int) $id;
					$state['failed_ids']   = array_slice( $state['failed_ids'], -1000 );
				} elseif ( 0 === $result ) {
					++$state['skipped'];
				} else {
						++$state['done'];
				}
					$state['cursor']  = (int) $id;
					$state['retries'] = 0;
				$current              = (array) get_option( 'virelo_reindex_state', array() );
				if ( 'running' !== ( $current['status'] ?? '' ) || ( $current['run_id'] ?? '' ) !== $job ) {
					return;
				}
				$state['updated_at'] = time();
				update_option( 'virelo_reindex_state', $state, false );
				if ( microtime( true ) - $started > 15 ) {
					break;
				}
			}
			// Respect cancellation issued while a provider request was in flight.
			$current = (array) get_option( 'virelo_reindex_state', array() );
			if ( 'running' !== ( $current['status'] ?? '' ) || ( $current['run_id'] ?? '' ) !== $job ) {
				return;
			}
			$state['updated_at'] = time();
			if ( ! $ids ) {
				$state['status'] = $state['failed'] ? 'failed' : 'done';
				if ( ! $state['failed'] ) {
					// Reconcile deleted or unpublished parents before the atomic generation pointer swap.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
					$wpdb->query( $wpdb->prepare( 'DELETE i FROM %i i LEFT JOIN %i p ON p.ID = i.product_id LEFT JOIN %i v ON v.ID = i.variation_id WHERE i.generation = %s AND (p.ID IS NULL OR p.post_status <> %s OR (i.variation_id > 0 AND (v.ID IS NULL OR v.post_status <> %s OR v.post_parent <> i.product_id)))', Virelo_Installer::table_name(), $wpdb->posts, $wpdb->posts, $job, 'publish', 'publish' ) );
					update_option( 'virelo_active_generation', $job, false );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
					$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE generation <> %s', Virelo_Installer::table_name(), $job ) );
				}
			}
			update_option( 'virelo_reindex_state', $state, false );
			if ( 'running' === $state['status'] ) {
				// Unique=false: the executing action must not suppress its successor.
				as_schedule_single_action( time() + ( $state['retries'] ? 30 : 1 ), self::ACTION_REINDEX_BATCH, array( 'job' => $job ), 'virelo' );
			}
		} finally {
			Virelo_Guard::release( $lease );
		}
	}
	/**
	 * Is indexable product.
	 *
	 * @param mixed $product Product.
	 *
	 * @return bool Service result.
	 */
	public static function is_indexable_product( $product ): bool {
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility() || in_array( $product->get_id(), Virelo_Settings::get( 'excluded_products', array() ), true ) ) {
			return false;
		}
		$post = get_post( $product->get_id() );
		return ! ( $post && $post->post_password );
	}
	/**
	 * Index single product.
	 *
	 * @param int     $product_id Product id.
	 * @param ?string $generation Generation.
	 *
	 * @return mixed Service result.
	 */
	public static function index_single_product( int $product_id, ?string $generation = null ) {
		$product = wc_get_product( $product_id );
		if ( $product && $product->is_type( 'variation' ) ) {
			$product_id = $product->get_parent_id();
			$product    = wc_get_product( $product_id );
		}
		if ( ! self::is_indexable_product( $product ) ) {
			self::remove_product( $product_id );
			return 0;
		}
		$generation = $generation ?? get_option( 'virelo_active_generation', 'legacy' );
		$payloads   = array();
		if ( $product->is_type( 'variable' ) && 'variation' === Virelo_Settings::get( 'index_mode' ) ) {
			foreach ( $product->get_children() as $vid ) {
				$row = self::build_variation_payload( $product_id, (int) $vid );
				if ( $row ) {
					$payloads[] = $row;
				}
			}
		} else {
			$payloads[] = self::build_product_payload( $product_id );
		}
		global $wpdb;
		$table = Virelo_Installer::table_name();
		$kept  = array();
		foreach ( $payloads as $row ) {
			$result = self::write_row( $row, $generation );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
				$kept[] = $row['variation_id'];
		}
		// Bound the IN list by deleting obsolete rows individually, including removed variations.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
		$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT variation_id FROM %i WHERE product_id = %d AND generation = %s', $table, $product_id, $generation ) );
		foreach ( $existing as $vid ) {
			if ( ! in_array( (int) $vid, $kept, true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
				$wpdb->delete(
					$table,
					array(
						'product_id'   => $product_id,
						'variation_id' => $vid,
						'generation'   => $generation,
					)
				);
			}
		}
		return count( $kept );
	}
	/**
	 * Write one searchable row with compatible embedding reuse.
	 *
	 * @param array  $row Catalog payload.
	 * @param string $generation Destination generation.
	 * @return int|WP_Error Saved row count or failure.
	 */
	private static function write_row( array $row, string $generation ) {
		global $wpdb;
		$table    = Virelo_Installer::table_name();
			$hash = hash( 'sha256', $row['summary_text'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
			$old = $wpdb->get_row( $wpdb->prepare( 'SELECT embedding,embedding_space,dimensions,content_hash FROM %i WHERE product_id = %d AND variation_id = %d AND content_hash = %s ORDER BY id DESC LIMIT 1', $table, $row['product_id'], $row['variation_id'], $hash ), ARRAY_A );
		if ( $old && Virelo_Http_Client::space( (int) $old['dimensions'] ) === $old['embedding_space'] ) {
			$vector = self::unserialize_embedding( (string) $old['embedding'] );
		} else {
			$vector = Virelo_Http_Client::embed( $row['summary_text'] );
		}
		if ( is_wp_error( $vector ) ) {
			return $vector;
		}
				$row['generation']      = $generation;
				$row['content_hash']    = $hash;
				$row['embedding']       = self::serialize_embedding( $vector );
				$row['dimensions']      = count( $vector );
				$row['embedding_space'] = Virelo_Http_Client::space( count( $vector ) );
				$row['last_indexed_at'] = gmdate( 'Y-m-d H:i:s' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
		if ( false === $wpdb->replace( $table, $row ) ) {
			return new WP_Error( 'virelo_index_write', __( 'A catalog row could not be saved.', 'virelo-shopping-assistant' ) );
		}

		$failures = (array) get_option( 'virelo_sync_failures', array() );
		$id       = (int) ( $row['variation_id'] ?: $row['product_id'] );
		if ( isset( $failures[ $id ] ) ) {
			unset( $failures[ $id ] );
			update_option( 'virelo_sync_failures', $failures, false );
		}
		return 1;
	}
	/**
	 * Index one product or variation without enumerating its siblings.
	 *
	 * @param int    $id Product or variation ID.
	 * @param string $generation Destination generation.
	 * @return int|WP_Error Saved row count or failure.
	 */
	public static function index_row( int $id, string $generation ) {
		$product = wc_get_product( $id );
		$row     = null;
		if ( $product && $product->is_type( 'variation' ) ) {
			if ( 'variation' === Virelo_Settings::get( 'index_mode' ) ) {
				$row = self::build_variation_payload( $product->get_parent_id(), $id );
			}
		} elseif ( $product && ! ( $product->is_type( 'variable' ) && 'variation' === Virelo_Settings::get( 'index_mode' ) ) ) {
			$row = self::build_product_payload( $id );
		}
		if ( ! $row ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only the exact stale row in the requested generation.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE generation = %s AND (variation_id = %d OR (product_id = %d AND variation_id = 0))', Virelo_Installer::table_name(), $generation, $id, $id ) );
			return 0;
		}
		return self::write_row( $row, $generation );
	}
	/**
	 * Refresh variable-product children in bounded asynchronous pages.
	 *
	 * @param int $parent_id Parent ID.
	 * @param int $cursor Last processed variation ID.
	 */
	public static function sync_variations( int $parent_id, int $cursor = 0 ): void {
		$lease = Virelo_Guard::acquire( 'index-run', 600 );
		if ( ! $lease ) {
			as_schedule_single_action(
				time() + 5,
				self::ACTION_VARIATIONS,
				array(
					'parent' => $parent_id,
					'cursor' => $cursor,
				),
				'virelo'
			);
			return;
		}
		try {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor enumeration avoids loading all variations into memory.
			$ids     = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s AND ID > %d ORDER BY ID LIMIT %d', $wpdb->posts, $parent_id, 'product_variation', $cursor, self::BATCH_SIZE ) );
			$started = microtime( true );
			foreach ( $ids as $id ) {
				self::sync_row( (int) $id );
				$cursor = (int) $id;
				if ( microtime( true ) - $started > 15 ) {
					break;
				}
			}
			if ( $ids ) {
				as_schedule_single_action(
					time() + 1,
					self::ACTION_VARIATIONS,
					array(
						'parent' => $parent_id,
						'cursor' => $cursor,
					),
					'virelo'
				);
			}
		} finally {
			Virelo_Guard::release( $lease );
		}
	}
	/**
	 * Synchronize a single row into active and staging generations.
	 *
	 * @param int $id Row identity.
	 * @throws RuntimeException When a synchronized row cannot be saved.
	 */
	private static function sync_row( int $id ): void {
		$generations = array( get_option( 'virelo_active_generation', 'legacy' ) );
		$state       = (array) get_option( 'virelo_reindex_state', array() );
		if ( 'running' === ( $state['status'] ?? '' ) ) {
			$generations[] = $state['run_id'];
		}
		foreach ( array_unique( $generations ) as $generation ) {
			$result = self::index_row( $id, $generation );
			if ( is_wp_error( $result ) ) {
				$failures        = (array) get_option( 'virelo_sync_failures', array() );
				$failures[ $id ] = array(
					'id'   => $id,
					'code' => $result->get_error_code(),
					'at'   => gmdate( 'c' ),
				);
				update_option( 'virelo_sync_failures', array_slice( $failures, -100, null, true ), false );
				// Throwing makes Action Scheduler record failure instead of false completion.
				throw new RuntimeException( 'Virelo catalog update failed: ' . esc_html( $result->get_error_code() ) );
			}
		}
	}

	/**
	 * Attributes.
	 *
	 * @param mixed $product Product.
	 *
	 * @return array Service result.
	 */
	public static function attributes( $product ): array {
		$out = array();
		foreach ( $product->get_attributes() as $key => $attribute ) {
			if ( $attribute instanceof WC_Product_Attribute ) {
				$key    = $attribute->get_name();
				$values = $attribute->is_taxonomy() ? wc_get_product_terms( $product->get_id(), $key, array( 'fields' => 'names' ) ) : $attribute->get_options();
				$value  = is_array( $values ) ? implode( ', ', $values ) : '';
			} else {
				$value = (string) $attribute;
				if ( taxonomy_exists( $key ) ) {
					$term = get_term_by( 'slug', $value, $key );
					if ( $term ) {
						$value = $term->name;
					}
				}
			}
			$out[ wc_attribute_label( $key ) ] = $value;
		}
		return $out;
	}
	/**
	 * Collect stable catalog taxonomy IDs for deterministic filters.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param WC_Product $parent_product Parent product.
	 * @return array Taxonomy to term ID lists.
	 */
	public static function taxonomy_terms( $product, $parent_product ): array {
		$categories = array_map( 'intval', $parent_product->get_category_ids() );
		foreach ( $categories as $category ) {
			$categories = array_merge( $categories, array_map( 'intval', get_ancestors( $category, 'product_cat', 'taxonomy' ) ) );
		}
		$terms = array( 'product_cat' => array_values( array_unique( $categories ) ) );
		foreach ( $product->get_attributes() as $name => $attribute ) {
			if ( $attribute instanceof WC_Product_Attribute && $attribute->is_taxonomy() ) {
				$terms[ $attribute->get_name() ] = array_map( 'intval', $attribute->get_options() );
			} elseif ( is_string( $attribute ) && taxonomy_exists( $name ) ) {
				$term           = get_term_by( 'slug', $attribute, $name );
				$terms[ $name ] = $term ? array( (int) $term->term_id ) : array();
			}
		}
		return $terms;
	}
	/**
	 * Build product payload.
	 *
	 * @param int $id Id.
	 *
	 * @return ?array Service result.
	 */
	public static function build_product_payload( int $id ): ?array {
		$p = wc_get_product( $id );
		return self::is_indexable_product( $p ) ? self::payload( $p, $p ) : null;
	}
	/**
	 * Build variation payload.
	 *
	 * @param int $parent_id Parent id.
	 * @param int $id Id.
	 *
	 * @return ?array Service result.
	 */
	public static function build_variation_payload( int $parent_id, int $id ): ?array {
		$p      = wc_get_product( $id );
		$parent = wc_get_product( $parent_id );
		if ( ! $p || ! self::is_indexable_product( $parent ) || 'publish' !== $p->get_status() || ! $p->variation_is_visible() ) {
			return null;
		}
		return self::payload( $p, $parent );
	}
	/**
	 * Payload.
	 *
	 * @param mixed $p P.
	 * @param mixed $parent_product Parent product.
	 *
	 * @return array Service result.
	 */
	private static function payload( $p, $parent_product ): array {
		$categories = wp_get_post_terms( $parent_product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		$tags       = wp_get_post_terms( $parent_product->get_id(), 'product_tag', array( 'fields' => 'names' ) );
		$categories = is_wp_error( $categories ) ? array() : $categories;
		$tags       = is_wp_error( $tags ) ? array() : $tags;
		$attrs      = self::attributes( $p );
		$summary    = implode( '. ', array( $p->get_sku(), $p->get_name(), $parent_product->get_short_description(), mb_substr( wp_strip_all_tags( strip_shortcodes( $parent_product->get_description() ) ), 0, 4000 ), implode( ', ', $categories ), implode( ', ', $tags ), wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE ) ) );
		return array(
			'product_id'          => $parent_product->get_id(),
			'variation_id'        => $p->is_type( 'variation' ) ? $p->get_id() : 0,
			'sku'                 => $p->get_sku(),
			'title'               => $p->get_name(),
			'summary_text'        => mb_substr( wp_strip_all_tags( $summary ), 0, 8000 ),
			'price'               => (float) wc_get_price_to_display( $p ),
			'stock_status'        => $p->get_stock_status(),
			'category_names'      => implode( ', ', $categories ),
			'attributes_json'     => wp_json_encode( $attrs ),
			'taxonomy_terms_json' => wp_json_encode( self::taxonomy_terms( $p, $parent_product ) ),
			'product_url'         => $p->get_permalink(),
		);
	}
	/**
	 * Update stock fields.
	 *
	 * @param int $id Id.
	 */
	public static function update_stock_fields( int $id ): void {
		$lease = Virelo_Guard::acquire( 'index-run', 600 );
		if ( ! $lease ) {
			as_schedule_single_action( time() + 5, self::ACTION_STOCK_UPDATE, array( 'product_id' => $id ), 'virelo' );
			return;
		}
		try {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				self::remove_product( $id );
				return;
			}
			self::sync_row( $id );
			if ( $p->is_type( 'variation' ) ) {
				self::sync_row( $p->get_parent_id() );
			} elseif ( $p->is_type( 'variable' ) ) {
				self::enqueue_action(
					self::ACTION_VARIATIONS,
					array(
						'parent' => $id,
						'cursor' => 0,
					)
				);
			}
		} finally {
			Virelo_Guard::release( $lease );
		}
	}
	/**
	 * Remove product.
	 *
	 * @param int $id Id.
	 */
	public static function remove_product( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Catalog generation writes and cursor reads require current database state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE product_id = %d OR variation_id = %d', Virelo_Installer::table_name(), $id, $id ) );
	}
	/**
	 * Serialize embedding.
	 *
	 * @param array $vector Vector.
	 *
	 * @return string Service result.
	 */
	public static function serialize_embedding( array $vector ): string {
		if ( ! Virelo_Http_Client::valid_vector( $vector ) ) {
			return '';
		}
		$norm = sqrt(
			array_sum(
				array_map(
					static function ( $v ) {
						return $v * $v;
					},
					$vector
				)
			)
		);
		return 'V2F' . pack(
			'g*',
			...array_map(
				static function ( $v ) use ( $norm ) {
					return $v / $norm;
				},
				$vector
			)
		);
	}
	/**
	 * Unserialize embedding.
	 *
	 * @param string $blob Blob.
	 *
	 * @return array Service result.
	 */
	public static function unserialize_embedding( string $blob ): array {
		if ( str_starts_with( $blob, 'V2F' ) && 0 === ( strlen( $blob ) - 3 ) % 4 ) {
			return array_values( unpack( 'g*', substr( $blob, 3 ) ) ?: array() );
		}
		$v = json_decode( $blob, true );
		return is_array( $v ) ? array_map( 'floatval', $v ) : array();
	}
}
