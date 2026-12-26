<?php
/**
 * Basic schema compatibility for LegitX Reviews.
 *
 * Keeps Free MVP schema support simple and WooCommerce-native by enriching the
 * existing WooCommerce Product structured data with review data from the native
 * WordPress review store.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Legitx_Basic_Schema_Compat')) {
    class Legitx_Basic_Schema_Compat {
        const VERSION = '3.1.0';
        const MAX_REVIEWS = 3;

        public static function init() {
            add_filter('woocommerce_structured_data_product', [__CLASS__, 'augment_product_schema'], 30, 2);
            add_filter('legitx_reviews_schema_compatibility_diagnostics', [__CLASS__, 'diagnostics']);
        }

        public static function augment_product_schema($markup, $product) {
            if (!is_array($markup) || !is_object($product) || !method_exists($product, 'get_id')) {
                return $markup;
            }

            $product_id = absint($product->get_id());
            if ($product_id < 1) {
                return $markup;
            }

            $summary = self::get_review_summary($product_id);
            if ($summary['reviewCount'] < 1) {
                return $markup;
            }

            $markup['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => $summary['ratingValue'],
                'reviewCount' => $summary['reviewCount'],
                'bestRating' => '5',
                'worstRating' => '1',
            ];

            if (!empty($summary['reviews'])) {
                $markup['review'] = $summary['reviews'];
            }

            return $markup;
        }

        private static function get_review_summary($product_id) {
            $comments = get_comments([
                'post_id' => $product_id,
                'status' => 'approve',
                'type' => 'review',
                'number' => 100,
                'orderby' => 'comment_date_gmt',
                'order' => 'DESC',
            ]);

            $total = 0;
            $count = 0;
            $reviews = [];

            foreach ($comments as $comment) {
                if (!($comment instanceof WP_Comment)) {
                    continue;
                }

                $rating = absint(get_comment_meta($comment->comment_ID, 'rating', true));
                if ($rating < 1 || $rating > 5) {
                    continue;
                }

                $total += $rating;
                $count++;

                if (count($reviews) < self::MAX_REVIEWS) {
                    $body = wp_strip_all_tags((string) $comment->comment_content);
                    $body = trim(preg_replace('/\s+/', ' ', $body));
                    if ($body === '') {
                        $body = __('Customer review', 'legitx-reviews');
                    }

                    $review = [
                        '@type' => 'Review',
                        'author' => [
                            '@type' => 'Person',
                            'name' => sanitize_text_field($comment->comment_author ?: __('Customer', 'legitx-reviews')),
                        ],
                        'datePublished' => mysql2date('c', $comment->comment_date_gmt ?: $comment->comment_date, false),
                        'reviewBody' => $body,
                        'reviewRating' => [
                            '@type' => 'Rating',
                            'ratingValue' => (string) $rating,
                            'bestRating' => '5',
                            'worstRating' => '1',
                        ],
                    ];

                    $title = sanitize_text_field((string) get_comment_meta($comment->comment_ID, '_legitx_review_title', true));
                    if ($title !== '') {
                        $review['name'] = $title;
                    }

                    $reviews[] = $review;
                }
            }

            return [
                // ratingValue is the true average across every approved, rated
                // review — not just the ones embedded below — so it stays
                // meaningful once a product has more reviews than MAX_REVIEWS.
                'ratingValue' => $count > 0 ? number_format($total / $count, 1, '.', '') : '0',
                // reviewCount must match count($reviews) exactly, since that's
                // the array actually embedded here — Google's structured data
                // validator flags a mismatch between the two.
                'reviewCount' => count($reviews),
                'reviews' => $reviews,
            ];
        }

        public static function diagnostics($diagnostics = []) {
            $diagnostics = is_array($diagnostics) ? $diagnostics : [];
            $diagnostics['version'] = self::VERSION;
            $diagnostics['loaded'] = true;
            $diagnostics['mode'] = 'woocommerce_structured_data_product_filter';
            $diagnostics['storage'] = 'wp_comments + wp_commentmeta';
            $diagnostics['features'] = [
                'aggregateRating' => true,
                'review' => true,
                'nativeReviewStorage' => true,
            ];
            return $diagnostics;
        }
    }
}

Legitx_Basic_Schema_Compat::init();
