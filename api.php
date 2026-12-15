<?php
/**
 * api.php
 * API REST para la aplicación Android (Flutter) y Web de Control de Combustible.
 * Conectada a la base de datos y sistema de usuarios y roles de Moratalla-Murcia-2026.
 * Compatible con PHP 5.6, 7.x y 8.x.
 *
 * REGLA ESTRICTA DE PROTECCIÓN DE DATOS:
 * - Prohibido ejecutar DELETE, DROP, TRUNCATE o alterar registros de otras tablas.
 * - La tabla `users` se consulta en modo SOLO LECTURA para autenticación y rol (`admin` / `editor`).
 * - Todas las bajas en `veh_vehiculos` y `veh_repostajes` usan borrado lógico (`activo = 0`).
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/src/FuelCalculator.php';
require_once __DIR__ . '/src/FuelMailer.php';

try {
    $pdo = getVehDB();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'error'   => 'Error de conexión a la base de datos: ' . $e->getMessage()
    ));
    exit;
}

// Leer cuerpo JSON si se envía
$rawInput = file_get_contents('php://input');
$jsonBody = array();
if (!empty($rawInput)) {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

/**
 * Obtiene un valor de un array con fallback (compatible PHP 5.6+)
 */
function arr_get(array $arr, $key, $default = null) {
    return isset($arr[$key]) ? $arr[$key] : $default;
}

/**
 * Sanitiza una ruta relativa de foto de repostaje (uploads/tickets/, uploads/surtidores/ o uploads/odometros/).
 */
function sanitizeRepostajeFotoPath($path) {
    $path = trim((string)$path);
    if ($path === '') return null;
    $path = str_replace('\\', '/', $path);
    if (strpos($path, '..') !== false) return null;
    if (!preg_match('#^uploads/(tickets|surtidores|odometros)/[A-Za-z0-9_.\-]+$#', $path)) {
        return null;
    }
    return $path;
}

/**
 * Guarda una foto subida (multipart $_FILES o base64) en uploads/tickets/, uploads/surtidores/ o uploads/odometros/.
 */
function saveUploadedRepostajeFoto($tipo, $fileInfo = null, $base64Data = '') {
    if ($tipo === 'odometro') {
        $subDir = 'odometros';
    } elseif ($tipo === 'surtidor') {
        $subDir = 'surtidores';
    } else {
        $subDir = 'tickets';
    }
    $relDir = 'uploads/' . $subDir;
    $absDir = __DIR__ . '/' . $relDir;
    if (!is_dir($absDir)) {
        if (!@mkdir($absDir, 0755, true)) {
            throw new Exception('No se pudo crear el directorio de subida.');
        }
    }

    $allowedExts = array('jpg', 'jpeg', 'png', 'webp');
    $ext = 'jpg';
    $binary = null;

    if ($fileInfo && isset($fileInfo['tmp_name']) && is_uploaded_file($fileInfo['tmp_name'])) {
        if (!empty($fileInfo['error']) && (int)$fileInfo['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('Error al subir el archivo (código ' . (int)$fileInfo['error'] . ').');
        }
        if (isset($fileInfo['size']) && (int)$fileInfo['size'] > 12 * 1024 * 1024) {
            throw new Exception('La imagen supera el tamaño máximo permitido (12 MB).');
        }
        $origExt = strtolower(pathinfo(isset($fileInfo['name']) ? $fileInfo['name'] : 'foto.jpg', PATHINFO_EXTENSION));
        if (in_array($origExt, $allowedExts, true)) {
            $ext = ($origExt === 'jpeg') ? 'jpg' : $origExt;
        }
        $binary = file_get_contents($fileInfo['tmp_name']);
    } elseif ($base64Data !== '') {
        if (preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/i', $base64Data, $m)) {
            $ext = strtolower($m[1]);
            if ($ext === 'jpeg') $ext = 'jpg';
            $base64Data = $m[2];
        }
        $binary = base64_decode($base64Data);
    }

    if ($binary === false || $binary === null || strlen($binary) < 64) {
        throw new Exception('No se recibió una imagen válida.');
    }
    if (strlen($binary) > 12 * 1024 * 1024) {
        throw new Exception('La imagen supera el tamaño máximo permitido (12 MB).');
    }

    // Validar que realmente sea una imagen
    if (function_exists('getimagesizefromstring')) {
        $imgInfo = @getimagesizefromstring($binary);
        if (!$imgInfo) {
            throw new Exception('El archivo no es una imagen válida.');
        }
    }

    if ($tipo === 'odometro') {
        $prefix = 'odo_';
    } elseif ($tipo === 'surtidor') {
        $prefix = 'sur_';
    } else {
        $prefix = 'tkt_';
    }
    $filename = $prefix . date('Ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 8) . '.' . $ext;
    $absPath = $absDir . '/' . $filename;
    if (file_put_contents($absPath, $binary) === false) {
        throw new Exception('No se pudo guardar la imagen en el servidor.');
    }

    return $relDir . '/' . $filename;
}

/**
 * Obtiene la clave API de Gemini desde .env o desde la tabla compartida `settings` (`gemini_api_key_enc`) de moratalla-murcia.com.
 */
function getSharedGeminiApiKey(PDO $pdo = null) {
    $apiKey = trim((string)veh_env('GEMINI_API_KEY', ''));
    if ($apiKey !== '') {
        return $apiKey;
    }
    if ($pdo !== null) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM `settings` WHERE setting_key = 'gemini_api_key_enc' LIMIT 1");
            $stmt->execute();
            $enc = $stmt->fetchColumn();
            if (!empty($enc)) {
                $dec = class_exists('FuelMailer') ? FuelMailer::decryptSetting($enc) : '';
                if ($dec !== '') {
                    return trim($dec);
                }
            }
        } catch (Exception $e) {}
    }
    return '';
}

/**
 * Extrae datos de factura/surtidor/odómetro usando Gemini Vision si GEMINI_API_KEY está configurada.
 */
function extractRepostajeWithGemini($tipo, $binary, $mimeType = 'image/jpeg', PDO $pdo = null) {
    $apiKey = getSharedGeminiApiKey($pdo);
    if ($apiKey === '') {
        return array('available' => false);
    }
    if (!function_exists('curl_init')) {
        return array('available' => false);
    }

    $model = veh_env('GEMINI_MODEL', 'gemini-2.5-flash');
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($model) . ':generateContent?key=' . urlencode($apiKey);

    if ($tipo === 'odometro') {
        $prompt = "Analiza esta fotografía del cuadro de instrumentos / odómetro de un vehículo. "
                . "Extrae el kilometraje total actual (número de kilómetros del odómetro, NO el parcial/trip ni la hora ni las revoluciones). "
                . "Responde ÚNICAMENTE con un JSON válido con esta estructura: "
                . "{\"km_odometro\": number_or_null, \"confianza\": \"alta\"|\"media\"|\"baja\"}";
    } else {
        $prompt = "Analiza esta fotografía (puede estar rotada 90° o 180°) que puede ser una FACTURA/TICKET de combustible o una foto del MARCADOR DE UN SURTIDOR de gasolina/diésel. "
                . "Extrae los datos del repostaje con precisión numérica (verifica que litros * precio_litro ≈ importe_total; si el precio en el surtidor está en céntimos/peniques por litro como 212.9 o 99.9, conviértelo a euros/unidad dividiendo entre 100, ej. 2.129 o 0.999). "
                . "MUY IMPORTANTE: ignora importes de preautorización o predeterminados ('Predeterm', 'Importe preautorizado', 'Diferencia') y NO uses 'Total sin IVA' ni 'Base imponible' como importe_total (el importe_total es siempre el total con IVA / 'Importe' / 'Importe suministrado' / 'Total factura'). "
                . "Si es una factura o ticket, extrae también los datos de la estación de servicio emisora en la cabecera (NO los datos del bloque 'CLIENTE'). "
                . "Responde ÚNICAMENTE con un JSON válido (sin markdown) con esta estructura exacta: "
                . "{\"tipo_origen\": \"factura\"|\"surtidor\", "
                . "\"fecha\": \"YYYY-MM-DD\"_or_null, "
                . "\"litros\": number_or_null, "
                . "\"precio_litro\": number_or_null, "
                . "\"importe_total\": number_or_null, "
                . "\"combustible\": string_or_null, "
                . "\"num_factura\": string_or_null, "
                . "\"estacion\": {\"nombre\": string_or_null, \"marca\": string_or_null, \"cif\": string_or_null, \"direccion\": string_or_null, \"localidad\": string_or_null, \"telefono\": string_or_null}}";
    }

    $payload = array(
        'contents' => array(
            array(
                'parts' => array(
                    array('text' => $prompt),
                    array(
                        'inline_data' => array(
                            'mime_type' => $mimeType,
                            'data'      => base64_encode($binary),
                        )
                    )
                )
            )
        ),
        'generationConfig' => array(
            'temperature'      => 0.1,
            'responseMimeType' => 'application/json',
        )
    );

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        return array('available' => true, 'success' => false, 'error' => 'Error HTTP ' . $httpCode . ' en Gemini API');
    }

    $decoded = json_decode($resp, true);
    $text = '';
    if (isset($decoded['candidates'][0]['content']['parts'][0]['text'])) {
        $text = trim($decoded['candidates'][0]['content']['parts'][0]['text']);
    }
    $text = preg_replace('/^```json\s*|\s*```$/i', '', $text);
    $data = json_decode($text, true);
    if (!is_array($data)) {
        return array('available' => true, 'success' => false, 'error' => 'Respuesta JSON inválida de Gemini');
    }

    return array('available' => true, 'success' => true, 'data' => $data);
}

/**
 * Busca características técnicas de un aditivo de combustible usando Gemini (con Google Search Grounding)
 * o fallback a búsqueda web pública si no hay clave de IA configurada.
 */
function lookupAditivoWithGeminiAndWeb($query, PDO $pdo = null) {
    $query = trim((string)$query);
    if ($query === '') {
        return array('success' => false, 'error' => 'Indica el nombre o marca del aditivo a buscar.');
    }

    $webSearchUrl = 'https://www.google.com/search?q=' . urlencode($query . ' aditivo combustible ficha tecnica dosis');
    $apiKey = getSharedGeminiApiKey($pdo);

    if ($apiKey !== '' && function_exists('curl_init')) {
        $models = array_values(array_unique(array_filter(array(
            trim((string)veh_env('GEMINI_MODEL', '')),
            'gemini-2.5-flash',
            'gemini-2.0-flash',
            'gemini-2.5-pro',
            'gemini-1.5-flash-latest',
        ))));

        // Si los modelos por defecto fallan con 404, consultar dinámicamente ListModels
        $discoverModels = function() use ($apiKey) {
            $listUrl = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($apiKey);
            $ch = curl_init($listUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($resp === false || $code < 200 || $code >= 300) {
                return array();
            }
            $json = json_decode($resp, true);
            $found = array();
            if (isset($json['models']) && is_array($json['models'])) {
                foreach ($json['models'] as $m) {
                    $name = isset($m['name']) ? (string)$m['name'] : '';
                    $methods = isset($m['supportedGenerationMethods']) && is_array($m['supportedGenerationMethods']) ? $m['supportedGenerationMethods'] : array();
                    if (strpos($name, 'models/') === 0) {
                        $name = substr($name, 7);
                    }
                    if ($name === '' || !in_array('generateContent', $methods, true)) continue;
                    if (stripos($name, 'gemini') === false) continue;
                    if (stripos($name, 'embedding') !== false || stripos($name, 'tts') !== false || stripos($name, 'imagen') !== false || stripos($name, 'robotics') !== false) continue;
                    $found[] = $name;
                }
            }
            // Priorizar modelos flash recientes
            usort($found, function($a, $b) {
                $aFlash = (stripos($a, 'flash') !== false) ? 0 : 1;
                $bFlash = (stripos($b, 'flash') !== false) ? 0 : 1;
                if ($aFlash !== $bFlash) return $aFlash - $bFlash;
                return strcmp($b, $a);
            });
            return array_slice($found, 0, 5);
        };

        $prompt = "Busca y analiza las características técnicas reales del siguiente aditivo para combustible: \"{$query}\".\n"
                . "Convierte TODAS las unidades al Sistema Internacional: 'L' (litros) para líquidos o 'kg' (kilogramos) para sólidos/polvos.\n"
                . "Calcula 'dosis_por_litro' como la cantidad de aditivo (en 'L' o 'kg') necesaria por cada 1 litro de combustible "
                . "(ejemplo: si un bote de 250 ml = 0.25 L trata 50 L de diésel, dosis_por_litro = 0.25 / 50 = 0.005).\n"
                . "Responde ÚNICAMENTE con un JSON válido (sin texto adicional ni bloques markdown) con esta estructura exacta:\n"
                . "{\n"
                . "  \"nombre\": string,\n"
                . "  \"marca\": string_or_empty,\n"
                . "  \"unidad\": \"L\"|\"kg\",\n"
                . "  \"dosis_por_litro\": number_or_null,\n"
                . "  \"cantidad_envase\": number_or_null,\n"
                . "  \"precio_envase\": number_or_null,\n"
                . "  \"componentes\": string_or_empty,\n"
                . "  \"descripcion\": string_or_empty,\n"
                . "  \"caracteristicas\": string_or_empty,\n"
                . "  \"fuente_info\": string_or_empty\n"
                . "}";

        $attempts = array(true, false); // 1º con Google Search Grounding, 2º fallback sin tools
        $lastError = '';
        $triedModels = array();
        $tryModelList = function($modelList) use (&$triedModels, &$lastError, $attempts, $apiKey, $prompt, $webSearchUrl) {
            foreach ($modelList as $model) {
                if (isset($triedModels[$model])) continue;
                $triedModels[$model] = true;
                $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($model) . ':generateContent?key=' . urlencode($apiKey);
                foreach ($attempts as $useSearch) {
                    $payload = array(
                        'contents' => array(
                            array('parts' => array(array('text' => $prompt)))
                        ),
                        'generationConfig' => array(
                            'temperature' => 0.1,
                        ),
                    );
                    if ($useSearch) {
                        $payload['tools'] = array(array('google_search' => new stdClass()));
                    } else {
                        $payload['generationConfig']['responseMimeType'] = 'application/json';
                    }

                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
                    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
                    $resp = curl_exec($ch);
                    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
                        $errDetail = '';
                        if (is_string($resp) && $resp !== '') {
                            $errJson = json_decode($resp, true);
                            if (isset($errJson['error']['message'])) {
                                $errDetail = ' (' . $errJson['error']['message'] . ')';
                            }
                        }
                        $lastError = 'Error HTTP ' . $httpCode . ' en Gemini API [' . $model . ']' . $errDetail;
                        if ($httpCode === 404) {
                            break; // Probar siguiente modelo
                        }
                        continue;
                    }

                    $decoded = json_decode($resp, true);
                    $text = '';
                    if (isset($decoded['candidates'][0]['content']['parts'][0]['text'])) {
                        $text = trim($decoded['candidates'][0]['content']['parts'][0]['text']);
                    }
                    $text = preg_replace('/^```(?:json)?\s*|\s*```$/is', '', $text);
                    if (preg_match('/\{.*\}/s', $text, $m)) {
                        $text = $m[0];
                    }
                    $data = json_decode($text, true);
                    if (!is_array($data)) {
                        $lastError = 'Respuesta JSON inválida de Gemini [' . $model . ']';
                        continue;
                    }

                    $groundingUrls = array();
                    if (isset($decoded['candidates'][0]['groundingMetadata']['groundingChunks']) && is_array($decoded['candidates'][0]['groundingMetadata']['groundingChunks'])) {
                        foreach ($decoded['candidates'][0]['groundingMetadata']['groundingChunks'] as $chunk) {
                            if (isset($chunk['web']['uri'])) {
                                $groundingUrls[] = $chunk['web']['uri'];
                            }
                        }
                    }
                    if (!empty($groundingUrls) && empty($data['fuente_info'])) {
                        $data['fuente_info'] = implode(', ', array_slice(array_unique($groundingUrls), 0, 3));
                    } elseif (empty($data['fuente_info'])) {
                        $data['fuente_info'] = $useSearch ? 'IA + Búsqueda Internet (Gemini ' . $model . ')' : 'IA (Gemini ' . $model . ')';
                    }

                    return array(
                        'success'        => true,
                        'engine'         => $useSearch ? 'gemini_search' : 'gemini',
                        'model'          => $model,
                        'data'           => $data,
                        'web_search_url' => $webSearchUrl,
                    );
                }
            }
            return null;
        };

        $resLookup = $tryModelList($models);
        if ($resLookup !== null) {
            return $resLookup;
        }
        $discovered = $discoverModels();
        if (!empty($discovered)) {
            $resLookup = $tryModelList($discovered);
            if ($resLookup !== null) {
                return $resLookup;
            }
        }

        return array(
            'success'        => false,
            'error'          => $lastError ?: 'No se pudo consultar la IA.',
            'web_search_url' => $webSearchUrl,
        );
    }

    // Fallback sin GEMINI_API_KEY: consulta ligera en DuckDuckGo Instant Answer + enlace directo a búsqueda web
    $ddgAbstract = '';
    $ddgUrl = '';
    if (function_exists('curl_init')) {
        $ddgEndpoint = 'https://api.duckduckgo.com/?q=' . urlencode($query) . '&format=json&no_html=1&skip_disambig=1';
        $ch = curl_init($ddgEndpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'ControlCombustible/1.0');
        $ddgResp = curl_exec($ch);
        $ddgCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ddgResp !== false && $ddgCode >= 200 && $ddgCode < 300) {
            $ddgJson = json_decode($ddgResp, true);
            if (is_array($ddgJson)) {
                $ddgAbstract = trim((string)(isset($ddgJson['AbstractText']) ? $ddgJson['AbstractText'] : ''));
                $ddgUrl = trim((string)(isset($ddgJson['AbstractURL']) ? $ddgJson['AbstractURL'] : ''));
            }
        }
    }

    return array(
        'success'        => $ddgAbstract !== '',
        'no_ai_key'      => true,
        'engine'         => 'web_fallback',
        'error'          => $ddgAbstract === '' ? 'GEMINI_API_KEY no configurada en el servidor. Puedes usar el botón "Buscar en Google" para consultar la ficha técnica.' : null,
        'data'           => $ddgAbstract !== '' ? array(
            'nombre'          => $query,
            'descripcion'     => $ddgAbstract,
            'caracteristicas' => $ddgAbstract,
            'fuente_info'     => $ddgUrl !== '' ? $ddgUrl : 'DuckDuckGo',
        ) : null,
        'web_search_url' => $webSearchUrl,
    );
}

/**
 * Asegura la existencia de la columna aditiva `validado` en `users`
 * (1 = validado por defecto para usuarios existentes, 0 = pendiente, -1 = rechazado/baja).
 */
function ensureUsersValidationColumn(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'validado'");
        if ($stmt && !$stmt->fetch()) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `validado` TINYINT(1) NOT NULL DEFAULT 1");
        }
    } catch (Exception $e) {
        // Ignorar si no tiene permisos ALTER; los queries manejarán fallback
    }
}

/**
 * Garantiza de forma aditiva la existencia de `foto_surtidor_path` en `veh_repostajes`.
 */
