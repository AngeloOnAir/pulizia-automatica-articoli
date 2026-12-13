<?php
/*
Plugin Name: Pulizia Automatica Articoli con Log
Description: Pulizia programmata e manuale di articoli vecchi, revisioni e dati inutilizzati, con opt-in esplicito, anteprima, cestino come default e log dell'ultima esecuzione.
Version: 1.1.0
Author: Angelo Cicchiello
Author URI: https://angelocicchiello.dev
*/

if (!defined('ABSPATH')) {
    exit;
}

// 1. Intervalli cron personalizzati (weekly esiste già nel core recente).
add_filter('cron_schedules', function ($schedules) {
    if (!isset($schedules['weekly'])) {
        $schedules['weekly'] = array(
            'interval' => 7 * DAY_IN_SECONDS,
            'display'  => 'Settimanale',
        );
    }
    $schedules['monthly'] = array(
        'interval' => 30 * DAY_IN_SECONDS,
        'display'  => 'Ogni 30 giorni',
    );
    return $schedules;
});

function pa_frequency_intervals() {
    return array(
        'daily'   => DAY_IN_SECONDS,
        'weekly'  => 7 * DAY_IN_SECONDS,
        'monthly' => 30 * DAY_IN_SECONDS,
    );
}

function pa_is_valid_days_value($value) {
    if (is_int($value)) {
        return $value >= 30;
    }
    if (!is_string($value) || '' === trim($value)) {
        return false;
    }
    $days = filter_var(trim($value), FILTER_VALIDATE_INT, array(
        'options' => array('min_range' => 30),
    ));
    return false !== $days;
}

/**
 * Età configurata, oppure null se il valore salvato non è valido.
 * Un valore legacy invalido deve bloccare la pulizia, mai allargarla.
 */
function pa_get_days() {
    $days = get_option('pa_days', 365);
    if (!pa_is_valid_days_value($days)) {
        return null;
    }
    return (int) $days;
}

function pa_get_frequency() {
    $frequency = get_option('pa_frequency', 'monthly');
    $intervals = pa_frequency_intervals();
    return isset($intervals[$frequency]) ? $frequency : null;
}

function pa_is_enabled() {
    return 1 === (int) get_option('pa_enabled', 0);
}

function pa_is_permanent_delete() {
    return 1 === (int) get_option('pa_permanent_delete', 0);
}

function pa_delete_empty_terms_enabled() {
    return 1 === (int) get_option('pa_delete_empty_terms', 0);
}

// 2. Sanitizzazione e validazione delle impostazioni.
function pa_sanitize_days($value) {
    if (!pa_is_valid_days_value($value)) {
        add_settings_error(
            'pa_days',
            'pa_days_invalid',
            'Età articoli non valida: inserisci un numero intero di almeno 30 giorni. Il valore precedente è stato mantenuto e nessuna pulizia è stata eseguita.',
            'error'
        );
        $previous = pa_get_days();
        return null === $previous ? 365 : $previous;
    }
    return (int) $value;
}

function pa_sanitize_frequency($value) {
    $intervals = pa_frequency_intervals();
    if (!is_string($value) || !isset($intervals[$value])) {
        add_settings_error(
            'pa_frequency',
            'pa_frequency_invalid',
            'Frequenza non valida: scegli Giornaliera, Settimanale o Ogni 30 giorni. Il valore precedente è stato mantenuto.',
            'error'
        );
        $previous = pa_get_frequency();
        return null === $previous ? 'monthly' : $previous;
    }
    return $value;
}

function pa_sanitize_checkbox($value) {
    return ('1' === $value || 1 === $value || true === $value) ? 1 : 0;
}

function pa_register_settings() {
    register_setting('pa_settings_group', 'pa_enabled', array(
        'type'              => 'integer',
        'default'           => 0,
        'sanitize_callback' => 'pa_sanitize_checkbox',
    ));
    register_setting('pa_settings_group', 'pa_days', array(
        'type'              => 'integer',
        'default'           => 365,
        'sanitize_callback' => 'pa_sanitize_days',
    ));
    register_setting('pa_settings_group', 'pa_frequency', array(
        'type'              => 'string',
        'default'           => 'monthly',
        'sanitize_callback' => 'pa_sanitize_frequency',
    ));
    register_setting('pa_settings_group', 'pa_permanent_delete', array(
        'type'              => 'integer',
        'default'           => 0,
        'sanitize_callback' => 'pa_sanitize_checkbox',
    ));
    register_setting('pa_settings_group', 'pa_delete_empty_terms', array(
        'type'              => 'integer',
        'default'           => 0,
        'sanitize_callback' => 'pa_sanitize_checkbox',
    ));
}
add_action('admin_init', 'pa_register_settings');

