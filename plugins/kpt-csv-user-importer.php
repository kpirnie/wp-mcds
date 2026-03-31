<?php
/**
 * Plugin Name:  KPT CSV User Importer
 * Description:  Generic CSV to WordPress user importer with column mapping and Ultimate Member support.
 * Version:      1.2.0
 * Author:       Kevin Pirnie
 * License:      GPL-2.0+
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class KPT_CSV_User_Importer {

    const MENU_SLUG      = 'kpt-csv-user-importer';
    const DATA_TRANSIENT = 'kpt_csv_data_';
    const RESULTS_KEY    = 'kpt_csv_results_';
    const MAPPING_KEY    = 'kpt_csv_mapping_';
    const TTL            = 7200;
    const PROGRESS_KEY   = 'kpt_csv_progress_';
    const BATCH_SIZE     = 25;

    public function __construct() {
        add_action( 'admin_menu',          [ $this, 'add_menu' ] );
        add_action( 'admin_post_kpt_csv_upload', [ $this, 'handle_upload' ] );
        add_action( 'admin_post_kpt_csv_import',   [ $this, 'handle_import' ] );
        add_action( 'admin_post_kpt_csv_preview',      [ $this, 'handle_preview' ] );
        add_action( 'wp_ajax_kpt_csv_batch',        [ $this, 'handle_batch' ] );
        add_action( 'wp_ajax_kpt_bulk_delete',        [ $this, 'handle_bulk_delete' ] );
    }

    // -------------------------------------------------------------------------
    // Menu
    // -------------------------------------------------------------------------

    public function add_menu(): void {
        add_users_page(
            'CSV User Importer',
            'CSV User Importer',
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_page' ]
        );
        add_users_page(
            'Manage Imported Users',
            'Manage Imported Users',
            'manage_options',
            self::MENU_SLUG . '-manage',
            [ $this, 'render_manage_page' ]
        );
    }

    // -------------------------------------------------------------------------
    // Page router
    // -------------------------------------------------------------------------

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }

        $step  = isset( $_GET['step'] )  ? absint( $_GET['step'] )           : 1;
        $token = isset( $_GET['token'] ) ? sanitize_key( $_GET['token'] )    : '';

        echo '<div class="wrap"><h1>CSV User Importer</h1>';

        // Step breadcrumb
        $steps = [ 1 => 'Upload', 2 => 'Map Fields', 3 => 'Preview', 4 => 'Import', 5 => 'Results' ];
        echo '<p style="color:#888">';
        foreach ( $steps as $n => $label ) {
            $active = ( $n === $step ) ? 'font-weight:600;color:#1d2327' : '';
            echo '<span style="' . $active . '">' . esc_html( $label ) . '</span>';
            if ( $n < count( $steps ) ) {
                echo ' &rsaquo; ';
            }
        }
        echo '</p>';

        switch ( $step ) {
            case 2:
                $this->render_step_map( $token );
                break;
            case 3:
                $this->render_step_preview( $token );
                break;
            case 4:
                $this->render_step_import( $token );
                break;
            case 5:
                $this->render_step_results( $token );
                break;
            default:
                $this->render_step_upload();
        }

        echo '</div>';
    }

    // -------------------------------------------------------------------------
    // Step 1 — Upload
    // -------------------------------------------------------------------------

    private function render_step_upload(): void {
        ?>
        <p>Upload a CSV file. The first row must contain column headers. You will map each column on the next screen.</p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
            <?php wp_nonce_field( 'kpt_csv_upload', 'kpt_nonce' ); ?>
            <input type="hidden" name="action" value="kpt_csv_upload">

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="csv_file">CSV file</label></th>
                    <td><input type="file" name="csv_file" id="csv_file" accept=".csv" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="update_existing">Existing users</label></th>
                    <td>
                        <select name="update_existing" id="update_existing">
                            <option value="update">Update (match by email, then username)</option>
                            <option value="skip">Skip duplicates</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="default_role">Default role</label></th>
                    <td>
                        <select name="default_role" id="default_role">
                            <option value="">— Use CSV role column if mapped, else Subscriber —</option>
                            <?php foreach ( wp_roles()->roles as $slug => $info ) : ?>
                                <?php if ( in_array( $slug, [ 'administrator', 'super admin' ], true ) ) continue; ?>
                                <option value="<?php echo esc_attr( $slug ); ?>">
                                    <?php echo esc_html( $info['name'] ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">Overrides the CSV role column. Administrators cannot be assigned via import.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Email notifications</th>
                    <td>
                        <label>
                            <input type="checkbox" name="send_notifications" value="1">
                            Send new-user notification emails
                        </label>
                        <p class="description">Leave unchecked for bulk imports to avoid flooding inboxes.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button( 'Upload & Configure Mapping' ); ?>
        </form>
        <?php
    }

    // -------------------------------------------------------------------------
    // Step 2 — Column mapping
    // -------------------------------------------------------------------------

    private function render_step_map( string $token ): void {
        $data = get_transient( self::DATA_TRANSIENT . $token );

        if ( ! $data ) {
            $this->expired_notice();
            return;
        }

        $headers        = $data['headers'];
        $sample_rows    = array_slice( $data['rows'], 0, 3 );
        $existing_keys  = $this->get_existing_meta_keys();
        $core_fields    = $this->get_core_fields();
        ?>
        <p>
            Map each CSV column to a WordPress user field or user meta key.<br>
            Columns set to <em>Skip</em> are ignored. Columns marked <em>New meta key</em> will create a new entry in <code>wp_usermeta</code>.
        </p>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'kpt_csv_preview', 'kpt_nonce' ); ?>
            <input type="hidden" name="action" value="kpt_csv_preview">
            <input type="hidden" name="token"  value="<?php echo esc_attr( $token ); ?>">

            <table class="widefat striped" style="max-width:1000px">
                <thead>
                    <tr>
                        <th style="width:22%">CSV column</th>
                        <th style="width:35%">Map to</th>
                        <th style="width:22%">New meta key</th>
                        <th style="width:21%">Sample values</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $headers as $i => $header ) :
                    $auto = $this->auto_detect( $header, $core_fields, $existing_keys );
                    ?>
                    <tr>
                        <td><code><?php echo esc_html( $header ); ?></code></td>
                        <td>
                            <select name="mapping[<?php echo $i; ?>][type]"
                                    class="kpt-map-type"
                                    data-index="<?php echo $i; ?>"
                                    style="width:100%">
                                <option value="skip">— Skip —</option>

                                <optgroup label="Core user fields">
                                    <?php foreach ( $core_fields as $key => $label ) :
                                        $sel = ( $auto === 'core:' . $key ) ? ' selected' : '';
                                        ?>
                                        <option value="core:<?php echo esc_attr( $key ); ?>"<?php echo $sel; ?>>
                                            <?php echo esc_html( $label ); ?>&nbsp;(<?php echo esc_html( $key ); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>

                                <?php if ( ! empty( $existing_keys ) ) : ?>
                                <optgroup label="Existing meta keys">
                                    <?php foreach ( $existing_keys as $mk ) :
                                        $sel = ( $auto === 'meta:' . $mk ) ? ' selected' : '';
                                        ?>
                                        <option value="meta:<?php echo esc_attr( $mk ); ?>"<?php echo $sel; ?>>
                                            <?php echo esc_html( $mk ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <?php endif; ?>

                                <option value="meta:__new__"<?php echo ( $auto === 'meta:__new__' ) ? ' selected' : ''; ?>>
                                    New meta key &rarr;
                                </option>
                            </select>
                        </td>
                        <td>
                            <input type="text"
                                   name="mapping[<?php echo $i; ?>][new_key]"
                                   id="kpt_new_<?php echo $i; ?>"
                                   placeholder="e.g. specialty"
                                   style="width:100%;display:none"
                                   value="<?php echo esc_attr( strtolower( str_replace( ' ', '_', $header ) ) ); ?>">
                        </td>
                        <td style="font-size:12px;color:#666">
                            <?php
                            $samples = [];
                            foreach ( $sample_rows as $row ) {
                                $val = trim( $row[ $i ] ?? '' );
                                if ( $val !== '' ) {
                                    $samples[] = esc_html( mb_strimwidth( $val, 0, 30, '…' ) );
                                }
                            }
                            echo implode( '<br>', $samples ) ?: '<em>empty</em>';
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <p class="description" style="margin-top:1em;max-width:1000px">
                <strong>Required:</strong> at least <code>user_email</code> must be mapped.<br>
                <strong>Ultimate Member:</strong> <code>account_status</code> is automatically set to <code>approved</code> for every imported user unless you map it explicitly in your CSV.
            </p>

            <p>
                <?php submit_button( 'Preview Import', 'primary', 'submit', false ); ?>
                &nbsp;
                <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ); ?>" class="button">Start Over</a>
            </p>
        </form>

        <script>
        (function() {
            function toggle(sel) {
                var idx   = sel.dataset.index;
                var input = document.getElementById('kpt_new_' + idx);
                var show  = sel.value === 'meta:__new__';
                input.style.display = show ? 'inline-block' : 'none';
                input.required      = show;
            }
            document.querySelectorAll('.kpt-map-type').forEach(function(sel) {
                toggle(sel);
                sel.addEventListener('change', function() { toggle(this); });
            });
        })();
        </script>
        <?php
    }

    // -------------------------------------------------------------------------
    // Step 3 — Results
    // -------------------------------------------------------------------------

    private function render_step_results( string $token ): void {
        $results = get_transient( self::RESULTS_KEY . $token );

        if ( ! $results ) {
            echo '<p>No results data found. <a href="' . esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ) . '">Start over</a>.</p>';
            return;
        }

        $has_errors  = ! empty( $results['errors'] );
        $error_count = count( $results['errors'] ?? [] );
        ?>
        <h2>Import complete</h2>

        <table class="widefat" style="max-width:500px;margin-bottom:1.5em">
            <tbody>
                <tr><th>Total rows processed</th><td><?php echo intval( $results['total'] ); ?></td></tr>
                <tr><th>Inserted</th><td style="color:#2e7d32"><?php echo intval( $results['inserted'] ); ?></td></tr>
                <tr><th>Updated</th><td style="color:#1565c0"><?php echo intval( $results['updated'] ); ?></td></tr>
                <tr><th>Skipped</th><td style="color:#888"><?php echo intval( $results['skipped'] ); ?></td></tr>
                <tr><th>Errors</th><td style="color:<?php echo $has_errors ? '#c62828' : '#888'; ?>">
                    <?php echo intval( count( $results['errors'] ) ); ?>
                </td></tr>
            </tbody>
        </table>

        <?php if ( $has_errors ) : ?>
            <div class="notice notice-error" style="max-width:800px;padding:.5em 1em">
                <h3 style="margin:.5em 0"><?php echo $error_count; ?> error<?php echo $error_count !== 1 ? 's' : ''; ?> during import</h3>
                <ul class="ul-disc" style="margin:.5em 0 .5em 1.5em;max-height:400px;overflow-y:auto">
                    <?php foreach ( $results['errors'] as $err ) : ?>
                        <li style="margin:.2em 0"><?php echo esc_html( $err ); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ( ! empty( $results['skip_log'] ) ) : ?>
            <details style="max-width:800px;margin-top:1em">
                <summary style="cursor:pointer;font-weight:500">
                    Skipped row details (<?php echo count( $results['skip_log'] ); ?> rows)
                </summary>
                <ul class="ul-disc" style="margin:.5em 0 .5em 1.5em;max-height:300px;overflow-y:auto;font-size:12px">
                    <?php foreach ( $results['skip_log'] as $s ) : ?>
                        <li style="margin:.2em 0"><?php echo esc_html( $s ); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>

        <p>
            <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ); ?>" class="button button-primary">
                Import Another File
            </a>
        </p>
        <?php

        delete_transient( self::RESULTS_KEY . $token );
    }

    // -------------------------------------------------------------------------
    // Step 3 — Preview
    // -------------------------------------------------------------------------

    private function render_step_preview( string $token ): void {
        $csv_data = get_transient( self::DATA_TRANSIENT . $token );
        $mapping  = get_transient( self::MAPPING_KEY   . $token );

        if ( ! $csv_data || ! $mapping ) {
            $this->expired_notice();
            return;
        }

        $headers   = $csv_data['headers'];
        $all_rows  = $csv_data['rows'];
        $preview   = array_slice( $all_rows, 0, 20 );
        $total     = count( $all_rows );

        // Resolve display labels for mapped columns only
        $core_fields = $this->get_core_fields();
        $col_labels  = [];
        foreach ( $mapping as $idx => $map ) {
            if ( $map['target'] === 'core' ) {
                $col_labels[ $idx ] = ( $core_fields[ $map['key'] ] ?? $map['key'] ) . ' [core]';
            } else {
                $col_labels[ $idx ] = $map['key'] . ' [meta]';
            }
        }
        ?>
        <p>
            Showing the first <?php echo min( 20, $total ); ?> of <strong><?php echo $total; ?></strong> rows
            as they will be imported based on your mapping.<br>
            Columns set to <em>Skip</em> are hidden.
        </p>

        <div style="overflow-x:auto;max-width:100%">
        <table class="widefat striped" style="font-size:12px">
            <thead>
                <tr>
                    <th>#</th>
                    <?php foreach ( $col_labels as $idx => $label ) : ?>
                        <th title="CSV: <?php echo esc_attr( $headers[ $idx ] ); ?>">
                            <?php echo esc_html( $label ); ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ( $preview as $r => $row ) : ?>
                <tr>
                    <td style="color:#888"><?php echo $r + 1; ?></td>
                    <?php foreach ( $col_labels as $idx => $label ) :
                        $val = trim( $row[ $idx ] ?? '' );
                        $empty = ( $val === '' );
                        ?>
                        <td style="<?php echo $empty ? 'color:#bbb' : ''; ?>">
                            <?php echo $empty ? '<em>empty</em>' : esc_html( mb_strimwidth( $val, 0, 60, '…' ) ); ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php if ( $total > 20 ) : ?>
            <p class="description">… and <?php echo $total - 20; ?> more rows not shown.</p>
        <?php endif; ?>

        <p style="margin-top:1.5em">
            <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG . '&step=4&token=' . $token ) ); ?>"
               class="button button-primary">
                Confirm &mdash; Run Import
            </a>
            &nbsp;
            <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ); ?>"
               class="button"
               onclick="return confirm('Cancel the import and start over?')">
                Cancel
            </a>
        </p>
        <?php
    }

    // -------------------------------------------------------------------------
    // Handler: preview POST — saves mapping, redirects to preview page
    // -------------------------------------------------------------------------

    public function handle_preview(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }
        check_admin_referer( 'kpt_csv_preview', 'kpt_nonce' );

        $token    = sanitize_key( $_POST['token'] ?? '' );
        $csv_data = get_transient( self::DATA_TRANSIENT . $token );

        if ( ! $csv_data ) {
            wp_die( 'Session expired. Please start over.' );
        }

        $raw_mapping = $_POST['mapping'] ?? [];
        $field_map   = [];

        foreach ( $raw_mapping as $idx => $entry ) {
            $type = sanitize_text_field( $entry['type'] ?? 'skip' );
            if ( $type === 'skip' ) {
                continue;
            }
            if ( $type === 'meta:__new__' ) {
                $new_key = sanitize_key( $entry['new_key'] ?? '' );
                if ( $new_key === '' ) {
                    continue;
                }
                $field_map[ $idx ] = [ 'target' => 'meta', 'key' => $new_key ];
            } elseif ( str_starts_with( $type, 'core:' ) ) {
                $field_map[ $idx ] = [ 'target' => 'core', 'key' => substr( $type, 5 ) ];
            } elseif ( str_starts_with( $type, 'meta:' ) ) {
                $field_map[ $idx ] = [ 'target' => 'meta', 'key' => substr( $type, 5 ) ];
            }
        }

        // Validate email is mapped
        $has_email = false;
        foreach ( $field_map as $map ) {
            if ( $map['target'] === 'core' && $map['key'] === 'user_email' ) {
                $has_email = true;
                break;
            }
        }
        if ( ! $has_email ) {
            wp_die( 'Mapping must include user_email to proceed.' );
        }

        set_transient( self::MAPPING_KEY . $token, $field_map, self::TTL );

        wp_safe_redirect( admin_url( 'users.php?page=' . self::MENU_SLUG . '&step=3&token=' . $token ) );
        exit;
    }

    // -------------------------------------------------------------------------
    // Handler: upload POST
    // -------------------------------------------------------------------------

    public function handle_upload(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }
        check_admin_referer( 'kpt_csv_upload', 'kpt_nonce' );

        if ( empty( $_FILES['csv_file']['tmp_name'] ) ) {
            wp_die( 'No file received.' );
        }

        $file = $_FILES['csv_file'];
        $ext  = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( $ext !== 'csv' ) {
            wp_die( 'Only .csv files are accepted.' );
        }

        $raw = file_get_contents( $file['tmp_name'] );
        if ( $raw === false ) {
            wp_die( 'Could not read uploaded file.' );
        }

        // Strip UTF-8 BOM if present
        if ( str_starts_with( $raw, "\xEF\xBB\xBF" ) ) {
            $raw = substr( $raw, 3 );
        }

        // Normalise line endings then split
        $raw       = str_replace( [ "\r\n", "\r" ], "\n", $raw );
        $all_lines = explode( "\n", $raw );

        $delimiter = $this->detect_delimiter( $all_lines[0] ?? '' );

        $headers = null;
        $rows    = [];

        foreach ( $all_lines as $line ) {
            $row = str_getcsv( $line, $delimiter );
            if ( $headers === null ) {
                $headers = array_map( 'trim', $row );
                continue;
            }
            // Skip blank rows
            if ( count( array_filter( $row, 'strlen' ) ) === 0 ) {
                continue;
            }
            $rows[] = $row;
        }

        if ( empty( $headers ) ) {
            wp_die( 'Could not parse CSV — no headers found.' );
        }

        $token = strtolower( wp_generate_password( 20, false ) );

        // Sanitise role — never allow administrator via import
        $raw_role     = sanitize_key( $_POST['default_role'] ?? '' );
        $safe_role    = ( $raw_role !== '' && $raw_role !== 'administrator' && isset( wp_roles()->roles[ $raw_role ] ) )
                        ? $raw_role : '';

        set_transient( self::DATA_TRANSIENT . $token, [
            'headers'            => $headers,
            'rows'               => $rows,
            'update_existing'    => sanitize_key( $_POST['update_existing'] ?? 'update' ),
            'send_notifications' => ! empty( $_POST['send_notifications'] ),
            'default_role'       => $safe_role,
        ], self::TTL );

        wp_safe_redirect( admin_url( 'users.php?page=' . self::MENU_SLUG . '&step=2&token=' . $token ) );
        exit;
    }

    // -------------------------------------------------------------------------
    // Step 4 — Import (AJAX progress UI)
    // -------------------------------------------------------------------------

    private function render_step_import( string $token ): void {
        $csv_data = get_transient( self::DATA_TRANSIENT . $token );
        $mapping  = get_transient( self::MAPPING_KEY   . $token );

        if ( ! $csv_data || ! $mapping ) {
            $this->expired_notice();
            return;
        }

        $total = count( $csv_data['rows'] );
        $nonce = wp_create_nonce( 'kpt_csv_batch_' . $token );
        ?>
        <p>Importing <strong><?php echo intval( $total ); ?></strong> users in batches of <?php echo self::BATCH_SIZE; ?>. Do not close this page.</p>

        <div style="max-width:600px;margin-top:1.5em">
            <div style="background:#e0e0e0;border-radius:4px;height:28px;overflow:hidden">
                <div id="kpt-bar"
                     style="background:#2271b1;height:100%;width:0%;transition:width .3s ease;border-radius:4px"></div>
            </div>
            <p id="kpt-status" style="margin:.6em 0 0;color:#555">Starting&hellip;</p>
        </div>

        <div id="kpt-error-list" style="max-width:700px;margin-top:1em;display:none">
            <strong>Errors:</strong>
            <ul class="ul-disc" id="kpt-errors" style="margin-top:.4em"></ul>
        </div>

        <script>
        (function() {
            var token   = <?php echo wp_json_encode( $token ); ?>;
            var nonce   = <?php echo wp_json_encode( $nonce ); ?>;
            var ajaxurl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            var total   = <?php echo intval( $total ); ?>;
            var done    = 0;
            var offset  = 0;
            var batchSize = <?php echo self::BATCH_SIZE; ?>;
            var resultsUrl = <?php echo wp_json_encode( admin_url( 'users.php?page=' . self::MENU_SLUG . '&step=5&token=' . $token ) ); ?>;
            var cInserted = 0, cUpdated = 0, cSkipped = 0, cErrors = 0;

            var bar    = document.getElementById('kpt-bar');
            var status = document.getElementById('kpt-status');
            var errWrap = document.getElementById('kpt-error-list');
            var errList = document.getElementById('kpt-errors');

            function pct( n, t ) { return t > 0 ? Math.round( n / t * 100 ) : 0; }

            function addErrors( errors ) {
                if ( ! errors || ! errors.length ) return;
                errWrap.style.display = 'block';
                errors.forEach( function(e) {
                    var li = document.createElement('li');
                    li.textContent = e;
                    errList.appendChild(li);
                });
            }

            function runBatch() {
                var fd = new FormData();
                fd.append( 'action',  'kpt_csv_batch' );
                fd.append( 'token',   token );
                fd.append( 'nonce',   nonce );
                fd.append( 'offset',  offset );

                fetch( ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' } )
                    .then( function(r) { return r.json(); } )
                    .then( function(data) {
                        if ( ! data.success ) {
                            status.textContent = 'Error: ' + ( data.data || 'unknown error' );
                            status.style.color = '#c62828';
                            return;
                        }

                        done      += data.data.processed;
                        cInserted += data.data.inserted || 0;
                        cUpdated  += data.data.updated  || 0;
                        cSkipped  += data.data.skipped  || 0;
                        cErrors   += ( data.data.errors || [] ).length;
                        offset += batchSize;
                        addErrors( data.data.errors );

                        var p = pct( done, total );
                        bar.style.width = p + '%';
                        status.textContent = done + ' of ' + total + ' processed (' + p + '%)' +
                ' — inserted: ' + cInserted + ', updated: ' + cUpdated + ', skipped: ' + cSkipped + ', errors: ' + cErrors;

                        if ( data.data.done ) {
                            bar.style.width     = '100%';
                            bar.style.background = '#46b450';
                            status.textContent  = 'Import complete. Redirecting…';
                            setTimeout( function() { window.location = resultsUrl; }, 1200 );
                        } else {
                            runBatch();
                        }
                    } )
                    .catch( function(err) {
                        status.textContent = 'Network error — ' + err.message + '. Retrying in 3s…';
                        status.style.color = '#c62828';
                        setTimeout( runBatch, 3000 );
                    } );
            }

            runBatch();
        })();
        </script>
        <?php
    }

    // -------------------------------------------------------------------------
    // AJAX: process one batch
    // -------------------------------------------------------------------------

    public function handle_batch(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Insufficient permissions.' );
        }

        $token = sanitize_key( $_POST['token'] ?? '' );

        if ( ! wp_verify_nonce( sanitize_text_field( $_POST['nonce'] ?? '' ), 'kpt_csv_batch_' . $token ) ) {
            wp_send_json_error( 'Invalid nonce.' );
        }

        $data    = get_transient( self::DATA_TRANSIENT . $token );
        $mapping = get_transient( self::MAPPING_KEY   . $token );

        if ( ! $data || ! $mapping ) {
            wp_send_json_error( 'Session expired.' );
        }

        $offset             = absint( $_POST['offset'] ?? 0 );
        $rows               = $data['rows'];
        $update_existing    = $data['update_existing'];
        $send_notifications = $data['send_notifications'];
        $default_role       = $data['default_role'] ?? '';
        $batch              = array_slice( $rows, $offset, self::BATCH_SIZE, true );

        // Load or initialise cumulative results
        $results = get_transient( self::PROGRESS_KEY . $token ) ?: [
            'total'    => count( $rows ),
            'inserted' => 0,
            'updated'  => 0,
            'skipped'  => 0,
            'errors'   => [],
            'skip_log' => [],
        ];

        $batch_errors = [];
        $batch_inserted = 0;
        $batch_updated  = 0;
        $batch_skipped  = 0;

        foreach ( $batch as $line_num => $row ) {
            $core_data = [];
            $meta_data = [];

            foreach ( $mapping as $idx => $map ) {
                $value = isset( $row[ $idx ] ) ? trim( $row[ $idx ] ) : '';
                if ( $map['target'] === 'core' ) {
                    $core_data[ $map['key'] ] = $value;
                } else {
                    $meta_data[ $map['key'] ] = $value;
                }
            }

            // Auto-set account_status for UM unless already in CSV
            if ( ! isset( $meta_data['account_status'] ) ) {
                $meta_data['account_status'] = 'approved';
            }

            // Generate email if missing
            $email_was_generated = false;
            if ( empty( $core_data['user_email'] ) ) {
                $site_host = preg_replace( '#^https?://#i', '', rtrim( get_option( 'siteurl' ), '/' ) );
                $first     = strtolower( sanitize_user( $core_data['first_name'] ?? '', true ) );
                $last      = strtolower( sanitize_user( $core_data['last_name']  ?? '', true ) );
                $local     = trim( $first . '.' . $last, '.' ) ?: 'user';
                $generated = $local . '@' . $site_host;
                if ( $this->find_user_by_email( $generated ) && $update_existing === 'skip' ) {
                    $results['skipped']++;
                    $batch_skipped++;
                    $results['skip_log'][] = $csv_row_label . ': generated email ' . $generated . ' already exists';
                    continue;
                }
                $core_data['user_email'] = $generated;
                $email_was_generated     = true;
            }

            // Locate existing user — direct DB query to bypass object cache
            $existing = null;
            if ( ! empty( $core_data['user_email'] ) ) {
                $existing = $this->find_user_by_email( $core_data['user_email'] );
            }
            if ( ! $existing && ! empty( $core_data['user_login'] ) ) {
                $existing = $this->find_user_by_login( $core_data['user_login'] );
            }

            $csv_row_label = 'Row ' . ( $line_num + 2 );

            if ( $existing ) {
                if ( $update_existing === 'skip' ) {
                    $results['skipped']++;
                    $batch_skipped++;
                    $results['skip_log'][] = $csv_row_label . ': user ID ' . $existing->ID . ' (' . $existing->user_email . ') already exists';
                    continue;
                }

                $core_data['ID'] = $existing->ID;
                if ( empty( $core_data['user_pass'] ) ) {
                    unset( $core_data['user_pass'] );
                }

                $result = wp_update_user( $core_data );
                if ( is_wp_error( $result ) ) {
                    $err = $csv_row_label . ': ' . $result->get_error_message();
                    $results['errors'][]  = $err;
                    $batch_errors[]       = $err;
                    continue;
                }
                $user_id = $result;
                $results['updated']++;
                $batch_updated++;

            } else {
                if ( empty( $core_data['user_login'] ) ) {
                    $base = sanitize_user( strstr( $core_data['user_email'], '@', true ), true );
                    $core_data['user_login'] = $this->unique_login( strtolower( $base ?: 'user' ) );
                }

                if ( empty( $core_data['user_pass'] ) ) {
                    $core_data['user_pass'] = wp_generate_password( 18 );
                }

                // Apply role: explicit default_role > CSV role column > subscriber fallback
                if ( $default_role !== '' ) {
                    $core_data['role'] = $default_role;
                } elseif ( empty( $core_data['role'] ) ) {
                    $core_data['role'] = 'subscriber';
                } elseif ( $core_data['role'] === 'administrator' ) {
                    // Never allow admin promotion via CSV
                    $core_data['role'] = 'subscriber';
                }

                if ( ! $send_notifications ) {
                    add_filter( 'wp_send_new_user_notifications', '__return_false' );
                }
                $result = wp_insert_user( $core_data );
                if ( ! $send_notifications ) {
                    remove_filter( 'wp_send_new_user_notifications', '__return_false' );
                }

                if ( is_wp_error( $result ) ) {
                    $err = $csv_row_label . ': ' . $result->get_error_message();
                    $results['errors'][]  = $err;
                    $batch_errors[]       = $err;
                    continue;
                }
                $user_id = $result;
                $results['inserted']++;
                $batch_inserted++;
            }

            foreach ( $meta_data as $key => $value ) {
                update_user_meta( $user_id, $key, $value );
            }
            update_user_meta( $user_id, '_generated_email', $email_was_generated ? '1' : '0' );
        }

        $is_done = ( $offset + self::BATCH_SIZE ) >= count( $rows );

        // Save cumulative progress
        set_transient( self::PROGRESS_KEY . $token, $results, self::TTL );

        if ( $is_done ) {
            // Persist final results and clean up
            set_transient( self::RESULTS_KEY . $token, $results, 600 );
            delete_transient( self::DATA_TRANSIENT . $token );
            delete_transient( self::MAPPING_KEY    . $token );
            delete_transient( self::PROGRESS_KEY   . $token );
        }

        wp_send_json_success( [
            'processed' => count( $batch ),
            'done'      => $is_done,
            'errors'    => $batch_errors,
            'inserted'  => $batch_inserted,
            'updated'   => $batch_updated,
            'skipped'   => $batch_skipped,
        ] );
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Fetch distinct non-internal meta keys already in the database.
     */
    private function get_existing_meta_keys(): array {
        global $wpdb;

        $skip = [
            'session_tokens', 'wp_user_level', 'wp_dashboard_quick_press_last_post_id',
            'dismissed_wp_pointers', 'show_welcome_panel', 'wp_media_library_mode',
        ];

        $keys = $wpdb->get_col( "
            SELECT DISTINCT meta_key
            FROM {$wpdb->usermeta}
            WHERE meta_key NOT LIKE '\_%'
              AND meta_key NOT LIKE 'wp\_%'
              AND meta_key NOT LIKE 'closedpostboxes\_%'
              AND meta_key NOT LIKE 'metaboxhidden\_%'
              AND meta_key NOT LIKE 'edit\_%'
              AND meta_key NOT LIKE 'screen\_%'
            ORDER BY meta_key ASC
            LIMIT 300
        " );

        return array_values( array_diff( (array) $keys, $skip ) );
    }

    /**
     * Core wp_users / wp_insert_user fields the admin can map to.
     */
    private function get_core_fields(): array {
        return [
            'user_email'   => 'Email address',
            'user_login'   => 'Username / login',
            'first_name'   => 'First name',
            'last_name'    => 'Last name',
            'display_name' => 'Display name',
            'user_pass'    => 'Password (plain text — will be hashed)',
            'user_url'     => 'Website URL',
            'description'  => 'Biographical info',
            'role'         => 'User role',
        ];
    }

    /**
     * Try to auto-match a CSV column header to a known field.
     * Returns 'core:key', 'meta:key', 'meta:__new__', or '' (no match → skip).
     */
    private function auto_detect( string $header, array $core_fields, array $existing_keys ): string {
        $norm = strtolower( trim( $header ) );

        // Direct core match
        if ( isset( $core_fields[ $norm ] ) ) {
            return 'core:' . $norm;
        }

        // Common aliases
        $aliases = [
            'email'          => 'core:user_email',
            'e-mail'         => 'core:user_email',
            'username'       => 'core:user_login',
            'login'          => 'core:user_login',
            'password'       => 'core:user_pass',
            'pass'           => 'core:user_pass',
            'firstname'      => 'core:first_name',
            'lastname'       => 'core:last_name',
            'surname'        => 'core:last_name',
            'displayname'    => 'core:display_name',
            'website'        => 'core:user_url',
            'url'            => 'core:user_url',
            'bio'            => 'core:description',
            'about'          => 'core:description',
        ];
        $norm_nospace = str_replace( [ ' ', '-', '_' ], '', $norm );
        if ( isset( $aliases[ $norm ] ) )         return $aliases[ $norm ];
        if ( isset( $aliases[ $norm_nospace ] ) ) return $aliases[ $norm_nospace ];

        // Existing meta match
        if ( in_array( $norm, $existing_keys, true ) ) {
            return 'meta:' . $norm;
        }

        // No match — default to "New meta key" so nothing is silently skipped
        return 'meta:__new__';
    }

    /**
     * Generate a unique user_login from a base string.
     */
    /**
     * Find a user by email using a direct DB query — bypasses WP object cache.
     */
    private function find_user_by_email( string $email ): ?WP_User {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE user_email = %s LIMIT 1",
            $email
        ) );
        return $id ? new WP_User( (int) $id ) : null;
    }

    /**
     * Find a user by login using a direct DB query — bypasses WP object cache.
     */
    private function find_user_by_login( string $login ): ?WP_User {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE user_login = %s LIMIT 1",
            $login
        ) );
        return $id ? new WP_User( (int) $id ) : null;
    }

    private function unique_login( string $base ): string {
        // Strip spaces and any characters WordPress considers invalid in a username
        $base = preg_replace( '/\s+/', '', $base );          // remove all whitespace
        $base = preg_replace( '/[^a-z0-9._\-@]/i', '', $base ); // keep safe chars only
        $base = strtolower( trim( $base, '.-_' ) );           // lowercase, trim edge punctuation
        $base = $base ?: 'user';

        $login   = $base;
        $counter = 1;
        while ( username_exists( $login ) ) {
            $login = $base . $counter;
            $counter++;
        }
        return $login;
    }

    /**
     * Detect the most likely CSV delimiter from the first line.
     */
    private function detect_delimiter( string $line ): string {
        $candidates = [ ',' => 0, ';' => 0, "\t" => 0, '|' => 0 ];
        foreach ( array_keys( $candidates ) as $d ) {
            $candidates[ $d ] = substr_count( $line, $d );
        }
        arsort( $candidates );
        return array_key_first( $candidates );
    }


    // =========================================================================
    // Manage Users page
    // =========================================================================

    public function render_manage_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }

        global $wpdb;

        // ── Filters from GET ─────────────────────────────────────────────────
        $search       = sanitize_text_field( $_GET['s']            ?? '' );
        $role_filter  = sanitize_key(        $_GET['role']         ?? '' );
        $gen_filter   = sanitize_key(        $_GET['gen_email']    ?? '' );
        $paged        = max( 1, absint(      $_GET['paged']        ?? 1 ) );
        $per_page     = 50;
        $offset       = ( $paged - 1 ) * $per_page;

        // ── Build query ───────────────────────────────────────────────────────
        $where   = [ "u.ID != %d" ];
        $params  = [ get_current_user_id() ];

        // Exclude administrators
        $admin_ids = $wpdb->get_col(
            "SELECT user_id FROM {$wpdb->usermeta}
             WHERE meta_key = '{$wpdb->prefix}capabilities'
             AND meta_value LIKE '%administrator%'"
        );
        if ( ! empty( $admin_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $admin_ids ), '%d' ) );
            $where[]  = "u.ID NOT IN ($placeholders)";
            $params   = array_merge( $params, $admin_ids );
        }

        if ( $search !== '' ) {
            $where[]  = "( u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s )";
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ( $gen_filter === '1' || $gen_filter === '0' ) {
            $where[]  = "EXISTS (
                SELECT 1 FROM {$wpdb->usermeta} gm
                WHERE gm.user_id = u.ID
                AND gm.meta_key = '_generated_email'
                AND gm.meta_value = %s
            )";
            $params[] = $gen_filter;
        }

        if ( $role_filter !== '' ) {
            $where[]  = "EXISTS (
                SELECT 1 FROM {$wpdb->usermeta} rm
                WHERE rm.user_id = u.ID
                AND rm.meta_key = '{$wpdb->prefix}capabilities'
                AND rm.meta_value LIKE %s
            )";
            $params[] = '%' . $wpdb->esc_like( $role_filter ) . '%';
        }

        $where_sql = 'WHERE ' . implode( ' AND ', $where );

        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->users} u $where_sql",
            ...$params
        ) );

        $users = $wpdb->get_results( $wpdb->prepare(
            "SELECT u.ID, u.user_login, u.user_email, u.display_name, u.user_registered,
                    ( SELECT meta_value FROM {$wpdb->usermeta}
                      WHERE user_id = u.ID AND meta_key = '{$wpdb->prefix}capabilities'
                      LIMIT 1 ) as capabilities,
                    ( SELECT meta_value FROM {$wpdb->usermeta}
                      WHERE user_id = u.ID AND meta_key = '_generated_email'
                      LIMIT 1 ) as gen_email
             FROM {$wpdb->users} u
             $where_sql
             ORDER BY u.user_registered DESC
             LIMIT %d OFFSET %d",
            ...array_merge( $params, [ $per_page, $offset ] )
        ) );

        $total_pages = max( 1, ceil( $total / $per_page ) );

        // ── All available roles ───────────────────────────────────────────────
        $all_roles = array_keys( wp_roles()->roles );

        // ── Page URL helper ───────────────────────────────────────────────────
        $base_url = admin_url( 'users.php?page=' . self::MENU_SLUG . '-manage' );
        $filter_url = add_query_arg( array_filter( [
            's'         => $search,
            'role'      => $role_filter,
            'gen_email' => $gen_filter,
        ] ), $base_url );

        $nonce = wp_create_nonce( 'kpt_bulk_delete' );
        ?>
        <div class="wrap">
            <h1>Manage Imported Users</h1>
            <p>
                <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ); ?>" class="button">
                    &larr; CSV Importer
                </a>
            </p>

            <?php if ( isset( $_GET['deleted'] ) ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php echo intval( $_GET['deleted'] ); ?> user(s) and their meta deleted.</p>
                </div>
            <?php endif; ?>
            <?php if ( isset( $_GET['role_set'] ) ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p>Role updated for <?php echo intval( $_GET['role_set'] ); ?> user(s).</p>
                </div>
            <?php endif; ?>

            <form method="get" style="margin:1em 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="page" value="<?php echo self::MENU_SLUG . '-manage'; ?>">

                <input type="search"
                       name="s"
                       value="<?php echo esc_attr( $search ); ?>"
                       placeholder="Search name / email / login"
                       style="width:260px">

                <select name="role">
                    <option value="">— All roles —</option>
                    <?php foreach ( $all_roles as $r ) : ?>
                        <option value="<?php echo esc_attr( $r ); ?>"
                            <?php selected( $role_filter, $r ); ?>>
                            <?php echo esc_html( ucfirst( $r ) ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="gen_email">
                    <option value="">— All emails —</option>
                    <option value="1" <?php selected( $gen_filter, '1' ); ?>>Generated email only</option>
                    <option value="0" <?php selected( $gen_filter, '0' ); ?>>Real email only</option>
                </select>

                <button type="submit" class="button">Filter</button>
                <a href="<?php echo esc_url( $base_url ); ?>" class="button">Reset</a>
            </form>

            <p style="color:#555">
                Showing <?php echo count( $users ); ?> of <?php echo $total; ?> users
                (administrators and your own account excluded).
            </p>

            <form id="kpt-manage-form">
                <div style="margin-bottom:.6em;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <button type="button" id="kpt-delete-btn" class="button button-link-delete"
                            style="color:#c62828;border-color:#c62828"
                            disabled>
                        Delete selected + their meta
                    </button>
                    <span style="color:#ccc;margin:0 2px">|</span>
                    <select id="kpt-role-select" disabled style="height:30px">
                        <option value="">— Change role to… —</option>
                        <?php foreach ( wp_roles()->roles as $slug => $info ) : ?>
                            <?php if ( in_array( $slug, [ 'administrator', 'super admin' ], true ) ) continue; ?>
                            <option value="<?php echo esc_attr( $slug ); ?>">
                                <?php echo esc_html( $info['name'] ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" id="kpt-role-btn" class="button" disabled>
                        Apply role
                    </button>
                    <span id="kpt-sel-count" style="color:#888;font-size:13px"></span>
                </div>

                <table class="widefat striped" style="font-size:13px">
                    <thead>
                        <tr>
                            <td style="width:30px">
                                <input type="checkbox" id="kpt-check-all" title="Select all on this page">
                            </td>
                            <th>Display name</th>
                            <th>Email</th>
                            <th>Login</th>
                            <th>Role(s)</th>
                            <th>Generated email</th>
                            <th>Registered</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ( empty( $users ) ) : ?>
                        <tr><td colspan="7" style="text-align:center;color:#888;padding:2em">No users found.</td></tr>
                    <?php else : ?>
                        <?php foreach ( $users as $u ) :
                            $caps  = maybe_unserialize( $u->capabilities );
                            $roles = is_array( $caps ) ? implode( ', ', array_keys( $caps ) ) : '—';
                            $is_gen = ( $u->gen_email === '1' );
                        ?>
                        <tr>
                            <td>
                                <input type="checkbox" class="kpt-cb" value="<?php echo intval( $u->ID ); ?>">
                            </td>
                            <td><?php echo esc_html( $u->display_name ); ?></td>
                            <td>
                                <?php echo esc_html( $u->user_email ); ?>
                                <?php if ( $is_gen ) : ?>
                                    <span style="font-size:11px;background:#FFF3CD;color:#856404;padding:1px 5px;border-radius:3px;margin-left:4px">generated</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html( $u->user_login ); ?></td>
                            <td><?php echo esc_html( $roles ); ?></td>
                            <td><?php echo $is_gen ? '✓' : ''; ?></td>
                            <td><?php echo esc_html( date( 'Y-m-d', strtotime( $u->user_registered ) ) ); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </form>

            <?php if ( $total_pages > 1 ) : ?>
            <div style="margin-top:1em">
                <?php for ( $p = 1; $p <= $total_pages; $p++ ) : ?>
                    <?php if ( $p === $paged ) : ?>
                        <strong style="margin:0 3px"><?php echo $p; ?></strong>
                    <?php else : ?>
                        <a href="<?php echo esc_url( add_query_arg( 'paged', $p, $filter_url ) ); ?>"
                           style="margin:0 3px"><?php echo $p; ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
            </div>
            <?php endif; ?>
        </div>

        <script>
        (function() {
            var checkAll = document.getElementById('kpt-check-all');
            var delBtn   = document.getElementById('kpt-delete-btn');
            var selCount = document.getElementById('kpt-sel-count');
            var ajaxurl  = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            var nonce    = <?php echo wp_json_encode( $nonce ); ?>;
            var manageUrl = <?php echo wp_json_encode( $base_url ); ?>;
            var roleSelect = document.getElementById('kpt-role-select');
            var roleBtn    = document.getElementById('kpt-role-btn');

            function getSelected() {
                return Array.from( document.querySelectorAll('.kpt-cb:checked') )
                            .map( function(cb) { return parseInt( cb.value, 10 ); } );
            }

            function updateUI() {
                var n = getSelected().length;
                delBtn.disabled    = ( n === 0 );
                roleSelect.disabled = ( n === 0 );
                roleBtn.disabled   = ( n === 0 );
                selCount.textContent = n > 0 ? n + ' selected' : '';
            }

            checkAll.addEventListener( 'change', function() {
                document.querySelectorAll('.kpt-cb').forEach( function(cb) {
                    cb.checked = checkAll.checked;
                });
                updateUI();
            });

            document.querySelectorAll('.kpt-cb').forEach( function(cb) {
                cb.addEventListener( 'change', updateUI );
            });

            delBtn.addEventListener( 'click', function() {
                var ids = getSelected();
                if ( ids.length === 0 ) return;
                if ( ! confirm( 'Permanently delete ' + ids.length + ' user(s) and ALL their meta? This cannot be undone.' ) ) return;

                delBtn.disabled = true;
                delBtn.textContent = 'Deleting…';

                var fd = new FormData();
                fd.append( 'action', 'kpt_bulk_delete' );
                fd.append( 'nonce',  nonce );
                ids.forEach( function(id) { fd.append( 'ids[]', id ); } );

                fetch( ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' } )
                    .then( function(r) { return r.json(); } )
                    .then( function(data) {
                        if ( data.success ) {
                            window.location = manageUrl + '&deleted=' + data.data.deleted;
                        } else {
                            alert( 'Error: ' + ( data.data || 'unknown' ) );
                            delBtn.disabled = false;
                            delBtn.textContent = 'Delete selected + their meta';
                        }
                    })
                    .catch( function(e) {
                        alert( 'Network error: ' + e.message );
                        delBtn.disabled = false;
                        delBtn.textContent = 'Delete selected + their meta';
                    });
            });

            roleBtn.addEventListener( 'click', function() {
                var ids  = getSelected();
                var role = roleSelect.value;
                if ( ids.length === 0 || role === '' ) return;
                if ( ! confirm( 'Set ' + ids.length + ' user(s) to role "' + role + '"?' ) ) return;

                roleBtn.disabled = true;
                roleBtn.textContent = 'Applying…';

                var fd = new FormData();
                fd.append( 'action', 'kpt_bulk_delete' );
                fd.append( 'nonce',  nonce );
                fd.append( 'bulk_action', 'set_role' );
                fd.append( 'role', role );
                ids.forEach( function(id) { fd.append( 'ids[]', id ); } );

                fetch( ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' } )
                    .then( function(r) { return r.json(); } )
                    .then( function(data) {
                        if ( data.success ) {
                            window.location = manageUrl + '&role_set=' + data.data.updated;
                        } else {
                            alert( 'Error: ' + ( data.data || 'unknown' ) );
                            roleBtn.disabled = false;
                            roleBtn.textContent = 'Apply role';
                        }
                    })
                    .catch( function(e) {
                        alert( 'Network error: ' + e.message );
                        roleBtn.disabled = false;
                        roleBtn.textContent = 'Apply role';
                    });
            });
        })();
        </script>
        <?php
    }

    // -------------------------------------------------------------------------
    // AJAX: bulk delete users + meta
    // -------------------------------------------------------------------------

    public function handle_bulk_delete(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Insufficient permissions.' );
        }

        if ( ! wp_verify_nonce( sanitize_text_field( $_POST['nonce'] ?? '' ), 'kpt_bulk_delete' ) ) {
            wp_send_json_error( 'Invalid nonce.' );
        }

        global $wpdb;

        $raw_ids      = $_POST['ids'] ?? [];
        $bulk_action  = sanitize_key( $_POST['bulk_action'] ?? 'delete' );
        $current_id   = get_current_user_id();

        // Sanitise and exclude current user + admins
        $admin_ids = $wpdb->get_col(
            "SELECT user_id FROM {$wpdb->usermeta}
             WHERE meta_key = '{$wpdb->prefix}capabilities'
             AND meta_value LIKE '%administrator%'"
        );

        $safe_ids = [];
        foreach ( $raw_ids as $id ) {
            $id = absint( $id );
            if ( $id > 0 && $id !== $current_id && ! in_array( $id, $admin_ids, true ) ) {
                $safe_ids[] = $id;
            }
        }

        if ( empty( $safe_ids ) ) {
            wp_send_json_error( 'No valid user IDs.' );
        }

        // ── Set role ──────────────────────────────────────────────────────────
        if ( $bulk_action === 'set_role' ) {
            $role = sanitize_key( $_POST['role'] ?? '' );
            if ( $role === '' || $role === 'administrator' || ! isset( wp_roles()->roles[ $role ] ) ) {
                wp_send_json_error( 'Invalid role.' );
            }
            $updated = 0;
            foreach ( $safe_ids as $uid ) {
                $user = new WP_User( $uid );
                $user->set_role( $role );
                $updated++;
            }
            wp_send_json_success( [ 'updated' => $updated ] );
        }

        // ── Delete ─────────────────────────────────────────────────────────────
        // Use wp_delete_user() so WP fires proper hooks, cleans internal caches,
        // and removes the user from wp-admin listings correctly.
        // Then do a direct meta sweep to catch any orphaned rows wp_delete_user() misses.
        $deleted = 0;
        foreach ( $safe_ids as $uid ) {
            if ( wp_delete_user( $uid ) ) {
                $deleted++;
            }
        }

        // Sweep any remaining orphaned meta rows (wp_delete_user doesn't always clean these)
        if ( ! empty( $safe_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $safe_ids ), '%d' ) );
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta} WHERE user_id IN ($placeholders)",
                ...$safe_ids
            ) );
        }

        wp_send_json_success( [ 'deleted' => $deleted ] );
    }

    private function expired_notice(): void {
        echo '<div class="notice notice-error"><p>Session expired or token invalid. '
           . '<a href="' . esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ) . '">Start over</a>.</p></div>';
    }
}

new KPT_CSV_User_Importer();
