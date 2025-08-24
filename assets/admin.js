/* 
Archivo: assets/admin.js 
JavaScript para el panel de administración con debug mejorado
*/

jQuery(document).ready(function($) {
    
    // Manejar test de sincronización
    $('#wpgss-test-sync').on('click', function(e) {
        e.preventDefault();
        
        var $button = $(this);
        var $result = $('#wpgss-test-result');
        
        // Mostrar loading
        $button.prop('disabled', true).text('Probando...');
        $result.hide();
        
        $.ajax({
            url: wpgss_ajax.url,
            type: 'POST',
            data: {
                action: 'wpgss_test_sync',
                nonce: wpgss_ajax.nonce
            },
            success: function(response) {
                $result.show();
                
                console.log('Test sync response:', response); // Debug
                
                if (response.success) {
                    var message = '<div class="notice notice-success"><p><strong>✓ Conexión exitosa!</strong><br>' + 
                                response.data.message + '<br>';
                    
                    if (response.data.sheet_info) {
                        message += 'Sheet ID: ' + response.data.sheet_info.sheet_id + '<br>';
                        if (response.data.sheet_info.url) {
                            message += '<a href="' + response.data.sheet_info.url + '" target="_blank">Ver Google Sheet</a><br>';
                        }
                    }
                    
                    message += '</p></div>';
                    $result.html(message);
                } else {
                    var errorMsg = response.data ? response.data.message : response.message;
                    $result.html('<div class="notice notice-error"><p><strong>✗ Error de conexión:</strong><br>' + 
                                errorMsg + '</p></div>');
                }
            },
            error: function(xhr, status, error) {
                console.error('AJAX Error:', xhr, status, error); // Debug
                $result.show().html('<div class="notice notice-error"><p><strong>✗ Error AJAX:</strong><br>' + 
                                   error + '<br>Status: ' + status + '</p></div>');
            },
            complete: function() {
                $button.prop('disabled', false).text('Probar Sincronización');
            }
        });
    });
    
    // Botón para forzar procesamiento de cola
    $('<button type="button" id="wpgss-force-sync" class="button" style="margin-left: 10px;">Procesar Cola Ahora</button>')
        .insertAfter('#wpgss-test-sync')
        .on('click', function(e) {
            e.preventDefault();
            
            var $button = $(this);
            var $result = $('#wpgss-test-result');
            
            $button.prop('disabled', true).text('Procesando...');
            
            $.ajax({
                url: wpgss_ajax.url,
                type: 'POST',
                data: {
                    action: 'wpgss_force_sync',
                    nonce: wpgss_ajax.nonce
                },
                success: function(response) {
                    $result.show();
                    
                    if (response.success) {
                        var data = response.data;
                        $result.html('<div class="notice notice-success"><p><strong>✓ Procesamiento completado!</strong><br>' +
                                    'Procesados: ' + data.processed + '<br>' +
                                    'Errores: ' + data.errors + '<br>' +
                                    'Total: ' + data.total + '</p></div>');
                    } else {
                        $result.html('<div class="notice notice-error"><p><strong>✗ Error:</strong><br>' + 
                                    response.data.message + '</p></div>');
                    }
                },
                error: function(xhr, status, error) {
                    $result.show().html('<div class="notice notice-error"><p><strong>✗ Error AJAX:</strong><br>' + 
                                       error + '</p></div>');
                },
                complete: function() {
                    $button.prop('disabled', false).text('Procesar Cola Ahora');
                }
            });
        });
    
    // Auto-extraer Sheet ID de URL
    $('input[name="sheet_id"]').on('paste blur', function() {
        var $input = $(this);
        var value = $input.val().trim();
        
        // Si parece una URL completa, extraer el ID
        if (value.includes('docs.google.com/spreadsheets')) {
            var match = value.match(/\/spreadsheets\/d\/([a-zA-Z0-9-_]+)/);
            if (match) {
                $input.val(match[1]);
                $input.after('<span class="wpgss-auto-extract">✓ ID extraído automáticamente</span>');
                setTimeout(function() {
                    $('.wpgss-auto-extract').fadeOut();
                }, 3000);
            }
        }
    });
    
    // Validar archivo JSON de credenciales
    $('input[name="google_credentials"]').on('change', function() {
        var file = this.files[0];
        var $input = $(this);
        
        if (file) {
            if (file.type !== 'application/json' && !file.name.endsWith('.json')) {
                alert('Por favor selecciona un archivo JSON válido');
                $input.val('');
                return;
            }
            
            // Validar contenido básico del JSON
            var reader = new FileReader();
            reader.onload = function(e) {
                try {
                    var json = JSON.parse(e.target.result);
                    
                    // Verificar campos requeridos
                    var required = ['client_email', 'private_key', 'project_id'];
                    var missing = [];
                    
                    required.forEach(function(field) {
                        if (!json[field]) {
                            missing.push(field);
                        }
                    });
                    
                    if (missing.length > 0) {
                        alert('El archivo JSON no contiene los campos requeridos: ' + missing.join(', '));
                        $input.val('');
                        return;
                    }
                    
                    // Mostrar confirmación
                    $input.after('<span class="wpgss-file-ok">✓ Archivo JSON válido (' + json.project_id + ')</span>');
                    setTimeout(function() {
                        $('.wpgss-file-ok').fadeOut();
                    }, 5000);
                    
                } catch (error) {
                    alert('Error al leer el archivo JSON: ' + error.message);
                    $input.val('');
                }
            };
            reader.readAsText(file);
        }
    });
    
    // Confirmación para cambios críticos
    $('form').on('submit', function() {
        var hasCredentials = $('input[name="google_credentials"]').val();
        var sheetId = $('input[name="sheet_id"]').val();
        
        if (hasCredentials || sheetId) {
            return confirm('¿Estás seguro de que quieres actualizar la configuración de Google Sheets? ' +
                          'Esto puede afectar la sincronización en curso.');
        }
    });
    
    // Auto-refresh de logs cada 30 segundos (solo en la pestaña de logs)
    if (window.location.href.includes('tab=logs')) {
        setInterval(function() {
            // Solo hacer refresh si la página está visible
            if (!document.hidden) {
                location.reload();
            }
        }, 30000);
    }
    
    // Expandir detalles de error en logs
    $('.wpgss-error-detail').on('click', function() {
        $(this).next('.wpgss-error-full').toggle();
    });
    
    // Tooltip para ayuda
    $('.wpgss-help-tip').tooltip({
        content: function() {
            return $(this).attr('title');
        },
        position: {
            my: "left+15 center",
            at: "right center"
        }
    });
    
    // Validación en tiempo real del intervalo de sincronización
    $('select[name="sync_interval"]').on('change', function() {
        var interval = $(this).val();
        var warning = '';
        
        if (interval === 'fifteen_minutes') {
            warning = 'Nota: Intervalos muy frecuentes pueden consumir más cuota de API de Google.';
        }
        
        $('.sync-interval-warning').remove();
        if (warning) {
            $(this).after('<p class="sync-interval-warning description" style="color: orange;">' + warning + '</p>');
        }
    });
    
    // Agregar campos de mapeo dinámicamente
    $('.wpgss-add-mapping').on('click', function() {
        var $container = $(this).siblings('.wpgss-mapping-container');
        var type = $(this).data('type');
        var count = $container.find('.wpgss-mapping-row').length;
        
        var $newRow = $('<tr class="wpgss-mapping-row">' +
                       '<td><input type="text" name="' + type + '_mapping_field[]" placeholder="Campo fuente" /></td>' +
                       '<td><input type="text" name="' + type + '_mapping_column[]" placeholder="Columna Sheet" /></td>' +
                       '<td><button type="button" class="wpgss-remove-mapping button-link-delete">Eliminar</button></td>' +
                       '</tr>');
        
        $container.append($newRow);
    });
    
    // Eliminar campos de mapeo
    $(document).on('click', '.wpgss-remove-mapping', function() {
        $(this).closest('.wpgss-mapping-row').remove();
    });
    
    // Previsualización de datos antes del envío
    $('.wpgss-preview-data').on('click', function() {
        var mappingData = {};
        var type = $(this).data('type');
        
        // Recopilar mapeo actual
        $('input[name^="' + type + '_mapping"]').each(function() {
            var name = $(this).attr('name');
            var field = name.replace(type + '_mapping[', '').replace(']', '');
            mappingData[field] = $(this).val();
        });
        
        // Mostrar preview en modal
        $('#wpgss-preview-modal .mapping-preview').html(JSON.stringify(mappingData, null, 2));
        $('#wpgss-preview-modal').show();
    });
    
    // Cerrar modal
    $('.wpgss-modal-close').on('click', function() {
        $('.wpgss-modal').hide();
    });
    
    // Click fuera del modal para cerrar
    $('.wpgss-modal').on('click', function(e) {
        if (e.target === this) {
            $(this).hide();
        }
    });
    
});
