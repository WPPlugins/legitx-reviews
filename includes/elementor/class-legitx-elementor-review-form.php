<?php
/**
 * Legitx Elementor Review Form widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\\Elementor\\Widget_Base') && !class_exists('LegitX_Elementor_Review_Form_Widget')) {
    class LegitX_Elementor_Review_Form_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_review_form';
        }

        public function get_title() {
            return __('Legitx Review Form', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-form-horizontal';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'review form', 'submit review', 'photos', 'rating');
        }

        protected function register_controls() {
            $this->start_controls_section('legitx_content', array(
                'label' => __('Legitx Form Settings', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ));

            $this->add_control('display_override_mode', array(
                'label' => __('Global display settings', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SELECT,
                'default' => 'auto',
                'options' => array(
                    'auto' => __('Global defaults, preserve modified legacy values', 'legitx-reviews'),
                    'inherit' => __('Always use global defaults', 'legitx-reviews'),
                    'custom' => __('Use local display overrides', 'legitx-reviews'),
                ),
                'description' => __('Only overlapping display settings are affected. Layout and widget-specific controls remain local.', 'legitx-reviews'),
            ));

            $this->add_control('product_id', array(
                'label' => __('Product ID', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER,
                'default' => 0,
                'min' => 0,
                'description' => __('Use 0 for a general review form. Enter a product ID to attach submissions to a product.', 'legitx-reviews'),
            ));

            $this->add_control('form_title', array(
                'label' => __('Form Title', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::TEXT,
                'default' => __('Leave a review', 'legitx-reviews'),
            ));

            $this->add_control('button_label', array(
                'label' => __('Button Label', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::TEXT,
                'default' => __('Submit review', 'legitx-reviews'),
            ));

            $this->end_controls_section();

            $this->start_controls_section('legitx_form_style', array(
                'label' => __('Form Style', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            ));

            $this->add_control('primary_color', array(
                'label' => __('Primary Color', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::COLOR,
                'default' => '#3b82f6',
            ));

            $this->add_control('border_radius', array(
                'label' => __('Border Radius', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SLIDER,
                'size_units' => array('px'),
                'range' => array('px' => array('min' => 0, 'max' => 80, 'step' => 1)),
                'default' => array('unit' => 'px', 'size' => 12),
            ));

            $this->end_controls_section();
        }

        protected function render() {
            $settings = $this->get_settings_for_display();
            $mode = $settings['display_override_mode'] ?? 'auto';
            $override = static function ($value, $legacy_default) use ($mode) {
                return $mode === 'custom' || ($mode === 'auto' && $value !== $legacy_default);
            };
            $product_id = isset($settings['product_id']) ? absint($settings['product_id']) : 0;
            $form_title = isset($settings['form_title']) ? sanitize_text_field($settings['form_title']) : __('Leave a review', 'legitx-reviews');
            $button_label = isset($settings['button_label']) ? sanitize_text_field($settings['button_label']) : __('Submit review', 'legitx-reviews');
            $primary_color = !empty($settings['primary_color']) ? sanitize_hex_color($settings['primary_color']) : '#3b82f6';
            $border_radius = isset($settings['border_radius']['size']) ? max(0, min(80, absint($settings['border_radius']['size']))) : 12;

            echo '<div class="legitx-elementor-widget legitx-elementor-review-form">';
            echo '<div class="legitx-widget-container" data-layout="review_form" data-product-id="' . esc_attr((string) $product_id) . '"';
            if ($override($primary_color, '#3b82f6') && $primary_color) echo ' data-primary-color="' . esc_attr($primary_color) . '"';
            if ($override($border_radius, 12)) echo ' data-border-radius="' . esc_attr((string) $border_radius) . '"';
            if ($override($form_title, __('Leave a review', 'legitx-reviews'))) echo ' data-form-title="' . esc_attr($form_title) . '"';
            if ($override($button_label, __('Submit review', 'legitx-reviews'))) echo ' data-button-label="' . esc_attr($button_label) . '"';
            echo '></div>';
            echo '</div>';
        }
    }
}
