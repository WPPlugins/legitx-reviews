<?php
/**
 * Legitx Gutenberg block integration.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('LegitX_Gutenberg_Blocks')) {
    class LegitX_Gutenberg_Blocks {
        const VERSION = '2.9.5';

        public static function init() {
            add_action('init', array(__CLASS__, 'register_blocks'));
            add_action('enqueue_block_editor_assets', array(__CLASS__, 'enqueue_editor_assets'));
            add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue_frontend_assets'));
        }

        public static function register_blocks() {
            if (!function_exists('register_block_type')) return;
            foreach (self::get_blocks() as $slug => $title) {
                register_block_type('legitx/' . $slug, array(
                    'api_version' => 2,
                    'title' => $title,
                    'category' => 'widgets',
                    'icon' => self::block_icon($slug),
                    'description' => 'Display Legitx review content.',
                    'attributes' => self::block_attributes($slug),
                    'supports' => array('html' => false, 'align' => array('wide', 'full')),
                    'render_callback' => function ($attributes) use ($slug) {
                        return LegitX_Gutenberg_Blocks::render_block(is_array($attributes) ? $attributes : array(), $slug);
                    },
                ));
            }
        }

        private static function block_attributes($slug) {
            return array(
                'productId' => array('type' => 'number', 'default' => 0),
                'limit' => array('type' => 'number', 'default' => 12),
                'displayOverrideMode' => array('type' => 'string', 'default' => 'auto'),
                'slidesVisible' => array('type' => 'number', 'default' => 1),
                'carouselInterval' => array('type' => 'number', 'default' => 5),
                'layout' => array('type' => 'string', 'default' => self::default_layout($slug)),
                'primaryColor' => array('type' => 'string', 'default' => '#3b82f6'),
                'borderRadius' => array('type' => 'number', 'default' => 12),
                'columns' => array('type' => 'number', 'default' => 0),
                'imageGap' => array('type' => 'number', 'default' => 14),
                'imageBorderRadius' => array('type' => 'number', 'default' => 12),
                'showOverlay' => array('type' => 'boolean', 'default' => true),
                'lightbox' => array('type' => 'boolean', 'default' => true),
                'showVerifiedBadge' => array('type' => 'boolean', 'default' => true),
                'carouselGap' => array('type' => 'number', 'default' => 24),
                'showArrows' => array('type' => 'boolean', 'default' => true),
                'showDots' => array('type' => 'boolean', 'default' => true),
                'showTotal' => array('type' => 'boolean', 'default' => true),
                'formTitle' => array('type' => 'string', 'default' => 'Leave a review'),
                'buttonLabel' => array('type' => 'string', 'default' => 'Submit review'),
            );
        }

        public static function render_block($attributes, $slug) {
            $layout = isset($attributes['layout']) ? sanitize_key($attributes['layout']) : self::default_layout($slug);
            if ($slug === 'review-grid') $layout = 'grid';
            if ($slug === 'review-carousel') $layout = 'carousel';
            if ($slug === 'photo-gallery') $layout = 'photo_gallery';
            if ($slug === 'rating-summary') $layout = 'summary';
            if ($slug === 'rating-breakdown') $layout = 'rating_breakdown';
            if ($slug === 'review-form') $layout = 'review_form';
            if (!in_array($layout, array('list', 'grid', 'carousel', 'photo_gallery', 'summary', 'rating_breakdown', 'review_form'), true)) return '<div class="legitx-block legitx-empty"><p>Unsupported Legitx block layout.</p></div>';
            $product_id = absint($attributes['productId'] ?? 0);
            if (!$product_id && is_singular('product')) $product_id = get_the_ID();
            $data = array(
                'class' => 'legitx-widget-container legitx-gutenberg-runtime',
                'data-product-id' => (string) $product_id,
                'data-layout' => $layout,
                'data-limit' => (string) max(1, min(48, absint($attributes['limit'] ?? 12))),
                'data-primary-color' => self::color($attributes['primaryColor'] ?? ''),
                'data-border-radius' => (string) max(0, min(80, absint($attributes['borderRadius'] ?? 12))),
                'data-columns' => (string) max(0, min(6, absint($attributes['columns'] ?? 0))),
                'data-image-gap' => (string) max(0, min(80, absint($attributes['imageGap'] ?? 14))),
                'data-image-border-radius' => (string) max(0, min(80, absint($attributes['imageBorderRadius'] ?? 12))),
                'data-show-overlay' => empty($attributes['showOverlay']) ? 'no' : 'yes',
                'data-lightbox' => empty($attributes['lightbox']) ? 'no' : 'yes',
                'data-show-verified-badge' => empty($attributes['showVerifiedBadge'] ?? true) ? 'no' : 'yes',
                'data-carousel-gap' => (string) max(0, min(80, absint($attributes['carouselGap'] ?? 24))),
                'data-show-arrows' => empty($attributes['showArrows'] ?? true) ? 'no' : 'yes',
                'data-show-dots' => empty($attributes['showDots'] ?? true) ? 'no' : 'yes',
                'data-show-total' => empty($attributes['showTotal']) ? 'no' : 'yes',
                'data-form-title' => sanitize_text_field($attributes['formTitle'] ?? 'Leave a review'),
                'data-button-label' => sanitize_text_field($attributes['buttonLabel'] ?? 'Submit review'),
            );
            $mode = $attributes['displayOverrideMode'] ?? 'auto';
            $defaults = self::block_attributes($slug);
            $overrides = [
                'limit' => 'data-limit', 'columns' => 'data-columns', 'imageGap' => 'data-image-gap',
                'imageBorderRadius' => 'data-image-border-radius', 'carouselGap' => 'data-carousel-gap',
                'primaryColor' => 'data-primary-color', 'borderRadius' => 'data-border-radius',
                'showVerifiedBadge' => 'data-show-verified-badge', 'showArrows' => 'data-show-arrows',
                'showDots' => 'data-show-dots', 'formTitle' => 'data-form-title', 'buttonLabel' => 'data-button-label',
                'slidesVisible' => 'data-slides-visible', 'carouselInterval' => 'data-carousel-interval',
            ];
            $data['data-slides-visible'] = (string) max(1, min(6, absint($attributes['slidesVisible'] ?? 1)));
            $data['data-carousel-interval'] = (string) max(1, min(30, absint($attributes['carouselInterval'] ?? 5)));
            foreach ($overrides as $key => $attr) {
                if ($mode !== 'custom' && ($mode !== 'auto' || ($attributes[$key] ?? $defaults[$key]['default']) === $defaults[$key]['default'])) unset($data[$attr]);
            }
            return '<div' . self::attrs_to_html($data) . '></div>';
        }

        private static function attrs_to_html($attrs) {
            $html = '';
            foreach ($attrs as $key => $value) {
                if ($value === '') continue;
                $html .= ' ' . esc_attr($key) . '="' . esc_attr((string) $value) . '"';
            }
            return $html;
        }

        private static function color($value) {
            $color = sanitize_hex_color($value);
            return $color ? $color : '#3b82f6';
        }

        public static function enqueue_editor_assets() {
            wp_register_script('legitx-gutenberg-blocks', '', array('wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render'), self::VERSION, true);
            wp_enqueue_script('legitx-gutenberg-blocks');
            wp_add_inline_script('legitx-gutenberg-blocks', self::editor_js());
            wp_register_style('legitx-gutenberg-blocks', false, array(), self::VERSION);
            wp_enqueue_style('legitx-gutenberg-blocks');
            wp_add_inline_style('legitx-gutenberg-blocks', self::css() . self::editor_css());
        }

        public static function enqueue_frontend_assets() {
            wp_register_style('legitx-gutenberg-blocks', false, array(), self::VERSION);
            wp_enqueue_style('legitx-gutenberg-blocks');
            wp_add_inline_style('legitx-gutenberg-blocks', self::css());
        }

        private static function get_blocks() {
            return array(
                'reviews-list' => 'Legitx Reviews List',
                'review-grid' => 'Legitx Review Grid',
                'review-carousel' => 'Legitx Review Carousel',
                'rating-summary' => 'Legitx Rating Summary',
                'rating-breakdown' => 'Legitx Rating Breakdown',
                'photo-gallery' => 'Legitx Photo Gallery',
                'review-form' => 'Legitx Review Form',
            );
        }

        private static function default_layout($slug) {
            if ($slug === 'review-grid') return 'grid';
            if ($slug === 'review-carousel') return 'carousel';
            if ($slug === 'photo-gallery') return 'photo_gallery';
            if ($slug === 'rating-summary') return 'summary';
            if ($slug === 'rating-breakdown') return 'rating_breakdown';
            if ($slug === 'review-form') return 'review_form';
            return 'list';
        }

        private static function block_icon($slug) {
            if ($slug === 'photo-gallery') return 'format-gallery';
            if ($slug === 'review-carousel') return 'slides';
            if ($slug === 'rating-breakdown') return 'chart-bar';
            if ($slug === 'review-form') return 'feedback';
            return 'star-filled';
        }

        private static function css() {
            return '.legitx-block{font-family:inherit}.legitx-review-form-block,.legitx-empty{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px;box-shadow:0 1px 2px rgba(15,23,42,.06)}.legitx-small{font-size:12px;color:#64748b}.legitx-gutenberg-runtime:empty{min-height:90px;border:1px dashed #bfdbfe;background:#eff6ff;border-radius:12px;display:flex;align-items:center;justify-content:center;color:#1d4ed8;font-size:13px}.legitx-gutenberg-runtime:empty:before{content:"Legitx block preview loads on the frontend"}';
        }

        private static function editor_css() {
            return '.wp-block-legitx-reviews-list,.wp-block-legitx-review-grid,.wp-block-legitx-review-carousel,.wp-block-legitx-rating-summary,.wp-block-legitx-rating-breakdown,.wp-block-legitx-photo-gallery,.wp-block-legitx-review-form{position:relative;padding:12px;border:1px dashed transparent}.wp-block-legitx-reviews-list:hover,.wp-block-legitx-review-grid:hover,.wp-block-legitx-review-carousel:hover,.wp-block-legitx-rating-summary:hover,.wp-block-legitx-rating-breakdown:hover,.wp-block-legitx-photo-gallery:hover,.wp-block-legitx-review-form:hover{border-color:#3b82f6}.legitx-editor-shell{position:relative;pointer-events:auto}.legitx-editor-preview{pointer-events:none}.legitx-editor-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#2563eb;margin:0 0 8px}.legitx-editor-placeholder{border:1px dashed #bfdbfe;background:#eff6ff;border-radius:10px;padding:14px;color:#1d4ed8}';
        }

        private static function editor_js() {
            return <<<'JS'
(function(wp){
  if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) return;
  var el = wp.element.createElement;
  var InspectorControls = wp.blockEditor.InspectorControls;
  var useBlockProps = wp.blockEditor.useBlockProps;
  var PanelBody = wp.components.PanelBody;
  var TextControl = wp.components.TextControl;
  var RangeControl = wp.components.RangeControl;
  var SelectControl = wp.components.SelectControl;
  var ToggleControl = wp.components.ToggleControl;
  var ServerSideRender = wp.serverSideRender;
  var blocks = {'reviews-list':'Legitx Reviews List','review-grid':'Legitx Review Grid','review-carousel':'Legitx Review Carousel','rating-summary':'Legitx Rating Summary','rating-breakdown':'Legitx Rating Breakdown','photo-gallery':'Legitx Photo Gallery','review-form':'Legitx Review Form'};
  var defaultLayout = function(slug){ if (slug === 'review-grid') return 'grid'; if (slug === 'review-carousel') return 'carousel'; if (slug === 'photo-gallery') return 'photo_gallery'; if (slug === 'rating-summary') return 'summary'; if (slug === 'rating-breakdown') return 'rating_breakdown'; if (slug === 'review-form') return 'review_form'; return 'list'; };
  var fixedLayoutSlugs = ['review-grid','review-carousel','photo-gallery','rating-summary','rating-breakdown','review-form'];
  var layoutOptions = [{ label: 'List', value: 'list' },{ label: 'Grid', value: 'grid' },{ label: 'Carousel', value: 'carousel' },{ label: 'Photo Gallery', value: 'photo_gallery' },{ label: 'Rating Summary', value: 'summary' },{ label: 'Rating Breakdown', value: 'rating_breakdown' }];
  Object.keys(blocks).forEach(function(slug){
    var blockName = 'legitx/' + slug;
    if (wp.blocks.getBlockType && wp.blocks.getBlockType(blockName) && wp.blocks.unregisterBlockType) wp.blocks.unregisterBlockType(blockName);
    wp.blocks.registerBlockType(blockName, {
      title: blocks[slug], icon: slug === 'photo-gallery' ? 'format-gallery' : (slug === 'rating-breakdown' ? 'chart-bar' : (slug === 'review-form' ? 'feedback' : 'star-filled')), category: 'widgets', description: 'Display Legitx review content.', supports: { html: false, align: ['wide', 'full'] },
      attributes: {
        displayOverrideMode: {type: 'string', default: 'auto'}, slidesVisible: {type:'number', default:1}, carouselInterval: {type:'number', default:5},
        productId: { type: 'number', default: 0 }, limit: { type: 'number', default: 12 }, layout: { type: 'string', default: defaultLayout(slug) },
        primaryColor: { type: 'string', default: '#3b82f6' }, borderRadius: { type: 'number', default: 12 }, columns: { type: 'number', default: 0 },
        imageGap: { type: 'number', default: 14 }, imageBorderRadius: { type: 'number', default: 12 }, showOverlay: { type: 'boolean', default: true }, lightbox: { type: 'boolean', default: true },
        showVerifiedBadge: { type: 'boolean', default: true }, carouselGap: { type: 'number', default: 24 }, showArrows: { type: 'boolean', default: true }, showDots: { type: 'boolean', default: true }, showTotal: { type: 'boolean', default: true },
        formTitle: { type: 'string', default: 'Leave a review' }, buttonLabel: { type: 'string', default: 'Submit review' }
      },
      edit: function(props){
        var attrs = props.attributes;
        var blockProps = useBlockProps ? useBlockProps({ className: 'legitx-editor-shell' }) : { className: 'legitx-editor-shell' };
        var layout = attrs.layout || defaultLayout(slug);
        var fixedLayout = fixedLayoutSlugs.indexOf(slug) !== -1;
        var productValue = attrs.productId === 0 ? '0' : (attrs.productId || '');
        var settingsControls = [
          el(SelectControl, {key:'displayOverrideMode', label:'Display settings', value:attrs.displayOverrideMode || 'auto', options:[{label:'Inherit, keep changed values',value:'auto'},{label:'Use global defaults',value:'inherit'},{label:'Use local values',value:'custom'}], onChange:function(value){props.setAttributes({displayOverrideMode:value});}}),
          el(TextControl, { key: 'productId', label: 'Product ID', help: 'Use 0 for a general review form or all reviews.', value: productValue, onChange: function(value){ props.setAttributes({ productId: parseInt(value, 10) || 0 }); } }),
          slug !== 'review-form' && el(RangeControl, { key: 'limit', label: layout === 'photo_gallery' ? 'Photo limit' : 'Total review limit', min: 1, max: 48, value: attrs.limit || 12, onChange: function(value){ props.setAttributes({ limit: value || 12 }); } }),
          slug === 'review-form' && el(TextControl, { key: 'formTitle', label: 'Form Title', value: attrs.formTitle || 'Leave a review', onChange: function(value){ props.setAttributes({ formTitle: value }); } }),
          slug === 'review-form' && el(TextControl, { key: 'buttonLabel', label: 'Button Label', value: attrs.buttonLabel || 'Submit review', onChange: function(value){ props.setAttributes({ buttonLabel: value }); } }),
          !fixedLayout && el(SelectControl, { key: 'layout', label: 'Layout', value: layout, options: layoutOptions, onChange: function(value){ props.setAttributes({ layout: value }); } })
        ];
        var styleControls = [
          el(TextControl, { key: 'primaryColor', label: 'Primary Color', value: attrs.primaryColor || '#3b82f6', onChange: function(value){ props.setAttributes({ primaryColor: value }); } }),
          el(RangeControl, { key: 'borderRadius', label: 'Border Radius', min: 0, max: 80, value: attrs.borderRadius ?? 12, onChange: function(value){ props.setAttributes({ borderRadius: value || 0 }); } })
        ];
        if (slug !== 'review-form') styleControls.push(el(ToggleControl, { key: 'showVerifiedBadge', label: 'Show Verified Badge', checked: attrs.showVerifiedBadge !== false, onChange: function(value){ props.setAttributes({ showVerifiedBadge: value }); } }));
        if (layout === 'list' || layout === 'grid' || layout === 'photo_gallery') styleControls.push(el(RangeControl, { key: 'columns', label: 'Columns (0 = auto)', min: 0, max: 6, value: attrs.columns || 0, onChange: function(value){ props.setAttributes({ columns: value || 0 }); } }));
        if (layout === 'photo_gallery') styleControls.push(
          el(RangeControl, { key: 'imageGap', label: 'Image Gap', min: 0, max: 80, value: attrs.imageGap ?? 14, onChange: function(value){ props.setAttributes({ imageGap: value || 0 }); } }),
          el(RangeControl, { key: 'imageBorderRadius', label: 'Image Border Radius', min: 0, max: 80, value: attrs.imageBorderRadius ?? 12, onChange: function(value){ props.setAttributes({ imageBorderRadius: value || 0 }); } }),
          el(ToggleControl, { key: 'showOverlay', label: 'Show Reviewer Overlay', checked: attrs.showOverlay !== false, onChange: function(value){ props.setAttributes({ showOverlay: value }); } }),
          el(ToggleControl, { key: 'lightbox', label: 'Enable Lightbox', checked: attrs.lightbox !== false, onChange: function(value){ props.setAttributes({ lightbox: value }); } })
        );
        if (layout === 'carousel') styleControls.push(
          el(RangeControl, {key:'slidesVisible',label:'Visible cards', min:1,max:6,value:attrs.slidesVisible || 1,onChange:function(value){props.setAttributes({slidesVisible:value || 1});}}),
          el(RangeControl, {key:'carouselInterval',label:'Autoplay interval (seconds)',min:1,max:30,value:attrs.carouselInterval || 5,onChange:function(value){props.setAttributes({carouselInterval:value || 5});}}),
          el(RangeControl, { key: 'carouselGap', label: 'Carousel Gap', min: 0, max: 80, value: attrs.carouselGap ?? 24, onChange: function(value){ props.setAttributes({ carouselGap: value || 0 }); } }),
          el(ToggleControl, { key: 'showArrows', label: 'Show Arrows', checked: attrs.showArrows !== false, onChange: function(value){ props.setAttributes({ showArrows: value }); } }),
          el(ToggleControl, { key: 'showDots', label: 'Show Dots', checked: attrs.showDots !== false, onChange: function(value){ props.setAttributes({ showDots: value }); } })
        );
        if (layout === 'rating_breakdown') styleControls.push(el(ToggleControl, { key: 'showTotal', label: 'Show Total', checked: attrs.showTotal !== false, onChange: function(value){ props.setAttributes({ showTotal: value }); } }));
        return el('div', blockProps,
          el(InspectorControls, {}, el(PanelBody, { title: 'Legitx settings', initialOpen: true }, settingsControls)),
          el(InspectorControls, { group: 'styles' }, el(PanelBody, { title: 'Legitx style options', initialOpen: true }, styleControls)),
          el(InspectorControls, {}, el(PanelBody, { title: 'Legitx style options', initialOpen: false }, styleControls)),
          el('div', { className: 'legitx-editor-label' }, blocks[slug]),
          el('div', { className: 'legitx-editor-preview' }, el(ServerSideRender, { block: blockName, attributes: attrs }))
        );
      },
      save: function(){ return null; }
    });
  });
})(window.wp);
JS;
        }
    }
}

LegitX_Gutenberg_Blocks::init();