function ensureRepostajeFotoSurtidorColumn(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `veh_repostajes` LIKE 'foto_surtidor_path'");
        if ($stmt && !$stmt->fetch()) {
            $pdo->exec("ALTER TABLE `veh_repostajes` ADD COLUMN `foto_surtidor_path` VARCHAR(255) NULL DEFAULT NULL AFTER `foto_ticket_path`");
        }
    } catch (Exception $e) {
        // Ignorar si no tiene permisos ALTER
    }
}

/**
 * Garantiza de forma aditiva la existencia de `con_remolque` en `veh_repostajes`.
 */
function ensureRepostajeRemolqueColumn(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `veh_repostajes` LIKE 'con_remolque'");
        if ($stmt && !$stmt->fetch()) {
            $pdo->exec("ALTER TABLE `veh_repostajes` ADD COLUMN `con_remolque` TINYINT(1) NOT NULL DEFAULT 0 AFTER `estacion_servicio`");
        }
    } catch (Exception $e) {
        // Ignorar si no tiene permisos ALTER
    }
}

/**
 * Garantiza de forma aditiva la tabla `veh_ocr_templates` para plantillas de zonas OCR aprendidas.
 */
function ensureOcrTemplatesTable(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `veh_ocr_templates` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `usuario_id` INT NOT NULL,
                `tipo` VARCHAR(20) NOT NULL DEFAULT 'factura',
                `nombre_formato` VARCHAR(120) NOT NULL,
                `keywords_json` TEXT NULL,
                `zones_json` TEXT NOT NULL,
                `activo` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) {
        // Ignorar si no tiene permisos CREATE
    }
}

/**
 * Garantiza de forma aditiva la tabla `veh_parametros` para parámetros del sistema.
 */
function ensureParametrosTable(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `veh_parametros` (
                `clave` VARCHAR(64) PRIMARY KEY,
                `valor` VARCHAR(255) NOT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) {
        // Ignorar si no tiene permisos CREATE
    }
}

/**
 * Obtiene los parámetros globales del sistema con valores por defecto seguros.
 */
function getSystemParametros(PDO $pdo) {
    ensureParametrosTable($pdo);
    $defaults = array(
        'inactividad_web_min' => 30,
        'inactividad_app_min' => 60,
        'tarea_dias_aviso'    => 15,
        'tarea_km_aviso'      => 1000,
    );
    try {
        $stmt = $pdo->query("SELECT clave, valor FROM `veh_parametros`");
        if ($stmt) {
            while ($r = $stmt->fetch()) {
                $k = $r['clave'];
                if (array_key_exists($k, $defaults)) {
                    $defaults[$k] = (int)$r['valor'];
                }
            }
        }
    } catch (Exception $e) {
        // Usar defaults
    }
    if ($defaults['inactividad_web_min'] < 1) $defaults['inactividad_web_min'] = 30;
    if ($defaults['inactividad_app_min'] < 1) $defaults['inactividad_app_min'] = 60;
    if ($defaults['tarea_dias_aviso'] < 0) $defaults['tarea_dias_aviso'] = 15;
    if ($defaults['tarea_km_aviso'] < 0) $defaults['tarea_km_aviso'] = 1000;
    return $defaults;
}

/**
 * Garantiza de forma aditiva las tablas `veh_mejoras_log` y `veh_mejoras_vistas`,
 * poblando el histórico inicial de mejoras si la tabla está vacía.
 */
function ensureMejorasTables(PDO $pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `veh_mejoras_log` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `fecha` DATE NOT NULL,
                `titulo` VARCHAR(160) NOT NULL,
                `descripcion` TEXT NOT NULL,
                `ambito` VARCHAR(20) NOT NULL DEFAULT 'ambos',
                `activo` TINYINT(1) NOT NULL DEFAULT 1,
                `eliminado` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `veh_mejoras_vistas` (
                `user_id` INT PRIMARY KEY,
                `last_seen_id` INT NOT NULL DEFAULT 0,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `veh_mejoras_log`")->fetchColumn();
        if ($cnt === 0) {
            $seed = array(
                array('2026-11-19', 'Parques móviles compartidos y conversión a euros', 'Gestión colaborativa de parques móviles entre usuarios y conversión automática de pesetas a euros en registros anteriores a 2001.', 'ambos'),
                array('2026-11-19', 'Papelera de recuperación y borrado seguro', 'Recuperación individual o masiva de vehículos y repostajes inactivos desde Papelera con protección de integridad.', 'ambos'),
                array('2026-11-19', 'Historial de mejoras antes de actualizar la App', 'Muestra las novedades acumuladas de GitHub Releases antes de descargar una nueva versión del APK.', 'app'),
                array('2026-11-20', 'Filtros por usuario y parque móvil', 'Filtrado rápido de vehículos, consumos y gráficas por usuario o parque móvil compartido.', 'ambos'),
                array('2026-11-23', 'Control de repostajes con remolque', 'Nuevo campo con_remolque en repostajes y filtro específico en listados, KPIs y cálculos de consumo.', 'ambos'),
                array('2026-11-23', 'Mejoras OCR en facturas complejas y 3 fotos', 'Soporte para tickets matriciales sin comas, facturas tipo Solred/preautorización, edición de estación detectada y subida/reprocesado de Factura, Surtidor y Odómetro.', 'ambos'),
                array('2026-11-23', 'Entrenador visual OCR y aviso de fiabilidad (<95%)', 'Permite marcar con ratón o toque las zonas exactas de cada campo para guardar formatos nuevos y avisa si la lectura no alcanza el 95% de acierto.', 'ambos'),
                array('2026-11-24', 'Cierre automático de sesión web por inactividad', 'Protección automática de la sesión web tras el tiempo configurado sin actividad.', 'web'),
                array('2026-11-24', 'Log de mejoras del último año y testigo de novedades', 'Nueva sección en Web y App con las mejoras del último año y testigo visual de novedades sin leer.', 'ambos'),
            );
            $stmtIns = $pdo->prepare("INSERT INTO `veh_mejoras_log` (fecha, titulo, descripcion, ambito, activo, eliminado) VALUES (?, ?, ?, ?, 1, 0)");
            foreach ($seed as $row) {
                $stmtIns->execute($row);
            }
        }

        // Mejoras incrementales idempotentes (sin duplicar si ya existen por título)
        $incrementalMejoras = array(
            array(
                '2026-11-25',
                'Gestión de aditivos de combustible con búsqueda IA/Internet',
                'Catálogo de aditivos en unidades SI (L/kg) con dosis por litro, precio y cantidad de envase, búsqueda de características por IA/Internet, selección múltiple en repostajes y control de desfases entre cantidad recomendada y real suministrada.',
                'web',
            ),
            array(
                '2026-11-25',
                'Ordenación alfabética de menús y submenús responsive',
                'Menús principales y submenús ordenados alfabéticamente en Web y App Android con adaptación responsive para pantallas pequeñas.',
                'ambos',
            ),
            array(
                '2026-11-25',
                'Gestión de aditivos de combustible en App Android',
                'Catálogo de aditivos con búsqueda IA/Internet, selección múltiple en repostajes, cálculo de dosis recomendada vs real y control de desfases en la App Android.',
                'app',
            ),
        );
        $stmtChkMej = $pdo->prepare("SELECT id FROM `veh_mejoras_log` WHERE titulo = ? LIMIT 1");
        $stmtInsMej = $pdo->prepare("INSERT INTO `veh_mejoras_log` (fecha, titulo, descripcion, ambito, activo, eliminado) VALUES (?, ?, ?, ?, 1, 0)");
        foreach ($incrementalMejoras as $mRow) {
            $stmtChkMej->execute(array($mRow[1]));
            if (!$stmtChkMej->fetch()) {
                $stmtInsMej->execute($mRow);
            }
        }
    } catch (Exception $e) {
        // Ignorar si no tiene permisos CREATE
    }
}

/**
 * Devuelve el número de mejoras activas del último año no vistas aún por el usuario y el ID más reciente.
 */
function getMejorasBadgeInfo(PDO $pdo, $userId) {
    ensureMejorasTables($pdo);
    $lastSeen = 0;
    $latestId = 0;
    $nuevas = 0;
    try {
        $stmtSeen = $pdo->prepare("SELECT last_seen_id FROM `veh_mejoras_vistas` WHERE user_id = ? LIMIT 1");
        $stmtSeen->execute(array((int)$userId));
        $rowSeen = $stmtSeen->fetch();
        if ($rowSeen) {
            $lastSeen = (int)$rowSeen['last_seen_id'];
        }
        $stmtStats = $pdo->prepare("
            SELECT
                COALESCE(MAX(id), 0) AS max_id,
                SUM(CASE WHEN id > ? THEN 1 ELSE 0 END) AS unread_count
            FROM `veh_mejoras_log`
            WHERE eliminado = 0 AND activo = 1 AND fecha >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)
              AND LOWER(titulo) NOT LIKE '%superusuario%'
              AND LOWER(descripcion) NOT LIKE '%superusuario%'
              AND LOWER(titulo) NOT LIKE '%superadmin%'
              AND LOWER(descripcion) NOT LIKE '%superadmin%'
        ");
        $stmtStats->execute(array($lastSeen));
        $stats = $stmtStats->fetch();
        if ($stats) {
            $latestId = (int)$stats['max_id'];
            $nuevas = (int)$stats['unread_count'];
        }
    } catch (Exception $e) {
        // Ignorar
    }
    return array(
        'mejoras_nuevas'   => $nuevas,
        'latest_mejora_id' => $latestId,
    );
}

/**
 * Autenticación contra la tabla `users` de Moratalla-Murcia-2026 (SOLO LECTURA)
 * utilizando el sistema de roles (`admin` tiene visión global de todos los vehículos;
 * otros roles gestionan únicamente sus propios vehículos).
 */
function authenticateMoratallaUser(PDO $pdo, array $jsonBody) {
    $username = isset($_SERVER['PHP_AUTH_USER']) ? $_SERVER['PHP_AUTH_USER'] : '';
    $password = isset($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] : '';

    if (!$username || !$password) {
        $authHeader = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if ($authHeader && preg_match('/Basic\s+(.*)$/i', $authHeader, $matches)) {
            $decoded = base64_decode($matches[1]);
            if (strpos($decoded, ':') !== false) {
                list($username, $password) = explode(':', $decoded, 2);
            }
        }
    }

    if (!$username || !$password) {
        $username = trim((string)arr_get($jsonBody, 'username', isset($_POST['username']) ? $_POST['username'] : ''));
        $password = (string)arr_get($jsonBody, 'password', isset($_POST['password']) ? $_POST['password'] : '');
    }

    if (!$username || !$password) {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        if (!empty($_SESSION['admin_id'])) {
            ensureUsersValidationColumn($pdo);
            $stmtSess = $pdo->prepare("SELECT id, username, email, role, acceso_sistema, es_superusuario, validado FROM `users` WHERE id = ? LIMIT 1");
            $stmtSess->execute(array((int)$_SESSION['admin_id']));
            $uSess = $stmtSess->fetch();
            if ($uSess) {
                $valSess = isset($uSess['validado']) ? (int)$uSess['validado'] : 1;
                if ($valSess === 0) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'Tu solicitud de registro está pendiente de validación por parte del superusuario.'));
                    exit;
                }
                if ($valSess < 0) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'Tu usuario no está autorizado o ha sido dado de baja.'));
                    exit;
                }
                $roleSess = isset($uSess['role']) ? $uSess['role'] : 'editor';
                $esSuperSess = !empty($uSess['es_superusuario']) || ($roleSess === 'admin' && !isset($uSess['es_superusuario']));
                $accSess = isset($uSess['acceso_sistema']) && $uSess['acceso_sistema'] !== '' ? $uSess['acceso_sistema'] : 'ambos';
                if (!$esSuperSess && $accSess === 'web') {
                    http_response_code(403);
                    echo json_encode(array(
                        'success' => false,
                        'error'   => 'Tu usuario tiene asignado acceso exclusivo a moratalla-murcia.com.'
                    ));
                    exit;
                }
                return array(
                    'id'             => (int)$uSess['id'],
                    'username'       => $uSess['username'],
                    'email'          => isset($uSess['email']) ? $uSess['email'] : '',
                    'role'           => $roleSess,
                    'acceso_sistema' => $esSuperSess ? 'ambos' : $accSess,
                    'is_admin'       => (bool)$esSuperSess,
                );
            }
        }

        http_response_code(401);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Credenciales requeridas (usuario de moratalla-murcia.com).'
        ));
        exit;
    }

    ensureUsersValidationColumn($pdo);
    $stmt = $pdo->prepare("SELECT id, username, email, password, role, acceso_sistema, es_superusuario, validado FROM `users` WHERE username = ? LIMIT 1");
    $stmt->execute(array($username));
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        http_response_code(401);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Usuario o contraseña de moratalla-murcia.com incorrectos.'
        ));
        exit;
    }

    $validado = isset($user['validado']) ? (int)$user['validado'] : 1;
    if ($validado === 0) {
        http_response_code(403);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Tu solicitud de registro está pendiente de validación por parte del superusuario.'
        ));
        exit;
    }
    if ($validado < 0) {
        http_response_code(403);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Tu solicitud de acceso ha sido rechazada o desactivada por el superusuario.'
        ));
        exit;
    }

    $role = isset($user['role']) ? $user['role'] : 'editor';
    $esSuper = !empty($user['es_superusuario']) || ($role === 'admin' && !isset($user['es_superusuario']));
    $accesoSistema = isset($user['acceso_sistema']) && $user['acceso_sistema'] !== '' ? $user['acceso_sistema'] : 'ambos';

    // Si no es superusuario y solo tiene asignado 'web', denegar acceso a la gestión de combustible
    if (!$esSuper && $accesoSistema === 'web') {
        http_response_code(403);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Tu usuario tiene asignado acceso exclusivo a moratalla-murcia.com. Solicita al superusuario la activación para Gestión de Combustible.'
        ));
        exit;
    }

    return array(
        'id'              => (int)$user['id'],
        'username'        => $user['username'],
        'email'           => isset($user['email']) ? $user['email'] : '',
        'role'            => $role,
        'acceso_sistema'  => $esSuper ? 'ambos' : $accesoSistema,
        'is_admin'        => (bool)$esSuper,
    );
}

function computeNextTaskTargets($tipo, $ultimaFecha, $ultimoKm, $periodoDias, $periodoKm)
{
    if ($tipo === 'unica') {
        return array(null, null);
    }
    $proximaFecha = null;
    $proximoKm    = null;

    if (($tipo === 'tiempo' || $tipo === 'ambos') && $periodoDias > 0) {
        $baseTs = !empty($ultimaFecha) ? strtotime($ultimaFecha) : time();
        if ($baseTs !== false) {
            $proximaFecha = date('Y-m-d', strtotime('+' . (int)$periodoDias . ' days', $baseTs));
        }
    }
    if (($tipo === 'kilometros' || $tipo === 'ambos') && $periodoKm > 0) {
        $baseKm = ($ultimoKm !== null && $ultimoKm !== '') ? (float)$ultimoKm : 0.0;
        $proximoKm = round($baseKm + (float)$periodoKm, 2);
    }

    return array($proximaFecha, $proximoKm);
}

/**
 * Construye la cláusula SQL de acceso a vehículos:
 * - Superusuario: todos los vehículos activos.
 * - Usuario estándar: vehículos propios (usuario_id) o pertenecientes a un Parque Móvil donde esté asignado.
 */
function buildVehicleAccessClause($alias, $userId, $isAdmin, array &$params)
{
    if ($isAdmin) {
        return '1=1';
    }
    $params[] = (int)$userId;
    $params[] = (int)$userId;
    return "({$alias}.usuario_id = ? OR {$alias}.parque_id IN (SELECT pu.parque_id FROM `veh_parque_usuarios` pu INNER JOIN `veh_parques` pq ON pq.id = pu.parque_id AND pq.activo = 1 WHERE pu.usuario_id = ? AND pu.activo = 1))";
}

/**
 * Construye la cláusula SQL combinada de acceso + filtro opcional por usuario o parque móvil.
 * - Superusuario: puede ver todo o filtrar por cualquier usuario o parque móvil.
 * - Usuario estándar: solo sus vehículos accesibles, pudiendo filtrar por su usuario o un parque móvil al que pertenezca.
 */
function buildVehicleScopeClause(PDO $pdo, $alias, $userId, $isAdmin, $filterUsuarioId, $filterParqueId, array &$params)
{
    $clause = buildVehicleAccessClause($alias, $userId, $isAdmin, $params);
    $filterParqueId = (int)$filterParqueId;
    $filterUsuarioId = (int)$filterUsuarioId;

    if ($filterParqueId > 0) {
        if (!userBelongsToParque($pdo, $filterParqueId, $userId, $isAdmin)) {
            http_response_code(403);
            echo json_encode(array('success' => false, 'error' => 'No tienes permisos para filtrar por ese parque móvil.'));
            exit;
        }
        $clause .= " AND {$alias}.parque_id = ?";
        $params[] = $filterParqueId;
    } elseif ($filterUsuarioId > 0) {
        if (!$isAdmin && $filterUsuarioId !== (int)$userId) {
            http_response_code(403);
            echo json_encode(array('success' => false, 'error' => 'No tienes permisos para ver vehículos de otro usuario.'));
            exit;
        }
        $clause .= " AND ({$alias}.usuario_id = ? OR {$alias}.parque_id IN (SELECT pu2.parque_id FROM `veh_parque_usuarios` pu2 INNER JOIN `veh_parques` pq2 ON pq2.id = pu2.parque_id AND pq2.activo = 1 WHERE pu2.usuario_id = ? AND pu2.activo = 1))";
        $params[] = $filterUsuarioId;
        $params[] = $filterUsuarioId;
    }

    return $clause;
}

function canAccessVehicle(PDO $pdo, $vehiculoId, $userId, $isAdmin)
{
    $params = array((int)$vehiculoId);
    $accessClause = buildVehicleAccessClause('v', $userId, $isAdmin, $params);
    $stmt = $pdo->prepare("SELECT v.id, v.usuario_id, v.parque_id, v.nombre FROM `veh_vehiculos` v WHERE v.id = ? AND v.activo = 1 AND {$accessClause} LIMIT 1");
    $stmt->execute($params);
    return $stmt->fetch();
}

