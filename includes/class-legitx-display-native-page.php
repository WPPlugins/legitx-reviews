<?php
/**
 * EVO canvas-first editor for global review display defaults.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-display-layout-settings.php';

if (!class_exists('Legitx_Display_Native_Page')) {
    class Legitx_Display_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-display';
        const OPTION_KEY = 'legitx_display_settings';

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
            add_action('admin_init', [$this, 'handle_save']);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page = '') {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        private function defaults() {
            return [
                'layout' => 'list', 'columns' => 3, 'reviewsPerPage' => 12,
                'primaryColor' => '#2563eb', 'starColor' => '#f59e0b',
                'backgroundColor' => '#ffffff', 'textColor' => '#172033',
                'borderColor' => '#e2e8f0', 'borderRadius' => 12,
                'fontFamily' => 'system', 'cardStyle' => 'bordered',
                'showRatingSummary' => true, 'showFilters' => true,
                'showSearch' => true, 'showSort' => true,
                'showVerifiedBadge' => true, 'showReviewerAvatar' => true,
                'showReviewDate' => true, 'showProductName' => true,
                'showPhotos' => true, 'imageShape' => 'rounded', 'imageSize' => 'medium',
                'carouselAutoplay' => false, 'carouselArrows' => true, 'carouselDots' => true,
                'formTitle' => 'Leave a review', 'formButtonLabel' => 'Submit review',
                'formSuccessMessage' => 'Thanks. Your review has been submitted for approval.',
            ] + Legitx_Display_Layout_Settings::normalize([]);
        }

        private function settings() {
            $stored = get_option(self::OPTION_KEY, []);
            $legacy = get_option('legitx_settings', []);
            $merged = array_merge(is_array($legacy) ? $legacy : [], is_array($stored) ? $stored : []);
            return array_replace($this->defaults(), array_intersect_key($merged, $this->defaults()), Legitx_Display_Layout_Settings::normalize($merged));
        }

        private function choice($value, $allowed, $fallback) {
            $value = sanitize_key($value);
            return in_array($value, $allowed, true) ? $value : $fallback;
        }

        private function color($value, $fallback) {
            $color = sanitize_hex_color($value);
            return $color ?: $fallback;
        }

        public function handle_save() {
            $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
            if (!$this->is_this_page() || $method !== 'POST') return;
            if (!current_user_can('manage_options')) wp_die(esc_html__('You do not have permission to change display settings.', 'legitx-reviews'));
            check_admin_referer('legitx_save_display_settings', 'legitx_display_nonce');

            if (isset($_POST['legitx_reset_display'])) {
                if (!is_string($_POST['legitx_reset_display']) || sanitize_text_field(wp_unslash($_POST['legitx_reset_display'])) !== '1') wp_die(esc_html__('Invalid display reset request.', 'legitx-reviews'));
                update_option(self::OPTION_KEY, $this->defaults(), false);
                wp_safe_redirect(add_query_arg(['page' => self::PAGE_SLUG, 'legitx_display_reset' => '1'], admin_url('admin.php')));
                exit;
            }

            if (!isset($_POST['display']) || !is_array($_POST['display'])) wp_die(esc_html__('Invalid display settings.', 'legitx-reviews'));
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The form array is validated by sanitize_form_settings; each known field is checked and sanitized separately.
            $raw = wp_unslash($_POST['display']);
            $settings = $this->sanitize_form_settings($raw);
            if ($settings === null) wp_die(esc_html__('Invalid display settings. Check the field values and try again.', 'legitx-reviews'));
            update_option(self::OPTION_KEY, $settings, false);
            wp_safe_redirect(add_query_arg(['page' => self::PAGE_SLUG, 'legitx_display_saved' => '1'], admin_url('admin.php')));
            exit;
        }

        private function sanitize_form_settings($raw) {
            if (!is_array($raw) || !$raw) return null;
            $defaults = $this->defaults();
            // The browser sends scalar form values. Reject arrays before passing them
            // to scalar validators (e.g. sanitize_hex_color), and accept only known fields.
            foreach ($raw as $key => $value) {
                if (!array_key_exists($key, $defaults) || !is_string($value)) return null;
            }
            foreach ((['columns' => [0,4], 'reviewsPerPage' => [1,48], 'borderRadius' => [0,40]] + Legitx_Display_Layout_Settings::ranges()) as $key => $range) {
                if (isset($raw[$key]) && (!preg_match('/^[0-9]+$/D', $raw[$key]) || strlen($raw[$key]) > 10 || (float) $raw[$key] < $range[0] || (float) $raw[$key] > $range[1])) return null;
            }
            $settings = [
                'layout' => $this->choice($raw['layout'] ?? '', ['list', 'grid', 'carousel'], $defaults['layout']),
                'columns' => max(0, min(4, absint($raw['columns'] ?? $defaults['columns']))),
                'reviewsPerPage' => max(1, min(48, absint($raw['reviewsPerPage'] ?? $defaults['reviewsPerPage']))),
                'primaryColor' => $this->color($raw['primaryColor'] ?? '', $defaults['primaryColor']),
                'starColor' => $this->color($raw['starColor'] ?? '', $defaults['starColor']),
                'backgroundColor' => $this->color($raw['backgroundColor'] ?? '', $defaults['backgroundColor']),
                'textColor' => $this->color($raw['textColor'] ?? '', $defaults['textColor']),
                'borderColor' => $this->color($raw['borderColor'] ?? '', $defaults['borderColor']),
                'borderRadius' => max(0, min(40, absint($raw['borderRadius'] ?? $defaults['borderRadius']))),
                'fontFamily' => $this->choice($raw['fontFamily'] ?? '', ['system', 'inter', 'inherit', 'serif'], $defaults['fontFamily']),
                'cardStyle' => $this->choice($raw['cardStyle'] ?? '', ['bordered', 'elevated', 'minimal'], $defaults['cardStyle']),
                'imageShape' => $this->choice($raw['imageShape'] ?? '', ['rounded', 'square', 'circle'], $defaults['imageShape']),
                'imageSize' => $this->choice($raw['imageSize'] ?? '', ['small', 'medium', 'large'], $defaults['imageSize']),
                'formTitle' => sanitize_text_field($raw['formTitle'] ?? $defaults['formTitle']),
                'formButtonLabel' => sanitize_text_field($raw['formButtonLabel'] ?? $defaults['formButtonLabel']),
                'formSuccessMessage' => sanitize_text_field($raw['formSuccessMessage'] ?? $defaults['formSuccessMessage']),
            ];
            foreach (['showRatingSummary', 'showFilters', 'showSearch', 'showSort', 'showVerifiedBadge', 'showReviewerAvatar', 'showReviewDate', 'showProductName', 'showPhotos', 'carouselAutoplay', 'carouselArrows', 'carouselDots'] as $key) {
                if (isset($raw[$key]) && !in_array($raw[$key], ['0', '1'], true)) return null;
                $settings[$key] = ($raw[$key] ?? '') === '1';
            }
            $profiles = $this->settings();
            // Legacy form submissions can still seed the previously shared values.
            if (isset($raw['columns'])) { unset($profiles['gridColumns'], $profiles['galleryColumns']); }
            if (isset($raw['reviewsPerPage'])) { unset($profiles['listReviewsPerPage'], $profiles['gridReviewsPerPage'], $profiles['carouselReviewLimit'], $profiles['galleryPhotoLimit']); }
            $settings += Legitx_Display_Layout_Settings::normalize(array_replace($profiles, $raw));
            $settings['columns'] = $settings['gridColumns'];
            $counts = ['list' => 'listReviewsPerPage', 'grid' => 'gridReviewsPerPage', 'carousel' => 'carouselReviewLimit'];
            $settings['reviewsPerPage'] = $settings[$counts[$settings['layout']]];
            return $settings;
        }

        private function layout_number($settings, $key, $label, $help = '') {
            $range = Legitx_Display_Layout_Settings::ranges()[$key];
            echo '<label><span>' . esc_html($label);
            if ($help !== '') echo '<small>' . esc_html($help) . '</small>';
            echo '</span><input type="number" required min="' . esc_attr($range[0]) . '" max="' . esc_attr($range[1]) . '" name="display[' . esc_attr($key) . ']" value="' . esc_attr($settings[$key]) . '" data-profile-value="' . esc_attr($key) . '"></label>';
        }

        private function checkbox($settings, $key, $label, $help = '') {
            echo '<label class="legitx-display-check"><span><strong>' . esc_html($label) . '</strong>';
            if ($help !== '') echo '<small>' . esc_html($help) . '</small>';
            echo '</span><input type="checkbox" name="display[' . esc_attr($key) . ']" value="1" ' . checked(!empty($settings[$key]), true, false) . ' data-preview-key="' . esc_attr($key) . '"><span class="legitx-display-switch" aria-hidden="true"></span></label>';
        }

        private function shortcodes() {
            return [
                ['Reviews', '[legitx_reviews product_id="123"]', 'Product reviews using the global display defaults above.'],
                ['Review Grid', '[legitx_widget layout="grid" columns="3"]', 'A grid with per-instance layout and column overrides.'],
                ['Carousel', '[legitx_carousel]', 'Scrollable reviews using the saved carousel controls.'],
                ['Photo Gallery', '[legitx_photo_gallery lightbox="yes"]', 'Customer review photos with an optional lightbox.'],
                ['Rating Breakdown', '[legitx_rating_breakdown show_total="yes"]', 'Star-by-star distribution and review total.'],
                ['Review Form', '[legitx_review_form]', 'Public review form using the saved form copy.'],
            ];
        }

        private function preview($settings) {
            $style = '--lx-primary:' . $settings['primaryColor'] . ';--lx-star:' . $settings['starColor'] . ';--lx-bg:' . $settings['backgroundColor'] . ';--lx-text:' . $settings['textColor'] . ';--lx-border:' . $settings['borderColor'] . ';--lx-radius:' . absint($settings['borderRadius']) . 'px;';
            echo '<section class="legitx-display-preview" aria-label="Review widget preview with sample reviews">';
            echo '<div class="legitx-display-previewbar"><span>Sample review preview (not live store data)</span><div role="group" aria-label="Preview size"><button type="button" class="is-active" data-preview-device="desktop">Desktop</button><button type="button" data-preview-device="tablet">Tablet</button><button type="button" data-preview-device="mobile">Mobile</button></div></div>';
            echo '<div class="legitx-display-stage"><div class="legitx-widget-preview card-' . esc_attr($settings['cardStyle']) . ' font-' . esc_attr($settings['fontFamily']) . '" style="' . esc_attr($style) . '" data-layout="' . esc_attr($settings['layout']) . '">';
            echo '<div class="legitx-widget-summary"><div><strong>4.8</strong><span class="legitx-preview-stars" aria-label="4.8 out of 5 stars">★★★★★</span><small>Based on 128 reviews</small></div><button type="button">Write a review</button></div>';
            echo '<div class="legitx-widget-tools"><select data-preview-rating aria-label="Preview rating filter"><option>All ratings</option></select><input type="search" value="" placeholder="Search reviews" aria-label="Search preview reviews"><select data-preview-sort aria-label="Sort preview reviews"><option>Most recent</option></select></div>';
            echo '<div class="legitx-preview-carousel-controls" data-carousel-controls hidden aria-label="' . esc_attr__('Sample carousel controls', 'legitx-reviews') . '"><button type="button" class="button" data-carousel-pause hidden>' . esc_html__('Pause autoplay', 'legitx-reviews') . '</button><button type="button" class="button" data-carousel-prev aria-label="' . esc_attr__('Previous reviews', 'legitx-reviews') . '">‹</button><button type="button" class="button" data-carousel-next aria-label="' . esc_attr__('Next reviews', 'legitx-reviews') . '">›</button></div>';
            echo '<div class="legitx-widget-cards" data-preview-cards aria-label="' . esc_attr__('Sample reviews', 'legitx-reviews') . '">';
            $samples = [
                ['AM', 'Alex Morgan', 'Exactly what I hoped for', 'The quality is excellent and it arrived sooner than expected.', '★★★★★', true],
                ['JT', 'Jamie Taylor', 'Great product', 'Easy to use, nicely packaged, and the product matched the description.', '★★★★☆', false],
                ['SR', 'Sam Rivera', 'Would recommend', 'The finish looks even better in person.', '★★★★★', true],
                ['ML', 'Morgan Lee', 'Lovely details', 'A thoughtful design and a comfortable fit.', '★★★★★', false],
                ['CP', 'Casey Parker', 'Very pleased', 'Everything arrived in perfect condition.', '★★★★★', true],
                ['AD', 'Avery Davis', 'Good experience', 'Clear instructions and excellent service.', '★★★★☆', false],
            ];
            foreach ($samples as $index => $sample) {
                echo '<article' . ($index >= 2 ? ' hidden' : '') . '><div class="legitx-preview-reviewer"><span class="legitx-preview-avatar">' . esc_html($sample[0]) . '</span><div><strong>' . esc_html($sample[1]) . '</strong><small><span class="legitx-preview-verified">Verified purchase</span> <span class="legitx-preview-date">2 days ago</span> <span class="legitx-preview-product">Sample product</span></small></div></div><span class="legitx-preview-stars">' . esc_html($sample[4]) . '</span><h4>' . esc_html($sample[2]) . '</h4><p>' . esc_html($sample[3]) . '</p>';
                if ($sample[5]) echo '<div class="legitx-preview-photo" aria-label="Review photo placeholder"></div>';
                echo '</article>';
            }
            echo '</div><div class="legitx-preview-carousel-dots" data-carousel-dots hidden aria-label="' . esc_attr__('Sample carousel pagination', 'legitx-reviews') . '"></div><div class="legitx-preview-gallery" hidden>';
            for ($i = 0; $i < 6; $i++) echo '<div aria-hidden="true"></div>';
            echo '</div></div></div></section>';
        }

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options') || !$this->is_this_page($current_page)) return;
            $settings = $this->settings();
            legitx_native_header('Display', 'Design how reviews appear across your storefront');
            if (Legitx_View_Input::has('legitx_display_saved')) echo '<div class="notice notice-success is-dismissible"><p>Display settings saved.</p></div>';
            if (Legitx_View_Input::has('legitx_display_reset')) echo '<div class="notice notice-success is-dismissible"><p>Display settings reset to defaults.</p></div>';

            echo '<form method="post" class="legitx-display-editor" data-legitx-display-editor>';
            wp_nonce_field('legitx_save_display_settings', 'legitx_display_nonce');
            echo '<div class="legitx-display-toolbar"><div><strong>Review widget defaults</strong><span>Shortcode attributes and explicit Elementor or block overrides can change a single placement.</span></div><div><button type="submit" name="legitx_reset_display" value="1" class="button" data-confirm-reset>Reset defaults</button><button type="submit" class="button button-primary">Save changes</button></div></div>';
            echo '<div class="legitx-display-workspace"><aside class="legitx-display-properties">';

            echo '<details open><summary>Layout</summary><div class="legitx-display-fields">';
            echo '<label><span>Default layout<small>Choose the starting presentation.</small></span><select name="display[layout]" data-preview-key="layout">';
            foreach (['list' => 'List', 'grid' => 'Grid', 'carousel' => 'Carousel'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['layout'], $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label><label><span>Configure layout</span><select data-layout-profile>';
            foreach (['list' => 'List', 'carousel' => 'Carousel', 'grid' => 'Grid', 'photo_gallery' => 'Photo Gallery'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['layout'], $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label>';
            $panels = [
                'list' => ['List', ['listColumns' => ['Columns'], 'listReviewsPerPage' => ['Reviews per page']]],
                'grid' => ['Grid', ['gridColumns' => ['Columns', '0 = automatic'], 'gridReviewsPerPage' => ['Reviews per page']]],
                'carousel' => ['Carousel', ['carouselSlidesVisible' => ['Visible cards'], 'carouselReviewLimit' => ['Total reviews'], 'carouselGap' => ['Card spacing (px)'], 'carouselInterval' => ['Autoplay interval (seconds)']]],
                'photo_gallery' => ['Photo Gallery', ['galleryColumns' => ['Columns', '0 = automatic'], 'galleryPhotoLimit' => ['Photo limit', 'Counts individual photos, not reviews.'], 'galleryGap' => ['Photo spacing (px)'], 'galleryRadius' => ['Photo corner radius (px)']]],
            ];
            foreach ($panels as $profile => $panel) {
                echo '<fieldset class="legitx-layout-panel" data-layout-panel="' . esc_attr($profile) . '"><legend>' . esc_html($panel[0]) . '</legend>';
                foreach ($panel[1] as $key => $field) $this->layout_number($settings, $key, $field[0], $field[1] ?? '');
                if ($profile === 'carousel') {
                    $this->checkbox($settings, 'carouselAutoplay', 'Autoplay');
                    $this->checkbox($settings, 'carouselArrows', 'Previous/next arrows');
                    $this->checkbox($settings, 'carouselDots', 'Pagination dots');
                }
                echo '</fieldset>';
            }
            echo '</div></details>';

            echo '<details open><summary>Style</summary><div class="legitx-display-fields legitx-color-fields">';
            foreach (['primaryColor' => 'Accent', 'starColor' => 'Stars', 'backgroundColor' => 'Card background', 'textColor' => 'Text', 'borderColor' => 'Border'] as $key => $label) echo '<label><span>' . esc_html($label) . '</span><span class="legitx-color-control"><input type="color" name="display[' . esc_attr($key) . ']" value="' . esc_attr($settings[$key]) . '" data-preview-key="' . esc_attr($key) . '"><code>' . esc_html($settings[$key]) . '</code></span></label>';
            echo '<label><span>Corner radius<small><output data-radius-output>' . esc_html($settings['borderRadius']) . '</output> px</small></span><input type="range" min="0" max="40" name="display[borderRadius]" value="' . esc_attr($settings['borderRadius']) . '" data-preview-key="borderRadius"></label>';
            echo '<label><span>Card treatment</span><select name="display[cardStyle]" data-preview-key="cardStyle">';
            foreach (['bordered' => 'Bordered', 'elevated' => 'Elevated', 'minimal' => 'Minimal'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['cardStyle'], $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label><label><span>Typography</span><select name="display[fontFamily]" data-preview-key="fontFamily">';
            foreach (['system' => 'System sans', 'inter' => 'Inter', 'inherit' => 'Theme font', 'serif' => 'Serif'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['fontFamily'], $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label></div></details>';

            echo '<details><summary>Content & controls</summary><div class="legitx-display-fields">';
            $this->checkbox($settings, 'showRatingSummary', 'Rating summary'); $this->checkbox($settings, 'showFilters', 'Rating filters'); $this->checkbox($settings, 'showSearch', 'Review search'); $this->checkbox($settings, 'showSort', 'Sort menu'); $this->checkbox($settings, 'showVerifiedBadge', 'Verified purchase badge'); $this->checkbox($settings, 'showReviewerAvatar', 'Reviewer avatar'); $this->checkbox($settings, 'showReviewDate', 'Review date'); $this->checkbox($settings, 'showProductName', 'Product name');
            echo '</div></details>';

            echo '<details><summary>Review photos</summary><div class="legitx-display-fields">';
            $this->checkbox($settings, 'showPhotos', 'Show customer photos');
            echo '<label><span>Photo shape</span><select name="display[imageShape]" data-preview-key="imageShape">'; foreach (['rounded' => 'Rounded', 'square' => 'Square', 'circle' => 'Circle'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['imageShape'], $value, false) . '>' . esc_html($label) . '</option>'; echo '</select></label>';
            echo '<label><span>Photo size</span><select name="display[imageSize]" data-preview-key="imageSize">'; foreach (['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large'] as $value => $label) echo '<option value="' . esc_attr($value) . '" ' . selected($settings['imageSize'], $value, false) . '>' . esc_html($label) . '</option>'; echo '</select></label></div></details>';

            echo '<details><summary>Review form</summary><div class="legitx-display-fields">';
            foreach (['formTitle' => 'Form heading', 'formButtonLabel' => 'Submit button', 'formSuccessMessage' => 'Success message'] as $key => $label) echo '<label><span>' . esc_html($label) . '</span><input type="text" name="display[' . esc_attr($key) . ']" value="' . esc_attr($settings[$key]) . '"></label>';
            echo '</div></details></aside>';
            $this->preview($settings);
            echo '</div>';

            echo '<section class="legitx-display-embed"><div><h2>Embed reviews</h2><p>Use global defaults as-is, or add attributes to override a single placement. Dedicated layouts keep their layout.</p></div><div class="legitx-shortcode-grid">';
            foreach ($this->shortcodes() as $shortcode) echo '<article><h3>' . esc_html($shortcode[0]) . '</h3><p>' . esc_html($shortcode[2]) . '</p><div><code>' . esc_html($shortcode[1]) . '</code><button type="button" class="button" data-copy-shortcode="' . esc_attr($shortcode[1]) . '">Copy</button></div></article>';
            echo '</div></section></form>';
        }
    }
}

new Legitx_Display_Native_Page();
