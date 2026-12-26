<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class LegitX_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'legitx_reviews';
	}

	public function get_title() {
		return 'LegitX Product Feedback';
	}

	public function get_icon() {
		return 'eicon-star-o';
	}

	public function get_categories() {
		return [ 'general' ];
	}

	protected function _register_controls() {
		$this->start_controls_section(
			'section_content',
			[
				'label' => 'Display Options',
			]
		);

		$this->add_control(
			'layout',
			[
				'label' => 'Widget Layout',
				'type' => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => [
					'' => 'Global display default',
					'list'  => 'Standard List',
					'grid' => 'Masonry Grid',
					'carousel' => 'Review Carousel',
					'summary' => 'Rating Summary',
				],
			]
		);

		$this->end_controls_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		echo '<div class="legitx-widget-container" data-layout="' . esc_attr( $settings['layout'] ) . '"></div>';
	}
}
