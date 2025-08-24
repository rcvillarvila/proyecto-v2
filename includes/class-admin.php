<?php
/**
 * Clase para el panel de administración - CORREGIDA
 * Archivo: includes/class-admin.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_Admin {
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'init_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('wp_ajax_wpgss_test_sync', array($this, 'test_sync'));
        add_action('wp_ajax_wpgss_force_sync', array($this, 'force_sync')); // ✅ AGREGADO
        add_action('wp_ajax_wpgss_upload_credentials', array($this, 'upload_credentials'));
    }
    
    public function add_admin_menu() {
        add_menu_page(
            __('Google Sheets Sync', 'wp-google-sheets-sync'),
            __('Sheets Sync', 'wp-google-sheets-sync'),
            'manage_options',
            'wpgss-settings',
            array($this, 'admin_page'),
            'dashicons-cloud-upload',
            58
        );
    }
    
    public function init_settings() {
        // Configuraciones principales
        register_setting('wpgss_settings', 'wpgss_google_credentials');
        register_setting('wpgss_settings', 'wpgss_sheet_id');
        register_setting('wpgss_settings', 'wpgss_test_mode');
        register_setting('wpgss_settings', 'wpgss_sync_interval');
        register_setting('wpgss_settings', 'wpgss_enable_woocommerce');
        register_setting('wpgss_settings', 'wpgss_enable_elementor');
        
        // Configuraciones de mapeo
        register_setting('wpgss_mapping', 'wpgss_woo_mapping');
        register_setting('wpgss_mapping', 'wpgss_elementor_mapping');
        register_setting('wpgss_mapping', 'wpgss_sheet_names');
    }
    
    public function enqueue_admin_scripts($hook) {
        if ('toplevel_page_wpgss-settings' !== $hook) {
            return;
        }
        
        wp_enqueue_script('wpgss-admin', WPGSS_PLUGIN_URL . 'assets/admin.js', array('jquery'), WPGSS_VERSION, true);
        wp_enqueue_style('wpgss-admin', WPGSS_PLUGIN_URL . 'assets/admin.css', array(), WPGSS_VERSION);
        
        wp_localize_script('wpgss-admin', 'wpgss_ajax', array(
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpgss_nonce')
        ));
    }
    
    public function admin_page() {
        $active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'settings';
        ?>
        <div class="wrap">
            <h1><?php _e('Google Sheets Sync', 'wp-google-sheets-sync'); ?></h1>
            
            <nav class="nav-tab-wrapper">
                <a href="?page=wpgss-settings&tab=settings" class="nav-tab <?php echo $active_tab == 'settings' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Configuración', 'wp-google-sheets-sync'); ?>
                </a>
                <a href="?page=wpgss-settings&tab=mapping" class="nav-tab <?php echo $active_tab == 'mapping' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Mapeo de Campos', 'wp-google-sheets-sync'); ?>
                </a>
                <a href="?page=wpgss-settings&tab=logs" class="nav-tab <?php echo $active_tab == 'logs' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Logs', 'wp-google-sheets-sync'); ?>
                </a>
            </nav>
            
            <div class="tab-content">
                <?php
                switch ($active_tab) {
                    case 'settings':
                        $this->settings_tab();
                        break;
                    case 'mapping':
                        $this->mapping_tab();
                        break;
                    case 'logs':
                        $this->logs_tab();
                        break;
                }
                ?>
            </div>
        </div>
        <?php
    }
    
    private function settings_tab() {
        if (isset($_POST['submit'])) {
            $this->save_settings();
        }
        
        $sheet_id = get_option('wpgss_sheet_id', '');
        $test_mode = get_option('wpgss_test_mode', false);
        $sync_interval = get_option('wpgss_sync_interval', 'thirty_minutes');
        $enable_woo = get_option('wpgss_enable_woocommerce', true);
        $enable_elementor = get_option('wpgss_enable_elementor', true);
        ?>
        <form method="post" action="" enctype="multipart/form-data">
            <?php wp_nonce_field('wpgss_settings', 'wpgss_nonce'); ?>
            
            <table class="form-table">
                <tr>
                    <th scope="row"><?php _e('Credenciales Google', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <input type="file" name="google_credentials" accept=".json" />
                        <p class="description">
                            <?php _e('Subir archivo JSON de Service Account de Google Cloud', 'wp-google-sheets-sync'); ?>
                            <?php if (get_option('wpgss_google_credentials')): ?>
                                <span class="wpgss-status-ok">✓ <?php _e('Configurado', 'wp-google-sheets-sync'); ?></span>
                            <?php endif; ?>
                        </p>
                    </td>
                </tr>
                
                <tr>
                    <th scope="row"><?php _e('ID de Google Sheet', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <input type="text" name="sheet_id" value="<?php echo esc_attr($sheet_id); ?>" class="regular-text" />
                        <p class="description"><?php _e('ID del Google Sheet (de la URL)', 'wp-google-sheets-sync'); ?></p>
                    </td>
                </tr>
                
                <tr>
                    <th scope="row"><?php _e('Modo de Prueba', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="test_mode" value="1" <?php checked($test_mode); ?> />
                            <?php _e('Activar modo de prueba (envía datos a hojas separadas)', 'wp-google-sheets-sync'); ?>
                        </label>
                    </td>
                </tr>
                
                <tr>
                    <th scope="row"><?php _e('Intervalo de Sincronización', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <select name="sync_interval">
                            <option value="fifteen_minutes" <?php selected($sync_interval, 'fifteen_minutes'); ?>>
                                <?php _e('Cada 15 minutos', 'wp-google-sheets-sync'); ?>
                            </option>
                            <option value="thirty_minutes" <?php selected($sync_interval, 'thirty_minutes'); ?>>
                                <?php _e('Cada 30 minutos', 'wp-google-sheets-sync'); ?>
                            </option>
                            <option value="hourly" <?php selected($sync_interval, 'hourly'); ?>>
                                <?php _e('Cada hora', 'wp-google-sheets-sync'); ?>
                            </option>
                        </select>
                    </td>
                </tr>
                
                <tr>
                    <th scope="row"><?php _e('Fuentes Activas', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="enable_woocommerce" value="1" <?php checked($enable_woo); ?> />
                            <?php _e('WooCommerce', 'wp-google-sheets-sync'); ?>
                        </label><br>
                        <label>
                            <input type="checkbox" name="enable_elementor" value="1" <?php checked($enable_elementor); ?> />
                            <?php _e('Formularios Elementor', 'wp-google-sheets-sync'); ?>
                        </label>
                    </td>
                </tr>
            </table>
            
            <p class="submit">
                <input type="submit" name="submit" class="button-primary" value="<?php _e('Guardar Configuración', 'wp-google-sheets-sync'); ?>" />
                <button type="button" id="wpgss-test-sync" class="button">
                    <?php _e('Probar Sincronización', 'wp-google-sheets-sync'); ?>
                </button>
                <button type="button" id="wpgss-force-sync" class="button" style="margin-left: 10px;">
                    <?php _e('Procesar Cola Ahora', 'wp-google-sheets-sync'); ?>
                </button>
            </p>
        </form>
        
        <div id="wpgss-test-result" style="display: none; margin-top: 20px;"></div>
        
        <?php
        // ✅ AGREGADO: Mostrar información de debug
        $this->show_debug_info();
    }
    
    private function mapping_tab() {
        if (isset($_POST['submit_mapping'])) {
            $this->save_mapping();
        }
        
        $woo_mapping = get_option('wpgss_woo_mapping', $this->get_default_woo_mapping());
        $elementor_mapping = get_option('wpgss_elementor_mapping', $this->get_default_elementor_mapping());
        $sheet_names = get_option('wpgss_sheet_names', array('clients' => 'clientes', 'newsletter' => 'boletin'));
        ?>
        <form method="post" action="">
            <?php wp_nonce_field('wpgss_mapping', 'wpgss_mapping_nonce'); ?>
            
            <h3><?php _e('Nombres de las Hojas', 'wp-google-sheets-sync'); ?></h3>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php _e('Hoja de Clientes (WooCommerce)', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <input type="text" name="sheet_names[clients]" value="<?php echo esc_attr($sheet_names['clients']); ?>" class="regular-text" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php _e('Hoja de Boletín (Elementor)', 'wp-google-sheets-sync'); ?></th>
                    <td>
                        <input type="text" name="sheet_names[newsletter]" value="<?php echo esc_attr($sheet_names['newsletter']); ?>" class="regular-text" />
                    </td>
                </tr>
            </table>
            
            <h3><?php _e('Mapeo WooCommerce', 'wp-google-sheets-sync'); ?></h3>
            <table class="form-table">
                <?php foreach ($woo_mapping as $field => $column): ?>
                <tr>
                    <th scope="row"><?php echo esc_html($field); ?></th>
                    <td>
                        <input type="text" name="woo_mapping[<?php echo esc_attr($field); ?>]" 
                               value="<?php echo esc_attr($column); ?>" class="regular-text" />
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            
            <h3><?php _e('Mapeo Elementor Forms', 'wp-google-sheets-sync'); ?></h3>
            <table class="form-table">
                <?php foreach ($elementor_mapping as $field => $column): ?>
                <tr>
                    <th scope="row"><?php echo esc_html($field); ?></th>
                    <td>
                        <input type="text" name="elementor_mapping[<?php echo esc_attr($field); ?>]" 
                               value="<?php echo esc_attr($column); ?>" class="regular-text" />
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            
            <p class="submit">
                <input type="submit" name="submit_mapping" class="button-primary" 
                       value="<?php _e('Guardar Mapeo', 'wp-google-sheets-sync'); ?>" />
            </p>
        </form>
        <?php
    }
    
    private function logs_tab() {
        $stats = WPGSS_Database::get_stats();
        $logs = WPGSS_Database::get_recent_logs(50);
        ?>
        <div class="wpgss-stats">
            <h3><?php _e('Estadísticas (últimos 7 días)', 'wp-google-sheets-sync'); ?></h3>
            <p>
                <?php _e('Total:', 'wp-google-sheets-sync'); ?> <strong><?php echo $stats['total']; ?></strong> | 
                <?php _e('Pendientes:', 'wp-google-sheets-sync'); ?> <strong><?php echo $stats['pending']; ?></strong> | 
                <?php _e('Procesados:', 'wp-google-sheets-sync'); ?> <strong><?php echo $stats['processed']; ?></strong> | 
                <?php _e('Errores:', 'wp-google-sheets-sync'); ?> <strong><?php echo $stats['errors']; ?></strong>
            </p>
        </div>
        
        <h3><?php _e('Registros Recientes', 'wp-google-sheets-sync'); ?></h3>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th><?php _e('ID', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Fuente', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Estado', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Creado', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Procesado', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Reintentos', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Error', 'wp-google-sheets-sync'); ?></th>
                    <th><?php _e('Datos', 'wp-google-sheets-sync'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log): ?>
                <tr>
                    <td><?php echo $log->id; ?></td>
                    <td><?php echo esc_html($log->source); ?></td>
                    <td>
                        <span class="wpgss-status-<?php echo esc_attr($log->status); ?>">
                            <?php echo esc_html($log->status); ?>
                        </span>
                    </td>
                    <td><?php echo $log->created_at; ?></td>
                    <td><?php echo $log->processed_at ? $log->processed_at : '-'; ?></td>
                    <td><?php echo $log->retry_count; ?></td>
                    <td>
                        <?php if ($log->error_message): ?>
                            <span class="wpgss-error-detail" title="Click para ver detalles">
                                <?php echo esc_html(substr($log->error_message, 0, 30)) . '...'; ?>
                            </span>
                            <div class="wpgss-error-full"><?php echo esc_html($log->error_message); ?></div>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (isset($log->data)): ?>
                            <span class="wpgss-error-detail" title="Ver datos">Ver datos</span>
                            <div class="wpgss-error-full"><?php echo esc_html($log->data); ?></div>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
    
    private function save_settings() {
        if (!wp_verify_nonce($_POST['wpgss_nonce'], 'wpgss_settings')) {
            return;
        }
        
        // Manejar upload de credenciales
        if (!empty($_FILES['google_credentials']['tmp_name'])) {
            $json_content = file_get_contents($_FILES['google_credentials']['tmp_name']);
            if ($json_content && json_decode($json_content)) {
                update_option('wpgss_google_credentials', $json_content);
                add_settings_error('wpgss_messages', 'wpgss_message', __('Credenciales guardadas correctamente', 'wp-google-sheets-sync'), 'updated');
            } else {
                add_settings_error('wpgss_messages', 'wpgss_message', __('Error: Archivo JSON inválido', 'wp-google-sheets-sync'), 'error');
            }
        }
        
        // Guardar otras configuraciones
        update_option('wpgss_sheet_id', sanitize_text_field($_POST['sheet_id']));
        update_option('wpgss_test_mode', isset($_POST['test_mode']));
        update_option('wpgss_sync_interval', sanitize_text_field($_POST['sync_interval']));
        update_option('wpgss_enable_woocommerce', isset($_POST['enable_woocommerce']));
        update_option('wpgss_enable_elementor', isset($_POST['enable_elementor']));
        
        add_settings_error('wpgss_messages', 'wpgss_message', __('Configuración guardada', 'wp-google-sheets-sync'), 'updated');
        settings_errors('wpgss_messages');
    }
    
    private function save_mapping() {
        if (!wp_verify_nonce($_POST['wpgss_mapping_nonce'], 'wpgss_mapping')) {
            return;
        }
        
        update_option('wpgss_sheet_names', $_POST['sheet_names']);
        update_option('wpgss_woo_mapping', $_POST['woo_mapping']);
        update_option('wpgss_elementor_mapping', $_POST['elementor_mapping']);
        
        add_settings_error('wpgss_messages', 'wpgss_message', __('Mapeo guardado', 'wp-google-sheets-sync'), 'updated');
        settings_errors('wpgss_messages');
    }
    
    private function get_default_woo_mapping() {
        return array(
            'billing_first_name' => 'Nombre',
            'billing_last_name' => 'Apellido',
            'billing_email' => 'Email',
            'billing_phone' => 'Teléfono',
            'order_date' => 'Fecha Registro'
        );
    }
    
    private function get_default_elementor_mapping() {
        return array(
            'name' => 'Nombre',
            'email' => 'Email', 
            'whatsapp' => 'WhatsApp'
        );
    }
    
    public function test_sync() {
        if (!wp_verify_nonce($_POST['nonce'], 'wpgss_nonce')) {
            wp_send_json_error('Nonce verification failed');
        }
        
        $sync_manager = new WPGSS_Sync_Manager();
        $result = $sync_manager->test_connection();
        
        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }
    
    // ✅ FUNCIÓN AGREGADA: Forzar procesamiento de cola
    public function force_sync() {
        if (!wp_verify_nonce($_POST['nonce'], 'wpgss_nonce')) {
            wp_send_json_error('Nonce verification failed');
        }
        
        try {
            $sync_manager = new WPGSS_Sync_Manager();
            $result = $sync_manager->process_pending_data(50); // Procesar hasta 50 items
            
            if ($result) {
                wp_send_json_success($result);
            } else {
                wp_send_json_error(array('message' => 'No se pudieron procesar los datos'));
            }
            
        } catch (Exception $e) {
            wp_send_json_error(array('message' => $e->getMessage()));
        }
    }
    
    // ✅ FUNCIÓN AGREGADA: Mostrar información de debug
    private function show_debug_info() {
        $pending_count = WPGSS_Database::get_pending_data(1);
        $last_sync = get_option('wpgss_last_sync', 'Nunca');
        $next_cron = wp_next_scheduled('wpgss_sync_data');
        $sheet_names = get_option('wpgss_sheet_names', array());
        $woo_mapping = get_option('wpgss_woo_mapping', array());
        $elementor_mapping = get_option('wpgss_elementor_mapping', array());
        ?>
        
        <div class="wpgss-debug-info" style="background: #f9f9f9; padding: 15px; margin-top: 20px; border-radius: 4px;">
            <h3>🔍 Información de Debug</h3>
            <p><strong>Datos pendientes:</strong> <?php echo count($pending_count); ?></p>
            <p><strong>Última sincronización:</strong> <?php echo $last_sync; ?></p>
            <p><strong>Próximo cron:</strong> <?php echo $next_cron ? date('Y-m-d H:i:s', $next_cron) : 'No programado'; ?></p>
            <p><strong>Nombres de hojas:</strong> <?php echo json_encode($sheet_names); ?></p>
            <p><strong>Mapeo WooCommerce:</strong> <?php echo json_encode($woo_mapping); ?></p>
            <p><strong>Mapeo Elementor:</strong> <?php echo json_encode($elementor_mapping); ?></p>
            
            <?php if (!empty($pending_count)): ?>
                <h4>Datos pendientes (muestra):</h4>
                <?php foreach (array_slice($pending_count, 0, 3) as $item): ?>
                    <div style="background: white; padding: 10px; margin: 5px 0; border-radius: 3px;">
                        <strong>ID:</strong> <?php echo $item->id; ?><br>
                        <strong>Fuente:</strong> <?php echo $item->source; ?><br>
                        <strong>Estado:</strong> <?php echo $item->status; ?><br>
                        <strong>Datos:</strong> <code><?php echo esc_html($item->data); ?></code>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        
        <?php
    }
}