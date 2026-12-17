<?php

// Includes
require('includes/_staging-timing.php'); // first, so it can time the rest of the theme
require('includes/_hooks.php');
require('includes/_setup.php');
require('includes/_menu.php');
require('includes/_functions.php');
require('includes/_customisations.php');
require('includes/_welcome-popup.php');
require('includes/_feedback-survey.php');
require('includes/_permalinks-customizer-bulk-edit-fix.php');
require('includes/_memberpress-rocket-cache-fix.php');
require('includes/_restricted-administrator-role.php');
require('includes/_adapt-mcp-abilities.php');
require('includes/_kyc-kit-file-gate.php');
require('includes/_security-hardening.php');
require('includes/_report-file-replace.php'); // temporary: report file swap from the R&A Platform Reports folder

function cc_mime_types($mimes) {
  $mimes['json'] = 'text/plain';
  $mimes['svg'] = 'image/svg+xml';
  return $mimes;
}

function adapt_is_staging() {
    return (
        wp_get_environment_type() === 'staging' ||
        str_contains($_SERVER['HTTP_HOST'] ?? '', 'staging') ||
        str_contains($_SERVER['HTTP_HOST'] ?? '', 'devstage')
    );
}

/**
 * Crawler content unlock.
 * While adapt_content_unlocked() returns true, grant the MemberPress
 * capabilities so every current_user_can('memberpress_authorized') and
 * current_user_can('mepr-active', ...) check in the theme passes —
 * including for anonymous visitors (e.g. the sitemap crawler).
 */
add_filter('user_has_cap', function ($allcaps, $required_caps, $args, $user) {
    // Re-entry guard: if adapt_content_unlocked() itself calls current_user_can()
    // (or any MemberPress helper that does), this filter would recurse infinitely.
    static $running = false;
    if ($running || !function_exists('adapt_content_unlocked')) {
        return $allcaps;
    }

    // Cache the result for the request so the plugin function runs only once.
    static $unlocked = null;
    if ($unlocked === null) {
        $running  = true;
        $unlocked = (bool) adapt_content_unlocked();
        $running  = false;
    }
    if (!$unlocked) {
        return $allcaps;
    }

    foreach ((array) $required_caps as $cap) {
        if ($cap === 'memberpress_authorized' || str_starts_with($cap, 'mepr-active')) {
            $allcaps[$cap] = true;
        }
    }
    // Also cover direct checks where the requested cap is in $args[0]
    if (isset($args[0]) && ($args[0] === 'memberpress_authorized' || strpos((string) $args[0], 'mepr-active') === 0)) {
        $allcaps[$args[0]] = true;
    }
    return $allcaps;
}, 99, 4);

/**
 * Global Membership Setup
 * Moves all header membership logic to functions.php
 * Provides:
 *  - $membershipType
 *  - $advantageType
 *  - CSV logging for search/filter
 */


// ------------------------------
// Membership Initialization & Global Term Name Override
// -----------------------
// 
// -------

function adjust_term_name_for_membership($term) {

    // Always fail safely
    if (!$term || !isset($term->slug) || !isset($term->taxonomy)) {
        return $term;
    }

    // Guests → no adjustment
    if (!(is_user_logged_in() || (function_exists('adapt_content_unlocked') && adapt_content_unlocked()))) {
        return $term;
    }

    global $membershipType;

    // If membership not set, do nothing
    if (empty($membershipType)) {
        return $term;
    }

    // Only adjust specific taxonomy + slug
    if ($term->taxonomy === 'filter-types' && $term->slug === 'community-interviews') {

        $term = clone $term; // Prevent modifying cached WP object

        if ($membershipType === 'advantage') {
            $term->name = 'Voice of Customer';
        } else {
            $term->name = 'Community Interviews';
        }
    }

    return $term;
}

add_action('wp', function() {

    // ------------------------------
    // 0. Skip admin completely
    // ------------------------------
    if (is_admin()) return;

    // ------------------------------
    // 1. Declare globals for templates
    // ------------------------------
    global $membershipType, $advantageType, $member;
    global $current_user, $first_name, $last_name, $user_email, $interests;

    $membershipType = 'default';
    $advantageType  = 'no';
    $member         = null;
    $current_user   = wp_get_current_user();
    $first_name     = '';
    $last_name      = '';
    $user_email     = '';
    $interests      = '';

    // ------------------------------
    // 2. Redirect non-logged-in users from front page
    // ------------------------------
    if (0 === $current_user->ID) {
        if (is_front_page()) {
            wp_safe_redirect('/login/');
            exit;
        }
        return;
    }

    $user_ID = $current_user->ID;

    // ------------------------------
    // 3. Initialize MemberPress user
    // ------------------------------
    if (class_exists('MeprUser')) {
        $member = new MeprUser($user_ID);
    }

    // ------------------------------
    // 4. Set globals for templates
    // ------------------------------
    $first_name = $current_user->first_name;
    $last_name  = $current_user->last_name;
    $user_email = $current_user->user_email;
    $interests  = $current_user->mepr_interests ?? [];

    // ------------------------------
    // 5. Update user meta once per day
    // ------------------------------
    if ($member) {
        $transient_key = 'mepr_meta_updated_' . $user_ID;
        if (false === get_transient($transient_key)) {
            update_user_meta($user_ID, 'mepr_logins', $member->login_count);
            $subscriptions = $member->get_active_subscription_titles(', ');
            update_user_meta($user_ID, 'mepr_subscriptions', $subscriptions);
            set_transient($transient_key, true, DAY_IN_SECONDS);
        }
    }

    // ------------------------------
    // 6. Membership type determination (cached)
    // ------------------------------
    $membershipType = 'default';

    $membership_ids = get_transient('membership_ids');
    if ($membership_ids === false) {
        $get_membership_ids = function($field) {
            if (!have_rows($field, 'options')) return [];
            $ids = [];
            while (have_rows($field, 'options')) {
                the_row();
                $ids[] = get_sub_field('membership_id');
            }
            return $ids;
        };

        $membership_ids = [
            'free' => $get_membership_ids('free_trial_memberships'),
            'adv'  => $get_membership_ids('advantage_memberships'),
            'it'   => $get_membership_ids('it_pro_memberships'),
            'kyc'  => $get_membership_ids('kyc_memberships'),
        ];

        set_transient('membership_ids', $membership_ids, HOUR_IN_SECONDS);
    }

    $active_subscriptions = $member?->active_product_subscriptions('ids') ?? [];

    $membershipType = match (true) {
        (bool) array_intersect($membership_ids['adv'], $active_subscriptions)  => 'advantage',
        (bool) array_intersect($membership_ids['it'], $active_subscriptions)   => 'it-pro',
        (bool) array_intersect($membership_ids['free'], $active_subscriptions) => 'free-trial',
        (bool) array_intersect($membership_ids['kyc'], $active_subscriptions)  => 'kyc',
        default => 'default',
    };

    // ------------------------------
    // 7. Set advantageType specifically
    // ------------------------------
    $advantageType = 'no';
    if (
        current_user_can('mepr-active') &&
        array_intersect([49140, 3829, 36884, 41272], $active_subscriptions)
    ) {
        $advantageType = 'yes';
    }

    // ------------------------------
    // 8. Memoized term adjustment for membership
    // ------------------------------
    $adjusted_terms_cache = [];
    $adjust_term_cached = function($term) use (&$adjusted_terms_cache) {
        if (!$term) return $term;
        if (isset($adjusted_terms_cache[$term->term_id])) return $adjusted_terms_cache[$term->term_id];
        $adjusted_terms_cache[$term->term_id] = adjust_term_name_for_membership($term);
        return $adjusted_terms_cache[$term->term_id];
    };

    // ------------------------------
    // 9. Apply filters globally (front-end only)
    // ------------------------------
    add_filter('get_term', function($term) use ($adjust_term_cached) {
        return $adjust_term_cached($term);
    }, 10, 1);

    add_filter('get_term_by', function($term) use ($adjust_term_cached) {
        return $adjust_term_cached($term);
    }, 10, 4);

    add_filter('get_the_terms', function($terms) use ($adjust_term_cached) {
        if (!$terms) return $terms;
        foreach ($terms as $key => $term) {
            $terms[$key] = $adjust_term_cached($term);
        }
        return $terms;
    }, 10, 3);

    add_filter('term_link', function($url, $term) use ($adjust_term_cached) {
        $adjust_term_cached($term); // ensures term is cached
        return $url;
    }, 10, 3);

}, 20);


add_filter('upload_mimes', 'cc_mime_types');

add_image_size( 'gallery-landscape', 1280, 800, true );
add_image_size( 'gallery-portrait', 800, 1280, true );
add_image_size( 'hero-slide-preview', 900, 0 );

/**
 * Resolve a CSS background-image URL down to a smaller registered size.
 *
 * A handful of ACF "Image" fields in this theme are configured to return
 * a plain URL string (not an array with the attachment ID), and templates
 * echo that URL straight into style="background-image: url(...)". That
 * always serves the original, full-resolution upload - fine for a
 * genuine full-bleed hero banner, but wasteful for anything rendered at
 * a fraction of that width (a ~300px grid card, a 70px filter icon),
 * since wp_get_attachment_image() would have auto-generated a srcset for
 * exactly this case if the field had returned an ID instead of a URL.
 *
 * attachment_url_to_postid() resolves the URL back to its attachment ID
 * so a specific registered size can be requested; if that lookup fails
 * (external URL, attachment already deleted from the library, etc.) the
 * original URL is returned unchanged so the image never breaks.
 *
 * attachment_url_to_postid() itself isn't cached by core, and at least
 * one call site (template-insights.php / template-insights-curation-one.php)
 * loops the same taxonomy terms twice - once for a desktop span, once for
 * a mobile one - so the exact same button_image URL genuinely gets asked
 * for twice on one page load. A static, request-scoped memo (not a
 * persistent object/transient cache, so no staleness risk - it's gone as
 * soon as the request ends) avoids repeating that lookup.
 */
function adapt_get_sized_bg_url( $url, $size = 'medium_large' ) {
    if ( ! $url ) {
        return $url;
    }

    static $memo = [];
    $key = $size . '|' . $url;
    if ( isset( $memo[ $key ] ) ) {
        return $memo[ $key ];
    }

    $attachment_id = attachment_url_to_postid( $url );
    if ( ! $attachment_id ) {
        return $memo[ $key ] = $url;
    }

    $sized_url = wp_get_attachment_image_url( $attachment_id, $size );

    return $memo[ $key ] = ( $sized_url ? $sized_url : $url );
}

/**
 * Add loading="lazy" to an admin-pasted <iframe> embed, if it's missing.
 *
 * The "Hidden Vimeo Embed (for Yoast)" WYSIWYG fields let an editor paste
 * raw Vimeo embed code purely so Yoast/schema tooling has a real <iframe>
 * to read; the markup that wraps it (span.hiddenEmbed) is permanently
 * display: none - no real visitor ever sees or plays it. Browsers don't
 * treat display: none as a reason to skip an <iframe>'s network request
 * though, so without this every page load of these templates was making
 * a live request to player.vimeo.com for a video no one would ever watch.
 * loading="lazy" defers that request until the element is near the
 * viewport, which for a permanently hidden, zero-size element never
 * actually happens - the request simply never fires. Only ever applied
 * to this trusted, admin-authored field content, never to arbitrary
 * user input.
 */
function adapt_lazy_load_iframe( $html ) {
    if ( ! $html || ! str_contains( $html, '<iframe' ) ) {
        return $html;
    }

    if ( str_contains( $html, 'loading=' ) ) {
        return $html;
    }

    return str_replace( '<iframe', '<iframe loading="lazy"', $html );
}

add_filter( 'https_ssl_verify', '__return_false' );

add_action('wp_enqueue_scripts', 'my_register_javascript', 100);

function my_register_javascript() {
  wp_register_script('mediaelement', plugins_url('wp-mediaelement.min.js', __FILE__), ['jquery'], '4.8.2', true);
  wp_enqueue_script('mediaelement');
}

function adapt_admin_style() {
  wp_enqueue_style('admin-styles', get_template_directory_uri(). '/assets/css/admin.css');
}
add_action('admin_enqueue_scripts', 'adapt_admin_style');

// Ajax
add_action('wp_ajax_myfilter', 'ajaxtest_function'); // wp_ajax_{ACTION HERE}
add_action('wp_ajax_nopriv_myfilter', 'ajaxtest_function');

function ajaxtest_function() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );
    // Ensure 'mepr_interests' is set and valid
    if (isset($_POST['mepr_interests']) && !empty($_POST['mepr_interests'])) {
        global $current_user;
        $user_id = get_current_user_id();
        // Ensure a valid user
        if ($user_id && class_exists('MeprUser')) {
            $member = new MeprUser($user_id);

            // $_POST['mepr_interests'] was being stored completely raw - it's
            // consumed in header.php as an associative array keyed by topic
            // term slug with the literal string 'on' as each value (a plain
            // checkbox-name-array submission: mepr_interests[slug]=on), so
            // sanitize to exactly that shape instead of trusting whatever
            // was posted. Anything not matching that pattern is dropped
            // rather than stored.
            $raw_interests = wp_unslash($_POST['mepr_interests']);
            $interests = [];
            if (is_array($raw_interests)) {
                foreach ($raw_interests as $slug => $value) {
                    $slug = sanitize_title($slug);
                    if ($slug && $value === 'on') {
                        $interests[$slug] = 'on';
                    }
                }
            }

            // Check if the user is active and not subscribed to membership 9811
            if (user_can($user_id, 'mepr-active') && !$member->is_already_subscribed_to(9811)) {
                // Update the user meta
                update_user_meta($user_id, 'mepr_interests', $interests);

                // Trigger the profile update action
                // do_action('profile_update', $user_id, $member);
                do_action('adapt_profile_metrics_updated', $user_id);

                // Respond with success
                wp_send_json_success();
            } else {
                // Only update the meta if the user is subscribed to 9811 or inactive
                update_user_meta($user_id, 'mepr_interests', $interests);
                wp_send_json_success('Meta updated, profile not updated');
            }
        } else {
            wp_send_json_error('User not logged in');
        }
    } else {
        wp_send_json_error('Invalid or missing data');
    }

    die();
}


// Don't show duplicate posts in loops
add_filter('post_link', 'track_displayed_posts');
add_action('pre_get_posts','remove_already_displayed_posts');

$displayed_posts = [];

function track_displayed_posts($url) {
  global $displayed_posts;
  $displayed_posts[] = get_the_ID();
  return $url; // don't mess with the url
}

function remove_already_displayed_posts($query) {
 if ( is_admin() ) {
     return;
 }
 // $displayed_posts is only ever populated from the post_link filter above,
 // which WordPress core applies exclusively to "post" post-type permalinks
 // (every other post type gets its own "{$post_type}_link" filter instead -
 // see get_permalink() in wp-includes/link-template.php). Before this check,
 // this hook still ran on every WP_Query anywhere on the site (event,
 // speaker, registration, dashboard, etc.), adding a post__not_in built from
 // IDs that belong to a completely different post type. Since every post
 // type shares the same auto-incrementing ID sequence in wp_posts, that
 // could silently exclude an unrelated event/speaker/etc. from its own
 // listing purely because its numeric ID collided with an already-displayed
 // article's ID elsewhere on the page. It already forced three separate
 // remove_action()/add_action() workarounds elsewhere in this codebase
 // (ajax_load_filtered_posts(), template-persona-filters.php,
 // template-sector-filters.php) for queries that DO use post_type=post and
 // deliberately want to bypass this exclusion for a different reason - this
 // scoping doesn't affect those, they still need their own workaround.
 $post_type = $query->get( 'post_type' );
 if ( ! empty( $post_type ) && $post_type !== 'post'
     && ( ! is_array( $post_type ) || ! in_array( 'post', $post_type, true ) )
 ) {
     return;
 }
 global $displayed_posts;
 $query->set('post__not_in', $displayed_posts);
}

// Wire up the category checkbox filter on the insights/blog archive
// (templates/template-post.php submits ?categories[]=slug via GET but
// nothing was applying it to the main query, so the filter never did
// anything).
add_action( 'pre_get_posts', 'adapt_filter_insights_by_category' );
function adapt_filter_insights_by_category( $query ) {
    if ( is_admin() || ! $query->is_main_query() || ! $query->is_home() ) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter param for a bookmarkable blog-archive URL; sanitized immediately below and only used to adjust the read-only main query.
    if ( empty( $_GET['categories'] ) ) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only GET filter param, sanitized on this line.
    $categories = array_map( 'sanitize_text_field', wp_unslash( (array) $_GET['categories'] ) );
    $categories = array_filter( $categories );
    if ( empty( $categories ) ) {
        return;
    }
    $query->set( 'tax_query', [
        [
            'taxonomy' => 'category',
            'field'    => 'slug',
            'terms'    => $categories,
        ],
    ] );
}

/**
 * Adapted MemberPress / User Activity Tracking
 * Optimized for CPU, transients, and safe array handling
 */

/**
 * Update the monthly count meta for users
 */
function mepr_update_monthly_count($user_id, $meta_key_array, $meta_key_total) {
    $current_month = wp_date('Ym'); // e.g., 202510
    $data = get_user_meta($user_id, $meta_key_array, true);

    if (!is_array($data)) $data = [];

    // Increment count for current month
    $found = false;
    foreach ($data as &$month_entry) {
        if ($month_entry['month'] === $current_month) {
            $month_entry['count']++;
            $found = true;
            break;
        }
    }
    unset($month_entry);

    if (!$found) {
        $data[] = ['month' => $current_month, 'count' => 1];
    }

    // Keep only last 12 months
    $twelve_months_ago = wp_date('Ym', strtotime('-12 months'));
    $new_data = array_filter($data, fn($entry) => $entry['month'] >= $twelve_months_ago);

    // Update stored array
    update_user_meta($user_id, $meta_key_array, array_values($new_data));

    // Calculate rolling total
    $total = array_sum(array_column($new_data, 'count'));
    update_user_meta($user_id, $meta_key_total, $total);

    // Clear transient for caching optimization
    delete_transient('user_activity_' . $user_id);
}

/**
 * Ajax handler to increment user download counters
 */
add_action('wp_ajax_update_download_counter', 'update_download_counter');
add_action('wp_ajax_nopriv_update_download_counter', 'update_download_counter');
function update_download_counter() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );
    if (!is_user_logged_in()) wp_die();

    $user_id = get_current_user_id();

    // Exit if user inactive or in special membership
    if (class_exists('MeprUser')) {
        $member = new MeprUser($user_id);
        if (!user_can($user_id, 'mepr-active') || $member->is_already_subscribed_to(9811)) return wp_die();
    }

    // Article download increment
    $article_downloads = (int) get_user_meta($user_id, 'mepr_article_downloads', true);
    $article_downloads = max(1, $article_downloads + 1);
    update_user_meta($user_id, 'mepr_article_downloads', $article_downloads);

    // 30-day download array
    $download_array = get_user_meta($user_id, 'mepr_downloads_30_days_array', true);
    if (!is_array($download_array)) $download_array = [];

    $current_date = wp_date('Ymd');
    $download_array[] = ['date' => $current_date];

    $thirty_days_ago = wp_date('Ymd', strtotime('-30 days'));
    $download_array = array_filter($download_array, fn($d) => $d['date'] >= $thirty_days_ago);

    update_user_meta($user_id, 'mepr_downloads_30_days_array', array_values($download_array));
    update_user_meta($user_id, 'mepr_downloads_thirty_days', count($download_array));

    // Update 12-month rolling count
    mepr_update_monthly_count($user_id, 'mepr_downloads_12_months_array', 'mepr_downloads_twelve_months');

    // Clear transient to save CPU
    delete_transient('user_activity_' . $user_id);

    do_action('adapt_profile_updated', $user_id, wp_get_current_user());

    wp_die();
}

/**
 * One-time function to add 30-day count to 12-month count
 */
function mepr_add_to_monthly_count($user_id, $meta_key_array, $meta_key_total, $increment = 0) {
    if ($increment <= 0) return;

    $current_month = wp_date('Ym');
    $data = get_user_meta($user_id, $meta_key_array, true);
    if (!is_array($data)) $data = [];

    $found = false;
    foreach ($data as &$month_entry) {
        if ($month_entry['month'] === $current_month) {
            $month_entry['count'] += $increment;
            $found = true;
            break;
        }
    }
    unset($month_entry);

    if (!$found) {
        $data[] = ['month' => $current_month, 'count' => $increment];
    }

    $twelve_months_ago = wp_date('Ym', strtotime('-12 months'));
    $new_data = array_filter($data, fn($entry) => $entry['month'] >= $twelve_months_ago);

    update_user_meta($user_id, $meta_key_array, array_values($new_data));
    update_user_meta($user_id, $meta_key_total, array_sum(array_column($new_data, 'count')));

    delete_transient('user_activity_' . $user_id);
}

/**
 * Trim last year's same month on the 1st day of each month
 */
function mepr_trim_last_year_month($user_id, $meta_key_array, $meta_key_total) {
    if (wp_date('d') !== '01') return;

    $data = get_user_meta($user_id, $meta_key_array, true);
    if (!is_array($data)) return;

    $last_year_month = wp_date('Ym', strtotime('-12 months'));
    $new_data = array_filter($data, fn($entry) => $entry['month'] !== $last_year_month);

    update_user_meta($user_id, $meta_key_array, array_values($new_data));
    update_user_meta($user_id, $meta_key_total, array_sum(array_column($new_data, 'count')));

    delete_transient('user_activity_' . $user_id);
}

/**
 * Cron job: nightly user activity update
 */
add_action('update_user_activity_info_event', 'update_user_activity_info');

function update_user_activity_info() {
    if (adapt_is_staging()) return;

    $users = get_users(['fields' => ['ID']]); // Only fetch IDs to save memory

    foreach ($users as $user) {
        $user_id = $user->ID;
        $member  = null;

        if (class_exists('MeprUser')) {
            $member = new MeprUser($user_id);
            if (!user_can($user_id, 'mepr-active') || $member->is_already_subscribed_to(9811)) continue;
        }

        $thirty_days_ago = wp_date('Ymd', strtotime('-30 days'));

        // Post views
        $post_views_array = get_user_meta($user_id, 'mepr_post_views_30_days_array', true);
        if (!is_array($post_views_array)) $post_views_array = [];
        $post_views_array = array_filter($post_views_array, fn($view) => $view['date'] >= $thirty_days_ago);
        update_user_meta($user_id, 'mepr_post_views_30_days_array', array_values($post_views_array));
        update_user_meta($user_id, 'mepr_post_views_thirty_days', count($post_views_array));

        // Logins
        $login_array = get_user_meta($user_id, 'mepr_logins_30_days_array', true);
        if (!is_array($login_array)) $login_array = [];
        $login_array = array_filter($login_array, fn($l) => $l['date'] >= $thirty_days_ago);
        update_user_meta($user_id, 'mepr_logins_30_days_array', array_values($login_array));
        update_user_meta($user_id, 'mepr_logins_thirty_days', count($login_array));

        // Downloads
        $download_array = get_user_meta($user_id, 'mepr_downloads_30_days_array', true);
        if (!is_array($download_array)) $download_array = [];
        $download_array = array_filter($download_array, fn($d) => $d['date'] >= $thirty_days_ago);
        update_user_meta($user_id, 'mepr_downloads_30_days_array', array_values($download_array));
        update_user_meta($user_id, 'mepr_downloads_thirty_days', count($download_array));

        // Trim last year's same month
        mepr_trim_last_year_month($user_id, 'mepr_logins_12_months_array', 'mepr_logins_twelve_months');
        mepr_trim_last_year_month($user_id, 'mepr_downloads_12_months_array', 'mepr_downloads_twelve_months');
        mepr_trim_last_year_month($user_id, 'mepr_post_views_12_months_array', 'mepr_post_views_twelve_months');

        // Update active membership info
        if (user_can($user_id, 'mepr-active')) {
            // $member was already instantiated above for this same user
            // when the mepr-active check passed - reuse it instead of
            // re-querying MemberPress a second time per user, per run.
            if (!$member) {
                $member = class_exists('MeprUser') ? new MeprUser($user_id) : null;
            }
            if ($member) {
                update_user_meta($user_id, 'mepr_logins', $member->login_count);
                update_user_meta($user_id, 'mepr_subscriptions', $member->get_active_subscription_titles(', '));
            }
            update_user_meta($user_id, 'mepr_active_status', 'active');
        } else {
            update_user_meta($user_id, 'mepr_active_status', 'inactive');
        }

        // Clear transient after all updates
        delete_transient('user_activity_' . $user_id);
    }
}

// Schedule daily cron if not already scheduled
if (!wp_next_scheduled('update_user_activity_info_hook')) {
    wp_schedule_event(time(), 'daily', 'update_user_activity_info_hook');
}
add_action('update_user_activity_info_hook', 'update_user_activity_info');

/**
 * ============================================
 * Track user logins, profile updates, and send webhooks (queued)
 * ============================================
 */

/**
 * Track user login and update 30-day and monthly stats
 */
function track_user_logins($user_login, $user) {
    $user_id = $user->ID;

    if (class_exists('MeprUser')) {
        $member = new MeprUser($user_id);
        // Skip inactive users or users with memberships 9811 or 41272
        if (!user_can($user_id, 'mepr-active') 
            || $member->is_already_subscribed_to(9811)
            || $member->is_already_subscribed_to(41272)) {
            return;
        }
    }

    $today = wp_date('Ymd');
    $thirty_days_ago = wp_date('Ymd', strtotime('-30 days'));

    $login_array = get_user_meta($user_id, 'mepr_logins_30_days_array', true);
    if (!is_array($login_array)) $login_array = [];

    // Keep only last 30 days
    $login_array = array_filter($login_array, fn($l) => $l['date'] >= $thirty_days_ago);

    // Add current login
    $login_array[] = ['date' => $today];
    update_user_meta($user_id, 'mepr_logins_30_days_array', array_values($login_array));
    update_user_meta($user_id, 'mepr_logins_thirty_days', count($login_array));

    // Update 12-month rolling counts
    mepr_update_monthly_count($user_id, 'mepr_logins_12_months_array', 'mepr_logins_twelve_months');

    // Clear transient for cached activity
    delete_transient('user_activity_' . $user_id);

    // Queue webhook for this user instead of sending directly
    queue_webhook_user($user_id);

    // Trigger profile update hook
    do_action('adapt_profile_updated', $user_id, wp_get_current_user());
}
add_action('wp_login', 'track_user_logins', 10, 2);


/**
 * Queue a user for webhook processing
 */
function queue_webhook_user($user_id) {
    $queued = get_transient('webhook_user_queue') ?: [];

    // Avoid duplicates
    if (!in_array($user_id, array_column($queued, 'user_id'))) {
        $user_info = get_userdata($user_id);
        if ($user_info) {
            $queued[] = [
                'user_id'    => $user_id,
                'user_email' => $user_info->user_email,
            ];
            set_transient('webhook_user_queue', $queued, 20 * MINUTE_IN_SECONDS); // keep for 20 mins max
        }
    }
}


/**
 * Add 15-min interval for cron schedules
 */
add_filter('cron_schedules', function($schedules){
    $schedules['quarterhour'] = [
        'interval' => 15 * MINUTE_IN_SECONDS,
        'display'  => 'Every 15 Minutes'
    ];
    return $schedules;
});


/**
 * Cron to send queued webhooks in batches
 */
add_action( 'send_webhook_batch_cron', 'send_webhook_batch' );

if ( ! wp_next_scheduled( 'send_webhook_batch_cron' ) ) {
    wp_schedule_event( time(), 'quarterhour', 'send_webhook_batch_cron' );
}

/**
 * Send queued webhooks efficiently and safely
 */
function send_webhook_batch() {
    // Prevent overlapping cron runs
    if ( get_transient( 'webhook_batch_running' ) ) {
        return;
    }

    set_transient( 'webhook_batch_running', true, 2 * MINUTE_IN_SECONDS );

    $queued = get_transient( 'webhook_user_queue' );

    if ( empty( $queued ) || ! is_array( $queued ) ) {
        delete_transient( 'webhook_batch_running' );
        return;
    }

    $staging_url = 'https://hook.us1.make.com/j92pieoqi5nocmhvaow7vttbgpllnmdm';
    $live_url    = 'https://hook.us1.make.com/w3qklgxu9s32vawmifxhth3qi6ghlm8o';
    $url         = adapt_is_staging() ? $staging_url : $live_url;

    // Process only a small batch per cron run
    $batch_size = 5;
    $batch      = array_slice( $queued, 0, $batch_size, true );

    foreach ( $batch as $key => $user ) {
        $response = wp_remote_post( $url, [
            'method'      => 'POST',
            'body'        => wp_json_encode( $user ),
            'headers'     => [
                'Content-Type' => 'application/json',
            ],
            'timeout'     => 2,
            'redirection' => 2,
        ] );

        if ( is_wp_error( $response ) ) {
            error_log( 'Webhook error for user ' . ( $user['user_id'] ?? 'unknown' ) . ': ' . $response->get_error_message() );
            continue;
        }

        $status_code = wp_remote_retrieve_response_code( $response );

        // Only remove from queue if Make.com accepted it
        if ( $status_code >= 200 && $status_code < 300 ) {
            unset( $queued[ $key ] );
        } else {
            error_log( 'Webhook failed for user ' . ( $user['user_id'] ?? 'unknown' ) . '. Status code: ' . $status_code );
        }
    }

    // Keep remaining items longer so important data is not lost
    if ( ! empty( $queued ) ) {
        set_transient( 'webhook_user_queue', array_values( $queued ), DAY_IN_SECONDS );
    } else {
        delete_transient( 'webhook_user_queue' );
    }

    delete_transient( 'webhook_batch_running' );
}


/**
 * Update user profile after metrics update
 */
function user_profile_update_send_webhook($user_id) {
    // Just queue webhook instead of sending directly
    queue_webhook_user($user_id);
}
add_action('adapt_profile_metrics_updated', 'user_profile_update_send_webhook', 10, 1);


/**
 * Update user meta after subscription changes
 */
function custom_subscription_update_action($user_id) {
    if (!$user_id || !class_exists('MeprUser')) return;

    $member = new MeprUser($user_id);
    // Skip inactive or exempt memberships
    if (!user_can($user_id, 'mepr-active')
        || $member->is_already_subscribed_to(9811)
        || $member->is_already_subscribed_to(41272)) {
        return;
    }

    // mepr-active is already confirmed true above (otherwise we'd have
    // returned), so reuse $member instead of re-instantiating MeprUser
    // for the same user in the same request.
    $subscriptions = $member->get_active_subscription_titles(", ");
    update_user_meta($user_id, 'mepr_subscriptions', $subscriptions);
    update_user_meta($user_id, 'mepr_active_status', 'active');

    // Clear transient
    delete_transient('user_activity_' . $user_id);

    // Queue webhook for this user
    queue_webhook_user($user_id);

    // Trigger profile updated hook
    do_action('adapt_profile_updated', $user_id, get_userdata($user_id));
}
add_action('mepr-event-updated', 'custom_subscription_update_action', 10, 1);
add_action('mepr-account-subs-updated', 'custom_subscription_update_action', 10, 1);
add_filter('intermediate_image_sizes_advanced', function($sizes) {
    unset($sizes['medium_large']);       // 768x0
    unset($sizes['1536x1536']);          // 1536x1536
    unset($sizes['2048x2048']);          // 2048x2048
    unset($sizes['gallery-landscape']);  // 1280x800
    unset($sizes['gallery-portrait']);   // 800x1280
    return $sizes;
});

add_action('mepr-validate-signup', function($errors) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- MemberPress core handles CSRF/nonce verification for its own signup form submission before this validation filter runs; this only reads user_email to enforce a work-email domain policy, it doesn't perform any state-changing action itself.
    if (isset($_POST['user_email'])) {
        $email = sanitize_email($_POST['user_email']);
        $domain = strtolower(substr(strrchr($email, "@"), 1));

        // Blocked email keywords
        $blocked_keywords = ['gmail', 'hotmail', 'outlook', 'yahoo', 'icloud'];

        foreach ($blocked_keywords as $keyword) {
            if (str_contains($domain, $keyword)) {
                $errors[] = __("Please use your work email.", 'portal');
                break;
            }
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    return $errors;
});

// Post publish function to add to contributor
function sync_post_to_contributor_resources_single($post_id) {

    // Prevent autosaves & revisions
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
        return;
    }

    // Allowed contributor post types
    $allowed_post_types = ['partners', 'speaker', 'consultants'];

    // Get contributors from this post
    $contributors = get_field('contributors', $post_id);
    if (!is_array($contributors)) {
        return;
    }

    foreach ($contributors as $row) {

        if (empty($row['contributor_name'])) {
            continue;
        }

        // Post Object → ID
        $contributor = $row['contributor_name'];
        $contributor_id = is_object($contributor) && isset($contributor->ID)
            ? (int) $contributor->ID
            : (int) $contributor;

        if (!$contributor_id) {
            continue;
        }

        // Only allowed contributor types
        if (!in_array(get_post_type($contributor_id), $allowed_post_types, true)) {
            continue;
        }

        // Get contributor resources
        $resources = get_field('resources', $contributor_id);
        if (!is_array($resources)) {
            $resources = [];
        }

        // Check for existing resource
        $exists = false;

        foreach ($resources as $resource_row) {
            if (empty($resource_row['resource'])) {
                continue;
            }

            $resource = $resource_row['resource'];
            $resource_id = is_object($resource) && isset($resource->ID)
                ? (int) $resource->ID
                : (int) $resource;

            if ($resource_id === (int) $post_id) {
                $exists = true;
                break;
            }
        }

        // Add if missing
        if (!$exists) {
            $resources[] = [
                'resource' => $post_id
            ];
            update_field('resources', $resources, $contributor_id);
        }
    }
}


