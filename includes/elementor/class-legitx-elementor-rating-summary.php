<?php
/**
 * Legitx Elementor Rating Summary widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\\Elementor\\Widget_Base') && !class_exists('LegitX_Elementor_Rating_Summary_Widget')) {
    class LegitX_Elementor_Rating_Summary_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_rating_summary';
        }

        public function get_title() {
            return __('Legitx Rating Summary', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-rating';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'rating', 'summary', 'stars', 'woocommerce');
        }

        protected function register_controls() {
            $this->start_controls_section('legitx_content', array(
                'label' => __('Legitx Settings', 'legitx-reviews'),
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
                'description' => __('Use 0 to show all reviews. On single product pages, leave 0 to use the current product context.', 'legitx-reviews'),
            ));

            $this->add_control('note', array(
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => __('This widget uses the public Legitx renderer with data-layout="summary".', 'legitx-reviews'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ));

            $this->end_controls_section();

            $this->start_controls_section('legitx_summary_style', array(
                'label' => __('Summary Style', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            ));

            $this->add_control('card_padding', array('label' => __('Card Padding', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 12, 'max' => 80, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 40)));
            $this->add_control('card_border_radius', array('label' => __('Card Border Radius', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 0, 'max' => 40, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 12)));
            $this->add_control('rating_font_size', array('label' => __('Rating Number Size', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 24, 'max' => 80, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 48)));
            $this->add_control('stars_size', array('label' => __('Stars Size', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 12, 'max' => 40, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 24)));
            $this->add_control('show_rating_number', array('label' => __('Show Rating Number', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_stars', array('label' => __('Show Stars', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_review_count', array('label' => __('Show Review Count', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));

            $this->end_controls_section();
        }

        protected function render() {
            $settings = $this->get_settings_for_display();
            $mode = $settings['display_override_mode'] ?? 'auto';
            $override = static function ($value, $legacy_default) use ($mode) {
                return $mode === 'custom' || ($mode === 'auto' && $value !== $legacy_default);
            };
            $product_id = isset($settings['product_id']) ? absint($settings['product_id']) : 0;
            $card_padding = isset($settings['card_padding']['size']) ? max(12, min(80, absint($settings['card_padding']['size']))) : 40;
            $card_radius = isset($settings['card_border_radius']['size']) ? max(0, min(40, absint($settings['card_border_radius']['size']))) : 12;
            $rating_size = isset($settings['rating_font_size']['size']) ? max(24, min(80, absint($settings['rating_font_size']['size']))) : 48;
            $stars_size = isset($settings['stars_size']['size']) ? max(12, min(40, absint($settings['stars_size']['size']))) : 24;
            $show_rating_number = (($settings['show_rating_number'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_stars = (($settings['show_stars'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_review_count = (($settings['show_review_count'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $instance_id = 'legitx-rating-summary-' . sanitize_html_class($this->get_id());

            if ($product_id < 1 && function_exists('is_singular') && is_singular('product')) {
                $product_id = get_the_ID() ? absint(get_the_ID()) : 0;
            }

            $instance_style = '';
            $instance_style .= '--legitx-card-padding:' . (int) $card_padding . 'px;';
            $instance_style .= '--legitx-rating-size:' . (int) $rating_size . 'px;';
            $instance_style .= '--legitx-stars-size:' . (int) $stars_size . 'px;';
            echo '<div id="' . esc_attr($instance_id) . '" style="' . esc_attr($instance_style) . '" class="legitx-elementor-widget legitx-elementor-rating-summary">';
            echo '<div class="legitx-widget-container" data-product-id="' . esc_attr((string) $product_id) . '" data-layout="summary" data-card-padding="' . esc_attr((string) $card_padding) . '" data-rating-font-size="' . esc_attr((string) $rating_size) . '" data-stars-size="' . esc_attr((string) $stars_size) . '" data-show-rating-number="' . esc_attr($show_rating_number) . '" data-show-stars="' . esc_attr($show_stars) . '" data-show-review-count="' . esc_attr($show_review_count) . '"';
            if ($override($card_radius, 12)) echo ' data-border-radius="' . esc_attr((string) $card_radius) . '"';
            echo '></div>';
            echo '</div>';
        }
    }
}