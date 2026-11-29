<?php
/*
Plugin Name: Pulizia Automatica Articoli con Log
Description: Cancella articoli più vecchi di X giorni con frequenza configurabile, pulsante manuale e log eliminato dopo la visione.
Version: 1.0
Author: Angelo Cicchiello
Author URI: https://angelocicchiello.dev
*/

// 1. Aggiunge intervalli custom al cron
add_filter('cron_schedules', function($schedules) {
    $schedules['weekly'] = array(
        'interval' => 7 * DAY_IN_SECONDS,
        'display'  => __('Once Weekly')
    );
    $schedules['monthly'] = array(
        'interval' => 30 * DAY_IN_SECONDS,
        'display'  => __('Once Monthly')
    );
    return $schedules;
});

// 2. Funzione di pulizia con log
function pa_cleanup_old_posts_and_db() {
    global $wpdb;

    $days = get_option('pa_days', 365); // default 365 giorni
    $date_limit = $days . ' days ago';
    $log = [];

    // Cancella post vecchi
    $old_posts = get_posts(array(
        'date_query' => array(
            array(
                'column' => 'post_date',
                'before' => $date_limit,
            ),
        ),
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ));

    $deleted_posts = 0;
    foreach ($old_posts as $post_id) {
        wp_delete_post($post_id, true);
        $deleted_posts++;
    }
    $log[] = "Articoli eliminati (> $days giorni): $deleted_posts";

    // Revisioni
    $rev = $wpdb->query("DELETE FROM $wpdb->posts WHERE post_type = 'revision'");
    $log[] = "Revisioni eliminate: $rev";

    // Meta orfani
    $meta = $wpdb->query("DELETE pm FROM $wpdb->postmeta pm LEFT JOIN $wpdb->posts wp ON wp.ID = pm.post_id WHERE wp.ID IS NULL");
    $log[] = "Meta orfani eliminati: $meta";

    // Termini orfani
    $terms = $wpdb->query("DELETE tt FROM $wpdb->term_taxonomy tt LEFT JOIN $wpdb->term_relationships tr ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IS NULL");
    $log[] = "Termini orfani eliminati: $terms";

    // Ottimizza tabelle
    $tables = $wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}%'");
    foreach ($tables as $table) {
        $wpdb->query("OPTIMIZE TABLE $table");
    }
    $log[] = "Tabelle ottimizzate: " . count($tables);

    // Salva log in opzione
    update_option('pa_last_log', implode("\n", $log));
}
add_action('pa_cleanup_event', 'pa_cleanup_old_posts_and_db');

// 3. Attiva cron in base alle opzioni
function pa_schedule_event() {
    $freq = get_option('pa_frequency', 'monthly'); // default mensile
    if ( ! wp_next_scheduled('pa_cleanup_event') ) {
        wp_schedule_event(time(), $freq, 'pa_cleanup_event');
    }
}
add_action('init', 'pa_schedule_event');

// 4. Pagina opzioni
function pa_register_settings() {
    add_options_page('Pulizia Automatica', 'Pulizia Automatica', 'manage_options', 'pa-settings', 'pa_settings_page');
    register_setting('pa_settings_group', 'pa_days');
    register_setting('pa_settings_group', 'pa_frequency');
}
add_action('admin_menu', 'pa_register_settings');

function pa_settings_page() {
    // Pulsante manuale
    if ( isset($_POST['pa_run_now']) && check_admin_referer('pa_run_now_action', 'pa_run_now_nonce') ) {
        pa_cleanup_old_posts_and_db();
        echo '<div class="updated"><p>Pulizia eseguita manualmente con successo!</p></div>';
    }

    ?>
    <div class="wrap">
        <h1>Pulizia Automatica Articoli</h1>
        <form method="post" action="options.php">
            <?php settings_fields('pa_settings_group'); ?>
            <?php do_settings_sections('pa_settings_group'); ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Età articoli (giorni)</th>
                    <td><input type="number" name="pa_days" value="<?php echo esc_attr(get_option('pa_days', 365)); ?>" /></td>
                </tr>
                <tr valign="top">
                    <th scope="row">Frequenza</th>
                    <td>
                        <select name="pa_frequency">
                            <?php $current = get_option('pa_frequency', 'monthly'); ?>
                            <option value="daily" <?php selected($current, 'daily'); ?>>Giornaliera</option>
                            <option value="weekly" <?php selected($current, 'weekly'); ?>>Settimanale</option>
                            <option value="monthly" <?php selected($current, 'monthly'); ?>>Mensile</option>
                        </select>
                    </td>
                </tr>
            </table>
            <?php submit_button('Salva impostazioni'); ?>
        </form>

        <hr>

        <form method="post">
            <?php wp_nonce_field('pa_run_now_action', 'pa_run_now_nonce'); ?>
            <?php submit_button('Esegui pulizia subito', 'delete', 'pa_run_now'); ?>
        </form>

        <hr>

        <h2>Log ultima esecuzione</h2>
        <pre style="background:#f9f9f9;padding:10px;border:1px solid #ccc;">
<?php
$log = get_option('pa_last_log');
if ($log) {
    echo esc_html($log);
    // Elimina log dopo la visualizzazione
    delete_option('pa_last_log');
} else {
    echo "Nessun log disponibile.";
}
?>
        </pre>
    </div>
<?php }