add_action('save_post', 'sync_post_to_contributor_resources', 20, 3);
function sync_post_to_contributor_resources($post_id, $post, $update) {
    sync_post_to_contributor_resources_single($post_id);
}


/**
 * Cache the customgpt-chat-widget plugin's own project-info API calls.
 *
 * Query Monitor's "http" panel showed TWO synchronous, blocking HTTP GETs
 * on every page load once this plugin's own cache goes cold (roughly every
 * 15 minutes, matching the TTL below):
 *   https://app.customgpt.ai/api/v1/projects/{id}/settings
 *   https://app.customgpt.ai/api/v1/projects/{id}
 * ~1.1s each, ~2.3s combined - 56% of a 4.0s page render on the homepage
 * when both happened to be cold at once (confirmed live via
 * window.QueryMonitorData.data.http/.overview across repeated loads).
 * Both are plugin-side calls (this theme has no PHP code that talks to
 * customgpt.ai; the theme's own CustomGPT integration is entirely
 * client-side JS, deferred until the chat widget is actually opened - see
 * footer.php's ensureCustomGptInit()) and both are read-only project-info
 * lookups, not a chat message exchange (those happen client-side, straight
 * from the browser to customgpt.ai, never through this server). Since
 * neither needs to be real-time-fresh, short-circuiting both with a cached
 * copy via pre_http_request - and populating that cache from the one real
 * request that does go through for each - turns every load after the
 * first cold one into a local cache read instead of a ~1.1s round trip to
 * a third-party API, without touching the plugin's own files (which would
 * be overwritten on its next update).
 *
 * Matched narrowly on purpose: only these two exact endpoints (optionally
 * with a query string), and only GET requests - never a deeper sub-path
 * like .../projects/{id}/conversations, and never anything non-GET, so a
 * real-time call this plugin might add later is never accidentally
 * replayed from a stale cache.
 */
function adapt_is_customgpt_settings_request( $url, $args = null ) {
    if ( ! is_string( $url ) || ! preg_match( '#^https://app\.customgpt\.ai/api/v1/projects/\d+(?:/settings)?(?:\?.*)?$#', $url ) ) {
        return false;
    }
    if ( is_array( $args ) && isset( $args['method'] ) && 'GET' !== strtoupper( $args['method'] ) ) {
        return false;
    }
    return true;
}

add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
    if ( ! adapt_is_customgpt_settings_request( $url, $args ) ) {
        return $preempt;
    }
    $cached = get_transient( 'adapt_cgpt_settings_' . md5( $url ) );
    return ( false !== $cached ) ? $cached : $preempt;
}, 10, 3 );

add_action( 'http_api_debug', function ( $response, $context, $class, $args, $url ) {
    if ( 'response' !== $context || is_wp_error( $response ) || ! adapt_is_customgpt_settings_request( $url, $args ) ) {
        return;
    }
    // Only cache the plain-data fields any normal caller reads via
    // wp_remote_retrieve_body()/wp_remote_retrieve_response_code()/etc.
    // Deliberately dropping 'http_response' (a WP_HTTP_Requests_Response
    // object wrapping the raw transport response/connection) - transients
    // go through PHP's serialize()/unserialize(), and that object isn't
    // meant to survive a round trip through storage the way plain arrays
    // and WP_Http_Cookie's simple data objects are.
    set_transient(
        'adapt_cgpt_settings_' . md5( $url ),
        [
            'headers'  => $response['headers'] ?? [],
            'body'     => $response['body'] ?? '',
            'response' => $response['response'] ?? [ 'code' => 200, 'message' => 'OK' ],
            'cookies'  => $response['cookies'] ?? [],
            'filename' => null,
        ],
        15 * MINUTE_IN_SECONDS
    );
}, 10, 5 );

/**
 * Cached wrapper around attachment_url_to_postid().
 *
 * Core's attachment_url_to_postid() runs a DB query every time it's called
 * (it tries the URL as-is, then strips any -WIDTHxHEIGHT size suffix and
 * tries again) - fine for a single call, but templates that loop over a
 * list of posts and resolve each one's image URL to an attachment ID (e.g.
 * templates/components/_event-card.php) end up running it once per item on
 * every single page load, for a URL->ID mapping that essentially never
 * changes once the image is uploaded. Wrapping it in a transient turns
 * every load after the first into a cache read instead of a query - uses
 * the object cache automatically if one is configured (Redis/Memcached),
 * otherwise falls back to a wp_options row, either way cheaper than
 * re-running the lookup.
 *
 * @param string $url Attachment URL, as stored in an ACF image/URL field.
 * @return int Attachment post ID, or 0 if it couldn't be resolved (matches
 *             attachment_url_to_postid()'s own return value on failure).
 */
function adapt_attachment_url_to_postid( $url ) {
    if ( empty( $url ) ) {
        return 0;
    }
    $cache_key = 'adapt_a2pid_' . md5( $url );
    $cached    = get_transient( $cache_key );
    if ( false !== $cached ) {
        return (int) $cached;
    }
    $attachment_id = attachment_url_to_postid( $url );
    // Cache misses (0) are cached too, at a shorter TTL - otherwise an
    // external/broken image URL would hit the DB on every single load.
    set_transient( $cache_key, $attachment_id, $attachment_id ? WEEK_IN_SECONDS : HOUR_IN_SECONDS );
    return $attachment_id;
}

/**
 * Cache-busting version string for a theme asset.
 *
 * Uses the file's own last-modified time so the query string changes
 * automatically whenever a built asset changes, instead of relying on
 * someone remembering to bump a hardcoded version number on every deploy.
 * Falls back to the theme's declared version if the file can't be found
 * (e.g. running before the first `gulp _build`).
 *
 * @param string $relative_path Path relative to the theme root, e.g. '/assets/css/global.min.css'.
 * @return string
 */
function adapt_asset_version( $relative_path ) {
    $file = get_template_directory() . $relative_path;
    return file_exists( $file ) ? (string) filemtime( $file ) : wp_get_theme()->get( 'Version' );
}

/**
 * Enqueue the theme's CSS bundles, one per page template.
 *
 * The compiled stylesheet is split into several bundles instead of one
 * monolithic file, so each page template only downloads the CSS it
 * actually uses:
 *
 * - global.min.css   Vendor libraries + base/forms/sections/print +
 *                     header/footer partials. Loaded on every page.
 * - core.min.css      Default bundle - every templates/**\/*.scss file
 *                     except the ones split out below. Loaded for any
 *                     template not explicitly special-cased.
 * - tpl-agenda.min.css   Exclusive to templates/template-agenda.php -
 *                        verified zero cross-references from any other
 *                        template (see source/scss/main-tpl-agenda.scss).
 * - tpl-events.min.css   Exclusive to templates/template-events.php. Also
 *                        loaded ALONGSIDE core.min.css (not instead of it)
 *                        for templates/template-events-portal.php, which
 *                        shares events.php's wrapper classes but also pulls
 *                        in components/_event-card.php - see
 *                        source/scss/main-tpl-events.scss.
 * - tpl-flexible.min.css Loaded INSTEAD OF core.min.css for
 *                        templates/template-flexible.php - a verified-safe
 *                        subset of core.min.css's source files, not an
 *                        exclusive file (its classes are still shared with
 *                        other templates, which keep loading core.min.css
 *                        unchanged) - see source/scss/main-tpl-flexible.scss.
 * - tpl-home.min.css     Loaded INSTEAD OF core.min.css for
 *                        templates/template-home.php - same
 *                        verified-safe-subset shape as tpl-flexible.min.css,
 *                        see source/scss/main-tpl-home.scss. NOT the real
 *                        homepage despite the name - see below.
 * - tpl-portal-flexible.min.css Loaded INSTEAD OF core.min.css for
 *                        templates/template-portal-flexible.php - this IS
 *                        the real homepage template (confirmed live via
 *                        body class template-portal-flexible on the
 *                        front page for logged-in advantage/professional/
 *                        free-trial members). Same verified-safe-subset
 *                        shape, see source/scss/main-tpl-portal-flexible.scss.
 * - tpl-single-post.min.css Loaded INSTEAD OF core.min.css for
 *                        templates/single-post.php - gated by
 *                        is_singular('post') rather than is_page_template(),
 *                        since single-post.php isn't a selectable Page
 *                        template; it's WordPress's own single-post-type
 *                        template hierarchy result (see index.php's
 *                        is_single() branch). Same verified-safe-subset
 *                        shape, see source/scss/main-tpl-single-post.scss -
 *                        needs more than the usual six pooled files.
 *
 * Extending this list means adding a new main-tpl-*.scss entry point
 * (compiled via source/gulp/tasks/build/styles.js) and a matching branch
 * below - see source/scss/main-core.scss for the verification a new split
 * needs before it's safe to exclude from core.min.css.
 */
function adapt_enqueue_template_styles() {
    $theme_uri = get_template_directory_uri();

    wp_enqueue_style(
        'adapt-global',
        $theme_uri . '/assets/css/global.min.css',
        [],
        adapt_asset_version( '/assets/css/global.min.css' )
    );

    if ( is_page_template( 'templates/template-agenda.php' ) ) {
        wp_enqueue_style(
            'adapt-tpl-agenda',
            $theme_uri . '/assets/css/tpl-agenda.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-agenda.min.css' )
        );
    } elseif ( is_page_template( [
        'templates/template-benchmarking.php',
        'templates/template-benchmarks-maturity.php',
    ] ) ) {
        wp_enqueue_style(
            'adapt-tpl-benchmarking',
            $theme_uri . '/assets/css/tpl-benchmarking.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-benchmarking.min.css' )
        );
    } elseif ( is_page_template( 'templates/template-events.php' ) ) {
        wp_enqueue_style(
            'adapt-tpl-events',
            $theme_uri . '/assets/css/tpl-events.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-events.min.css' )
        );
    } elseif ( is_page_template( 'templates/template-events-portal.php' ) ) {
        wp_enqueue_style(
            'adapt-core',
            $theme_uri . '/assets/css/core.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/core.min.css' )
        );
        wp_enqueue_style(
            'adapt-tpl-events',
            $theme_uri . '/assets/css/tpl-events.min.css',
            [ 'adapt-core' ],
            adapt_asset_version( '/assets/css/tpl-events.min.css' )
        );
    } elseif ( is_page_template( 'templates/template-flexible.php' ) ) {
        wp_enqueue_style(
            'adapt-tpl-flexible',
            $theme_uri . '/assets/css/tpl-flexible.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-flexible.min.css' )
        );
    } elseif ( is_page_template( 'templates/template-home.php' ) ) {
        wp_enqueue_style(
            'adapt-tpl-home',
            $theme_uri . '/assets/css/tpl-home.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-home.min.css' )
        );
    } elseif ( is_page_template( 'templates/template-portal-flexible.php' ) ) {
        wp_enqueue_style(
            'adapt-tpl-portal-flexible',
            $theme_uri . '/assets/css/tpl-portal-flexible.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-portal-flexible.min.css' )
        );
    } elseif ( is_singular( 'post' ) ) {
        // Not a Page template, so is_page_template() never matches here -
        // templates/single-post.php is picked up by index.php's own
        // is_single() branch (get_template_part('templates/single-' .
        // $post->post_type)), WordPress's normal single-post-type template
        // hierarchy, not the page-template picker. is_singular('post') is
        // the matching conditional: true for any singular view of the
        // built-in 'post' type, same set of pages that route to
        // templates/single-post.php.
        wp_enqueue_style(
            'adapt-tpl-single-post',
            $theme_uri . '/assets/css/tpl-single-post.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/tpl-single-post.min.css' )
        );
    } else {
        wp_enqueue_style(
            'adapt-core',
            $theme_uri . '/assets/css/core.min.css',
            [ 'adapt-global' ],
            adapt_asset_version( '/assets/css/core.min.css' )
        );
    }

    // Icon font - was a bare <link> in header.php, moved here for the same
    // reason as the bundles above: one place to find/edit all theme CSS.
    wp_enqueue_style(
        'adapt-skelet-icons',
        $theme_uri . '/assets/fonts/skelet-icons-master/style.css',
        [],
        adapt_asset_version( '/assets/fonts/skelet-icons-master/style.css' )
    );
}
// Priority 1 (not the default 10): this needs to enqueue - and therefore
// print - before other plugins' wp_enqueue_scripts callbacks (MemberPress,
// Wordfence, jQuery UI, etc. all register their own stylesheets at the
// default priority, and plugins load before the theme, so at equal
// priority they'd win the queue and print first). When these bundles were
// raw <link> tags hardcoded early in header.php - before wp_head() ran at
// all - they always won that race unconditionally; this restores the same
// effective ordering now that they're proper enqueues.
add_action( 'wp_enqueue_scripts', 'adapt_enqueue_template_styles', 1 );

// Ajax filtering for various post types
// Enqueue scripts
function my_enqueue_scripts() {
    wp_enqueue_style('theme-styles', get_template_directory_uri(). '/style.css');


    // GSAP & ScrollTrigger
    //
    // Neither has any inline script attached (wp_add_inline_script /
    // wp_localize_script) and their only real dependency is on each other
    // (ScrollTrigger is a GSAP plugin, needs gsap.min.js already loaded -
    // now declared explicitly instead of relying on enqueue call order),
    // so both are safe to mark 'defer' per WP 6.3's script loading
    // strategy: the browser can keep parsing the rest of the page while
    // these download, and they're still guaranteed by spec to finish
    // executing, in this relative order, before DOMContentLoaded fires -
    // i.e. before main-js's $(document).ready() callback (which is what
    // actually calls into gsap/ScrollTrigger) ever runs. main-js itself
    // can't get the same treatment: it depends on jquery, which core
    // doesn't register with a defer-compatible strategy, so WP's own
    // dependency-aware negotiation would just silently downgrade it back
    // to blocking anyway (see the strategy negotiation rules in WP's
    // Make Core post announcing this feature in 6.3).
    wp_enqueue_script(
        'gsap-js',
        'https://cdnjs.cloudflare.com/ajax/libs/gsap/3.8.0/gsap.min.js',
        [],
        null,
        [
            'strategy'  => 'defer',
            'in_footer' => true,
        ]
    );
    wp_enqueue_script(
        'scrolltrigger-js',
        'https://cdnjs.cloudflare.com/ajax/libs/gsap/3.8.0/ScrollTrigger.min.js',
        ['gsap-js'],
        null,
        [
            'strategy'  => 'defer',
            'in_footer' => true,
        ]
    );

    // Main JS
    //
    // The version query string used to be hardcoded (?vers=2.0.0, with $ver
    // passed as null below it so WP wouldn't add its own) - meaning every
    // rebuild of this file kept shipping under the exact same URL forever.
    // Found this live: after deploying a real fix to this file, fetch()ing
    // the URL directly returned the new code (cache: 'no-store' bypasses the
    // browser's cache), but the code jQuery had ACTUALLY loaded and bound on
    // a normal page load - checked via $._data(document, 'events').init[0]
    // .handler.toString() - was still the old, pre-fix version. Cache-
    // Control on this file is max-age=31536000 (1 year), so any browser that
    // had ever loaded main.min.js?vers=2.0.0 before kept serving that exact
    // cached copy for a year, never re-checking the server, no matter how
    // many times the underlying file changed - a plausible contributor to
    // more than one "already fixed but still showing broken" report earlier
    // in this project. adapt_asset_version() (already used for every CSS
    // bundle) generates a version string from the file's own mtime, so the
    // URL itself changes on every rebuild instead of relying on someone
    // remembering to bump ?vers= by hand.
    wp_enqueue_script(
        'main-js',
        get_template_directory_uri() . '/assets/js/main.min.js',
        ['jquery'],
        adapt_asset_version( '/assets/js/main.min.js' ),
        true
    );

    // Isotope filtering - moved out of main.min.js into its own bundle
    // (see source/gulp/paths.js's isotopeScripts and scripts.js's
    // build:scripts:isotope) since its only call site, .kits-listing.grid,
    // is exclusive to these two templates. No reason to ship the isotope
    // library or its filtering glue on every other page on the site.
    //
    // template-kit-type.php is not a selectable Page template (no
    // "Template Name:" header) - it's the taxonomy archive template for
    // the kit-type taxonomy, reached via index.php's is_tax() branch
    // (get_template_part('templates/template-' . $taxonomy)), so
    // is_page_template() never matches it. is_tax('kit-type') is the
    // correct conditional for that half of this pair.
    if ( is_page_template( 'templates/template-customer.php' ) || is_tax( 'kit-type' ) ) {
        wp_enqueue_script(
            'isotope-js',
            get_template_directory_uri() . '/assets/js/isotope.min.js',
            ['jquery', 'main-js'],
            adapt_asset_version( '/assets/js/isotope.min.js' ),
            true
        );
    }

    // Select2 - moved out of main.min.js into its own bundle (see
    // source/gulp/paths.js's select2Scripts and scripts.js's
    // build:scripts:select2) since it only ever targets $('select'), and
    // only these 13 templates (of roughly 180 in the theme) render one.
    // template-evr-maturity-stage.php and template-fundamentals-lever.php
    // are, like template-kit-type.php above, taxonomy archive templates
    // rather than selectable Page templates - see the is_tax() note above.
    if (
        is_page_template( [
            'templates/template-events.php',
            'templates/template-expert-presentations.php',
            'templates/template-insights-curation-one.php',
            'templates/template-insights-new.php',
            'templates/template-insights.php',
            'templates/template-persona-market-narratives.php',
            'templates/template-saved-insights.php',
            'templates/template-sectors-market-narrative.php',
            'templates/template-speaker.php',
            'templates/template-technology-trends-markets.php',
            'templates/template-topic-portal.php',
        ] )
        || is_tax( [ 'evr-maturity-stage', 'fundamentals-lever' ] )
    ) {
        wp_enqueue_script(
            'select2-js',
            get_template_directory_uri() . '/assets/js/select2.min.js',
            ['jquery', 'main-js'],
            adapt_asset_version( '/assets/js/select2.min.js' ),
            true
        );
    }

    wp_localize_script('main-js', 'ajaxobject', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('adapt_ajax_nonce'),
    ]);

    // HubSpot deferred loader
    wp_add_inline_script(
        'main-js',
        "
        (function(){
            function loadHubSpot(){
                if(window.hsScriptLoaded) return;
                window.hsScriptLoaded = true;
                
                var s = document.createElement('script');
                s.src = '//js.hs-scripts.com/8336221.js';
                s.async = true;
                s.onload = function(){
                    // Suppress exit-triggered events
                    if(window._hsq){
                        _hsq.push(['setIgnoreExit', true]);
                    }
                };
                document.body.appendChild(s);
            }

            // Load HubSpot after user interaction
            ['click','scroll','mousemove','focus','keydown','touchstart'].forEach(function(evt){
                window.addEventListener(evt, loadHubSpot, {once:true});
            });
        })();
        "
    );
}
add_action('wp_enqueue_scripts', 'my_enqueue_scripts');

// Resource hints for the two cross-origin hosts my_enqueue_scripts() above
// actually depends on. Neither was hinted anywhere before this - the
// browser only discovered these origins once it parsed the <script> tags
// themselves, paying DNS+TCP+TLS setup cost after the fact instead of in
// parallel with the rest of <head>.
// - cdnjs.cloudflare.com (gsap-js/scrolltrigger-js): 'preconnect', since
//   these are 'defer'-strategy scripts spec-guaranteed to finish executing
//   before DOMContentLoaded (see the comment above their wp_enqueue_script()
//   calls) - the connection is needed early, not speculatively.
// - js.hs-scripts.com (HubSpot): 'dns-prefetch' only, not 'preconnect' -
//   this loader is intentionally deferred until the visitor's first
//   click/scroll/mousemove/etc, so a full preconnect here would hold a
//   connection open for a host that may never end up being used at all on
//   a given pageview.
add_filter( 'wp_resource_hints', 'adapt_resource_hints', 10, 2 );
function adapt_resource_hints( $urls, $relation_type ) {
    if ( 'preconnect' === $relation_type ) {
        $urls[] = [
            'href'        => 'https://cdnjs.cloudflare.com',
            'crossorigin' => '',
        ];
    }

    if ( 'dns-prefetch' === $relation_type ) {
        $urls[] = '//js.hs-scripts.com';
    }

    return $urls;
}

/**
 * Dequeue dashicons on the public-facing site.
 *
 * dashicons.min.css was showing up as a render-blocking stylesheet on
 * every single page (confirmed via Performance/Resource Timing on the
 * homepage, /settings, /settings?action=subscriptions, and a single-post
 * article) despite the theme never referencing any .dashicons-* class or
 * the Dashicons icon font anywhere - confirmed both by grepping the theme
 * source and, live, by searching each test page's full outerHTML (so this
 * also covers markup already in the DOM but hidden, e.g. unopened modals)
 * for any "dashicons-" class name; none were found. Some plugin (not this
 * theme) registers/enqueues it unconditionally, most likely a leftover
 * default rather than something its frontend code actually uses here.
 *
 * Guarded by !is_admin_bar_showing(): the WP admin toolbar (shown on the
 * front end to logged-in staff with the "Show Toolbar" option on) uses
 * dashicons for its own icons, so this only dequeues for visitors who
 * won't see that toolbar at all - it never touches wp-admin itself, since
 * this only hooks the front-end wp_enqueue_scripts action.
 *
 * Priority 100 (after the default-priority registration most plugins use,
 * including whichever one enqueues this) so the dequeue actually wins the
 * race instead of running before dashicons is registered.
 */
function adapt_dequeue_dashicons() {
    if ( ! is_admin_bar_showing() ) {
        wp_dequeue_style( 'dashicons' );
        wp_deregister_style( 'dashicons' );
    }
}
add_action( 'wp_enqueue_scripts', 'adapt_dequeue_dashicons', 100 );

/**
 * Render a raw HubSpot form embed field, de-duplicating the shared
 * forms/embed/v2.js script tag across multiple embeds on the same page.
 *
 * Content editors paste the full HubSpot embed snippet - a
 * <script src=".../forms/embed/v2.js"> tag plus an inline
 * hbspt.forms.create({...}) call - into ACF fields (hubspot_embed,
 * hubspot_embed_code, members_only_request_download_form and its
 * _persona/_sector variants) for every CTA form block. Pages that render
 * more than one of these (templates/single-post.php alone has a dozen
 * call sites, on top of the header/mobile-menu CTA modals that are
 * present on every page) end up loading and executing the exact same
 * external script once per instance. Confirmed live on
 * /ai-innovation/market-narratives/workforce-readiness-will-decide-agentic-ai-scale-in-government,
 * where Lighthouse flagged 5 duplicate loads of the same script (~565 KiB
 * combined, each on a 5-minute cache lifetime we don't control since it's
 * hosted on HubSpot's CDN).
 *
 * This keeps the very first embed's script tag exactly as authored (so
 * load/execution order is unchanged for the first form on the page - by
 * the time any later hbspt.forms.create() call runs, window.hbspt is
 * already defined from that first load) and strips the redundant
 * <script src> tag from every subsequent embed, since hbspt is a global
 * and later forms.create() calls work fine once it exists.
 *
 * @param string|false $raw_html Raw field value from get_field()/get_sub_field().
 * @return string
 */
function adapt_render_hubspot_embed( $raw_html ) {
    static $script_seen = false;

    if ( empty( $raw_html ) || ! is_string( $raw_html ) ) {
        return '';
    }

    if ( ! $script_seen ) {
        // Only mark as seen if this instance actually contains the embed
        // script - an ACF field with just an hbspt.forms.create() call
        // (no script tag) shouldn't count as having loaded it.
        if ( preg_match( '#<script\b[^>]*\bsrc=["\'](?:https?:)?//(?:js|js-ap1)\.hsforms\.net/forms/embed/v2\.js["\']#i', $raw_html ) ) {
            $script_seen = true;
        }
        return $raw_html;
    }

    return preg_replace(
        '#<script\b[^>]*\bsrc=["\'](?:https?:)?//(?:js|js-ap1)\.hsforms\.net/forms/embed/v2\.js["\'][^>]*>\s*</script>#i',
        '',
        $raw_html
    );
}

/**
 * Build the wp_get_attachment_image attr array for a preview-main-slider
 * hero image, applying fetchpriority=high to only the very first slide
 * rendered on the page.
 *
 * _slide-preview.php has several mutually-exclusive branches (member
 * type, persona/sector, locked/blurred previews) that each loop over a
 * slider_images or blurred_images repeater and echo a main-slide image.
 * Only one branch ever executes per request, but several of those loops
 * render more than one slide, and previously every slide in the loop was
 * marked fetchpriority=high - diluting the priority hint across multiple
 * large images instead of flagging just the actual LCP candidate (the
 * first, visibly active slide), which hurt real-world LCP timing once
 * this shipped to production.
 *
 * @param string $alt Image alt text.
 * @return array
 */
function adapt_main_slide_image_attrs( $alt ) {
    static $first_slide_rendered = false;

    $attr = [
        'alt'   => $alt,
        'sizes' => '(max-width: 767px) 100vw, 812px',
    ];

    if ( ! $first_slide_rendered ) {
        $attr['fetchpriority'] = 'high';
        $first_slide_rendered  = true;
    }

    return $attr;
}

/**
 * True the first time it's called in a request, false every time after.
 *
 * Several homepage components (_article-card.php, _highlights-featured-
 * block.php, _resources-featured-block.php, the events-portal card grid)
 * each independently mark their own first image fetchpriority=high as
 * the page's LCP candidate. That works fine when a component only
 * appears once, but _highlights-featured-block.php and
 * _resources-featured-block.php are both ACF flexible-content modules
 * that get included more than once on the same page (see
 * template-highlights.php and template-portal-flexible.php, each of
 * which calls get_template_part() on the same block twice) - each
 * inclusion reset its own local "have I used the priority hint yet"
 * flag, so the page ended up with two or more images marked
 * fetchpriority=high instead of one, diluting the hint. Use this shared,
 * request-scoped flag instead so only the single image that actually
 * renders first on the page gets it, no matter which component or how
 * many times it's included.
 *
 * @return bool
 */
function adapt_is_first_hero_image() {
    static $used = false;

    if ( $used ) {
        return false;
    }

    $used = true;
    return true;
}

/**
 * Load a small set of known interaction-only plugin stylesheets
 * non-render-blocking, using the standard media="print" + onload swap
 * trick (falls back to a <noscript> stylesheet for no-JS visitors).
 *
 * Lighthouse flagged ~170ms of render-blocking CSS on
 * /ai-innovation/market-narratives/workforce-readiness-will-decide-agentic-ai-scale-in-government,
 * most of it MemberPress's own bundled stylesheets (account/login/theme
 * UI, jQuery UI, signup, plans). Those are tied to real membership/
 * locked-content functionality this site relies on (this exact page has
 * hidden request-download popups gated behind login), so they're left
 * alone rather than guessed at - dequeuing the wrong one on a
 * membership-gated site is a real regression risk for a ~170ms gain.
 *
 * These handles are safe to defer regardless of whether they're used on
 * a given page, because each only affects UI that appears after a user
 * interaction, or a widget that isn't part of the page's initial paint
 * at all - nothing that could possibly be needed before the deferred
 * stylesheet has already loaded:
 * - jquery-magnific-popup-css: the popup/lightbox library behind this
 *   site's modals (the request-download forms, image popups, etc.)
 * - jquery-ui-timepicker-addon-css: a jQuery UI datetime picker widget,
 *   not used on a plain article page at all
 * - wp-pagenavi-css: pagination widget styling, irrelevant until a user
 *   scrolls to a list's page-number links
 * - tablepress-default-css: TablePress plugin styling, only relevant on
 *   the specific posts that actually embed a table
 * - wordfenceAJAXcss-css: styling for Wordfence's AJAX-loaded admin
 *   notice box, not part of any visitor-facing page content
 * - dlm-frontend-css (download-monitor's frontend-tailwind.min.css): a
 *   full Tailwind reset/utility bundle for the plugin's download-button
 *   markup. PROJECT-HANDOFF.md flagged this as "left alone, not
 *   investigated in depth" pending confirmation it's actually unused on
 *   pages that don't need it - grepped the homepage's entire render path
 *   (template-home-new.php's 6 flexible-content components, header,
 *   footer, functions.php) for any download-monitor shortcode/class/
 *   hook and found none, so it's currently pure render-blocking dead
 *   weight there. Deferring (not dequeuing) keeps it safe site-wide:
 *   any page that does render a download button still gets the CSS,
 *   just non-blocking, and download buttons are themselves always
 *   below-the-fold/interaction UI, never part of first paint.
 *
 * Homepage Lighthouse audit (2026-08-20) flagged 430ms of render-
 * blocking requests; these three were confirmed present via the live
 * homepage's <link> handles before being added here.
 */
function adapt_defer_noncritical_styles( $html, $handle ) {
    // WordPress's style_loader_tag filter passes the bare registered
    // handle (e.g. "wordfenceAJAXcss"), not the "{$handle}-css" id
    // WordPress prints in the <link id="..."> HTML attribute - these
    // must NOT include the -css suffix or in_array() below never matches
    // and this filter silently no-ops for every handle, which is exactly
    // what was happening in production (confirmed via a cache-bypassed
    // live fetch: none of the 5 handles were getting the onload swap).
    $defer_handles = [
        'jquery-magnific-popup',
        'jquery-ui-timepicker-addon',
        'wp-pagenavi',
        'tablepress-default',
        'wordfenceAJAXcss',
        'dlm-frontend',
    ];

    if ( ! in_array( $handle, $defer_handles, true ) ) {
        return $html;
    }

    if ( str_contains( $html, 'onload=' ) ) {
        return $html;
    }

    $noscript = '<noscript>' . preg_replace( '/\s+media=["\']print["\']/', '', $html ) . '</noscript>';

    $html = preg_replace( '/media=["\']all["\']/', '', $html );
    $html = str_replace(
        "rel='stylesheet'",
        "rel='stylesheet' media='print' onload=\"this.media='all'\"",
        $html
    );
    $html = str_replace(
        'rel="stylesheet"',
        'rel="stylesheet" media="print" onload="this.media=\'all\'"',
        $html
    );

    return $html . $noscript;
}
add_filter( 'style_loader_tag', 'adapt_defer_noncritical_styles', 10, 2 );

// AJAX: Load Partners
add_action('wp_ajax_load_partners', 'ajax_load_partners');
add_action('wp_ajax_nopriv_load_partners', 'ajax_load_partners');

function ajax_load_partners() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );
    // Get AJAX POST data
    $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
    $partner_type_id = isset($_POST['partner_type_id']) ? intval($_POST['partner_type_id']) : 0;
    $expertise = sanitize_text_field($_POST['expertise'] ?? '');
    $industry  = sanitize_text_field($_POST['industry'] ?? '');
    $search    = sanitize_text_field($_POST['search'] ?? ''); // NEW: search term

    if (!$partner_type_id) {
        wp_send_json_error(['message' => 'Partner type not set']);
    }

    // Build tax_query
    $tax_query = [
        [
            'taxonomy' => 'partner-type',
            'field'    => 'term_id',
            'terms'    => $partner_type_id,
        ]
    ];

    if ($expertise !== '') {
        $tax_query[] = [
            'taxonomy' => 'capabilities',
            'field'    => 'slug',
            'terms'    => $expertise,
        ];
    }

    if ($industry !== '') {
        $tax_query[] = [
            'taxonomy' => 'industries',
            'field'    => 'slug',
            'terms'    => $industry,
        ];
    }

    // Build WP_Query args
    $args = [
        'post_type'      => 'partners',
        'posts_per_page' => 12,
        'paged'          => $page,
        'post_status'    => 'publish',
        'tax_query'      => $tax_query,
        'orderby' => [
            'menu_order' => 'DESC',
            'ID'         => 'DESC', // tiebreaker for stability
        ],

        'suppress_filters' => false,
    ];

    if (!empty($search)) {
        $args['s'] = $search;
    }

    $query = new WP_Query($args);

    // Capture the output of partner cards
    ob_start();
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();
            include locate_template('/templates/partners-components/_partner-card.php');
        }
    }
    $html = ob_get_clean();
    wp_reset_postdata();

    wp_send_json_success([
        'html'      => $html,
        'max_pages' => $query->max_num_pages,
    ]);
}

// Automatically set is_featured meta based on featured-post taxonomy
add_action('save_post', function($post_id) {

    // Don't run on revisions or autosaves
    if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;

    // Get the slugs of featured-post terms
    $terms = wp_get_post_terms($post_id, 'featured-post', ['fields' => 'slugs']);

     update_post_meta(
        $post_id,
        'is_featured',
        in_array('featured', $terms, true) ? 1 : 0
    );

    update_post_meta(
        $post_id,
        'is_research_type_order',
        in_array('research-type-order', $terms, true) ? 1 : 0
    );

});

