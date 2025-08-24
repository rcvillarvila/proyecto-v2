<?php
/**
 * Handler para capturar datos de WooCommerce
 * Archivo: includes/class-woocommerce-handler.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_WooCommerce_Handler {
    
    public function __construct() {
        // Solo activar si WooCommerce está instalado y la función está habilitada
        if ($this->is_woocommerce_active() && get_option('wpgss_enable_woocommerce', true)) {
            add_action('woocommerce_new_order', array($this, 'capture_order_data'), 10, 1);
            add_action('woocommerce_order_status_completed', array($this, 'capture_order_data'), 10, 1);
            add_action('woocommerce_order_status_processing', array($this, 'capture_order_data'), 10, 1);
        }
    }
    
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }
    
    public function capture_order_data($order_id) {
        try {
            // Verificar que no hayamos procesado esta orden ya
            if (get_post_meta($order_id, '_wpgss_captured', true)) {
                return;
            }
            
            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }
            
            // Obtener mapeo de campos configurado
            $mapping = get_option('wpgss_woo_mapping', $this->get_default_mapping());
            
            // Extraer datos según el mapeo
            $data = array();
            
            foreach ($mapping as $woo_field => $sheet_column) {
                if (empty($sheet_column)) {
                    continue; // Saltar campos no mapeados
                }
                
                $value = $this->get_order_field_value($order, $woo_field);
                if ($value !== null) {
                    $data[$sheet_column] = $value;
                }
            }
            
            // Agregar datos adicionales útiles
            $data['Order ID'] = $order_id;
            $data['Order Status'] = $order->get_status();
            $data['Total'] = $order->get_total();
            
            // Solo procesar si tenemos datos válidos
            if (!empty($data) && !empty($data[$mapping['billing_email']])) {
                
                // Insertar en cola de sincronización
                $inserted = WPGSS_Database::insert_data('woocommerce', $data);
                
                if ($inserted) {
                    // Marcar orden como capturada
                    update_post_meta($order_id, '_wpgss_captured', true);
                    
                    // Log para debugging
                    $this->log_capture('success', $order_id, $data);
                } else {
                    $this->log_capture('error', $order_id, array(), 'Failed to insert into database');
                }
            }
            
        } catch (Exception $e) {
            $this->log_capture('error', $order_id, array(), $e->getMessage());
        }
    }
    
    private function get_order_field_value($order, $field) {
        switch ($field) {
            case 'billing_first_name':
                return $order->get_billing_first_name();
                
            case 'billing_last_name':
                return $order->get_billing_last_name();
                
            case 'billing_email':
                return $order->get_billing_email();
                
            case 'billing_phone':
                return $order->get_billing_phone();
                
            case 'order_date':
                return $order->get_date_created()->format('Y-m-d H:i:s');
                
            case 'billing_address_1':
                return $order->get_billing_address_1();
                
            case 'billing_city':
                return $order->get_billing_city();
                
            case 'billing_country':
                return $order->get_billing_country();
                
            case 'payment_method':
                return $order->get_payment_method_title();
                
            case 'order_total':
                return $order->get_total();
                
            case 'order_currency':
                return $order->get_currency();
                
            case 'customer_note':
                return $order->get_customer_note();
                
            // Campos personalizados
            default:
                // Intentar obtener como meta field
                $meta_value = $order->get_meta($field);
                if ($meta_value) {
                    return $meta_value;
                }
                
                // Intentar obtener como método del objeto order
                $method_name = 'get_' . $field;
                if (method_exists($order, $method_name)) {
                    return $order->$method_name();
                }
                
                return null;
        }
    }
    
    private function get_default_mapping() {
        return array(
            'billing_first_name' => 'Nombre',
            'billing_last_name' => 'Apellido',
            'billing_email' => 'Email',
            'billing_phone' => 'Teléfono',
            'order_date' => 'Fecha Registro'
        );
    }
    
    private function log_capture($type, $order_id, $data, $message = '') {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $log_message = sprintf(
                '[WPGSS WooCommerce] %s - Order ID: %d, Message: %s, Data: %s',
                strtoupper($type),
                $order_id,
                $message,
                json_encode($data)
            );
            
            error_log($log_message);
        }
    }
    
    /**
     * Método para testing - simula captura de datos
     */
    public function simulate_order_data() {
        $test_data = array(
            'Nombre' => 'Juan',
            'Apellido' => 'Pérez',
            'Email' => 'juan.perez@test.com',
            'Teléfono' => '+51987654321',
            'Fecha Registro' => current_time('mysql'),
            'Order ID' => 'TEST_' . time(),
            'Order Status' => 'processing',
            'Total' => '99.00'
        );
        
        return WPGSS_Database::insert_data('woocommerce', $test_data);
    }
    
    /**
     * Obtener productos de una orden (para mapeos avanzados)
     */
    private function get_order_products($order) {
        $products = array();
        
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($product) {
                $products[] = array(
                    'name' => $product->get_name(),
                    'sku' => $product->get_sku(),
                    'quantity' => $item->get_quantity(),
                    'price' => $item->get_total()
                );
            }
        }
        
        return $products;
    }
    
    /**
     * Obtener lista de campos disponibles para mapeo
     */
    public static function get_available_fields() {
        return array(
            'billing_first_name' => __('Nombre', 'wp-google-sheets-sync'),
            'billing_last_name' => __('Apellido', 'wp-google-sheets-sync'),
            'billing_email' => __('Email', 'wp-google-sheets-sync'),
            'billing_phone' => __('Teléfono', 'wp-google-sheets-sync'),
            'billing_address_1' => __('Dirección', 'wp-google-sheets-sync'),
            'billing_city' => __('Ciudad', 'wp-google-sheets-sync'),
            'billing_country' => __('País', 'wp-google-sheets-sync'),
            'order_date' => __('Fecha de Orden', 'wp-google-sheets-sync'),
            'payment_method' => __('Método de Pago', 'wp-google-sheets-sync'),
            'order_total' => __('Total', 'wp-google-sheets-sync'),
            'order_currency' => __('Moneda', 'wp-google-sheets-sync'),
            'customer_note' => __('Nota del Cliente', 'wp-google-sheets-sync')
        );
    }
}