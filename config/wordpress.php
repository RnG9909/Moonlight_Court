<?php

return [
    /*
     |--------------------------------------------------------------------------
     | Outbound sync settings
     |--------------------------------------------------------------------------
     |
     | Configures how locally-created or updated Stories are pushed back to a
     | WordPress site via the REST API. Credentials live in .env so they aren't
     | committed to source control.
     |
     | Generate the Application Password in WP admin →
     |   Users → Profile → Application Passwords.
     */
    'sync' => [
        // Master switch — when false, neither auto-dispatch nor the manual
        // "Push" action will run. Use this to lock down sync in lower envs.
        'enabled' => env('WORDPRESS_SYNC_ENABLED', false),

        // Auto-dispatch the queue job whenever a Story is created/updated.
        // When false, sync only fires when the admin clicks the "Push" button.
        'auto_push_on_save' => env('WORDPRESS_AUTO_PUSH', false),

        // The WordPress site every Story pushes to. Site-level — one panel,
        // one target WP site. (Per-user credentials live on the User row.)
        'url' => env('WORDPRESS_SYNC_URL'),

        // Post type slug (REST base). For default WP this is "posts".
        // For Fictioneer sites the CPT is typically "fcn_story".
        'post_type' => env('WORDPRESS_SYNC_POST_TYPE', 'posts'),

        // Chapter post type slug (REST base). Fictioneer's default is fcn_chapter.
        // Separate from post_type so a site can use stories on a custom CPT
        // while chapters stay on the Fictioneer-native fcn_chapter.
        'chapter_post_type' => env('WORDPRESS_SYNC_CHAPTER_POST_TYPE', 'fcn_chapter'),

        // Queue connection / queue name overrides. Leaving these null uses
        // your default queue connection (database).
        'queue_connection' => env('WORDPRESS_SYNC_QUEUE_CONNECTION'),
        'queue_name' => env('WORDPRESS_SYNC_QUEUE_NAME', 'default'),
    ],
];