function get_membership_type_for_user($user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return '';

    $member = class_exists('MeprUser') ? new MeprUser($user_id) : null;

    // get active subscription IDs
    $active_subscriptions = $member?->active_product_subscriptions('ids') ?? [];

    // get all membership IDs from ACF
    $get_membership_ids = function($field) {
        if (!have_rows($field, 'options')) return [];
        $ids = [];
        while (have_rows($field, 'options')) {
            the_row();
            $ids[] = get_sub_field('membership_id');
        }
        return $ids;
    };

    $adv_ids  = $get_membership_ids('advantage_memberships');
    $it_ids   = $get_membership_ids('it_pro_memberships');
    $free_ids = $get_membership_ids('free_trial_memberships');
    $kyc_ids  = $get_membership_ids('kyc_memberships');

    return match (true) {
        (bool) array_intersect($adv_ids, $active_subscriptions)  => 'advantage',
        (bool) array_intersect($it_ids, $active_subscriptions)   => 'it-pro',
        (bool) array_intersect($free_ids, $active_subscriptions) => 'free-trial',
        (bool) array_intersect($kyc_ids, $active_subscriptions)  => 'kyc',
        default => 'default',
    };
}

function get_allowed_subscriptions_for_user($membershipType = null) {
    if (!$membershipType) $membershipType = get_membership_type_for_user();

    $advantage = get_field('advantage_subscriptions', 'options') ?: [];
    $it_pro    = get_field('it_pro_subscriptions', 'options') ?: [];

    if ($membershipType === 'advantage') return $advantage;
    if ($membershipType === 'it-pro') return $it_pro;

    return []; // fallback → no access
}

// Which taxonomy term slugs (and year-month date buckets) actually have at
// least one matching post for a given filter query, so the filter UI can
// dim/hide buttons that would return zero results. Shared by
// ajax_load_filtered_posts() (every AJAX filter/search/sort/page request)
// and adapt_render_filter_posts() (the initial PHP-rendered page load) so
// both compute this identically instead of maintaining separate copies that
// can drift apart.
//
// Cached here, in the one function both call sites share, keyed on $args +
// $taxonomies + $membershipType together - so ajax_load_filtered_posts()
// and adapt_render_filter_posts() always read the exact same cache entry
// for the same page/filter/membership-tier combination, and a change in
// any of those three inputs (different taxonomy archive, different filter
// selection, different subscription tier) gets its own cache bucket rather
// than reusing someone else's. This is what actually eliminates the first-
// load-vs-AJAX drift risk a previous version of this function's caching
// had - that version cached in only one of the two call sites, so the
// other always computed live and could disagree. A short 5-minute TTL,
// plus explicit invalidation below on post/term changes, means a newly
// published or edited post shows up in filter results well within any
// reasonable expectation of "fresh enough."
//
// This was found live: uncached, this function was measured costing 3+
// seconds of TTFB on a topic archive page (1000-ID WP_Query, then a
// get_terms() object_ids lookup per taxonomy - 6 of them - each with up to
// 1000 IDs in its IN-clause, plus a raw SQL date-grouping query on the same
// 1000 IDs). WP Rocket's page cache only ever absorbed that cost for a
// first, anonymous, logged-out page load - it never applies to AJAX
// requests (every filter click, for every visitor) or to a logged-in
// member's first load, which is most real traffic on a membership site.
/**
 * Shared cache-busting version counter for adapt_get_visible_terms() and
 * adapt_cached_post_pool()'s transient caches below. Bumping this via a
 * plain update_option() call is what actually invalidates those caches on
 * every post/term change - see adapt_invalidate_visible_terms_cache() and
 * adapt_invalidate_pool_cache() for why this is more reliable under a
 * persistent object cache (e.g. Redis) than wp_cache_flush_group() alone:
 * update_option() always writes through the object cache immediately,
 * regardless of whether the active object-cache backend supports group
 * flushing, so it doesn't depend on wp_cache_flush_group() existing or
 * working correctly. Any cache key embedding a now-stale version number is
 * simply never looked up again; it just ages out on its own short TTL.
 */
function adapt_cache_bust_version() {
    return (int) get_option( 'adapt_cache_bust_version', 1 );
}

function adapt_bump_cache_bust_version() {
    update_option( 'adapt_cache_bust_version', adapt_cache_bust_version() + 1, true );
}

function adapt_get_visible_terms( $args, $taxonomies, $membershipType ) {
    $cache_key = 'adapt_visterms_' . md5( wp_json_encode( [ $args, $taxonomies, $membershipType, adapt_cache_bust_version() ] ) );
    $cached    = get_transient( $cache_key );
    if ( false !== $cached ) {
        return $cached;
    }

    $visible_terms = [];
    foreach ( $taxonomies as $taxonomy => $_ ) {
        $visible_terms[ $taxonomy ] = [];
    }
    $visible_terms['date'] = [];

    // Lightweight ALL posts query (IDs only)
    $all_posts_args = $args;
    unset( $all_posts_args['paged'] );
    $all_posts_args['fields']                 = 'ids';
    $all_posts_args['posts_per_page']         = 1000;
    $all_posts_args['no_found_rows']          = true;
    $all_posts_args['update_post_meta_cache'] = false;
    $all_posts_args['update_post_term_cache'] = false;

    $all_ids_query = new WP_Query( $all_posts_args );
    $post_ids      = $all_ids_query->posts;

    if ( ! empty( $post_ids ) ) {
        // Taxonomy terms
        foreach ( array_keys( $taxonomies ) as $taxonomy ) {
            $terms = get_terms( [
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
                'object_ids' => $post_ids,
                'fields'     => 'slugs',
            ] );
            if ( ! is_wp_error( $terms ) ) {
                $visible_terms[ $taxonomy ] = $terms;
            }
        }

        // Date terms
        global $wpdb;
        $dates = $wpdb->get_results( $wpdb->prepare( "
            SELECT DISTINCT YEAR(post_date) as y, MONTH(post_date) as m
            FROM {$wpdb->posts}
            WHERE ID IN (" . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ")
            ORDER BY y DESC, m DESC
        ", $post_ids ) );
        foreach ( $dates as $d ) {
            $visible_terms['date'][] = sprintf( '%04d-%02d', $d->y, $d->m );
        }
    }

    set_transient( $cache_key, $visible_terms, 5 * MINUTE_IN_SECONDS );

    return $visible_terms;
}

/**
 * Invalidate every adapt_visterms_* transient when posts or terms change -
 * same LIKE-sweep pattern as adapt_invalidate_pool_cache() below, since
 * adapt_get_visible_terms()'s cache key varies per page/filter/membership
 * tier and there's no single predictable key to delete_transient() directly.
 */
function adapt_invalidate_visible_terms_cache() {
    // Primary invalidation: bump the shared cache-bust version so every
    // adapt_visterms_* key that embeds the old version number is orphaned
    // immediately. update_option() always writes through the object cache
    // on save regardless of backend, so - unlike the group-flush below -
    // this doesn't depend on the active object-cache plugin supporting
    // wp_cache_flush_group(). Orphaned entries are harmless; they just
    // expire on their own 5-minute TTL.
    adapt_bump_cache_bust_version();

    // Defense-in-depth: keep the old mechanisms too, in case anything
    // elsewhere still reads a pre-bump key within the same request.
    // When a persistent object cache is active, set_transient()/get_transient()
    // store values directly in the 'transient' cache group (e.g. Redis) instead
    // of wp_options, so the LIKE-sweep below never finds anything to delete in
    // that mode. Flush that cache group first to cover that case, then still
    // run the wp_options sweep so this also works correctly when there's no
    // persistent object cache (transients stored as real wp_options rows).
    // wp_cache_flush_group( 'transient' ) used to run here. With Redis it
    // scans the whole shared Redis keyspace in one blocking script (about
    // 1.15 s each, twice per save), which froze Redis for all three sites
    // and showed visitors 'Error establishing a Redis connection'. The
    // cache-bust version bump above already makes every old key unreachable.

    global $wpdb;

    $transients = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( '_transient_adapt_visterms_' ) . '%'
        )
    );

    if ( $transients ) {
        foreach ( $transients as $transient ) {
            delete_transient( str_replace( '_transient_', '', $transient ) );
        }
    }
}
add_action( 'save_post', 'adapt_invalidate_visible_terms_cache' );
add_action( 'created_term', 'adapt_invalidate_visible_terms_cache' );
add_action( 'edited_term', 'adapt_invalidate_visible_terms_cache' );
add_action( 'delete_term', 'adapt_invalidate_visible_terms_cache' );

// -------------------------
// AJAX function
// -------------------------
function ajax_load_filtered_posts() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );
    // -------------------------
    // Detect membership
    // -------------------------
    $membershipType = get_membership_type_for_user();
    $allowed_subscriptions = get_allowed_subscriptions_for_user($membershipType);
    $current_user_id = get_current_user_id();

    // Mirrors adapt_render_filter_posts()'s admin bypass so the list a
    // filter click fetches doesn't shrink relative to what first loaded.
    // User 584 is an administrator but should still see posts filtered by
    // their own subscription, not bypass gating like other admins.
    $is_admin = current_user_can('manage_options') && $current_user_id != 584;

    $member = class_exists('MeprUser') ? new MeprUser($current_user_id) : null;
    $active_subscriptions = $member?->active_product_subscriptions('ids') ?? [];
    // -------------------------
    // Pagination + basic data
    // -------------------------
    $page      = isset($_POST['page']) ? max(1, intval($_POST['page'])) : 1;
    $post_type = sanitize_text_field($_POST['post_type'] ?? 'post');
    $search    = sanitize_text_field($_POST['search'] ?? '');
    $sort      = isset($_POST['sort']) ? sanitize_text_field($_POST['sort']) : 'featured';

    // -------------------------
    // Optional filters
    // -------------------------
    $topic           = (array) ($_POST['topic'] ?? []);
    $type            = (array) ($_POST['type'] ?? []);
    $persona         = (array) ($_POST['persona'] ?? []);
    $sector          = (array) ($_POST['sector'] ?? []);
    $trending_themes = (array) ($_POST['trending_themes'] ?? []);
    $event           = (array) ($_POST['event'] ?? []);
    $date            = (array) ($_POST['date'] ?? []);
    $research_type_order = null;
    if (isset($_POST['research_type_order'])) {
        // Treat '1' as true, everything else as false
        $research_type_order = $_POST['research_type_order'] == '1';
    }

    // Allowed lists from JS (for normalizing empty filters)
    $allowed_lists = [
        'topic'           => $_POST['allowed_topic'] ?? [],
        'filter-types'    => $_POST['allowed_type'] ?? [],
        'persona-mapping' => $_POST['allowed_persona'] ?? [],
        'sector-analysis' => $_POST['allowed_sector'] ?? [],
        'trending-themes' => $_POST['allowed_trending'] ?? [],
        'insights-event'  => $_POST['allowed_event'] ?? [],
    ];

    // -------------------------
    // Helper: flatten & sanitize
    // -------------------------
    $flatten_and_sanitize = function ($values) {
        $flat = [];
        foreach ((array) $values as $v) {
            if (is_array($v)) {
                $flat = array_merge($flat, $v);
            } else {
                $flat[] = $v;
            }
        }
        return array_map('sanitize_text_field', $flat);
    };

    foreach (['topic','type','persona','sector','trending_themes','event','date'] as $key) {
        $$key = $flatten_and_sanitize($$key);
    }
    $raw_topic = $topic;
    $has_event_filter = !empty($event);
    // -------------------------
    // Normalize filters with allowed lists
    // -------------------------
    $normalize_filter = function ($values, $allowed) use ($flatten_and_sanitize) {
        $allowed = $flatten_and_sanitize($allowed);
        return empty($values) ? $allowed : $flatten_and_sanitize($values);
    };

    $topic           = $normalize_filter($topic, $allowed_lists['topic']);
    $type            = $normalize_filter($type, $allowed_lists['filter-types']);
    $persona         = $normalize_filter($persona, $allowed_lists['persona-mapping']);
    $sector          = $normalize_filter($sector, $allowed_lists['sector-analysis']);
    $trending_themes = $normalize_filter($trending_themes, $allowed_lists['trending-themes']);
    $event           = $normalize_filter($event, $allowed_lists['insights-event']);

    // -------------------------
    // Normalize date filter
    // -------------------------
    $date_query = [];
    if (isset($_POST['date']) && !empty($_POST['date'])) {
        $date = array_map('sanitize_text_field', (array) $_POST['date']);
        foreach ($date as $d) {
            if (preg_match('/^(\d{4})-(\d{2})$/', $d, $m)) {
                $date_query[] = ['year' => (int)$m[1], 'month' => (int)$m[2]];
            }
        }
    }

    // -------------------------
    // Preserve first topic for card
    // -------------------------
    $has_topic_filter = !empty($_POST['topic']) && count($_POST['topic']) > 0;
    $filtered_topic = $has_topic_filter ? $_POST['topic'][0] : null;

    // -------------------------
    // Base WP_Query args
    // -------------------------
    $args = [
        'post_type'        => $post_type,
        'posts_per_page'   => 12,
        'paged'            => $page,
        'post_status'      => 'publish',
        'suppress_filters' => false,
    ];

    if (!empty($search)) $args['s'] = $search;



    if (!empty($_POST['research_type_order']) && intval($_POST['research_type_order']) === 1) {
        $args['meta_query'] = [
            'research_type_order_clause' => [
                'key'     => 'is_research_type_order',
                'type' => 'EXISTS',
            ],
        ];
        // ID is a final tiebreaker for posts that tie on date (e.g. bulk
        // imports sharing the same post_date to the second) - without one,
        // MySQL's row order for ties isn't guaranteed, and this query's
        // posts_per_page/LIMIT differs from adapt_render_filter_posts()'s
        // (12 vs 13), which can be enough for the optimizer to pick a
        // different plan and therefore a different tie order between the
        // two, even though the filters are identical.
        $args['orderby'] = [
            'research_type_order_clause' => 'DESC',
            'date'                       => 'DESC',
            'ID'                         => 'DESC',
        ];
    } else {
        // Sorting
        if ($sort === 'featured') {
            $args['meta_query'] = [
                'featured_clause' => [
                    'key'     => 'is_featured',
                    'compare' => 'EXISTS',
                ],
            ];
            $args['orderby'] = [
                'featured_clause' => 'DESC',
                'date'            => 'DESC',
                'ID'              => 'DESC',
            ];
        } else {
            $args['orderby'] = ['date' => 'DESC', 'ID' => 'DESC'];
        }
    }

    // -------------------------
    // Tax query
    // -------------------------
    $tax_query = [];
    $taxonomies = [
        'topic'           => $topic,
        'filter-types'    => $type,
        'trending-themes' => $trending_themes,
        'persona-mapping' => $persona,
        'sector-analysis' => $sector,
        'insights-event'  => $event,
    ];

    foreach ($taxonomies as $taxonomy => $terms) {
        if (!empty($terms)) {
            $tax_query[] = [
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $terms,
                'operator' => 'IN',
            ];
        }
    }

    // Subscription filter — admins bypass entirely (see $is_admin above).
    if (!$is_admin && !empty($allowed_subscriptions)) {
        $tax_query[] = [
            'taxonomy' => 'subscription',
            'field'    => 'term_id',
            'terms'    => $allowed_subscriptions,
            'operator' => 'IN',
        ];
    }

    if (!empty($tax_query)) $args['tax_query'] = array_merge(['relation'=>'AND'], $tax_query);
    if (!empty($date_query)) $args['date_query'] = array_merge(['relation'=>'OR'], $date_query);

    // -------------------------
    // Main query
    // -------------------------
    if (!empty($search)) {
        // Temporarily bypass Relevanssi
        $query = new WP_Query($args);
    } else {
        $query = new WP_Query($args);
    }
    // -------------------------
    // Visible terms caching
    // -------------------------
    $visible_terms = adapt_get_visible_terms($args, $taxonomies, $membershipType);

    wp_reset_postdata();

    // -------------------------
    // Render posts
    // -------------------------
    $card_filtered_topic = $filtered_topic;
    ob_start();
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $eventtype = $has_event_filter ? 'yes' : 'no';
            $filtered_topic = $card_filtered_topic;
            include locate_template('/templates/components/_article-card.php');
        }
    } else {
        ?>
        <div class="no-results">
            <h3 class="headerXSmall text-bold">No results found</h3>
            <p>Try adjusting your filters or search.</p>
        </div>
        <?php
    }
    $html = ob_get_clean();
    wp_reset_postdata();

    // -------------------------
    // Return JSON
    // -------------------------
    wp_send_json_success([
        'html'          => $html,
        'max_pages'     => $query->max_num_pages,
        'visible_terms' => $visible_terms,
        'debug' => [
            'user_id' => $current_user_id,
            'membershipType' => $membershipType,
            'active_subscriptions' => $active_subscriptions,
            'allowed_subscriptions' => $allowed_subscriptions,
            'tax_query' => $tax_query,
            'search' => $search,
        ],
    ]);
}

add_action('wp_ajax_load_filtered_posts', 'ajax_load_filtered_posts');
add_action('wp_ajax_nopriv_load_filtered_posts', 'ajax_load_filtered_posts');

// Issues a fresh 'adapt_ajax_nonce' on demand. Exists to break the
// dependency between this nonce and full-page caching: ajaxobject.nonce
// (localized into the page's own HTML via wp_create_nonce() at render
// time, see my_enqueue_scripts()) is only ever as fresh as the page's
// cache - a WP Rocket-cached page older than the nonce's own ~24h
// rolling validity window bakes in an already-expired value, and every
// AJAX handler that depends on it (ajax_load_filtered_posts() and the
// other check_ajax_referer('adapt_ajax_nonce', 'nonce') call sites in
// this file) then rejects it with wp_die(-1, 403) - regardless of how
// recently the visitor actually loaded the page. Shortening the cache
// lifespan (WP Rocket setting) only narrows this window, it can't close
// it, and a manual cache purge doesn't help anyone hitting a stale page
// outside business hours. admin-ajax.php requests are never full-page-
// cached, so a nonce fetched this way is always current no matter how
// stale the surrounding page's cache is. main.js calls this once, as
// soon as it runs on every page load, and updates ajaxobject.nonce in
// place - every AJAX call site in that file reads ajaxobject.nonce live
// at call time rather than a copied local variable, so this one refresh
// covers all of them.
function ajax_refresh_adapt_nonce() {
    wp_send_json_success( [ 'nonce' => wp_create_nonce( 'adapt_ajax_nonce' ) ] );
}
add_action( 'wp_ajax_adapt_refresh_nonce', 'ajax_refresh_adapt_nonce' );
add_action( 'wp_ajax_nopriv_adapt_refresh_nonce', 'ajax_refresh_adapt_nonce' );

// Persona and Sector Featured

function ajax_load_featured_post() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );

    $type      = sanitize_text_field($_POST['type'] ?? '');
    $term_slug = sanitize_text_field($_POST['term_slug'] ?? '');

    if (!$type || !$term_slug) {
        wp_send_json_success(['has_post' => false, 'html' => '']);
    }

    $args = [
        'post_type'      => 'post',
        'posts_per_page' => 1,
        'post_status'    => 'publish',
        'tax_query'      => ['relation' => 'AND'],
    ];

    if ($type === 'persona') {
        $args['tax_query'][] = [
            'taxonomy' => 'filter-types',
            'field'    => 'slug',
            'terms'    => 'cxo-buyer-persona-profiles',
        ];
        $args['tax_query'][] = [
            'taxonomy' => 'persona-mapping',
            'field'    => 'slug',
            'terms'    => $term_slug,
        ];
    }

    if ($type === 'sector') {
        $args['tax_query'][] = [
            'taxonomy' => 'filter-types',
            'field'    => 'slug',
            'terms'    => 'sector-outlooks',
        ];
        $args['tax_query'][] = [
            'taxonomy' => 'sector-analysis',
            'field'    => 'slug',
            'terms'    => $term_slug,
        ];
        // Optional: subscription restriction
        $args['tax_query'][] = [
            'taxonomy' => 'subscription',
            'field'    => 'slug',
            'terms'    => 'advantage',
        ];
    }

    $query = new WP_Query($args);

    ob_start();
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            if ($type === 'persona') {
                include locate_template('/templates/components/_featured-article-card.php');
            } else {
                include locate_template('/templates/components/_featured-article-card-sector.php');
            }
        }
        $html = ob_get_clean();
        wp_send_json_success(['has_post' => true, 'html' => $html]);
    } else {
        wp_send_json_success(['has_post' => false, 'html' => '']);
    }

    wp_reset_postdata();
}

add_action('wp_ajax_load_featured_post', 'ajax_load_featured_post');
add_action('wp_ajax_nopriv_load_featured_post', 'ajax_load_featured_post');


add_action('wp_ajax_load_favourite_posts', 'ajax_load_favourite_posts');
add_action('wp_ajax_nopriv_load_favourite_posts', 'ajax_load_favourite_posts');

/**
 * Shared query + render logic for the Favourites listing, used by BOTH the
 * first-paint PHP render in template-favourites.php and the AJAX handler
 * below (ajax_load_favourite_posts()), so the two can never drift into
 * showing different posts for "the same" filters. Previously the template
 * called the unrelated adapt_render_filter_posts() directly, which has no
 * concept of favourites-scoping (no post__in) and would render unfiltered,
 * site-wide posts on first load instead of the user's favourited posts.
 *
 * Deliberately mirrors ajax_load_favourite_posts()'s original query exactly:
 * no membership/subscription gating and no featured-sort meta_query, since
 * those only apply to the general filter-listing system, not favourites.
 */
function adapt_render_favourite_posts($params = []) {
    $favorites = get_user_favorites();

    // CRITICAL SAFETY CHECK
    if (empty($favorites)) {
        $GLOBALS['adapt_has_more_posts']      = false;
        $GLOBALS['adapt_favourite_max_pages'] = 0;
        return;
    }

    $defaults = [
        'page'   => 1,
        'search' => '',
        'topic'  => '',
        'type'   => '',
    ];
    $params = array_merge($defaults, $params);
    $page   = max(1, (int) $params['page']);

    $args = [
        'post_type'      => 'post',
        'post__in'       => $favorites,
        'post_status'    => 'publish',
        'posts_per_page' => 12,
        'paged'          => $page,
    ];

    if ($params['search'] !== '') {
        $args['s'] = $params['search'];
    }

    $tax_query = [];

    if ($params['topic'] !== '') {
        $tax_query[] = [
            'taxonomy' => 'topic',
            'field'    => 'slug',
            'terms'    => $params['topic'],
        ];
    }

    if ($params['type'] !== '') {
        $tax_query[] = [
            'taxonomy' => 'filter-types',
            'field'    => 'slug',
            'terms'    => $params['type'],
        ];
    }

    if ($tax_query) {
        $args['tax_query'] = array_merge(['relation' => 'AND'], $tax_query);
    }

    $query = new WP_Query($args);

    $GLOBALS['adapt_has_more_posts']      = $query->max_num_pages > $page;
    $GLOBALS['adapt_favourite_max_pages'] = $query->max_num_pages;

    while ($query->have_posts()) {
        $query->the_post();
        set_query_var('is_favourites', true);
        include locate_template('/templates/components/_article-card.php');
    }

    wp_reset_postdata();
}

function ajax_load_favourite_posts() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );

    $favorites = get_user_favorites();

    // CRITICAL SAFETY CHECK
    if (empty($favorites)) {
        wp_send_json_success([
            'html' => '',
            'max_pages' => 0
        ]);
    }

    ob_start();
    adapt_render_favourite_posts([
        'page'   => intval($_POST['page'] ?? 1),
        'search' => sanitize_text_field($_POST['search'] ?? ''),
        'topic'  => sanitize_text_field($_POST['topic'] ?? ''),
        'type'   => sanitize_text_field($_POST['type'] ?? ''),
    ]);
    $html = ob_get_clean();

    wp_send_json_success([
        'html'      => $html,
        'max_pages' => $GLOBALS['adapt_favourite_max_pages'] ?? 0,
    ]);
}

add_action('wp_ajax_load_more_resources', 'load_more_resources');
add_action('wp_ajax_nopriv_load_more_resources', 'load_more_resources');

function load_more_resources() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );

    global $post; // ← THIS is what you're missing

    $page     = isset($_POST['page']) ? intval($_POST['page']) : 1;
    $per_page = isset($_POST['per_page']) ? intval($_POST['per_page']) : 6;
    $per_page = max( 1, min( 48, $per_page ) ); // public endpoint: keep page size bounded
    $parent_post_id  = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;

    if (!$parent_post_id) {
        wp_die();
    }

    $resources_array = [];

    if ( have_rows('resources', $parent_post_id) ) :
        while ( have_rows('resources', $parent_post_id) ) : the_row();
            $resource_post_id = get_sub_field('resource');
            if ( $resource_post_id ) {
                $featured = get_field('featured', $resource_post_id);
                $resources_array[] = [
                    'id'       => $resource_post_id,
                    'featured' => $featured ? 1 : 0,
                ];
            }
        endwhile;
    endif;

    usort($resources_array, function($a, $b){
        return $b['featured'] - $a['featured'];
    });

    $offset = $per_page * ($page - 1);
    $resources_page = array_slice($resources_array, $offset, $per_page);

    if (!empty($resources_page)) {

        foreach ($resources_page as $resource) {

            $post = get_post($resource['id']); // overwrite global $post
            setup_postdata($post);

            $post_slug = get_post_field('post_name', $post->ID);
            $extra_classes = 'one-half';

            include locate_template('/templates/components/_article-card.php');
        }

        wp_reset_postdata();
    }

    wp_die();
}


// Sync "featured" taxonomy → is_featured meta (for sorting)
add_action('set_object_terms', function($post_id, $terms, $tt_ids, $taxonomy) {

    if ($taxonomy !== 'featured-post') {
        return;
    }

    $term_slugs = [];

    foreach ($terms as $term) {
        if (is_string($term)) {
            $term_slugs[] = $term;
        } else {
            $t = get_term($term, $taxonomy);
            if ($t && !is_wp_error($t)) {
                $term_slugs[] = $t->slug;
            }
        }
    }

    update_post_meta(
        $post_id,
        'is_featured',
        in_array('featured', $term_slugs, true) ? 1 : 0
    );

    update_post_meta(
        $post_id,
        'is_research_type_order',
        in_array('research-type-order', $term_slugs, true) ? 1 : 0
    );

}, 10, 4);

add_action('wp_ajax_load_past_sessions_unique', 'load_past_sessions_unique');
add_action('wp_ajax_nopriv_load_past_sessions_unique', 'load_past_sessions_unique');

function load_past_sessions_unique() {
    check_ajax_referer( 'adapt_ajax_nonce', 'nonce' );
    $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
    $posts_per_page = isset($_POST['perpage']) ? intval($_POST['perpage']) : 18;
    $posts_per_page = max( 1, min( 48, $posts_per_page ) ); // public endpoint: keep page size bounded
    $soft_limit = $posts_per_page * 5; // fetch extra to guarantee 18 visible posts
    $today = wp_date('Ymd');

    $args = [
        'post_type'      => 'post',
        'posts_per_page' => $soft_limit,
        'offset'         => $offset,
        'meta_key'       => 'replay_event_date',
        'orderby'        => 'meta_value_num',
        'order'          => 'DESC',
        'post_status'      => 'publish',
        'tax_query'      => [
            [
                'taxonomy' => 'filter-types',
                'field'    => 'slug',
                'terms'    => 'analyst-market-briefings',
            ],
        ],
        'meta_query' => [
            [
                'key'     => 'replay_event_date',
                'compare' => '<=',
                'value'   => $today,
            ],
        ],
        // Companion AJAX handler for template-registration.php's "Load More" -
        // pagination here is driven by the manual $offset/$shown count passed
        // in via POST, not by WP_Query's own found_posts/max_num_pages, so
        // skip the SQL_CALC_FOUND_ROWS + extra COUNT(*) query WP_Query runs
        // by default.
        'no_found_rows' => true,
    ];

    $query = new WP_Query($args);
    $shown = 0;
    $html = '';

    if ($query->have_posts()) :
        while ($query->have_posts()) : $query->the_post();

            $can_access = true;
            if (function_exists('mepr_is_content_protected') && mepr_is_content_protected(get_the_ID())) {
                $can_access = mepr_current_user_can_access_post(get_the_ID());
            }

            if ($can_access) :
                $shown++;
                $extra_classes = 'one-third';
                $eventtype = 'yes';
                ob_start();
                include locate_template('/templates/components/_article-card.php');
                $html .= ob_get_clean();
            endif;

            if ($shown >= $posts_per_page) break;

        endwhile;
    endif;

    wp_reset_postdata();

    echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-rendered markup captured via ob_start()/ob_get_clean() from the local _article-card.php template, whose own dynamic values are already escaped at output; not user-controllable input, and wp_kses_post() would strip the card's structural markup.
    wp_die();
}

// adapt_get_visible_terms()'s own cache-invalidation hooks
// (adapt_invalidate_visible_terms_cache()) now live right next to that
// function above, not here.
add_action('mepr-event-transaction-completed', function() {
    delete_transient('membership_ids');
});

/**
 * Cache the result of a get_posts() "candidate pool" query in a short-lived
 * transient, keyed by the query args themselves.
 *
 * Built for the related-article/carousel components (templates/components/
 * _related-articles-taxonomies.php and _related-articles-taxonomies-locked.php)
 * that pull a pool of up to 20 posts by taxonomy/post_type ordered by date,
 * then shuffle a small slice of that pool per-request for a randomized
 * carousel. This pool query runs on every load of a single-post or topic-
 * archive page - pages MemberPress's own membership-gating logic keeps out
 * of WP Rocket's full-page cache entirely (confirmed live: these pages come
 * back with cache-control: no-store, private, while the homepage - not
 * membership-gated the same way - is served from cache) - so unlike most of
 * this theme's other queries, this one pays its full DB cost on every
 * single visit from every visitor.
 *
 * The candidate pool itself doesn't depend on the viewing user though - only
 * the locked-vs-unlocked render decision made later, per-post, in the
 * template's own current_user_can('mepr_auth') check does - so the pool is
 * safe to share across every visitor regardless of membership. shuffle()
 * still runs fresh on every request against the cached pool (a small
 * in-memory array, not a query), so visitors still see genuine per-request
 * variety in which posts surface; only the expensive tax_query JOIN itself
 * is cached.
 */
function adapt_cached_post_pool( $args, $ttl = 10 * MINUTE_IN_SECONDS ) {
    $cache_key = 'adapt_pool_' . md5( wp_json_encode( [ $args, adapt_cache_bust_version() ] ) );

    $pool = get_transient( $cache_key );
    if ( false !== $pool ) {
        return $pool;
    }

    $pool = get_posts( $args );
    set_transient( $cache_key, $pool, $ttl );

    return $pool;
}

/**
 * Invalidate every adapt_pool_* transient when posts or terms change - same
 * pattern as invalidate_visible_terms_cache() above, since get_posts() args
 * vary per ACF block instance and there's no single predictable cache key
 * to delete_transient() directly.
 */
function adapt_invalidate_pool_cache() {
    // Primary invalidation: see adapt_invalidate_visible_terms_cache() above
    // - bumping the shared cache-bust version orphans every adapt_pool_*
    // key immediately, with no dependency on wp_cache_flush_group() support.
    adapt_bump_cache_bust_version();

    // Defense-in-depth, same mechanisms as before.
    // See adapt_invalidate_visible_terms_cache() above for why this flush is
    // needed: set_transient() stores in the 'transient' object-cache group
    // when a persistent cache is active, bypassing wp_options entirely.
    // wp_cache_flush_group( 'transient' ) used to run here. With Redis it
    // scans the whole shared Redis keyspace in one blocking script (about
    // 1.15 s each, twice per save), which froze Redis for all three sites
    // and showed visitors 'Error establishing a Redis connection'. The
    // cache-bust version bump above already makes every old key unreachable.

    global $wpdb;

    $transients = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( '_transient_adapt_pool_' ) . '%'
        )
    );

    if ( $transients ) {
        foreach ( $transients as $transient ) {
            delete_transient( str_replace( '_transient_', '', $transient ) );
        }
    }
}
add_action( 'save_post', 'adapt_invalidate_pool_cache' );
add_action( 'created_term', 'adapt_invalidate_pool_cache' );
add_action( 'edited_term', 'adapt_invalidate_pool_cache' );
add_action( 'delete_term', 'adapt_invalidate_pool_cache' );

/**
 * Gated download handler.
 *
 * Reports linked from the "download" ACF repeater used to be served as a
 * plain static wp-content/uploads URL - the membership check only ran once,
 * to decide whether to print the <a href> button at all, never again when
 * that URL was actually requested. Anyone who obtained the link (a member
 * sharing it, a search engine indexing it, etc.) could download the file
 * forever afterwards with no membership check at all.
 *
 * This handler re-runs the exact same current_user_can('mepr-active', ...)
 * check the template already uses, against the specific post being
 * requested, and only then streams the file from disk. The real files now
 * live in wp-content/uploads/protected-reports/, which has its own
 * .htaccess denying direct web access - so the only way to reach them is
 * through this gate.
 */
/**
 * Resolve a stored ACF "download URL" (download_link / share / dataset_share)
 * to a local filesystem path, without depending on an exact string match
 * against wp_get_upload_dir()['baseurl'].
 *
 * Historically this did str_replace($upload_dir['baseurl'], '', $file_url),
 * which silently fails (and does nothing - no error, no log) whenever the
 * stored URL's scheme or host doesn't exactly match the current site's
 * uploads baseurl. That happens for legitimate reasons on this site: the
 * "Site Address" setting has changed between http/https over time, and
 * some posts were synced into staging directly from production's database
 * (bypassing normal WP save hooks) and still carry the literal
 * research.adapt.com.au production domain in their stored URL.
 *
 * Instead, this ignores scheme and host entirely and looks for the
 * '/wp-content/uploads' marker in the URL's path, so it resolves correctly
 * regardless of which domain/scheme the URL happens to use, as long as the
 * relative path under uploads is correct for THIS server.
 *
 * 2026-12-02: also rawurldecode()s the relative path before treating it as
 * a filesystem path. wp_parse_url()'s 'path' component is the raw,
 * still-percent-encoded URL path - a filename containing a space, an
 * en-dash, or any other character WordPress's uploader percent-encodes in
 * the stored URL (e.g. "Report%20%E2%80%93%20Q3.pdf") would otherwise
 * never match the real on-disk filename, so file_exists() would silently
 * report false even though the file is genuinely there. Flagged as a
 * known gap in the Nov 23 gated-download security remediation; this is
 * the fix for it.
 */
