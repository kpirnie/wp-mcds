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
        add_action( 'wp_ajax_kpt_photo_import_batch',  [ $this, 'handle_photo_batch' ] );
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
        add_users_page(
            'UM Photo Diagnostics',
            'UM Photo Diagnostics',
            'manage_options',
            self::MENU_SLUG . '-diag',
            [ $this, 'render_diag_page' ]
        );
        add_users_page(
            'Import Profile Photos',
            'Import Profile Photos',
            'manage_options',
            self::MENU_SLUG . '-photos',
            [ $this, 'render_photos_page' ]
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

    // =========================================================================
    // Import Profile Photos page
    // =========================================================================

    public function render_photos_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }

        global $wpdb;

        // All non-internal meta keys that have values — candidate URL fields
        $meta_keys = $wpdb->get_col(
            "SELECT DISTINCT meta_key
             FROM {$wpdb->usermeta}
             WHERE meta_key NOT LIKE '\_%'
               AND meta_key NOT LIKE 'wp\_%'
               AND meta_key NOT LIKE 'closedpostboxes\_%'
               AND meta_key NOT LIKE 'metaboxhidden\_%'
               AND meta_key NOT LIKE 'edit\_%'
               AND meta_key NOT LIKE 'screen\_%'
               AND meta_key != 'profile_photo'
               AND meta_key != 'cover_photo'
               AND meta_value != ''
             ORDER BY meta_key ASC
             LIMIT 300"
        );

        // Already have profile_photo count
        $already_done = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT user_id)
             FROM {$wpdb->usermeta}
             WHERE meta_key = 'profile_photo'
             AND meta_value != ''"
        );

        $nonce = wp_create_nonce( 'kpt_photo_import' );
        ?>
        <div class="wrap">
            <h1>Import Profile Photos</h1>
            <p>
                <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG . '-manage' ) ); ?>" class="button">
                    &larr; Manage Users
                </a>
            </p>

            <table class="form-table" role="presentation" style="max-width:600px">
                <tr>
                    <th scope="row"><label for="kpt-source-key">Source meta key</label></th>
                    <td>
                        <select id="kpt-source-key" style="min-width:260px">
                            <option value="">— Select a meta key —</option>
                            <?php foreach ( $meta_keys as $mk ) : ?>
                                <option value="<?php echo esc_attr( $mk ); ?>"
                                    <?php selected( $mk, 'member_image' ); ?>>
                                    <?php echo esc_html( $mk ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">The user meta key whose value contains the image URL to fetch.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Override</th>
                    <td>
                        <label>
                            <input type="checkbox" id="kpt-photo-override">
                            Overwrite existing <code>profile_photo</code> values
                        </label>
                    </td>
                </tr>
            </table>

            <div id="kpt-photo-stats" style="margin:1.5em 0;display:none">
                <table class="widefat" style="max-width:420px">
                    <tbody>
                        <tr><th>Users with a value in selected key</th><td id="kpt-stat-total">—</td></tr>
                        <tr><th>Already have <code>profile_photo</code> set</th><td><?php echo $already_done; ?></td></tr>
                        <tr><th>Pending</th><td id="kpt-stat-pending"><strong>—</strong></td></tr>
                    </tbody>
                </table>
            </div>

            <div id="kpt-photo-actions" style="display:none;margin-bottom:1.5em">
                <button id="kpt-photo-start" class="button button-primary" disabled>
                    Start Photo Import (pending only)
                </button>
                &nbsp;
                <button id="kpt-photo-start-all" class="button" disabled>
                    Import all (ignore skip logic)
                </button>
            </div>

            <div id="kpt-no-key-msg" style="display:none">
                <p class="notice notice-warning inline" style="padding:.6em 1em">
                    No users have a value for the selected meta key.
                </p>
            </div>

            <div id="kpt-photo-ui" style="display:none;max-width:600px;margin-top:1.5em">
                <div style="background:#e0e0e0;border-radius:4px;height:28px;overflow:hidden">
                    <div id="kpt-photo-bar"
                         style="background:#2271b1;height:100%;width:0%;transition:width .3s ease;border-radius:4px"></div>
                </div>
                <p id="kpt-photo-status" style="margin:.6em 0 0;color:#555">Starting&hellip;</p>
                <div id="kpt-photo-errors" style="display:none;margin-top:1em">
                    <strong>Errors / skips:</strong>
                    <ul class="ul-disc" id="kpt-photo-err-list"
                        style="max-height:300px;overflow-y:auto;margin:.4em 0 0 1.5em;font-size:12px"></ul>
                </div>
            </div>

            <div id="kpt-photo-done" style="display:none;margin-top:1.5em">
                <div class="notice notice-success inline" style="padding:.6em 1em">
                    <p id="kpt-photo-summary"></p>
                </div>
                <p style="margin-top:.8em">
                    <button id="kpt-photo-again" class="button">Run again with same settings</button>
                </p>
            </div>
        </div>

        <script>
        (function() {
            var ajaxurl    = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            var nonce      = <?php echo wp_json_encode( $nonce ); ?>;
            var alreadyDone = <?php echo intval( $already_done ); ?>;
            var batchSz    = 10;
            var offset = 0, done = 0, total = 0;
            var cOk = 0, cSkip = 0, cErr = 0;

            var sourceKey  = document.getElementById('kpt-source-key');
            var override   = document.getElementById('kpt-photo-override');
            var statsDiv   = document.getElementById('kpt-photo-stats');
            var actionsDiv = document.getElementById('kpt-photo-actions');
            var noKeyMsg   = document.getElementById('kpt-no-key-msg');
            var statTotal  = document.getElementById('kpt-stat-total');
            var statPend   = document.getElementById('kpt-stat-pending');
            var startBtn   = document.getElementById('kpt-photo-start');
            var startAllBtn = document.getElementById('kpt-photo-start-all');
            var bar        = document.getElementById('kpt-photo-bar');
            var status     = document.getElementById('kpt-photo-status');
            var ui         = document.getElementById('kpt-photo-ui');
            var errWrap    = document.getElementById('kpt-photo-errors');
            var errList    = document.getElementById('kpt-photo-err-list');
            var doneDiv    = document.getElementById('kpt-photo-done');
            var summary    = document.getElementById('kpt-photo-summary');
            var againBtn   = document.getElementById('kpt-photo-again');

            function pct(n,t){ return t > 0 ? Math.round(n/t*100) : 0; }

            function addErrors(items) {
                if (!items || !items.length) return;
                errWrap.style.display = 'block';
                items.forEach(function(e) {
                    var li = document.createElement('li');
                    li.textContent = e;
                    errList.appendChild(li);
                });
            }

            // When source key changes, fetch count via AJAX and update stats
            sourceKey.addEventListener('change', function() {
                var key = sourceKey.value;
                statsDiv.style.display   = 'none';
                actionsDiv.style.display = 'none';
                noKeyMsg.style.display   = 'none';
                doneDiv.style.display    = 'none';
                ui.style.display         = 'none';

                if (!key) return;

                var fd = new FormData();
                fd.append('action',     'kpt_photo_import_batch');
                fd.append('nonce',      nonce);
                fd.append('source_key', key);
                fd.append('count_only', '1');

                fetch(ajaxurl, {method:'POST', body:fd, credentials:'same-origin'})
                    .then(function(r){ return r.json(); })
                    .then(function(data) {
                        if (!data.success) return;
                        total = data.data.total;
                        var pending = Math.max(0, total - alreadyDone);

                        if (total === 0) {
                            noKeyMsg.style.display = 'block';
                            return;
                        }

                        statTotal.textContent = total;
                        statPend.innerHTML    = '<strong>' + pending + '</strong>';
                        statsDiv.style.display   = 'block';
                        actionsDiv.style.display = 'block';

                        startBtn.disabled    = (pending === 0);
                        startAllBtn.disabled = (total === 0);
                        startBtn.textContent = 'Start Photo Import (' + pending + ' pending)';
                        startAllBtn.textContent = 'Import all (' + total + ', ignore skip logic)';
                    });
            });

            function runBatch(overrideAll) {
                var fd = new FormData();
                fd.append('action',     'kpt_photo_import_batch');
                fd.append('nonce',      nonce);
                fd.append('source_key', sourceKey.value);
                fd.append('offset',     offset);
                fd.append('batch',      batchSz);
                fd.append('override',   overrideAll ? '1' : (override.checked ? '1' : '0'));

                fetch(ajaxurl, {method:'POST', body:fd, credentials:'same-origin'})
                    .then(function(r){ return r.json(); })
                    .then(function(data) {
                        if (!data.success) {
                            status.textContent = 'Error: ' + (data.data || 'unknown');
                            status.style.color = '#c62828';
                            return;
                        }
                        done   += data.data.processed;
                        cOk    += data.data.imported  || 0;
                        cSkip  += data.data.skipped   || 0;
                        cErr   += data.data.errors ? data.data.errors.length : 0;
                        offset += batchSz;
                        addErrors(data.data.errors);

                        var p = pct(done, total);
                        bar.style.width    = p + '%';
                        status.textContent = done + ' of ' + total + ' processed (' + p + '%) — '
                            + 'imported: ' + cOk + ', skipped: ' + cSkip + ', errors: ' + cErr;

                        if (data.data.done) {
                            bar.style.width      = '100%';
                            bar.style.background  = '#46b450';
                            doneDiv.style.display = 'block';
                            summary.textContent   = 'Done. Imported: ' + cOk
                                + ', skipped: ' + cSkip + ', errors: ' + cErr + '.';
                            startBtn.disabled    = false;
                            startAllBtn.disabled = false;
                        } else {
                            runBatch(overrideAll);
                        }
                    })
                    .catch(function(e) {
                        status.textContent = 'Network error — ' + e.message + '. Retrying in 3s…';
                        status.style.color = '#c62828';
                        setTimeout(function(){ runBatch(overrideAll); }, 3000);
                    });
            }

            function startImport(overrideAll) {
                if (!sourceKey.value) { alert('Please select a source meta key first.'); return; }
                offset = 0; done = 0; cOk = 0; cSkip = 0; cErr = 0;
                ui.style.display      = 'block';
                doneDiv.style.display = 'none';
                bar.style.width       = '0%';
                bar.style.background  = '#2271b1';
                errList.innerHTML     = '';
                errWrap.style.display = 'none';
                startBtn.disabled     = true;
                startAllBtn.disabled  = true;
                runBatch(overrideAll);
            }

            startBtn.addEventListener('click',    function(){ startImport(false); });
            startAllBtn.addEventListener('click',  function(){ startImport(true);  });
            againBtn.addEventListener('click', function() {
                doneDiv.style.display = 'none';
                startImport( document.getElementById('kpt-photo-override').checked );
            });

            // Pre-select member_image if it exists in the dropdown
            if (sourceKey.querySelector('option[value="member_image"]')) {
                sourceKey.value = 'member_image';
                sourceKey.dispatchEvent(new Event('change'));
            }
        })();
        </script>
        <?php
    }

    // -------------------------------------------------------------------------
    // AJAX: process one photo import batch
    // -------------------------------------------------------------------------

    public function handle_photo_batch(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Insufficient permissions.' );
        }
        if ( ! wp_verify_nonce( sanitize_text_field( $_POST['nonce'] ?? '' ), 'kpt_photo_import' ) ) {
            wp_send_json_error( 'Invalid nonce.' );
        }

        global $wpdb;

        $source_key  = sanitize_key( $_POST['source_key'] ?? 'member_image' );
        $count_only  = ( ( $_POST['count_only'] ?? '0' ) === '1' );
        $offset      = absint( $_POST['offset'] ?? 0 );
        $batch_size  = min( absint( $_POST['batch'] ?? 10 ), 20 );
        $override    = ( ( $_POST['override'] ?? '0' ) === '1' );

        if ( $source_key === '' ) {
            wp_send_json_error( 'No source meta key provided.' );
        }

        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_id)
             FROM {$wpdb->usermeta}
             WHERE meta_key = %s
             AND meta_value != ''",
            $source_key
        ) );

        // Count-only request from the key selector dropdown
        if ( $count_only ) {
            wp_send_json_success( [ 'total' => $total ] );
        }

        // Get users with source_key URL
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT um.user_id, um.meta_value AS img_url
             FROM {$wpdb->usermeta} um
             WHERE um.meta_key = %s
             AND um.meta_value != ''
             ORDER BY um.user_id ASC
             LIMIT %d OFFSET %d",
            $source_key, $batch_size, $offset
        ) );

        $imported = 0;
        $skipped  = 0;
        $errors   = [];

        // Ensure image editor classes are available in AJAX context
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-includes/class-wp-image-editor.php';
        require_once ABSPATH . 'wp-includes/class-wp-image-editor-gd.php';
        require_once ABSPATH . 'wp-includes/class-wp-image-editor-imagick.php';

        // Use wp_upload_dir() for correct path regardless of any UPLOADS constant overrides
        $upload_info = wp_upload_dir();
        $um_base     = trailingslashit( $upload_info['basedir'] ) . 'ultimatemember';

        $thumb_sizes = $this->get_um_photo_sizes();

        foreach ( $rows as $row ) {
            $user_id = (int) $row->user_id;
            $url     = trim( $row->img_url );

            if ( $url === '' ) {
                $skipped++;
                continue;
            }

            // Skip if already has profile_photo and not overriding
            if ( ! $override ) {
                $existing = get_user_meta( $user_id, 'profile_photo', true );
                if ( $existing !== '' && $existing !== false ) {
                    $skipped++;
                    continue;
                }
            }

            // Fetch image
            $response = wp_remote_get( $url, [
                'timeout'   => 15,
                'sslverify' => false,
            ] );

            if ( is_wp_error( $response ) ) {
                $errors[] = "User {$user_id}: " . $response->get_error_message();
                continue;
            }

            $code = wp_remote_retrieve_response_code( $response );
            if ( $code !== 200 ) {
                $errors[] = "User {$user_id}: HTTP {$code} fetching " . esc_url( $url );
                continue;
            }

            $body = wp_remote_retrieve_body( $response );
            if ( empty( $body ) ) {
                $errors[] = "User {$user_id}: empty response body";
                continue;
            }

            // Determine extension — preserve original (e.g. keep .jpeg as .jpeg, not .jpg)
            // UM names thumbnails with the same extension as the original
            $ct       = wp_remote_retrieve_header( $response, 'content-type' );
            $path_ext = strtolower( pathinfo( parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
            $ext      = '';
            if      ( str_contains( $ct, 'jpeg' ) ) { $ext = 'jpeg'; }
            elseif  ( str_contains( $ct, 'jpg' ) )  { $ext = 'jpg'; }
            elseif  ( str_contains( $ct, 'png' ) )  { $ext = 'png'; }
            elseif  ( str_contains( $ct, 'gif' ) )  { $ext = 'gif'; }
            elseif  ( str_contains( $ct, 'webp' ) ) { $ext = 'webp'; }
            elseif  ( in_array( $path_ext, [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ], true ) ) {
                $ext = $path_ext; // preserve exact extension from URL
            } else {
                $ext = 'jpg';
            }

            // Build user directory using WordPress upload dir — no UM dependency
            $user_dir = trailingslashit( $um_base ) . $user_id;

            if ( ! is_dir( $user_dir ) ) {
                $created = wp_mkdir_p( $user_dir );
                if ( ! $created ) {
                    $errors[] = "User {$user_id}: could not create directory {$user_dir} — check permissions on " . dirname( $user_dir );
                    continue;
                }
            }

            $filename = 'profile_photo.' . $ext;
            $dest     = trailingslashit( $user_dir ) . $filename;

            // Write original file
            $written = file_put_contents( $dest, $body );
            if ( $written === false ) {
                $errors[] = "User {$user_id}: could not write to {$dest}";
                continue;
            }

            // Generate UM thumbnail sizes
            // Each thumbnail uses the SAME extension as the original (UM convention)
            // Get source dimensions once so we can decide crop vs scale per size
            $size_check = wp_get_image_editor( $dest );
            $src_w = 0;
            $src_h = 0;
            if ( ! is_wp_error( $size_check ) ) {
                $dims  = $size_check->get_size();
                $src_w = $dims['width']  ?? 0;
                $src_h = $dims['height'] ?? 0;
            }

            foreach ( $thumb_sizes as $size ) {
                $editor = wp_get_image_editor( $dest );
                if ( is_wp_error( $editor ) ) {
                    continue; // skip silently — original is still saved
                }

                // If source is smaller than target in either dimension, scale to fit
                // instead of crop-resize (which requires source >= target)
                $crop   = ( $src_w >= $size && $src_h >= $size );
                $resized = $editor->resize( $size, $size, $crop );
                if ( is_wp_error( $resized ) ) {
                    continue; // skip this thumb size silently
                }

                $thumb_name = 'profile_photo-' . $size . 'x' . $size . '.' . $ext;
                $editor->save( trailingslashit( $user_dir ) . $thumb_name );
            }

            // Set meta — delete first to avoid duplicate rows, then insert clean
            delete_user_meta( $user_id, 'profile_photo' );
            add_user_meta( $user_id, 'profile_photo', $filename, true );
            update_user_meta( $user_id, 'synced_profile_photo', $filename );
            $wpdb->replace(
                $wpdb->prefix . 'um_metadata',
                [ 'user_id' => $user_id, 'meta_key' => 'profile_photo', 'meta_value' => $filename ],
                [ '%d', '%s', '%s' ]
            );

            // Force UM to reload this user's data on next request
            wp_cache_delete( $user_id, 'user_meta' );
            wp_cache_delete( $user_id, 'users' );
            clean_user_cache( $user_id );

            // If UM is loaded, update its internal user cache directly
            if ( function_exists( 'um_fetch_user' ) ) {
                um_fetch_user( $user_id );
            }

            $imported++;
        }

        $is_done = ( $offset + $batch_size ) >= $total;

        wp_send_json_success( [
            'processed' => count( $rows ),
            'imported'  => $imported,
            'skipped'   => $skipped,
            'errors'    => $errors,
            'done'      => $is_done,
        ] );
    }

    /**
     * Return the thumbnail pixel sizes UM generates for profile photos.
     * Tries to read from UM settings if available, falls back to defaults.
     *
     * @return int[]
     */
    private function get_um_photo_sizes(): array {
        $defaults = [ 40, 80, 190 ];

        if ( function_exists( 'UM' ) ) {
            try {
                $sizes = UM()->options()->get( 'photo_thumb_sizes' );
                if ( is_array( $sizes ) && ! empty( $sizes ) ) {
                    return array_map( 'intval', $sizes );
                }
            } catch ( \Throwable $e ) {
                // UM not fully initialised — use defaults
            }
        }

        return $defaults;
    }

    // =========================================================================
    // UM Photo Diagnostics page
    // =========================================================================

    public function render_diag_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions.' );
        }

        global $wpdb;

        $user_id = absint( $_GET['diag_user'] ?? 0 );
        ?>
        <div class="wrap">
            <h1>UM Photo Diagnostics</h1>
            <p>
                <a href="<?php echo esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG . '-photos' ) ); ?>" class="button">
                    &larr; Photo Importer
                </a>
            </p>

            <form method="get" style="margin:1.5em 0">
                <input type="hidden" name="page" value="<?php echo self::MENU_SLUG . '-diag'; ?>">
                <label><strong>User ID:</strong>
                    <input type="number" name="diag_user" value="<?php echo $user_id; ?>" style="width:100px;margin:0 8px">
                </label>
                <button type="submit" class="button">Run Diagnostics</button>
            </form>

            <?php if ( $user_id > 0 ) { ?>
<?php
                $user = get_user_by( 'ID', $user_id );
                if ( ! $user ) {
                    echo '<div class="notice notice-error"><p>User ID ' . $user_id . ' not found.</p></div>';
                } else {

                // ── 1. Raw meta values ────────────────────────────────────────
                $profile_photo_meta = get_user_meta( $user_id, 'profile_photo', true );
                $account_status     = get_user_meta( $user_id, 'account_status', true );
                $generated_email    = get_user_meta( $user_id, '_generated_email', true );

                // ── 2. UM upload paths ────────────────────────────────────────
                $upload_info     = wp_upload_dir();
                $um_base_dir     = trailingslashit( $upload_info['basedir'] ) . 'ultimatemember/';
                $um_base_url     = trailingslashit( $upload_info['baseurl'] ) . 'ultimatemember/';
                $user_dir        = $um_base_dir . $user_id . '/';

                // UM's own base dir if available
                $um_computed_dir = 'UM() not available';
                if ( function_exists( 'UM' ) && isset( UM()->uploader()->upload_basedir ) ) {
                    $um_computed_dir = UM()->uploader()->upload_basedir;
                }

                // ── 3. File checks ────────────────────────────────────────────
                $dir_exists   = is_dir( $user_dir );
                $files_found  = [];
                if ( $dir_exists ) {
                    $files_found = array_values( array_diff( scandir( $user_dir ), [ '.', '..' ] ) );
                }

                // ── 4. Check each expected file ───────────────────────────────
                $ext = $profile_photo_meta ? pathinfo( $profile_photo_meta, PATHINFO_EXTENSION ) : '?';
                $expected_files = [
                    "profile_photo.{$ext}",
                    "profile_photo-40x40.{$ext}",
                    "profile_photo-80x80.{$ext}",
                    "profile_photo-190x190.{$ext}",
                ];

                // ── 5. UM avatar URI if UM is available ───────────────────────
                $um_avatar_uri = 'UM() not available';
                if ( function_exists( 'um_fetch_user' ) && function_exists( 'um_get_avatar_uri' ) && function_exists( 'um_profile' ) ) {
                    if ( function_exists( 'UM' ) && ! did_action( 'um_init' ) ) {
                        do_action( 'um_init' );
                    }
                    um_fetch_user( $user_id );
                    $um_avatar_uri = um_get_avatar_uri( um_profile( 'profile_photo' ), 96 );
                    if ( empty( $um_avatar_uri ) ) {
                        $um_avatar_uri = '<em style="color:#c62828">EMPTY — UM returned no URI</em>';
                    }
                }

                // ── 6. WP get_avatar ─────────────────────────────────────────
                $wp_avatar = get_avatar( $user_id, 96 );

                ?>
                <h2 style="margin-top:0">User <?php echo $user_id; ?> — <?php echo esc_html( $user->display_name ); ?></h2>

                <h3>1. User meta</h3>
                <table class="widefat" style="max-width:700px;margin-bottom:1.5em">
                    <tbody>
                        <tr><th>profile_photo</th><td><code><?php echo esc_html( $profile_photo_meta ?: '(empty)' ); ?></code></td></tr>
                        <tr><th>account_status</th><td><code><?php echo esc_html( $account_status ?: '(empty)' ); ?></code></td></tr>
                        <tr><th>_generated_email</th><td><code><?php echo esc_html( $generated_email !== '' ? $generated_email : '(empty)' ); ?></code></td></tr>
                    </tbody>
                </table>

                <h3>2. Upload paths</h3>
                <table class="widefat" style="max-width:700px;margin-bottom:1.5em">
                    <tbody>
                        <tr><th>wp_upload_dir basedir</th><td><code><?php echo esc_html( $upload_info['basedir'] ); ?></code></td></tr>
                        <tr><th>UM base dir (wp_upload_dir)</th><td><code><?php echo esc_html( $um_base_dir ); ?></code></td></tr>
                        <tr><th>UM base dir (UM internal)</th><td><code><?php echo esc_html( $um_computed_dir ); ?></code></td></tr>
                        <tr><th style="<?php echo $um_base_dir !== $um_computed_dir ? 'background:#fff3cd' : ''; ?>">
                            Paths match?</th>
                            <td><?php echo ( $um_base_dir === $um_computed_dir ) ? '✓ Yes' : '<strong style="color:#c62828">NO — MISMATCH!</strong>'; ?></td></tr>
                        <tr><th>User directory</th><td><code><?php echo esc_html( $user_dir ); ?></code></td></tr>
                        <tr><th>Directory exists?</th><td><?php echo $dir_exists ? '✓ Yes' : '<strong style="color:#c62828">NO</strong>'; ?></td></tr>
                    </tbody>
                </table>

                <h3>3. Files on disk</h3>
                <table class="widefat" style="max-width:700px;margin-bottom:1.5em">
                    <thead><tr><th>Filename</th><th>Expected?</th><th>Exists?</th><th>Size</th></tr></thead>
                    <tbody>
                    <?php if ( empty( $files_found ) ) : ?>
                        <tr><td colspan="4" style="color:#888"><em>No files found in directory</em></td></tr>
                    <?php else :
                        foreach ( $files_found as $f ) :
                            $full_path = $user_dir . $f;
                            $is_expected = in_array( $f, $expected_files, true );
                            $fsize = file_exists( $full_path ) ? filesize( $full_path ) : 0;
                        ?>
                        <tr>
                            <td><code><?php echo esc_html( $f ); ?></code></td>
                            <td><?php echo $is_expected ? '✓' : '—'; ?></td>
                            <td>✓</td>
                            <td><?php echo number_format( $fsize ); ?> bytes</td>
                        </tr>
                        <?php endforeach; endif; ?>

                    <?php foreach ( $expected_files as $ef ) :
                        if ( ! in_array( $ef, $files_found, true ) ) : ?>
                        <tr style="background:#fff3cd">
                            <td><code><?php echo esc_html( $ef ); ?></code></td>
                            <td>✓ (expected)</td>
                            <td style="color:#c62828"><strong>MISSING</strong></td>
                            <td>—</td>
                        </tr>
                        <?php endif; endforeach; ?>
                    </tbody>
                </table>

                <h3>4. UM avatar URI (size 96)</h3>
                <table class="widefat" style="max-width:700px;margin-bottom:1.5em">
                    <tbody>
                        <tr><th>um_profile('profile_photo')</th><td><code><?php
                            if ( function_exists( 'um_fetch_user' ) ) {
                                um_fetch_user( $user_id );
                                echo esc_html( um_profile( 'profile_photo' ) ?: '(empty)' );
                            } else {
                                echo 'UM functions not available';
                            }
                        ?></code></td></tr>
                        <tr><th>um_get_avatar_uri result</th><td><?php echo wp_kses_post( $um_avatar_uri ); ?></td></tr>
                    </tbody>
                </table>

                <h3>5. Rendered avatar</h3>
                <p><?php echo $wp_avatar; ?></p>
                <p style="font-size:12px;color:#888">If this shows the default grey avatar, UM is not finding the photo. If it shows the actual photo, the issue is elsewhere.</p>

            <?php } ?>
            <?php } ?>
        </div>
        <?php
    }

    private function expired_notice(): void {
        echo '<div class="notice notice-error"><p>Session expired or token invalid. '
           . '<a href="' . esc_url( admin_url( 'users.php?page=' . self::MENU_SLUG ) ) . '">Start over</a>.</p></div>';
    }
}

new KPT_CSV_User_Importer();