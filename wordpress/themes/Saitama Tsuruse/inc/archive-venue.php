<?php
/**
 * Venue information for the annual-events list on the photo gallery site.
 *
 * An archive entry is a regular post, not an Event Organiser event. It must
 * explicitly reference an event (site ID + event post ID). Do not guess the
 * relationship from the title or event date.
 *
 * @package Saitama_Tsuruse
 */

if (!defined('ABSPATH')) {
    exit;
}

define('TSURUSE_ARCHIVE_EVENT_BLOG_META', '_tsuruse_archive_event_blog_id');
define('TSURUSE_ARCHIVE_EVENT_POST_META', '_tsuruse_archive_event_post_id');

/**
 * Only the doin and sports-club sites can provide canonical event venues.
 *
 * @return array<int,string> Blog IDs and display names.
 */
function tsuruse_archive_event_source_sites() {
    if (!is_multisite()) {
        return array();
    }

    $sources = array();
    $allowed_paths = array('saitamatsuruse-douin', 'shiki-jsc');

    foreach (get_sites(array('number' => 0)) as $site) {
        $path = trim((string) $site->path, '/');
        if (!in_array($path, $allowed_paths, true)) {
            continue;
        }

        $blog_id = (int) $site->blog_id;
        $site_name = (string) get_blog_option($blog_id, 'blogname');
        $sources[$blog_id] = $site_name !== '' ? $site_name : $path;
    }

    return $sources;
}

/**
 * Read the Event Organiser venue attached to the explicitly linked event.
 *
 * Switching blogs does not activate site-specific plugins or register their
 * taxonomies. Reading the WordPress term tables avoids relying on EO being
 * activated on the gallery site.
 *
 * @param int $post_id Gallery standard-post ID.
 * @return string Venue name, or an empty string if unavailable.
 */
function tsuruse_get_archive_post_venue_name($post_id) {
    $post_id = absint($post_id);
    if (!$post_id || get_post_type($post_id) !== 'post') {
        return '';
    }

    $blog_id = absint(get_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_BLOG_META, true));
    $event_id = absint(get_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_POST_META, true));

    if (!$blog_id || !$event_id || !isset(tsuruse_archive_event_source_sites()[$blog_id])) {
        return '';
    }

    $switched = $blog_id !== get_current_blog_id();
    if ($switched) {
        switch_to_blog($blog_id);
    }

    try {
        $event = get_post($event_id);
        if (!$event instanceof WP_Post || $event->post_type !== 'event' || $event->post_status !== 'publish') {
            return '';
        }

        global $wpdb;

        // "event-venue" is the canonical venue taxonomy of Event Organiser.
        $venue_name = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT t.name
                 FROM {$wpdb->term_relationships} AS tr
                 INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id
                 WHERE tr.object_id = %d AND tt.taxonomy = %s
                 LIMIT 1",
                $event_id,
                'event-venue'
            )
        );

        return is_string($venue_name) ? $venue_name : '';
    } finally {
        if ($switched) {
            restore_current_blog();
        }
    }
}

add_action('add_meta_boxes_post', 'tsuruse_archive_register_event_reference_box');
function tsuruse_archive_register_event_reference_box() {
    if (empty(tsuruse_archive_event_source_sites())) {
        return;
    }

    add_meta_box(
        'tsuruse-archive-event-reference',
        '年間行事の開催場所（イベント連携）',
        'tsuruse_archive_render_event_reference_box',
        'post',
        'side',
        'default'
    );
}

function tsuruse_archive_render_event_reference_box($post) {
    $blog_id = absint(get_post_meta($post->ID, TSURUSE_ARCHIVE_EVENT_BLOG_META, true));
    $event_id = absint(get_post_meta($post->ID, TSURUSE_ARCHIVE_EVENT_POST_META, true));

    wp_nonce_field('tsuruse_archive_save_event_reference', 'tsuruse_archive_event_reference_nonce');
    ?>
    <p><label for="tsuruse_archive_event_blog_id">登録元サイト</label></p>
    <select id="tsuruse_archive_event_blog_id" name="tsuruse_archive_event_blog_id" style="width:100%">
        <option value="">未設定</option>
        <?php foreach (tsuruse_archive_event_source_sites() as $source_id => $source_name) : ?>
            <option value="<?php echo esc_attr($source_id); ?>" <?php selected($blog_id, $source_id); ?>>
                <?php echo esc_html($source_name); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <p><label for="tsuruse_archive_event_post_id">登録元イベントの投稿ID</label></p>
    <input type="number" min="1" step="1" id="tsuruse_archive_event_post_id"
           name="tsuruse_archive_event_post_id" value="<?php echo $event_id ? esc_attr($event_id) : ''; ?>"
           style="width:100%">
    <p class="description">道院・スポ少の「イベント」編集URLにある post= の数値を入力してください。タイトルや日付では自動照合しません。未設定の場合は開催場所を空欄にします。</p>
    <?php
}

add_action('save_post_post', 'tsuruse_archive_save_event_reference');
function tsuruse_archive_save_event_reference($post_id) {
    if (
        !isset($_POST['tsuruse_archive_event_reference_nonce'])
        || !wp_verify_nonce(
            sanitize_text_field(wp_unslash($_POST['tsuruse_archive_event_reference_nonce'])),
            'tsuruse_archive_save_event_reference'
        )
        || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
        || wp_is_post_revision($post_id)
        || !current_user_can('edit_post', $post_id)
    ) {
        return;
    }

    $blog_id = isset($_POST['tsuruse_archive_event_blog_id'])
        ? absint(wp_unslash($_POST['tsuruse_archive_event_blog_id']))
        : 0;
    $event_id = isset($_POST['tsuruse_archive_event_post_id'])
        ? absint(wp_unslash($_POST['tsuruse_archive_event_post_id']))
        : 0;

    if (!$blog_id || !$event_id) {
        delete_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_BLOG_META);
        delete_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_POST_META);
        return;
    }

    if (!isset(tsuruse_archive_event_source_sites()[$blog_id])) {
        return;
    }

    $switched = $blog_id !== get_current_blog_id();
    if ($switched) {
        switch_to_blog($blog_id);
    }

    try {
        $event = get_post($event_id);
        $valid = $event instanceof WP_Post && $event->post_type === 'event';
    } finally {
        if ($switched) {
            restore_current_blog();
        }
    }

    if (!$valid) {
        return;
    }

    update_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_BLOG_META, $blog_id);
    update_post_meta($post_id, TSURUSE_ARCHIVE_EVENT_POST_META, $event_id);
}