function adapt_resolve_upload_path_from_url( $file_url, $upload_dir ) {
	$parsed = wp_parse_url( $file_url );
	$path   = isset( $parsed['path'] ) ? $parsed['path'] : $file_url;

	$marker = '/wp-content/uploads';
	$pos    = strpos( $path, $marker );
	if ( false === $pos ) {
		return false;
	}

	$relative = rawurldecode( substr( $path, $pos + strlen( $marker ) ) );
	return $upload_dir['basedir'] . $relative;
}

add_action( 'init', 'adapt_gated_download_handler' );
function adapt_gated_download_handler() {
    if ( ! isset( $_GET['adapt_download'] ) ) {
        return;
    }

    $post_id = absint( $_GET['adapt_download'] );
    if ( ! $post_id || get_post_status( $post_id ) !== 'publish' ) {
        status_header( 404 );
        exit;
    }

    if ( ! is_user_logged_in() ) {
        // Previously wp_die()'d into a standalone fallback page here. Now
        // we deliberately do nothing and return: with no exit, WordPress
        // carries on past init exactly as if ?adapt_download= wasn't in
        // the URL at all, so the actual post page renders normally.
        // adapt_enqueue_download_modal()'s showImmediately flag detects
        // this same situation (gated download + logged out) and pops the
        // "Please login..." modal over that rendered page automatically.
        return;
    }

    $file_path = false;

    // Path 1: 'download_link' repeater (plain text URL field), used by
    // single-post.php / _single-post-article-body.php. Gated by the
    // specific membership list in the 'membership_ids_for_download'
    // option - this is the narrower, per-post access list.
    if ( have_rows( 'download_link', $post_id ) ) {
        $members = '';
        $counter = 0;
        if ( have_rows( 'membership_ids_for_download', 'option' ) ) {
            while ( have_rows( 'membership_ids_for_download', 'option' ) ) {
                the_row();
                $members .= ( $counter === 0 ? '' : ',' ) . get_sub_field( 'membership_id' );
                $counter++;
            }
        }

        if ( current_user_can( 'administrator' ) || current_user_can( 'mepr-active', 'memberships:' . $members ) ) {
            if ( have_rows( 'download_link', $post_id ) ) {
                the_row();
                $file_url = get_sub_field( 'download_url', $post_id );
                if ( $file_url ) {
                    $upload_dir = wp_get_upload_dir();
                    $candidate  = adapt_resolve_upload_path_from_url( $file_url, $upload_dir );
                    if ( file_exists( $candidate ) ) {
                        $file_path = $candidate;
                    }
                }
            }
        }
    }

    // Path 2 / Path 3: 'slide_preview_module' (most posts) and
    // 'preview_module' (data-insights / market-narratives / persona-profiles
    // taxonomy) repeaters' 'download' file field (ACF attachment). Both are
    // rendered by the SAME shared template (_slide-preview.php, also
    // _article-title.php / _video-preview.php / _single-research-text-header-block.php
    // for slide_preview_module), gated on current_user_can('memberpress_authorized')
    // alone, EXCEPT for sector-outlooks / cxo-buyer-persona-profiles posts
    // flagged as advantageType, where only advantagePlus members (or admins)
    // get a real link - everyone else sees a "Request Access" placeholder
    // with no file at all. advantagePlus is standardized here on the wider
    // product list (49140, 9811, 41272) used by _slide-preview.php /
    // single-post.php, not the narrower 49140-only list that
    // _article-title.php / _video-preview.php used before being aligned to it.
    //
    // _slide-preview.php also has an $allowMarketNarratives flag that used to
    // let anonymous users through for Data & Insights content - that bypass
    // was a bug (contradicts "everything requires login + membership") and
    // has been removed from the template, so it is intentionally NOT
    // replicated here either.
    if ( ! $file_path ) {
        $current_user_obj = wp_get_current_user();
        $mepr_member       = new MeprUser( $current_user_obj->ID );
        $active_subs       = $mepr_member->active_product_subscriptions( 'ids' );

        $advantage_type_ok = current_user_can( 'mepr-active' ) && (
            in_array( 49140, $active_subs ) ||
            in_array( 3829, $active_subs ) ||
            in_array( 36884, $active_subs ) ||
            in_array( 41272, $active_subs )
        );
        $advantage_plus_ok = current_user_can( 'administrator' ) || ( current_user_can( 'mepr-active' ) && (
            in_array( 49140, $active_subs ) ||
            in_array( 9811, $active_subs ) ||
            in_array( 41272, $active_subs )
        ) );
        $is_gated_sector_post = has_term( [ 'sector-outlooks', 'cxo-buyer-persona-profiles' ], 'filter-types', $post_id ) && $advantage_type_ok;
        $preview_authorized = current_user_can( 'administrator' ) || ( current_user_can( 'memberpress_authorized' ) && ( ! $is_gated_sector_post || $advantage_plus_ok ) );

        if ( $preview_authorized ) {
            foreach ( [ 'slide_preview_module', 'preview_module' ] as $repeater_name ) {
                if ( $file_path || ! have_rows( $repeater_name, $post_id ) ) {
                    continue;
                }
                the_row();
                $download = get_sub_field( 'download', $post_id );
                if ( $download && ! empty( $download['ID'] ) ) {
                    $candidate = get_attached_file( $download['ID'] );
                    if ( $candidate && file_exists( $candidate ) ) {
                        $file_path = $candidate;
                    }
                }
            }
        }
    }

    if ( ! $file_path ) {
        // Logged in, but no authorized path matched - same change as the
        // logged-out branch above: let the real post page render normally
        // instead of a standalone fallback, and let
        // adapt_enqueue_download_modal()'s showImmediately flag (which
        // re-checks authorization itself via adapt_user_can_download_quick())
        // pop the "You do not have access..." modal over it.
        return;
    }

    header( 'Content-Type: application/octet-stream' );
    header( 'Content-Disposition: attachment; filename="' . basename( $file_path ) . '"' );
    header( 'Content-Length: ' . filesize( $file_path ) );
    header( 'X-Content-Type-Options: nosniff' );
    readfile( $file_path );
    exit;
}

/**
 * Lightweight access check for the gated-download buttons, used by the
 * in-page "you don't have access" popup (adapt_enqueue_download_modal()
 * below) so clicking an unauthorized download link shows a message on the
 * current page instead of popping a blank new tab open to the real
 * handler's wp_die() page.
 *
 * This is a READ-ONLY mirror of the two authorization paths in
 * adapt_gated_download_handler() above - it deliberately does not call
 * into or modify that function (the actual, tested, security-enforcing
 * code path) to avoid any risk of regressing it. If either path's gating
 * logic changes there, mirror the change here too.
 *
 * Unlike the real handler, this does not resolve or check for the actual
 * file on disk - it only answers whether this user's membership is one
 * that this post's download fields would authorize, which is enough for
 * the popup. The real handler still re-verifies everything from scratch
 * (including that a file actually exists) the moment the now-authorized
 * link is actually opened.
 */
function adapt_user_can_download_quick( $post_id ) {
    if ( ! is_user_logged_in() || ! $post_id || get_post_status( $post_id ) !== 'publish' ) {
        return false;
    }

    $is_admin = current_user_can( 'administrator' );

    // Path 1: 'download_link' repeater - narrow, per-post membership list.
    if ( have_rows( 'download_link', $post_id ) ) {
        $members = '';
        $counter = 0;
        if ( have_rows( 'membership_ids_for_download', 'option' ) ) {
            while ( have_rows( 'membership_ids_for_download', 'option' ) ) {
                the_row();
                $members .= ( $counter === 0 ? '' : ',' ) . get_sub_field( 'membership_id' );
                $counter++;
            }
        }
        if ( $is_admin || current_user_can( 'mepr-active', 'memberships:' . $members ) ) {
            return true;
        }
    }

    // Path 2/3: 'slide_preview_module' / 'preview_module'.
    if ( have_rows( 'slide_preview_module', $post_id ) || have_rows( 'preview_module', $post_id ) ) {
        $current_user_obj = wp_get_current_user();
        $mepr_member       = new MeprUser( $current_user_obj->ID );
        $active_subs       = $mepr_member->active_product_subscriptions( 'ids' );

        $advantage_type_ok = current_user_can( 'mepr-active' ) && (
            in_array( 49140, $active_subs ) ||
            in_array( 3829, $active_subs ) ||
            in_array( 36884, $active_subs ) ||
            in_array( 41272, $active_subs )
        );
        $advantage_plus_ok = $is_admin || ( current_user_can( 'mepr-active' ) && (
            in_array( 49140, $active_subs ) ||
            in_array( 9811, $active_subs ) ||
            in_array( 41272, $active_subs )
        ) );
        $is_gated_sector_post = has_term( [ 'sector-outlooks', 'cxo-buyer-persona-profiles' ], 'filter-types', $post_id ) && $advantage_type_ok;

        if ( $is_admin || ( current_user_can( 'memberpress_authorized' ) && ( ! $is_gated_sector_post || $advantage_plus_ok ) ) ) {
            return true;
        }
    }

    return false;
}

/**
 * AJAX endpoint backing the download-access popup: answers whether the
 * current user is authorized for a given post's gated download, without
 * serving the file itself. See adapt_user_can_download_quick() above.
 */
add_action( 'wp_ajax_adapt_check_download', 'adapt_check_download_access' );
add_action( 'wp_ajax_nopriv_adapt_check_download', 'adapt_check_download_access' );
function adapt_check_download_access() {
    check_ajax_referer( 'adapt_check_download', 'nonce' );

    $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

    wp_send_json_success( [
        'allowed'  => $post_id ? adapt_user_can_download_quick( $post_id ) : false,
        'loggedIn' => is_user_logged_in(),
    ] );
}

/**
 * Show an in-page popup instead of a blank new tab when a visitor clicks a
 * gated-download button they are not authorized for. Every download button
 * across the theme (single-post.php, _article-title.php, _slide-preview.php,
 * _video-preview.php, _single-research-text-header-block.php,
 * _single-post-article-body.php) already shares the same
 * ?adapt_download=<post_id> href with target="_blank" - rather than editing
 * each template, this registers one click-delegated script that intercepts
 * any a[href*="adapt_download="] click, asks adapt_check_download_access()
 * first, and either lets the real download proceed (opens the href in a new
 * tab, same as before) or shows a themed popup on the current page instead.
 *
 * This never changes what is or is not authorized -
 * adapt_gated_download_handler() remains the real, final check every time a
 * file is actually requested; this script only decides whether to show that
 * result as an in-page popup or let the original new-tab flow happen.
 */
add_action( 'wp_enqueue_scripts', 'adapt_enqueue_download_modal' );
function adapt_enqueue_download_modal() {
    if ( is_admin() ) {
        return;
    }

    wp_register_script( 'adapt-download-modal', '', [], null, true );
    wp_enqueue_script( 'adapt-download-modal' );

    // adapt_gated_download_handler() no longer wp_die()s an unauthorized
    // ?adapt_download= request - it lets this same page render normally
    // instead (see its two early returns). So the popup only needs to show
    // up front, without a click, when the visitor actually arrived
    // carrying ?adapt_download= for this post and isn't authorized -
    // whether that's a logged-out visitor (who is never shown a real
    // download link to click in the first place) or a logged-in visitor on
    // the wrong membership plan (e.g. a link shared by someone who IS
    // authorized). Browsing the page normally, with no query string,
    // leaves the usual click-to-check flow further down as the only
    // trigger.
    $gated_post_id            = is_singular() ? get_queried_object_id() : 0;
    $requested_download_id    = isset( $_GET['adapt_download'] ) ? absint( $_GET['adapt_download'] ) : 0;
    $download_requested_here  = $gated_post_id && $requested_download_id === $gated_post_id;
    $show_immediately         = $download_requested_here && ! adapt_user_can_download_quick( $gated_post_id );

    wp_localize_script( 'adapt-download-modal', 'adaptDownloadModal', [
        'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
        'nonce'           => wp_create_nonce( 'adapt_check_download' ),
        'loginUrl'        => wp_login_url(),
        'homeUrl'         => home_url( '/' ),
        'logoUrl'         => get_field( 'logo', 'option' ) ?: '',
        'showImmediately' => $show_immediately,
        'deniedImmediately' => ( $show_immediately && is_user_logged_in() ),
    ] );

    $js = <<<'JS'
(function () {
    var cfg = window.adaptDownloadModal;
    if ( ! cfg ) { return; }

    function getPostId( href ) {
        var match = href.match( /[?&]adapt_download=(\d+)/ );
        return match ? match[1] : null;
    }

    function ensureStyles() {
        if ( document.getElementById( 'adapt-download-modal-styles' ) ) { return; }
        var style = document.createElement( 'style' );
        style.id = 'adapt-download-modal-styles';
        style.textContent =
            '.adapt-dl-modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,0.6);display:flex;align-items:center;justify-content:center;z-index:999999;font-family:sans-serif;}' +
            '.adapt-dl-modal-card{background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 10px 40px rgba(0,0,0,0.3);max-width:380px;width:90%;position:relative;}' +
            '.adapt-dl-modal-logo{background:#000;padding:16px 0;text-align:center;}' +
            '.adapt-dl-modal-logo img{max-height:32px;width:auto;}' +
            '.adapt-dl-modal-body{padding:40px 36px 44px;text-align:center;box-sizing:border-box;}' +
            '.adapt-dl-modal-body p{font-size:14px;color:#333;line-height:1.5;margin:0 0 28px;}' +
            '.adapt-dl-modal-body a.stdBtn{float:none;display:inline-block;width:100%;box-sizing:border-box;}' +
            '.adapt-dl-modal-close{position:absolute;top:10px;right:14px;background:none;border:none;font-size:24px;line-height:1;color:#999;cursor:pointer;padding:4px;}';
        document.head.appendChild( style );
    }

    function showModal( message, buttonText, buttonHref ) {
        ensureStyles();
        var overlay = document.createElement( 'div' );
        overlay.className = 'adapt-dl-modal-overlay';
        overlay.innerHTML =
            '<div class="adapt-dl-modal-card">' +
                ( cfg.logoUrl ? '<div class="adapt-dl-modal-logo"><img src="' + cfg.logoUrl + '" alt="ADAPT"></div>' : '' ) +
                '<button type="button" class="adapt-dl-modal-close" aria-label="Close">&times;</button>' +
                '<div class="adapt-dl-modal-body">' +
                    '<p></p>' +
                    '<a class="stdBtn red"></a>' +
                '</div>' +
            '</div>';
        overlay.querySelector( 'p' ).textContent = message;
        var link = overlay.querySelector( 'a.stdBtn' );
        link.href = buttonHref;
        link.textContent = buttonText;

        function close() { overlay.remove(); document.removeEventListener( 'keydown', onKey ); }
        function onKey( e ) { if ( e.key === 'Escape' ) { close(); } }

        overlay.addEventListener( 'click', function ( e ) {
            if ( e.target === overlay || e.target.classList.contains( 'adapt-dl-modal-close' ) ) {
                close();
            }
        } );
        document.addEventListener( 'keydown', onKey );
        document.body.appendChild( overlay );
    }

    function showLoginModal() {
        var redirectTo = cfg.loginUrl + ( cfg.loginUrl.indexOf( '?' ) > -1 ? '&' : '?' ) + 'redirect_to=' + encodeURIComponent( window.location.href );
        showModal( 'Please login to gain access to this content.', 'Log In', redirectTo );
    }

    function showDeniedModal() {
        showModal( 'You do not have access to this download.', 'Return to Homepage', cfg.homeUrl );
    }

    document.addEventListener( 'click', function ( e ) {
        var link = e.target.closest ? e.target.closest( 'a[href*="adapt_download="]' ) : null;
        if ( ! link || link.dataset.adaptChecking === '1' ) { return; }

        var postId = getPostId( link.href );
        if ( ! postId ) { return; }

        e.preventDefault();
        link.dataset.adaptChecking = '1';

        var xhr = new XMLHttpRequest();
        xhr.open( 'POST', cfg.ajaxUrl, true );
        xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
        xhr.onload = function () {
            link.dataset.adaptChecking = '0';
            var data = null;
            try { data = JSON.parse( xhr.responseText ); } catch ( err ) {}

            if ( data && data.success && data.data && data.data.allowed ) {
                window.open( link.href, '_blank' );
                return;
            }

            if ( data && data.success && data.data && ! data.data.loggedIn ) {
                showLoginModal();
            } else {
                showDeniedModal();
            }
        };
        xhr.onerror = function () {
            link.dataset.adaptChecking = '0';
            window.open( link.href, '_blank' );
        };
        xhr.send( 'action=adapt_check_download&post_id=' + encodeURIComponent( postId ) + '&nonce=' + encodeURIComponent( cfg.nonce ) );
    } );

    // Either a logged-out visitor on a gated post (who is never shown a
    // real download link to click at all), or a logged-in visitor on the
    // wrong membership plan who arrived carrying ?adapt_download= in the
    // URL (e.g. a link shared by someone who IS authorized) - in both
    // cases the real handler now lets this page render normally instead
    // of its own standalone fallback, so show the matching popup
    // immediately here instead of waiting for a click that may never
    // come. See showImmediately / deniedImmediately in
    // adapt_enqueue_download_modal().
    if ( cfg.showImmediately ) {
        var showImmediateModal = cfg.deniedImmediately ? showDeniedModal : showLoginModal;
        if ( document.readyState === 'loading' ) {
            document.addEventListener( 'DOMContentLoaded', showImmediateModal );
        } else {
            showImmediateModal();
        }
    }
})();
JS;

    wp_add_inline_script( 'adapt-download-modal', $js );
}

/**
 * Keep report downloads out of the public uploads tree automatically.
 *
 * Some report files are intentionally public, so we can't blanket-deny every
 * document in uploads/ - instead, whenever a post is saved, relocate any file
 * attached through the two gated-download fields (download_link's plain URL,
 * or slide_preview_module's ACF file field) into uploads/protected-reports/,
 * which is denied direct HTTP access by .htaccess. adapt_gated_download_handler()
 * is the only thing that can still read it (after its own membership check).
 *
 * Also used directly (not just as a save hook) to do a one-time pass over
 * every existing post that already has one of these fields set, so this one
 * function is the single code path for both the ongoing and the one-off fix.
 */
add_action( 'acf/save_post', 'adapt_relocate_gated_downloads', 20 );
function adapt_relocate_gated_downloads( $post_id ) {
    if ( ! is_numeric( $post_id ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
        return;
    }

    $upload_dir    = wp_get_upload_dir();
    $protected_dir = $upload_dir['basedir'] . '/protected-reports';
    $protected_url = $upload_dir['baseurl'] . '/protected-reports';

    if ( ! file_exists( $protected_dir ) ) {
        wp_mkdir_p( $protected_dir );
    }

    // Path 1: 'download_link' repeater's plain text URL field.
    if ( have_rows( 'download_link', $post_id ) ) {
        $row_index = 0;
        while ( have_rows( 'download_link', $post_id ) ) {
            the_row();
            $file_url = get_sub_field( 'download_url', $post_id );

            if ( $file_url && strpos( $file_url, '/protected-reports/' ) === false ) {
                $src = adapt_resolve_upload_path_from_url( $file_url, $upload_dir );

                if ( $src ) {
                    $basename = basename( $src );

                    if ( file_exists( $src ) ) {
                        $dest = $protected_dir . '/' . $basename;
                        if ( file_exists( $dest ) && realpath( $dest ) !== realpath( $src ) ) {
                            $dest = $protected_dir . '/' . $post_id . '_' . $basename;
                        }

                        if ( @rename( $src, $dest ) ) {
                            update_post_meta( $post_id, 'download_link_' . $row_index . '_download_url', $protected_url . '/' . basename( $dest ) );
                        } else {
                            error_log( "adapt_relocate_gated_downloads: failed to move {$src} to {$dest} for post {$post_id}" );
                        }
                    } elseif ( file_exists( $protected_dir . '/' . $basename ) ) {
                        // Source is already gone - most likely this same physical
                        // file was already relocated via a different field on this
                        // (or another) post that happens to point at it too (e.g.
                        // download_link and share referencing the identical upload).
                        // Nothing left to move; just repoint this field's stale URL.
                        update_post_meta( $post_id, 'download_link_' . $row_index . '_download_url', $protected_url . '/' . $basename );
                    }
                }
            }
            $row_index++;
        }
    }

    // Path 2 / Path 3: 'slide_preview_module' and 'preview_module' repeaters'
    // 'download' file field (ACF attachment) - same sub-field name, two
    // different parent repeaters depending on content/taxonomy.
    foreach ( [ 'slide_preview_module', 'preview_module' ] as $repeater_name ) {
        if ( ! have_rows( $repeater_name, $post_id ) ) {
            continue;
        }
        while ( have_rows( $repeater_name, $post_id ) ) {
            the_row();
            $download = get_sub_field( 'download', $post_id );

            if ( $download && ! empty( $download['ID'] ) ) {
                $attachment_id = $download['ID'];
                $src           = get_attached_file( $attachment_id );

                if ( $src && strpos( $src, '/protected-reports/' ) === false ) {
                    $basename = basename( $src );

                    if ( file_exists( $src ) ) {
                        $dest = $protected_dir . '/' . $basename;
                        if ( file_exists( $dest ) && realpath( $dest ) !== realpath( $src ) ) {
                            $dest = $protected_dir . '/' . $attachment_id . '_' . $basename;
                        }

                        if ( @rename( $src, $dest ) ) {
                            update_attached_file( $attachment_id, $dest );
                        } else {
                            error_log( "adapt_relocate_gated_downloads: failed to move {$src} to {$dest} for attachment {$attachment_id} (post {$post_id})" );
                        }
                    } elseif ( file_exists( $protected_dir . '/' . $basename ) ) {
                        // Source is already gone. Most likely this physical file is
                        // shared by more than one attachment ID (a duplicate media
                        // library entry, common in this site's import history) and
                        // another attachment's relocation already moved it and
                        // updated ITS OWN _wp_attached_file - this attachment's meta
                        // was simply never touched. Nothing left to move; just point
                        // this attachment's own record at where the file actually is.
                        update_attached_file( $attachment_id, $protected_dir . '/' . $basename );
                    }
                }
            }
        }
    }

    // Path 4 / Path 5: 'share' and 'dataset_share' repeaters' 'share_download_url'
    // plain text URL field. Nothing currently renders these as a clickable link
    // on the frontend (verified: no theme template echoes this field), but the
    // raw file they point at is just as publicly fetchable as download_link's
    // was, so it gets the same relocation treatment regardless of whether a UI
    // exists for it yet.
    foreach ( [ 'share', 'dataset_share' ] as $repeater_name ) {
        if ( ! have_rows( $repeater_name, $post_id ) ) {
            continue;
        }
        $row_index = 0;
        while ( have_rows( $repeater_name, $post_id ) ) {
            the_row();
            $file_url = get_sub_field( 'share_download_url', $post_id );

            if ( $file_url && strpos( $file_url, '/protected-reports/' ) === false ) {
                $src = adapt_resolve_upload_path_from_url( $file_url, $upload_dir );

                if ( $src ) {
                    $basename = basename( $src );

                    if ( file_exists( $src ) ) {
                        $dest = $protected_dir . '/' . $basename;
                        if ( file_exists( $dest ) && realpath( $dest ) !== realpath( $src ) ) {
                            $dest = $protected_dir . '/' . $post_id . '_' . $basename;
                        }

                        if ( @rename( $src, $dest ) ) {
                            update_post_meta( $post_id, $repeater_name . '_' . $row_index . '_share_download_url', $protected_url . '/' . basename( $dest ) );
                        } else {
                            error_log( "adapt_relocate_gated_downloads: failed to move {$src} to {$dest} for post {$post_id} ({$repeater_name})" );
                        }
                    } elseif ( file_exists( $protected_dir . '/' . $basename ) ) {
                        // Same situation as the download_link path above: this file
                        // was already relocated via a different field (often the
                        // same post's own download_link pointing at the identical
                        // upload). Just repoint this field's stale URL.
                        update_post_meta( $post_id, $repeater_name . '_' . $row_index . '_share_download_url', $protected_url . '/' . $basename );
                    }
                }
            }
            $row_index++;
        }
    }

    // Safety-net sweep, reading wp_postmeta directly instead of going
    // through ACF's repeater API at all.
    //
    // The Nov 23 security remediation found two separate ways the five
    // ACF-based paths above can see nothing for a field that genuinely
    // has a value in the database: a repeater's field group recreated
    // with a new key, orphaning old stored meta under the previous key
    // (confirmed root cause - have_rows()/get_field_object() silently
    // return false for it, no error, nothing visibly wrong); and a
    // second, never-fully-root-caused failure where even a currently
    // valid field key was missed specifically when this function was
    // run across many posts in a single request (a one-off backfill).
    // Both were worked around at the time with a throwaway script that
    // read wp_postmeta directly and bypassed ACF entirely - which is
    // exactly what let it succeed where the ACF-based paths above did
    // not. This makes that same bypass a permanent part of this
    // function, not just a one-time fix: any future recurrence of
    // either problem now self-heals the next time the post is saved,
    // instead of silently leaving a file exposed again until someone
    // notices and reruns a manual script by hand.
    global $wpdb;
    $raw_meta = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s )",
            $post_id,
            '%' . $wpdb->esc_like( 'download_url' ),
            '%' . $wpdb->esc_like( 'share_download_url' )
        )
    );
    foreach ( $raw_meta as $meta_row ) {
        $file_url = $meta_row->meta_value;
        if ( ! is_string( $file_url ) || 0 !== strpos( $file_url, 'http' ) ) {
            continue; // not a plain public URL - empty, serialized, or some other shape.
        }
        if ( strpos( $file_url, '/protected-reports/' ) !== false ) {
            continue; // already relocated.
        }

        $src = adapt_resolve_upload_path_from_url( $file_url, $upload_dir );
        if ( ! $src || ! file_exists( $src ) ) {
            continue; // not an uploads URL, or the file is already gone/moved.
        }

        $basename = basename( $src );
        $dest     = $protected_dir . '/' . $basename;
        if ( file_exists( $dest ) && realpath( $dest ) !== realpath( $src ) ) {
            $dest = $protected_dir . '/' . $post_id . '_' . $basename;
        }

        if ( @rename( $src, $dest ) ) {
            update_post_meta( $post_id, $meta_row->meta_key, $protected_url . '/' . basename( $dest ) );
        } else {
            error_log( "adapt_relocate_gated_downloads: safety-net sweep failed to move {$src} to {$dest} for post {$post_id} (meta key {$meta_row->meta_key})" );
        }
    }
}

/**
 * Signed, time-limited "preview token" system for gated report files.
 *
 * Problem this solves: third-party viewers (Microsoft's Office Online Viewer
 * at view.officeapps.live.com, and similar) fetch the document URL from
 * THEIR OWN servers, never from the visitor's browser - so they can never
 * carry the visitor's WordPress login cookie, and adapt_gated_download_handler()
 * above (which requires is_user_logged_in()) can never authorize them no
 * matter what URL or parameters are used.
 *
 * Instead: the authorized visitor's OWN browser (which does have their real
 * session) calls adapt_mint_preview_token() first, which re-runs the exact
 * same membership check as adapt_user_can_download_quick() and, if
 * authorized, returns a short-lived signed URL. That URL is what gets handed
 * to the external viewer - the signature (verified in
 * adapt_gated_preview_handler() below) is the credential at that point, not
 * a cookie, and it expires in 10 minutes and is scoped to one post only.
 *
 * This deliberately mirrors (does not refactor/touch) the existing,
 * already-tested adapt_gated_download_handler() / adapt_user_can_download_quick()
 * above, same convention as that function's own doc comment explains -
 * avoids any risk of regressing the real download gate while adding this.
 */

/**
 * Reverse lookup: given a gated file's path/URL/filename, find the post_id
 * whose download_link / slide_preview_module / preview_module field
 * actually serves it. Needed because the widget only has the file's URL
 * (from the CustomGPT citation), not the post_id.
 *
 * Scoped to the same two fields adapt_gated_download_handler() actually
 * serves from (Path 1 and Path 2/3) - deliberately does NOT look at
 * share / dataset_share, since nothing serves those as a real download
 * today either (see adapt_relocate_gated_downloads()'s own comment on them).
 */
function adapt_resolve_post_id_from_gated_file_path( $file_path ) {
    global $wpdb;

    $basename = basename( wp_parse_url( $file_path, PHP_URL_PATH ) ?: $file_path );
    if ( ! $basename ) {
        return 0;
    }

    // Path 1: 'download_link' repeater's plain text URL field - the file
    // URL is stored directly on the post's own postmeta.
    $post_id = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key LIKE %s AND meta_value LIKE %s
             LIMIT 1",
            $wpdb->esc_like( 'download_link_' ) . '%' . $wpdb->esc_like( '_download_url' ),
            '%' . $wpdb->esc_like( $basename )
        )
    );
    if ( $post_id ) {
        return absint( $post_id );
    }

    // Path 2/3: resolve the attachment ID from its current (relocated)
    // _wp_attached_file path, then find which post's repeater references
    // that attachment ID.
    $relative = 'protected-reports/' . $basename;
    $attachment_id = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s
             LIMIT 1",
            '%' . $wpdb->esc_like( $relative )
        )
    );
    if ( ! $attachment_id ) {
        return 0;
    }

    $post_id = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE ( meta_key LIKE %s OR meta_key LIKE %s ) AND meta_value = %s
             LIMIT 1",
            $wpdb->esc_like( 'slide_preview_module_' ) . '%' . $wpdb->esc_like( '_download' ),
            $wpdb->esc_like( 'preview_module_' ) . '%' . $wpdb->esc_like( '_download' ),
            $attachment_id
        )
    );

    return absint( $post_id );
}

/**
 * Same file-resolution logic as adapt_gated_download_handler()'s two paths,
 * but called ONLY after authorization has already been confirmed (by
 * adapt_mint_preview_token() at mint time, or re-checked here for Path 1's
 * narrower per-post membership list, which can change between mint and
 * fetch on a long-lived token - 10 minutes is short enough this is mostly
 * belt-and-braces). Kept as its own copy rather than a shared refactor of
 * the real handler, same reasoning as adapt_user_can_download_quick()
 * above: don't touch the tested, security-enforcing code path.
 */
function adapt_resolve_gated_file_path_for_preview( $post_id ) {
    if ( have_rows( 'download_link', $post_id ) ) {
        the_row();
        $file_url = get_sub_field( 'download_url', $post_id );
        if ( $file_url ) {
            $upload_dir = wp_get_upload_dir();
            $candidate  = adapt_resolve_upload_path_from_url( $file_url, $upload_dir );
            if ( $candidate && file_exists( $candidate ) ) {
                return $candidate;
            }
        }
    }

    foreach ( [ 'slide_preview_module', 'preview_module' ] as $repeater_name ) {
        if ( ! have_rows( $repeater_name, $post_id ) ) {
            continue;
        }
        the_row();
        $download = get_sub_field( 'download', $post_id );
        if ( $download && ! empty( $download['ID'] ) ) {
            $candidate = get_attached_file( $download['ID'] );
            if ( $candidate && file_exists( $candidate ) ) {
                return $candidate;
            }
        }
    }

    return false;
}

/**
 * AJAX endpoint: mint a short-lived signed preview URL for one gated
 * report, for the ADAPT Intelligence widget to use in place of the raw
 * (now .htaccess-blocked) protected-reports URL when building a preview
 * (e.g. the view.officeapps.live.com src= param, or a PDF viewer src).
 *
 * Deliberately no wp_ajax_nopriv_ variant registered - logged-out visitors
 * get no token, full stop, same as the real download handler.
 *
 * Expected POST params: nonce (from wp_create_nonce('adapt_mint_preview')),
 * and either post_id OR file_path (whichever the widget has on hand - it
 * can pass the exact citation URL/filename it already has and this
 * resolves the post_id itself).
 *
 * Response: { success: true, data: { url, expires } } on success,
 * or { success: false, data: { message } } with the described HTTP code.
 */
add_action( 'wp_ajax_adapt_mint_preview_token', 'adapt_mint_preview_token' );
function adapt_mint_preview_token() {
    check_ajax_referer( 'adapt_mint_preview', 'nonce' );

    if ( ! is_user_logged_in() ) {
        wp_send_json_error( [ 'message' => 'Not logged in' ], 401 );
    }

    $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

    if ( ! $post_id && ! empty( $_POST['file_path'] ) ) {
        $post_id = adapt_resolve_post_id_from_gated_file_path( sanitize_text_field( wp_unslash( $_POST['file_path'] ) ) );
    }

    if ( ! $post_id || get_post_status( $post_id ) !== 'publish' ) {
        wp_send_json_error( [ 'message' => 'Unknown report' ], 404 );
    }

    if ( ! adapt_user_can_download_quick( $post_id ) ) {
        wp_send_json_error( [ 'message' => 'Not authorized' ], 403 );
    }

    $expires = time() + 10 * MINUTE_IN_SECONDS;
    $secret  = wp_salt( 'auth' );
    $sig     = hash_hmac( 'sha256', $post_id . '|' . $expires, $secret );

    $url = add_query_arg(
        [
            'adapt_preview' => $post_id,
            'exp'           => $expires,
            'sig'           => $sig,
        ],
        home_url( '/' )
    );

    wp_send_json_success( [ 'url' => $url, 'expires' => $expires ] );
}

