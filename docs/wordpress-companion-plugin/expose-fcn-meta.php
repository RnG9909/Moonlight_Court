<?php
/**
 * Plugin Name: Expose Fictioneer Story Meta to REST
 * Description: Registers Fictioneer's fcn_story and fcn_chapter meta fields with
 *              show_in_rest so an external system (e.g. the Moonlight Court admin
 *              panel) can read and write them via /wp-json/wp/v2/fcn_story/{id}
 *              and /wp-json/wp/v2/fcn_chapter/{id}.
 *              Also forces both CPTs to declare custom-fields support so the
 *              REST API actually returns the `meta` key (Fictioneer does not
 *              add this by default, and without it WordPress silently strips
 *              meta from API responses).
 * Version: 1.1.0
 * Author: Moonlight Court
 *
 * INSTALLATION
 * ============
 * Upload via wp-admin → Plugins → Add New Plugin → Upload Plugin, then Activate.
 * After update, hit /wp-json/moonlight/v1/ping to confirm the new version is
 * loaded — if it still reports 1.0.x, deactivate + reactivate to clear OPcache.
 *
 * WHAT CHANGED IN 1.1.0
 * =====================
 * - Added fcn_chapter support (parent story link + chapter-specific meta).
 * - Added custom-fields support filter for fcn_chapter to mirror fcn_story.
 * - Reorganised meta registration so adding more post types in future is
 *   a one-line change at the top of the file.
 */

if (! defined('ABSPATH')) {
    exit;
}

/* -------------------------------------------------------------------------
 * Configuration — all the post types and meta keys this plugin exposes.
 * Add a new post type by appending one entry; everything below it iterates
 * the array, so no other code changes are needed.
 * ----------------------------------------------------------------------- */

function moonlight_meta_config() {
    return array(
        'fcn_story' => array(
            'fictioneer_story_status',
            'fictioneer_story_status_override',
            'fictioneer_story_rating',
            'fictioneer_story_co_authors',
            'fictioneer_story_copyright_notice',
        ),
        'fcn_chapter' => array(
            // The single most important key — links a chapter to its parent
            // fcn_story. Without this exposed via REST, every imported chapter
            // arrives orphan and has to be manually mapped.
            'fictioneer_chapter_story',
            // Display/structuring meta
            'fictioneer_chapter_list_title',
            'fictioneer_chapter_group',
            'fictioneer_chapter_short_title',
            'fictioneer_chapter_prefix',
            'fictioneer_chapter_icon',
            'fictioneer_chapter_text_icon',
            // Long-form notes
            'fictioneer_chapter_foreword',
            'fictioneer_chapter_afterword',
            'fictioneer_chapter_password_note',
            // Flags
            'fictioneer_chapter_no_chapter',
            'fictioneer_chapter_hidden',
        ),
    );
}

/* -------------------------------------------------------------------------
 * Self-test endpoint — proves the plugin file is being loaded and reports
 * which version is in memory. Hit anonymously at /wp-json/moonlight/v1/ping.
 * ----------------------------------------------------------------------- */

add_action('rest_api_init', function () {
    register_rest_route('moonlight/v1', '/ping', array(
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function () {
            return array(
                'ok'         => true,
                'plugin'     => 'expose-fcn-meta',
                'version'    => '1.1.0',
                'php'        => PHP_VERSION,
                'wp_version' => get_bloginfo('version'),
                'post_types_exposed'   => array_keys(moonlight_meta_config()),
                'meta_keys_registered' => moonlight_meta_config(),
            );
        },
    ));
});

/* -------------------------------------------------------------------------
 * Force the CPTs to declare custom-fields support so WP's REST controller
 * actually emits the `meta` block. Fictioneer doesn't add this support, so
 * even register_post_meta() calls below are silently ignored at the API
 * boundary without this. We apply via three different hooks to defeat
 * OPcache / load-order weirdness — whichever fires last wins.
 * ----------------------------------------------------------------------- */

function moonlight_ensure_custom_fields_support($args, $post_type) {
    if (array_key_exists($post_type, moonlight_meta_config())) {
        $supports = isset($args['supports']) ? (array) $args['supports'] : array();
        if (! in_array('custom-fields', $supports, true)) {
            $supports[] = 'custom-fields';
        }
        $args['supports'] = $supports;
    }
    return $args;
}
add_filter('register_post_type_args', 'moonlight_ensure_custom_fields_support', 10, 2);

function moonlight_late_add_custom_fields_support() {
    foreach (array_keys(moonlight_meta_config()) as $post_type) {
        if (post_type_exists($post_type)) {
            add_post_type_support($post_type, 'custom-fields');
        }
    }
}
add_action('registered_post_type', 'moonlight_late_add_custom_fields_support');
add_action('init', 'moonlight_late_add_custom_fields_support', PHP_INT_MAX);

/* -------------------------------------------------------------------------
 * Auth callback for meta updates. We require edit_posts (Author+ on default
 * caps; Editor+ on capability_type='post' CPTs). The post-level capability
 * check still runs separately, so an Author can't edit someone else's post
 * via this — they just can't sneak in a meta update where they could read.
 * ----------------------------------------------------------------------- */

function moonlight_meta_auth_check() {
    return current_user_can('edit_posts');
}

/* -------------------------------------------------------------------------
 * Register every configured meta key against its post type. Done on `init`
 * with priority 20 so Fictioneer has had a chance to register the CPTs.
 * ----------------------------------------------------------------------- */

add_action('init', function () {
    foreach (moonlight_meta_config() as $post_type => $meta_keys) {
        foreach ($meta_keys as $key) {
            // The fictioneer_chapter_story value is the WP post id of the
            // parent story (an integer). Everything else is a string by
            // default; storing booleans/numbers as strings is fine because
            // Fictioneer reads them via get_post_meta() which doesn't care.
            $type = ($key === 'fictioneer_chapter_story') ? 'integer' : 'string';

            register_post_meta($post_type, $key, array(
                'show_in_rest'  => true,
                'single'        => true,
                'type'          => $type,
                'auth_callback' => 'moonlight_meta_auth_check',
            ));
        }
    }
}, 20);
