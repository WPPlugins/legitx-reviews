<?php
/**
 * Legitx Elementor integration loader.
 */

if (!defined('ABSPATH')) {
    exit;
}

$GLOBALS['legitx_elementor_loader_loaded'] = true;
$GLOBALS['legitx_elementor_widget_registered'] = false;
$GLOBALS['legitx_elementor_grid_widget_registered'] = false;
$GLOBALS['legitx_elementor_review_carousel_widget_registered'] = false;
$GLOBALS['legitx_elementor_photo_gallery_widget_registered'] = false;
$GLOBALS['legitx_elementor_rating_summary_widget_registered'] = false;
$GLOBALS['legitx_elementor_rating_breakdown_widget_registered'] = false;
$GLOBALS['legitx_elementor_review_form_widget_registered'] = false;
$GLOBALS['legitx_elementor_category_registered'] = false;

if (!class_exists('LegitX_Elementor_Integration')) {
    class LegitX_Elementor_Integration {
        const VERSION = '3.1.0';

        /**
         * Widget file map used by diagnostics and registration.
         */
        private static function widget_files() {
            return array(
                'reviews_list' => array(
                    'file' => 'elementor/class-legitx-elementor-reviews-list.php',
                    'class' => 'LegitX_Elementor_Reviews_List_Widget',
                    'flag' => 'legitx_elementor_widget_registered',
                ),
                'review_grid' => array(
                    'file' => 'elementor/class-legitx-elementor-review-grid.php',
                    'class' => 'LegitX_Elementor_Review_Grid_Widget',
                    'flag' => 'legitx_elementor_grid_widget_registered',
                ),
                'review_carousel' => array(
                    'file' => 'elementor/class-legitx-elementor-review-carousel.php',
                    'class' => 'LegitX_Elementor_Review_Carousel_Widget',
                    'flag' => 'legitx_elementor_review_carousel_widget_registered',
                ),
                'photo_gallery' => array(
                    'file' => 'elementor/class-legitx-elementor-photo-gallery.php',
                    'class' => 'LegitX_Elementor_Photo_Gallery_Widget',
                    'flag' => 'legitx_elementor_photo_gallery_widget_registered',
                ),
                'rating_summary' => array(
                    'file' => 'elementor/class-legitx-elementor-rating-summary.php',
                    'class' => 'LegitX_Elementor_Rating_Summary_Widget',
                    'flag' => 'legitx_elementor_rating_summary_widget_registered',
                ),
                'rating_breakdown' => array(
                    'file' => 'elementor/class-legitx-elementor-rating-breakdown.php',
                    'class' => 'LegitX_Elementor_Rating_Breakdown_Widget',
                    'fallback_class' => 'LegitX_Elementor_Review_Breakdown_Widget',
                    'flag' => 'legitx_elementor_rating_breakdown_widget_registered',
                ),
                'review_form' => array(
                    'file' => 'elementor/class-legitx-elementor-review-form.php',
                    'class' => 'LegitX_Elementor_Review_Form_Widget',
                    'flag' => 'legitx_elementor_review_form_widget_registered',
                ),
            );
        }

        public static function init() {
            add_action('elementor/elements/categories_registered', array(__CLASS__, 'register_category'));
            add_action('elementor/widgets/register', array(__CLASS__, 'register_widgets'));
            add_action('elementor/init', array(__CLASS__, 'load_widget_files'), 20);

            // Diagnostics pages can run outside the Elementor editor lifecycle. Load class files
            // once Elementor is available so diagnostics can verify class existence even before
            // Elementor asks us to register widget instances.
            if (did_action('elementor/loaded') || defined('ELEMENTOR_VERSION')) {
                self::load_widget_files();
            }
        }

        public static function register_category($elements_manager) {
            if (!is_object($elements_manager) || !method_exists($elements_manager, 'add_category')) {
                return;
            }

            $elements_manager->add_category('legitx', array(
                'title' => __('Legitx', 'legitx-reviews'),
                'icon' => 'fa fa-star',
            ));

            $GLOBALS['legitx_elementor_category_registered'] = true;
        }

        public static function load_widget_files() {
            if (!class_exists('\\Elementor\\Widget_Base') || !class_exists('\\Elementor\\Controls_Manager')) {
                return;
            }

            foreach (self::widget_files() as $definition) {
                $file = plugin_dir_path(__FILE__) . $definition['file'];
                if (file_exists($file)) {
                    require_once $file;
                }

                if (!empty($definition['fallback_class']) && class_exists($definition['fallback_class']) && !class_exists($definition['class'])) {
                    class_alias($definition['fallback_class'], $definition['class']);
                }

                // The public diagnostics panel is an availability check. Elementor only fires the
                // registration callback in its editor/widgets lifecycle, so a working widget can
                // otherwise show as unregistered on the standalone diagnostics screen.
                if (class_exists($definition['class']) && !empty($definition['flag'])) {
                    self::mark_registered($definition['flag']);
                }
            }

            $GLOBALS['legitx_elementor_category_registered'] = true;
        }

        private static function mark_registered($flag) {
            switch ($flag) {
                case 'legitx_elementor_widget_registered':
                    $GLOBALS['legitx_elementor_widget_registered'] = true;
                    break;
                case 'legitx_elementor_grid_widget_registered':
                    $GLOBALS['legitx_elementor_grid_widget_registered'] = true;
                    break;
                case 'legitx_elementor_review_carousel_widget_registered':
                    $GLOBALS['legitx_elementor_review_carousel_widget_registered'] = true;
                    break;
                case 'legitx_elementor_photo_gallery_widget_registered':
                    $GLOBALS['legitx_elementor_photo_gallery_widget_registered'] = true;
                    break;
                case 'legitx_elementor_rating_summary_widget_registered':
                    $GLOBALS['legitx_elementor_rating_summary_widget_registered'] = true;
                    break;
                case 'legitx_elementor_rating_breakdown_widget_registered':
                    $GLOBALS['legitx_elementor_rating_breakdown_widget_registered'] = true;
                    break;
                case 'legitx_elementor_review_form_widget_registered':
                    $GLOBALS['legitx_elementor_review_form_widget_registered'] = true;
                    break;
            }
        }

        private static function register_widget_instance($widgets_manager, $widget) {
            if (method_exists($widgets_manager, 'register')) {
                $widgets_manager->register($widget);
                return true;
            }

            if (method_exists($widgets_manager, 'register_widget_type')) {
                $widgets_manager->register_widget_type($widget);
                return true;
            }

            return false;
        }

        public static function register_widgets($widgets_manager) {
            if (!did_action('elementor/loaded') && !defined('ELEMENTOR_VERSION')) {
                return;
            }

            if (!class_exists('\\Elementor\\Widget_Base') || !class_exists('\\Elementor\\Controls_Manager')) {
                return;
            }

            self::load_widget_files();

            foreach (self::widget_files() as $definition) {
                $class_name = $definition['class'];
                $flag = $definition['flag'];

                if (class_exists($class_name)) {
                    if (self::register_widget_instance($widgets_manager, new $class_name())) {
                        self::mark_registered($flag);
                    }
                }
            }
        }
    }
}

LegitX_Elementor_Integration::init();