/**
 * Serves the file inline (so third-party viewers can render it) for a
 * valid, unexpired signed preview URL minted by adapt_mint_preview_token()
 * above. Deliberately does NOT check is_user_logged_in() - the whole point
 * is this gets fetched by a third party (e.g. Microsoft's Office Online
 * Viewer) that never has the visitor's cookie. The HMAC signature, only
 * ever issued after the real membership check above, is the credential
 * here instead - it can't be forged without wp_salt('auth'), and it stops
 * working 10 minutes after being minted regardless.
 */
add_action( 'init', 'adapt_gated_preview_handler' );
function adapt_gated_preview_handler() {
    if ( ! isset( $_GET['adapt_preview'], $_GET['exp'], $_GET['sig'] ) ) {
        return;
    }

    $post_id = absint( $_GET['adapt_preview'] );
    $expires = absint( $_GET['exp'] );
    $sig     = sanitize_text_field( wp_unslash( $_GET['sig'] ) );

    if ( ! $post_id || ! $expires || ! $sig ) {
        status_header( 400 );
        exit;
    }

    if ( time() > $expires ) {
        status_header( 410 ); // Gone - token expired, mint a fresh one.
        exit;
    }

    $secret   = wp_salt( 'auth' );
    $expected = hash_hmac( 'sha256', $post_id . '|' . $expires, $secret );

    if ( ! hash_equals( $expected, $sig ) ) {
        status_header( 403 );
        exit;
    }

    if ( get_post_status( $post_id ) !== 'publish' ) {
        status_header( 404 );
        exit;
    }

    $file_path = adapt_resolve_gated_file_path_for_preview( $post_id );
    if ( ! $file_path ) {
        status_header( 404 );
        exit;
    }

    $filetype = wp_check_filetype( $file_path );
    $mime     = $filetype['type'] ?: 'application/octet-stream';

    header( 'Content-Type: ' . $mime );
    header( 'Content-Disposition: inline; filename="' . basename( $file_path ) . '"' );
    header( 'Content-Length: ' . filesize( $file_path ) );
    header( 'X-Content-Type-Options: nosniff' );
    header( 'Cache-Control: private, max-age=0, no-store' );
    readfile( $file_path );
    exit;
}

/**
 * Exposes the AJAX URL + nonce the widget needs to call
 * adapt_mint_preview_token() above, as a small JS global - same pattern as
 * the usage-tracking script further up this file. Only for logged-in
 * visitors; logged-out visitors get no nonce and can't call the endpoint
 * (it would reject them anyway, but no point handing out a working nonce
 * to someone who can never use it).
 */
add_action( 'wp_enqueue_scripts', 'adapt_enqueue_preview_token_config' );
function adapt_enqueue_preview_token_config() {
    if ( ! is_user_logged_in() ) {
        return;
    }

    wp_register_script( 'adapt-preview-token-config', '', [], null, true );
    wp_enqueue_script( 'adapt-preview-token-config' );
    wp_add_inline_script(
        'adapt-preview-token-config',
        'window.__adaptPreviewAuth = ' . wp_json_encode(
            [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'adapt_mint_preview' ),
            ]
        ) . ';'
    );
}

add_filter( 'imagify_auto_optimize_attachment', function( $optimize, $attachment_id, $metadata ) {
    if ( ! $optimize ) {
        return false;
    }

    $mime_type = get_post_mime_type( $attachment_id );

    $blocked_mime_types = [
        'application/pdf',
        'application/vnd.ms-powerpoint', // .ppt
        'application/vnd.openxmlformats-officedocument.presentationml.presentation', // .pptx
    ];

    return ! in_array( $mime_type, $blocked_mime_types, true );
}, 10, 3 );





/**
 * Exclude specific JS files from WP Rocket Delay JS only on the homepage.
 */
add_filter( 'rocket_delay_js_exclusions', function( $exclusions ) {

    $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? strtok( $_SERVER['REQUEST_URI'], '?' ) : '';

    // Homepage only.
    if ( $request_uri === '/' ) {
        $exclusions[] = 'jquery.min.js';
        $exclusions[] = 'gsap.min.js';
        $exclusions[] = 'mediaelement-and-player.min.js';
        $exclusions[] = '/themes/adapt/assets/js/main.min.js';
    }

    return $exclusions;
} );


add_action( 'after_setup_theme', function() {
    add_image_size( 'article-card', 360, 200, true );
    // Featured/hero article slot (span.video-container) - live Lighthouse audit
    // showed these rendered at ~529x299, but the templates were requesting
    // 'full' size, downloading originals up to 2560px wide for a ~530px slot.
    add_image_size( 'article-hero', 530, 300, true );
} );




// ─────────────────────────────────────────────────────────────────────────────
// adapt_render_filter_posts()
//
// Renders the initial posts grid
// Reads filters from $_GET, detects membership (cached), builds WP_Query,
// and includes the article-card component for each result.
//
// Usage in template: adapt_render_filter_posts();
// ─────────────────────────────────────────────────────────────────────────────
function adapt_render_filter_posts() {
 
    // User 584 is an administrator but should still see posts filtered by
    // their own subscription, not bypass gating like other admins.
    $is_admin = current_user_can('manage_options') && get_current_user_id() != 584;

    // -------------------------
    // Membership detection
    // Computed fresh on every call - no transient here. A cache in this
    // one path (but not in ajax_load_filtered_posts(), which always
    // computes this live) is exactly the kind of asymmetry that can make
    // the first-load render and an AJAX filter click disagree on a
    // subscription-gated post set. Page-level caching (WP Rocket) already
    // handles the performance side for anonymous/cacheable requests.
    // -------------------------
    $current_user_id       = get_current_user_id();
    $membershipType        = get_membership_type_for_user();
    $allowed_subscriptions = get_allowed_subscriptions_for_user($membershipType);
    $member                = class_exists('MeprUser') ? new MeprUser($current_user_id) : null;
    $active_subscriptions  = $member?->active_product_subscriptions('ids') ?? [];

    // -------------------------
    // Membership allowed IDs + allowed type slugs (server-side, same logic as adapt_render_filter_dropdowns)
    // -------------------------
    $q          = get_queried_object();
    $q_is_term  = $q instanceof WP_Term;
    $q_slug     = $q->slug ?? '';
    $q_taxonomy = $q->taxonomy ?? '';

    $membership_allowed_ids = [];
    if (!$is_admin) {
        $it_pro_types_ids    = get_field('it_pro_types',    'options') ?: [];
        $advantage_types_ids = get_field('advantage_types', 'options') ?: [];
        $membership_allowed_ids = match ($membershipType) {
            'it-pro'    => $it_pro_types_ids,
            'advantage' => $advantage_types_ids,
            default     => [],
        };
    }

    // Apply page_allowed_ids intersection (same as template + dropdown function)
    //
    // Two different kinds of pages call this function, and they store
    // "which filter-types does this page show" differently:
    //  - A real filter-types term archive (template-filter-types.php): $q is
    //    a WP_Term, and the allowed types are that term itself plus whatever
    //    the term's own 'grouped_types' field adds.
    //  - A Page using one of the generic filter templates
    //    (template-post-filters.php, template-persona-filters.php,
    //    template-sector-filters.php): $q is a WP_Post, which has no
    //    term_id/slug/taxonomy, so none of the WP_Term-based logic below
    //    ever matched it. These pages store their restriction directly via
    //    their own 'all_types'/'types' fields - the same fields the calling
    //    template reads to build its Types filter dropdown. Without reading
    //    them here too, $page_allowed_ids silently stayed empty for every
    //    such page, which dropped the filter-types constraint from the
    //    query entirely and showed posts of every type (e.g. /edge-presentations/
    //    showing Data & Insights / Market Narratives posts).
    $page_allowed_ids = [];
    if ($q_is_term) {
        $grouped_types_terms = get_field('grouped_types', $q);
        if (is_array($grouped_types_terms)) {
            $page_allowed_ids = array_map(function ($term) {
                return is_object($term) && isset($term->term_id) ? (int) $term->term_id : (int) $term;
            }, $grouped_types_terms);
        }
        $page_allowed_ids[] = (int) $q->term_id;
    } elseif (get_field('all_types', $q) != 1) {
        $page_types_terms = get_field('types', $q);
        if (is_array($page_types_terms)) {
            $page_allowed_ids = array_map(function ($term) {
                return is_object($term) && isset($term->term_id) ? (int) $term->term_id : (int) $term;
            }, $page_types_terms);
        }
    }
    $page_allowed_ids = array_unique($page_allowed_ids);
 
    if (!$is_admin) {
        if (!empty($membership_allowed_ids) && !empty($page_allowed_ids)) {
            $membership_allowed_ids = array_values(array_intersect($membership_allowed_ids, $page_allowed_ids));
        } elseif (!empty($page_allowed_ids)) {
            $membership_allowed_ids = $page_allowed_ids;
        }
    }
 
    // -------------------------
    // Load all taxonomy terms - computed fresh every call (no transient).
    // Used to validate page-slug fallbacks AND build allowed_type_slugs.
    // -------------------------
    $type_terms = get_terms([
        'taxonomy'   => 'filter-types',
        'hide_empty' => true,
        'parent'     => 0,
    ]);

    $topic_terms = get_terms([
        'taxonomy'   => 'topic',
        'hide_empty' => true,
        'parent'     => 0,
    ]);

    $trending_terms = get_terms([
        'taxonomy'   => 'trending-themes',
        'hide_empty' => true,
        'parent'     => 0,
    ]);

    $persona_terms = get_terms([
        'taxonomy'   => 'persona-mapping',
        'hide_empty' => true,
        'parent'     => 0,
    ]);

    $sector_terms = get_terms([
        'taxonomy'   => 'sector-analysis',
        'hide_empty' => true,
        'parent'     => 0,
    ]);

    // Safe slug extractor
    $term_slugs = fn($terms) => (is_array($terms) && !is_wp_error($terms))
        ? array_column($terms, 'slug') : [];
 
    // filter-types: further constrained by membership (skipped for admins)
    $allowed_type_slugs = [];
    if (!$is_admin && !empty($membership_allowed_ids) && is_array($type_terms) && !is_wp_error($type_terms)) {
        $allowed_type_slugs = array_column(
            array_filter($type_terms, fn($t) => in_array($t->term_id, $membership_allowed_ids, true)),
            'slug'
        );
    }

    // Page's own filter-types restriction (from the page's 'all_types'/'types'
    // ACF fields, already resolved into $page_allowed_ids above), independent
    // of membership/admin status. This is a structural "which types does this
    // page show" setting, not a subscription gate - it must still apply when
    // the current user is an Administrator. $allowed_type_slugs above is
    // intentionally admin-gated (it only ever encodes the membership
    // restriction), so for admins it stays empty, and the $type fallback
    // below for Page-based templates then had nothing to fall back to -
    // silently dropping the filter-types constraint and showing every type
    // (e.g. an Administrator on /edge-presentations/ seeing Community
    // Interviews / Data & Insights posts alongside Edge Presentations ones,
    // even on a plain page load with no search or filter applied). The
    // template's own dropdown-rendering code computes its $allowed_type_slugs
    // separately and is NOT admin-gated, which is why the Types dropdown UI
    // itself already looked correctly scoped while the post list didn't.
    $page_allowed_type_slugs = [];
    if (!empty($page_allowed_ids) && is_array($type_terms) && !is_wp_error($type_terms)) {
        $page_allowed_type_slugs = array_column(
            array_filter($type_terms, fn($t) => in_array($t->term_id, $page_allowed_ids, true)),
            'slug'
        );
    }
 
    // Valid slugs per taxonomy — used to validate whether the page slug qualifies as a filter
    $valid_topic_slugs    = $term_slugs($topic_terms);
    $valid_trending_slugs = $term_slugs($trending_terms);
    $valid_persona_slugs  = $term_slugs($persona_terms);
    $valid_sector_slugs   = $term_slugs($sector_terms);
 
    // Helper: return [$q_slug] only when the current page's taxonomy matches
    // AND the slug is present in the available filter terms for that taxonomy.
    $page_slug_filter = function ($taxonomy, $valid_slugs) use ($q_taxonomy, $q_slug) {
        if ($q_taxonomy !== $taxonomy) return [];
        // If valid list is empty (terms not loaded), trust the queried object and allow it.
        if (!empty($valid_slugs) && !in_array($q_slug, $valid_slugs, true)) return [];
        return [$q_slug];
    };
 
    // -------------------------
    // Pagination + basic data
    // -------------------------
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filter/search params for a bookmarkable, shareable listing URL (topic/type/persona/sector/date/search); every value is sanitized below (sanitize_text_field/array_map) before use, and no state-changing action results from this request.
    $page      = 1;
    $post_type = 'post';
    $search = sanitize_text_field(
        wp_unslash($_GET['s'] ?? $_GET['search'] ?? '')
    );
    $sort      = 'featured';
 
    // -------------------------
    // Optional filters from GET — fall back to page slug only when it's a valid filter term
    // -------------------------
    $topic           = (array) ($_GET['topicType']      ?? $page_slug_filter('topic',           $valid_topic_slugs));
    // page_slug_filter()'s "does the current page's own slug/taxonomy match"
    // fallback only makes sense when $q is the term itself (a real
    // filter-types archive). On a Page-based filter template $q has no
    // taxonomy to match against, so that helper always returned [] there -
    // fall back to the page's own $allowed_type_slugs instead, which is
    // exactly the restriction just derived above from that page's
    // 'all_types'/'types' fields.
    $type            = (array) ($_GET['type']            ?? ($q_is_term ? $page_slug_filter('filter-types', $allowed_type_slugs ?: $term_slugs($type_terms)) : ($allowed_type_slugs ?: $page_allowed_type_slugs)));
    $persona         = (array) ($_GET['persona']         ?? $page_slug_filter('persona-mapping', $valid_persona_slugs));
    $sector          = (array) ($_GET['sector']          ?? $page_slug_filter('sector-analysis', $valid_sector_slugs));
    $trending_themes = (array) ($_GET['trending_themes'] ?? $page_slug_filter('trending-themes', $valid_trending_slugs));
    $event           = (array) ($_GET['event']           ?? $page_slug_filter('insights-event',  []));
    $date            = (array) ($_GET['date']            ?? []);
 
    $allowed_lists = [
        'topic'           => $_GET['allowed_topic']    ?? [],
        // Only use membership-constrained slugs as the allowed list on filter-types pages.
        // On other pages an empty $type should produce no type constraint, not "all allowed types".
        'filter-types'    => ($q_taxonomy === 'filter-types' && !$is_admin) ? $allowed_type_slugs : ($_GET['allowed_type'] ?? []),
        'persona-mapping' => $_GET['allowed_persona']  ?? [],
        'sector-analysis' => $_GET['allowed_sector']   ?? [],
        'trending-themes' => $_GET['allowed_trending'] ?? [],
        'insights-event'  => $_GET['allowed_event']    ?? [],
    ];
 
    // -------------------------
    // Helper: flatten & sanitize
    // -------------------------
    $flatten_and_sanitize = function ($values) {
        $flat = [];
        foreach ((array) $values as $v) {
            if (is_array($v)) {
                $flat = array_merge($flat, $v);
            } else {
                $flat[] = $v;
            }
        }
        return array_map('sanitize_text_field', $flat);
    };
 
    foreach (['topic', 'type', 'persona', 'sector', 'trending_themes', 'event', 'date'] as $key) {
        $$key = $flatten_and_sanitize($$key);
    }
 
    $raw_topic        = $topic;
    $has_event_filter = !empty($event);
 
    // -------------------------
    // Normalize filters against allowed lists
    // -------------------------
    $normalize_filter = function ($values, $allowed) use ($flatten_and_sanitize) {
        $allowed = $flatten_and_sanitize($allowed);
        return empty($values) ? $allowed : $flatten_and_sanitize($values);
    };
 
    $topic           = $normalize_filter($topic,           $allowed_lists['topic']);
    $type            = $normalize_filter($type,            $allowed_lists['filter-types']);
    $persona         = $normalize_filter($persona,         $allowed_lists['persona-mapping']);
    $sector          = $normalize_filter($sector,          $allowed_lists['sector-analysis']);
    $trending_themes = $normalize_filter($trending_themes, $allowed_lists['trending-themes']);
    $event           = $normalize_filter($event,           $allowed_lists['insights-event']);
 
    // -------------------------
    // Date filter
    // -------------------------
    $date_query = [];
    if (!empty($_GET['date'])) {
        foreach (array_map('sanitize_text_field', (array) $_GET['date']) as $d) {
            if (preg_match('/^(\d{4})-(\d{2})$/', $d, $m)) {
                $date_query[] = ['year' => (int) $m[1], 'month' => (int) $m[2]];
            }
        }
    }
 
    // -------------------------
    // Topic for card rendering
    // -------------------------
    // The actual topic filter is read from $_GET['topicType'] above (it
    // matches queryMap.topic in main.js) - this used to read $_GET['topic']
    // instead, a key nothing ever sets, so $has_topic_filter was always
    // false and the card badge never got the AJAX path's "topic filter
    // active" treatment. It also indexed the raw value with [0] as if it
    // were already an array; $_GET['topicType'] is a plain string here (a
    // URL query param, not a JS-submitted array like $_POST['topic'] on the
    // AJAX side), so string[0] was silently returning just the first
    // character instead of the topic slug.
    $has_topic_filter    = !empty($_GET['topicType']);
    $filtered_topic      = $has_topic_filter
        ? sanitize_text_field( is_array( $_GET['topicType'] ) ? reset( $_GET['topicType'] ) : $_GET['topicType'] )
        : null;
    $card_filtered_topic = $filtered_topic;
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // -------------------------
    // WP_Query args
    // -------------------------
    $args = [
        'post_type'        => $post_type,
        'posts_per_page'   => 13, // fetch 13 to detect whether a next page exists (we only render 12)
        'paged'            => $page,
        'post_status'      => 'publish',
        'suppress_filters' => false,
        'no_found_rows'    => true, // Load More uses JS — skip SQL_CALC_FOUND_ROWS
    ];
 
    if (!empty($search)) $args['s'] = $search;

    // research_type_order mirrors ajax_load_filtered_posts()'s own check of
    // the same ACF field (rendered into the page as a hidden input and read
    // from $_POST there) so the first-load order matches what a subsequent
    // AJAX filter click would fetch instead of silently re-sorting.
    if (get_field('research_type_order', $q)) {
        $args['meta_query'] = [
            'research_type_order_clause' => [
                'key'  => 'is_research_type_order',
                'type' => 'EXISTS',
            ],
        ];
        // ID is a final tiebreaker for posts that tie on date - see the
        // matching comment in ajax_load_filtered_posts(). This query uses
        // posts_per_page 13 (vs. that function's 12) specifically to detect
        // a next page, and a LIMIT difference is enough for MySQL to settle
        // ties differently without an explicit tiebreaker column.
        $args['orderby'] = [
            'research_type_order_clause' => 'DESC',
            'date'                       => 'DESC',
            'ID'                         => 'DESC',
        ];
    } elseif ($sort === 'featured') {
        $args['meta_query'] = [
            'featured_clause' => ['key' => 'is_featured', 'compare' => 'EXISTS'],
        ];
        $args['orderby'] = ['featured_clause' => 'DESC', 'date' => 'DESC', 'ID' => 'DESC'];
    } else {
        $args['orderby'] = ['date' => 'DESC', 'ID' => 'DESC'];
    }

    // -------------------------
    // Tax query
    // -------------------------
    $tax_query  = [];
    $taxonomies = [
        'topic'           => $topic,
        'filter-types'    => $type,
        'trending-themes' => $trending_themes,
        'persona-mapping' => $persona,
        'sector-analysis' => $sector,
        'insights-event'  => $event,
    ];
 
    foreach ($taxonomies as $taxonomy => $terms) {
        if (!empty($terms)) {
            $tax_query[] = ['taxonomy' => $taxonomy, 'field' => 'slug', 'terms' => $terms, 'operator' => 'IN'];
        }
    }
 
    // Admins bypass subscription gating entirely
    if (!$is_admin && !empty($allowed_subscriptions)) {
        $tax_query[] = ['taxonomy' => 'subscription', 'field' => 'term_id', 'terms' => $allowed_subscriptions, 'operator' => 'IN'];
    }
 
    if (!empty($tax_query))  $args['tax_query']  = array_merge(['relation' => 'AND'], $tax_query);
    if (!empty($date_query)) $args['date_query'] = array_merge(['relation' => 'OR'],  $date_query);
 
    // -------------------------
    // Run query & render cards
    // Temporarily remove the remove_already_displayed_posts hook so $displayed_posts
    // (populated by the template before this function runs) doesn't exclude items
    // that AJAX would correctly return — causing a visible mismatch on page load.
    // -------------------------
    remove_action('pre_get_posts', 'remove_already_displayed_posts');
    // Both branches used to differ (a Relevanssi-powered search path vs. a
    // plain WP_Query), but the Relevanssi calls were already commented out -
    // $search is passed via $args['s'] above either way, so this is just a
    // normal WP_Query in both cases.
    $query = new WP_Query($args);
    add_action('pre_get_posts', 'remove_already_displayed_posts');

    // If we got 13 results, a next page exists — set global for the template to use.
    $GLOBALS['adapt_has_more_posts'] = $query->post_count > 12;

    // Same visible-terms computation loadPosts() gets back on every AJAX
    // call, exposed here so the template can dim/hide empty filter buttons
    // on first paint instead of waiting for the user's first interaction.
    $GLOBALS['adapt_visible_terms'] = adapt_get_visible_terms($args, $taxonomies, $membershipType);

    $rendered = 0;
    while ($query->have_posts() && $rendered < 12) {
        $query->the_post();
        $rendered++;
        $eventtype      = $has_event_filter ? 'yes' : 'no';
        $filtered_topic = $card_filtered_topic;
        include locate_template('/templates/components/_article-card.php');
    }

    // Feeds main.js's hideEmptyFilters() the same data loadPosts() would
    // hand it after an AJAX call, so filter buttons that would return zero
    // results are dimmed from the very first paint instead of only after
    // the visitor's first interaction. Emitted here (rather than in every
    // calling template) so it can't be forgotten on a template that adopts
    // this render function later.
    printf(
        '<script>window.adaptInitialVisibleTerms = %s;</script>',
        wp_json_encode( $GLOBALS['adapt_visible_terms'] )
    );
}

function adapt_register_agent_tester_role() {
    if ( ! get_role( 'agent_tester' ) ) {
        add_role( 'agent_tester', 'Agent Tester', [
            'read' => true,
        ] );
    }
}
add_action( 'init', 'adapt_register_agent_tester_role' );

// One-time bulk role assignment for a fixed list of existing users - already
// ran successfully (agent_tester role added to all 232 users below without
// touching their existing roles). Only the add_action() below is commented
// out, not the function itself - a commented-out add_action() means nothing
// ever calls this function, since hooking it to 'init' was the only thing
// that invoked it in the first place, so this is just as inert as wrapping
// the whole thing in a block comment, but faster to re-enable later (one
// line, no un-nesting a /* */ block). To re-run: uncomment the add_action()
// call below and clear the option flag first via
// delete_option('adapt_agent_tester_role_assigned'), since it already ran
// once.
function adapt_assign_agent_tester_role_once() {
    if ( get_option( 'adapt_agent_tester_role_assigned' ) ) {
        return;
    }

    $user_ids = [
        1897, 1294, 1896, 1284, 1895, 1438, 1612, 1373, 1573, 1281,
        1379, 1894, 1839, 1893, 1838, 1809, 1892, 1885, 1292, 1370,
        1610, 1296, 1827, 1297, 1371, 1832, 1830, 1833, 1829, 1828,
        1596, 1825, 1824, 1288, 1375, 1306, 1653, 1630, 1286, 1536,
        959,  1021, 973,  967,  962,  960,  899,  151,  1724, 988,
        965,  970,  961,  1611, 1365, 1550, 1566, 1629, 1556, 1564,
        1377, 1554, 1547, 1565, 1558, 1567, 1552, 1283, 1716, 1652,
        1712, 1655, 1654, 1656, 1400, 1572, 1557, 1562, 1553, 1563,
        1561, 1560, 1559, 1551, 1555, 1657, 1659, 1397, 1380, 1392,
        1390, 1389, 1386, 1387, 1385, 1384, 1383, 1374, 1364, 467,
        1366, 1658, 1729, 1393, 1367, 1422, 1011, 1140, 1860, 1590,
        1430, 154,  1183, 1231, 1136, 1141, 1134, 1165, 1150, 1147,
        1146, 1133, 1144, 1137, 1428, 1135, 1010, 344,  1139, 1145,
        1143, 1142, 1138, 1864, 1867, 1172, 1265, 1802, 1723, 1761,
        1680, 1421, 1316, 1372, 1368, 1312, 1308, 1307, 1305, 1300,
        1299, 1298, 1295, 1291, 1290, 1289, 1287, 1681, 1890, 1793,
        1727, 1710, 1722, 1757, 1589, 1726, 1835, 1808, 1788, 1758,
        1591, 1709, 1683, 1704, 1711, 1691, 1705, 1702, 1707, 1701,
        1696, 1706, 1689, 1685, 1717, 1693, 1679, 1725, 1687, 1697,
        1684, 1719, 1713, 1692, 1434, 1433, 1432, 1311, 1240, 1180,
        912,  1047, 1045, 409,  392,  391,  929,  389,  921,  914,
        911,  908,  707,  406,  390,  400,  405,  1700, 1884, 909,
        1682, 910,  1694, 1190, 1784, 1792, 1688, 1686, 1695, 1690,
        913,  1721,
    ];

    // $user_ids = array(421, 1811, 1179, 1189, 1317, 1178, 1181, 1171, 1177, 1176, 1175, 1173, 1174);

    foreach ( $user_ids as $user_id ) {
        $user = get_user_by( 'id', $user_id );
        if ( $user ) {
            $user->add_role( 'agent_tester' );
        }
    }

    update_option( 'adapt_agent_tester_role_assigned', 1 );
}
// add_action( 'init', 'adapt_assign_agent_tester_role_once', 20 );

// One-time bulk removal: strips the agent_tester role from the same 232
// users above, using WP_User::remove_role() so only that one role is taken
// off - any other role(s) each user has stay exactly as they are. Same
// pattern as above - the add_action() below is commented out rather than
// the function itself, so it will not run until that line is uncommented.
// Does not unregister the agent_tester role itself, just stops applying it.
function adapt_remove_agent_tester_role_once() {
    if ( get_option( 'adapt_agent_tester_role_removed' ) ) {
        return;
    }

    $user_ids = [
        1897, 1294, 1896, 1284, 1895, 1438, 1612, 1373, 1573, 1281,
        1379, 1894, 1839, 1893, 1838, 1809, 1892, 1885, 1292, 1370,
        1610, 1296, 1827, 1297, 1371, 1832, 1830, 1833, 1829, 1828,
        1596, 1825, 1824, 1288, 1375, 1306, 1653, 1630, 1286, 1536,
        959,  1021, 973,  967,  962,  960,  899,  151,  1724, 988,
        965,  970,  961,  1611, 1365, 1550, 1566, 1629, 1556, 1564,
        1377, 1554, 1547, 1565, 1558, 1567, 1552, 1283, 1716, 1652,
        1712, 1655, 1654, 1656, 1400, 1572, 1557, 1562, 1553, 1563,
        1561, 1560, 1559, 1551, 1555, 1657, 1659, 1397, 1380, 1392,
        1390, 1389, 1386, 1387, 1385, 1384, 1383, 1374, 1364, 467,
        1366, 1658, 1729, 1393, 1367, 1422, 1011, 1140, 1860, 1590,
        1430, 154,  1183, 1231, 1136, 1141, 1134, 1165, 1150, 1147,
        1146, 1133, 1144, 1137, 1428, 1135, 1010, 344,  1139, 1145,
        1143, 1142, 1138, 1864, 1867, 1172, 1265, 1802, 1723, 1761,
        1680, 1421, 1316, 1372, 1368, 1312, 1308, 1307, 1305, 1300,
        1299, 1298, 1295, 1291, 1290, 1289, 1287, 1681, 1890, 1793,
        1727, 1710, 1722, 1757, 1589, 1726, 1835, 1808, 1788, 1758,
        1591, 1709, 1683, 1704, 1711, 1691, 1705, 1702, 1707, 1701,
        1696, 1706, 1689, 1685, 1717, 1693, 1679, 1725, 1687, 1697,
        1684, 1719, 1713, 1692, 1434, 1433, 1432, 1311, 1240, 1180,
        912,  1047, 1045, 409,  392,  391,  929,  389,  921,  914,
        911,  908,  707,  406,  390,  400,  405,  1700, 1884, 909,
        1682, 910,  1694, 1190, 1784, 1792, 1688, 1686, 1695, 1690,
        913,  1721,
    ];

    foreach ( $user_ids as $user_id ) {
        $user = get_user_by( 'id', $user_id );
        if ( $user ) {
            $user->remove_role( 'agent_tester' );
        }
    }

    update_option( 'adapt_agent_tester_role_removed', 1 );
}
// add_action( 'init', 'adapt_remove_agent_tester_role_once', 20 );


/**
 * Whether the current user can see the Market Narratives menu item.
 *
 * Mirrors the desktop main-menu rule in templates/partials/_header.php
 * (the Research dropdown and the Market Narratives link):
 * - TNC and KYC members get their own short menu, so never.
 * - Advantage members, yes.
 * - Administrators with no active MemberPress subscription (the header's
 *   $superAdminView), yes.
 *
 * Relies on the global $membershipType set on the wp hook and adjusted for
 * administrators in _header.php, so call it after get_header() has run.
 *
 * @return bool
 */
function adapt_can_view_market_narratives(): bool {
    global $membershipType, $member;

    $type = is_string( $membershipType ) ? trim( $membershipType ) : '';

    if ( in_array( $type, [ 'tnc', 'kyc' ], true ) ) {
        return false;
    }

    if ( 'advantage' === $type ) {
        return true;
    }

    if ( current_user_can( 'administrator' ) ) {
        $subscription_ids = $member ? (array) $member->active_product_subscriptions( 'ids' ) : [];
        return empty( $subscription_ids );
    }

    return false;
}

/**
 * Stop WordPress's OWN old-slug guesser from silently "best guessing" a
 * redirect for an old or retired item address.
 *
 * Portal audit 2026-11-27 (Site-wide issues S-01 / S-02 / S-12) flagged
 * 602 broken portal links. This disables WordPress core's own
 * wp_old_slug_redirect()/redirect_canonical() fuzzy-guess fallback, which
 * is a real and worthwhile fix on its own merits - but 2026-12-02 testing
 * (see note on adapt_redirect_old_slug_to_current_item() below) found it is
 * NOT the main source of the wrong redirects the audit saw. Keep this; it
 * just isn't the whole story.
 *
 * @see https://developer.wordpress.org/reference/hooks/do_redirect_guess_404_permalink/
 */
add_filter( 'do_redirect_guess_404_permalink', '__return_false' );

/**
 * Redirect a dead old-style portal link straight to its current address,
 * when - and only when - the old address's final path segment is an exact,
 * unambiguous match for a currently published item's slug.
 *
 * Portal audit 2026-11-27: 602 broken portal links on 108 items, almost all
 * pre-restructure addresses (e.g. /strategic-business-initiatives/...,
 * /applications/..., /ecosystem-partners/...) whose content still exists,
 * just at a new address after the site's topic restructure. Checking the
 * audit workbook's 600 broken portal-link rows against the live site's
 * current item slugs (via the REST API, read only) found that 447 of them
 * resolve to exactly one current, published item by an EXACT final-slug
 * match - not a fuzzy guess.
 *
 * IMPORTANT, found 2026-12-02 after this shipped: this function is NOT
 * the fix for most of those 447 rows in practice. The real source of the
 * audit's "redirects to a wrong, unrelated page" symptom is the
 * Permalinks Customizer plugin's own "Redirects" table (wp-admin ->
 * Permalinks Customizer -> Redirects) - a ~13,000-row, years-accumulated
 * history of old-custom-permalink -> new-custom-permalink mappings that
 * plugin auto-creates whenever a post's custom permalink changes. It
 * resolves an exact path match against that table and redirects before
 * WordPress's own query runs at all (is_404() is FALSE the whole time,
 * confirmed via a debug header and via Redirection's 404 monitor logging
 * zero hits for these URLs), so nothing hooked anywhere in this file -
 * tried at template_redirect priority 1, and then at the earlier 'wp'
 * action, neither made any difference - ever gets a turn. Several rows in
 * that table are themselves wrong or contradictory (A -> B and B -> A both
 * enabled), which is what produces the audit's "chains through two to
 * four stale addresses before landing on an unrelated item" symptom.
 *
 * This function is left in - harmless, and it still correctly handles any
 * dead link whose slug has NO conflicting entry in that plugin's table, by
 * the same exact-match logic described above - but fixing the bulk of the
 * 447 rows means cleaning up the wrong/contradictory rows in Permalinks
 * Customizer's own Redirects table, not more code here. That is a data
 * clean-up task, separate from this commit.
 *
 * 2026-12-02 follow-up: that data clean-up has now happened on staging (the
 * ~5,200 broken/looping/contradictory rows in Permalinks Customizer's own
 * table were disabled via the temporary audit tool above), which turns a
 * batch of these old addresses into genuine 404s for the first time - this
 * function's turn to try an exact-match before now. It was still only
 * checking post_type post/partners, the same scope gap the audit tool itself
 * had before being corrected to check every public, viewable post type -
 * widened here to match, so a dead link to a page, event, advisor profile
 * etc. that still exists under this exact slug is now also caught, not just
 * a dead link to a plain post.
 *
 * @see "Research portal audit 2026-11-27.xlsx", Platform issues tab.
 */
