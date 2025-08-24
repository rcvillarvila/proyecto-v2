<?php
/**
 * Clase para manejar la base de datos del plugin - MEJORADA
 * Archivo: includes/class-database.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_Database {
    
    const TABLE_NAME = 'wpgss_sync_queue';
    
    public static function create_tables() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            source varchar(20) NOT NULL,
            data longtext NOT NULL,
            status varchar(20) DEFAULT 'pending',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            processed_at datetime NULL,
            retry_count int DEFAULT 0,
            error_message text NULL,
            PRIMARY KEY (id),
            KEY source (source),
            KEY status (status),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // Verificar que la tabla se creó correctamente
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            error_log('WPGSS: Failed to create database table');
            return false;
        }
        
        return true;
    }
    
    public static function insert_data($source, $data) {
        global $wpdb;
        
        if (empty($source) || empty($data)) {
            error_log('[WPGSS Database] Empty source or data provided');
            return false;
        }
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        // ✅ MEJORADO: Log de datos insertados
        error_log('[WPGSS Database] Inserting data - Source: ' . $source . ', Data: ' . json_encode($data));
        
        $result = $wpdb->insert(
            $table_name,
            array(
                'source' => sanitize_text_field($source),
                'data' => wp_json_encode($data),
                'status' => 'pending',
                'created_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s', '%s')
        );
        
        if ($result === false) {
            error_log('WPGSS Database Error: ' . $wpdb->last_error);
            return false;
        }
        
        $insert_id = $wpdb->insert_id;
        error_log('[WPGSS Database] Data inserted successfully with ID: ' . $insert_id);
        
        return $insert_id;
    }
    
    public static function get_pending_data($limit = 10) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $limit = absint($limit);
        
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table_name 
                WHERE status = 'pending' OR (status = 'error' AND retry_count < 3)
                ORDER BY created_at ASC 
                LIMIT %d",
                $limit
            )
        );
        
        // ✅ MEJORADO: Log de datos pendientes
        error_log('[WPGSS Database] Found ' . count($results) . ' pending items');
        
        return $results;
    }
    
    public static function mark_as_processed($id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        $result = $wpdb->update(
            $table_name,
            array(
                'status' => 'processed',
                'processed_at' => current_time('mysql')
            ),
            array('id' => absint($id)),
            array('%s', '%s'),
            array('%d')
        );
        
        // ✅ MEJORADO: Log del resultado
        if ($result !== false) {
            error_log('[WPGSS Database] Marked item ' . $id . ' as processed');
        } else {
            error_log('[WPGSS Database] Failed to mark item ' . $id . ' as processed: ' . $wpdb->last_error);
        }
        
        return $result;
    }
    
    public static function mark_as_error($id, $error_message) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        // ✅ MEJORADO: Log del error
        error_log('[WPGSS Database] Marking item ' . $id . ' as error: ' . $error_message);
        
        return $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name 
                SET status = 'error', 
                    error_message = %s, 
                    retry_count = retry_count + 1 
                WHERE id = %d",
                sanitize_text_field($error_message),
                absint($id)
            )
        );
    }
    
    public static function get_stats() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        $stats = $wpdb->get_row(
            "SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'processed' THEN 1 ELSE 0 END) as processed,
                SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) as errors
            FROM $table_name 
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
            ARRAY_A
        );
        
        return $stats ? $stats : array('total' => 0, 'pending' => 0, 'processed' => 0, 'errors' => 0);
    }
    
    public static function get_recent_logs($limit = 50) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $limit = absint($limit);
        
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, source, status, created_at, processed_at, error_message, retry_count, data
                FROM $table_name 
                ORDER BY created_at DESC 
                LIMIT %d",
                $limit
            )
        );
    }
    
    public static function cleanup_old_records($days = 30) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $days = absint($days);
        
        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $table_name 
                WHERE status = 'processed' 
                AND processed_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
                $days
            )
        );
    }
    
    /**
     * Verificar que la tabla existe
     */
    public static function table_exists() {
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        return $wpdb->get_var("SHOW TABLES LIKE '$table_name'") == $table_name;
    }
    
    /**
     * Obtener información de la tabla
     */
    public static function get_table_info() {
        global $wpdb;
        
        if (!self::table_exists()) {
            return array('exists' => false);
        }
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $count = $wpdb->get_var("SELECT COUNT(*) FROM $table_name");
        
        return array(
            'exists' => true,
            'table_name' => $table_name,
            'total_records' => $count
        );
    }
    
    /**
     * ✅ NUEVO: Obtener datos específicos para debug
     */
    public static function get_item_details($id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $table_name WHERE id = %d",
                absint($id)
            )
        );
    }
    
    /**
     * ✅ NUEVO: Obtener todos los datos pendientes con detalles
     */
    public static function get_all_pending_details() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        
        return $wpdb->get_results(
            "SELECT id, source, data, status, created_at, error_message, retry_count
            FROM $table_name 
            WHERE status = 'pending' OR (status = 'error' AND retry_count < 3)
            ORDER BY created_at ASC"
        );
    }
}