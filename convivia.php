<?php
/**
 * Plugin Name: Convivia
 * Plugin URI: https://github.com/boydspace/Convivia
 * Description: Parish event and registration management.
 * Version: 0.5.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Andrew Boyd
 * Update URI: https://github.com/boydspace/Convivia
 * Text Domain: convivia
 */
namespace Convivia;
defined('ABSPATH') || exit;

require_once __DIR__ . '/github-updates.php';

const VERSION = '0.5.0';
const EVENT_TYPE = 'convivia_event';

require_once __DIR__ . '/events.php';
require_once __DIR__ . '/registrations.php';
require_once __DIR__ . '/communications.php';
require_once __DIR__ . '/event-day.php';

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
        'dashicons-calendar-alt', 27
    );
    add_submenu_page('convivia', __('Dashboard', 'convivia'),
        __('Dashboard', 'convivia'), 'manage_options', 'convivia',
        __NAMESPACE__ . '\\dashboard', 0);
}, 9); // Register Dashboard before WordPress adds the Events post-type submenu at priority 10.

function dashboard(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'convivia'));
    }
    $counts = wp_count_posts(EVENT_TYPE);
    $events = (int) ($counts->publish ?? 0) + (int) ($counts->draft ?? 0) + (int) ($counts->private ?? 0) + (int) ($counts->pending ?? 0) + (int) ($counts->future ?? 0);
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Convivia', 'convivia'); ?></h1>
        <p><?php echo esc_html__('Parish event management', 'convivia'); ?></p>
        <div class="card">
            <h2><?php echo esc_html__('Your events', 'convivia'); ?></h2>
            <p style="font-size:32px;font-weight:600;margin:12px 0"><?php echo esc_html(number_format_i18n($events)); ?></p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('post-new.php?post_type=' . EVENT_TYPE)); ?>"><?php echo esc_html__('Add Event', 'convivia'); ?></a>
                <a class="button" href="<?php echo esc_url(admin_url('edit.php?post_type=' . EVENT_TYPE)); ?>"><?php echo esc_html__('Manage Events', 'convivia'); ?></a>
            </p>
        </div>
        <div class="card">
            <h2><?php echo esc_html__('Integration status', 'convivia'); ?></h2>
            <p><?php echo esc_html(class_exists('GFAPI') ? __('Gravity Forms is available.', 'convivia') : __('Gravity Forms is not active.', 'convivia')); ?></p>
            <p><?php echo esc_html__('Connect a registration form to manage guests, payments, email, and event-day check-in. Existing form and payment settings are unchanged.', 'convivia'); ?></p>
            <p><?php echo esc_html(sprintf(__('Convivia version %s', 'convivia'), VERSION)); ?></p>
        </div>
    </div>
    <?php
}