function adapt_redirect_old_slug_to_current_item() {
	if ( ! is_404() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) {
		return;
	}

	$path = wp_parse_url( esc_url_raw( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	if ( ! $path ) {
		return;
	}
	$path = rawurldecode( $path );

	// Never touch core/admin/API routes - these wouldn't normally reach a
	// 404 template anyway, but belt and braces.
	if ( preg_match( '#^/(wp-admin|wp-login\.php|wp-json|wp-content)(/|$)#', $path ) ) {
		return;
	}

	$segments = array_values( array_filter( explode( '/', $path ) ) );
	if ( empty( $segments ) ) {
		return;
	}
	$slug = sanitize_title( end( $segments ) );
	if ( '' === $slug ) {
		return;
	}

	// Every public, viewable post type - not just post/partners - so a dead
	// link to a page, event, advisor profile etc. is caught too, mirroring
	// the same scope fix already made to the Permalinks Customizer audit
	// tool's own live-page check above.
	$public_types = get_post_types( [ 'public' => true ], 'names' );
	unset( $public_types['attachment'] );

	$matches = get_posts( [
		'name'           => $slug,
		'post_type'      => array_values( $public_types ),
		'post_status'    => 'publish',
		'posts_per_page' => 2, // only need to know whether there's more than one
		'no_found_rows'  => true,
		'orderby'        => 'none',
	] );

	if ( 1 !== count( $matches ) ) {
		return; // no match, or an ambiguous one - leave the clean 404 alone.
	}

	// Never redirect a request to its own address. 2026-12-07: two
	// benchmark pages whose custom permalink was stored with a leading
	// slash 404'd at their own address, and this fallback then sent them
	// back to that same address in an endless loop.
	$target      = get_permalink( $matches[0] );
	$target_path = trim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' );
	if ( '' === $target_path || trim( $path, '/' ) === $target_path || trim( $path, '/' ) === trim( preg_replace( '#/+#', '/', $target_path ), '/' ) ) {
		return;
	}

	wp_safe_redirect( $target, 301 );
	exit;
}
// Hooked on 'wp', not 'template_redirect'. A priority-1 template_redirect
// registration (tried and reverted - see git history) did not work: a debug
// header proved this callback was never even reached for the affected
// URLs, meaning whatever intercepts them exits before template_redirect
// fires at all, so no priority on that action could ever win the race.
// 'wp' fires strictly earlier in WP's own request lifecycle
// (WP::main() -> parse_request() -> send_headers() -> query_posts() ->
// handle_404() -> the 'wp' action -> 'template_redirect'), after is_404()
// is already fully settled by handle_404(), so this is not a timing
// gamble - it runs before WordPress's own wp_old_slug_redirect() /
// redirect_canonical() and any plugin's template_redirect-based redirect
// handling can act, every time, by construction rather than by priority
// number.
add_action( 'wp', 'adapt_redirect_old_slug_to_current_item' );

/**
 * S-08 (portal audit 2026-11-27): the Data & AI Edge event tag's slug was
 * misspelt "data-egde" (term already corrected to "data-edge" in the admin
 * on 2 Dec 2026). WordPress has no equivalent of its post-slug redirect for
 * terms, so this is the one explicit 301 that correction leaves dead.
 */
function adapt_redirect_old_data_egde_term() {
	if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) {
		return;
	}
	$path = rtrim( (string) wp_parse_url( esc_url_raw( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
	if ( '/insights-event/data-egde' !== $path ) {
		return;
	}
	$term = get_term_by( 'slug', 'data-edge', 'insights-event' );
	if ( ! $term || is_wp_error( $term ) ) {
		return;
	}
	wp_safe_redirect( get_term_link( $term ), 301 );
	exit;
}
add_action( 'template_redirect', 'adapt_redirect_old_data_egde_term' );

/**
 * Serve the full-size image when only a cropped/resized WordPress-generated
 * size (e.g. -1024x576.jpeg) is missing from disk but the original upload
 * is still there.
 *
 * Portal audit 2026-11-27 found four such 404s (P-0603 to P-0606): in each
 * case the original image file (eg ..._001.jpeg) loads fine, only the one
 * generated size referenced in the post content is gone - most likely
 * never regenerated after a past media change, or removed by a cleanup
 * pass that didn't know the content still linked to it directly.
 *
 * This is a narrow, mechanical check: it only fires on an actual 404 for
 * an uploads-folder URL whose name matches WordPress's own "-WIDTHxHEIGHT"
 * generated-size suffix, and only redirects when the original file (same
 * name with that suffix removed) genuinely exists on disk. If the original
 * is gone too, this does nothing and the 404 stands.
 */
function adapt_redirect_missing_image_size_to_original() {
	if ( ! is_404() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) {
		return;
	}

	$path = (string) wp_parse_url( esc_url_raw( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	if ( ! $path ) {
		return;
	}

	$upload_dir     = wp_upload_dir();
	$base_url_path  = (string) wp_parse_url( $upload_dir['baseurl'], PHP_URL_PATH );
	if ( '' === $base_url_path || 0 !== strpos( $path, $base_url_path . '/' ) ) {
		return; // not an uploads-folder URL.
	}

	// WordPress's own generated-size suffix, right before an image
	// extension (eg "-1024x576.jpeg", "-150x150.png").
	if ( ! preg_match( '#^(.+)-\d+x\d+(\.(?:jpe?g|png|gif|webp|bmp))$#i', $path, $m ) ) {
		return;
	}
	$original_path = $m[1] . $m[2];
	$relative      = substr( $original_path, strlen( $base_url_path ) );
	$disk_path     = $upload_dir['basedir'] . $relative;

	if ( ! file_exists( $disk_path ) ) {
		return; // the original is gone too - nothing safe to do here.
	}

	wp_safe_redirect( $upload_dir['baseurl'] . $relative, 301 );
	exit;
}
add_action( 'template_redirect', 'adapt_redirect_missing_image_size_to_original' );

/**
 * TEMPORARY, read-only diagnostic (remove once findings are captured -
 * see the matching note in PROJECT-HANDOFF.md style used for the earlier
 * autoloaded-options check).
 *
 * The Permalinks Customizer plugin keeps its own "Redirects" table -
 * ~13,000 rows, auto-created for years whenever a post's custom permalink
 * changed - and 2026-12-02 testing found it, not WordPress core, is the
 * actual source of the audit's "redirects to a wrong, unrelated page"
 * symptom (see the comment on adapt_redirect_old_slug_to_current_item()
 * above). This page finds that table, follows every enabled redirect
 * chain to its end, and flags rows whose chain does not land on a
 * currently published item's real current permalink, plus any pair of
 * rows that contradict each other (A -> B and B -> A both enabled). It
 * makes no writes of any kind.
 */
add_action( 'admin_menu', function () {
	add_management_page(
		'PC Redirects Audit (temp)',
		'PC Redirects Audit (temp)',
		'manage_options',
		'adapt-pc-redirects-audit',
		'adapt_pc_redirects_audit_page'
	);
} );

function adapt_pc_redirects_audit_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;

	echo '<div class="wrap"><h1>Permalinks Customizer Redirects Audit (temporary, read-only)</h1>';

	// Step 1: find the table.
	$candidates = $wpdb->get_col( "SHOW TABLES LIKE '%" . $wpdb->esc_like( 'redirect' ) . "%'" );
	if ( empty( $candidates ) ) {
		$candidates = $wpdb->get_col( "SHOW TABLES LIKE '%" . $wpdb->esc_like( 'permalink' ) . "%'" );
	}

	echo '<h2>Candidate tables</h2><table class="widefat"><tr><th>Table</th><th>Row count</th><th>Columns</th></tr>';
	$best_table   = null;
	$best_columns = [];
	$best_diff    = PHP_INT_MAX;
	foreach ( $candidates as $table ) {
		// phpcs:ignore WordPress.DB -- table name comes from SHOW TABLES, not user input.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		$cols  = $wpdb->get_col( "DESCRIBE `{$table}`", 0 );
		echo '<tr><td>' . esc_html( $table ) . '</td><td>' . esc_html( $count ) . '</td><td>' . esc_html( implode( ', ', $cols ) ) . '</td></tr>';

		$diff = abs( $count - 12907 );
		if ( $diff < $best_diff && $count > 1000 ) {
			$best_diff    = $diff;
			$best_table   = $table;
			$best_columns = $cols;
		}
	}
	echo '</table>';

	if ( ! $best_table ) {
		echo '<p><strong>No clear candidate table found with a plausible row count. Stopping here - adjust the LIKE patterns above.</strong></p></div>';
		return;
	}

	echo '<h2>Best match: <code>' . esc_html( $best_table ) . '</code></h2>';

	// Step 2: show a few raw sample rows so column meaning can be confirmed.
	$sample = $wpdb->get_results( "SELECT * FROM `{$best_table}` LIMIT 5", ARRAY_A );
	echo '<h3>Sample rows (raw)</h3><pre>' . esc_html( print_r( $sample, true ) ) . '</pre>';

	// Step 3: try to guess the from/to/status columns by name.
	$col_from   = null;
	$col_to     = null;
	$col_status = null;
	$col_type   = null;
	foreach ( $best_columns as $c ) {
		$lc = strtolower( $c );
		if ( null === $col_from && ( false !== strpos( $lc, 'from' ) || false !== strpos( $lc, 'source' ) || false !== strpos( $lc, 'old' ) ) ) {
			$col_from = $c;
		}
		if ( null === $col_to && ( false !== strpos( $lc, 'to' ) || false !== strpos( $lc, 'target' ) || false !== strpos( $lc, 'new' ) || false !== strpos( $lc, 'destination' ) ) ) {
			$col_to = $c;
		}
		if ( null === $col_status && ( false !== strpos( $lc, 'status' ) || false !== strpos( $lc, 'enable' ) || false !== strpos( $lc, 'active' ) ) ) {
			$col_status = $c;
		}
		if ( null === $col_type && false !== strpos( $lc, 'type' ) ) {
			$col_type = $c;
		}
	}

	echo '<h3>Guessed columns</h3><pre>' . esc_html( print_r( compact( 'col_from', 'col_to', 'col_status', 'col_type' ), true ) ) . '</pre>';

	if ( ! $col_from || ! $col_to ) {
		echo '<p><strong>Could not confidently guess the from/to columns from names alone - check the sample rows above and the full column list, then this script needs a manual column mapping.</strong></p></div>';
		return;
	}

	// The table actually has a dedicated boolean "enable" column (1/0) -
	// separate from "redirect_status", whose values are "auto"/"manual"
	// (how the row was created, not whether it's active). Use "enable"
	// directly when it exists; fall back to the guessed status column.
	$col_enable = in_array( 'enable', $best_columns, true ) ? 'enable' : $col_status;

	// Step 4: pull every row (single query - this is what we're avoiding
	// doing via 646 HTTP page loads).
	$rows = $wpdb->get_results( "SELECT id AS rid, `{$col_from}` AS rfrom, `{$col_to}` AS rto" . ( $col_enable ? ", `{$col_enable}` AS renable" : '' ) . ( $col_type ? ", `{$col_type}` AS rtype" : '' ) . " FROM `{$best_table}`", ARRAY_A );

	echo '<h3>Total rows pulled: ' . esc_html( count( $rows ) ) . ' (enable column used: ' . esc_html( $col_enable ?: 'none found - treating all as enabled' ) . ')</h3>';

	// Normalise a value to a path-only string with exactly one leading
	// slash and no trailing slash. Rows in this table are inconsistent
	// about leading slashes (some have one, some don't), and get_permalink()
	// always returns an absolute URL (so always has one after parsing) -
	// without this, nothing would ever match even when it genuinely should.
	$norm = function ( $v ) {
		$v    = (string) $v;
		$path = wp_parse_url( $v, PHP_URL_PATH );
		if ( null === $path || '' === $path ) {
			$path = $v;
		}
		$path = '/' . ltrim( $path, '/' );
		$path = rtrim( $path, '/' );
		return ( '' === $path ) ? '/' : $path;
	};

	// Build enabled from->to map (normalised), tracking duplicates.
	$is_enabled = function ( $row ) use ( $col_enable ) {
		if ( ! $col_enable ) {
			return true; // no usable column found - assume all count.
		}
		$v = strtolower( trim( (string) $row['renable'] ) );
		return in_array( $v, [ '1', 'enabled', 'enable', 'yes', 'true', 'active' ], true );
	};

	$edges          = [];
	$enabled_rows   = []; // list of ['id'=>int,'from'=>string,'to'=>string] - one entry per enabled row, keeping the row's real id so a flagged chain can be traced back to the exact row(s) to disable.
	$enabled_count  = 0;
	$disabled_count = 0;
	foreach ( $rows as $row ) {
		if ( $is_enabled( $row ) ) {
			++$enabled_count;
			$from = $norm( $row['rfrom'] );
			$to   = $norm( $row['rto'] );
			if ( '' === $from || '' === $to || $from === $to ) {
				continue;
			}
			$edges[ $from ][] = $to;
			$enabled_rows[]   = [
				'id'   => (int) $row['rid'],
				'from' => $from,
				'to'   => $to,
			];
		} else {
			++$disabled_count;
		}
	}

	echo '<p>Enabled: ' . esc_html( $enabled_count ) . ' / Disabled: ' . esc_html( $disabled_count ) . '</p>';

	// Detect contradictory pairs: A->B and B->A both enabled.
	$contradictions = [];
	foreach ( $edges as $from => $tos ) {
		foreach ( $tos as $to ) {
			if ( isset( $edges[ $to ] ) && in_array( $from, $edges[ $to ], true ) ) {
				$pair = [ $from, $to ];
				sort( $pair );
				$key = implode( ' <-> ', $pair );
				$contradictions[ $key ] = $pair;
			}
		}
	}

	// Build current live permalink map across every public, viewable post
	// type (not just post/partners) - a destination landing on an event,
	// a page, an advisor profile etc. is just as "live" as a plain post,
	// and only checking two types would wrongly flag those as broken.
	$public_types = get_post_types( [ 'public' => true ], 'names' );
	unset( $public_types['attachment'] );
	$public_types = array_values( $public_types );

	$posts = get_posts( [
		'post_type'      => $public_types,
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'no_found_rows'  => true,
		'fields'         => 'ids',
	] );
	echo '<p>Public post types checked: ' . esc_html( implode( ', ', $public_types ) ) . ' (' . esc_html( count( $posts ) ) . ' published items)</p>';

	// Also check term archive links (categories/tags/custom taxonomies),
	// since a redirect can legitimately land on an archive, not just a
	// single item.
	$taxonomies = get_taxonomies( [ 'public' => true ], 'names' );
	$terms      = get_terms( [ 'taxonomy' => $taxonomies, 'hide_empty' => false ] );
	if ( is_wp_error( $terms ) ) {
		$terms = [];
	}
	echo '<p>Public taxonomies checked: ' . esc_html( implode( ', ', $taxonomies ) ) . ' (' . esc_html( count( $terms ) ) . ' terms)</p>';

	$live_paths = [];
	foreach ( $posts as $post_id ) {
		$permalink = get_permalink( $post_id );
		if ( $permalink ) {
			$p = $norm( $permalink );
			$live_paths[ $p ] = $post_id;
		}
	}
	foreach ( $terms as $term ) {
		$link = get_term_link( $term );
		if ( ! is_wp_error( $link ) && $link ) {
			$p = $norm( $link );
			if ( ! isset( $live_paths[ $p ] ) ) {
				$live_paths[ $p ] = 'term:' . $term->term_id;
			}
		}
	}
	echo '<p>Live published posts/partners indexed: ' . esc_html( count( $live_paths ) ) . '</p>';

	// Diagnostic only, no write: of EVERY row in this table (enabled or
	// not - this is independent of the disable action above), how many
	// have a "from" address whose final URL segment is an exact,
	// unambiguous match for a currently published item's own slug, under
	// the same expanded post-type list adapt_redirect_old_slug_to_current_item()
	// now checks in functions.php. This is what that function would
	// actually catch on a genuine 404 for that address - it answers
	// whether widening it was worth doing for this specific dataset.
	$live_slugs = [];
	foreach ( $posts as $post_id ) {
		$post_slug = get_post_field( 'post_name', $post_id );
		if ( $post_slug ) {
			$live_slugs[ $post_slug ][] = $post_id;
		}
	}
	// A row whose from-slug matches is only something this fallback would
	// ever actually be asked to resolve if the request reaches a genuine
	// 404 in the first place - i.e. the row is currently DISABLED in this
	// table (an enabled row is still intercepted by Permalinks Customizer
	// itself before WordPress's own 404 handling runs, so the fallback
	// never gets a turn for those, match or no match). Split on that.
	// A match is only a genuine CATCH if the "from" address is actually
	// different from the live item's own current permalink - 2026-12-02
	// spot check found many matches (e.g. /register/advantage, already
	// that product's own real address) are the item's native URL, which
	// WordPress resolves directly without ever reaching is_404() at all,
	// regardless of this table. Those are harmless no-ops, not catches,
	// so they are counted and shown separately rather than inflating the
	// headline number.
	$slug_match_disabled      = [];
	$slug_match_enabled       = [];
	$slug_match_already_live  = 0;
	foreach ( $rows as $row ) {
		$from = $norm( $row['rfrom'] );
		$segs = array_values( array_filter( explode( '/', $from ) ) );
		if ( empty( $segs ) ) {
			continue;
		}
		$last = sanitize_title( end( $segs ) );
		if ( isset( $live_slugs[ $last ] ) && 1 === count( $live_slugs[ $last ] ) ) {
			$match_id = $live_slugs[ $last ][0];
			$match_permalink = $norm( get_permalink( $match_id ) );
			if ( $from === $match_permalink ) {
				++$slug_match_already_live;
				continue; // same address as the item's own URL - never a 404 to begin with.
			}
			$line = $from . ' -> matches ' . get_post_type( $match_id ) . ' id ' . $match_id . ' (' . get_permalink( $match_id ) . ')';
			if ( $is_enabled( $row ) ) {
				$slug_match_enabled[] = $line;
			} else {
				$slug_match_disabled[] = $line;
			}
		}
	}
	echo '<h3>Old-slug fallback coverage check (diagnostic only, no write)</h3>';
	echo '<p>' . esc_html( $slug_match_already_live ) . ' matches were excluded because the "from" address is already that item\'s own current URL (never a 404 regardless of this table - confirmed live, e.g. /register/advantage).</p>';
	echo '<p>Of the remaining genuinely different old addresses, <strong>' . esc_html( count( $slug_match_disabled ) ) . ' are currently DISABLED and match a currently live item under a different address</strong> - these actually reach a genuine 404 today, and this is the real, actionable number for what the widened old-slug fallback in functions.php will catch.</p>';
	echo '<p>' . esc_html( count( $slug_match_enabled ) ) . ' more also match but are still enabled - Permalinks Customizer itself still handles those directly, so the fallback never gets a turn for them; listed only for completeness.</p>';
	echo '<h4>Sample: disabled rows the fallback will catch (up to 60)</h4><pre>' . esc_html( implode( "\n", array_slice( $slug_match_disabled, 0, 60 ) ) ) . '</pre>';
	echo '<h4>Sample: still-enabled rows that also happen to match (up to 20, informational only)</h4><pre>' . esc_html( implode( "\n", array_slice( $slug_match_enabled, 0, 20 ) ) ) . '</pre>';

	// Resolve every ENABLED ROW (not just unique from/to pairs) to its
	// chain terminus, with cycle and contradiction detection, and record
	// each flagged row's real id in $flag_ids. This is what makes it
	// possible to disable exactly the flagged rows afterward rather than
	// only describe them - everything above this point is unchanged
	// read-only analysis.
	$ok           = 0;
	$broken       = 0;
	$cycles       = 0;
	$contra_count = 0;
	$broken_rows  = [];
	$cycle_rows   = [];
	$shadow_count = 0;
	$shadow_rows  = [];
	$flag_ids     = []; // row id => 'shadow' | 'contradiction' | 'cycle' | 'broken'. A row gets exactly one reason, checked in that priority order, so the counts below stay disjoint and sum to $enabled_count.
	foreach ( $enabled_rows as $r ) {
		$id   = $r['id'];
		$from = $r['from'];
		$to   = $r['to'];

		// 2026-12-07: a row whose "from" is itself a currently live
		// item's own address hijacks that live item - Permalinks
		// Customizer redirects the request before WordPress can serve the
		// page that really lives there. Example (audit S-12): the
		// published Cloud, Compute & FinOps Maturity page was being sent
		// to the Digital CX and EX benchmark by one of these rows. A live
		// page should always answer at its own address, so these are
		// flagged first.
		if ( isset( $live_paths[ $from ] ) ) {
			++$shadow_count;
			$flag_ids[ $id ] = 'shadow';
			if ( count( $shadow_rows ) < 60 ) {
				$shadow_rows[] = $from . ' -> ' . $to . ' [from is a live item\'s own address]';
			}
			continue;
		}

		// Contradictory on its own terms: some other enabled row points
		// the reverse direction. Checked first since it's unambiguous.
		if ( isset( $edges[ $to ] ) && in_array( $from, $edges[ $to ], true ) ) {
			++$contra_count;
			$flag_ids[ $id ] = 'contradiction';
			continue;
		}

		$chain    = [ $from, $to ];
		$visited  = [ $from => true, $to => true ];
		$current  = $to;
		$is_cycle = false;
		$hops     = 0;
		while ( isset( $edges[ $current ] ) && $hops < 25 ) {
			$next_options = $edges[ $current ];
			$next         = $next_options[0]; // first match, same as the plugin would likely do.
			if ( isset( $visited[ $next ] ) ) {
				$is_cycle = true;
				break;
			}
			$visited[ $next ] = true;
			$chain[]          = $next;
			$current          = $next;
			++$hops;
		}

		if ( $is_cycle ) {
			++$cycles;
			$flag_ids[ $id ] = 'cycle';
			if ( count( $cycle_rows ) < 40 ) {
				$cycle_rows[] = implode( ' -> ', $chain ) . ' -> (loops back to ' . $next . ')';
			}
			continue;
		}

		if ( isset( $live_paths[ $current ] ) ) {
			++$ok;
		} else {
			++$broken;
			$flag_ids[ $id ] = 'broken';
			if ( count( $broken_rows ) < 60 ) {
				$broken_rows[] = implode( ' -> ', $chain ) . ' [terminus not a currently live page]';
			}
		}
	}

	echo '<h2>Summary</h2><ul>';
	echo '<li>Chains landing on a currently live page (any public post type or term archive): ' . esc_html( $ok ) . '</li>';
	echo '<li>Chains landing somewhere that is NOT currently live: ' . esc_html( $broken ) . '</li>';
	echo '<li>Chains that loop (A eventually leads back to something already visited): ' . esc_html( $cycles ) . '</li>';
	echo '<li>Directly contradictory pairs (A -> B and B -> A both enabled): ' . esc_html( count( $contradictions ) ) . ' (' . esc_html( $contra_count ) . ' individual row(s))</li>';
	echo '<li>Rows that redirect away from a currently live item\'s own address (hijacking that page): ' . esc_html( $shadow_count ) . '</li>';
	echo '<li><strong>Total rows flagged to disable - hijacking + broken + looping + contradictory, deduplicated: ' . esc_html( count( $flag_ids ) ) . '</strong></li>';
	echo '</ul>';

	echo '<h3>Sample: rows hijacking a live address (up to 60)</h3><pre>' . esc_html( implode( "\n", $shadow_rows ) ) . '</pre>';
	echo '<h3>Sample: broken-terminus chains (up to 60)</h3><pre>' . esc_html( implode( "\n", $broken_rows ) ) . '</pre>';
	echo '<h3>Sample: cyclical chains (up to 40)</h3><pre>' . esc_html( implode( "\n", $cycle_rows ) ) . '</pre>';
	echo '<h3>Contradictory pairs (all, capped at 200 shown)</h3><pre>' . esc_html( implode( "\n", array_slice( array_keys( $contradictions ), 0, 200 ) ) ) . '</pre>';

	// Step 5 (staging only, for now): offer to disable exactly the flagged
	// rows. This never deletes anything - it sets the real "enable"
	// column to 0, which is reversible (re-enable a row in the plugin's
	// own UI, or re-run the equivalent UPDATE with 1). The id list used
	// for the UPDATE is the $flag_ids computed above in THIS SAME
	// request's fresh analysis - never anything read from the submitted
	// form - so a tampered POST body cannot target different rows than
	// what this page just showed.
	echo '<h2>Disable flagged rows (sets enable = 0, does not delete)</h2>';

	if ( isset( $_POST['adapt_pc_disable_nonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_pc_disable_nonce'] ) ), 'adapt_pc_disable_flagged' )
		&& ! empty( $_POST['adapt_pc_confirm'] )
	) {
		$ids_to_disable = array_map( 'intval', array_keys( $flag_ids ) );
		$updated        = 0;
		foreach ( array_chunk( $ids_to_disable, 500 ) as $chunk ) {
			if ( empty( $chunk ) ) {
				continue;
			}
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB -- table/column names come from SHOW TABLES/DESCRIBE above, not user input; every id is intval'd and passed as a prepared placeholder.
			$sql = $wpdb->prepare( "UPDATE `{$best_table}` SET `{$col_enable}` = 0 WHERE id IN ( {$placeholders} )", $chunk );
			$wpdb->query( $sql );
			$updated += (int) $wpdb->rows_affected;
		}
		echo '<div class="notice notice-success"><p><strong>Done.</strong> Set enable = 0 on ' . esc_html( $updated ) . ' row(s) (targeted ' . esc_html( count( $ids_to_disable ) ) . '). Reload this page to see fresh before/after numbers.</p></div>';
	} elseif ( isset( $_POST['adapt_pc_disable_nonce'] ) ) {
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed. Reload the page and try again.</p></div>';
	}

	if ( $flag_ids ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_pc_disable_flagged', 'adapt_pc_disable_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_pc_confirm" value="1" required> I understand this will set <code>enable = 0</code> on ' . esc_html( count( $flag_ids ) ) . ' row(s) in <code>' . esc_html( $best_table ) . '</code> on THIS site. Rows are never deleted and this can be undone.</label></p>';
		submit_button( 'Disable these ' . count( $flag_ids ) . ' flagged rows now' );
		echo '</form>';
	} else {
		echo '<p>Nothing flagged - nothing to disable.</p>';
	}

	echo '</div>';
}

/**
 * Temporary, read-only admin report: published items that share one
 * Permalinks Customizer custom permalink (portal audit 2026-11-27, point 1).
 *
 * Re-testing the audit's 602 broken portal links on staging (7 Dec 2026)
 * found a second root cause behind the "redirects to a wrong, unrelated
 * page" rows: several published items hold the exact same custom permalink
 * in Permalinks Customizer's post meta, most likely because the posts were
 * duplicated from one another and the duplicate copied that meta. Only one
 * of them can answer that address, so links to the others land on the
 * wrong item. Example: posts 45749, 51536 and 52584 (three different
 * reports) all use
 * executive-leadership-strategy/data-insights/government-leaders-investment-priorities-and-metrics-for-initiatives-breakdown-by-organisational-size.
 *
 * This page lists every such group and a fix plan, so the fix can be
 * checked before anything is changed. It only writes when the confirmed
 * fix form at the bottom is submitted (see
 * adapt_duplicate_permalinks_fix_section()).
 */
add_action( 'admin_menu', function () {
	add_management_page(
		'Duplicate Permalinks Audit (temp)',
		'Duplicate Permalinks Audit (temp)',
		'manage_options',
		'adapt-duplicate-permalinks-audit',
		'adapt_duplicate_permalinks_audit_page'
	);
} );

function adapt_duplicate_permalinks_audit_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;

	echo '<div class="wrap"><h1>Duplicate custom permalinks (temporary)</h1>';

	// Which meta keys Permalinks Customizer uses on this site.
	$keys = $wpdb->get_results(
		"SELECT meta_key, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key LIKE '%permalink%' GROUP BY meta_key ORDER BY n DESC"
	);
	echo '<h2>Permalink-related meta keys</h2><table class="widefat striped"><tr><th>Meta key</th><th>Rows</th></tr>';
	foreach ( $keys as $k ) {
		echo '<tr><td>' . esc_html( $k->meta_key ) . '</td><td>' . esc_html( $k->n ) . '</td></tr>';
	}
	echo '</table>';

	$structure = get_option( 'permalink_structure' );
	$pc_opts   = $wpdb->get_results( "SELECT option_name, LEFT(option_value, 200) AS v FROM {$wpdb->options} WHERE option_name LIKE 'permalinks_customizer%' OR option_name LIKE 'permalink_customizer%'" );
	echo '<h2>Settings</h2><p>permalink_structure: <code>' . esc_html( $structure ) . '</code></p><table class="widefat striped"><tr><th>Option</th><th>Value (first 200 chars)</th></tr>';
	foreach ( $pc_opts as $o ) {
		echo '<tr><td>' . esc_html( $o->option_name ) . '</td><td><code>' . esc_html( $o->v ) . '</code></td></tr>';
	}
	echo '</table>';

	$meta_key = 'permalink_customizer';
	$groups   = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT TRIM( BOTH '/' FROM pm.meta_value ) AS link, GROUP_CONCAT( p.ID ORDER BY p.post_date ASC ) AS ids, COUNT(*) AS n
			FROM {$wpdb->postmeta} pm
			JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s AND p.post_status = 'publish' AND pm.meta_value <> ''
			GROUP BY TRIM( BOTH '/' FROM pm.meta_value )
			HAVING n > 1
			ORDER BY n DESC",
			$meta_key
		)
	);

	$affected = 0;
	foreach ( $groups as $g ) {
		$affected += (int) $g->n;
	}
	echo '<h2>Shared custom permalinks</h2>';
	echo '<p><strong>' . count( $groups ) . '</strong> addresses are shared by <strong>' . (int) $affected . '</strong> published items (meta key <code>' . esc_html( $meta_key ) . '</code>).</p>';
	echo '<p>"Keeps address" is the item whose own slug matches the shared address, or the oldest item if none match. "Proposed address" for the others keeps the same folders and swaps in the item\'s own slug; "clash" means that proposed address is already used by something else.</p>';

	$all_links = array_flip( array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT TRIM( BOTH '/' FROM meta_value ) FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) ) ) );

	echo '<table class="widefat striped"><tr><th>Shared address</th><th>ID</th><th>Type</th><th>Title</th><th>Own slug</th><th>Published</th><th>Keeps address?</th><th>Proposed address</th></tr>';
	foreach ( $groups as $g ) {
		$ids   = array_map( 'intval', explode( ',', $g->ids ) );
		$last  = basename( $g->link );
		$dir   = trim( dirname( $g->link ), './' );
		$owner = null;
		foreach ( $ids as $id ) {
			if ( get_post_field( 'post_name', $id ) === $last ) {
				$owner = $id;
				break;
			}
		}
		if ( null === $owner ) {
			$owner = $ids[0];
		}
		$first = true;
		foreach ( $ids as $id ) {
			$slug     = get_post_field( 'post_name', $id );
			$proposed = '';
			if ( $id !== $owner ) {
				$proposed = ( $dir ? $dir . '/' : '' ) . $slug;
				$proposed = esc_html( $proposed . '/' ) . ( isset( $all_links[ $proposed ] ) ? ' <strong style="color:#b32d2e">clash</strong>' : '' );
			}
			echo '<tr>';
			echo '<td>' . ( $first ? '<code>' . esc_html( $g->link ) . '</code> (' . (int) $g->n . ')' : '' ) . '</td>';
			echo '<td><a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . (int) $id . '</a></td>';
			echo '<td>' . esc_html( get_post_type( $id ) ) . '</td>';
			echo '<td>' . esc_html( get_the_title( $id ) ) . '</td>';
			echo '<td><code>' . esc_html( $slug ) . '</code></td>';
			echo '<td>' . esc_html( get_the_date( 'Y-m-d', $id ) ) . '</td>';
			echo '<td>' . ( $id === $owner ? 'Yes' : '' ) . '</td>';
			echo '<td>' . ( $proposed ? '<code>' . $proposed . '</code>' : '' ) . '</td>';
			echo '</tr>';
			$first = false;
		}
	}
	echo '</table>';

	adapt_duplicate_permalinks_fix_section( $groups, $meta_key );
	adapt_leading_slash_permalinks_section( $meta_key );

	echo '</div>';
}

/**
 * Custom permalinks stored with a leading slash.
 *
 * Permalinks Customizer stores its addresses without a leading slash, and
 * does not match a request against a value that has one, so the item 404s
 * at its own address (and get_permalink() returns a double slash). Found
 * 7 Dec 2026 on the Cloud, Compute and FinOps Maturity and IT Budget
 * Allocation benchmark pages. This lists every published item affected
 * and, on a confirmed POST, strips the leading slash, keeping the previous
 * value in _adapt_pc_before_slashfix. Values whose trimmed form is already
 * used by another item are skipped.
 */
