<?php
/**
 * Store-owner insights for unmatched demand.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Insights dashboard (hub tab).
 */
class Virelo_Insights {

	/**
	 * Hook (UI is served via Virelo hub tabs).
	 */
	public static function init(): void {
		// Intentionally no separate submenu — see Virelo_Settings::render_page().
	}

	/**
	 * Render insights tab (inside hub wrap).
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$days      = Virelo_Analytics::request_days();
		$unmatched = Virelo_Analytics::unmatched( $days );
		Virelo_Analytics::render_period_chips( 'insights', $days );
		?>
		<p class="description"><?php esc_html_e( 'Queries shoppers asked that returned weak or no catalog matches — useful for spotting inventory or content gaps.', 'virelo-shopping-assistant' ); ?></p>

		<p class="virelo-link-row">
			<a href="<?php echo esc_url( Virelo_Admin::url( 'analytics', array( 'days' => $days ) ) ); ?>">
				<?php esc_html_e( '← Back to analytics', 'virelo-shopping-assistant' ); ?>
			</a>
		</p>

		<section class="virelo-card">
			<h2><?php esc_html_e( 'Unmatched demand', 'virelo-shopping-assistant' ); ?></h2>
			<?php if ( empty( $unmatched ) ) : ?>
				<div class="virelo-empty-state">
					<p><?php esc_html_e( 'No unmatched queries in this period. When shoppers ask for items you do not stock, they will show up here.', 'virelo-shopping-assistant' ); ?></p>
				</div>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Unmatched request', 'virelo-shopping-assistant' ); ?></th>
							<th><?php esc_html_e( 'Times asked', 'virelo-shopping-assistant' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $unmatched as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['query_text'] ); ?></td>
							<td><?php echo (int) $row['cnt']; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}
}
