<?php
/**
 * Clase para manejar la API de Google Sheets - CORREGIDA
 * Archivo: includes/class-google-sheets-api.php
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPGSS_Google_Sheets_API {
    
    private $access_token;
    private $credentials;
    private $sheet_id;
    
    public function __construct() {
        $this->load_credentials();
    }
    
    private function load_credentials() {
        $credentials_json = get_option('wpgss_google_credentials');
        if ($credentials_json) {
            $this->credentials = json_decode($credentials_json, true);
        }
        
        $this->sheet_id = get_option('wpgss_sheet_id');
    }
    
    /**
     * Obtener token de acceso usando Service Account
     */
    private function get_access_token() {
        if (!$this->credentials) {
            throw new Exception('Google credentials not configured');
        }
        
        // Cache del token por 50 minutos (expira en 60)
        $cached_token = get_transient('wpgss_access_token');
        if ($cached_token) {
            return $cached_token;
        }
        
        $now = time();
        $token_data = array(
            'iss' => $this->credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/spreadsheets',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => $now + 3600,
            'iat' => $now
        );
        
        // Crear JWT
        $jwt = $this->create_jwt($token_data, $this->credentials['private_key']);
        
        // Solicitar token
        $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'body' => array(
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt
            ),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            throw new Exception('Failed to get access token: ' . $response->get_error_message());
        }
        
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        if (isset($body['error'])) {
            throw new Exception('Token error: ' . $body['error_description']);
        }
        
        if (!isset($body['access_token'])) {
            throw new Exception('No access token received');
        }
        
        // Cachear por 50 minutos
        set_transient('wpgss_access_token', $body['access_token'], 3000);
        
        return $body['access_token'];
    }
    
    /**
     * Crear JWT para Service Account
     */
    private function create_jwt($payload, $private_key) {
        $header = json_encode(array('typ' => 'JWT', 'alg' => 'RS256'));
        $payload = json_encode($payload);
        
        $base64_header = $this->base64url_encode($header);
        $base64_payload = $this->base64url_encode($payload);
        
        $signature_input = $base64_header . '.' . $base64_payload;
        
        $signature = '';
        openssl_sign($signature_input, $signature, $private_key, OPENSSL_ALGO_SHA256);
        
        $base64_signature = $this->base64url_encode($signature);
        
        return $signature_input . '.' . $base64_signature;
    }
    
    private function base64url_encode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
    
    /**
     * Verificar si el Sheet existe y crearlo si es necesario
     */
    public function ensure_sheet_exists() {
        if (!$this->sheet_id) {
            // Crear nuevo spreadsheet
            return $this->create_spreadsheet();
        }
        
        // Verificar si existe
        try {
            $sheet_info = $this->get_spreadsheet_info();
            return array('success' => true, 'sheet_id' => $this->sheet_id, 'action' => 'verified');
        } catch (Exception $e) {
            if (strpos($e->getMessage(), '404') !== false) {
                // Sheet no existe, crear uno nuevo
                return $this->create_spreadsheet();
            }
            throw $e;
        }
    }
    
    /**
     * Crear nuevo spreadsheet
     */
    private function create_spreadsheet() {
        $token = $this->get_access_token();
        $sheet_names = get_option('wpgss_sheet_names', array('clients' => 'clientes', 'newsletter' => 'boletin'));
        
        $spreadsheet_data = array(
            'properties' => array(
                'title' => 'WP Google Sheets Sync - ' . get_bloginfo('name')
            ),
            'sheets' => array(
                array(
                    'properties' => array(
                        'title' => $sheet_names['clients']
                    )
                ),
                array(
                    'properties' => array(
                        'title' => $sheet_names['newsletter']
                    )
                )
            )
        );
        
        $response = wp_remote_post('https://sheets.googleapis.com/v4/spreadsheets', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($spreadsheet_data),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            throw new Exception('Failed to create spreadsheet: ' . $response->get_error_message());
        }
        
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        if (isset($body['error'])) {
            throw new Exception('Spreadsheet creation error: ' . $body['error']['message']);
        }
        
        $new_sheet_id = $body['spreadsheetId'];
        
        // Guardar el nuevo Sheet ID
        update_option('wpgss_sheet_id', $new_sheet_id);
        $this->sheet_id = $new_sheet_id;
        
        return array(
            'success' => true,
            'sheet_id' => $new_sheet_id,
            'action' => 'created',
            'url' => 'https://docs.google.com/spreadsheets/d/' . $new_sheet_id
        );
    }
    
    /**
     * Obtener información del spreadsheet
     */
    public function get_spreadsheet_info() {
        $token = $this->get_access_token();
        
        $response = wp_remote_get(
            'https://sheets.googleapis.com/v4/spreadsheets/' . $this->sheet_id,
            array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token
                ),
                'timeout' => 30
            )
        );
        
        if (is_wp_error($response)) {
            throw new Exception('Failed to get spreadsheet info: ' . $response->get_error_message());
        }
        
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            throw new Exception('Spreadsheet not found (HTTP ' . $code . ')');
        }
        
        return json_decode(wp_remote_retrieve_body($response), true);
    }
    
    /**
     * Agregar datos a una hoja específica - CORREGIDO
     */
    public function append_data($sheet_name, $data) {
        if (empty($data) || !is_array($data)) {
            throw new Exception('Invalid data provided');
        }
        
        $token = $this->get_access_token();
        
        // Determinar si usar modo test
        $test_mode = get_option('wpgss_test_mode', false);
        if ($test_mode) {
            $sheet_name = $sheet_name . '_TEST';
            // Crear hoja de test si no existe
            $this->ensure_test_sheet_exists($sheet_name);
        }
        
        // ✅ CORREGIDO: Usar rango simple que funciona con hojas vacías
        $range = $sheet_name . '!A:A';
        
        $request_body = array(
            'values' => $data,
            'majorDimension' => 'ROWS'
        );
        
        $url = sprintf(
            'https://sheets.googleapis.com/v4/spreadsheets/%s/values/%s:append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS',
            $this->sheet_id,
            urlencode($range)
        );
        
        error_log('[WPGSS API] Sending data to: ' . $url);
        error_log('[WPGSS API] Data: ' . json_encode($data));
        
        $response = wp_remote_post($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($request_body),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            throw new Exception('Failed to append data: ' . $response->get_error_message());
        }
        
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        error_log('[WPGSS API] Response code: ' . $code);
        error_log('[WPGSS API] Response body: ' . json_encode($body));
        
        if ($code !== 200) {
            $error_message = isset($body['error']['message']) ? $body['error']['message'] : 'Unknown error';
            throw new Exception('Google Sheets API error: ' . $error_message . ' (HTTP ' . $code . ')');
        }
        
        return $body;
    }
    
    /**
     * Crear hoja de test si no existe
     */
    private function ensure_test_sheet_exists($sheet_name) {
        try {
            $sheet_info = $this->get_spreadsheet_info();
            
            // Verificar si la hoja ya existe
            foreach ($sheet_info['sheets'] as $sheet) {
                if ($sheet['properties']['title'] === $sheet_name) {
                    return; // Ya existe
                }
            }
            
            // Crear la hoja de test
            $this->create_worksheet($sheet_name);
            
        } catch (Exception $e) {
            error_log('[WPGSS] Error ensuring test sheet exists: ' . $e->getMessage());
        }
    }
    
    /**
     * Crear nueva hoja dentro del spreadsheet
     */
    private function create_worksheet($sheet_name) {
        $token = $this->get_access_token();
        
        $request_body = array(
            'requests' => array(
                array(
                    'addSheet' => array(
                        'properties' => array(
                            'title' => $sheet_name
                        )
                    )
                )
            )
        );
        
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . $this->sheet_id . ':batchUpdate';
        
        $response = wp_remote_post($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($request_body),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            throw new Exception('Failed to create worksheet: ' . $response->get_error_message());
        }
        
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $error_message = isset($body['error']['message']) ? $body['error']['message'] : 'Unknown error';
            throw new Exception('Failed to create worksheet: ' . $error_message);
        }
    }
    
    /**
     * Probar conexión con Google Sheets - MEJORADO
     */
    public function test_connection() {
        try {
            // Verificar credenciales
            if (!$this->credentials) {
                return array(
                    'success' => false,
                    'message' => 'Google credentials not configured'
                );
            }
            
            // Obtener token
            $token = $this->get_access_token();
            
            // Verificar/crear spreadsheet
            $sheet_result = $this->ensure_sheet_exists();
            
            // ✅ MEJORADO: Hacer una prueba de escritura real
            $test_data = array(
                array('Test Connection', current_time('mysql'), 'Sistema funcionando')
            );
            
            $sheet_names = get_option('wpgss_sheet_names', array('clients' => 'clientes', 'newsletter' => 'boletin'));
            $result = $this->append_data($sheet_names['clients'], $test_data);
            
            return array(
                'success' => true,
                'message' => 'Conexión exitosa. Datos de prueba enviados.',
                'sheet_info' => $sheet_result,
                'test_data_sent' => true,
                'api_response' => $result
            );
            
        } catch (Exception $e) {
            error_log('[WPGSS] Test connection error: ' . $e->getMessage());
            return array(
                'success' => false,
                'message' => $e->getMessage()
            );
        }
    }
    
    /**
     * Limpiar cache del token
     */
    public function clear_token_cache() {
        delete_transient('wpgss_access_token');
    }
    
    /**
     * Validar formato de Sheet ID
     */
    public static function validate_sheet_id($sheet_id) {
        // Google Sheets ID tiene 44 caracteres alfanuméricos y algunos símbolos
        return preg_match('/^[a-zA-Z0-9-_]{40,}$/', $sheet_id);
    }
    
    /**
     * Extraer Sheet ID de una URL completa
     */
    public static function extract_sheet_id_from_url($url) {
        preg_match('/\/spreadsheets\/d\/([a-zA-Z0-9-_]+)/', $url, $matches);
        return isset($matches[1]) ? $matches[1] : false;
    }
    
    /**
     * Procesar datos en lotes para evitar límites de API
     */
    public function batch_append_data($sheet_name, $data_batches, $batch_size = 100) {
        $results = array();
        $chunks = array_chunk($data_batches, $batch_size);
        
        foreach ($chunks as $chunk) {
            try {
                $result = $this->append_data($sheet_name, $chunk);
                $results[] = array(
                    'success' => true,
                    'rows_added' => count($chunk),
                    'result' => $result
                );
                
                // Pausa pequeña entre lotes para evitar rate limiting
                usleep(200000); // 200ms
                
            } catch (Exception $e) {
                $results[] = array(
                    'success' => false,
                    'error' => $e->getMessage(),
                    'rows_attempted' => count($chunk)
                );
                
                // Si hay error, pausar más tiempo antes del siguiente lote
                sleep(1);
            }
        }
        
        return $results;
    }
    
    /**
     * Obtener estadísticas de uso de la API
     */
    public function get_api_usage_stats() {
        $stats = get_transient('wpgss_api_stats');
        if (!$stats) {
            $stats = array(
                'requests_today' => 0,
                'last_request' => null,
                'errors_today' => 0
            );
        }
        
        return $stats;
    }
    
    /**
     * Registrar uso de la API
     */
    public function log_api_usage($success = true) {
        $stats = $this->get_api_usage_stats();
        
        $today = date('Y-m-d');
        $last_date = $stats['last_request'] ? date('Y-m-d', strtotime($stats['last_request'])) : null;
        
        // Reset contador si es un nuevo día
        if ($last_date !== $today) {
            $stats['requests_today'] = 0;
            $stats['errors_today'] = 0;
        }
        
        $stats['requests_today']++;
        $stats['last_request'] = current_time('mysql');
        
        if (!$success) {
            $stats['errors_today']++;
        }
        
        set_transient('wpgss_api_stats', $stats, DAY_IN_SECONDS);
    }
}
            