function adapt_leading_slash_permalinks_section( $meta_key ) {
	global $wpdb;

	// Only public, front-end post types. ACF field groups and other
	// internal types also carry this meta with a leading slash, but it has
	// no effect on any page, so they are left exactly as they are.
	$public_types = get_post_types( [ 'public' => true ], 'names' );
	unset( $public_types['attachment'] );
	$type_list = "'" . implode( "','", array_map( 'esc_sql', array_values( $public_types ) ) ) . "'";

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm.meta_id, pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
			JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type IN ( {$type_list} )",
			$meta_key,
			$wpdb->esc_like( '/' ) . '%'
		)
	);

	$fixable = [];
	$skipped = [];
	foreach ( $rows as $r ) {
		$trimmed = ltrim( $r->meta_value, '/' );
		$used_by = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.post_id <> %d AND p.post_status = 'publish' AND p.post_type IN ( {$type_list} ) AND TRIM( BOTH '/' FROM pm.meta_value ) = %s LIMIT 1",
				$meta_key,
				$r->post_id,
				trim( $trimmed, '/' )
			)
		);
		if ( '' === trim( $trimmed, '/' ) || $used_by ) {
			$skipped[] = [ $r, $used_by ];
		} else {
			$fixable[] = [ $r, $trimmed ];
		}
	}

	echo '<h2>Custom permalinks stored with a leading slash</h2>';
	echo '<p>' . count( $rows ) . ' published meta rows start with a slash. <strong>' . count( $fixable ) . '</strong> can be fixed; ' . count( $skipped ) . ' are skipped because the fixed address is already used by another item.</p>';

	if ( isset( $_POST['adapt_slashfix_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_slashfix_nonce'] ) ), 'adapt_slashfix_permalinks' ) && ! empty( $_POST['adapt_slashfix_confirm'] ) ) {
			$done = 0;
			foreach ( $fixable as $f ) {
				list( $r, $trimmed ) = $f;
				add_post_meta( (int) $r->post_id, '_adapt_pc_before_slashfix', $r->meta_value );
				$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $trimmed ], [ 'meta_id' => (int) $r->meta_id ] );
				wp_cache_delete( (int) $r->post_id, 'post_meta' );
				clean_post_cache( (int) $r->post_id );
				++$done;
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Removed the leading slash from ' . (int) $done . ' row(s). Previous values are saved in _adapt_pc_before_slashfix.</p></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	echo '<table class="widefat striped"><tr><th>ID</th><th>Type</th><th>Title</th><th>Stored value</th><th>Status</th></tr>';
	foreach ( array_slice( $fixable, 0, 200 ) as $f ) {
		$r = $f[0];
		echo '<tr><td>' . (int) $r->post_id . '</td><td>' . esc_html( get_post_type( $r->post_id ) ) . '</td><td>' . esc_html( get_the_title( $r->post_id ) ) . '</td><td><code>' . esc_html( $r->meta_value ) . '</code></td><td>fixable</td></tr>';
	}
	foreach ( $skipped as $sk ) {
		$r = $sk[0];
		echo '<tr><td>' . (int) $r->post_id . '</td><td>' . esc_html( get_post_type( $r->post_id ) ) . '</td><td>' . esc_html( get_the_title( $r->post_id ) ) . '</td><td><code>' . esc_html( $r->meta_value ) . '</code></td><td>skipped, used by ' . (int) $sk[1] . '</td></tr>';
	}
	echo '</table>';

	if ( $fixable ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_slashfix_permalinks', 'adapt_slashfix_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_slashfix_confirm" value="1" required> I understand this removes the leading slash from ' . count( $fixable ) . ' stored permalink(s) on THIS site. Previous values are kept.</label></p>';
		submit_button( 'Remove the leading slash from ' . count( $fixable ) . ' permalink(s)' );
		echo '</form>';
	}
}

/**
 * Build the de-duplication plan for the shared custom permalinks found by
 * adapt_duplicate_permalinks_audit_page(). Only groups with more than one
 * distinct item are real clashes (many groups are one item that simply has
 * the same meta row stored twice, which is harmless). In each real clash
 * the item whose own slug matches the shared address keeps it, or the
 * oldest item if none match. Every other plain post gets the address
 * Permalinks Customizer's own post pattern would give it
 * (url-topic / filter-types / slug), using its own terms. Other post types
 * (speaker and consultant profiles that share a person's name) are listed
 * but left alone.
 *
 * @return array[] One entry per item that is not the keeper.
 */
function adapt_duplicate_permalinks_plan( $groups, $meta_key ) {
	global $wpdb;

	$taken = [];
	// Published items only - revisions carry a copy of this meta too and
	// would otherwise block an address that nothing live is using.
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, TRIM( BOTH '/' FROM pm.meta_value ) AS v FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_status = 'publish'", $meta_key ) ) as $row ) {
		$taken[ $row->v ][ (int) $row->post_id ] = true;
	}

	$first_term_slug = function ( $post_id, $taxonomy ) {
		$terms = wp_get_object_terms( $post_id, $taxonomy, [ 'orderby' => 'name', 'order' => 'ASC' ] );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}
		return $terms[0]->slug;
	};

	$plan     = [];
	$proposed = [];
	foreach ( $groups as $g ) {
		$ids = array_values( array_unique( array_map( 'intval', explode( ',', $g->ids ) ) ) );
		if ( count( $ids ) < 2 ) {
			continue; // same item stored twice - not a real clash.
		}
		$last  = basename( $g->link );
		$parts = explode( '/', $g->link );
		$owner = null;
		foreach ( $ids as $id ) {
			if ( get_post_field( 'post_name', $id ) === $last ) {
				$owner = $id;
				break;
			}
		}
		if ( null === $owner ) {
			$owner = $ids[0]; // GROUP_CONCAT is ordered by post_date, so this is the oldest.
		}
		foreach ( $ids as $id ) {
			if ( $id === $owner ) {
				continue;
			}
			$entry = [
				'id'     => $id,
				'title'  => get_the_title( $id ),
				'type'   => get_post_type( $id ),
				'from'   => $g->link,
				'to'     => '',
				'status' => 'ok',
				'raw'    => (string) get_post_meta( $id, $meta_key, true ),
			];
			if ( 'post' !== $entry['type'] ) {
				$entry['status'] = 'left alone (not a post)';
				$plan[]          = $entry;
				continue;
			}
			$topic = $first_term_slug( $id, 'url-topic' );
			$type  = $first_term_slug( $id, 'filter-types' );
			if ( '' === $topic && count( $parts ) >= 3 ) {
				$topic = $parts[0];
			}
			if ( '' === $type && count( $parts ) >= 3 ) {
				$type = $parts[1];
			}
			$slug = get_post_field( 'post_name', $id );
			if ( '' === $topic || '' === $type || '' === $slug ) {
				$entry['status'] = 'skipped (missing topic, type or slug)';
				$plan[]          = $entry;
				continue;
			}
			$to          = $topic . '/' . $type . '/' . $slug;
			$entry['to'] = $to;
			$others      = isset( $taken[ $to ] ) ? array_diff_key( $taken[ $to ], [ $id => true ] ) : [];
			if ( $others || isset( $proposed[ $to ] ) ) {
				$entry['status'] = 'skipped (address already used)';
			} else {
				$proposed[ $to ] = $id;
			}
			$plan[] = $entry;
		}
	}
	return $plan;
}

/**
 * Show the de-duplication plan and, on a confirmed POST, apply it.
 *
 * The change list is rebuilt fresh in this request (never read from the
 * form), each changed item's previous value is kept in the
 * _adapt_pc_before_dedupe meta so it can be put back, and nothing is
 * deleted.
 */
function adapt_duplicate_permalinks_fix_section( $groups, $meta_key ) {
	$plan = adapt_duplicate_permalinks_plan( $groups, $meta_key );
	$ok   = array_filter( $plan, function ( $e ) {
		return 'ok' === $e['status'];
	} );

	echo '<h2>Fix plan</h2>';
	echo '<p>' . count( $plan ) . ' items in real clashes are not the keeper. <strong>' . count( $ok ) . '</strong> can be given their own address now; the rest are listed with the reason they are left alone.</p>';

	if ( isset( $_POST['adapt_dedupe_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_dedupe_nonce'] ) ), 'adapt_dedupe_permalinks' ) && ! empty( $_POST['adapt_dedupe_confirm'] ) ) {
			$done = 0;
			foreach ( $ok as $e ) {
				if ( '' === get_post_meta( $e['id'], '_adapt_pc_before_dedupe', true ) ) {
					add_post_meta( $e['id'], '_adapt_pc_before_dedupe', $e['raw'], true );
				}
				$slash = ( '/' === substr( $e['raw'], -1 ) ) ? '/' : '';
				update_post_meta( $e['id'], $meta_key, $e['to'] . $slash );
				clean_post_cache( $e['id'] );
				++$done;
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Gave ' . (int) $done . ' item(s) their own address. Previous values are saved in _adapt_pc_before_dedupe. Reload this page to see what is left.</p></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	echo '<table class="widefat striped"><tr><th>ID</th><th>Type</th><th>Title</th><th>Shared address now</th><th>New address</th><th>Status</th></tr>';
	foreach ( $plan as $e ) {
		echo '<tr><td><a href="' . esc_url( get_edit_post_link( $e['id'] ) ) . '">' . (int) $e['id'] . '</a></td><td>' . esc_html( $e['type'] ) . '</td><td>' . esc_html( $e['title'] ) . '</td><td><code>' . esc_html( $e['from'] ) . '</code></td><td><code>' . esc_html( $e['to'] ) . '</code></td><td>' . esc_html( $e['status'] ) . '</td></tr>';
	}
	echo '</table>';

	if ( $ok ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_dedupe_permalinks', 'adapt_dedupe_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_dedupe_confirm" value="1" required> I understand this changes the custom permalink of ' . count( $ok ) . ' item(s) on THIS site. Previous values are kept and nothing is deleted.</label></p>';
		submit_button( 'Give these ' . count( $ok ) . ' items their own address' );
		echo '</form>';
	}
}

/**
 * Explicit 301s for old portal addresses (portal audit 2026-11-27, point 1).
 *
 * After the redirect clean-up and the duplicate permalink fix on staging
 * (7 Dec 2026), these old addresses from the audit's broken-link list still
 * landed on the wrong report or a 404, but each has a confirmed live match:
 * the current item's title and slug match the old address exactly, and the
 * target answers at its own address. Runs on init, before Permalinks
 * Customizer's own redirects, so a wrong row in that plugin's table can't
 * send these anywhere else. Exact path match only.
 */
function adapt_audit_redirect_map() {
	return [
		'applications/data-analysis/expert-presentations/embracing-the-4-pathways-to-transformation' => 'technology-modernisation/edge-presentations/embracing-the-4-pathways-to-transformation-2',
		'applications/data-analysis/workshop-recordings/know-your-customer-the-chief-digital-officer-chief-data-officer' => 'technology-modernisation/analyst-market-briefings/know-your-customer-the-chief-digital-officer-chief-data-officer',
		'applications/top-emerging-technologies/case-studies/case-study-how-carsales-is-using-ai-to-evolve-the-customer-buying-journey-and-corner-a-global-market' => 'technology-modernisation/case-studies/case-study-how-carsales-is-using-ai-to-evolve-the-customer-buying-journey-and-corner-a-global-market',
		'data-ai/culture-literacy/data-insights/the-importance-of-data-driven-mindsets-amongst-executive-leadership' => 'ai-innovation/market-narratives/the-importance-of-data-driven-mindsets-amongst-executive-leadership-2',
		'data-ai/data-storage-management-and-governance/case-studies/case-study-how-to-become-insights-driven' => 'data-platforms-strategy/case-studies/case-study-how-to-become-insights-driven',
		'digital-transformation/digital-workplace/case-studies/how-northern-beaches-council-is-hitting-esg-goals-and-building-a-resilient-and-trustworthy-community' => 'technology-modernisation/case-studies/how-northern-beaches-council-is-hitting-esg-goals-and-building-a-resilient-and-trustworthy-community',
		'digital-transformation/strategies-processes/workshop-recordings/know-your-customer-what-are-local-cios-prioritising-in-2024' => 'technology-modernisation/analyst-market-briefings/know-your-customer-what-are-local-cios-prioritising-in-2024',
		'finance/relationships/case-studies/use-connected-evolutionary-business-value-mapping-to-improve-it-prioritisation' => 'finance-transformation/case-studies/use-connected-evolutionary-business-value-mapping-to-improve-it-prioritisation',
		'finance/strategies-processes/market-trend-reports/how-can-australian-cfos-enable-modernisation-and-lead-business-change-in-2023-2' => 'finance-transformation/market-trend-reports/how-can-australian-cfos-enable-modernisation-and-lead-business-change-in-2023',
		'finance/strategies-processes/workshop-recordings/know-your-customer-how-to-influence-the-cfo-for-sales-and-marketing-leaders' => 'finance-transformation/analyst-market-briefings/know-your-customer-how-to-influence-the-cfo-for-sales-and-marketing-leaders',
		'security/strategies-processes/expert-presentations/competing-on-experience-the-journey-to-frictionless-security' => 'security-risk/edge-presentations/competing-on-experience-the-journey-to-frictionless-security-2',
		'security/strategies-processes/workshop-recordings/know-your-customer-2024-a-nz-security-ciso-insights' => 'security-risk/analyst-market-briefings/know-your-customer-2024-a-nz-security-ciso-insights',
		'strategic-business-initiatives/top-10-strategic-priorities/community-interviews/former-cia-ciso-william-macmillan-warns-australian-organisations-not-to-delay-cyber-essentials' => 'executive-leadership-strategy/community-interviews/former-cia-ciso-william-macmillan-warns-australian-organisations-not-to-delay-cyber-essentials',
		'strategic-business-initiatives/top-10-strategic-priorities/community-interviews/maybe-only-the-occasional-exceptional-ai-project-needs-to-work-out-evolved-ais-dr-michael-kollo' => 'executive-leadership-strategy/community-interviews/maybe-only-the-occasional-exceptional-ai-project-needs-to-work-out-evolved-ais-dr-michael-kollo',
		'strategic-business-initiatives/top-10-strategic-priorities/expert-presentations/mit-research-why-top-performing-companies-focus-on-customer-domains-not-industries' => 'executive-leadership-strategy/edge-presentations/mit-research-why-top-performing-companies-focus-on-customer-domains-not-industries-mit-research-why-top-performing-companies-focus-on-customer-domains-not-industries',
		'strategic-business-initiatives/top-10-strategic-priorities/gtm-insights/ai-hype-leading-to-unfufilled-promises-and-low-returns-but-were-still-in-the-early-stages-david-heacock' => 'executive-leadership-strategy/gtm-insights/ai-hype-leading-to-unfufilled-promises-and-low-returns-but-were-still-in-the-early-stages-david-heacock',
		'data-ai/data-storage-management-and-governance/data-insights/adapts-essential-8-regulatory-imperatives-for-2024-25' => 'data-platforms-strategy/data-insights/adapts-essential-8-regulatory-imperatives-for-2024-25',
		'strategic-business-initiatives/it-organisation-models/best-practices/adapts-connected-collective-how-can-australian-executives-overcome-the-barriers-to-building-and-maintaining-market-advantage' => 'executive-leadership-strategy/community-intelligence-reports/adapts-connected-collective-how-can-australian-executives-overcome-the-barriers-to-building-and-maintaining-market-advantage',
		'strategic-business-initiatives/top-10-strategic-priorities/community-interviews/ai-should-augment-not-replace-roles-quts-professor-marek-kowalkiewicz' => 'executive-leadership-strategy/community-interviews/ai-should-augment-not-replace-roles-quts-professor-marek-kowalkiewicz',
		'strategic-business-initiatives/top-10-strategic-priorities/community-interviews/boards-still-viewing-cyber-as-somebody-elses-problem-revio-cyber-securitys-john-baird' => 'executive-leadership-strategy/gtm-insights/boards-still-viewing-cyber-as-somebody-elses-problem-revio-cyber-securitys-john-baird',
	];
}

function adapt_apply_audit_redirect_map() {
	if ( is_admin() || wp_doing_ajax() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) {
		return;
	}
	$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	if ( ! $path ) {
		return;
	}
	$key = strtolower( trim( rawurldecode( $path ), '/' ) );
	$map = adapt_audit_redirect_map();
	if ( ! isset( $map[ $key ] ) ) {
		return;
	}
	wp_safe_redirect( home_url( '/' . $map[ $key ] ), 301, 'ADAPT audit map' );
	exit;
}
add_action( 'init', 'adapt_apply_audit_redirect_map', 1 );

/**
 * Temporary admin tool: gated download links that don't point at a
 * protected file (portal audit 2026-11-27, download faults P-0607/P-0609).
 *
 * 7 Dec 2026: those two items' download_url held the address of the PDF's
 * media library page (e.g. /adapt-research-market-trend-report-...), not
 * the PDF itself. The download handler could not resolve it to a file, so
 * the button returned the web page, and because the file was never
 * relocated the PDF stayed publicly downloadable at its normal uploads
 * address. This page lists every published item with the same problem,
 * plus items whose download file is still sitting in the public uploads
 * folder, and on a confirmed POST points each media-page link at its file
 * and runs the existing relocation (adapt_relocate_gated_downloads()) so
 * the file moves into protected-reports.
 */
add_action( 'admin_menu', function () {
	add_management_page(
		'Download Links Audit (temp)',
		'Download Links Audit (temp)',
		'manage_options',
		'adapt-download-links-audit',
		'adapt_download_links_audit_page'
	);
} );

function adapt_download_links_audit_rows() {
	global $wpdb;
	$home = untrailingslashit( home_url() );
	$rows = $wpdb->get_results(
		"SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
		JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		WHERE p.post_status = 'publish' AND p.post_type NOT IN ( 'revision', 'acf-field', 'acf-field-group' )
		AND pm.meta_key LIKE '%download_url' AND pm.meta_key NOT LIKE '\\_%' AND pm.meta_value LIKE 'http%'"
	);
	$out = [];
	foreach ( $rows as $r ) {
		$value = trim( $r->meta_value );
		$entry = [
			'row'    => $r,
			'status' => '',
			'file'   => '',
		];
		if ( false !== strpos( $value, '/protected-reports/' ) ) {
			continue; // already protected.
		}
		if ( false !== strpos( $value, '/wp-content/uploads/' ) ) {
			$upload_dir = wp_get_upload_dir();
			$src        = adapt_resolve_upload_path_from_url( $value, $upload_dir );
			if ( $src && file_exists( $src ) ) {
				$entry['status'] = 'public file';
			} else {
				// The file may already have been moved into protected-reports by
				// another field or post that pointed at the same upload, leaving
				// this field with the old address. Repoint it when the moved copy
				// is there.
				$entry['status'] = 'file missing';
				$basename        = $src ? basename( $src ) : '';
				foreach ( $basename ? [ $basename, (int) $r->post_id . '_' . $basename ] : [] as $candidate ) {
					if ( file_exists( $upload_dir['basedir'] . '/protected-reports/' . $candidate ) ) {
						$entry['status'] = 'moved';
						$entry['file']   = $upload_dir['baseurl'] . '/protected-reports/' . $candidate;
						break;
					}
				}
			}
			$out[] = $entry;
			continue;
		}
		if ( 0 !== strpos( $value, $home ) ) {
			continue; // external link, e.g. HubSpot - not ours to move.
		}
		$path = trim( (string) wp_parse_url( $value, PHP_URL_PATH ), '/' );
		$slug = basename( $path );
		$att  = $slug ? get_posts( [
			'name'           => $slug,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => 2,
			'no_found_rows'  => true,
		] ) : [];
		if ( 1 === count( $att ) && get_attached_file( $att[0]->ID ) && file_exists( get_attached_file( $att[0]->ID ) ) ) {
			$entry['status'] = 'media page';
			$entry['file']   = wp_get_attachment_url( $att[0]->ID );
		} else {
			$entry['status'] = 'not a file';
		}
		$out[] = $entry;
	}
	return $out;
}

function adapt_download_links_audit_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<div class="wrap"><h1>Download links audit (temporary)</h1>';

	$rows   = adapt_download_links_audit_rows();
	$counts = array_count_values( wp_list_pluck( $rows, 'status' ) );
	echo '<p>Published download links that are not in protected-reports: ' . count( $rows ) . '. ';
	foreach ( $counts as $k => $v ) {
		echo esc_html( $k ) . ': <strong>' . (int) $v . '</strong>. ';
	}
	echo '</p><p><strong>media page</strong> = points at a media library page whose file exists (fixable). <strong>public file</strong> = a real file still in public uploads (fixable by relocating). <strong>moved</strong> = the file is already in protected-reports but this field still has the old address (fixable by repointing). <strong>file missing</strong> / <strong>not a file</strong> = needs the report file re-uploaded.</p>';

	$fixable_posts = [];
	foreach ( $rows as $e ) {
		if ( in_array( $e['status'], [ 'media page', 'public file', 'moved' ], true ) ) {
			$fixable_posts[ (int) $e['row']->post_id ] = true;
		}
	}

	if ( isset( $_POST['adapt_dlfix_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_dlfix_nonce'] ) ), 'adapt_dlfix' ) && ! empty( $_POST['adapt_dlfix_confirm'] ) ) {
			foreach ( $rows as $e ) {
				if ( in_array( $e['status'], [ 'media page', 'moved' ], true ) ) {
					add_post_meta( (int) $e['row']->post_id, '_adapt_dl_before_fix', wp_slash( $e['row']->meta_key . '|' . $e['row']->meta_value ) );
					update_post_meta( (int) $e['row']->post_id, $e['row']->meta_key, wp_slash( $e['file'] ) );
				}
			}
			foreach ( array_keys( $fixable_posts ) as $pid ) {
				adapt_relocate_gated_downloads( $pid );
				clean_post_cache( $pid );
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Processed ' . count( $fixable_posts ) . ' item(s). Reload this page to see what is left.</p></div></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	echo '<table class="widefat striped"><tr><th>ID</th><th>Title</th><th>Field</th><th>Current value</th><th>Status</th><th>File found</th></tr>';
	foreach ( $rows as $e ) {
		$r = $e['row'];
		echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . (int) $r->post_id . '</a></td><td>' . esc_html( get_the_title( $r->post_id ) ) . '</td><td><code>' . esc_html( $r->meta_key ) . '</code></td><td><code>' . esc_html( $r->meta_value ) . '</code></td><td>' . esc_html( $e['status'] ) . '</td><td><code>' . esc_html( $e['file'] ) . '</code></td></tr>';
	}
	echo '</table>';

	if ( $fixable_posts ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_dlfix', 'adapt_dlfix_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_dlfix_confirm" value="1" required> I understand this points media-page and moved links at their file and moves the files for ' . count( $fixable_posts ) . ' item(s) into protected-reports on THIS site. Previous values are kept in _adapt_dl_before_fix.</label></p>';
		submit_button( 'Fix ' . count( $fixable_posts ) . ' item(s)' );
		echo '</form>';
	}
	adapt_hidden_download_section();
	echo '</div>';
}

/**
 * Hidden downloads (audit P-0608). Some posts still carry post_layout_type =
 * slide-layout from an older field setup. The edit screen no longer shows
 * that field or the slide preview module, so editors attach the report to
 * preview_module, but single-post.php still renders the empty slide preview
 * and the page shows no download button. Clearing the stale layout value
 * lets the page render preview_module with its download. Only posts in a
 * content type that renders preview_module are listed.
 */
function adapt_hidden_download_rows() {
	global $wpdb;
	$ids = $wpdb->get_col(
		"SELECT p.ID FROM {$wpdb->posts} p
		JOIN {$wpdb->postmeta} lt ON lt.post_id = p.ID AND lt.meta_key = 'post_layout_type' AND lt.meta_value = 'slide-layout'
		JOIN {$wpdb->postmeta} pd ON pd.post_id = p.ID AND pd.meta_key = 'preview_module_0_download' AND pd.meta_value <> ''
		LEFT JOIN {$wpdb->postmeta} sd ON sd.post_id = p.ID AND sd.meta_key = 'slide_preview_module_0_download'
		WHERE p.post_status = 'publish' AND p.post_type = 'post' AND ( sd.meta_value IS NULL OR sd.meta_value = '' )"
	);
	$out = [];
	foreach ( $ids as $id ) {
		$file = get_attached_file( (int) get_post_meta( $id, 'preview_module_0_download', true ) );
		if ( $file && file_exists( $file ) && has_term( [ 'data-insights', 'market-narratives', 'persona-profiles' ], 'filter-types', $id ) ) {
			$out[ (int) $id ] = basename( $file );
		}
	}
	return $out;
}

function adapt_hidden_download_section() {
	$rows = adapt_hidden_download_rows();
	echo '<h2>Download attached but not shown</h2><p>Posts whose report is attached in the preview module but whose page shows the old slide preview with no download button: <strong>' . count( $rows ) . '</strong>.</p>';

	if ( isset( $_POST['adapt_hiddendl_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_hiddendl_nonce'] ) ), 'adapt_hiddendl' ) && ! empty( $_POST['adapt_hiddendl_confirm'] ) ) {
			foreach ( array_keys( $rows ) as $id ) {
				add_post_meta( $id, '_adapt_dl_before_fix', 'post_layout_type|slide-layout' );
				delete_post_meta( $id, 'post_layout_type' );
				clean_post_cache( $id );
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $id );
				}
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Cleared the old slide layout on ' . count( $rows ) . ' post(s). The previous value is kept in _adapt_dl_before_fix.</p></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	if ( ! $rows ) {
		return;
	}
	echo '<table class="widefat striped"><tr><th>ID</th><th>Title</th><th>Attached report</th></tr>';
	foreach ( $rows as $id => $file ) {
		echo '<tr><td><a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . (int) $id . '</a></td><td><a href="' . esc_url( get_permalink( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></td><td><code>' . esc_html( $file ) . '</code></td></tr>';
	}
	echo '</table><form method="post">';
	wp_nonce_field( 'adapt_hiddendl', 'adapt_hiddendl_nonce' );
	echo '<p><label><input type="checkbox" name="adapt_hiddendl_confirm" value="1" required> I understand this clears the old slide layout setting on ' . count( $rows ) . ' post(s) on THIS site so the attached report shows. The previous value is kept.</label></p>';
	submit_button( 'Show the download on ' . count( $rows ) . ' post(s)' );
	echo '</form>';
}

/**
 * Temporary admin tool: replace dead external links found by the portal
 * audit (2026-11-27, point 2) with a current source.
 *
 * Each entry below is a dead link from the audit's Platform issues tab
 * and a replacement checked live on 7 Dec 2026 (mostly the same article at
 * its new home, e.g. CRN Australia is now techpartner.news). The audit
 * truncated some long addresses, so most entries match on the start of the
 * address. Links with no current source are not in this list - removing
 * them is left to ADAPT.
 *
 * The page previews every match in published post content and in plain
 * (non-serialised) custom fields. A confirmed POST swaps the href only,
 * writing directly so no other save hooks run, and records each change in
 * the _adapt_linkfix_log meta so it can be reversed.
 */
function adapt_audit_link_replacements() {
	return [
		// [ regex for the old href, replacement URL, audit IDs ].
		[ '#^https?://(www\.)?crn\.com\.au/news/brisbanes-max-kelsen-secures-data-platform-trial-with-peter-ma#i', 'https://www.techpartner.news/news/brisbanes-max-kelsen-secures-data-platform-trial-with-peter-maccallum-cancer-centre-587740', 'P-0682' ],
		[ '#^https?://(www\.)?crn\.com\.au/feature/carsales-uses-ai-amazon-web-services-to-drive-innovation-48#i', 'https://www.techpartner.news/feature/carsales-uses-ai-amazon-web-services-to-drive-innovation-487036', 'P-0708' ],
		[ '#^https?://assets\.kpmg\.com/content/dam/kpmg/au/pdf/2025/trust-in-ai-global-insights-2025-full#i', 'https://kpmg.com/au/en/insights/artificial-intelligence-ai/trust-in-ai-global-insights-2025.html', 'P-0683' ],
		[ '#^https?://(www\.)?imasons\.org/geekism/a-new-methodology/?$#i', 'https://www.datacenterknowledge.com/business/why-ebay-s-digital-service-efficiency-changes-the-game', 'P-0686, P-0691, P-0700, P-0711' ],
		[ '#^https?://(www\.)?allens\.com\.au/globalassets/pdfs/insights/data-privacy/data-retention-and-destr#i', 'https://allens.com.au/insights-news/insights/2023/04/designing-and-implementing-a-data-retention-and-destruction-program-updates-in-2023', 'P-0698, P-0706' ],
		[ '#^https?://(www\.)?legal500\.com/c/australia/data-protection/?$#i', 'https://www.legal500.com/c/australia/data-protection-and-cyber-security', 'P-0699' ],
		[ '#^https?://(www\.)?skynews\.com\.au/business/tech-and-innovation/crowdstrike-president-michael-sent#i', 'https://aapnews.aap.com.au/news/it-outage-compensation-talk-inevitable-crowdstrike', 'P-0705' ],
		[ '#^https?://(www\.)?airsgroup\.ai/artificial-intelligence-governance/?$#i', 'https://ai.wharton.upenn.edu/artificial-intelligence-risk-governance/', 'P-0707' ],
	];
}

add_action( 'admin_menu', function () {
	add_management_page(
		'Audit Link Replacements (temp)',
		'Audit Link Replacements (temp)',
		'manage_options',
		'adapt-audit-link-replacements',
		'adapt_audit_link_replacements_page'
	);
} );

/**
 * Find every href in $text that matches one of the replacement rules.
 *
 * @return array[] [ old href, new href, audit IDs ].
 */
function adapt_audit_link_matches( $text ) {
	$found = [];
	if ( ! preg_match_all( '#href\s*=\s*(["\'])(https?://[^"\']+)\1#i', (string) $text, $m ) ) {
		return $found;
	}
	foreach ( array_unique( $m[2] ) as $href ) {
		foreach ( adapt_audit_link_replacements() as $rule ) {
			if ( preg_match( $rule[0], html_entity_decode( $href ) ) ) {
				$found[] = [ $href, $rule[1], $rule[2] ];
				break;
			}
		}
	}
	return $found;
}

function adapt_audit_link_replacements_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	echo '<div class="wrap"><h1>Audit link replacements (temporary)</h1>';

	$domains = [ 'crn.com.au', 'assets.kpmg.com', 'imasons.org', 'allens.com.au', 'legal500.com', 'skynews.com.au', 'airsgroup.ai' ];
	$like    = implode( ' OR ', array_map( function ( $d ) use ( $wpdb ) {
		return $wpdb->prepare( 'x LIKE %s', '%' . $wpdb->esc_like( $d ) . '%' );
	}, $domains ) );

	$targets = [];
	$posts   = $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ( 'revision', 'acf-field', 'acf-field-group' ) AND ( " . str_replace( 'x LIKE', 'post_content LIKE', $like ) . ' )' );
	foreach ( $posts as $p ) {
		$matches = adapt_audit_link_matches( $p->post_content );
		if ( $matches ) {
			$targets[] = [ 'kind' => 'content', 'id' => (int) $p->ID, 'meta_id' => 0, 'key' => 'post_content', 'text' => $p->post_content, 'matches' => $matches ];
		}
	}
	$metas = $wpdb->get_results( "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_status = 'publish' AND pm.meta_key NOT LIKE '\\_%' AND ( " . str_replace( 'x LIKE', 'pm.meta_value LIKE', $like ) . ' )' );
	foreach ( $metas as $mrow ) {
		if ( is_serialized( $mrow->meta_value ) ) {
			continue;
		}
		$matches = adapt_audit_link_matches( $mrow->meta_value );
		if ( $matches ) {
			$targets[] = [ 'kind' => 'meta', 'id' => (int) $mrow->post_id, 'meta_id' => (int) $mrow->meta_id, 'key' => $mrow->meta_key, 'text' => $mrow->meta_value, 'matches' => $matches ];
		}
	}

	$total = 0;
	foreach ( $targets as $t ) {
		$total += count( $t['matches'] );
	}
	echo '<p><strong>' . (int) $total . '</strong> dead links found in ' . count( $targets ) . ' field(s) across ' . count( array_unique( wp_list_pluck( $targets, 'id' ) ) ) . ' item(s).</p>';

	if ( isset( $_POST['adapt_linkfix_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_linkfix_nonce'] ) ), 'adapt_linkfix' ) && ! empty( $_POST['adapt_linkfix_confirm'] ) ) {
			$done = 0;
			foreach ( $targets as $t ) {
				$new_text = $t['text'];
				foreach ( $t['matches'] as $mt ) {
					$new_text = str_replace( [ '"' . $mt[0] . '"', "'" . $mt[0] . "'" ], [ '"' . $mt[1] . '"', "'" . $mt[1] . "'" ], $new_text );
					add_post_meta( $t['id'], '_adapt_linkfix_log', $t['key'] . '|' . $mt[0] . '|' . $mt[1] );
					++$done;
				}
				if ( 'content' === $t['kind'] ) {
					$wpdb->update( $wpdb->posts, [ 'post_content' => $new_text ], [ 'ID' => $t['id'] ] );
				} else {
					$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $new_text ], [ 'meta_id' => $t['meta_id'] ] );
					wp_cache_delete( $t['id'], 'post_meta' );
				}
				clean_post_cache( $t['id'] );
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Replaced ' . (int) $done . ' link(s). Each change is logged in _adapt_linkfix_log on its item.</p></div></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	echo '<table class="widefat striped"><tr><th>ID</th><th>Title</th><th>Field</th><th>Dead link</th><th>Replacement</th><th>Audit</th></tr>';
	foreach ( $targets as $t ) {
		foreach ( $t['matches'] as $mt ) {
			echo '<tr><td><a href="' . esc_url( get_edit_post_link( $t['id'] ) ) . '">' . (int) $t['id'] . '</a></td><td>' . esc_html( get_the_title( $t['id'] ) ) . '</td><td><code>' . esc_html( $t['key'] ) . '</code></td><td><code>' . esc_html( $mt[0] ) . '</code></td><td><code>' . esc_html( $mt[1] ) . '</code></td><td>' . esc_html( $mt[2] ) . '</td></tr>';
		}
	}
	echo '</table>';

	if ( $total ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_linkfix', 'adapt_linkfix_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_linkfix_confirm" value="1" required> I understand this replaces ' . (int) $total . ' link(s) on THIS site. Each change is logged so it can be reversed.</label></p>';
		submit_button( 'Replace ' . (int) $total . ' link(s)' );
		echo '</form>';
	}
	echo '</div>';
}