function pa_add_settings_page() {
    add_options_page(
        'Pulizia Automatica',
        'Pulizia Automatica',
        'manage_options',
        'pa-settings',
        'pa_settings_page'
    );
}
add_action('admin_menu', 'pa_add_settings_page');

// 3. Scheduling: mai senza opt-in, mai con prima esecuzione immediata.
function pa_sync_schedule() {
    if (!pa_is_enabled()) {
        wp_clear_scheduled_hook('pa_cleanup_event');
        return;
    }

    $frequency = pa_get_frequency();
    if (null === $frequency) {
        wp_clear_scheduled_hook('pa_cleanup_event');
        return;
    }

    $event = wp_get_scheduled_event('pa_cleanup_event');
    if ($event && $event->schedule === $frequency) {
        return;
    }

    $intervals = pa_frequency_intervals();
    wp_clear_scheduled_hook('pa_cleanup_event');
    wp_schedule_event(time() + $intervals[$frequency], $frequency, 'pa_cleanup_event');
}
add_action('init', 'pa_sync_schedule');
add_action('add_option_pa_enabled', 'pa_sync_schedule');
add_action('update_option_pa_enabled', 'pa_sync_schedule');
add_action('add_option_pa_frequency', 'pa_sync_schedule');
add_action('update_option_pa_frequency', 'pa_sync_schedule');

register_activation_hook(__FILE__, function () {
    // Attivare il plugin non deve armare né eseguire alcuna pulizia.
    wp_clear_scheduled_hook('pa_cleanup_event');
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('pa_cleanup_event');
});

// 4. Raccolta candidati ed esecuzione (anche in anteprima).
function pa_collect_candidates($days) {
    global $wpdb;

    $date_limit = $days . ' days ago';

    $posts = get_posts(array(
        'date_query'     => array(array(
            'column' => 'post_date',
            'before' => $date_limit,
        )),
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ));

    $revisions = get_posts(array(
        'date_query'     => array(array(
            'column' => 'post_date',
            'before' => $date_limit,
        )),
        'post_type'      => 'revision',
        'post_status'    => 'inherit',
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ));

    $orphan_meta = (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM $wpdb->postmeta pm LEFT JOIN $wpdb->posts wp ON wp.ID = pm.post_id WHERE wp.ID IS NULL"
    );

    $empty_terms = array();
    if (pa_delete_empty_terms_enabled()) {
        $default_category = (int) get_option('default_category', 0);
        $empty_terms = $wpdb->get_results($wpdb->prepare(
            "SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, t.name
             FROM $wpdb->term_taxonomy tt
             INNER JOIN $wpdb->terms t ON t.term_id = tt.term_id
             LEFT JOIN $wpdb->term_relationships tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
             WHERE tr.object_id IS NULL
               AND NOT (tt.taxonomy = 'category' AND tt.term_id = %d)",
            $default_category
        ));
        if (!is_array($empty_terms)) {
            $empty_terms = array();
        }
    }

    $tables = $wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}%'");
    if (!is_array($tables)) {
        $tables = array();
    }

    return array(
        'posts'       => $posts,
        'revisions'   => $revisions,
        'orphan_meta' => $orphan_meta,
        'empty_terms' => $empty_terms,
        'tables'      => $tables,
    );
}

