<?php
/*
Plugin Name: Custom WP-REST-API Endpoints
Version: 0.0.1
Description: Adding custom endpoints on WP REST API
Author: Development Gateway
Author URI: https://www.developmentgateway.org/
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Copyright: © 2025 Development Gateway
*/

function custom_api_test_callback() {
    return array('message' => 'Hello, World!');
}

function get_date_range_for_posts_callback() {
    global $wpdb;

    if (empty($wpdb)) {
        return array();
    }

    // Get the date range using window functions
    $query = $wpdb->prepare("
        SELECT DISTINCT
            first_value(post_date_gmt) OVER (ORDER BY post_date_gmt) AS first_post_date,
            last_value(post_date_gmt) OVER (ORDER BY post_date_gmt ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) AS last_post_date
        FROM {$wpdb->posts}
        WHERE post_date_gmt != %s AND post_status IN ('publish', 'inherit')
        LIMIT 1
    ", '0000-00-00 00:00:00');

    $result = $wpdb->get_row($query);

    if (empty($result) || empty($result->first_post_date) || empty($result->last_post_date)) {
        return array();
    }

    // Format the dates
    $first_post_date = date('Y-m-d', strtotime($result->first_post_date));
    $last_post_date = date('Y-m-d', strtotime($result->last_post_date));

    return array(
        'first_post_date' => $first_post_date,
        'last_post_date' => $last_post_date
    );
}

function get_year_range_for_posts_callback() {
    global $wpdb;

    if (empty($wpdb)) {
        return array();
    }

    $query = $wpdb->prepare("
        SELECT YEAR(post_date_gmt) AS year, COUNT(*) AS post_count
        FROM {$wpdb->posts}
        WHERE post_status IN ('publish', 'inherit')
          AND post_date_gmt != %s
        GROUP BY YEAR(post_date_gmt)
        ORDER BY year DESC", '0000-00-00 00:00:00');

    $results = $wpdb->get_results($query);

    $years = array();
    foreach ($results as $result) {
        $years[] = (int) $result->year;
    }
    return $years;
}

function get_custom_posts_with_years_callback($request) {
    $post_type = $request->get_param('post_type');
    if (empty($post_type)) {
        $post_type = 'post';
    }

    // Backwards compatibility with frontend values that may pass WP collection names.
    if ($post_type === 'posts') {
        $post_type = 'post';
    }

    $post_type_object = get_post_type_object($post_type);
    if (empty($post_type_object) || empty($post_type_object->show_in_rest)) {
        return new WP_Error(
            'invalid_post_type',
            __('Invalid or non-REST post type.', 'wp-react-custom-api'),
            array('status' => 400)
        );
    }

    $per_page = (int) $request->get_param('per_page');
    if ($per_page <= 0) {
        $per_page = 10;
    }
    if ($per_page > 100) {
        $per_page = 100;
    }

    $page = (int) $request->get_param('page');
    if ($page <= 0) {
        $page = 1;
    }

    $order = strtoupper((string) $request->get_param('order'));
    $order = in_array($order, array('ASC', 'DESC'), true) ? $order : 'DESC';

    $orderby = (string) $request->get_param('orderby');
    if (empty($orderby)) {
        $orderby = 'date';
    }

    $query_args = array(
        'post_type' => $post_type,
        'post_status' => 'publish',
        'posts_per_page' => $per_page,
        'paged' => $page,
        'orderby' => $orderby,
        'order' => $order,
        'no_found_rows' => false,
        'ignore_sticky_posts' => true,
    );

    $lang = $request->get_param('lang');
    if (!empty($lang)) {
        $query_args['lang'] = sanitize_text_field($lang);
    }

    $years = $request->get_param('years');
    $years_list = array();
    if (!empty($years)) {
        $parsed_years = array_map('trim', explode(',', (string) $years));
        foreach ($parsed_years as $year) {
            $year_number = (int) $year;
            if ($year_number > 0) {
                $years_list[] = $year_number;
            }
        }
        $years_list = array_values(array_unique($years_list));
    }

    $after = $request->get_param('after');
    $before = $request->get_param('before');
    $date_query = array();

    if (!empty($years_list)) {
        $year_date_query = array('relation' => 'OR');
        foreach ($years_list as $year) {
            $year_date_query[] = array(
                'year' => $year,
                'inclusive' => true,
            );
        }
        $date_query[] = $year_date_query;
    }

    if (!empty($after) || !empty($before)) {
        $range_query = array('inclusive' => true);
        if (!empty($after)) {
            $range_query['after'] = sanitize_text_field($after);
        }
        if (!empty($before)) {
            $range_query['before'] = sanitize_text_field($before);
        }
        $date_query[] = $range_query;
    }

    if (!empty($date_query)) {
        if (count($date_query) > 1) {
            $date_query['relation'] = 'AND';
        }
        $query_args['date_query'] = $date_query;
    }

    $reserved_params = array(
        'post_type',
        'per_page',
        'page',
        'lang',
        'after',
        'before',
        'orderby',
        'order',
        'years',
        'context',
        '_fields',
    );

    $tax_query = array('relation' => 'AND');
    $all_params = $request->get_params();
    foreach ($all_params as $key => $value) {
        if (in_array($key, $reserved_params, true)) {
            continue;
        }

        $taxonomy = get_taxonomy($key);
        if (empty($taxonomy)) {
            continue;
        }

        $term_ids = array();
        $parsed_values = array_map('trim', explode(',', (string) $value));
        foreach ($parsed_values as $term_id) {
            $term_id_number = (int) $term_id;
            if ($term_id_number > 0) {
                $term_ids[] = $term_id_number;
            }
        }

        $term_ids = array_values(array_unique($term_ids));
        if (empty($term_ids)) {
            continue;
        }

        $tax_query[] = array(
            'taxonomy' => $key,
            'field' => 'term_id',
            'terms' => $term_ids,
            'operator' => 'IN',
        );
    }

    if (count($tax_query) > 1) {
        $query_args['tax_query'] = $tax_query;
    }

    $query = new WP_Query($query_args);
    $controller = new WP_REST_Posts_Controller($post_type);
    $item_request = new WP_REST_Request('GET');
    $item_request->set_param('context', 'view');

    $items = array();
    foreach ($query->posts as $post) {
        $prepared = $controller->prepare_item_for_response($post, $item_request);
        $items[] = $controller->prepare_response_for_collection($prepared);
    }

    $response = new WP_REST_Response($items);
    $total_items = (int) $query->found_posts;
    $total_pages = (int) $query->max_num_pages;

    $response->header('X-WP-Total', (string) $total_items);
    $response->header('X-WP-TotalPages', (string) max(1, $total_pages));

    return $response;
}

const DG_BLOCK_STYLES_RESULT = 'dg_block_styles_css';
const DG_BLOCK_STYLES_BUILD = 'dg_block_styles_build';
const DG_BLOCK_STYLES_LOCK = 'dg_block_styles_lock';
const DG_BLOCK_STYLES_BUILT_AT = 'dg_block_styles_built_at';
const DG_BLOCK_STYLES_BATCH_HOOK = 'dg_block_styles_build_batch';
const DG_BLOCK_STYLES_BATCH_SIZE = 25;
const DG_BLOCK_STYLES_LOCK_TTL = 300;

// A headless frontend never runs wp_head, so the global stylesheet (base
// .is-layout-flex/flow/constrained rules) and the per-render wp-container-*
// block-support rules are never printed. Rendering published posts' blocks
// fills the style engine's block-supports store, which lives only for one
// PHP process, so the posts are rendered in cron batches and each batch's
// rules are collected. Requests are served the last completed result.
function get_block_styles_base_css() {
    $css = wp_get_global_stylesheet();

    $theme_stylesheet = get_stylesheet_directory() . '/style.css';
    if (is_readable($theme_stylesheet)) {
        $css .= absolutize_css_urls(file_get_contents($theme_stylesheet), get_stylesheet_directory_uri());
    }

    return $css;
}

// Inlined CSS loses its stylesheet URL as the base for relative url() values.
function absolutize_css_urls($css, $base_url) {
    return preg_replace_callback(
        '/url\(\s*(["\']?)(?!data:|https?:|\/\/|#)([^"\')\s]+)\1\s*\)/i',
        function ($matches) use ($base_url) {
            return 'url(' . $matches[1] . WP_Http::make_absolute_url($matches[2], trailingslashit($base_url)) . $matches[1] . ')';
        },
        $css
    );
}

function get_block_styles_callback() {
    $css = get_option(DG_BLOCK_STYLES_RESULT);
    $expired = time() - (int) get_option(DG_BLOCK_STYLES_BUILT_AT) > DAY_IN_SECONDS;

    if (false === $css || $expired || false !== get_option(DG_BLOCK_STYLES_BUILD)) {
        schedule_block_styles_batch();
    }

    return array('css' => false === $css ? get_block_styles_base_css() : $css);
}

// With the multilingual plugin, display-context post_content is already
// reduced to the current language, but the CSS is served to every language.
// Translations can use different layouts, so render all of them.
function get_post_content_language_variants($post_id) {
    $content = get_post_field('post_content', $post_id, 'raw');

    if (!function_exists('wpm_get_languages') || !function_exists('wpm_translate_value')) {
        return array($content);
    }

    $languages = array_keys(wpm_get_languages());
    if (empty($languages)) {
        return array(get_post_field('post_content', $post_id));
    }

    $variants = array();
    foreach ($languages as $language) {
        $variants[] = wpm_translate_value($content, $language);
    }

    return array_unique($variants);
}

function split_css_top_level_rules($css) {
    $rules = array();
    $depth = 0;
    $start = 0;

    for ($i = 0, $length = strlen($css); $i < $length; $i++) {
        if ('{' === $css[$i]) {
            $depth++;
        } elseif ('}' === $css[$i]) {
            $depth--;
            if (0 === $depth) {
                $rules[] = substr($css, $start, $i - $start + 1);
                $start = $i + 1;
            }
        }
    }

    return $rules;
}

function new_block_styles_build() {
    return array('token' => wp_generate_uuid4(), 'offset' => 0, 'rules' => array());
}

function forget_block_styles_build_cache() {
    wp_cache_delete(DG_BLOCK_STYLES_BUILD, 'options');
    wp_cache_delete('notoptions', 'options');
}

function schedule_block_styles_batch() {
    global $wpdb;

    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        DG_BLOCK_STYLES_BUILD,
        maybe_serialize(new_block_styles_build())
    ));
    forget_block_styles_build_cache();

    if (!wp_next_scheduled(DG_BLOCK_STYLES_BATCH_HOOK)) {
        wp_schedule_single_event(time(), DG_BLOCK_STYLES_BATCH_HOOK);
    }
}