/**
 * Audit Internal Links (temporary tool, audit point 1).
 *
 * The 27 Nov 2026 audit found 602 links inside articles pointing at old
 * portal addresses. The redirects added since then make most of them land on
 * the right report, but the article text still carries the old address. This
 * tool rewrites those links to the current address, so they no longer depend
 * on a redirect.
 *
 * The old-to-new list lives in includes/_audit-internal-link-map.php (paths
 * only). Before anything is changed, every new address is checked against a
 * published item on THIS site; addresses that do not match are skipped and
 * listed. Only the path of each href is changed - the domain, query string
 * and anchor are kept. The page previews every match in published post
 * content and in plain (non-serialised) custom fields. A confirmed POST writes
 * directly, keeps the previous field value in _adapt_intlink_backup and logs
 * each change in _adapt_intlink_log so it can be reversed.
 */
add_action( 'admin_menu', function () {
	add_management_page(
		'Audit Internal Links (temp)',
		'Audit Internal Links (temp)',
		'manage_options',
		'adapt-audit-internal-links',
		'adapt_audit_internal_links_page'
	);
} );

/**
 * The old-to-new map, keyed by lowercase old path without a trailing slash.
 */
function adapt_audit_internal_link_map() {
	static $map = null;
	if ( null === $map ) {
		$map = [];
		$raw = include get_template_directory() . '/includes/_audit-internal-link-map.php';
		foreach ( (array) $raw as $old => $new ) {
			$map[ strtolower( untrailingslashit( $old ) ) ] = $new;
		}
	}
	return $map;
}

/**
 * True when $path is the permalink of a published item on this site.
 */
function adapt_audit_internal_target_is_live( $path ) {
	static $cache = [];
	$key = strtolower( untrailingslashit( $path ) );
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	$slug  = basename( $key );
	$types = array_values( get_post_types( [ 'public' => true ] ) );
	$ids   = get_posts( [
		'name'             => $slug,
		'post_type'        => $types,
		'post_status'      => 'publish',
		'posts_per_page'   => 10,
		'fields'           => 'ids',
		'suppress_filters' => true,
	] );
	$live = false;
	foreach ( $ids as $id ) {
		$link_path = strtolower( untrailingslashit( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) ) );
		if ( $link_path === $key ) {
			$live = true;
			break;
		}
	}
	if ( ! $live ) {
		// A listing page: a public taxonomy term archive whose address matches.
		foreach ( get_taxonomies( [ 'public' => true ] ) as $tax ) {
			$term = get_term_by( 'slug', $slug, $tax );
			if ( $term && ! is_wp_error( $term ) ) {
				$term_link = get_term_link( $term );
				if ( ! is_wp_error( $term_link ) && strtolower( untrailingslashit( (string) wp_parse_url( $term_link, PHP_URL_PATH ) ) ) === $key ) {
					$live = true;
					break;
				}
			}
		}
	}
	$cache[ $key ] = $live;
	return $live;
}

/**
 * The address to use for a mapped target on this site: the target itself when
 * it is a published item's permalink, otherwise the permalink of the one
 * published item with the same slug (production files some items under a
 * different content type than staging). Empty when neither applies.
 */
function adapt_audit_internal_resolve_target( $path ) {
	if ( adapt_audit_internal_target_is_live( $path ) ) {
		return $path;
	}
	$ids = get_posts( [
		'name'             => basename( strtolower( untrailingslashit( $path ) ) ),
		'post_type'        => array_values( get_post_types( [ 'public' => true ] ) ),
		'post_status'      => 'publish',
		'posts_per_page'   => 2,
		'fields'           => 'ids',
		'suppress_filters' => true,
	] );
	if ( 1 !== count( $ids ) ) {
		return '';
	}
	$link = (string) wp_parse_url( get_permalink( $ids[0] ), PHP_URL_PATH );
	return $link ? untrailingslashit( $link ) : '';
}

/**
 * Find every internal href in $text whose path is in the map.
 *
 * @return array[] [ old href, new href ].
 */
function adapt_audit_internal_link_matches( $text, $map, $live ) {
	$found = [];
	if ( ! preg_match_all( '#href\s*=\s*(["\'])(.*?)\1#is', (string) $text, $m ) ) {
		return $found;
	}
	foreach ( array_unique( $m[2] ) as $href ) {
		// Also catches links written without https:// (research.adapt.com.au/...),
		// which browsers treat as a path on the current page.
		if ( ! preg_match( '#^((?:https?:)?//[a-z0-9.-]*adapt\.com\.au|(?:www\.)?research\.adapt\.com\.au)?(/[^?\#]*)(.*)$#i', $href, $parts ) ) {
			continue;
		}
		$key = strtolower( untrailingslashit( rawurldecode( $parts[2] ) ) );
		if ( ! isset( $map[ $key ] ) || empty( $live[ $key ] ) ) {
			continue;
		}
		$prefix  = ( '' !== $parts[1] && false === strpos( $parts[1], '//' ) ) ? 'https://' . $parts[1] : $parts[1];
		$found[] = [ $href, $prefix . $map[ $key ] . $parts[3] ];
	}
	return $found;
}

function adapt_audit_internal_links_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	@set_time_limit( 300 );
	echo '<div class="wrap"><h1>Audit internal links (temporary)</h1>';

	$map     = adapt_audit_internal_link_map();
	$live    = [];
	$skipped = [];
	$moved   = 0;
	foreach ( $map as $old => $new ) {
		$resolved = adapt_audit_internal_resolve_target( $new );
		if ( '' !== $resolved && $resolved !== $new ) {
			$map[ $old ] = $resolved;
			$moved++;
		}
		$live[ $old ] = '' !== $resolved;
		if ( ! $live[ $old ] ) {
			$skipped[ $old ] = $new;
		}
	}
	echo '<p>' . count( $map ) . ' old addresses in the list; ' . ( count( $map ) - count( $skipped ) ) . ' have a current address that is a published item on this site (' . (int) $moved . ' of them found at a different address on this site by their slug). ' . count( $skipped ) . ' are skipped.</p>';

	// Prefilter in SQL on the last part of each old address, then match exactly in PHP.
	$slugs = array_unique( array_map( 'basename', array_keys( array_diff_key( $map, $skipped ) ) ) );
	$targets = [];
	if ( $slugs ) {
		$like = implode( ' OR ', array_map( function ( $s ) use ( $wpdb ) {
			return $wpdb->prepare( 'x LIKE %s', '%' . $wpdb->esc_like( $s ) . '%' );
		}, $slugs ) );

		$posts = $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ( 'revision', 'acf-field', 'acf-field-group', 'nav_menu_item' ) AND ( " . str_replace( 'x LIKE', 'post_content LIKE', $like ) . ' )' );
		foreach ( $posts as $p ) {
			$matches = adapt_audit_internal_link_matches( $p->post_content, $map, $live );
			if ( $matches ) {
				$targets[] = [ 'kind' => 'content', 'id' => (int) $p->ID, 'meta_id' => 0, 'key' => 'post_content', 'text' => $p->post_content, 'matches' => $matches ];
			}
		}
		unset( $posts );

		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_id > %d AND p.post_status = 'publish' AND p.post_type NOT IN ( 'revision', 'acf-field', 'acf-field-group', 'nav_menu_item' ) AND pm.meta_key NOT LIKE '\\_%%' AND ( " . str_replace( [ 'x LIKE', '%' ], [ 'pm.meta_value LIKE', '%%' ], $like ) . ' ) ORDER BY pm.meta_id LIMIT 300', $last ) );
			foreach ( $rows as $mrow ) {
				$last = (int) $mrow->meta_id;
				if ( is_serialized( $mrow->meta_value ) ) {
					continue;
				}
				$matches = adapt_audit_internal_link_matches( $mrow->meta_value, $map, $live );
				if ( $matches ) {
					$targets[] = [ 'kind' => 'meta', 'id' => (int) $mrow->post_id, 'meta_id' => (int) $mrow->meta_id, 'key' => $mrow->meta_key, 'text' => $mrow->meta_value, 'matches' => $matches ];
				}
			}
		} while ( count( $rows ) === 300 );
	}

	$total = 0;
	foreach ( $targets as $t ) {
		$total += count( $t['matches'] );
	}
	echo '<p><strong>' . (int) $total . '</strong> old links found in ' . count( $targets ) . ' field(s) across ' . count( array_unique( wp_list_pluck( $targets, 'id' ) ) ) . ' item(s).</p>';

	if ( isset( $_POST['adapt_intlink_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_intlink_nonce'] ) ), 'adapt_intlink' ) && ! empty( $_POST['adapt_intlink_confirm'] ) ) {
			$done  = 0;
			$items = [];
			foreach ( $targets as $t ) {
				$new_text = $t['text'];
				foreach ( $t['matches'] as $mt ) {
					$new_text = str_replace( [ '"' . $mt[0] . '"', "'" . $mt[0] . "'" ], [ '"' . $mt[1] . '"', "'" . $mt[1] . "'" ], $new_text );
				}
				if ( $new_text === $t['text'] ) {
					continue;
				}
				add_post_meta( $t['id'], '_adapt_intlink_backup', wp_slash( [ 'field' => $t['key'], 'meta_id' => $t['meta_id'], 'before' => $t['text'] ] ) );
				foreach ( $t['matches'] as $mt ) {
					add_post_meta( $t['id'], '_adapt_intlink_log', wp_slash( $t['key'] . '|' . $mt[0] . '|' . $mt[1] ) );
					++$done;
				}
				if ( 'content' === $t['kind'] ) {
					$wpdb->update( $wpdb->posts, [ 'post_content' => $new_text ], [ 'ID' => $t['id'] ] );
				} else {
					$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $new_text ], [ 'meta_id' => $t['meta_id'] ] );
					wp_cache_delete( $t['id'], 'post_meta' );
				}
				$items[ $t['id'] ] = true;
			}
			foreach ( array_keys( $items ) as $id ) {
				clean_post_cache( $id );
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $id );
				}
			}
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Rewrote ' . (int) $done . ' link(s) in ' . count( $items ) . ' item(s). Previous field values are kept in _adapt_intlink_backup and each change is logged in _adapt_intlink_log.</p></div></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}

	if ( $total ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_intlink', 'adapt_intlink_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_intlink_confirm" value="1" required> I understand this rewrites ' . (int) $total . ' link(s) on THIS site. Previous values are kept so it can be reversed.</label></p>';
		submit_button( 'Rewrite ' . (int) $total . ' link(s)' );
		echo '</form>';
	}

	echo '<h2>Links to rewrite</h2><table class="widefat striped"><tr><th>ID</th><th>Title</th><th>Field</th><th>Old link</th><th>New link</th></tr>';
	foreach ( $targets as $t ) {
		foreach ( $t['matches'] as $mt ) {
			echo '<tr><td><a href="' . esc_url( get_edit_post_link( $t['id'] ) ) . '">' . (int) $t['id'] . '</a></td><td>' . esc_html( get_the_title( $t['id'] ) ) . '</td><td><code>' . esc_html( $t['key'] ) . '</code></td><td><code>' . esc_html( $mt[0] ) . '</code></td><td><code>' . esc_html( $mt[1] ) . '</code></td></tr>';
		}
	}
	echo '</table>';

	if ( $skipped ) {
		echo '<h2>Skipped: current address not found on this site</h2><table class="widefat striped"><tr><th>Old address</th><th>Expected current address</th></tr>';
		foreach ( $skipped as $old => $new ) {
			echo '<tr><td><code>' . esc_html( $old ) . '</code></td><td><code>' . esc_html( $new ) . '</code></td></tr>';
		}
		echo '</table>';
	}
	echo '</div>';
}

/**
 * Audit Tag Proposals (temporary tool, audit points 5 to 7).
 *
 * Applies the rows ADAPT approved in the returned proposal workbook
 * (Portal tag and topic corrections - proposal for review 2026-12-09.xlsx).
 * The machine-readable version of each proposed change lives in
 * includes/_audit-tag-proposals.php, keyed by audit ID. The workbook only
 * supplies the decision: Approve applies the proposed change; Change applies
 * the same kind of change with the terms written in Corrected value (by name
 * or slug); Reject and blank rows are ignored.
 *
 * Upload the workbook, review the preview (every post, taxonomy, before and
 * after, and any address change), then confirm. Changes that move a post to
 * a new address update its Permalinks Customizer address; the old address
 * then reaches the post through the existing old-slug redirect. Previous
 * terms and addresses are kept in _adapt_tagfix_backup and each applied
 * audit ID is logged in _adapt_tagfix_log.
 */
add_action( 'admin_menu', function () {
	add_management_page(
		'Audit Tag Proposals (temp)',
		'Audit Tag Proposals (temp)',
		'manage_options',
		'adapt-audit-tag-proposals',
		'adapt_audit_tag_proposals_page'
	);
} );

function adapt_audit_tag_proposals() {
	static $map = null;
	if ( null === $map ) {
		$map = (array) include get_template_directory() . '/includes/_audit-tag-proposals.php';
	}
	return $map;
}

/**
 * Read one sheet of an .xlsx file into rows of [ column letter => text ].
 */
function adapt_read_xlsx_sheet( $file, $sheet_name ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'zip', 'ZipArchive is not available on this server.' );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $file ) ) {
		return new WP_Error( 'open', 'Could not open the workbook.' );
	}
	$workbook = $zip->getFromName( 'xl/workbook.xml' );
	$rels     = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
	if ( ! $workbook || ! $rels ) {
		$zip->close();
		return new WP_Error( 'format', 'This does not look like an Excel workbook.' );
	}
	$rid = '';
	if ( preg_match_all( '#<sheet\b[^>]*>#', $workbook, $sheets ) ) {
		foreach ( $sheets[0] as $tag ) {
			if ( preg_match( '#name="([^"]*)"#', $tag, $n ) && html_entity_decode( $n[1], ENT_QUOTES | ENT_XML1 ) === $sheet_name && preg_match( '#r:id="([^"]*)"#', $tag, $r ) ) {
				$rid = $r[1];
			}
		}
	}
	$target = '';
	if ( $rid && preg_match_all( '#<Relationship\b[^>]*>#', $rels, $rel_tags ) ) {
		foreach ( $rel_tags[0] as $tag ) {
			if ( false !== strpos( $tag, 'Id="' . $rid . '"' ) && preg_match( '#Target="([^"]*)"#', $tag, $t ) ) {
				$target = ltrim( preg_replace( '#^/?xl/#', '', $t[1] ), '/' );
			}
		}
	}
	if ( ! $target ) {
		$zip->close();
		return new WP_Error( 'sheet', 'The workbook has no sheet called ' . $sheet_name . '.' );
	}
	$shared = [];
	$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
	if ( $ss && preg_match_all( '#<si>(.*?)</si>#s', $ss, $si ) ) {
		foreach ( $si[1] as $s ) {
			preg_match_all( '#<t\b[^>]*>(.*?)</t>#s', $s, $ts );
			$shared[] = html_entity_decode( implode( '', $ts[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
		}
	}
	$xml = $zip->getFromName( 'xl/' . $target );
	$zip->close();
	$rows = [];
	if ( $xml && preg_match_all( '#<row\b[^>]*>(.*?)</row>#s', $xml, $row_matches ) ) {
		foreach ( $row_matches[1] as $row_xml ) {
			$row = [];
			preg_match_all( '#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row_xml, $cells, PREG_SET_ORDER );
			foreach ( $cells as $c ) {
				if ( ! preg_match( '#r="([A-Z]+)\d+"#', $c[1], $ref ) ) {
					continue;
				}
				$inner = $c[2] ?? '';
				$value = '';
				if ( preg_match( '#t="s"#', $c[1] ) && preg_match( '#<v>(.*?)</v>#s', $inner, $v ) ) {
					$value = $shared[ (int) $v[1] ] ?? '';
				} elseif ( preg_match( '#t="inlineStr"#', $c[1] ) ) {
					preg_match_all( '#<t\b[^>]*>(.*?)</t>#s', $inner, $ts );
					$value = html_entity_decode( implode( '', $ts[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
				} elseif ( preg_match( '#<v>(.*?)</v>#s', $inner, $v ) ) {
					$value = html_entity_decode( $v[1], ENT_QUOTES | ENT_XML1, 'UTF-8' );
				}
				$row[ $ref[1] ] = trim( $value );
			}
			$rows[] = $row;
		}
	}
	return $rows;
}

/**
 * Find a term in $tax by slug or by name (case-insensitive). Knows the
 * data-egde to data-edge slug fix (audit S-08) so either spelling works.
 */
function adapt_tagfix_find_term( $tax, $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return null;
	}
	$aliases = [ 'data-egde' => 'data-edge', 'data-edge' => 'data-egde' ];
	foreach ( array_unique( [ $value, sanitize_title( $value ), $aliases[ $value ] ?? '' ] ) as $slug ) {
		if ( '' !== $slug ) {
			$t = get_term_by( 'slug', $slug, $tax );
			if ( $t ) {
				return $t;
			}
		}
	}
	$t = get_term_by( 'name', $value, $tax );
	if ( $t ) {
		return $t;
	}
	$t = get_term_by( 'name', html_entity_decode( str_replace( '&', '&amp;', $value ) ), $tax );
	return $t ? $t : null;
}

/**
 * Work out every change from the stored decisions. Returns
 * [ 'posts' => [ post_id => [ 'before' => [tax => slugs], 'after' => [tax => slugs], 'audit' => ids, 'address' => [from, to] ] ], 'skipped' => [ [ audit id, reason ] ] ].
 */
function adapt_tagfix_plan( $decisions ) {
	global $wpdb;
	$map     = adapt_audit_tag_proposals();
	$posts   = [];
	$skipped = [];
	ksort( $decisions );
	foreach ( $decisions as $aid => $d ) {
		$decision = strtolower( $d['decision'] );
		if ( ! in_array( $decision, [ 'approve', 'change' ], true ) ) {
			continue;
		}
		if ( ! isset( $map[ $aid ] ) ) {
			$skipped[] = [ $aid, 'No machine-readable change for this row; apply it by hand.' ];
			continue;
		}
		$row  = $map[ $aid ];
		$pid  = (int) $row['post'];
		$post = get_post( $pid );
		if ( ! $post || 'publish' !== $post->post_status ) {
			$skipped[] = [ $aid, 'Post ' . $pid . ' is not a published item on this site.' ];
			continue;
		}
		$ops = $row['ops'];
		if ( 'change' === $decision ) {
			$first = null;
			foreach ( $ops as $op ) {
				if ( isset( $op['tax'] ) ) {
					$first = $op;
					break;
				}
			}
			if ( ! $first || count( $ops ) > 1 ) {
				$skipped[] = [ $aid, 'Change on a row with more than one part (or nothing to change); apply it by hand: ' . $d['corrected'] ];
				continue;
			}
			// Term names can contain commas (e.g. Data, AI & Analytics Leaders),
			// so swap those for their slug before splitting the list.
			$corrected = (string) $d['corrected'];
			$all_terms = get_terms( [ 'taxonomy' => $first['tax'], 'hide_empty' => false ] );
			foreach ( is_wp_error( $all_terms ) ? [] : $all_terms as $t ) {
				$name = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
				if ( false !== strpos( $name, ',' ) ) {
					$corrected = str_ireplace( $name, $t->slug, $corrected );
				}
			}
			$terms = array_filter( array_map( 'trim', preg_split( '#[,;]#', $corrected ) ) );
			$ops   = [ [ 'tax' => $first['tax'], 'op' => $first['op'], 'terms' => $terms ] ];
		}
		if ( ! isset( $posts[ $pid ] ) ) {
			$posts[ $pid ] = [ 'before' => [], 'after' => [], 'audit' => [], 'address' => null ];
		}
		$ok      = true;
		$pending = $posts[ $pid ]['after'];
		foreach ( $ops as $op ) {
			if ( 'noop' === $op['op'] ) {
				continue;
			}
			$tax = $op['tax'];
			if ( ! taxonomy_exists( $tax ) ) {
				$skipped[] = [ $aid, 'Taxonomy ' . $tax . ' does not exist on this site.' ];
				$ok        = false;
				break;
			}
			if ( ! isset( $posts[ $pid ]['before'][ $tax ] ) ) {
				$current = wp_get_object_terms( $pid, $tax, [ 'fields' => 'slugs' ] );
				$posts[ $pid ]['before'][ $tax ] = is_wp_error( $current ) ? [] : $current;
			}
			if ( ! isset( $pending[ $tax ] ) ) {
				$pending[ $tax ] = $posts[ $pid ]['before'][ $tax ];
			}
			$slugs = [];
			foreach ( $op['terms'] as $value ) {
				$t = adapt_tagfix_find_term( $tax, $value );
				if ( ! $t ) {
					$skipped[] = [ $aid, 'No ' . $tax . ' term called ' . $value . ' on this site.' ];
					$ok        = false;
					break 2;
				}
				$slugs[] = $t->slug;
			}
			if ( 'set' === $op['op'] ) {
				$pending[ $tax ] = $slugs;
			} elseif ( 'add' === $op['op'] ) {
				$pending[ $tax ] = array_values( array_unique( array_merge( $pending[ $tax ], $slugs ) ) );
			} elseif ( 'remove' === $op['op'] ) {
				$pending[ $tax ] = array_values( array_diff( $pending[ $tax ], $slugs ) );
			}
		}
		if ( $ok ) {
			$posts[ $pid ]['after']   = $pending;
			$posts[ $pid ]['audit'][] = $aid;
		}
	}

	// Address changes for posts whose URL topic or content type changed.
	$taken = [];
	foreach ( $wpdb->get_results( "SELECT pm.post_id, LOWER( TRIM( BOTH '/' FROM pm.meta_value ) ) AS v FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'permalink_customizer' AND pm.meta_value <> '' AND p.post_status = 'publish'" ) as $r ) {
		$taken[ $r->v ][ (int) $r->post_id ] = true;
	}
	$first_by_name = function ( $tax, $slugs ) {
		$names = [];
		foreach ( $slugs as $s ) {
			$t = get_term_by( 'slug', $s, $tax );
			if ( $t ) {
				$names[ $t->slug ] = $t->name;
			}
		}
		asort( $names, SORT_NATURAL | SORT_FLAG_CASE );
		return (string) key( $names );
	};
	foreach ( $posts as $pid => &$p ) {
		foreach ( $p['after'] as $tax => $slugs ) {
			$before = $p['before'][ $tax ];
			sort( $before );
			sort( $slugs );
			if ( $before === $slugs ) {
				unset( $p['after'][ $tax ] );
			}
		}
		if ( 'post' !== get_post_type( $pid ) || ( ! isset( $p['after']['url-topic'] ) && ! isset( $p['after']['filter-types'] ) ) ) {
			continue;
		}
		$current = trim( (string) get_post_meta( $pid, 'permalink_customizer', true ), '/' );
		$slug    = get_post_field( 'post_name', $pid );
		$old     = $first_by_name( 'url-topic', $p['before']['url-topic'] ?? wp_get_object_terms( $pid, 'url-topic', [ 'fields' => 'slugs' ] ) ) . '/' . $first_by_name( 'filter-types', $p['before']['filter-types'] ?? wp_get_object_terms( $pid, 'filter-types', [ 'fields' => 'slugs' ] ) ) . '/' . $slug;
		$new     = $first_by_name( 'url-topic', $p['after']['url-topic'] ?? ( $p['before']['url-topic'] ?? wp_get_object_terms( $pid, 'url-topic', [ 'fields' => 'slugs' ] ) ) ) . '/' . $first_by_name( 'filter-types', $p['after']['filter-types'] ?? ( $p['before']['filter-types'] ?? wp_get_object_terms( $pid, 'filter-types', [ 'fields' => 'slugs' ] ) ) ) . '/' . $slug;
		if ( strtolower( $new ) === strtolower( $current ) ) {
			continue;
		}
		if ( strtolower( $current ) !== strtolower( $old ) ) {
			$p['address'] = [ $current, $new, 'left as is (the current address does not follow the usual pattern)' ];
		} elseif ( preg_match( '#(^/|//|/$)#', $new ) ) {
			$p['address'] = [ $current, $new, 'left as is (missing URL topic or content type)' ];
		} elseif ( isset( $taken[ strtolower( $new ) ] ) && array_diff_key( $taken[ strtolower( $new ) ], [ $pid => true ] ) ) {
			$p['address'] = [ $current, $new, 'left as is (the new address is already used)' ];
		} else {
			$p['address']                    = [ $current, $new, 'ok' ];
			$taken[ strtolower( $new ) ][ $pid ] = true;
		}
	}
	unset( $p );
	$posts = array_filter( $posts, function ( $p ) {
		return $p['after'] || ( $p['address'] && 'ok' === $p['address'][2] );
	} );
	return [ 'posts' => $posts, 'skipped' => $skipped ];
}

function adapt_audit_tag_proposals_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$key = 'adapt_tagfix_decisions_' . get_current_user_id();
	echo '<div class="wrap"><h1>Audit tag proposals (temporary)</h1>';
	echo '<p>Applies the rows marked Approve or Change in the returned proposal workbook. ' . count( adapt_audit_tag_proposals() ) . ' rows have a machine-readable change.</p>';

	// Step 1: upload.
	if ( isset( $_POST['adapt_tagfix_upload_nonce'] ) ) {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_tagfix_upload_nonce'] ) ), 'adapt_tagfix_upload' ) || empty( $_FILES['adapt_tagfix_file']['tmp_name'] ) ) {
			echo '<div class="notice notice-error"><p>Could not read that upload - nothing was changed.</p></div>';
		} else {
			$rows = adapt_read_xlsx_sheet( $_FILES['adapt_tagfix_file']['tmp_name'], 'Proposals' );
			if ( is_wp_error( $rows ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $rows->get_error_message() ) . '</p></div>';
			} else {
				$header    = array_shift( $rows );
				$col       = array_flip( array_map( 'strtolower', (array) $header ) );
				$decisions = [];
				foreach ( $rows as $r ) {
					$aid = $r[ $col['audit id'] ?? 'A' ] ?? '';
					if ( preg_match( '#^P-\d+$#', $aid ) ) {
						$decisions[ $aid ] = [
							'decision'  => $r[ $col['decision'] ?? 'N' ] ?? '',
							'corrected' => $r[ $col['corrected value'] ?? 'O' ] ?? '',
						];
					}
				}
				set_transient( $key, $decisions, DAY_IN_SECONDS );
				$counts = array_count_values( array_map( function ( $d ) {
					return '' === $d['decision'] ? '(blank)' : ucfirst( strtolower( $d['decision'] ) );
				}, $decisions ) );
				echo '<div class="notice notice-success"><p>Read ' . count( $decisions ) . ' rows. ';
				foreach ( $counts as $k => $v ) {
					echo esc_html( $k ) . ': <strong>' . (int) $v . '</strong>. ';
				}
				echo '</p></div>';
			}
		}
	}

	$decisions = get_transient( $key );
	if ( ! $decisions ) {
		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( 'adapt_tagfix_upload', 'adapt_tagfix_upload_nonce' );
		echo '<p><input type="file" name="adapt_tagfix_file" accept=".xlsx" required></p>';
		submit_button( 'Upload and preview' );
		echo '</form></div>';
		return;
	}

	$plan = adapt_tagfix_plan( $decisions );

	// Step 3: apply.
	if ( isset( $_POST['adapt_tagfix_apply_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_tagfix_apply_nonce'] ) ), 'adapt_tagfix_apply' ) && ! empty( $_POST['adapt_tagfix_confirm'] ) ) {
			$moved = 0;
			foreach ( $plan['posts'] as $pid => $p ) {
				$backup = [ 'time' => current_time( 'mysql' ), 'audit' => $p['audit'], 'terms' => array_intersect_key( $p['before'], $p['after'] ) ];
				if ( $p['address'] && 'ok' === $p['address'][2] ) {
					$backup['permalink_customizer'] = get_post_meta( $pid, 'permalink_customizer', true );
				}
				add_post_meta( $pid, '_adapt_tagfix_backup', wp_slash( $backup ) );
				foreach ( $p['after'] as $tax => $slugs ) {
					wp_set_object_terms( $pid, $slugs, $tax, false );
				}
				if ( $p['address'] && 'ok' === $p['address'][2] ) {
					update_post_meta( $pid, 'permalink_customizer', $p['address'][1] );
					++$moved;
				}
				foreach ( $p['audit'] as $aid ) {
					add_post_meta( $pid, '_adapt_tagfix_log', $aid );
				}
				clean_post_cache( $pid );
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $pid );
				}
			}
			delete_transient( $key );
			echo '<div class="notice notice-success"><p><strong>Done.</strong> Updated ' . count( $plan['posts'] ) . ' post(s), ' . (int) $moved . ' of them moved to a new address (the old address redirects through the old-slug fallback). Previous values are kept in _adapt_tagfix_backup.</p></div></div>';
			return;
		}
		echo '<div class="notice notice-error"><p>Could not verify that submission - nothing was changed.</p></div>';
	}
	if ( isset( $_POST['adapt_tagfix_clear'] ) && check_admin_referer( 'adapt_tagfix_clear' ) ) {
		delete_transient( $key );
		echo '<p>Cleared. Reload to upload another workbook.</p></div>';
		return;
	}

	// Step 2: preview.
	$address_ok = 0;
	foreach ( $plan['posts'] as $p ) {
		$address_ok += ( $p['address'] && 'ok' === $p['address'][2] ) ? 1 : 0;
	}
	echo '<p><strong>' . count( $plan['posts'] ) . '</strong> post(s) will change, ' . (int) $address_ok . ' of them to a new address. ' . count( $plan['skipped'] ) . ' approved row(s) are skipped (listed below).</p>';
	if ( $plan['posts'] ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_tagfix_apply', 'adapt_tagfix_apply_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_tagfix_confirm" value="1" required> I understand this changes the tags on ' . count( $plan['posts'] ) . ' post(s) on THIS site. Previous values are kept so it can be reversed.</label></p>';
		submit_button( 'Apply ' . count( $plan['posts'] ) . ' post change(s)' );
		echo '</form>';
	}
	echo '<form method="post">';
	wp_nonce_field( 'adapt_tagfix_clear' );
	echo '<input type="hidden" name="adapt_tagfix_clear" value="1">';
	submit_button( 'Clear this workbook', 'secondary', 'submit', false );
	echo '</form>';

	echo '<h2>Changes</h2><table class="widefat striped"><tr><th>ID</th><th>Title</th><th>Audit rows</th><th>Taxonomy</th><th>Before</th><th>After</th></tr>';
	foreach ( $plan['posts'] as $pid => $p ) {
		$first = true;
		$lines = $p['after'];
		if ( ! $lines ) {
			$lines = [ '' => [] ];
		}
		foreach ( $lines as $tax => $slugs ) {
			echo '<tr><td>' . ( $first ? '<a href="' . esc_url( get_edit_post_link( $pid ) ) . '">' . (int) $pid . '</a>' : '' ) . '</td><td>' . ( $first ? esc_html( get_the_title( $pid ) ) : '' ) . '</td><td>' . ( $first ? esc_html( implode( ', ', $p['audit'] ) ) : '' ) . '</td><td><code>' . esc_html( $tax ) . '</code></td><td>' . esc_html( implode( ', ', $p['before'][ $tax ] ?? [] ) ) . '</td><td>' . esc_html( implode( ', ', $slugs ) ) . '</td></tr>';
			$first = false;
		}
		if ( $p['address'] ) {
			echo '<tr><td></td><td></td><td></td><td>address</td><td><code>' . esc_html( $p['address'][0] ) . '</code></td><td><code>' . esc_html( $p['address'][1] ) . '</code> ' . ( 'ok' === $p['address'][2] ? '' : '<em>' . esc_html( $p['address'][2] ) . '</em>' ) . '</td></tr>';
		}
	}
	echo '</table>';
	if ( $plan['skipped'] ) {
		echo '<h2>Skipped</h2><table class="widefat striped"><tr><th>Audit row</th><th>Why</th></tr>';
		foreach ( $plan['skipped'] as $s ) {
			echo '<tr><td>' . esc_html( $s[0] ) . '</td><td>' . esc_html( $s[1] ) . '</td></tr>';
		}
		echo '</table>';
	}
	echo '</div>';
}
