<?php
/**
 * Legitx Elementor Review Breakdown widget.
 * Deployment marker: rating breakdown controls.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\\Elementor\\Widget_Base') && !class_exists('LegitX_Elementor_Review_Breakdown_Widget')) {
    class LegitX_Elementor_Review_Breakdown_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_review_breakdown_widget';
        }

        public function get_title() {
            return __('Legitx Review Breakdown', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-skill-bar';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'review breakdown', 'rating breakdown', 'bars', 'woocommerce');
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
                'raw' => __('This widget renders a 5-star to 1-star rating distribution using the shared public Legitx widget runtime.', 'legitx-reviews'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ));

            $this->end_controls_section();

            $this->start_controls_section('legitx_breakdown_style', array(
                'label' => __('Breakdown Style', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            ));

            $this->add_control('card_padding', array('label' => __('Card Padding', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 12, 'max' => 80, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 28)));
            $this->add_control('card_border_radius', array('label' => __('Card Border Radius', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 0, 'max' => 40, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 12)));
            $this->add_control('bar_gap', array('label' => __('Bar Gap', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 4, 'max' => 28, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 10)));
            $this->add_control('bar_height', array('label' => __('Bar Height', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 4, 'max' => 28, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 10)));
            $this->add_control('bar_border_radius', array('label' => __('Bar Border Radius', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SLIDER, 'size_units' => array('px'), 'range' => array('px' => array('min' => 0, 'max' => 20, 'step' => 1)), 'default' => array('unit' => 'px', 'size' => 10)));
            $this->add_control('show_title', array('label' => __('Show Title', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_total', array('label' => __('Show Total Reviews', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_labels', array('label' => __('Show Star Labels', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_counts', array('label' => __('Show Counts', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));
            $this->add_control('show_percentages', array('label' => __('Show Percentages', 'legitx-reviews'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'label_on' => __('Show', 'legitx-reviews'), 'label_off' => __('Hide', 'legitx-reviews'), 'return_value' => 'yes', 'default' => 'yes'));

            $this->end_controls_section();
        }

        protected function render() {
            $settings = $this->get_settings_for_display();
            $mode = $settings['display_override_mode'] ?? 'auto';
            $override = static function ($value, $legacy_default) use ($mode) {
                return $mode === 'custom' || ($mode === 'auto' && $value !== $legacy_default);
            };
            $product_id = isset($settings['product_id']) ? absint($settings['product_id']) : 0;
            $card_padding = isset($settings['card_padding']['size']) ? max(12, min(80, absint($settings['card_padding']['size']))) : 28;
            $card_radius = isset($settings['card_border_radius']['size']) ? max(0, min(40, absint($settings['card_border_radius']['size']))) : 12;
            $bar_gap = isset($settings['bar_gap']['size']) ? max(4, min(28, absint($settings['bar_gap']['size']))) : 10;
            $bar_height = isset($settings['bar_height']['size']) ? max(4, min(28, absint($settings['bar_height']['size']))) : 10;
            $bar_radius = isset($settings['bar_border_radius']['size']) ? max(0, min(20, absint($settings['bar_border_radius']['size']))) : 10;
            $show_title = (($settings['show_title'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_total = (($settings['show_total'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_labels = (($settings['show_labels'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_counts = (($settings['show_counts'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $show_percentages = (($settings['show_percentages'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $instance_id = 'legitx-rating-breakdown-' . sanitize_html_class($this->get_id());

            if ($product_id < 1 && function_exists('is_singular') && is_singular('product')) {
                $product_id = get_the_ID() ? absint(get_the_ID()) : 0;
            }

            $instance_style = '';
            $instance_style .= '--legitx-card-padding:' . (int) $card_padding . 'px;';
            $instance_style .= '--legitx-bar-gap:' . (int) $bar_gap . 'px;';
            $instance_style .= '--legitx-bar-height:' . (int) $bar_height . 'px;';
            $instance_style .= '--legitx-bar-radius:' . (int) $bar_radius . 'px;';
            echo '<div id="' . esc_attr($instance_id) . '" style="' . esc_attr($instance_style) . '" class="legitx-elementor-widget legitx-elementor-review-breakdown">';
            echo '<div class="legitx-widget-container" data-product-id="' . esc_attr((string) $product_id) . '" data-layout="rating_breakdown" data-card-padding="' . esc_attr((string) $card_padding) . '" data-bar-gap="' . esc_attr((string) $bar_gap) . '" data-bar-height="' . esc_attr((string) $bar_height) . '" data-bar-border-radius="' . esc_attr((string) $bar_radius) . '" data-show-title="' . esc_attr($show_title) . '" data-show-total="' . esc_attr($show_total) . '" data-show-labels="' . esc_attr($show_labels) . '" data-show-counts="' . esc_attr($show_counts) . '" data-show-percentages="' . esc_attr($show_percentages) . '"';
            if ($override($card_radius, 12)) echo ' data-border-radius="' . esc_attr((string) $card_radius) . '"';
            echo '></div>';
            echo '</div>';
        }
    }
}