function pa_run_cleanup($dry_run = false) {
    global $wpdb;

    $days = pa_get_days();
    if (null === $days) {
        $message = 'Pulizia non eseguita: il valore salvato per l\'età degli articoli non è valido (minimo 30 giorni). Correggi le impostazioni e riprova.';
        if (!$dry_run) {
            update_option('pa_last_log', $message);
        }
        return array('error' => $message);
    }

    $candidates = pa_collect_candidates($days);
    $permanent  = pa_is_permanent_delete();

    $result = array(
        'days'          => $days,
        'permanent'     => $permanent,
        'posts'         => count($candidates['posts']),
        'post_titles'   => array(),
        'revisions'     => count($candidates['revisions']),
        'orphan_meta'   => $candidates['orphan_meta'],
        'empty_terms'   => count($candidates['empty_terms']),
        'terms_enabled' => pa_delete_empty_terms_enabled(),
        'tables'        => count($candidates['tables']),
    );
    foreach (array_slice($candidates['posts'], 0, 10) as $post_id) {
        $result['post_titles'][] = get_the_title($post_id);
    }

    if ($dry_run) {
        return $result;
    }

    $done_posts = 0;
    foreach ($candidates['posts'] as $post_id) {
        $deleted = $permanent ? wp_delete_post($post_id, true) : wp_trash_post($post_id);
        if ($deleted) {
            $done_posts++;
        }
    }

    $done_revisions = 0;
    foreach ($candidates['revisions'] as $revision_id) {
        if (wp_delete_post_revision($revision_id)) {
            $done_revisions++;
        }
    }

    $done_meta = $wpdb->query(
        "DELETE pm FROM $wpdb->postmeta pm LEFT JOIN $wpdb->posts wp ON wp.ID = pm.post_id WHERE wp.ID IS NULL"
    );
    $done_meta = false === $done_meta ? 0 : (int) $done_meta;

    $done_terms = 0;
    foreach ($candidates['empty_terms'] as $term) {
        $deleted = wp_delete_term((int) $term->term_id, $term->taxonomy);
        if (true === $deleted) {
            $done_terms++;
        }
    }

    foreach ($candidates['tables'] as $table) {
        $wpdb->query("OPTIMIZE TABLE $table");
    }

    $log = array();
    $log[] = $permanent
        ? "Articoli eliminati definitivamente (> $days giorni): $done_posts"
        : "Articoli spostati nel cestino (> $days giorni): $done_posts";
    $log[] = "Revisioni eliminate (> $days giorni): $done_revisions";
    $log[] = "Meta orfani eliminati: $done_meta";
    $log[] = pa_delete_empty_terms_enabled()
        ? "Termini vuoti eliminati: $done_terms"
        : 'Termini vuoti: pulizia disattivata';
    $log[] = 'Tabelle ottimizzate: ' . count($candidates['tables']);
    update_option('pa_last_log', implode("\n", $log));

    $result['posts']       = $done_posts;
    $result['revisions']   = $done_revisions;
    $result['orphan_meta'] = $done_meta;
    $result['empty_terms'] = $done_terms;
    return $result;
}
add_action('pa_cleanup_event', function () {
    if (pa_is_enabled()) {
        pa_run_cleanup(false);
    }
});

// 5. Azioni manuali: anteprima, conferma esplicita con token monouso, annullamento.
function pa_handle_manual_actions() {
    if (!isset($_POST['pa_preview']) && !isset($_POST['pa_run_now']) && !isset($_POST['pa_cancel'])) {
        return null;
    }
    if (!current_user_can('manage_options')) {
        return array('type' => 'error', 'message' => 'Non hai i permessi per eseguire la pulizia.');
    }
    check_admin_referer('pa_manual_action', 'pa_manual_nonce');

    $transient_key = 'pa_preview_token_' . get_current_user_id();

    if (isset($_POST['pa_cancel'])) {
        delete_transient($transient_key);
        return array('type' => 'info', 'message' => 'Pulizia annullata: nessuna modifica è stata apportata.');
    }

    if (isset($_POST['pa_preview'])) {
        $preview = pa_run_cleanup(true);
        if (isset($preview['error'])) {
            return array('type' => 'error', 'message' => $preview['error']);
        }
        $token = wp_generate_password(32, false);
        set_transient($transient_key, $token, 10 * MINUTE_IN_SECONDS);
        return array('type' => 'preview', 'preview' => $preview, 'token' => $token);
    }

    // Esecuzione: richiede conferma esplicita e token dell'anteprima.
    $token = isset($_POST['pa_preview_token']) ? sanitize_text_field(wp_unslash($_POST['pa_preview_token'])) : '';
    $saved = get_transient($transient_key);
    delete_transient($transient_key);
    if (!isset($_POST['pa_confirm']) || !$saved || !hash_equals($saved, $token)) {
        return array(
            'type'    => 'error',
            'message' => 'Pulizia non eseguita: serve un\'anteprima recente e la conferma esplicita. Riprova dall\'anteprima.',
        );
    }

    $result = pa_run_cleanup(false);
    if (isset($result['error'])) {
        return array('type' => 'error', 'message' => $result['error']);
    }
    return array(
        'type'    => 'success',
        'message' => $result['permanent']
            ? 'Pulizia eseguita: gli articoli sono stati eliminati definitivamente. Controlla il log qui sotto.'
            : 'Pulizia eseguita: gli articoli sono stati spostati nel cestino e sono recuperabili da lì. Controlla il log qui sotto.',
    );
}