function userBelongsToParque(PDO $pdo, $parqueId, $userId, $isAdmin)
{
    if ($parqueId <= 0) return false;
    if ($isAdmin) {
        $stmt = $pdo->prepare("SELECT id FROM `veh_parques` WHERE id = ? AND activo = 1 LIMIT 1");
        $stmt->execute(array((int)$parqueId));
        return (bool)$stmt->fetch();
    }
    $stmt = $pdo->prepare("
        SELECT pu.id
        FROM `veh_parque_usuarios` pu
        INNER JOIN `veh_parques` pq ON pq.id = pu.parque_id AND pq.activo = 1
        WHERE pu.parque_id = ? AND pu.usuario_id = ? AND pu.activo = 1
        LIMIT 1
    ");
    $stmt->execute(array((int)$parqueId, (int)$userId));
    return (bool)$stmt->fetch();
}

function getAccessibleParques(PDO $pdo, $userId, $isAdmin)
{
    if ($isAdmin) {
        $stmt = $pdo->query("
            SELECT pq.id, pq.nombre, pq.descripcion, pq.creado_por, pq.created_at,
                   (SELECT COUNT(*) FROM `veh_vehiculos` v WHERE v.parque_id = pq.id AND v.activo = 1) AS num_vehiculos
            FROM `veh_parques` pq
            WHERE pq.activo = 1
            ORDER BY pq.nombre ASC
        ");
        $parques = $stmt ? $stmt->fetchAll() : array();
    } else {
        $stmt = $pdo->prepare("
            SELECT pq.id, pq.nombre, pq.descripcion, pq.creado_por, pq.created_at,
                   (SELECT COUNT(*) FROM `veh_vehiculos` v WHERE v.parque_id = pq.id AND v.activo = 1) AS num_vehiculos
            FROM `veh_parques` pq
            INNER JOIN `veh_parque_usuarios` pu ON pu.parque_id = pq.id AND pu.activo = 1
            WHERE pq.activo = 1 AND pu.usuario_id = ?
            ORDER BY pq.nombre ASC
        ");
        $stmt->execute(array((int)$userId));
        $parques = $stmt->fetchAll();
    }

    if (empty($parques)) {
        return array();
    }

    $parqueIds = array();
    foreach ($parques as $pq) {
        $parqueIds[] = (int)$pq['id'];
    }
    $placeholders = implode(',', array_fill(0, count($parqueIds), '?'));
    $stmtMem = $pdo->prepare("
        SELECT pu.parque_id, pu.usuario_id, pu.rol_parque, u.username, u.email
        FROM `veh_parque_usuarios` pu
        INNER JOIN `users` u ON u.id = pu.usuario_id
        WHERE pu.activo = 1 AND pu.parque_id IN ($placeholders)
        ORDER BY u.username ASC
    ");
    $stmtMem->execute($parqueIds);
    $membersByParque = array();
    while ($m = $stmtMem->fetch()) {
        $pid = (int)$m['parque_id'];
        if (!isset($membersByParque[$pid])) {
            $membersByParque[$pid] = array();
        }
        $membersByParque[$pid][] = array(
            'usuario_id' => (int)$m['usuario_id'],
            'username'   => $m['username'],
            'email'      => isset($m['email']) ? $m['email'] : '',
            'rol_parque' => $m['rol_parque'],
        );
    }

    $stmtVeh = $pdo->prepare("
        SELECT v.id, v.parque_id, v.usuario_id, u.username AS propietario, v.nombre, v.matricula
        FROM `veh_vehiculos` v
        LEFT JOIN `users` u ON u.id = v.usuario_id
        WHERE v.activo = 1 AND v.parque_id IN ($placeholders)
        ORDER BY v.nombre ASC, v.id ASC
    ");
    $stmtVeh->execute($parqueIds);
    $vehsByParque = array();
    while ($vh = $stmtVeh->fetch()) {
        $pid = (int)$vh['parque_id'];
        if (!isset($vehsByParque[$pid])) {
            $vehsByParque[$pid] = array();
        }
        $vehsByParque[$pid][] = array(
            'id'          => (int)$vh['id'],
            'usuario_id'  => (int)$vh['usuario_id'],
            'propietario' => isset($vh['propietario']) ? $vh['propietario'] : '',
            'nombre'      => $vh['nombre'],
            'matricula'   => isset($vh['matricula']) ? $vh['matricula'] : '',
        );
    }

    foreach ($parques as &$pq) {
        $pid = (int)$pq['id'];
        $pq['id'] = $pid;
        $pq['num_vehiculos'] = (int)$pq['num_vehiculos'];
        $pq['miembros'] = isset($membersByParque[$pid]) ? $membersByParque[$pid] : array();
        $pq['vehiculos'] = isset($vehsByParque[$pid]) ? $vehsByParque[$pid] : array();
    }
    unset($pq);

    return $parques;
}

function getVehiculoTareasEnriched($pdo, $userId, $isAdmin, $vehiculoId = 0, $estadoFilter = 'todas', $filterUsuarioId = 0, $filterParqueId = 0)
{
    $sql = "
        SELECT vt.*, v.nombre AS vehiculo_nombre, v.matricula AS vehiculo_matricula,
               p.nombre AS proveedor_nombre, p.tipo AS proveedor_tipo,
               COALESCE((SELECT MAX(r.km_odometro) FROM `veh_repostajes` r WHERE r.vehiculo_id = vt.vehiculo_id AND r.activo = 1), v.km_iniciales, 0) AS km_actual
        FROM `veh_vehiculo_tareas` vt
        INNER JOIN `veh_vehiculos` v ON v.id = vt.vehiculo_id AND v.activo = 1
        LEFT JOIN `veh_proveedores` p ON p.id = vt.proveedor_id
        WHERE vt.activo = 1
    ";
    $params = array();
    $sql .= " AND " . buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $params);
    if ($vehiculoId > 0) {
        $sql .= " AND vt.vehiculo_id = ?";
        $params[] = $vehiculoId;
    }
    if ($estadoFilter === 'pendiente' || $estadoFilter === 'finalizada') {
        $sql .= " AND vt.estado = ?";
        $params[] = $estadoFilter;
    } elseif ($estadoFilter === 'proximas') {
        $sql .= " AND vt.estado = 'pendiente'";
    }
    $sql .= " ORDER BY vt.estado ASC, COALESCE(vt.proxima_fecha, '9999-12-31') ASC, COALESCE(vt.proximo_km, 999999999) ASC, vt.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Calcular comparativa cronológica de costes entre tareas relacionadas del mismo vehículo
    $costSql = "
        SELECT vt.id, vt.vehiculo_id, vt.tarea_maestro_id, vt.descripcion, vt.coste
        FROM `veh_vehiculo_tareas` vt
        INNER JOIN `veh_vehiculos` v ON v.id = vt.vehiculo_id AND v.activo = 1
        WHERE vt.activo = 1 AND vt.coste IS NOT NULL
    ";
    $costParams = array();
    $costSql .= " AND " . buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $costParams);
    if ($vehiculoId > 0) {
        $costSql .= " AND vt.vehiculo_id = ?";
        $costParams[] = $vehiculoId;
    }
    $costSql .= " ORDER BY COALESCE(vt.fecha_finalizacion, vt.ultima_fecha, DATE(vt.created_at)) ASC, vt.id ASC";
    $stmtCost = $pdo->prepare($costSql);
    $stmtCost->execute($costParams);
    $costRows = $stmtCost->fetchAll();

    $costSeriesCount = array();
    $prevCostByKey   = array();
    $costMetaById    = array();
    foreach ($costRows as $cr) {
        $normDesc = function_exists('mb_strtolower') ? mb_strtolower(trim($cr['descripcion']), 'UTF-8') : strtolower(trim($cr['descripcion']));
        $relKey = (int)$cr['vehiculo_id'] . ':' . (!empty($cr['tarea_maestro_id']) ? ('m:' . (int)$cr['tarea_maestro_id']) : ('d:' . $normDesc));
        $costVal = (float)$cr['coste'];
        $prevVal = isset($prevCostByKey[$relKey]) ? $prevCostByKey[$relKey] : null;
        $diffVal = ($prevVal !== null) ? round($costVal - $prevVal, 2) : null;
        $pctVal  = ($prevVal !== null && $prevVal > 0) ? round((($costVal - $prevVal) / $prevVal) * 100, 1) : null;

        $costMetaById[(int)$cr['id']] = array(
            'coste_anterior'   => $prevVal,
            'diferencia_coste' => $diffVal,
            'porcentaje_coste' => $pctVal,
            'rel_key'          => $relKey,
        );
        $prevCostByKey[$relKey] = $costVal;
        $costSeriesCount[$relKey] = isset($costSeriesCount[$relKey]) ? ($costSeriesCount[$relKey] + 1) : 1;
    }

    $sysParams = getSystemParametros($pdo);
    $kmAviso = (float)$sysParams['tarea_km_aviso'];
    $diasAviso = (int)$sysParams['tarea_dias_aviso'];

    $todayTs = strtotime(date('Y-m-d'));
    $result = array();
    foreach ($rows as $row) {
        $kmActual = (float)$row['km_actual'];
        $proximoKm = ($row['proximo_km'] !== null && $row['proximo_km'] !== '') ? (float)$row['proximo_km'] : null;
        $proximaFecha = !empty($row['proxima_fecha']) ? $row['proxima_fecha'] : null;

        $kmRestantes = ($proximoKm !== null) ? round($proximoKm - $kmActual, 2) : null;
        $diasRestantes = ($proximaFecha !== null) ? (int)round((strtotime($proximaFecha) - $todayTs) / 86400) : null;

        $tipo = $row['tipo_periodicidad'];
        $enAlerta = false;
        $vencida = false;
        $motivos = array();

        if ($row['estado'] === 'pendiente') {
            $alertaKm = ($kmRestantes !== null && $kmRestantes <= $kmAviso);
            $vencidaKm = ($kmRestantes !== null && $kmRestantes <= 0);
            $alertaTiempo = ($diasRestantes !== null && $diasRestantes <= $diasAviso);
            $vencidaTiempo = ($diasRestantes !== null && $diasRestantes <= 0);

            if ($tipo === 'unica') {
                // Tarea única / reparación: sin renovación ni alertas periódicas
            } elseif ($tipo === 'kilometros') {
                if ($alertaKm) {
                    $enAlerta = true;
                    $vencida = $vencidaKm;
                    $motivos[] = $vencidaKm
                        ? ('Vencida por km (' . number_format(abs($kmRestantes), 0, ',', '.') . ' km excedidos)')
                        : ('Faltan ' . number_format($kmRestantes, 0, ',', '.') . ' km');
                }
            } elseif ($tipo === 'tiempo') {
                if ($alertaTiempo) {
                    $enAlerta = true;
                    $vencida = $vencidaTiempo;
                    $motivos[] = $vencidaTiempo
                        ? ('Vencida por tiempo (' . abs($diasRestantes) . ' días)')
                        : ('Faltan ' . $diasRestantes . ' días');
                }
            } else {
                // 'ambos': aplicar la condición que antes se cumpla (km o tiempo)
                if ($alertaKm) {
                    $enAlerta = true;
                    if ($vencidaKm) $vencida = true;
                    $motivos[] = $vencidaKm
                        ? ('Vencida por km (' . number_format(abs($kmRestantes), 0, ',', '.') . ' km excedidos)')
                        : ('Faltan ' . number_format($kmRestantes, 0, ',', '.') . ' km');
                }
                if ($alertaTiempo) {
                    $enAlerta = true;
                    if ($vencidaTiempo) $vencida = true;
                    $motivos[] = $vencidaTiempo
                        ? ('Vencida por tiempo (' . abs($diasRestantes) . ' días)')
                        : ('Faltan ' . $diasRestantes . ' días');
                }
            }
        }

        if ($estadoFilter === 'proximas' && !$enAlerta) {
            continue;
        }

        $taskIdInt = (int)$row['id'];
        $normDescRow = function_exists('mb_strtolower') ? mb_strtolower(trim($row['descripcion']), 'UTF-8') : strtolower(trim($row['descripcion']));
        $relKeyRow = (int)$row['vehiculo_id'] . ':' . (!empty($row['tarea_maestro_id']) ? ('m:' . (int)$row['tarea_maestro_id']) : ('d:' . $normDescRow));
        $cMeta = isset($costMetaById[$taskIdInt]) ? $costMetaById[$taskIdInt] : null;

        $garantiaMeses = ($row['garantia_meses'] !== null && $row['garantia_meses'] !== '' && (int)$row['garantia_meses'] > 0)
            ? (int)$row['garantia_meses']
            : null;
        $garantiaHasta = null;
        $baseGarantiaFecha = !empty($row['fecha_finalizacion']) ? $row['fecha_finalizacion'] : (!empty($row['ultima_fecha']) ? $row['ultima_fecha'] : null);
        if ($garantiaMeses !== null && $baseGarantiaFecha !== null) {
            $gTs = strtotime($baseGarantiaFecha);
            if ($gTs !== false) {
                $garantiaHasta = date('Y-m-d', strtotime('+' . $garantiaMeses . ' months', $gTs));
            }
        }

        $row['km_actual']           = $kmActual;
        $row['km_restantes']        = $kmRestantes;
        $row['dias_restantes']      = $diasRestantes;
        $row['en_alerta']           = $enAlerta;
        $row['vencida']             = $vencida;
        $row['motivo_alerta']       = implode(' · ', $motivos);
        $row['coste']               = ($row['coste'] !== null && $row['coste'] !== '') ? (float)$row['coste'] : null;
        $row['garantia_meses']      = $garantiaMeses;
        $row['garantia_hasta']      = $garantiaHasta;
        $row['coste_anterior']      = $cMeta ? $cMeta['coste_anterior'] : null;
        $row['diferencia_coste']    = $cMeta ? $cMeta['diferencia_coste'] : null;
        $row['porcentaje_coste']    = $cMeta ? $cMeta['porcentaje_coste'] : null;
        $row['relacionadas_count']  = isset($costSeriesCount[$relKeyRow]) ? $costSeriesCount[$relKeyRow] : 0;
        $result[] = $row;
    }
    return $result;
}

$action  = isset($_GET['action']) ? $_GET['action'] : arr_get($jsonBody, 'action', isset($_POST['action']) ? $_POST['action'] : 'dashboard');

if ($action === 'register') {
    try {
        ensureUsersValidationColumn($pdo);
        $regUser  = trim((string)arr_get($jsonBody, 'username', isset($_POST['username']) ? $_POST['username'] : ''));
        $regPass  = (string)arr_get($jsonBody, 'password', isset($_POST['password']) ? $_POST['password'] : '');
        $regEmail = trim((string)arr_get($jsonBody, 'email', isset($_POST['email']) ? $_POST['email'] : ''));

        if ($regUser === '' || strlen($regUser) < 3 || strlen($regUser) > 50 || !preg_match('/^[a-zA-Z0-9._-]+$/', $regUser)) {
            http_response_code(400);
            echo json_encode(array('success' => false, 'error' => 'El usuario debe tener entre 3 y 50 caracteres (letras, números, punto, guion o guion bajo).'));
            exit;
        }
        if (strlen($regPass) < 6) {
            http_response_code(400);
            echo json_encode(array('success' => false, 'error' => 'La contraseña debe tener al menos 6 caracteres.'));
            exit;
        }
        if (!filter_var($regEmail, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(array('success' => false, 'error' => 'Introduce un correo electrónico válido para comunicaciones.'));
            exit;
        }

        $stmtDup = $pdo->prepare("SELECT id FROM `users` WHERE username = ? OR email = ? LIMIT 1");
        $stmtDup->execute(array($regUser, $regEmail));
        if ($stmtDup->fetch()) {
            http_response_code(409);
            echo json_encode(array('success' => false, 'error' => 'Ya existe una cuenta o solicitud con ese usuario o correo electrónico.'));
            exit;
        }

        $hash = password_hash($regPass, PASSWORD_DEFAULT);
        $stmtIns = $pdo->prepare("
            INSERT INTO `users` (username, email, password, role, acceso_sistema, es_superusuario, validado)
            VALUES (?, ?, ?, 'editor', 'ambos', 0, 0)
        ");
        $stmtIns->execute(array($regUser, $regEmail, $hash));

        $mailErr = null;
        $notified = false;
        try {
            $notified = FuelMailer::sendNewRegistrationAdminNotification($pdo, $regUser, $regEmail, $mailErr);
        } catch (Exception $mailEx) {
            $mailErr = $mailEx->getMessage();
        }

        echo json_encode(array(
            'success'        => true,
            'admin_notified' => $notified,
            'message'        => 'Solicitud de registro enviada correctamente. Queda pendiente de validación por parte del superusuario.',
        ));
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('success' => false, 'error' => 'Error al registrar la solicitud: ' . $e->getMessage()));
        exit;
    }
}

$user    = authenticateMoratallaUser($pdo, $jsonBody);
$userId  = (int)$user['id'];
$isAdmin = (bool)$user['is_admin'];

try {
    switch ($action) {
        case 'login':
            $badgeInfo = getMejorasBadgeInfo($pdo, $userId);
            echo json_encode(array(
                'success'          => true,
                'message'          => 'Autenticado correctamente con moratalla-murcia.com',
                'user'             => $user,
                'parametros'       => getSystemParametros($pdo),
                'mejoras_nuevas'   => $badgeInfo['mejoras_nuevas'],
                'latest_mejora_id' => $badgeInfo['latest_mejora_id'],
            ));
            break;

        case 'list_vehiculos':
            $filterUsuarioId = isset($_GET['filter_usuario_id']) ? (int)$_GET['filter_usuario_id'] : (int)arr_get($jsonBody, 'filter_usuario_id', 0);
            $filterParqueId  = isset($_GET['filter_parque_id']) ? (int)$_GET['filter_parque_id'] : (int)arr_get($jsonBody, 'filter_parque_id', 0);
            $vParams = array();
            $vAccess = buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $vParams);
            $stmt = $pdo->prepare("
                SELECT v.id, v.usuario_id, v.parque_id, pq.nombre AS parque_nombre, u.username AS propietario, v.nombre, v.matricula, v.marca, v.modelo, v.tipo_combustible, v.km_iniciales, v.notas, v.created_at
                FROM `veh_vehiculos` v
                LEFT JOIN `users` u ON u.id = v.usuario_id
                LEFT JOIN `veh_parques` pq ON pq.id = v.parque_id AND pq.activo = 1
                WHERE v.activo = 1 AND {$vAccess}
                ORDER BY v.id ASC
            ");
            $stmt->execute($vParams);
            $vehiculos = $stmt->fetchAll();

            echo json_encode(array(
                'success'   => true,
                'vehiculos' => $vehiculos,
                'parques'   => getAccessibleParques($pdo, $userId, $isAdmin),
            ));
            break;

        case 'save_vehiculo':
            $id              = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $rawParqueId     = arr_get($jsonBody, 'parque_id', isset($_POST['parque_id']) ? $_POST['parque_id'] : '');
            $parqueId        = ($rawParqueId !== '' && $rawParqueId !== null && (int)$rawParqueId > 0) ? (int)$rawParqueId : null;
            $nombre          = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $matricula       = trim((string)arr_get($jsonBody, 'matricula', isset($_POST['matricula']) ? $_POST['matricula'] : ''));
            $marca           = trim((string)arr_get($jsonBody, 'marca', isset($_POST['marca']) ? $_POST['marca'] : ''));
            $modelo          = trim((string)arr_get($jsonBody, 'modelo', isset($_POST['modelo']) ? $_POST['modelo'] : ''));
            $tipoCombustible = trim((string)arr_get($jsonBody, 'tipo_combustible', isset($_POST['tipo_combustible']) ? $_POST['tipo_combustible'] : 'Diésel'));
            $kmIniciales     = (float)arr_get($jsonBody, 'km_iniciales', isset($_POST['km_iniciales']) ? $_POST['km_iniciales'] : 0);
            $notas           = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre del vehículo es obligatorio.'));
                exit;
            }
            if ($parqueId !== null && !userBelongsToParque($pdo, $parqueId, $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'No tienes permisos para asignar vehículos a ese parque móvil.'));
                exit;
            }

            if ($id > 0) {
                $existingVeh = canAccessVehicle($pdo, $id, $userId, $isAdmin);
                if (!$existingVeh) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'Vehículo no encontrado o sin permisos.'));
                    exit;
                }
                $oldParqueId = !empty($existingVeh['parque_id']) ? (int)$existingVeh['parque_id'] : null;
                if (!$isAdmin && $oldParqueId !== $parqueId && (int)$existingVeh['usuario_id'] !== $userId) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'Solo el propietario del vehículo o un superusuario puede asignarlo o retirarlo de un parque móvil.'));
                    exit;
                }
                $stmt = $pdo->prepare("
                    UPDATE `veh_vehiculos`
                    SET parque_id = ?, nombre = ?, matricula = ?, marca = ?, modelo = ?, tipo_combustible = ?, km_iniciales = ?, notas = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array($parqueId, $nombre, $matricula, $marca, $modelo, $tipoCombustible, $kmIniciales, $notas, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_vehiculos` (usuario_id, parque_id, nombre, matricula, marca, modelo, tipo_combustible, km_iniciales, notas, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array($userId, $parqueId, $nombre, $matricula, $marca, $modelo, $tipoCombustible, $kmIniciales, $notas));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success'     => true,
                'message'     => $id > 0 ? 'Vehículo actualizado correctamente.' : 'Vehículo dado de alta correctamente.',
                'vehiculo_id' => $savedId,
            ));
            break;

        case 'deactivate_vehiculo':
            // Baja lógica estricta (activo = 0), jamás DELETE
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de vehículo inválido.'));
                exit;
            }
            if (!canAccessVehicle($pdo, $id, $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Vehículo no encontrado o sin permisos.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_vehiculos` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));

            echo json_encode(array(
                'success' => true,
                'message' => 'Vehículo dado de baja lógicamente (activo = 0).',
            ));
            break;

        case 'dashboard':
        case 'list_repostajes':
            ensureRepostajeFotoSurtidorColumn($pdo);
            ensureRepostajeRemolqueColumn($pdo);
            ensureOcrTemplatesTable($pdo);
            $vehiculoId      = isset($_GET['vehiculo_id']) ? (int)$_GET['vehiculo_id'] : (int)arr_get($jsonBody, 'vehiculo_id', 0);
            $filterUsuarioId = isset($_GET['filter_usuario_id']) ? (int)$_GET['filter_usuario_id'] : (int)arr_get($jsonBody, 'filter_usuario_id', 0);
            $filterParqueId  = isset($_GET['filter_parque_id']) ? (int)$_GET['filter_parque_id'] : (int)arr_get($jsonBody, 'filter_parque_id', 0);
            $filterRemolque  = trim((string)(isset($_GET['filter_remolque']) ? $_GET['filter_remolque'] : arr_get($jsonBody, 'filter_remolque', 'todos')));
            if (!in_array($filterRemolque, array('todos', 'sin_remolque', 'solo_remolque'), true)) {
                $filterRemolque = 'todos';
            }
            $fechaDesde      = trim((string)(isset($_GET['fecha_desde']) ? $_GET['fecha_desde'] : arr_get($jsonBody, 'fecha_desde', '')));
            $fechaHasta      = trim((string)(isset($_GET['fecha_hasta']) ? $_GET['fecha_hasta'] : arr_get($jsonBody, 'fecha_hasta', '')));

            // Obtener vehículos activos accesibles (todos si es superusuario, o propios + parques móviles asignados), aplicando filtro opcional por usuario o parque móvil
            $vParams = array();
            $vAccess = buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $vParams);
            $stmtVeh = $pdo->prepare("
                SELECT v.id, v.usuario_id, v.parque_id, pq.nombre AS parque_nombre, u.username AS propietario, v.nombre, v.matricula, v.marca, v.modelo, v.tipo_combustible, v.km_iniciales, v.notas
                FROM `veh_vehiculos` v
                LEFT JOIN `users` u ON u.id = v.usuario_id
                LEFT JOIN `veh_parques` pq ON pq.id = v.parque_id AND pq.activo = 1
                WHERE v.activo = 1 AND {$vAccess}
                ORDER BY v.id ASC
            ");
            $stmtVeh->execute($vParams);
            $vehiculos = $stmtVeh->fetchAll();

            if ($vehiculoId > 0) {
                $vehiculoInScope = false;
                foreach ($vehiculos as $vhItem) {
                    if ((int)$vhItem['id'] === $vehiculoId) {
                        $vehiculoInScope = true;
                        break;
                    }
                }
                if (!$vehiculoInScope) {
                    $vehiculoId = 0;
                }
            }

            // Obtener repostajes activos ordenados cronológicamente (filtrados por vehículos accesibles y ámbito seleccionado)
            $params = array();
            $repAccess = buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $params);
            $sqlRep = "
                SELECT r.*, v.nombre AS vehiculo_nombre, v.matricula AS vehiculo_matricula
                FROM `veh_repostajes` r
                INNER JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id AND v.activo = 1
                WHERE r.activo = 1 AND {$repAccess}
            ";

            if ($vehiculoId > 0) {
                $sqlRep .= " AND r.vehiculo_id = ?";
                $params[] = $vehiculoId;
            }
            if ($filterRemolque === 'sin_remolque') {
                $sqlRep .= " AND COALESCE(r.con_remolque, 0) = 0";
            } elseif ($filterRemolque === 'solo_remolque') {
                $sqlRep .= " AND COALESCE(r.con_remolque, 0) = 1";
            }

            $sqlRep .= " ORDER BY r.vehiculo_id ASC, r.fecha ASC, r.km_odometro ASC, r.id ASC";
            $stmtRep = $pdo->prepare($sqlRep);
            $stmtRep->execute($params);
            $allRows = $stmtRep->fetchAll();

            // Agrupar por vehículo para referenciar siempre al repostaje anterior del mismo vehículo
            $rowsByVehicle = array();
            foreach ($allRows as $row) {
                $vId = (int)$row['vehiculo_id'];
                if (!isset($rowsByVehicle[$vId])) {
                    $rowsByVehicle[$vId] = array();
                }
                $rowsByVehicle[$vId][] = $row;
            }

            if ($vehiculoId > 0) {
                $vehicleRows = isset($rowsByVehicle[$vehiculoId]) ? $rowsByVehicle[$vehiculoId] : array();
                $calc = FuelCalculator::calculateVehicleSeries($vehicleRows);
                $repostajesCalculados = array_reverse($calc['repostajes']);
                $resumen = $calc['resumen'];
                $resumenPorVehiculo = array($vehiculoId => $resumen);
            } else {
                $consolidated = FuelCalculator::calculateConsolidatedFleet($rowsByVehicle);
                $repostajesCalculados = $consolidated['repostajes'];
                $resumen = $consolidated['resumen_consolidado'];
                $resumenPorVehiculo = $consolidated['resumen_por_vehiculo'];
            }

            if ($fechaDesde !== '' || $fechaHasta !== '') {
                $repostajesCalculados = array_values(array_filter($repostajesCalculados, function ($r) use ($fechaDesde, $fechaHasta) {
                    if ($fechaDesde !== '' && strcmp($r['fecha'], $fechaDesde) < 0) return false;
                    if ($fechaHasta !== '' && strcmp($r['fecha'], $fechaHasta) > 0) return false;
                    return true;
                }));
            }

            // Obtener estaciones de servicio activas (comunes para todos los usuarios)
            $stmtEst = $pdo->query("
                SELECT id, usuario_id, nombre, marca, localidad, direccion, notas
                FROM `veh_estaciones`
                WHERE activo = 1
                ORDER BY nombre ASC
            ");
            $estaciones = $stmtEst->fetchAll();

            // Obtener último odómetro registrado por cada vehículo accesible
            $lkParams = array();
            $lkAccess = buildVehicleScopeClause($pdo, 'v', $userId, $isAdmin, $filterUsuarioId, $filterParqueId, $lkParams);
            $stmtLastKm = $pdo->prepare("
                SELECT r.vehiculo_id, MAX(r.km_odometro) AS ultimo_km
                FROM `veh_repostajes` r
                INNER JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id AND v.activo = 1
                WHERE r.activo = 1 AND {$lkAccess}
                GROUP BY r.vehiculo_id
            ");
            $stmtLastKm->execute($lkParams);
            $ultimoKmPorVehiculo = array();
            while ($lk = $stmtLastKm->fetch()) {
                $ultimoKmPorVehiculo[(int)$lk['vehiculo_id']] = (float)$lk['ultimo_km'];
            }

            $tareasMaestro = $pdo->query("
                SELECT id, usuario_id, nombre, descripcion, tipo_periodicidad, periodo_dias, periodo_km, avisar_por_tiempo_si_no_km
                FROM `veh_tareas_maestro`
                WHERE activo = 1
                ORDER BY nombre ASC
            ")->fetchAll();

            $vehiculoTareas = getVehiculoTareasEnriched($pdo, $userId, $isAdmin, $vehiculoId, 'todas', $filterUsuarioId, $filterParqueId);

            $proveedores = $pdo->query("
                SELECT id, usuario_id, tipo, nombre, telefono, localidad, direccion, notas, created_at
                FROM `veh_proveedores`
                WHERE activo = 1
                ORDER BY tipo ASC, nombre ASC
            ")->fetchAll();

            // Obtener catálogo de aditivos activos y enriquecer repostajes con sus aditivos y desfases
            $aditivosCatalogo = $pdo->query("
                SELECT id, usuario_id, nombre, marca, componentes, descripcion, caracteristicas, fuente_info, unidad, dosis_por_litro, precio_envase, cantidad_envase, created_at
                FROM `veh_aditivos`
                WHERE activo = 1
                ORDER BY nombre ASC
            ")->fetchAll();
            foreach ($aditivosCatalogo as &$adCat) {
                $adCat['id'] = (int)$adCat['id'];
                $adCat['dosis_por_litro'] = (float)$adCat['dosis_por_litro'];
                $adCat['precio_envase'] = (float)$adCat['precio_envase'];
                $adCat['cantidad_envase'] = (float)$adCat['cantidad_envase'];
                $adCat['precio_unitario'] = ($adCat['cantidad_envase'] > 0) ? round($adCat['precio_envase'] / $adCat['cantidad_envase'], 4) : 0.0;
            }
            unset($adCat);

            $aditivosPorRepostaje = array();
            $resumenAditivosMap = array();
            if (!empty($repostajesCalculados)) {
                $repIds = array_map(function($r) { return (int)$r['id']; }, $repostajesCalculados);
                $ph = implode(',', array_fill(0, count($repIds), '?'));
                $stmtRa = $pdo->prepare("
                    SELECT ra.id, ra.repostaje_id, ra.aditivo_id, ra.dosis_por_litro, ra.unidad,
                           ra.cantidad_recomendada, ra.cantidad_real,
                           a.nombre AS aditivo_nombre, a.marca AS aditivo_marca,
                           a.precio_envase, a.cantidad_envase
                    FROM `veh_repostaje_aditivos` ra
                    INNER JOIN `veh_aditivos` a ON a.id = ra.aditivo_id
                    WHERE ra.repostaje_id IN ($ph) AND ra.activo = 1
                    ORDER BY ra.id ASC
                ");
                $stmtRa->execute($repIds);
                while ($ra = $stmtRa->fetch()) {
                    $rId = (int)$ra['repostaje_id'];
                    $aId = (int)$ra['aditivo_id'];
                    $rec = (float)$ra['cantidad_recomendada'];
                    $real = (float)$ra['cantidad_real'];
                    $desfase = round($real - $rec, 6);
                    $cantEnv = (float)$ra['cantidad_envase'];
                    $precEnv = (float)$ra['precio_envase'];
                    $precioUnit = ($cantEnv > 0) ? ($precEnv / $cantEnv) : 0.0;
                    $costeEst = round($real * $precioUnit, 4);

                    if (!isset($aditivosPorRepostaje[$rId])) {
                        $aditivosPorRepostaje[$rId] = array();
                    }
                    $aditivosPorRepostaje[$rId][] = array(
                        'id'                   => (int)$ra['id'],
                        'aditivo_id'           => $aId,
                        'nombre'               => $ra['aditivo_nombre'],
                        'marca'                => $ra['aditivo_marca'],
                        'unidad'               => $ra['unidad'],
                        'dosis_por_litro'      => (float)$ra['dosis_por_litro'],
                        'cantidad_recomendada' => $rec,
                        'cantidad_real'        => $real,
                        'desfase'              => $desfase,
                        'precio_unitario'      => round($precioUnit, 4),
                        'coste_estimado'       => $costeEst,
                    );

                    if (!isset($resumenAditivosMap[$aId])) {
                        $resumenAditivosMap[$aId] = array(
                            'aditivo_id'        => $aId,
                            'nombre'            => $ra['aditivo_nombre'],
                            'marca'             => $ra['aditivo_marca'],
                            'unidad'            => $ra['unidad'],
                            'usos'              => 0,
                            'total_recomendado' => 0.0,
                            'total_real'        => 0.0,
                            'total_desfase'     => 0.0,
                            'coste_total'       => 0.0,
                        );
                    }
                    $resumenAditivosMap[$aId]['usos']++;
                    $resumenAditivosMap[$aId]['total_recomendado'] = round($resumenAditivosMap[$aId]['total_recomendado'] + $rec, 6);
                    $resumenAditivosMap[$aId]['total_real']        = round($resumenAditivosMap[$aId]['total_real'] + $real, 6);
                    $resumenAditivosMap[$aId]['total_desfase']     = round($resumenAditivosMap[$aId]['total_real'] - $resumenAditivosMap[$aId]['total_recomendado'], 6);
                    $resumenAditivosMap[$aId]['coste_total']       = round($resumenAditivosMap[$aId]['coste_total'] + $costeEst, 2);
                }
            }
            foreach ($repostajesCalculados as &$repItem) {
                $rId = (int)$repItem['id'];
                $repItem['aditivos'] = isset($aditivosPorRepostaje[$rId]) ? $aditivosPorRepostaje[$rId] : array();
            }
            unset($repItem);

            $parques = getAccessibleParques($pdo, $userId, $isAdmin);

            $usuariosFiltro = array();
            if ($isAdmin) {
                ensureUsersValidationColumn($pdo);
                $stmtUsersF = $pdo->query("SELECT id, username FROM `users` WHERE validado = 1 ORDER BY username ASC");
                $usuariosFiltro = $stmtUsersF ? $stmtUsersF->fetchAll() : array();
            }

            echo json_encode(array(
                'success'                  => true,
                'user'                     => $user,
                'vehiculos'                => $vehiculos,
                'parques'                  => $parques,
                'usuarios'                 => $usuariosFiltro,
                'filtro_usuario_id'        => $filterUsuarioId,
                'filtro_parque_id'         => $filterParqueId,
                'filtro_remolque'          => $filterRemolque,
                'estaciones'               => $estaciones,
                'proveedores'              => $proveedores,
                'aditivos'                 => $aditivosCatalogo,
                'resumen_aditivos'         => array_values($resumenAditivosMap),
                'tareas_maestro'           => $tareasMaestro,
                'vehiculo_tareas'          => $vehiculoTareas,
                'ultimo_km_por_vehiculo'   => empty($ultimoKmPorVehiculo) ? new stdClass() : $ultimoKmPorVehiculo,
                'vehiculo_seleccionado'    => $vehiculoId,
                'resumen'                  => $resumen,
                'resumen_por_vehiculo'     => empty($resumenPorVehiculo) ? new stdClass() : $resumenPorVehiculo,
                'repostajes'               => $repostajesCalculados,
                'ocr_templates'            => $pdo->query("SELECT id, usuario_id, tipo, nombre_formato, keywords_json, zones_json, created_at FROM `veh_ocr_templates` WHERE activo = 1 ORDER BY id DESC")->fetchAll(),
                'parametros'               => getSystemParametros($pdo),
                'mejoras_nuevas'           => ($badgeInfo = getMejorasBadgeInfo($pdo, $userId)) ? $badgeInfo['mejoras_nuevas'] : 0,
                'latest_mejora_id'         => $badgeInfo['latest_mejora_id'],
            ));
            break;

        case 'save_repostaje':
            ensureRepostajeFotoSurtidorColumn($pdo);
            ensureRepostajeRemolqueColumn($pdo);
            $id               = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $vehiculoId       = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            $fecha            = trim((string)arr_get($jsonBody, 'fecha', isset($_POST['fecha']) ? $_POST['fecha'] : date('Y-m-d')));
            $litros           = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'litros', isset($_POST['litros']) ? $_POST['litros'] : 0));
            $precioLitro      = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'precio_litro', isset($_POST['precio_litro']) ? $_POST['precio_litro'] : 0));
            $importeTotal     = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'importe_total', isset($_POST['importe_total']) ? $_POST['importe_total'] : 0));
            $kmOdometro       = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'km_odometro', isset($_POST['km_odometro']) ? $_POST['km_odometro'] : 0));
            $estacionServicio = trim((string)arr_get($jsonBody, 'estacion_servicio', isset($_POST['estacion_servicio']) ? $_POST['estacion_servicio'] : ''));
            $notas            = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));
            $conRemolqueRaw   = arr_get($jsonBody, 'con_remolque', isset($_POST['con_remolque']) ? $_POST['con_remolque'] : 0);
            $conRemolque      = ($conRemolqueRaw === true || $conRemolqueRaw === 1 || $conRemolqueRaw === '1' || $conRemolqueRaw === 'true') ? 1 : 0;
            $fotoTicketPath   = sanitizeRepostajeFotoPath(arr_get($jsonBody, 'foto_ticket_path', isset($_POST['foto_ticket_path']) ? $_POST['foto_ticket_path'] : ''));
            $fotoSurtidorPath = sanitizeRepostajeFotoPath(arr_get($jsonBody, 'foto_surtidor_path', isset($_POST['foto_surtidor_path']) ? $_POST['foto_surtidor_path'] : ''));
            $fotoOdometroPath = sanitizeRepostajeFotoPath(arr_get($jsonBody, 'foto_odometro_path', isset($_POST['foto_odometro_path']) ? $_POST['foto_odometro_path'] : ''));

            // Autocalcular el tercer valor si se proporcionan dos
            if ($importeTotal <= 0 && $litros > 0 && $precioLitro > 0) {
                $importeTotal = round($litros * $precioLitro, 2);
            } elseif ($litros <= 0 && $importeTotal > 0 && $precioLitro > 0) {
                $litros = round($importeTotal / $precioLitro, 3);
            } elseif ($precioLitro <= 0 && $importeTotal > 0 && $litros > 0) {
                $precioLitro = round($importeTotal / $litros, 4);
            }

            if ($vehiculoId <= 0 || $litros <= 0 || $precioLitro <= 0) {
                http_response_code(400);
                echo json_encode(array(
                    'success' => false,
                    'error'   => 'Vehículo, litros y precio por litro son obligatorios.'
                ));
                exit;
            }

            $vehRow = canAccessVehicle($pdo, $vehiculoId, $userId, $isAdmin);
            if (!$vehRow) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Vehículo no válido o sin permisos.'));
                exit;
            }
            $ownerUserId = (int)$vehRow['usuario_id'];

            if ($id > 0) {
                $stmtRepCheck = $pdo->prepare("SELECT id, vehiculo_id FROM `veh_repostajes` WHERE id = ? AND activo = 1 LIMIT 1");
                $stmtRepCheck->execute(array($id));
                $repExisting = $stmtRepCheck->fetch();
                if (!$repExisting || !canAccessVehicle($pdo, (int)$repExisting['vehiculo_id'], $userId, $isAdmin)) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'Repostaje no encontrado o sin permisos.'));
                    exit;
                }
                $stmt = $pdo->prepare("
                    UPDATE `veh_repostajes`
                    SET vehiculo_id = ?, usuario_id = ?, fecha = ?, litros = ?, precio_litro = ?, importe_total = ?, km_odometro = ?, estacion_servicio = ?, con_remolque = ?, notas = ?, foto_ticket_path = ?, foto_surtidor_path = ?, foto_odometro_path = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array($vehiculoId, $ownerUserId, $fecha, $litros, $precioLitro, $importeTotal, $kmOdometro, $estacionServicio, $conRemolque, $notas, $fotoTicketPath, $fotoSurtidorPath, $fotoOdometroPath, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_repostajes`
                    (vehiculo_id, usuario_id, fecha, litros, precio_litro, importe_total, km_odometro, estacion_servicio, con_remolque, notas, foto_ticket_path, foto_surtidor_path, foto_odometro_path, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array($vehiculoId, $ownerUserId, $fecha, $litros, $precioLitro, $importeTotal, $kmOdometro, $estacionServicio, $conRemolque, $notas, $fotoTicketPath, $fotoSurtidorPath, $fotoOdometroPath));
                $savedId = (int)$pdo->lastInsertId();
            }

            // Guardar aditivos adicionales del repostaje (sin DELETE físico: baja lógica + reactivación/inserción)
            $aditivosRaw = arr_get($jsonBody, 'aditivos', isset($_POST['aditivos']) ? $_POST['aditivos'] : array());
            if (is_string($aditivosRaw)) {
                $decodedAdit = json_decode($aditivosRaw, true);
                $aditivosRaw = is_array($decodedAdit) ? $decodedAdit : array();
            }
            if (!is_array($aditivosRaw)) {
                $aditivosRaw = array();
            }

            $pdo->prepare("UPDATE `veh_repostaje_aditivos` SET activo = 0 WHERE repostaje_id = ?")->execute(array($savedId));

            if (!empty($aditivosRaw)) {
                $stmtGetAdit = $pdo->prepare("SELECT id, unidad, dosis_por_litro FROM `veh_aditivos` WHERE id = ? AND activo = 1 LIMIT 1");
                $stmtChkRa   = $pdo->prepare("SELECT id FROM `veh_repostaje_aditivos` WHERE repostaje_id = ? AND aditivo_id = ? LIMIT 1");
                $stmtUpdRa   = $pdo->prepare("
                    UPDATE `veh_repostaje_aditivos`
                    SET dosis_por_litro = ?, unidad = ?, cantidad_recomendada = ?, cantidad_real = ?, activo = 1
                    WHERE id = ?
                ");
                $stmtInsRa   = $pdo->prepare("
                    INSERT INTO `veh_repostaje_aditivos`
                    (repostaje_id, aditivo_id, dosis_por_litro, unidad, cantidad_recomendada, cantidad_real, activo)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");

                $seenAditIds = array();
                foreach ($aditivosRaw as $adItem) {
                    if (!is_array($adItem)) continue;
                    $aditId = (int)arr_get($adItem, 'aditivo_id', 0);
                    if ($aditId <= 0 || isset($seenAditIds[$aditId])) continue;
                    $seenAditIds[$aditId] = true;

                    $stmtGetAdit->execute(array($aditId));
                    $aditRow = $stmtGetAdit->fetch();
                    if (!$aditRow) continue;

                    $dosis   = (float)$aditRow['dosis_por_litro'];
                    $unidad  = $aditRow['unidad'];
                    $cantRec = round($litros * $dosis, 6);
                    $cantRealRaw = arr_get($adItem, 'cantidad_real', null);
                    $cantReal = ($cantRealRaw !== null && $cantRealRaw !== '')
                        ? max(0.0, round((float)str_replace(',', '.', (string)$cantRealRaw), 6))
                        : $cantRec;

                    $stmtChkRa->execute(array($savedId, $aditId));
                    $existingRa = $stmtChkRa->fetch();
                    if ($existingRa) {
                        $stmtUpdRa->execute(array($dosis, $unidad, $cantRec, $cantReal, (int)$existingRa['id']));
                    } else {
                        $stmtInsRa->execute(array($savedId, $aditId, $dosis, $unidad, $cantRec, $cantReal));
                    }
                }
            }

            $emailSent = false;
            $emailError = null;
            $alertTasks = array();
            if ($id === 0) {
                // Al registrar un nuevo repostaje, comprobar tareas en alerta (<1000 km o <=15 días) y enviar correo
                try {
                    $allProximas = getVehiculoTareasEnriched($pdo, $userId, $isAdmin, 0, 'proximas');
                    $alertTasks = $allProximas;
                    $repMailData = array(
                        'fecha'             => $fecha,
                        'km_odometro'       => $kmOdometro,
                        'litros'            => $litros,
                        'precio_litro'      => $precioLitro,
                        'importe_total'     => $importeTotal,
                        'estacion_servicio' => $estacionServicio,
                    );
                    $emailSent = FuelMailer::sendRefuelNotification($pdo, $user, $vehRow['nombre'], $repMailData, $alertTasks, $emailError);
                    if ($emailSent && !empty($alertTasks)) {
                        $stmtMark = $pdo->prepare("UPDATE `veh_vehiculo_tareas` SET aviso_enviado = 1 WHERE id = ?");
                        foreach ($alertTasks as $at) {
                            $stmtMark->execute(array((int)$at['id']));
                        }
                    }
                } catch (Exception $mailEx) {
                    $emailError = $mailEx->getMessage();
                }
            }

            echo json_encode(array(
                'success'       => true,
                'message'       => $id > 0 ? 'Repostaje actualizado correctamente.' : 'Repostaje registrado correctamente.',
                'repostaje_id'  => $savedId,
                'email_sent'    => $emailSent,
                'email_error'   => $emailError,
                'alertas_count' => count($alertTasks),
            ));
            break;

        case 'deactivate_repostaje':
            // Baja lógica estricta (activo = 0), jamás DELETE
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de repostaje inválido.'));
                exit;
            }
            $stmtRepCheck = $pdo->prepare("SELECT id, vehiculo_id FROM `veh_repostajes` WHERE id = ? AND activo = 1 LIMIT 1");
            $stmtRepCheck->execute(array($id));
            $repExisting = $stmtRepCheck->fetch();
            if (!$repExisting || !canAccessVehicle($pdo, (int)$repExisting['vehiculo_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Repostaje no encontrado o sin permisos.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_repostajes` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));

            echo json_encode(array(
                'success' => true,
                'message' => 'Repostaje dado de baja lógicamente (activo = 0).',
            ));
            break;

        case 'upload_repostaje_foto':
            $tipo = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : 'ticket'));
            if (!in_array($tipo, array('ticket', 'surtidor', 'odometro'), true)) $tipo = 'ticket';
            $fileInfo = isset($_FILES['foto']) ? $_FILES['foto'] : null;
            $base64Data = (string)arr_get($jsonBody, 'foto_base64', isset($_POST['foto_base64']) ? $_POST['foto_base64'] : '');
            try {
                $savedPath = saveUploadedRepostajeFoto($tipo, $fileInfo, $base64Data);
                echo json_encode(array(
                    'success' => true,
                    'tipo'    => $tipo,
                    'path'    => $savedPath,
                ));
            } catch (Exception $upEx) {
                http_response_code(400);
                echo json_encode(array(
                    'success' => false,
                    'error'   => $upEx->getMessage(),
                ));
            }
            break;

        case 'extract_repostaje_ocr':
            $tipo = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : 'factura'));
            if (!in_array($tipo, array('factura', 'surtidor', 'odometro'), true)) {
                $tipo = 'factura';
            }
            $binary = null;
            $mimeType = 'image/jpeg';
            if (isset($_FILES['foto']) && isset($_FILES['foto']['tmp_name']) && is_uploaded_file($_FILES['foto']['tmp_name'])) {
                $binary = file_get_contents($_FILES['foto']['tmp_name']);
                if (!empty($_FILES['foto']['type'])) $mimeType = $_FILES['foto']['type'];
            } else {
                $b64 = (string)arr_get($jsonBody, 'image_base64', isset($_POST['image_base64']) ? $_POST['image_base64'] : '');
                if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/', $b64, $m)) {
                    $mimeType = $m[1];
                    $b64 = $m[2];
                }
                if ($b64 !== '') $binary = base64_decode($b64);
            }
            if (!$binary) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Imagen requerida.'));
                break;
            }
            $gem = extractRepostajeWithGemini($tipo, $binary, $mimeType, $pdo);
            if (empty($gem['available'])) {
                echo json_encode(array(
                    'success'         => false,
                    'fallback_client' => true,
                    'reason'          => 'no_api_key',
                ));
            } elseif (!empty($gem['success'])) {
                echo json_encode(array(
                    'success' => true,
                    'engine'  => 'gemini',
                    'data'    => $gem['data'],
                ));
            } else {
                echo json_encode(array(
                    'success'         => false,
                    'fallback_client' => true,
                    'reason'          => isset($gem['error']) ? $gem['error'] : 'gemini_error',
                ));
            }
            break;

        case 'list_estaciones':
            $stmt = $pdo->query("
                SELECT id, usuario_id, nombre, marca, localidad, direccion, notas, created_at
                FROM `veh_estaciones`
                WHERE activo = 1
                ORDER BY nombre ASC
            ");
            echo json_encode(array(
                'success'    => true,
                'estaciones' => $stmt->fetchAll(),
            ));
            break;

        case 'save_estacion':
            $id        = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $nombre    = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $marca     = trim((string)arr_get($jsonBody, 'marca', isset($_POST['marca']) ? $_POST['marca'] : ''));
            $localidad = trim((string)arr_get($jsonBody, 'localidad', isset($_POST['localidad']) ? $_POST['localidad'] : ''));
            $direccion = trim((string)arr_get($jsonBody, 'direccion', isset($_POST['direccion']) ? $_POST['direccion'] : ''));
            $notas     = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre de la estación de servicio es obligatorio.'));
                exit;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE `veh_estaciones`
                    SET nombre = ?, marca = ?, localidad = ?, direccion = ?, notas = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array($nombre, $marca, $localidad, $direccion, $notas, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_estaciones` (usuario_id, nombre, marca, localidad, direccion, notas, activo)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array($userId, $nombre, $marca, $localidad, $direccion, $notas));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success'     => true,
                'message'     => $id > 0 ? 'Estación actualizada correctamente.' : 'Estación dada de alta correctamente.',
                'estacion_id' => $savedId,
            ));
            break;

        case 'deactivate_estacion':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de estación inválido.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_estaciones` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array(
                'success' => true,
                'message' => 'Estación dada de baja lógicamente (activo = 0).',
            ));
            break;

        case 'list_aditivos':
            $stmt = $pdo->query("
                SELECT id, usuario_id, nombre, marca, componentes, descripcion, caracteristicas, fuente_info, unidad, dosis_por_litro, precio_envase, cantidad_envase, created_at
                FROM `veh_aditivos`
                WHERE activo = 1
                ORDER BY nombre ASC
            ");
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $r['id'] = (int)$r['id'];
                $r['dosis_por_litro'] = (float)$r['dosis_por_litro'];
                $r['precio_envase'] = (float)$r['precio_envase'];
                $r['cantidad_envase'] = (float)$r['cantidad_envase'];
                $r['precio_unitario'] = ($r['cantidad_envase'] > 0) ? round($r['precio_envase'] / $r['cantidad_envase'], 4) : 0.0;
            }
            unset($r);
            echo json_encode(array(
                'success'  => true,
                'aditivos' => $rows,
            ));
            break;

        case 'save_aditivo':
            $id              = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $nombre          = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $marca           = trim((string)arr_get($jsonBody, 'marca', isset($_POST['marca']) ? $_POST['marca'] : ''));
            $componentes     = trim((string)arr_get($jsonBody, 'componentes', isset($_POST['componentes']) ? $_POST['componentes'] : ''));
            $descripcion     = trim((string)arr_get($jsonBody, 'descripcion', isset($_POST['descripcion']) ? $_POST['descripcion'] : ''));
            $caracteristicas = trim((string)arr_get($jsonBody, 'caracteristicas', isset($_POST['caracteristicas']) ? $_POST['caracteristicas'] : ''));
            $fuenteInfo      = substr(trim((string)arr_get($jsonBody, 'fuente_info', isset($_POST['fuente_info']) ? $_POST['fuente_info'] : '')), 0, 255);
            $unidad          = trim((string)arr_get($jsonBody, 'unidad', isset($_POST['unidad']) ? $_POST['unidad'] : 'L'));
            $dosisPorLitro   = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'dosis_por_litro', isset($_POST['dosis_por_litro']) ? $_POST['dosis_por_litro'] : 0));
            $precioEnvase    = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'precio_envase', isset($_POST['precio_envase']) ? $_POST['precio_envase'] : 0));
            $cantidadEnvase  = (float)str_replace(',', '.', (string)arr_get($jsonBody, 'cantidad_envase', isset($_POST['cantidad_envase']) ? $_POST['cantidad_envase'] : 0));

            if (!in_array($unidad, array('L', 'kg'), true)) {
                $unidad = 'L';
            }

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre del aditivo es obligatorio.'));
                exit;
            }
            if ($dosisPorLitro < 0 || $precioEnvase < 0 || $cantidadEnvase < 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'La dosis, el precio y la cantidad del envase no pueden ser negativos.'));
                exit;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE `veh_aditivos`
                    SET nombre = ?, marca = ?, componentes = ?, descripcion = ?, caracteristicas = ?, fuente_info = ?, unidad = ?, dosis_por_litro = ?, precio_envase = ?, cantidad_envase = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array($nombre, $marca, $componentes, $descripcion, $caracteristicas, $fuenteInfo, $unidad, $dosisPorLitro, $precioEnvase, $cantidadEnvase, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_aditivos` (usuario_id, nombre, marca, componentes, descripcion, caracteristicas, fuente_info, unidad, dosis_por_litro, precio_envase, cantidad_envase, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array($userId, $nombre, $marca, $componentes, $descripcion, $caracteristicas, $fuenteInfo, $unidad, $dosisPorLitro, $precioEnvase, $cantidadEnvase));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success'    => true,
                'message'    => $id > 0 ? 'Aditivo actualizado correctamente.' : 'Aditivo dado de alta correctamente.',
                'aditivo_id' => $savedId,
            ));
            break;

        case 'deactivate_aditivo':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de aditivo inválido.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_aditivos` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array(
                'success' => true,
                'message' => 'Aditivo dado de baja lógicamente (activo = 0).',
            ));
            break;

        case 'lookup_aditivo_ai':
            $query = trim((string)arr_get($jsonBody, 'query', isset($_GET['query']) ? $_GET['query'] : ''));
            $result = lookupAditivoWithGeminiAndWeb($query, $pdo);
            echo json_encode($result);
            break;

        case 'list_proveedores':
            $tipo = trim((string)arr_get($jsonBody, 'tipo', isset($_GET['tipo']) ? $_GET['tipo'] : ''));
            if (in_array($tipo, array('taller', 'aseguradora', 'itv'), true)) {
                $stmt = $pdo->prepare("
                    SELECT id, usuario_id, tipo, nombre, telefono, localidad, direccion, notas, created_at
                    FROM `veh_proveedores`
                    WHERE activo = 1 AND tipo = ?
                    ORDER BY nombre ASC
                ");
                $stmt->execute(array($tipo));
            } else {
                $stmt = $pdo->query("
                    SELECT id, usuario_id, tipo, nombre, telefono, localidad, direccion, notas, created_at
                    FROM `veh_proveedores`
                    WHERE activo = 1
                    ORDER BY tipo ASC, nombre ASC
                ");
            }
            echo json_encode(array(
                'success'     => true,
                'proveedores' => $stmt->fetchAll(),
            ));
            break;

        case 'save_proveedor':
            $id        = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $tipo      = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : 'taller'));
            if (!in_array($tipo, array('taller', 'aseguradora', 'itv'), true)) {
                $tipo = 'taller';
            }
            $nombre    = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $telefono  = trim((string)arr_get($jsonBody, 'telefono', isset($_POST['telefono']) ? $_POST['telefono'] : ''));
            $localidad = trim((string)arr_get($jsonBody, 'localidad', isset($_POST['localidad']) ? $_POST['localidad'] : ''));
            $direccion = trim((string)arr_get($jsonBody, 'direccion', isset($_POST['direccion']) ? $_POST['direccion'] : ''));
            $notas     = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre es obligatorio.'));
                exit;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE `veh_proveedores`
                    SET tipo = ?, nombre = ?, telefono = ?, localidad = ?, direccion = ?, notas = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array(
                    $tipo, $nombre,
                    $telefono !== '' ? $telefono : null,
                    $localidad !== '' ? $localidad : null,
                    $direccion !== '' ? $direccion : null,
                    $notas !== '' ? $notas : null,
                    $id
                ));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_proveedores` (usuario_id, tipo, nombre, telefono, localidad, direccion, notas, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array(
                    $userId, $tipo, $nombre,
                    $telefono !== '' ? $telefono : null,
                    $localidad !== '' ? $localidad : null,
                    $direccion !== '' ? $direccion : null,
                    $notas !== '' ? $notas : null
                ));
                $savedId = (int)$pdo->lastInsertId();
            }

            $stmtGetP = $pdo->prepare("SELECT id, usuario_id, tipo, nombre, telefono, localidad, direccion, notas, created_at FROM `veh_proveedores` WHERE id = ?");
            $stmtGetP->execute(array($savedId));
            $savedProv = $stmtGetP->fetch();

            echo json_encode(array(
                'success'   => true,
                'message'   => $id > 0 ? 'Registro actualizado correctamente.' : 'Registro dado de alta correctamente.',
                'id'        => $savedId,
                'proveedor' => $savedProv,
            ));
            break;

        case 'deactivate_proveedor':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID inválido.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_proveedores` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array(
                'success' => true,
                'message' => 'Registro dado de baja lógicamente (activo = 0).',
            ));
            break;

        case 'import_csv':
            $vehiculoId = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);

            if ($vehiculoId <= 0) {
                if ($isAdmin) {
                    $stmtV = $pdo->query("SELECT id, usuario_id FROM `veh_vehiculos` WHERE activo = 1 ORDER BY id ASC LIMIT 1");
                } else {
                    $stmtV = $pdo->prepare("SELECT id, usuario_id FROM `veh_vehiculos` WHERE usuario_id = ? AND activo = 1 ORDER BY id ASC LIMIT 1");
                    $stmtV->execute(array($userId));
                }
                $vRow = $stmtV->fetch();
                if ($vRow) {
                    $vehiculoId  = (int)$vRow['id'];
                    $ownerUserId = (int)$vRow['usuario_id'];
                } else {
                    $stmtCreate = $pdo->prepare("
                        INSERT INTO `veh_vehiculos` (usuario_id, nombre, matricula, marca, modelo, tipo_combustible, km_iniciales, notas, activo)
                        VALUES (?, 'Vehículo Principal (Histórico)', '', 'Principal', 'Histórico 2015-2025', 'Diésel', 0, 'Importado de hoja de cálculo', 1)
                    ");
                    $stmtCreate->execute(array($userId));
                    $vehiculoId  = (int)$pdo->lastInsertId();
                    $ownerUserId = $userId;
                }
            } else {
                $stmtV = $pdo->prepare("SELECT usuario_id FROM `veh_vehiculos` WHERE id = ?");
                $stmtV->execute(array($vehiculoId));
                $vRow = $stmtV->fetch();
                $ownerUserId = $vRow ? (int)$vRow['usuario_id'] : $userId;
            }

            $csvFile = __DIR__ . '/datos/historico_repostajes.csv';
            if (!file_exists($csvFile)) {
                http_response_code(404);
                echo json_encode(array('success' => false, 'error' => 'No se encontró datos/historico_repostajes.csv'));
                exit;
            }

            $handle = fopen($csvFile, 'r');
            $header = fgetcsv($handle, 0, ',');
            $inserted = 0;
            $skipped  = 0;

            $stmtExists = $pdo->prepare("
                SELECT id FROM `veh_repostajes`
                WHERE vehiculo_id = ? AND fecha = ? AND ABS(km_odometro - ?) < 0.01 AND ABS(litros - ?) < 0.01 AND activo = 1
                LIMIT 1
            ");
            $stmtIns = $pdo->prepare("
                INSERT INTO `veh_repostajes`
                (vehiculo_id, usuario_id, fecha, litros, precio_litro, importe_total, km_odometro, notas, activo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");

            while (($row = fgetcsv($handle, 0, ',')) !== false) {
                if (count($row) < 5) continue;
                $fecha   = trim($row[0]);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) continue;

                $litros  = (float)$row[1];
                $precio  = (float)$row[2];
                $importe = (float)$row[3];
                $km      = (float)$row[4];
                $notaCol = isset($row[16]) ? trim($row[16]) : '';
                $notas   = (!is_numeric($notaCol) && $notaCol !== '' && strpos($notaCol, 'PRECIO') === false && strpos($notaCol, 'MINIMO') === false)
                    ? $notaCol
                    : null;

                $stmtExists->execute(array($vehiculoId, $fecha, $km, $litros));
                if ($stmtExists->fetch()) {
                    $skipped++;
                    continue;
                }

                $stmtIns->execute(array($vehiculoId, $ownerUserId, $fecha, $litros, $precio, $importe, $km, $notas));
                $inserted++;
            }
            fclose($handle);

            echo json_encode(array(
                'success'     => true,
                'message'     => "Importación completada: $inserted registros nuevos añadidos ($skipped ya existían).",
                'vehiculo_id' => $vehiculoId,
                'insertados'  => $inserted,
                'omitidos'    => $skipped,
            ));
            break;

        case 'import_custom_rows':
            $vehiculoId = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            $rows       = arr_get($jsonBody, 'rows', array());

            if ($vehiculoId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Debes seleccionar el vehículo destino para la importación.'));
                exit;
            }
            if (!is_array($rows) || empty($rows)) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'No se recibieron filas válidas para importar.'));
                exit;
            }

            // Verificar que el vehículo existe y el usuario tiene permiso
            $vRow = canAccessVehicle($pdo, $vehiculoId, $userId, $isAdmin);
            if (!$vRow) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Vehículo no encontrado o sin permisos.'));
                exit;
            }
            $ownerUserId = (int)$vRow['usuario_id'];

            $stmtExists = $pdo->prepare("
                SELECT id FROM `veh_repostajes`
                WHERE vehiculo_id = ? AND fecha = ? AND ABS(km_odometro - ?) < 0.01 AND ABS(litros - ?) < 0.01 AND activo = 1
                LIMIT 1
            ");
            $stmtIns = $pdo->prepare("
                INSERT INTO `veh_repostajes`
                (vehiculo_id, usuario_id, fecha, litros, precio_litro, importe_total, km_odometro, estacion_servicio, notas, activo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");

            $inserted = 0;
            $skipped  = 0;
            $invalid  = 0;

            foreach ($rows as $r) {
                if (!is_array($r)) continue;
                $rawFecha = trim((string)arr_get($r, 'fecha', ''));
                if ($rawFecha === '') {
                    $invalid++;
                    continue;
                }

                // Normalizar fecha (YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY o serial Excel)
                $fechaNorm = null;
                if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/', $rawFecha, $m)) {
                    $fechaNorm = sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
                } elseif (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})/', $rawFecha, $m)) {
                    $yr = (int)$m[3];
                    if ($yr < 100) $yr += 2000;
                    $fechaNorm = sprintf('%04d-%02d-%02d', $yr, (int)$m[2], (int)$m[1]);
                } elseif (is_numeric($rawFecha) && (float)$rawFecha > 25000 && (float)$rawFecha < 65000) {
                    $unixTimestamp = ((int)$rawFecha - 25569) * 86400;
                    $fechaNorm = gmdate('Y-m-d', $unixTimestamp);
                }

                if (!$fechaNorm) {
                    $invalid++;
                    continue;
                }

                $cleanNum = function($val) {
                    if ($val === null || $val === '') return 0.0;
                    $s = preg_replace('/[^0-9,\.\-]/', '', (string)$val);
                    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
                        if (strrpos($s, ',') > strrpos($s, '.')) {
                            $s = str_replace('.', '', $s);
                            $s = str_replace(',', '.', $s);
                        } else {
                            $s = str_replace(',', '', $s);
                        }
                    } else {
                        $s = str_replace(',', '.', $s);
                    }
                    return (float)$s;
                };

                $litros  = round($cleanNum(arr_get($r, 'litros', 0)), 3);
                $precio  = round($cleanNum(arr_get($r, 'precio_litro', 0)), 4);
                $importe = round($cleanNum(arr_get($r, 'importe_total', 0)), 2);
                $km      = round($cleanNum(arr_get($r, 'km_odometro', 0)), 2);
                $estacion = trim((string)arr_get($r, 'estacion_servicio', ''));
                $notas    = trim((string)arr_get($r, 'notas', ''));

                if ($importe <= 0 && $litros > 0 && $precio > 0) {
                    $importe = round($litros * $precio, 2);
                } elseif ($litros <= 0 && $importe > 0 && $precio > 0) {
                    $litros = round($importe / $precio, 3);
                } elseif ($precio <= 0 && $importe > 0 && $litros > 0) {
                    $precio = round($importe / $litros, 4);
                }

                if ($litros <= 0 && $importe <= 0) {
                    $invalid++;
                    continue;
                }

                $stmtExists->execute(array($vehiculoId, $fechaNorm, $km, $litros));
                if ($stmtExists->fetch()) {
                    $skipped++;
                    continue;
                }

                $stmtIns->execute(array(
                    $vehiculoId,
                    $ownerUserId,
                    $fechaNorm,
                    $litros,
                    $precio,
                    $importe,
                    $km,
                    $estacion !== '' ? $estacion : null,
                    $notas !== '' ? $notas : null
                ));
                $inserted++;
            }

            echo json_encode(array(
                'success'     => true,
                'message'     => "Importación finalizada: $inserted registros nuevos añadidos, $skipped duplicados omitidos" . ($invalid > 0 ? ", $invalid filas ignoradas." : "."),
                'vehiculo_id' => $vehiculoId,
                'insertados'  => $inserted,
                'omitidos'    => $skipped,
                'ignorados'   => $invalid,
            ));
            break;

        case 'list_tareas_maestro':
            $rows = $pdo->query("
                SELECT id, usuario_id, nombre, descripcion, tipo_periodicidad, periodo_dias, periodo_km, avisar_por_tiempo_si_no_km
                FROM `veh_tareas_maestro`
                WHERE activo = 1
                ORDER BY nombre ASC
            ")->fetchAll();
            echo json_encode(array('success' => true, 'tareas_maestro' => $rows));
            break;

        case 'save_tarea_maestro':
            $id          = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $nombre      = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $descripcion = trim((string)arr_get($jsonBody, 'descripcion', isset($_POST['descripcion']) ? $_POST['descripcion'] : ''));
            $tipo        = trim((string)arr_get($jsonBody, 'tipo_periodicidad', isset($_POST['tipo_periodicidad']) ? $_POST['tipo_periodicidad'] : 'ambos'));
            if (!in_array($tipo, array('tiempo', 'kilometros', 'ambos', 'unica'), true)) {
                $tipo = 'ambos';
            }
            $rawDias = arr_get($jsonBody, 'periodo_dias', isset($_POST['periodo_dias']) ? $_POST['periodo_dias'] : '');
            $rawKm   = arr_get($jsonBody, 'periodo_km', isset($_POST['periodo_km']) ? $_POST['periodo_km'] : '');
            $periodoDias = ($rawDias !== '' && $rawDias !== null && (int)$rawDias > 0) ? (int)$rawDias : null;
            $periodoKm   = ($rawKm !== '' && $rawKm !== null && (float)str_replace(',', '.', (string)$rawKm) > 0)
                ? round((float)str_replace(',', '.', (string)$rawKm), 2)
                : null;
            $avisarTiempo = (int)arr_get($jsonBody, 'avisar_por_tiempo_si_no_km', isset($_POST['avisar_por_tiempo_si_no_km']) ? $_POST['avisar_por_tiempo_si_no_km'] : 1) ? 1 : 0;

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre de la tarea es obligatorio.'));
                exit;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE `veh_tareas_maestro`
                    SET nombre = ?, descripcion = ?, tipo_periodicidad = ?, periodo_dias = ?, periodo_km = ?, avisar_por_tiempo_si_no_km = ?
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array($nombre, $descripcion !== '' ? $descripcion : null, $tipo, $periodoDias, $periodoKm, $avisarTiempo, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_tareas_maestro`
                    (usuario_id, nombre, descripcion, tipo_periodicidad, periodo_dias, periodo_km, avisar_por_tiempo_si_no_km, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute(array($userId, $nombre, $descripcion !== '' ? $descripcion : null, $tipo, $periodoDias, $periodoKm, $avisarTiempo));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success' => true,
                'message' => $id > 0 ? 'Tarea maestra actualizada.' : 'Tarea maestra creada.',
                'id'      => $savedId,
            ));
            break;

        case 'deactivate_tarea_maestro':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID inválido.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_tareas_maestro` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array('success' => true, 'message' => 'Tarea maestra dada de baja.'));
            break;

        case 'list_vehiculo_tareas':
            $vehiculoId   = (int)arr_get($jsonBody, 'vehiculo_id', isset($_GET['vehiculo_id']) ? $_GET['vehiculo_id'] : 0);
            $estadoFilter = trim((string)arr_get($jsonBody, 'estado', isset($_GET['estado']) ? $_GET['estado'] : 'todas'));
            $list = getVehiculoTareasEnriched($pdo, $userId, $isAdmin, $vehiculoId, $estadoFilter);
            echo json_encode(array('success' => true, 'vehiculo_tareas' => $list));
            break;

        case 'save_vehiculo_tarea':
            $id             = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $vehiculoId     = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            $tareaMaestroId = (int)arr_get($jsonBody, 'tarea_maestro_id', isset($_POST['tarea_maestro_id']) ? $_POST['tarea_maestro_id'] : 0);
            $proveedorId    = (int)arr_get($jsonBody, 'proveedor_id', isset($_POST['proveedor_id']) ? $_POST['proveedor_id'] : 0);
            $descripcion    = trim((string)arr_get($jsonBody, 'descripcion', isset($_POST['descripcion']) ? $_POST['descripcion'] : ''));
            $tipo           = trim((string)arr_get($jsonBody, 'tipo_periodicidad', isset($_POST['tipo_periodicidad']) ? $_POST['tipo_periodicidad'] : 'ambos'));
            if (!in_array($tipo, array('tiempo', 'kilometros', 'ambos', 'unica'), true)) {
                $tipo = 'ambos';
            }
            $rawDias = arr_get($jsonBody, 'periodo_dias', isset($_POST['periodo_dias']) ? $_POST['periodo_dias'] : '');
            $rawKm   = arr_get($jsonBody, 'periodo_km', isset($_POST['periodo_km']) ? $_POST['periodo_km'] : '');
            $periodoDias = ($tipo !== 'unica' && $rawDias !== '' && $rawDias !== null && (int)$rawDias > 0) ? (int)$rawDias : null;
            $periodoKm   = ($tipo !== 'unica' && $rawKm !== '' && $rawKm !== null && (float)str_replace(',', '.', (string)$rawKm) > 0)
                ? round((float)str_replace(',', '.', (string)$rawKm), 2)
                : null;
            $avisarTiempo = ($tipo !== 'unica' && (int)arr_get($jsonBody, 'avisar_por_tiempo_si_no_km', isset($_POST['avisar_por_tiempo_si_no_km']) ? $_POST['avisar_por_tiempo_si_no_km'] : 1)) ? 1 : 0;
            $ultimaFecha  = trim((string)arr_get($jsonBody, 'ultima_fecha', isset($_POST['ultima_fecha']) ? $_POST['ultima_fecha'] : date('Y-m-d')));
            $rawUltKm     = arr_get($jsonBody, 'ultimo_km', isset($_POST['ultimo_km']) ? $_POST['ultimo_km'] : '');
            $ultimoKm     = ($rawUltKm !== '' && $rawUltKm !== null) ? round((float)str_replace(',', '.', (string)$rawUltKm), 2) : null;
            $notas        = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));
            $rawCoste     = arr_get($jsonBody, 'coste', isset($_POST['coste']) ? $_POST['coste'] : '');
            $coste        = ($rawCoste !== '' && $rawCoste !== null) ? round((float)str_replace(',', '.', (string)$rawCoste), 2) : null;
            $rawGarantia  = arr_get($jsonBody, 'garantia_meses', isset($_POST['garantia_meses']) ? $_POST['garantia_meses'] : '');
            $garantiaMeses = ($rawGarantia !== '' && $rawGarantia !== null && (int)$rawGarantia > 0) ? (int)$rawGarantia : null;

            if ($vehiculoId <= 0 || $descripcion === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Vehículo y descripción de la tarea son obligatorios.'));
                exit;
            }

            $vehRow = canAccessVehicle($pdo, $vehiculoId, $userId, $isAdmin);
            if (!$vehRow) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Vehículo no válido o sin permisos.'));
                exit;
            }

            list($proximaFecha, $proximoKm) = computeNextTaskTargets($tipo, $ultimaFecha, $ultimoKm, $periodoDias, $periodoKm);
            $ownerUserId = (int)$vehRow['usuario_id'];

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE `veh_vehiculo_tareas`
                    SET vehiculo_id = ?, tarea_maestro_id = ?, proveedor_id = ?, descripcion = ?, tipo_periodicidad = ?, periodo_dias = ?, periodo_km = ?,
                        avisar_por_tiempo_si_no_km = ?, ultima_fecha = ?, ultimo_km = ?, proxima_fecha = ?, proximo_km = ?, notas = ?, coste = ?, garantia_meses = ?, aviso_enviado = 0
                    WHERE id = ? AND activo = 1
                ");
                $stmt->execute(array(
                    $vehiculoId, $tareaMaestroId > 0 ? $tareaMaestroId : null, $proveedorId > 0 ? $proveedorId : null, $descripcion, $tipo, $periodoDias, $periodoKm,
                    $avisarTiempo, $ultimaFecha !== '' ? $ultimaFecha : null, $ultimoKm, $proximaFecha, $proximoKm,
                    $notas !== '' ? $notas : null, $coste, $garantiaMeses, $id
                ));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `veh_vehiculo_tareas`
                    (vehiculo_id, tarea_maestro_id, proveedor_id, usuario_id, descripcion, tipo_periodicidad, periodo_dias, periodo_km,
                     avisar_por_tiempo_si_no_km, ultima_fecha, ultimo_km, proxima_fecha, proximo_km, estado, notas, coste, garantia_meses, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente', ?, ?, ?, 1)
                ");
                $stmt->execute(array(
                    $vehiculoId, $tareaMaestroId > 0 ? $tareaMaestroId : null, $proveedorId > 0 ? $proveedorId : null, $ownerUserId, $descripcion, $tipo, $periodoDias, $periodoKm,
                    $avisarTiempo, $ultimaFecha !== '' ? $ultimaFecha : null, $ultimoKm, $proximaFecha, $proximoKm,
                    $notas !== '' ? $notas : null, $coste, $garantiaMeses
                ));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success' => true,
                'message' => $id > 0 ? 'Tarea de vehículo actualizada.' : 'Tarea asignada al vehículo.',
                'id'      => $savedId,
            ));
            break;

        case 'complete_vehiculo_tarea':
            $id           = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $fechaFin     = trim((string)arr_get($jsonBody, 'fecha_finalizacion', isset($_POST['fecha_finalizacion']) ? $_POST['fecha_finalizacion'] : date('Y-m-d')));
            $rawKmFin     = arr_get($jsonBody, 'km_finalizacion', isset($_POST['km_finalizacion']) ? $_POST['km_finalizacion'] : '');
            $kmFin        = ($rawKmFin !== '' && $rawKmFin !== null) ? round((float)str_replace(',', '.', (string)$rawKmFin), 2) : null;
            $notasFin     = trim((string)arr_get($jsonBody, 'notas', isset($_POST['notas']) ? $_POST['notas'] : ''));
            $proveedorId  = (int)arr_get($jsonBody, 'proveedor_id', isset($_POST['proveedor_id']) ? $_POST['proveedor_id'] : 0);
            $rawCosteFin  = arr_get($jsonBody, 'coste', isset($_POST['coste']) ? $_POST['coste'] : '');
            $costeFin     = ($rawCosteFin !== '' && $rawCosteFin !== null) ? round((float)str_replace(',', '.', (string)$rawCosteFin), 2) : null;
            $rawGarFin    = arr_get($jsonBody, 'garantia_meses', isset($_POST['garantia_meses']) ? $_POST['garantia_meses'] : '');
            $garantiaFin  = ($rawGarFin !== '' && $rawGarFin !== null && (int)$rawGarFin > 0) ? (int)$rawGarFin : null;
            $crearSig     = (int)arr_get($jsonBody, 'crear_siguiente', isset($_POST['crear_siguiente']) ? $_POST['crear_siguiente'] : 1);

            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de tarea inválido.'));
                exit;
            }

            $stmtGet = $pdo->prepare("
                SELECT vt.*, v.usuario_id AS veh_owner
                FROM `veh_vehiculo_tareas` vt
                INNER JOIN `veh_vehiculos` v ON v.id = vt.vehiculo_id
                WHERE vt.id = ? AND vt.activo = 1
            ");
            $stmtGet->execute(array($id));
            $task = $stmtGet->fetch();
            if (!$task || !canAccessVehicle($pdo, (int)$task['vehiculo_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Tarea no encontrada o sin permisos.'));
                exit;
            }

            $finalProvId = $proveedorId > 0 ? $proveedorId : ($task['proveedor_id'] ? (int)$task['proveedor_id'] : null);
            $finalCoste  = ($costeFin !== null) ? $costeFin : ($task['coste'] !== null ? (float)$task['coste'] : null);
            $finalGar    = ($garantiaFin !== null) ? $garantiaFin : ($task['garantia_meses'] !== null ? (int)$task['garantia_meses'] : null);

            $isRenewable = ($task['tipo_periodicidad'] !== 'unica') && (($task['periodo_dias'] !== null && (int)$task['periodo_dias'] > 0) || ($task['periodo_km'] !== null && (float)$task['periodo_km'] > 0));
            $kmFallbackUsed = false;
            if (($kmFin === null || $kmFin <= 0) && $crearSig && $isRenewable && $task['ultimo_km'] !== null && (float)$task['ultimo_km'] > 0) {
                $kmFin = (float)$task['ultimo_km'];
                $kmFallbackUsed = true;
            }

            $stmtUpd = $pdo->prepare("
                UPDATE `veh_vehiculo_tareas`
                SET estado = 'finalizada', fecha_finalizacion = ?, km_finalizacion = ?,
                    proveedor_id = ?, coste = ?, garantia_meses = ?,
                    notas = COALESCE(NULLIF(?, ''), notas)
                WHERE id = ?
            ");
            $stmtUpd->execute(array($fechaFin, $kmFin, $finalProvId, $finalCoste, $finalGar, $notasFin, $id));

            $nextCreated = false;
            if ($crearSig && $isRenewable) {
                list($nextFecha, $nextKm) = computeNextTaskTargets(
                    $task['tipo_periodicidad'],
                    $fechaFin,
                    $kmFin,
                    $task['periodo_dias'],
                    $task['periodo_km']
                );
                $stmtIns = $pdo->prepare("
                    INSERT INTO `veh_vehiculo_tareas`
                    (vehiculo_id, tarea_maestro_id, proveedor_id, usuario_id, descripcion, tipo_periodicidad, periodo_dias, periodo_km,
                     avisar_por_tiempo_si_no_km, ultima_fecha, ultimo_km, proxima_fecha, proximo_km, estado, notas, activo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente', ?, 1)
                ");
                $stmtIns->execute(array(
                    (int)$task['vehiculo_id'],
                    $task['tarea_maestro_id'] ? (int)$task['tarea_maestro_id'] : null,
                    $finalProvId,
                    (int)$task['usuario_id'],
                    $task['descripcion'],
                    $task['tipo_periodicidad'],
                    $task['periodo_dias'],
                    $task['periodo_km'],
                    (int)$task['avisar_por_tiempo_si_no_km'],
                    $fechaFin,
                    $kmFin,
                    $nextFecha,
                    $nextKm,
                    $task['notas']
                ));
                $nextCreated = true;
            }

            echo json_encode(array(
                'success'          => true,
                'message'          => $nextCreated
                    ? ($kmFallbackUsed
                        ? 'Tarea finalizada y renovada usando por defecto el kilometraje anterior (' . $kmFin . ' km).'
                        : 'Tarea finalizada y programada la siguiente repetición.')
                    : 'Tarea marcada como finalizada.',
                'next_created'     => $nextCreated,
                'km_fallback_used' => $kmFallbackUsed,
            ));
            break;

        case 'reopen_vehiculo_tarea':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de tarea inválido.'));
                exit;
            }
            $stmtGet = $pdo->prepare("
                SELECT vt.id, vt.vehiculo_id, v.usuario_id AS veh_owner
                FROM `veh_vehiculo_tareas` vt
                INNER JOIN `veh_vehiculos` v ON v.id = vt.vehiculo_id
                WHERE vt.id = ? AND vt.activo = 1
            ");
            $stmtGet->execute(array($id));
            $task = $stmtGet->fetch();
            if (!$task || !canAccessVehicle($pdo, (int)$task['vehiculo_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Tarea no encontrada o sin permisos.'));
                exit;
            }
            $stmtReopen = $pdo->prepare("
                UPDATE `veh_vehiculo_tareas`
                SET estado = 'pendiente', fecha_finalizacion = NULL, km_finalizacion = NULL, aviso_enviado = 0
                WHERE id = ?
            ");
            $stmtReopen->execute(array($id));
            echo json_encode(array('success' => true, 'message' => 'La tarea se ha vuelto a dejar pendiente.'));
            break;

        case 'deactivate_vehiculo_tarea':
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID inválido.'));
                exit;
            }
            $stmtGet = $pdo->prepare("SELECT id, vehiculo_id FROM `veh_vehiculo_tareas` WHERE id = ? AND activo = 1 LIMIT 1");
            $stmtGet->execute(array($id));
            $task = $stmtGet->fetch();
            if (!$task || !canAccessVehicle($pdo, (int)$task['vehiculo_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Tarea no encontrada o sin permisos.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_vehiculo_tareas` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array('success' => true, 'message' => 'Tarea dada de baja.'));
            break;

        case 'send_task_alerts_email':
            $vehiculoId = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            $alertTasks = getVehiculoTareasEnriched($pdo, $userId, $isAdmin, $vehiculoId, 'proximas');
            if (empty($alertTasks)) {
                echo json_encode(array(
                    'success'       => true,
                    'email_sent'    => false,
                    'alertas_count' => 0,
                    'message'       => 'No hay tareas pendientes a menos de 1.000 km o 15 días.',
                ));
                break;
            }
            $mailErr = null;
            $sent = FuelMailer::sendTaskAlertsEmail($pdo, $user, $alertTasks, $mailErr);
            if ($sent) {
                $stmtMark = $pdo->prepare("UPDATE `veh_vehiculo_tareas` SET aviso_enviado = 1 WHERE id = ?");
                foreach ($alertTasks as $at) {
                    $stmtMark->execute(array((int)$at['id']));
                }
            }
            echo json_encode(array(
                'success'       => $sent,
                'email_sent'    => $sent,
                'alertas_count' => count($alertTasks),
                'message'       => $sent
                    ? ('Correo enviado con ' . count($alertTasks) . ' aviso(s) de mantenimiento.')
                    : ('No se pudo enviar el correo: ' . ($mailErr ? $mailErr : 'Error desconocido')),
                'error'         => $sent ? null : $mailErr,
            ));
            break;

        case 'update_user_email':
            $newEmail = trim((string)arr_get($jsonBody, 'email', isset($_POST['email']) ? $_POST['email'] : ''));
            if ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El correo electrónico no es válido.'));
                exit;
            }
            $stmtUpdEmail = $pdo->prepare("UPDATE `users` SET email = ? WHERE id = ?");
            $stmtUpdEmail->execute(array($newEmail !== '' ? $newEmail : null, $userId));
            echo json_encode(array(
                'success' => true,
                'email'   => $newEmail,
                'message' => 'Correo electrónico actualizado correctamente.',
            ));
            break;

        case 'send_report_email':
            $reportTitle = trim((string)arr_get($jsonBody, 'title', isset($_POST['title']) ? $_POST['title'] : 'Informe Control de Combustible'));
            $summaryText = trim((string)arr_get($jsonBody, 'summary', isset($_POST['summary']) ? $_POST['summary'] : ''));
            $filename    = trim((string)arr_get($jsonBody, 'filename', isset($_POST['filename']) ? $_POST['filename'] : 'Informe.pdf'));
            $pdfBase64   = (string)arr_get($jsonBody, 'pdf_base64', isset($_POST['pdf_base64']) ? $_POST['pdf_base64'] : '');
            $toEmail     = trim((string)arr_get($jsonBody, 'to_email', isset($_POST['to_email']) ? $_POST['to_email'] : ''));

            $mailErr = null;
            $sent = FuelMailer::sendReportPdfEmail($pdo, $user, $reportTitle, $summaryText, $pdfBase64, $filename, $mailErr, $toEmail);
            echo json_encode(array(
                'success' => $sent,
                'message' => $sent ? 'Informe PDF enviado correctamente por correo electrónico.' : ('No se pudo enviar el informe: ' . ($mailErr ? $mailErr : 'Error desconocido')),
                'error'   => $sent ? null : $mailErr,
            ));
            break;

        case 'list_pending_users':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede gestionar solicitudes de registro.'));
                exit;
            }
            ensureUsersValidationColumn($pdo);
            $stmtPending = $pdo->query("SELECT id, username, email, role, acceso_sistema, validado FROM `users` WHERE validado = 0 ORDER BY id DESC");
            $pending = $stmtPending ? $stmtPending->fetchAll() : array();
            echo json_encode(array('success' => true, 'pending_users' => $pending));
            break;

        case 'approve_user':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede validar usuarios.'));
                exit;
            }
            ensureUsersValidationColumn($pdo);
            $targetId = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $acceso   = trim((string)arr_get($jsonBody, 'acceso_sistema', isset($_POST['acceso_sistema']) ? $_POST['acceso_sistema'] : 'ambos'));
            if (!in_array($acceso, array('ambos', 'combustible', 'web'), true)) {
                $acceso = 'ambos';
            }
            if ($targetId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de usuario inválido.'));
                exit;
            }
            $stmtApp = $pdo->prepare("UPDATE `users` SET validado = 1, acceso_sistema = ? WHERE id = ?");
            $stmtApp->execute(array($acceso, $targetId));

            $mailSent = false;
            $mailErr  = null;
            try {
                $stmtU = $pdo->prepare("SELECT username, email FROM `users` WHERE id = ? LIMIT 1");
                $stmtU->execute(array($targetId));
                $uRow = $stmtU->fetch();
                if ($uRow && !empty($uRow['email'])) {
                    $mailSent = FuelMailer::sendRegistrationApprovedEmail($pdo, $uRow['email'], $uRow['username'], $acceso, $mailErr);
                }
            } catch (Exception $mailEx) {
                $mailErr = $mailEx->getMessage();
            }

            echo json_encode(array(
                'success'    => true,
                'email_sent' => $mailSent,
                'message'    => $mailSent
                    ? 'Usuario validado y activado correctamente. Se le ha enviado un correo de confirmación.'
                    : 'Usuario validado y activado correctamente.',
            ));
            break;

        case 'reject_user':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede rechazar solicitudes.'));
                exit;
            }
            ensureUsersValidationColumn($pdo);
            $targetId = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($targetId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de usuario inválido.'));
                exit;
            }
            $stmtRej = $pdo->prepare("UPDATE `users` SET validado = -1 WHERE id = ?");
            $stmtRej->execute(array($targetId));
            echo json_encode(array('success' => true, 'message' => 'Solicitud de usuario rechazada.'));
            break;

        case 'list_parques':
            $parques = getAccessibleParques($pdo, $userId, $isAdmin);
            $usersList = array();
            if ($isAdmin) {
                ensureUsersValidationColumn($pdo);
                $stmtUsers = $pdo->query("SELECT id, username, email, role, acceso_sistema FROM `users` WHERE validado = 1 ORDER BY username ASC");
                $usersList = $stmtUsers ? $stmtUsers->fetchAll() : array();
                $stmtAllVeh = $pdo->query("
                    SELECT v.id, v.usuario_id, v.parque_id, u.username AS propietario, v.nombre, v.matricula
                    FROM `veh_vehiculos` v
                    LEFT JOIN `users` u ON u.id = v.usuario_id
                    WHERE v.activo = 1
                    ORDER BY v.nombre ASC, v.id ASC
                ");
                $allVehs = $stmtAllVeh ? $stmtAllVeh->fetchAll() : array();
            } else {
                $stmtOwnVeh = $pdo->prepare("
                    SELECT v.id, v.usuario_id, v.parque_id, u.username AS propietario, v.nombre, v.matricula
                    FROM `veh_vehiculos` v
                    LEFT JOIN `users` u ON u.id = v.usuario_id
                    WHERE v.activo = 1 AND v.usuario_id = ?
                    ORDER BY v.nombre ASC, v.id ASC
                ");
                $stmtOwnVeh->execute(array($userId));
                $allVehs = $stmtOwnVeh->fetchAll();
            }
            echo json_encode(array(
                'success'       => true,
                'parques'       => $parques,
                'users'         => $usersList,
                'all_vehiculos' => $allVehs,
            ));
            break;

        case 'save_parque':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede crear o editar parques móviles.'));
                exit;
            }
            $id          = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $nombre      = trim((string)arr_get($jsonBody, 'nombre', isset($_POST['nombre']) ? $_POST['nombre'] : ''));
            $descripcion = trim((string)arr_get($jsonBody, 'descripcion', isset($_POST['descripcion']) ? $_POST['descripcion'] : ''));

            if ($nombre === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre del parque móvil es obligatorio.'));
                exit;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE `veh_parques` SET nombre = ?, descripcion = ? WHERE id = ? AND activo = 1");
                $stmt->execute(array($nombre, $descripcion !== '' ? $descripcion : null, $id));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare("INSERT INTO `veh_parques` (nombre, descripcion, creado_por, activo) VALUES (?, ?, ?, 1)");
                $stmt->execute(array($nombre, $descripcion !== '' ? $descripcion : null, $userId));
                $savedId = (int)$pdo->lastInsertId();
            }

            echo json_encode(array(
                'success'   => true,
                'parque_id' => $savedId,
                'message'   => $id > 0 ? 'Parque móvil actualizado.' : 'Parque móvil creado correctamente.',
            ));
            break;

        case 'assign_parque_user':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede asignar usuarios a un parque móvil.'));
                exit;
            }
            $parqueId     = (int)arr_get($jsonBody, 'parque_id', isset($_POST['parque_id']) ? $_POST['parque_id'] : 0);
            $targetUserId = (int)arr_get($jsonBody, 'usuario_id', isset($_POST['usuario_id']) ? $_POST['usuario_id'] : 0);
            $rolParque    = trim((string)arr_get($jsonBody, 'rol_parque', isset($_POST['rol_parque']) ? $_POST['rol_parque'] : 'gestor'));
            if (!in_array($rolParque, array('gestor', 'conductor', 'admin'), true)) {
                $rolParque = 'gestor';
            }
            if ($parqueId <= 0 || $targetUserId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parque móvil y usuario son obligatorios.'));
                exit;
            }
            $stmtAss = $pdo->prepare("
                INSERT INTO `veh_parque_usuarios` (parque_id, usuario_id, rol_parque, activo)
                VALUES (?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE rol_parque = VALUES(rol_parque), activo = 1
            ");
            $stmtAss->execute(array($parqueId, $targetUserId, $rolParque));
            echo json_encode(array('success' => true, 'message' => 'Usuario asignado al parque móvil.'));
            break;

        case 'remove_parque_user':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede quitar usuarios de un parque móvil.'));
                exit;
            }
            $parqueId     = (int)arr_get($jsonBody, 'parque_id', isset($_POST['parque_id']) ? $_POST['parque_id'] : 0);
            $targetUserId = (int)arr_get($jsonBody, 'usuario_id', isset($_POST['usuario_id']) ? $_POST['usuario_id'] : 0);
            if ($parqueId <= 0 || $targetUserId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parque móvil y usuario son obligatorios.'));
                exit;
            }
            $stmtRem = $pdo->prepare("UPDATE `veh_parque_usuarios` SET activo = 0 WHERE parque_id = ? AND usuario_id = ?");
            $stmtRem->execute(array($parqueId, $targetUserId));
            echo json_encode(array('success' => true, 'message' => 'Usuario retirado del parque móvil (baja lógica).'));
            break;

        case 'assign_parque_vehiculo':
            $parqueId   = (int)arr_get($jsonBody, 'parque_id', isset($_POST['parque_id']) ? $_POST['parque_id'] : 0);
            $vehiculoId = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            if ($parqueId <= 0 || $vehiculoId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parque móvil y vehículo son obligatorios.'));
                exit;
            }
            if (!userBelongsToParque($pdo, $parqueId, $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'No tienes permisos sobre este parque móvil.'));
                exit;
            }
            $stmtV = $pdo->prepare("SELECT id, usuario_id FROM `veh_vehiculos` WHERE id = ? AND activo = 1 LIMIT 1");
            $stmtV->execute(array($vehiculoId));
            $vehRow = $stmtV->fetch();
            if (!$vehRow || (!$isAdmin && (int)$vehRow['usuario_id'] !== $userId)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo puedes añadir al parque móvil vehículos creados por tu usuario (o como superusuario).'));
                exit;
            }
            $stmtUpd = $pdo->prepare("UPDATE `veh_vehiculos` SET parque_id = ? WHERE id = ? AND activo = 1");
            $stmtUpd->execute(array($parqueId, $vehiculoId));
            echo json_encode(array('success' => true, 'message' => 'Vehículo añadido al parque móvil.'));
            break;

        case 'remove_parque_vehiculo':
            $parqueId   = (int)arr_get($jsonBody, 'parque_id', isset($_POST['parque_id']) ? $_POST['parque_id'] : 0);
            $vehiculoId = (int)arr_get($jsonBody, 'vehiculo_id', isset($_POST['vehiculo_id']) ? $_POST['vehiculo_id'] : 0);
            if ($parqueId <= 0 || $vehiculoId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parque móvil y vehículo son obligatorios.'));
                exit;
            }
            $stmtV = $pdo->prepare("SELECT id, usuario_id, parque_id FROM `veh_vehiculos` WHERE id = ? AND activo = 1 LIMIT 1");
            $stmtV->execute(array($vehiculoId));
            $vehRow = $stmtV->fetch();
            if (!$vehRow || (!$isAdmin && (int)$vehRow['usuario_id'] !== $userId)) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el creador del vehículo o un superusuario puede retirarlo del parque móvil.'));
                exit;
            }
            $stmtUpd = $pdo->prepare("UPDATE `veh_vehiculos` SET parque_id = NULL WHERE id = ? AND parque_id = ?");
            $stmtUpd->execute(array($vehiculoId, $parqueId));
            echo json_encode(array('success' => true, 'message' => 'Vehículo retirado del parque móvil (pasa a personal).'));
            break;

        case 'deactivate_parque':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede dar de baja un parque móvil.'));
                exit;
            }
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID de parque inválido.'));
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `veh_parques` SET activo = 0 WHERE id = ?");
            $stmt->execute(array($id));
            echo json_encode(array('success' => true, 'message' => 'Parque móvil dado de baja lógica (activo = 0).'));
            break;

        case 'list_inactive_records':
            $inVehParams = array();
            $inVehAccess = buildVehicleAccessClause('v', $userId, $isAdmin, $inVehParams);
            $stmtInVeh = $pdo->prepare("
                SELECT v.id, v.usuario_id, u.username AS propietario, v.nombre, v.matricula
                FROM `veh_vehiculos` v
                LEFT JOIN `users` u ON u.id = v.usuario_id
                WHERE v.activo = 0 AND {$inVehAccess}
                ORDER BY v.id DESC
            ");
            $stmtInVeh->execute($inVehParams);
            $inVeh = $stmtInVeh->fetchAll();

            $inRepParams = array();
            $inRepAccess = buildVehicleAccessClause('v', $userId, $isAdmin, $inRepParams);
            $stmtInRep = $pdo->prepare("
                SELECT r.id, r.vehiculo_id, r.usuario_id, u.username AS propietario, v.nombre AS vehiculo_nombre, r.fecha, r.litros, r.importe_total, r.km_odometro
                FROM `veh_repostajes` r
                LEFT JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id
                LEFT JOIN `users` u ON u.id = r.usuario_id
                WHERE r.activo = 0 AND ({$inRepAccess} OR r.usuario_id = ?)
                ORDER BY r.fecha DESC, r.id DESC
                LIMIT 2000
            ");
            $inRepParams[] = (int)$userId;
            $stmtInRep->execute($inRepParams);
            $inRep = $stmtInRep->fetchAll();
            echo json_encode(array(
                'success'    => true,
                'vehiculos'  => $inVeh,
                'repostajes' => $inRep,
            ));
            break;

        case 'reactivate_records':
            $tipo = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : ''));
            $id   = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);

            if ($tipo === 'all_repostajes') {
                if ($isAdmin) {
                    $stmt = $pdo->prepare("UPDATE `veh_repostajes` SET activo = 1 WHERE activo = 0");
                    $stmt->execute();
                } else {
                    $allParams = array();
                    $allAccess = buildVehicleAccessClause('v', $userId, false, $allParams);
                    $allParams[] = (int)$userId;
                    $stmt = $pdo->prepare("
                        UPDATE `veh_repostajes` r
                        LEFT JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id
                        SET r.activo = 1
                        WHERE r.activo = 0 AND ({$allAccess} OR r.usuario_id = ?)
                    ");
                    $stmt->execute($allParams);
                }
                echo json_encode(array('success' => true, 'affected' => $stmt->rowCount(), 'message' => 'Repostajes inactivos reactivados (activo = 1).'));
            } elseif ($tipo === 'repostaje' && $id > 0) {
                $stmtChk = $pdo->prepare("SELECT id, vehiculo_id, usuario_id FROM `veh_repostajes` WHERE id = ? LIMIT 1");
                $stmtChk->execute(array($id));
                $repRow = $stmtChk->fetch();
                if (!$repRow || (!$isAdmin && (int)$repRow['usuario_id'] !== $userId && !canAccessVehicle($pdo, (int)$repRow['vehiculo_id'], $userId, false))) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'No tienes permisos para reactivar este repostaje.'));
                    exit;
                }
                $stmt = $pdo->prepare("UPDATE `veh_repostajes` SET activo = 1 WHERE id = ?");
                $stmt->execute(array($id));
                echo json_encode(array('success' => true, 'affected' => $stmt->rowCount(), 'message' => 'Repostaje reactivado (activo = 1).'));
            } elseif ($tipo === 'vehiculo' && $id > 0) {
                $vParams = array($id);
                $vAccess = buildVehicleAccessClause('v', $userId, $isAdmin, $vParams);
                $stmtChk = $pdo->prepare("SELECT v.id FROM `veh_vehiculos` v WHERE v.id = ? AND {$vAccess} LIMIT 1");
                $stmtChk->execute($vParams);
                if (!$stmtChk->fetch()) {
                    http_response_code(403);
                    echo json_encode(array('success' => false, 'error' => 'No tienes permisos para reactivar este vehículo.'));
                    exit;
                }
                $stmt = $pdo->prepare("UPDATE `veh_vehiculos` SET activo = 1 WHERE id = ?");
                $stmt->execute(array($id));
                echo json_encode(array('success' => true, 'affected' => $stmt->rowCount(), 'message' => 'Vehículo reactivado (activo = 1).'));
            } elseif ($tipo === 'batch') {
                $vehIds = array_values(array_filter(array_map('intval', (array)arr_get($jsonBody, 'vehiculo_ids', array())), function ($x) { return $x > 0; }));
                $repIds = array_values(array_filter(array_map('intval', (array)arr_get($jsonBody, 'repostaje_ids', array())), function ($x) { return $x > 0; }));
                $affected = 0;

                if (!empty($vehIds)) {
                    $ph = implode(',', array_fill(0, count($vehIds), '?'));
                    $vParams = $vehIds;
                    $vAccess = buildVehicleAccessClause('v', $userId, $isAdmin, $vParams);
                    $stmt = $pdo->prepare("UPDATE `veh_vehiculos` v SET v.activo = 1 WHERE v.id IN ($ph) AND v.activo = 0 AND {$vAccess}");
                    $stmt->execute($vParams);
                    $affected += $stmt->rowCount();
                }
                if (!empty($repIds)) {
                    $ph = implode(',', array_fill(0, count($repIds), '?'));
                    if ($isAdmin) {
                        $stmt = $pdo->prepare("UPDATE `veh_repostajes` SET activo = 1 WHERE id IN ($ph) AND activo = 0");
                        $stmt->execute($repIds);
                    } else {
                        $rParams = $repIds;
                        $rAccess = buildVehicleAccessClause('v', $userId, false, $rParams);
                        $rParams[] = (int)$userId;
                        $stmt = $pdo->prepare("
                            UPDATE `veh_repostajes` r
                            LEFT JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id
                            SET r.activo = 1
                            WHERE r.id IN ($ph) AND r.activo = 0 AND ({$rAccess} OR r.usuario_id = ?)
                        ");
                        $stmt->execute($rParams);
                    }
                    $affected += $stmt->rowCount();
                }
                echo json_encode(array('success' => true, 'affected' => $affected, 'message' => "Se han reactivado $affected registros seleccionados."));
            } else {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parámetros de reactivación inválidos.'));
            }
            break;

        case 'purge_inactive_records':
            // Baja física definitiva EXCLUSIVA para registros en papelera (activo = 0)
            $tipo = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : ''));
            $id   = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);

            $vehIds = array();
            $repIds = array();
            if ($tipo === 'vehiculo' && $id > 0) {
                $vehIds = array($id);
            } elseif ($tipo === 'repostaje' && $id > 0) {
                $repIds = array($id);
            } elseif ($tipo === 'batch') {
                $vehIds = array_values(array_filter(array_map('intval', (array)arr_get($jsonBody, 'vehiculo_ids', array())), function ($x) { return $x > 0; }));
                $repIds = array_values(array_filter(array_map('intval', (array)arr_get($jsonBody, 'repostaje_ids', array())), function ($x) { return $x > 0; }));
            } else {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'Parámetros de borrado definitivo inválidos.'));
                exit;
            }

            $deleted = 0;
            if (!empty($repIds)) {
                $ph = implode(',', array_fill(0, count($repIds), '?'));
                if ($isAdmin) {
                    $stmt = $pdo->prepare("DELETE FROM `veh_repostajes` WHERE id IN ($ph) AND activo = 0");
                    $stmt->execute($repIds);
                } else {
                    $rParams = $repIds;
                    $rAccess = buildVehicleAccessClause('v', $userId, false, $rParams);
                    $rParams[] = (int)$userId;
                    $stmt = $pdo->prepare("
                        DELETE r FROM `veh_repostajes` r
                        LEFT JOIN `veh_vehiculos` v ON v.id = r.vehiculo_id
                        WHERE r.id IN ($ph) AND r.activo = 0 AND ({$rAccess} OR r.usuario_id = ?)
                    ");
                    $stmt->execute($rParams);
                }
                $deleted += $stmt->rowCount();
            }
            if (!empty($vehIds)) {
                $stmtChkRep = $pdo->prepare("SELECT COUNT(*) FROM `veh_repostajes` WHERE vehiculo_id = ?");
                $stmtChkTar = $pdo->prepare("SELECT COUNT(*) FROM `veh_vehiculo_tareas` WHERE vehiculo_id = ?");
                $blockedVehIds = array();
                $allowedVehIds = array();
                foreach ($vehIds as $vid) {
                    $stmtChkRep->execute(array($vid));
                    $cntR = (int)$stmtChkRep->fetchColumn();
                    $stmtChkTar->execute(array($vid));
                    $cntT = (int)$stmtChkTar->fetchColumn();
                    if ($cntR > 0 || $cntT > 0) {
                        $blockedVehIds[] = $vid;
                    } else {
                        $allowedVehIds[] = $vid;
                    }
                }
                if (!empty($allowedVehIds)) {
                    $ph = implode(',', array_fill(0, count($allowedVehIds), '?'));
                    if ($isAdmin) {
                        $stmt = $pdo->prepare("DELETE FROM `veh_vehiculos` WHERE id IN ($ph) AND activo = 0");
                        $stmt->execute($allowedVehIds);
                    } else {
                        $vParams = $allowedVehIds;
                        $vAccess = buildVehicleAccessClause('v', $userId, false, $vParams);
                        $stmt = $pdo->prepare("DELETE v FROM `veh_vehiculos` v WHERE v.id IN ($ph) AND v.activo = 0 AND {$vAccess}");
                        $stmt->execute($vParams);
                    }
                    $deleted += $stmt->rowCount();
                }
                if (!empty($blockedVehIds) && $deleted === 0) {
                    http_response_code(409);
                    echo json_encode(array(
                        'success' => false,
                        'error'   => 'No se puede borrar definitivamente el vehículo (' . implode(', ', $blockedVehIds) . ') porque tiene repostajes o tareas asociadas. Elimina primero sus registros dependientes.',
                    ));
                    exit;
                }
            }
            echo json_encode(array(
                'success' => true,
                'deleted' => $deleted,
                'message' => "Borrado definitivo completado ($deleted registros eliminados de la base de datos).",
            ));
            break;

        case 'list_ocr_templates':
            ensureOcrTemplatesTable($pdo);
            $tipo = trim((string)(isset($_GET['tipo']) ? $_GET['tipo'] : arr_get($jsonBody, 'tipo', '')));
            if ($tipo !== '') {
                $stmtT = $pdo->prepare("SELECT id, usuario_id, tipo, nombre_formato, keywords_json, zones_json, created_at FROM `veh_ocr_templates` WHERE activo = 1 AND tipo = ? ORDER BY id DESC");
                $stmtT->execute(array($tipo));
            } else {
                $stmtT = $pdo->query("SELECT id, usuario_id, tipo, nombre_formato, keywords_json, zones_json, created_at FROM `veh_ocr_templates` WHERE activo = 1 ORDER BY id DESC");
            }
            echo json_encode(array(
                'success'   => true,
                'templates' => $stmtT ? $stmtT->fetchAll() : array(),
            ));
            break;

        case 'save_ocr_template':
            ensureOcrTemplatesTable($pdo);
            $id            = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $tipo          = trim((string)arr_get($jsonBody, 'tipo', isset($_POST['tipo']) ? $_POST['tipo'] : 'factura'));
            if (!in_array($tipo, array('factura', 'surtidor', 'odometro'), true)) $tipo = 'factura';
            $nombreFormato = trim((string)arr_get($jsonBody, 'nombre_formato', isset($_POST['nombre_formato']) ? $_POST['nombre_formato'] : ''));
            $keywordsJson  = arr_get($jsonBody, 'keywords_json', isset($_POST['keywords_json']) ? $_POST['keywords_json'] : '[]');
            $zonesJson     = arr_get($jsonBody, 'zones_json', isset($_POST['zones_json']) ? $_POST['zones_json'] : '{}');
            if (is_array($keywordsJson)) $keywordsJson = json_encode($keywordsJson);
            if (is_array($zonesJson)) $zonesJson = json_encode($zonesJson);

            if ($nombreFormato === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El nombre del formato es obligatorio.'));
                exit;
            }
            if ($id > 0) {
                $stmtT = $pdo->prepare("UPDATE `veh_ocr_templates` SET tipo = ?, nombre_formato = ?, keywords_json = ?, zones_json = ? WHERE id = ? AND activo = 1");
                $stmtT->execute(array($tipo, $nombreFormato, $keywordsJson, $zonesJson, $id));
                $savedId = $id;
            } else {
                $stmtT = $pdo->prepare("INSERT INTO `veh_ocr_templates` (usuario_id, tipo, nombre_formato, keywords_json, zones_json, activo) VALUES (?, ?, ?, ?, ?, 1)");
                $stmtT->execute(array($userId, $tipo, $nombreFormato, $keywordsJson, $zonesJson));
                $savedId = (int)$pdo->lastInsertId();
            }
            echo json_encode(array(
                'success'     => true,
                'template_id' => $savedId,
                'message'     => 'Formato OCR guardado correctamente para futuras ocasiones.',
            ));
            break;

        case 'deactivate_ocr_template':
            ensureOcrTemplatesTable($pdo);
            $id = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($id > 0) {
                $stmtT = $pdo->prepare("UPDATE `veh_ocr_templates` SET activo = 0 WHERE id = ?");
                $stmtT->execute(array($id));
            }
            echo json_encode(array('success' => true, 'message' => 'Plantilla OCR desactivada.'));
            break;

        case 'get_parametros':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede acceder a los parámetros del sistema.'));
                exit;
            }
            echo json_encode(array(
                'success'    => true,
                'parametros' => getSystemParametros($pdo),
            ));
            break;

        case 'save_parametros':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede modificar los parámetros del sistema.'));
                exit;
            }
            ensureParametrosTable($pdo);
            $inactWeb = max(1, (int)arr_get($jsonBody, 'inactividad_web_min', isset($_POST['inactividad_web_min']) ? $_POST['inactividad_web_min'] : 30));
            $inactApp = max(1, (int)arr_get($jsonBody, 'inactividad_app_min', isset($_POST['inactividad_app_min']) ? $_POST['inactividad_app_min'] : 60));
            $diasAviso = max(0, (int)arr_get($jsonBody, 'tarea_dias_aviso', isset($_POST['tarea_dias_aviso']) ? $_POST['tarea_dias_aviso'] : 15));
            $kmAviso = max(0, (int)arr_get($jsonBody, 'tarea_km_aviso', isset($_POST['tarea_km_aviso']) ? $_POST['tarea_km_aviso'] : 1000));

            $toSave = array(
                'inactividad_web_min' => (string)$inactWeb,
                'inactividad_app_min' => (string)$inactApp,
                'tarea_dias_aviso'    => (string)$diasAviso,
                'tarea_km_aviso'      => (string)$kmAviso,
            );
            $stmtP = $pdo->prepare("INSERT INTO `veh_parametros` (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
            foreach ($toSave as $k => $v) {
                $stmtP->execute(array($k, $v));
            }
            echo json_encode(array(
                'success'    => true,
                'parametros' => getSystemParametros($pdo),
                'message'    => 'Parámetros del sistema actualizados correctamente.',
            ));
            break;

        case 'list_mejoras':
            ensureMejorasTables($pdo);
            $sqlMej = "
                SELECT id, fecha, titulo, descripcion, ambito, activo, created_at, updated_at
                FROM `veh_mejoras_log`
                WHERE eliminado = 0
                  AND fecha >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)
                  AND LOWER(titulo) NOT LIKE '%superusuario%'
                  AND LOWER(descripcion) NOT LIKE '%superusuario%'
                  AND LOWER(titulo) NOT LIKE '%superadmin%'
                  AND LOWER(descripcion) NOT LIKE '%superadmin%'
            ";
            if (!$isAdmin) {
                $sqlMej .= " AND activo = 1 ";
            }
            $sqlMej .= " ORDER BY fecha DESC, id DESC ";
            $rowsMej = $pdo->query($sqlMej)->fetchAll();
            $badgeInfo = getMejorasBadgeInfo($pdo, $userId);
            echo json_encode(array(
                'success'          => true,
                'mejoras'          => $rowsMej,
                'mejoras_nuevas'   => $badgeInfo['mejoras_nuevas'],
                'latest_mejora_id' => $badgeInfo['latest_mejora_id'],
            ));
            break;

        case 'mark_mejoras_seen':
            ensureMejorasTables($pdo);
            $maxId = (int)$pdo->query("
                SELECT COALESCE(MAX(id), 0)
                FROM `veh_mejoras_log`
                WHERE eliminado = 0 AND activo = 1 AND fecha >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)
            ")->fetchColumn();
            $reqId = (int)arr_get($jsonBody, 'last_seen_id', isset($_POST['last_seen_id']) ? $_POST['last_seen_id'] : 0);
            $seenId = max($maxId, $reqId);
            $stmtSeen = $pdo->prepare("
                INSERT INTO `veh_mejoras_vistas` (user_id, last_seen_id)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE last_seen_id = GREATEST(last_seen_id, VALUES(last_seen_id))
            ");
            $stmtSeen->execute(array($userId, $seenId));
            echo json_encode(array(
                'success'          => true,
                'mejoras_nuevas'   => 0,
                'latest_mejora_id' => $maxId,
            ));
            break;

        case 'save_mejora':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede crear o modificar mejoras.'));
                exit;
            }
            ensureMejorasTables($pdo);
            $mId     = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $mFecha  = trim((string)arr_get($jsonBody, 'fecha', isset($_POST['fecha']) ? $_POST['fecha'] : date('Y-m-d')));
            $mTitulo = trim((string)arr_get($jsonBody, 'titulo', isset($_POST['titulo']) ? $_POST['titulo'] : ''));
            $mDesc   = trim((string)arr_get($jsonBody, 'descripcion', isset($_POST['descripcion']) ? $_POST['descripcion'] : ''));
            $mAmbito = trim((string)arr_get($jsonBody, 'ambito', isset($_POST['ambito']) ? $_POST['ambito'] : 'ambos'));
            $mActivo = (int)arr_get($jsonBody, 'activo', isset($_POST['activo']) ? $_POST['activo'] : 1) ? 1 : 0;

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $mFecha)) {
                $mFecha = date('Y-m-d');
            }
            if (!in_array($mAmbito, array('web', 'app', 'ambos'), true)) {
                $mAmbito = 'ambos';
            }
            if ($mTitulo === '' || $mDesc === '') {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'El título y la descripción de la mejora son obligatorios.'));
                exit;
            }

            if ($mId > 0) {
                $stmtU = $pdo->prepare("
                    UPDATE `veh_mejoras_log`
                    SET fecha = ?, titulo = ?, descripcion = ?, ambito = ?, activo = ?
                    WHERE id = ? AND eliminado = 0
                ");
                $stmtU->execute(array($mFecha, $mTitulo, $mDesc, $mAmbito, $mActivo, $mId));
                $msg = 'Mejora actualizada correctamente.';
            } else {
                $stmtI = $pdo->prepare("
                    INSERT INTO `veh_mejoras_log` (fecha, titulo, descripcion, ambito, activo, eliminado)
                    VALUES (?, ?, ?, ?, ?, 0)
                ");
                $stmtI->execute(array($mFecha, $mTitulo, $mDesc, $mAmbito, $mActivo));
                $mId = (int)$pdo->lastInsertId();
                $msg = 'Mejora añadida al log correctamente.';
            }
            echo json_encode(array('success' => true, 'id' => $mId, 'message' => $msg));
            break;

        case 'toggle_mejora':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede cambiar el estado de una mejora.'));
                exit;
            }
            ensureMejorasTables($pdo);
            $mId = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            $mActivo = (int)arr_get($jsonBody, 'activo', isset($_POST['activo']) ? $_POST['activo'] : 0) ? 1 : 0;
            if ($mId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID inválido.'));
                exit;
            }
            $stmtT = $pdo->prepare("UPDATE `veh_mejoras_log` SET activo = ? WHERE id = ? AND eliminado = 0");
            $stmtT->execute(array($mActivo, $mId));
            echo json_encode(array(
                'success' => true,
                'message' => $mActivo ? 'Mejora activada y visible.' : 'Mejora marcada como inactiva.',
            ));
            break;

        case 'delete_mejora':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(array('success' => false, 'error' => 'Solo el superusuario puede eliminar mejoras.'));
                exit;
            }
            ensureMejorasTables($pdo);
            $mId = (int)arr_get($jsonBody, 'id', isset($_POST['id']) ? $_POST['id'] : 0);
            if ($mId <= 0) {
                http_response_code(400);
                echo json_encode(array('success' => false, 'error' => 'ID inválido.'));
                exit;
            }
            $stmtD = $pdo->prepare("UPDATE `veh_mejoras_log` SET eliminado = 1, activo = 0 WHERE id = ?");
            $stmtD->execute(array($mId));
            echo json_encode(array('success' => true, 'message' => 'Mejora eliminada del log.'));
            break;

        default:
            http_response_code(400);
            echo json_encode(array(
                'success' => false,
                'error'   => "Acción no reconocida: $action"
            ));
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'error'   => 'Error interno en el servidor: ' . $e->getMessage()
    ));
}
