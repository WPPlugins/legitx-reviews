<?php
/**
 * Legitx Elementor Review Grid widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\Elementor\Widget_Base') && !class_exists('LegitX_Elementor_Review_Grid_Widget')) {
    class LegitX_Elementor_Review_Grid_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_review_grid';
        }

        public function get_title() {
            return __('Legitx Review Grid', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-gallery-grid';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'grid', 'woocommerce', 'rating');
        }

        protected function register_controls() {
            $this->start_controls_section('legitx_content', array(
                'label' => __('Legitx Settings', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ));

            $this->add_control('product_id', array(
                'label' => __('Product ID', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER,
                'default' => 0,
                'min' => 0,
                'description' => __('Use 0 to show all reviews. Enter a product ID to filter the grid.', 'legitx-reviews'),
            ));

            $this->add_control('limit', array(
                'label' => __('Total review limit (0 = inherit)', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER, 'default' => 0, 'min' => 0, 'max' => 48,
            ));
            $this->add_control('columns', array(
                'label' => __('Columns', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SELECT,
                'default' => 'inherit', 'options' => array('inherit' => __('Use display defaults', 'legitx-reviews'), '0' => __('Automatic', 'legitx-reviews'), '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6'),
            ));
            $this->add_control('note', array(
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => __('This widget uses the public Legitx renderer with data-layout="grid". It does not alter shortcode behavior.', 'legitx-reviews'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ));

            $this->end_controls_section();
        }

        protected function render() {
            $settings = $this->get_settings_for_display();
            $product_id = isset($settings['product_id']) ? absint($settings['product_id']) : 0;

            if ($product_id < 1 && is_singular('product')) {
                $product_id = get_the_ID() ? absint(get_the_ID()) : 0;
            }

            echo '<div class="legitx-elementor-widget legitx-elementor-review-grid">';
            echo '<div class="legitx-widget-container" data-product-id="' . esc_attr((string) $product_id) . '" data-layout="grid"';
            $limit = min(48, absint($settings['limit'] ?? 0));
            if ($limit > 0) echo ' data-limit="' . esc_attr($limit) . '"';
            $columns = (string) ($settings['columns'] ?? 'inherit');
            if (in_array($columns, ['0','1','2','3','4','5','6'], true)) echo ' data-columns="' . esc_attr($columns) . '"';
            echo '></div>';
            echo '</div>';
        }
    }
}