// Keeps the last completed result being served and starts a fresh build.
function clear_block_styles_cache() {
    update_option(DG_BLOCK_STYLES_BUILD, new_block_styles_build(), false);

    if (!wp_next_scheduled(DG_BLOCK_STYLES_BATCH_HOOK)) {
        wp_schedule_single_event(time(), DG_BLOCK_STYLES_BATCH_HOOK);
    }
}

// Reads past the object cache, so a batch sees an invalidation made by another request.
function read_block_styles_build() {
    global $wpdb;

    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
        DG_BLOCK_STYLES_BUILD
    ));
    $build = null === $raw ? null : maybe_unserialize($raw);

    return is_array($build) ? array($raw, $build) : null;
}

// Replaces ($next array) or deletes ($next null) the build only while it still
// holds the value the batch read, so an invalidation in between is never lost.
function swap_block_styles_build($raw, $next) {
    global $wpdb;

    if (null === $next) {
        $changed = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s",
            DG_BLOCK_STYLES_BUILD,
            $raw
        ));
    } else {
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
            maybe_serialize($next),
            DG_BLOCK_STYLES_BUILD,
            $raw
        ));
    }
    forget_block_styles_build_cache();

    return 1 === (int) $changed;
}

function acquire_block_styles_lock() {
    global $wpdb;

    $now = time();
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        DG_BLOCK_STYLES_LOCK,
        $now
    ));
    if (1 === (int) $inserted) {
        return true;
    }

    $held_since = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
        DG_BLOCK_STYLES_LOCK
    ));
    if (null === $held_since || $now - (int) $held_since <= DG_BLOCK_STYLES_LOCK_TTL) {
        return false;
    }

    return 1 === (int) $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
        $now,
        DG_BLOCK_STYLES_LOCK,
        $held_since
    ));
}