// 6. Pagina impostazioni.
function pa_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Non hai i permessi per accedere a questa pagina.'));
    }

    $notice   = pa_handle_manual_actions();
    $days     = pa_get_days();
    $days_ui  = null === $days ? 365 : $days;
    $frequency = pa_get_frequency();
    $freq_ui  = null === $frequency ? 'monthly' : $frequency;
    $enabled  = pa_is_enabled();
    $permanent = pa_is_permanent_delete();
    $terms_on = pa_delete_empty_terms_enabled();
    $next_run = wp_next_scheduled('pa_cleanup_event');
    ?>
    <div class="wrap">
        <h1>Pulizia Automatica Articoli</h1>

        <?php settings_errors(); ?>

        <div class="notice notice-warning">
            <p><strong>Attenzione: questa pulizia rimuove contenuti.</strong>
            Fai un backup completo del database prima di abilitarla o eseguirla.
            Gli articoli pubblicati più vecchi della soglia vengono
            <?php echo $permanent ? '<strong>eliminati definitivamente, senza cestino</strong>' : 'spostati nel cestino (recuperabili finché non viene svuotato)'; ?>.
            Vengono inoltre eliminate le revisioni più vecchie della stessa soglia, i meta orfani
            <?php echo $terms_on ? 'e i termini vuoti (categoria predefinita esclusa)' : '(i termini vuoti non vengono toccati: opzione disattivata)'; ?>,
            e ottimizzate le tabelle del database. L'attivazione del plugin, da sola, non schedula e non cancella nulla:
            la pulizia automatica parte solo se la abiliti qui sotto.</p>
        </div>

        <?php if ($notice && 'preview' !== $notice['type']) : ?>
            <div class="notice notice-<?php echo esc_attr('error' === $notice['type'] ? 'error' : ('success' === $notice['type'] ? 'success' : 'info')); ?> is-dismissible">
                <p><?php echo esc_html($notice['message']); ?></p>
            </div>
        <?php endif; ?>

        <p>
            <strong>Stato pulizia automatica:</strong>
            <?php if (!$enabled) : ?>
                disattivata. Nessuna esecuzione è schedulata.
            <?php elseif ($next_run) : ?>
                attiva. Prossima esecuzione: <strong><?php echo esc_html(wp_date('j F Y, H:i', $next_run)); ?></strong>.
            <?php else : ?>
                attiva, ma nessuna esecuzione risulta schedulata: controlla la frequenza e salva di nuovo le impostazioni.
            <?php endif; ?>
        </p>

        <form method="post" action="options.php">
            <?php settings_fields('pa_settings_group'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Pulizia automatica</th>
                    <td>
                        <label for="pa_enabled">
                            <input type="checkbox" id="pa_enabled" name="pa_enabled" value="1" <?php checked($enabled); ?> />
                            Abilita la pulizia automatica programmata
                        </label>
                        <p class="description">Disattivata di default. Quando la abiliti, la prima esecuzione avviene dopo l'intervallo scelto, mai subito.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pa_days">Età articoli (giorni)</label></th>
                    <td>
                        <input type="number" id="pa_days" name="pa_days" value="<?php echo esc_attr($days_ui); ?>" min="30" step="1" required />
                        <p class="description">Minimo 30 giorni. Conta la data di pubblicazione degli articoli pubblicati; la stessa soglia vale per le revisioni.</p>
                        <?php if (null === $days) : ?>
                            <p class="description"><strong>Il valore salvato in precedenza non era valido: la pulizia è bloccata finché non salvi un valore corretto.</strong></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pa_frequency">Frequenza</label></th>
                    <td>
                        <select id="pa_frequency" name="pa_frequency">
                            <option value="daily" <?php selected($freq_ui, 'daily'); ?>>Giornaliera</option>
                            <option value="weekly" <?php selected($freq_ui, 'weekly'); ?>>Settimanale</option>
                            <option value="monthly" <?php selected($freq_ui, 'monthly'); ?>>Ogni 30 giorni</option>
                        </select>
                        <p class="description">Cambiare frequenza o abilitazione rischedula la prossima esecuzione.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Cancellazione articoli</th>
                    <td>
                        <label for="pa_permanent_delete">
                            <input type="checkbox" id="pa_permanent_delete" name="pa_permanent_delete" value="1" <?php checked($permanent); ?> />
                            Elimina definitivamente invece di spostare nel cestino
                        </label>
                        <p class="description">Disattivata di default: gli articoli vanno nel cestino e restano recuperabili. Attivala solo se accetti una cancellazione irreversibile.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Termini vuoti</th>
                    <td>
                        <label for="pa_delete_empty_terms">
                            <input type="checkbox" id="pa_delete_empty_terms" name="pa_delete_empty_terms" value="1" <?php checked($terms_on); ?> />
                            Elimina anche categorie, tag e altri termini senza contenuti
                        </label>
                        <p class="description">Disattivata di default. La categoria predefinita è sempre protetta.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Salva impostazioni'); ?>
        </form>

        <hr>

        <h2>Pulizia manuale</h2>
        <p>Prima viene mostrata un'anteprima con i conteggi: nulla viene rimosso finché non confermi esplicitamente.</p>
        <form method="post">
            <?php wp_nonce_field('pa_manual_action', 'pa_manual_nonce'); ?>
            <?php submit_button('Mostra anteprima', 'secondary', 'pa_preview'); ?>
        </form>

        <?php if ($notice && 'preview' === $notice['type']) : $p = $notice['preview']; ?>
            <div class="notice notice-info">
                <p><strong>Anteprima pulizia</strong> (soglia: <?php echo esc_html($p['days']); ?> giorni). Se confermi:</p>
                <ul style="list-style: disc; margin-left: 2em;">
                    <li>Articoli pubblicati oltre soglia: <strong><?php echo esc_html($p['posts']); ?></strong>
                        (<?php echo $p['permanent'] ? 'eliminati definitivamente' : 'spostati nel cestino'; ?>)</li>
                    <li>Revisioni oltre soglia: <strong><?php echo esc_html($p['revisions']); ?></strong> eliminate</li>
                    <li>Meta orfani: <strong><?php echo esc_html($p['orphan_meta']); ?></strong> eliminati</li>
                    <li>Termini vuoti: <?php echo $p['terms_enabled']
                        ? '<strong>' . esc_html($p['empty_terms']) . '</strong> eliminati (categoria predefinita esclusa)'
                        : 'non toccati (opzione disattivata)'; ?></li>
                    <li>Tabelle da ottimizzare: <strong><?php echo esc_html($p['tables']); ?></strong></li>
                </ul>
                <?php if (!empty($p['post_titles'])) : ?>
                    <p>Primi articoli interessati: <?php echo esc_html(implode('; ', $p['post_titles'])); ?></p>
                <?php endif; ?>
            </div>
            <form method="post">
                <?php wp_nonce_field('pa_manual_action', 'pa_manual_nonce'); ?>
                <input type="hidden" name="pa_preview_token" value="<?php echo esc_attr($notice['token']); ?>" />
                <p>
                    <label for="pa_confirm">
                        <input type="checkbox" id="pa_confirm" name="pa_confirm" value="1" required />
                        Ho letto l'anteprima e confermo di voler eseguire la pulizia<?php echo $p['permanent'] ? ' con cancellazione definitiva degli articoli' : ''; ?>. Ho un backup o accetto le conseguenze.
                    </label>
                </p>
                <?php submit_button('Esegui pulizia ora', 'primary', 'pa_run_now', false); ?>
                <?php submit_button('Annulla', 'secondary', 'pa_cancel', false, array('formnovalidate' => 'formnovalidate')); ?>
            </form>
        <?php endif; ?>

        <hr>

        <h2>Log ultima esecuzione</h2>
        <pre style="background:#f9f9f9;padding:10px;border:1px solid #ccc;"><?php
$log = get_option('pa_last_log');
if ($log) {
    echo esc_html($log);
    // Elimina log dopo la visualizzazione (comportamento storico del plugin).
    delete_option('pa_last_log');
} else {
    echo 'Nessun log disponibile.';
}
?></pre>
    </div>
    <?php
}
