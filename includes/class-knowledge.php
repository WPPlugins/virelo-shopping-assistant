<?php
/**
 * Selected published sources and extractive policy answers.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Quotes only explicitly selected, currently published store sources.
 */
class Virelo_Knowledge {

	/**
	 * Sources.
	 *
	 * @return array Service result.
	 */
	public static function sources(): array {
		$out = array();
		foreach ( Virelo_Settings::get( 'knowledge_pages', array() ) as $id ) {
			$p = get_post( $id );
			if ( ! $p || 'page' !== $p->post_type || 'publish' !== $p->post_status || $p->post_password ) {
				continue;
			}
			$out[] = array(
				'id'      => 'page-' . $p->ID,
				'title'   => get_the_title( $p ),
				'url'     => get_permalink( $p ),
				'updated' => $p->post_modified_gmt,
				'text'    => mb_substr( trim( html_entity_decode( wp_strip_all_tags( strip_shortcodes( $p->post_content ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ) ), 0, 12000 ),
			);
		}
		foreach ( Virelo_Settings::get( 'faqs', array() ) as $faq ) {
			$out[] = array(
				'id'      => 'faq-' . substr( hash( 'sha256', $faq['question'] ), 0, 16 ),
				'title'   => $faq['question'],
				'text'    => $faq['answer'],
				'url'     => '',
				'updated' => '',
			);
		}
		return $out;
	}
	/**
	 * Answer.
	 *
	 * @param string $query Query.
	 *
	 * @return ?array Service result.
	 */
	public static function answer( string $query ): ?array {
		$policy = preg_match( '/\b(return|returns|refund|refunds|shipping|delivery|deliver|policy|policies|warranty|contact|support|payment|payments|exchange|exchanges)\b/i', $query );
		$tokens = array_values(
			array_filter(
				Virelo_Intent::tokens( $query ),
				static function ( $token ) {
					return mb_strlen( $token ) >= 3;
				}
			)
		);
		$ranked = array();
		foreach ( self::sources() as $source ) {
			if ( ! $policy && str_starts_with( $source['id'], 'page-' ) ) {
				continue; }
			$score = 0;
			$title = Virelo_Intent::normalize( $source['title'] );
			$body  = Virelo_Intent::normalize( $source['text'] );
			foreach ( $tokens as $t ) {
				if ( str_contains( $title, $t ) ) {
					$score += 4;
				} elseif ( str_contains( $body, $t ) ) {
					++$score;
				}
			}
			if ( $score >= 2 || ( $policy && $score > 0 ) ) {
				$source['score'] = $score;
				$ranked[]        = $source;
			}
		}
		if ( ! $policy && ! $ranked ) {
			return null;
		}
		if ( ! $policy && $ranked && $ranked[0]['score'] < 4 ) {
			return null;
		}
		usort(
			$ranked,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		$sources = array();
		foreach ( array_slice( $ranked, 0, 2 ) as $source ) {
			$sentences = preg_split( '/(?<=[.!?])\s+|\n+/u', $source['text'] ) ?: array( $source['text'] );
			$best      = '';
			$score     = -1;
			foreach ( $sentences as $sentence ) {
				$n = 0;
				foreach ( $tokens as $t ) {
					if ( str_contains( Virelo_Intent::normalize( $sentence ), $t ) ) {
						++$n;
					}
				}
				if ( $n > $score ) {
					$best  = $sentence;
					$score = $n;
				}
			}
			$source['excerpt'] = mb_substr( $best, 0, 900 );
			unset( $source['text'], $source['score'] );
			$sources[] = $source;
		}
		return array(
			'reply_text'          => $sources ? __( 'Here is what the store has published. Open the source for the full policy.', 'virelo-shopping-assistant' ) : __( 'I do not have a published store source that answers that. Please contact the store for confirmation.', 'virelo-shopping-assistant' ),
			'sources'             => $sources,
			'products'            => array(),
			'mode'                => 'knowledge',
			'clarifying_question' => null,
		);
	}
}