function release_block_styles_lock() {
    global $wpdb;

    $wpdb->delete($wpdb->options, array('option_name' => DG_BLOCK_STYLES_LOCK));
}

function build_block_styles_batch() {
    if (!acquire_block_styles_lock()) {
        return;
    }

    try {
        $state = read_block_styles_build();
        if (null === $state) {
            return;
        }
        list($raw, $build) = $state;

        $post_ids = get_posts(array(
            'post_type' => 'any',
            'post_status' => 'publish',
            'posts_per_page' => DG_BLOCK_STYLES_BATCH_SIZE,
            'offset' => $build['offset'],
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
            'no_found_rows' => true,
        ));

        // Loads the batch's rows in one query, without the multilingual
        // plugin's per-language translation that full post queries apply.
        _prime_post_caches($post_ids, false, false);

        foreach ($post_ids as $post_id) {
            foreach (get_post_content_language_variants($post_id) as $content) {
                do_blocks($content);
            }
        }

        $batch_css = wp_style_engine_get_stylesheet_from_context('block-supports', array('prettify' => false));
        $rules = array_values(array_unique(array_merge($build['rules'], split_css_top_level_rules($batch_css))));

        if (count($post_ids) < DG_BLOCK_STYLES_BATCH_SIZE) {
            if (swap_block_styles_build($raw, null)) {
                update_option(DG_BLOCK_STYLES_RESULT, get_block_styles_base_css() . implode('', $rules), false);
                update_option(DG_BLOCK_STYLES_BUILT_AT, time(), false);
            }
        } else {
            $build['offset'] += DG_BLOCK_STYLES_BATCH_SIZE;
            $build['rules'] = $rules;
            swap_block_styles_build($raw, $build);
        }

        if (null !== read_block_styles_build() && !wp_next_scheduled(DG_BLOCK_STYLES_BATCH_HOOK)) {
            wp_schedule_single_event(time(), DG_BLOCK_STYLES_BATCH_HOOK);
        }
    } finally {
        release_block_styles_lock();
    }
}

add_action(DG_BLOCK_STYLES_BATCH_HOOK, 'build_block_styles_batch');
add_action('save_post', 'clear_block_styles_cache');
add_action('deleted_post', 'clear_block_styles_cache');
add_action('switch_theme', 'clear_block_styles_cache');

add_action('rest_api_init', function () {
    register_rest_route('util-api/v1', '/test', array(
        'methods' => 'GET',
        'callback' => 'custom_api_test_callback',
    ));
    register_rest_route('util-api/v1', '/date-range', array(
        'methods' => 'GET',
        'callback' => 'get_date_range_for_posts_callback',
    ));
    register_rest_route('util-api/v1', '/year-range', array(
        'methods' => 'GET',
        'callback' => 'get_year_range_for_posts_callback',
    ));
    register_rest_route('dg/v1', '/block-styles', array(
        'methods' => 'GET',
        'callback' => 'get_block_styles_callback',
        'permission_callback' => '__return_true',
    ));
    register_rest_route('dg/v1', '/posts', array(
        'methods' => 'GET',
        'callback' => 'get_custom_posts_with_years_callback',
    ));
});