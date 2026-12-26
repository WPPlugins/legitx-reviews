<?php
/**
 * Legitx Elementor Photo Gallery widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists('\\Elementor\\Widget_Base') && !class_exists('LegitX_Elementor_Photo_Gallery_Widget')) {
    class LegitX_Elementor_Photo_Gallery_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'legitx_photo_gallery';
        }

        public function get_title() {
            return __('Legitx Photo Gallery', 'legitx-reviews');
        }

        public function get_icon() {
            return 'eicon-gallery-grid';
        }

        public function get_categories() {
            return array('legitx', 'general');
        }

        public function get_keywords() {
            return array('legitx', 'reviews', 'photo', 'photos', 'gallery', 'woocommerce', 'rating');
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
                'description' => __('Use 0 to show all photo reviews. Enter a product ID to filter the gallery.', 'legitx-reviews'),
            ));

            $this->add_control('limit', array(
                'label' => __('Photo limit', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::NUMBER,
                'default' => 24,
                'min' => 1,
                'max' => 48,
                'description' => __('Maximum number of individual photos to display.', 'legitx-reviews'),
            ));

            $this->add_control('note', array(
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => __('This widget uses the same runtime renderer as [legitx_photo_gallery]. Product ID 0 shows all photo reviews.', 'legitx-reviews'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ));

            $this->end_controls_section();

            $this->start_controls_section('legitx_gallery_style', array(
                'label' => __('Gallery Style', 'legitx-reviews'),
                'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            ));

            $this->add_control('columns', array(
                'label' => __('Columns', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SELECT,
                'default' => '0',
                'options' => array('0' => __('Auto', 'legitx-reviews'), '2' => __('2 Columns', 'legitx-reviews'), '3' => __('3 Columns', 'legitx-reviews'), '4' => __('4 Columns', 'legitx-reviews'), '5' => __('5 Columns', 'legitx-reviews'), '6' => __('6 Columns', 'legitx-reviews')),
            ));

            $this->add_control('image_gap', array(
                'label' => __('Image Gap', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SLIDER,
                'size_units' => array('px'),
                'range' => array('px' => array('min' => 0, 'max' => 48, 'step' => 1)),
                'default' => array('unit' => 'px', 'size' => 14),
            ));

            $this->add_control('image_border_radius', array(
                'label' => __('Image Border Radius', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SLIDER,
                'size_units' => array('px'),
                'range' => array('px' => array('min' => 0, 'max' => 40, 'step' => 1)),
                'default' => array('unit' => 'px', 'size' => 12),
            ));

            $this->add_control('show_overlay', array(
                'label' => __('Show Reviewer Overlay', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('Show', 'legitx-reviews'),
                'label_off' => __('Hide', 'legitx-reviews'),
                'return_value' => 'yes',
                'default' => 'yes',
            ));

            $this->add_control('lightbox', array(
                'label' => __('Lightbox', 'legitx-reviews'),
                'type' => \Elementor\Controls_Manager::SWITCHER,
                'label_on' => __('On', 'legitx-reviews'),
                'label_off' => __('Off', 'legitx-reviews'),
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
            $raw_product_id = $settings['product_id'] ?? 0;
            $product_id = is_numeric($raw_product_id) ? max(0, absint($raw_product_id)) : 0;
            $limit = isset($settings['limit']) ? max(1, min(48, absint($settings['limit']))) : 24;
            $columns = isset($settings['columns']) ? absint($settings['columns']) : 0;
            $gap = isset($settings['image_gap']['size']) ? max(0, min(48, absint($settings['image_gap']['size']))) : 14;
            $radius = isset($settings['image_border_radius']['size']) ? max(0, min(40, absint($settings['image_border_radius']['size']))) : 12;
            $show_overlay = (($settings['show_overlay'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $lightbox = (($settings['lightbox'] ?? 'yes') === 'yes') ? 'yes' : 'no';
            $instance_id = 'legitx-photo-gallery-' . sanitize_html_class($this->get_id());
            $wrapper_classes = array('legitx-elementor-widget', 'legitx-elementor-photo-gallery');

            if ($show_overlay !== 'yes') {
                $wrapper_classes[] = 'legitx-photo-gallery-overlay-disabled';
            }

            if ($lightbox !== 'yes') {
                $wrapper_classes[] = 'legitx-photo-gallery-lightbox-disabled';
            }

            $instance_style = '';
            if ($override($gap, 14)) $instance_style .= '--legitx-gallery-gap:' . (int) $gap . 'px;';
            if ($override($radius, 12)) $instance_style .= '--legitx-gallery-radius:' . (int) $radius . 'px;';
            echo '<div id="' . esc_attr($instance_id) . '" style="' . esc_attr($instance_style) . '" class="' . esc_attr(implode(' ', $wrapper_classes)) . '">';
            echo '<div class="legitx-widget-container" data-layout="photo_gallery" data-product-id="' . esc_attr((string) $product_id) . '" data-show-overlay="' . esc_attr($show_overlay) . '" data-lightbox="' . esc_attr($lightbox) . '"';
            if ($override($gap, 14)) echo ' data-image-gap="' . esc_attr($gap) . '"';
            if ($override($limit, 24)) echo ' data-limit="' . esc_attr((string) $limit) . '"';
            if ($override($columns, 0)) echo ' data-columns="' . esc_attr((string) $columns) . '"';
            if ($override($radius, 12)) echo ' data-image-border-radius="' . esc_attr((string) $radius) . '"';
            echo '></div>';
            echo '</div>';

        }
    }
}
