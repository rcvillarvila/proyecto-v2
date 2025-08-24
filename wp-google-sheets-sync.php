<?php
/**
 * Plugin Name: Personalizacion - WP to Google Sheets Sync
 * Plugin URI: https://your-site.com
 * Description: Sincroniza automáticamente datos de WooCommerce y Elementor Forms a Google Sheets con mapeo de campos configurable.
 * Version: 1.0.0
 * Author: @rvillarvila
 * License: GPL v2 o posterior
 * Text Domain: wp-google-sheets-sync
 */

// Prevenir acceso directo
if (!defined('ABSPATH')) {
    exit;
}

// Definir constantes del plugin
define('WPGSS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WPGSS_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('WPGSS_VERSION', '1.0.0');

/**
 * Clase principal del plugin
 */
class WP_Google_Sheets_Sync {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('plugins_loaded', array($this, 'init'));
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
    }

    /**
     * Método de activación: Carga explícitamente class-database.php
     */
    public function activate() {
        try {
            // === CARGA EXPLÍCITA DEL ARCHIVO DE BASE DE DATOS ===
            $db_file = WPGSS_PLUGIN_PATH . 'includes/class-database.php';
            
            if (!file_exists($db_file)) {
                throw new Exception("Archivo no encontrado: includes/class-database.php");
            }
            
            require_once $db_file;

            // Ahora sí podemos usar la clase
            if (class_exists('WPGSS_Database')) {
                WPGSS_Database::create_tables();
            } else {
                throw new Exception("La clase WPGSS_Database no se cargó correctamente");
            }

            // Agregar intervalos de cron
            add_filter('cron_schedules', array($this, 'add_cron_intervals'));

            // Programar tarea de sincronización
            if (!wp_next_scheduled('wpgss_sync_data')) {
                wp_schedule_event(time() + 300, 'thirty_minutes', 'wpgss_sync_data');
            }

            // Refrescar reglas de reescritura
            flush_rewrite_rules();

        } catch (Exception $e) {
            error_log('WPGSS Plugin Activation Error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Desactivación: limpiar tareas programadas
     */
    public function deactivate() {
        wp_clear_scheduled_hook('wpgss_sync_data');
        delete_transient('wpgss_access_token');
        delete_transient('wpgss_api_stats');
    }

    /**
     * Inicialización principal del plugin
     */
    public function init() {
        if (!did_action('plugins_loaded')) {
            return;
        }

        try {
            $this->load_dependencies();
            $this->init_components();
            add_action('wpgss_sync_data', array($this, 'sync_data'));
        } catch (Exception $e) {
            error_log('WPGSS Plugin Init Error: ' . $e->getMessage());
            add_action('admin_notices', function() use ($e) {
                echo '<div class="notice notice-error"><p>';
                echo '<strong>WP Google Sheets Sync Error:</strong> ' . esc_html($e->getMessage());
                echo '</p></div>';
            });
        }
    }

    /**
     * Cargar dependencias
     */
    private function load_dependencies() {
        $dependencies = array(
            'includes/class-database.php',
            'includes/class-google-sheets-api.php',
            'includes/class-sync-manager.php',
            'includes/class-admin.php',
            'includes/class-woocommerce-handler.php',
            'includes/class-elementor-handler.php'
        );

        foreach ($dependencies as $file) {
            $file_path = WPGSS_PLUGIN_PATH . $file;
            if (!file_exists($file_path)) {
                throw new Exception("Archivo requerido no encontrado: {$file}");
            }
            require_once $file_path;
        }

        $required_classes = array(
            'WPGSS_Database',
            'WPGSS_Google_Sheets_API',
            'WPGSS_Sync_Manager',
            'WPGSS_Admin',
            'WPGSS_WooCommerce_Handler',
            'WPGSS_Elementor_Handler'
        );

        foreach ($required_classes as $class) {
            if (!class_exists($class)) {
                throw new Exception("Clase requerida no encontrada: {$class}");
            }
        }
    }

    /**
     * Inicializar componentes
     */
    private function init_components() {
        if (class_exists('WPGSS_Admin')) {
            new WPGSS_Admin();
        }
        if (class_exists('WPGSS_WooCommerce_Handler')) {
            new WPGSS_WooCommerce_Handler();
        }
        if (class_exists('WPGSS_Elementor_Handler')) {
            new WPGSS_Elementor_Handler();
        }
    }

    /**
     * Añadir intervalos de cron personalizados
     */
    public function add_cron_intervals($schedules) {
        $schedules['fifteen_minutes'] = array(
            'interval' => 900,
            'display' => __('Every 15 Minutes', 'wp-google-sheets-sync')
        );
        $schedules['thirty_minutes'] = array(
            'interval' => 1800,
            'display' => __('Every 30 Minutes', 'wp-google-sheets-sync')
        );
        return $schedules;
    }

    /**
     * Ejecutar sincronización
     */
    public function sync_data() {
        try {
            if (class_exists('WPGSS_Sync_Manager')) {
                $sync_manager = new WPGSS_Sync_Manager();
                $sync_manager->process_pending_data();
            }
        } catch (Exception $e) {
            error_log('WPGSS Sync Error: ' . $e->getMessage());
        }
    }
}

// Inicializar solo si WordPress está cargado
if (defined('ABSPATH') && function_exists('add_action')) {
    WP_Google_Sheets_Sync::get_instance();
} else {
    error_log('WPGSS: WordPress no se cargó correctamente');
}