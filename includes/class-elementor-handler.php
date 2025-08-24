<?php
/**
 * Handler para capturar datos de Elementor Forms
 * Archivo: includes/class-elementor-handler.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_Elementor_Handler {
    
    public function __construct() {
        // Solo activar si Elementor está instalado y la función está habilitada
        if ($this->is_elementor_active() && get_option('wpgss_enable_elementor', true)) {
            add_action('elementor_pro/forms/new_record', array($this, 'capture_form_data'), 10, 2);
        }
    }
    
    private function is_elementor_active() {
        return defined('ELEMENTOR_PRO_VERSION') || class_exists('\ElementorPro\Plugin');
    }
    
    public function capture_form_data($record, $handler) {
        try {
            // Obtener datos del formulario
            $raw_fields = $record->get('fields');
            $form_id = $record->get('form_id');
            $form_name = $record->get_form_settings('form_name');
            
            if (empty($raw_fields)) {
                return;
            }
            
            // Obtener mapeo de campos configurado
            $mapping = get_option('wpgss_elementor_mapping', $this->get_default_mapping());
            
            // Convertir datos según el mapeo
            $data = array();
            
            foreach ($raw_fields as $field_id => $field) {
                $field_type = isset($field['type']) ? $field['type'] : '';
                $field_value = isset($field['value']) ? $field['value'] : '';
                
                // Saltar campos vacíos o de tipos no deseados
                if (empty($field_value) || in_array($field_type, array('step', 'html', 'submit'))) {
                    continue;
                }
                
                // Buscar mapeo por ID del campo o por tipo común
                $sheet_column = $this->find_field_mapping($field_id, $field_type, $field_value, $mapping);
                
                if ($sheet_column) {
                    // Procesar valores según el tipo de campo
                    $processed_value = $this->process_field_value($field_value, $field_type);
                    $data[$sheet_column] = $processed_value;
                }
            }
            
            // Agregar metadatos útiles
            $data['Form ID'] = $form_id;
            $data['Form Name'] = $form_name ? $form_name : 'Formulario sin nombre';
            $data['Submission Date'] = current_time('mysql');
            $data['Page URL'] = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
            
            // Validar que tengamos al menos un email (requerido)
            $has_email = false;
            foreach ($data as $key => $value) {
                if (strpos(strtolower($key), 'email') !== false && is_email($value)) {
                    $has_email = true;
                    break;
                }
            }
            
            // Solo procesar si tenemos datos válidos y un email
            if (!empty($data) && $has_email) {
                
                // Insertar en cola de sincronización
                $inserted = WPGSS_Database::insert_data('elementor', $data);
                
                if ($inserted) {
                    $this->log_capture('success', $form_id, $data);
                } else {
                    $this->log_capture('error', $form_id, $data, 'Failed to insert into database');
                }
                
            } else {
                $this->log_capture('warning', $form_id, $data, 'No valid email found or empty data');
            }
            
        } catch (Exception $e) {
            $this->log_capture('error', $form_id ?? 'unknown', array(), $e->getMessage());
        }
    }
    
    private function find_field_mapping($field_id, $field_type, $field_value, $mapping) {
        // 1. Buscar por ID exacto del campo
        if (isset($mapping[$field_id])) {
            return $mapping[$field_id];
        }
        
        // 2. Buscar por patrones comunes en el ID
        foreach ($mapping as $pattern => $column) {
            if (strpos(strtolower($field_id), strtolower($pattern)) !== false) {
                return $column;
            }
        }
        
        // 3. Buscar por tipo de campo y contenido
        if ($field_type === 'email' || is_email($field_value)) {
            return isset($mapping['email']) ? $mapping['email'] : 'Email';
        }
        
        if ($field_type === 'tel' || $this->is_phone_number($field_value)) {
            return isset($mapping['whatsapp']) ? $mapping['whatsapp'] : 'WhatsApp';
        }
        
        if ($field_type === 'text' && $this->looks_like_name($field_value)) {
            return isset($mapping['name']) ? $mapping['name'] : 'Nombre';
        }
        
        // 4. Mapeo por nombres comunes de campos
        $common_patterns = array(
            'nombre' => isset($mapping['name']) ? $mapping['name'] : 'Nombre',
            'name' => isset($mapping['name']) ? $mapping['name'] : 'Nombre',
            'email' => isset($mapping['email']) ? $mapping['email'] : 'Email',
            'correo' => isset($mapping['email']) ? $mapping['email'] : 'Email',
            'telefono' => isset($mapping['whatsapp']) ? $mapping['whatsapp'] : 'WhatsApp',
            'phone' => isset($mapping['whatsapp']) ? $mapping['whatsapp'] : 'WhatsApp',
            'whatsapp' => isset($mapping['whatsapp']) ? $mapping['whatsapp'] : 'WhatsApp',
            'celular' => isset($mapping['whatsapp']) ? $mapping['whatsapp'] : 'WhatsApp'
        );
        
        foreach ($common_patterns as $pattern => $column) {
            if (strpos(strtolower($field_id), $pattern) !== false) {
                return $column;
            }
        }
        
        return null; // No se encontró mapeo
    }
    
    private function process_field_value($value, $field_type) {
        switch ($field_type) {
            case 'checkbox':
            case 'radio':
                return is_array($value) ? implode(', ', $value) : $value;
                
            case 'select':
                return is_array($value) ? implode(', ', $value) : $value;
                
            case 'textarea':
                return wp_strip_all_tags($value);
                
            case 'tel':
                return $this->format_phone_number($value);
                
            case 'email':
                return sanitize_email($value);
                
            default:
                return sanitize_text_field($value);
        }
    }
    
    private function is_phone_number($value) {
        // Detectar si parece un número de teléfono
        $cleaned = preg_replace('/[^0-9+]/', '', $value);
        return strlen($cleaned) >= 7 && strlen($cleaned) <= 15;
    }
    
    private function looks_like_name($value) {
        // Detectar si parece un nombre (solo letras y espacios, longitud razonable)
        return preg_match('/^[a-zA-ZÀ-ÿ\s]{2,50}$/', trim($value));
    }
    
    private function format_phone_number($phone) {
        // Limpiar y formatear número de teléfono
        $cleaned = preg_replace('/[^0-9+]/', '', $phone);
        
        // Si no empieza con +, agregar código de país por defecto (+51 para Perú)
        if (!empty($cleaned) && $cleaned[0] !== '+') {
            $cleaned = '+51' . $cleaned;
        }
        
        return $cleaned;
    }
    
    private function get_default_mapping() {
        return array(
            'name' => 'Nombre',
            'email' => 'Email',
            'whatsapp' => 'WhatsApp'
        );
    }
    
    private function log_capture($type, $form_id, $data, $message = '') {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $log_message = sprintf(
                '[WPGSS Elementor] %s - Form ID: %s, Message: %s, Data: %s',
                strtoupper($type),
                $form_id,
                $message,
                json_encode($data)
            );
            
            error_log($log_message);
        }
    }
    
    /**
     * Método para testing - simula envío de formulario
     */
    public function simulate_form_data() {
        $test_data = array(
            'Nombre' => 'María García',
            'Email' => 'maria.garcia@test.com',
            'WhatsApp' => '+51987654321',
            'Form ID' => 'TEST_FORM',
            'Form Name' => 'Formulario de Prueba',
            'Submission Date' => current_time('mysql'),
            'Page URL' => home_url('/test-form/')
        );
        
        return WPGSS_Database::insert_data('elementor', $test_data);
    }
    
    /**
     * Obtener lista de formularios Elementor disponibles
     */
    public static function get_available_forms() {
        if (!class_exists('\ElementorPro\Modules\Forms\Registrars\Form_Actions_Registrar')) {
            return array();
        }
        
        global $wpdb;
        
        // Buscar posts que contienen formularios Elementor
        $forms = $wpdb->get_results("
            SELECT p.ID, p.post_title 
            FROM {$wpdb->posts} p 
            WHERE p.post_status = 'publish' 
            AND p.post_content LIKE '%elementor-form%'
        ");
        
        $form_list = array();
        foreach ($forms as $form) {
            $form_list[$form->ID] = $form->post_title;
        }
        
        return $form_list;
    }
    
    /**
     * Obtener campos disponibles para mapeo
     */
    public static function get_available_fields() {
        return array(
            'name' => __('Nombre', 'wp-google-sheets-sync'),
            'first_name' => __('Primer Nombre', 'wp-google-sheets-sync'),
            'last_name' => __('Apellido', 'wp-google-sheets-sync'),
            'email' => __('Email', 'wp-google-sheets-sync'),
            'phone' => __('Teléfono', 'wp-google-sheets-sync'),
            'whatsapp' => __('WhatsApp', 'wp-google-sheets-sync'),
            'message' => __('Mensaje', 'wp-google-sheets-sync'),
            'company' => __('Empresa', 'wp-google-sheets-sync'),
            'website' => __('Sitio Web', 'wp-google-sheets-sync'),
            'subject' => __('Asunto', 'wp-google-sheets-sync')
        );
    }
}