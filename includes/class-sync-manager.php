<?php
/**
 * Gestor de sincronización - Procesa la cola y envía datos a Google Sheets
 * Archivo: includes/class-sync-manager.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_Sync_Manager {
    
    private $google_api;
    
    public function __construct() {
        $this->google_api = new WPGSS_Google_Sheets_API();
    }
    
    /**
     * Procesar datos pendientes en la cola
     */
    public function process_pending_data($limit = 20) {
        try {
            // Verificar configuración
            if (!$this->is_configured()) {
                $this->log('error', 'Sync not configured properly');
                return false;
            }
            
            // Obtener datos pendientes
            $pending_items = WPGSS_Database::get_pending_data($limit);
            
            if (empty($pending_items)) {
                $this->log('info', 'No pending items to process');
                return true;
            }
            
            $this->log('info', 'Processing ' . count($pending_items) . ' pending items');
            
            // Agrupar por fuente para procesamiento eficiente
            $grouped_data = $this->group_data_by_source($pending_items);
            
            $processed_count = 0;
            $error_count = 0;
            
            foreach ($grouped_data as $source => $items) {
                try {
                    $result = $this->process_source_data($source, $items);
                    $processed_count += $result['processed'];
                    $error_count += $result['errors'];
                } catch (Exception $e) {
                    $this->log('error', 'Failed to process source ' . $source . ': ' . $e->getMessage());
                    
                    // Marcar todos los items de esta fuente como error
                    foreach ($items as $item) {
                        WPGSS_Database::mark_as_error($item->id, $e->getMessage());
                    }
                    $error_count += count($items);
                }
            }
            
            $this->log('info', "Sync completed: {$processed_count} processed, {$error_count} errors");
            
            // Limpiar registros antiguos
            $this->cleanup_old_records();
            
            return array(
                'processed' => $processed_count,
                'errors' => $error_count,
                'total' => count($pending_items)
            );
            
        } catch (Exception $e) {
            $this->log('error', 'Sync process failed: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Agrupar datos por fuente
     */
    private function group_data_by_source($items) {
        $grouped = array();
        
        foreach ($items as $item) {
            if (!isset($grouped[$item->source])) {
                $grouped[$item->source] = array();
            }
            $grouped[$item->source][] = $item;
        }
        
        return $grouped;
    }
    
    /**
     * Procesar datos de una fuente específica
     */
    private function process_source_data($source, $items) {
        $processed = 0;
        $errors = 0;
        
        // Obtener configuración de la fuente
        $sheet_config = $this->get_sheet_config($source);
        if (!$sheet_config) {
            throw new Exception('No sheet configuration found for source: ' . $source);
        }
        
        // Preparar datos para Google Sheets
        $sheet_data = array();
        $item_mapping = array(); // Para rastrear qué item corresponde a qué fila
        
        foreach ($items as $item) {
            try {
                $data = json_decode($item->data, true);
                if (!$data) {
                    WPGSS_Database::mark_as_error($item->id, 'Invalid JSON data');
                    $errors++;
                    continue;
                }
                
                // Convertir datos al formato de hoja
                $row_data = $this->prepare_row_data($data, $sheet_config['mapping']);
                
                if (!empty($row_data)) {
                    $sheet_data[] = $row_data;
                    $item_mapping[] = $item->id;
                }
                
            } catch (Exception $e) {
                WPGSS_Database::mark_as_error($item->id, $e->getMessage());
                $errors++;
            }
        }
        
        // Enviar datos a Google Sheets si hay algo que procesar
        if (!empty($sheet_data)) {
            try {
                $this->google_api->append_data($sheet_config['sheet_name'], $sheet_data);
                
                // Marcar todos los items como procesados
                foreach ($item_mapping as $item_id) {
                    WPGSS_Database::mark_as_processed($item_id);
                    $processed++;
                }
                
                $this->google_api->log_api_usage(true);
                
            } catch (Exception $e) {
                $this->google_api->log_api_usage(false);
                
                // Marcar items como error
                foreach ($item_mapping as $item_id) {
                    WPGSS_Database::mark_as_error($item_id, $e->getMessage());
                    $errors++;
                }
                
                throw $e;
            }
        }
        
        return array('processed' => $processed, 'errors' => $errors);
    }
    
    /**
     * Obtener configuración de hoja para una fuente
     */
    private function get_sheet_config($source) {
        $sheet_names = get_option('wpgss_sheet_names', array(
            'clients' => 'clientes', 
            'newsletter' => 'boletin'
        ));
        
        switch ($source) {
            case 'woocommerce':
                return array(
                    'sheet_name' => $sheet_names['clients'],
                    'mapping' => get_option('wpgss_woo_mapping', $this->get_default_woo_mapping())
                );
                
            case 'elementor':
                return array(
                    'sheet_name' => $sheet_names['newsletter'],
                    'mapping' => get_option('wpgss_elementor_mapping', $this->get_default_elementor_mapping())
                );
                
            default:
                return null;
        }
    }
    
    /**
     * Preparar datos de fila según el mapeo - CORREGIDO
     */
    private function prepare_row_data($data, $mapping) {
        if (empty($mapping)) {
            // Si no hay mapeo configurado, usar todos los datos disponibles en orden
            return array_values($data);
        }
        
        $row = array();
        
        // CORREGIDO: Iterar sobre el mapeo correctamente
        foreach ($mapping as $source_field => $sheet_column) {
            if (empty($sheet_column)) {
                continue; // Saltar campos no mapeados
            }
            
            $value = '';
            
            // Buscar valor en los datos originales usando el campo fuente
            if (isset($data[$source_field])) {
                $value = $data[$source_field];
            } elseif (isset($data[$sheet_column])) {
                // También buscar por el nombre de la columna destino
                $value = $data[$sheet_column];
            }
            
            // Limpiar y formatear valor
            $row[] = $this->format_cell_value($value);
        }
        
        // Agregar campos adicionales que no están en el mapeo
        foreach ($data as $key => $value) {
            // Solo agregar si no está ya incluido en el mapeo
            if (!array_key_exists($key, $mapping) && !in_array($key, $mapping)) {
                $row[] = $this->format_cell_value($value);
            }
        }
        
        return $row;
    }
    
    /**
     * Formatear valor de celda para Google Sheets
     */
    private function format_cell_value($value) {
        if (is_null($value)) {
            return '';
        }
        
        if (is_array($value)) {
            return implode(', ', $value);
        }
        
        // Convertir a string y limpiar
        $value = (string) $value;
        $value = trim($value);
        
        // Escapar comillas para CSV
        if (strpos($value, '"') !== false) {
            $value = str_replace('"', '""', $value);
        }
        
        return $value;
    }
    
    /**
     * Verificar si el sistema está configurado correctamente
     */
    private function is_configured() {
        $credentials = get_option('wpgss_google_credentials');
        $sheet_id = get_option('wpgss_sheet_id');
        
        return !empty($credentials) && !empty($sheet_id);
    }
    
    /**
     * Probar conexión con Google Sheets
     */
    public function test_connection() {
        try {
            if (!$this->is_configured()) {
                return array(
                    'success' => false,
                    'message' => 'Sistema no configurado. Faltan credenciales o Sheet ID.'
                );
            }
            
            return $this->google_api->test_connection();
            
        } catch (Exception $e) {
            return array(
                'success' => false,
                'message' => $e->getMessage()
            );
        }
    }
    
    /**
     * Sincronización manual (para botón de test)
     */
    public function manual_sync() {
        // Agregar datos de prueba si no hay datos pendientes
        $pending = WPGSS_Database::get_pending_data(1);
        if (empty($pending)) {
            $this->add_test_data();
        }
        
        return $this->process_pending_data(5);
    }
    
    /**
     * Agregar datos de prueba
     */
    private function add_test_data() {
        // Datos de prueba para WooCommerce
        if (get_option('wpgss_enable_woocommerce', true)) {
            $woo_test_data = array(
                'billing_first_name' => 'Test',
                'billing_last_name' => 'Usuario',
                'billing_email' => 'test@ejemplo.com',
                'billing_phone' => '+51987654321',
                'order_date' => current_time('mysql'),
                'order_id' => 'TEST_' . time(),
                'order_status' => 'processing',
                'order_total' => '99.00'
            );
            
            WPGSS_Database::insert_data('woocommerce', $woo_test_data);
        }
        
        // Datos de prueba para Elementor
        if (get_option('wpgss_enable_elementor', true)) {
            $elementor_test_data = array(
                'name' => 'Usuario Test',
                'email' => 'usuario@ejemplo.com',
                'whatsapp' => '+51987654321',
                'form_id' => 'test_form',
                'form_name' => 'Formulario de Prueba',
                'submission_date' => current_time('mysql'),
                'page_url' => home_url('/test/')
            );
            
            WPGSS_Database::insert_data('elementor', $elementor_test_data);
        }
    }
    
    /**
     * Limpiar registros antiguos
     */
    private function cleanup_old_records() {
        $cleanup_days = apply_filters('wpgss_cleanup_days', 30);
        return WPGSS_Database::cleanup_old_records($cleanup_days);
    }
    
    /**
     * Obtener estadísticas de sincronización
     */
    public function get_sync_stats() {
        $db_stats = WPGSS_Database::get_stats();
        $api_stats = $this->google_api->get_api_usage_stats();
        
        return array(
            'database' => $db_stats,
            'api' => $api_stats,
            'last_sync' => get_option('wpgss_last_sync', null),
            'next_sync' => wp_next_scheduled('wpgss_sync_data')
        );
    }
    
    /**
     * Forzar sincronización inmediata
     */
    public function force_sync() {
        // Limpiar cron existente
        wp_clear_scheduled_hook('wpgss_sync_data');
        
        // Ejecutar sincronización ahora
        $result = $this->process_pending_data();
        
        // Reprogramar cron
        $interval = get_option('wpgss_sync_interval', 'thirty_minutes');
        wp_schedule_event(time() + 60, $interval, 'wpgss_sync_data');
        
        // Actualizar timestamp de última sincronización
        update_option('wpgss_last_sync', current_time('mysql'));
        
        return $result;
    }
    
    /**
     * Logging interno
     */
    private function log($level, $message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("[WPGSS Sync Manager] [{$level}] {$message}");
        }
        
        // También guardar en opción para el panel admin
        $logs = get_option('wpgss_sync_logs', array());
        $logs[] = array(
            'timestamp' => current_time('mysql'),
            'level' => $level,
            'message' => $message
        );
        
        // Mantener solo los últimos 50 logs
        if (count($logs) > 50) {
            $logs = array_slice($logs, -50);
        }
        
        update_option('wpgss_sync_logs', $logs);
    }
    
    /**
     * Validar integridad de datos antes del envío
     */
    private function validate_data($data) {
        // Validaciones básicas
        if (!is_array($data) || empty($data)) {
            return false;
        }
        
        // Verificar que hay al menos un email válido
        $has_email = false;
        foreach ($data as $key => $value) {
            if (strpos(strtolower($key), 'email') !== false) {
                if (is_email($value)) {
                    $has_email = true;
                    break;
                }
            }
        }
        
        return $has_email;
    }
    
    /**
     * Manejar errores de rate limiting de Google API
     */
    private function handle_rate_limit_error($error_message) {
        if (strpos($error_message, 'Rate Limit Exceeded') !== false || 
            strpos($error_message, '429') !== false) {
            
            // Pausar por 60 segundos y reintentar
            $this->log('warning', 'Rate limit exceeded, scheduling retry in 60 seconds');
            
            wp_schedule_single_event(time() + 60, 'wpgss_sync_data');
            return true;
        }
        
        return false;
    }
    
    /**
     * Obtener mapeos por defecto
     */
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
}