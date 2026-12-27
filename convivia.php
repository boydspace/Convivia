<?php
/**
 * Plugin Name: Convivia
 * Plugin URI: https://github.com/boydspace/Convivia
 * Description: Parish event and registration management.
 * Version: 0.22.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Andrew Boyd
 * Update URI: https://github.com/boydspace/Convivia
 * Text Domain: convivia
 */
namespace Convivia;
defined('ABSPATH') || exit;

require_once __DIR__ . '/github-updates.php';

const VERSION = '0.22.0';
const EVENT_TYPE = 'convivia_event';

require_once __DIR__ . '/events.php';
require_once __DIR__ . '/registrations.php';
require_once __DIR__ . '/communications.php';
require_once __DIR__ . '/email-designer.php';
require_once __DIR__ . '/event-day.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/attendees.php';
require_once __DIR__ . '/welcome.php';
require_once __DIR__ . '/mail-workflow.php';
require_once __DIR__ . '/wizard.php';
require_once __DIR__ . '/characters.php';
require_once __DIR__ . '/individual-day.php';
require_once __DIR__ . '/door-portal.php';
require_once __DIR__ . '/tickets.php';
require_once __DIR__ . '/ticket-pdf.php';
require_once __DIR__ . '/ticket-admin.php';
require_once __DIR__ . '/workspace.php';

add_action('init', function () {
    // Private WordPress posts provide the initial event data model.
    // Event settings and form mapping live in private post metadata.
    $caps = array_fill_keys([
        'edit_post', 'read_post', 'delete_post', 'edit_posts',
        'edit_others_posts', 'publish_posts', 'read_private_posts',
        'delete_posts', 'delete_private_posts', 'delete_published_posts',
        'delete_others_posts', 'edit_private_posts', 'edit_published_posts',
        'create_posts', 'read',
    ], 'manage_options');

    register_post_type(EVENT_TYPE, [
        'labels' => [
            'name' => __('Events', 'convivia'),
            'singular_name' => __('Event', 'convivia'),
            'add_new_item' => __('Add Event', 'convivia'),
            'edit_item' => __('Edit Event', 'convivia'),
            'all_items' => __('Events', 'convivia'),
        ],
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => true,
        'show_in_menu' => 'convivia',
        'show_in_rest' => false,
        'exclude_from_search' => true,
        'rewrite' => false,
        'query_var' => false,
        'supports' => ['title'],
        'capabilities' => $caps,
        'map_meta_cap' => false,
    ]);
});

add_action('admin_menu', function () {
    add_menu_page(
        __('Convivia', 'convivia'), __('Convivia', 'convivia'),
        'manage_options', 'convivia', __NAMESPACE__ . '\\dashboard',
        'dashicons-tickets-alt', 27
    );
    add_submenu_page('convivia', __('Dashboard', 'convivia'),
        __('Dashboard', 'convivia'), 'manage_options', 'convivia',
        __NAMESPACE__ . '\\dashboard', 0);
}, 9); // Register Dashboard before WordPress adds the Events post-type submenu at priority 10.

