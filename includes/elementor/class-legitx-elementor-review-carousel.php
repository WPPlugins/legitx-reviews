<?php
/**
 * Legitx Elementor Review Carousel widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\\Elementor\\Widget_Base') && !class_exists('LegitX_Elementor_Review_Carousel_Widget')) {
    class LegitX_Elementor_Review_Carousel_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_review_carousel';
        }

        public function get_title() {
            return __('Legitx Review Carousel', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-slider-push';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'carousel', 'slider', 'woocommerce', 'rating');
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
                'description' => __('Use 0 to show all available public reviews. Enter a product ID to filter the carousel.', 'legitx-reviews'),
            ));

            $this->add_control('note', array(
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => __('This widget renders through the public Legitx widget runtime with data-layout="carousel" and passes product_id for filtering.', 'legitx-reviews'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ));

            $this->end_controls_section();

            $this->start_controls_section('legitx_carousel_style', array(
                'label' => __('Carousel Style', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            ));

            $this->add_control('slides_visible', array(
                'label' => __('Slides Visible', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SELECT,
                'default' => '1',
                'options' => array(
                    '1' => __('1 Slide', 'legitx-reviews'),
                    '2' => __('2 Slides', 'legitx-reviews'),
                    '3' => __('3 Slides', 'legitx-reviews'),
                    '4' => __('4 Slides', 'legitx-reviews'),
                    '5' => __('5 Slides', 'legitx-reviews'),
                    '6' => __('6 Slides', 'legitx-reviews'),
                ),
            ));

            $this->add_control('review_limit', array(
                'label' => __('Total reviews (0 = inherit)', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER, 'default' => 0, 'min' => 0, 'max' => 48,
            ));
            $this->add_control('carousel_interval', array(
                'label' => __('Autoplay interval (seconds)', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER, 'default' => 5, 'min' => 1, 'max' => 30,
            ));
            $this->add_control('card_gap', array(
                'label' => __('Card Gap', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SLIDER,
                'size_units' => array('px'),
                'range' => array('px' => array('min' => 0, 'max' => 48, 'step' => 1)),
                'default' => array('unit' => 'px', 'size' => 24),
            ));

            $this->add_control('card_border_radius', array(
                'label' => __('Card Border Radius', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SLIDER,
                'size_units' => array('px'),
                'range' => array('px' => array('min' => 0, 'max' => 40, 'step' => 1)),
                'default' => array('unit' => 'px', 'size' => 12),
            ));

            $this->add_control('show_stars', array(
                'label' => __('Show Stars', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
            ));

            $this->add_control('show_reviewer', array(
                'label' => __('Show Reviewer Name', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
            ));

            $this->add_control('show_verified', array(
                'label' => __('Show Verified Badge', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
            ));

            $this->add_control('show_arrows', array(
                'label' => __('Show Arrows', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
            ));

            $this->add_control('show_dots', array(
                'label' => __('Show Dots', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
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
            $slides_visible = isset($settings['slides_visible']) ? max(1, min(6, absint($settings['slides_visible']))) : 1;
            $card_gap = isset($settings['card_gap']['size']) ? max(0, min(48, absint($settings['card_gap']['size']))) : 24;
            $card_radius = isset($settings['card_border_radius']['size']) ? max(0, min(40, absint($settings['card_border_radius']['size']))) : 12;
            $show_stars = (($settings['show_stars'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_reviewer = (($settings['show_reviewer'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_verified = (($settings['show_verified'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_arrows = (($settings['show_arrows'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_dots = (($settings['show_dots'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $instance_id = 'legitx-review-carousel-' . sanitize_html_class($this->get_id());
            echo '<div id="' . esc_attr($instance_id) . '" class="legitx-elementor-widget legitx-elementor-review-carousel">';
            echo '<div class="legitx-widget-container" data-product-id="' . esc_attr((string) $product_id) . '" data-layout="carousel" data-show-stars="' . esc_attr($show_stars) . '" data-show-reviewer="' . esc_attr($show_reviewer) . '"';
            $review_limit = min(48, absint($settings['review_limit'] ?? 0));
            $interval = max(1, min(30, absint($settings['carousel_interval'] ?? 5)));
            if ($mode !== 'inherit' && $review_limit > 0) echo ' data-limit="' . esc_attr($review_limit) . '"';
            if ($override($slides_visible, 1)) echo ' data-slides-visible="' . esc_attr($slides_visible) . '"';
            if ($override($card_gap, 24)) echo ' data-card-gap="' . esc_attr($card_gap) . '"';
            if ($override($interval, 5)) echo ' data-carousel-interval="' . esc_attr($interval) . '"';
            if ($override($card_radius, 12)) echo ' data-border-radius="' . esc_attr((string) $card_radius) . '"';
            if ($override($show_verified, 'yes')) echo ' data-show-verified-badge="' . esc_attr($show_verified) . '"';
            if ($override($show_arrows, 'yes')) echo ' data-show-arrows="' . esc_attr($show_arrows) . '"';
            if ($override($show_dots, 'yes')) echo ' data-show-dots="' . esc_attr($show_dots) . '"';
            echo '></div>';
            echo '</div>';
        }
    }
}