<?php
/**
 * Dynamic block render (fallback if register_block_type render_callback not used).
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Virelo_Widget' ) ) {
	return '';
}

echo Virelo_Widget::shortcode(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
