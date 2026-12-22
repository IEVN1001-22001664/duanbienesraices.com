<?php
/**
 * Integración con la API de Tokko Broker (solo lectura).
 *
 * - tokko_sincronizar() descarga todas las propiedades activas y guarda una
 *   copia "limpia" en data/tokko/propiedades.json. Solo se guardan campos
 *   públicos: nunca internal_data (dueños, comisiones, notas), la sucursal,
 *   el asesor ni la dirección real.
 * - tokko_actualizar_destacados() rellena destacados.json con esos datos: el
 *   panel solo elige qué propiedades van y en qué orden; textos, precio y
 *   fotos vienen siempre de Tokko. Las fotos se copian a WebP en uploads/destacados/.
 * - El sitio nunca espera a Tokko: lee los JSON locales y, si la copia tiene más
 *   de TOKKO_VIGENCIA, la actualiza después de enviar la página (ver
 *   tokko_refrescar_al_terminar()).
 *
 * La clave va en config.local.php: define('TOKKO_API_KEY', '…'); nunca llega al navegador.
 */

declare(strict_types=1);

const TOKKO_API = 'https://www.tokkobroker.com/api/v1/';
const TOKKO_VIGENCIA = 15 * 60;          // la copia local se renueva cada 15 min (pedido del cliente, 17 nov 2026)
const TOKKO_ARCHIVO = 'tokko/propiedades.json';
// Versión de los campos que guarda tokko_normalizar(). Subirla al agregar o cambiar campos:
// una copia con otra versión se vuelve a bajar de Tokko en la siguiente visita.
const TOKKO_FORMATO = 2;
const TOKKO_FOTOS_DESTACADO = 1;           // en destacados solo la portada (la futura /propiedades usará todas)
const TOKKO_TAMANOS_DESTACADO = ['card' => [720, 540, 'recortar'], 'full' => [1400, 1050, 'ajustar']];
const TOKKO_TAMANO_PORTADA = ['card' => [720, 540, 'recortar']];   // portada de cada propiedad en /propiedades
// Fotos que se pueden deslizar en las tarjetas (portada incluida; 25 nov 2026). Las que faltan se copian
// poco a poco: como máximo TOKKO_FOTOS_POR_RONDA nuevas en cada sincronización, para no pasar del tiempo límite.
const TOKKO_FOTOS_TARJETA = 5;
// En escritorio (mouse) las tarjetas muestran solo la portada (25 nov 2026, a pedido del cliente): las
// fotos se siguen copiando y se pintan, pero la clase .fotos-solo-tactil hace que estilos.css y main.js
// no dejen deslizarlas ni muestren flechas y puntos con mouse. Para volver a activarlas, poner true.
const FOTOS_TARJETA_ESCRITORIO = false;
const TOKKO_FOTOS_POR_RONDA = 150;    // ~0.6 s cada una: ~90 s por ronda (la sincronización tiene 300 s)

/** Nombres de Tokko (en español de Argentina) → como se dicen en México. */
const TOKKO_TRADUCCIONES = [
    'Cloaca' => 'Drenaje', 'Agua Corriente' => 'Agua', 'Pileta' => 'Alberca', 'Pileta Cubierta' => 'Alberca techada',
    'Piletero' => 'Mantenimiento de alberca', 'Amoblado' => 'Amueblado', 'Quincho' => 'Área de asador', 'Parrilla' => 'Asador',
    'Living comedor' => 'Sala comedor', 'Baulera' => 'Bodega', 'Dependencia' => 'Cuarto de servicio', 'Encargado' => 'Conserje',
    'Cochera subterránea' => 'Estacionamiento subterráneo', 'Garagistas' => 'Valet parking', 'Toilette' => 'Medio baño',
    'Seguridad 24hs' => 'Seguridad 24 h', 'Armarios Empotrados' => 'Clósets', 'SUM' => 'Salón de usos múltiples',
    'Luminoso' => 'Iluminado', 'Hall' => 'Recibidor', 'Escritorio' => 'Estudio', 'Lavadero' => 'Cuarto de lavado',
    'Comedor diario' => 'Desayunador', 'Celular' => 'Señal de celular', 'Energia trifasica' => 'Energía trifásica',
    'Accesibilidad C/ Movilidad Reducida' => 'Accesible para movilidad reducida', 'Aire Acondicionado individual' => 'Aire acondicionado',
    'Barrio privado' => 'Fraccionamiento privado', 'Una Planta' => 'Una planta',
];

/** ¿Hay clave de Tokko configurada? */
function tokko_activo(): bool
{
    return defined('TOKKO_API_KEY') && TOKKO_API_KEY !== '';
}

/**
 * GET a la API. Devuelve el JSON decodificado o lanza RuntimeException
 * (el mensaje nunca incluye la clave).
 */
function tokko_pedir(string $ruta, array $parametros = []): array
{
    if (!tokko_activo()) {
        throw new RuntimeException('Falta TOKKO_API_KEY en config.local.php.');
    }
    $url = TOKKO_API . $ruta . '?' . http_build_query($parametros + ['key' => TOKKO_API_KEY, 'format' => 'json', 'lang' => 'es_ar']);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $respuesta = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);
    if (!is_string($respuesta) || $codigo !== 200) {
        throw new RuntimeException('Tokko respondió ' . ($codigo ?: 'sin conexión') . ($errorCurl ? ' (' . $errorCurl . ')' : '') . '.');
    }
    $json = json_decode($respuesta, true);
    if (!is_array($json)) {
        throw new RuntimeException('Tokko devolvió una respuesta que no es JSON.');
    }
    return $json;
}

// =============================================================================
// Copia local de las propiedades
// =============================================================================

/** Propiedades guardadas en data/tokko/propiedades.json (sin llamar a Tokko). */
function tokko_propiedades(): array
{
    static $intentado = false;
    $datos = leer_json(TOKKO_ARCHIVO, ['propiedades' => []]);
    // Copia de un formato anterior (p. ej. justo después de un deploy): se baja otra vez
    // en esta misma visita, una sola vez. Si Tokko falla, no se usan datos incompletos.
    if (($datos['formato'] ?? 1) !== TOKKO_FORMATO && !empty($datos['propiedades'])) {
        if (!$intentado && tokko_activo()) {
            $intentado = true;
            try {
                tokko_sincronizar();
                $datos = leer_json(TOKKO_ARCHIVO, ['propiedades' => []]);
            } catch (Throwable $e) {
                error_log('[duan] Tokko: no se pudo actualizar el formato de la copia local: ' . $e->getMessage());
            }
        }
        if (($datos['formato'] ?? 1) !== TOKKO_FORMATO) {
            return [];
        }
    }
    return is_array($datos['propiedades'] ?? null) ? $datos['propiedades'] : [];
}

/** Una propiedad de la copia local por su id de Tokko (el índice se arma una vez por visita). */
function tokko_propiedad(int $id): ?array
{
    static $indice = null;
    if ($indice === null) {
        $indice = [];
        foreach (tokko_propiedades() as $p) {
            $indice[(int) ($p['id'] ?? 0)] = $p;
        }
    }
    return $indice[$id] ?? null;
}

/**
 * Fecha (timestamp) de la última sincronización completa; 0 si nunca.
 * Cuenta también portadas.json, que se escribe al final de tokko_sincronizar_todo():
 * si faltan las portadas, la copia se considera vieja y se completa en segundo plano.
 */
function tokko_ultima_sincronizacion(): int
{
    $ruta = DIR_DATA . '/' . TOKKO_ARCHIVO;
    $portadas = DIR_DATA . '/tokko/portadas.json';
    if (!is_file($ruta) || !is_file($portadas)) {
        return 0;
    }
    return min((int) filemtime($ruta), (int) filemtime($portadas));
}

/**
 * Descarga todas las propiedades activas de Tokko y reescribe la copia local.
 * Si algo falla, la copia anterior se queda como estaba. Devuelve cuántas hay.
 */
function tokko_sincronizar(): int
{
    $propiedades = [];
    $limite = 50;
    for ($offset = 0; $offset < 5000; $offset += $limite) {
        $pagina = tokko_pedir('property/', ['limit' => $limite, 'offset' => $offset]);
        foreach ($pagina['objects'] ?? [] as $p) {
            if (is_array($p) && ($n = tokko_normalizar($p))) {
                $propiedades[] = $n;
            }
        }
        $total = (int) ($pagina['meta']['total_count'] ?? 0);
        if ($offset + $limite >= $total || empty($pagina['objects'])) {
            break;
        }
    }

    $ruta = DIR_DATA . '/' . TOKKO_ARCHIVO;
    if (!is_dir(dirname($ruta))) {
        mkdir(dirname($ruta), 0755, true);
    }
    $json = json_encode(['actualizado' => date('c'), 'formato' => TOKKO_FORMATO, 'propiedades' => $propiedades],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $tmp = $ruta . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $ruta)) {
        @unlink($tmp);
        throw new RuntimeException('No se pudo guardar data/' . TOKKO_ARCHIVO . '.');
    }
    clearstatcache(true, $ruta);
    return count($propiedades);
}

/** "Casa nueva en Venta en León" → "casa-nueva-en-venta-en-leon" (máx. 70 caracteres). */
function tokko_slug(string $texto): string
{
    $texto = mb_strtolower(tokko_texto($texto));
    $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    $texto = trim((string) preg_replace('/[^a-z0-9]+/', '-', $texto), '-');
    if (strlen($texto) > 70) {
        // Corta en el último guion para no dejar palabras a medias
        $corto = substr($texto, 0, 71);
        $texto = substr($corto, 0, (int) strrpos($corto, '-')) ?: substr($texto, 0, 70);
    }
    $texto = trim($texto, '-');
    return $texto !== '' ? $texto : 'propiedad';
}

/** URL de la ficha propia de una propiedad. */
function url_propiedad(array $prop): string
{
    return '/propiedades/' . $prop['slug'];
}

/**
 * Clave de la liga para colegas (/ficha/{clave}): no revela el id y no se puede adivinar.
 * El CRM calcula la MISMA clave (src/lib/colleague-link.ts), así que no hace falta conectar los dos
 * sistemas: sale de TOKKO_API_KEY, que ambos tienen. Si esa llave cambia, las ligas ya enviadas dejan
 * de abrir. Si se modifica esta fórmula, hay que cambiarla también en el CRM.
 */
function clave_colegas(int $id): string
{
    return substr(hash_hmac('sha256', 'colegas:' . $id, TOKKO_API_KEY), 0, 24);
}

/** Propiedad activa que corresponde a una clave de colegas, o null. */
function propiedad_por_clave_colegas(string $clave): ?array
{
    if (!tokko_activo() || !preg_match('/^[a-f0-9]{24}$/', $clave)) {
        return null;
    }
    foreach (tokko_propiedades() as $p) {
        if (hash_equals(clave_colegas((int) $p['id']), $clave)) {
            return $p;
        }
    }
    return null;
}

/** Texto limpio: sin espacios dobles, tabuladores ni saltos de línea. */
function tokko_texto(mixed $valor): string
{
    return trim((string) preg_replace('/\s+/u', ' ', (string) $valor));
}

/**
 * Convierte una propiedad de la API al formato propio, con SOLO datos públicos.
 * Devuelve null si no tiene lo mínimo (id, título y una operación con precio).
 */
function tokko_normalizar(array $p): ?array
{
    $id = (int) ($p['id'] ?? 0);
    // En Tokko el título que el equipo escribe es la «dirección pública» (fake_address); es lo que
    // muestran el panel y el sitio de Tokko. publication_title lo arma Tokko solo («Casa en León»).
    // Si en la dirección pública escribieron una dirección real (C.P. o «km»), se usa el automático.
    $tituloTokko = tokko_texto($p['publication_title'] ?? '');
    $titulo = tokko_texto($p['fake_address'] ?? '');
    if ($titulo === '' || preg_match('/\b\d{5}\b|\bkm\b/iu', $titulo)) {
        $titulo = $tituloTokko;
    }
    if ($id <= 0 || $titulo === '') {
        return null;
    }

    $operaciones = [];
    foreach ($p['operations'] ?? [] as $op) {
        $precio = $op['prices'][0] ?? null;
        $tipo = match (mb_strtolower((string) ($op['operation_type'] ?? ''))) {
            'venta' => 'venta',
            'alquiler', 'alquiler temporario', 'renta' => 'renta',
            default => null,
        };
        if ($tipo && is_array($precio)) {
            $operaciones[] = [
                'tipo'   => $tipo,
                'precio' => is_numeric($precio['price'] ?? null) ? $precio['price'] + 0 : 0,
                'moneda' => in_array($precio['currency'] ?? '', ['MXN', 'USD'], true) ? $precio['currency'] : 'MXN',
            ];
        }
    }
    if (!$operaciones) {
        return null;
    }

    // Fotos en el orden de Tokko, con la portada primero; los planos van aparte.
    $fotos = [];
    foreach ($p['photos'] ?? [] as $f) {
        // «image» es la versión de Tokko a 1200 px; la original puede pesar 7 MB y pasar de 50 MP.
        $url = (string) ($f['image'] ?? '') ?: (string) ($f['original'] ?? '');
        if (!str_starts_with($url, 'https://')) {
            continue;
        }
        $fotos[] = [
            'url'     => $url,
            'mini'    => (string) ($f['thumb'] ?? ''),
            'plano'   => !empty($f['is_blueprint']),
            'portada' => !empty($f['is_front_cover']),
            'orden'   => (int) ($f['order'] ?? 0),
        ];
    }
    usort($fotos, fn($a, $b) => [$b['portada'], $a['orden']] <=> [$a['portada'], $b['orden']]);

    $videos = [];
    foreach ($p['videos'] ?? [] as $v) {
        if (!empty($v['url']) && str_starts_with((string) $v['url'], 'https://')) {
            $videos[] = ['proveedor' => (string) ($v['provider'] ?? ''), 'url' => (string) $v['url'], 'titulo' => tokko_texto($v['title'] ?? '')];
        }
    }

    // "Guanajuato | León | Fracc. X" → "Fracc. X, León"
    $partes = array_values(array_filter(array_map('trim', explode('|', (string) ($p['location']['short_location'] ?? ''))),
        fn($x) => $x !== '' && !in_array(mb_strtolower($x), ['méxico', 'mexico'], true)));
    // "Guanajuato | San Felipe | San Felipe" → sin el nombre repetido
    $partes = array_values(array_filter($partes, fn($x, $i) => $i === 0 || mb_strtolower($x) !== mb_strtolower($partes[$i - 1]), ARRAY_FILTER_USE_BOTH));
    $lat = (float) ($p['geo_lat'] ?? 0);
    $lng = (float) ($p['geo_long'] ?? 0);
    // Solo si parecen coordenadas válidas de México (Tokko a veces deja 0 o vacío)
    $geoValida = $lat > 14 && $lat < 33 && $lng < -86 && $lng > -119;
    $zonaGeo = $geoValida ? [round($lat, 2), round($lng, 2)] : null;
    $ubicacion = match (true) {
        count($partes) >= 3 => $partes[count($partes) - 1] . ', ' . $partes[count($partes) - 2],
        count($partes) === 2 => $partes[1] . ', ' . $partes[0],
        default => $partes[0] ?? '',
    };

    $tipo = tokko_texto($p['type']['name'] ?? '');
    $tipo = ['Depósito' => 'Bodega', 'Galpón' => 'Bodega', 'PH' => 'Departamento'][$tipo] ?? $tipo;

    $numero = fn($v) => is_numeric($v) && (float) $v > 0 ? (float) $v + 0 : null;

    // Amenidades agrupadas como en Tokko: 1 = servicios, 2 = espacios, 3 = adicionales
    $grupos = [1 => 'servicios', 2 => 'espacios', 3 => 'adicionales'];
    $amenidades = ['servicios' => [], 'espacios' => [], 'adicionales' => []];
    foreach ($p['tags'] ?? [] as $t) {
        $nombre = tokko_texto($t['name'] ?? '');
        if ($nombre !== '') {
            $amenidades[$grupos[(int) ($t['type'] ?? 3)] ?? 'adicionales'][] = TOKKO_TRADUCCIONES[$nombre] ?? $nombre;
        }
    }

    // Superficies: en esta cuenta «construido» va en total_surface (o roofed_surface) y el terreno en surface
    $construccion = $numero($p['total_surface'] ?? null) ?? $numero($p['roofed_surface'] ?? null);
    $terreno = $numero($p['surface'] ?? null);
    if (in_array($tipo, ['Terreno', 'Campo', 'Quinta'], true)) {
        $terreno ??= $construccion;
        $construccion = null;
    }

    return [
        'id'             => $id,
        'codigo'         => tokko_texto($p['reference_code'] ?? ''),
        'titulo'         => $titulo,
        'titulo_tokko'   => $tituloTokko,
        'tipo'           => $tipo,
        'operaciones'    => $operaciones,
        'precio_visible' => ($p['web_price'] ?? true) !== false,
        'ubicacion'      => $ubicacion,
        'ubicacion_completa' => implode(', ', array_reverse($partes)),
        'ciudad'         => count($partes) >= 2 ? $partes[1] : ($partes[0] ?? ''),
        'zona'           => count($partes) >= 3 ? $partes[count($partes) - 1] : '',
        // Centro aproximado de la zona: coordenadas redondeadas a 2 decimales (~1 km); es el centro del
        // círculo del mapa de la ficha.
        'zona_geo'       => $zonaGeo,
        // Punto registrado en Tokko (25 nov 2026, a pedido del cliente): solo para «Abrir en Maps».
        // Siempre cae dentro del círculo (el redondeo mueve el centro ~760 m como máximo y el radio es 800 m).
        'geo'            => $geoValida ? [round($lat, 6), round($lng, 6)] : null,
        'slug'           => tokko_slug($titulo) . '-' . $id,
        'descripcion'    => trim(str_replace("\r\n", "\n", (string) ($p['description'] ?? ''))),
        // Con formato (párrafos y negritas), ya limpia: ver tokko_descripcion_html()
        'descripcion_html' => tokko_descripcion_html((string) ($p['rich_description'] ?? '')),
        'recamaras'      => $numero($p['suite_amount'] ?? null) ?? $numero($p['room_amount'] ?? null),
        'banos'          => $numero($p['bathroom_amount'] ?? null),
        'medios_banos'   => $numero($p['toilet_amount'] ?? null),
        'estacionamientos' => $numero($p['parking_lot_amount'] ?? null),
        'construccion_m2'  => $construccion,
        'terreno_m2'       => $terreno,
        'frente_m'       => $numero($p['front_measure'] ?? null),
        'fondo_m'        => $numero($p['depth_measure'] ?? null),
        'plantas'        => $numero($p['floors_amount'] ?? null),
        'condicion'      => in_array($p['property_condition'] ?? '', ['', '---'], true) ? '' : tokko_texto($p['property_condition']),
        'antiguedad'     => is_numeric($p['age'] ?? null) ? (int) $p['age'] : null,
        // Cuota de mantenimiento; opcional (?? null): las copias anteriores al 22 dic 2026 no la traen
        'mantenimiento'  => $numero($p['expenses'] ?? null),
        'amenidades'     => $amenidades,
        'fotos'          => $fotos,
        'videos'         => $videos,
        'destacada_tokko' => !empty($p['is_starred_on_web']),
        'creada'         => (string) ($p['created_at'] ?? ''),
        'url_tokko'      => rtrim(URL_TOKKO, '/') . '/p/' . $id . '-prop',
    ];
}

// =============================================================================
// Destacados alimentados por Tokko
// =============================================================================

/**
 * Descripción corta para la tarjeta: las primeras líneas de la descripción
 * (sin repetir el título) hasta juntar unos 140 caracteres, recortada a 220.
 */
function tokko_descripcion_corta(string $texto, string $titulo = ''): string
{
    $comparable = fn(string $t) => trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t)));
    $resumen = '';
    foreach (preg_split('/\n/u', $texto) ?: [] as $linea) {
        $linea = tokko_texto($linea);
        if ($linea === '' || $comparable($linea) === $comparable($titulo)) {
            continue;
        }
        $resumen .= ($resumen === '' ? '' : (preg_match('/[.:;!?]$/u', $resumen) ? ' ' : '. ')) . $linea;
        if (mb_strlen($resumen) >= 140) {
            break;
        }
    }
    // En Tokko a veces falta el espacio después del punto: "Valenciana.Se ubica"
    $resumen = (string) preg_replace('/(\p{Ll})\.(\p{Lu})/u', '$1. $2', $resumen);
    return extracto($resumen, 220);
}

/**
 * Copia (o reutiliza) las fotos de una propiedad en uploads/destacados/ como WebP.
 * El nombre lleva un hash de la URL de Tokko: si la foto no cambió, no se vuelve a descargar.
 */
function tokko_fotos_destacado(array $prop): array
{
    $fuentes = array_slice(array_values(array_filter($prop['fotos'] ?? [], fn($f) => empty($f['plano']))), 0, TOKKO_FOTOS_DESTACADO);
    $rutas = [];
    foreach ($fuentes as $i => $f) {
        $base = 'tokko-' . (int) $prop['id'] . '-' . substr(md5((string) $f['url']), 0, 10);
        $existentes = [];
        foreach (TOKKO_TAMANOS_DESTACADO as $clave => $_) {
            $existentes[$clave] = 'uploads/destacados/' . $base . '-' . $clave . '.webp';
        }
        if (array_filter($existentes, fn($r) => is_file(RAIZ_WEB . '/' . $r)) === $existentes) {
            touch(RAIZ_WEB . '/' . $existentes['card']);   // sigue en uso
            $rutas[] = $existentes;
            continue;
        }
        try {
            $rutas[] = tokko_descargar_foto((string) $f['url'], $base);
        } catch (Throwable $ex) {
            error_log('[duan] Tokko: no se pudo copiar una foto de la propiedad ' . $prop['id'] . ': ' . $ex->getMessage());
        }
    }
    return $rutas;
}

/** Descarga una foto de Tokko (solo static.tokkobroker.com) y la guarda en los tamaños de destacados. */
function tokko_descargar_foto(string $url, string $base, string $carpeta = 'destacados', array $tamanos = TOKKO_TAMANOS_DESTACADO): array
{
    if (!preg_match('#^https://static\.tokkobroker\.com/#', $url)) {
        throw new RuntimeException('URL de foto no permitida.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'tokko');
    $fp = fopen($tmp, 'wb');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_MAXFILESIZE    => IMAGEN_MAX_MB * 1024 * 1024,
    ]);
    $ok = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);
    try {
        if (!$ok || $codigo !== 200) {
            throw new RuntimeException('HTTP ' . $codigo);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $info = @getimagesize($tmp);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !$info || $info[0] * $info[1] > IMAGEN_MAX_PIXELES) {
            throw new RuntimeException('no es una imagen válida');
        }
        @ini_set('memory_limit', '512M');
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png'  => @imagecreatefrompng($tmp),
            'image/webp' => @imagecreatefromwebp($tmp),
        };
        if (!$img) {
            throw new RuntimeException('GD no pudo abrirla');
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        try {
            return guardar_tamanos($img, $carpeta, $base, $tamanos);
        } finally {
            imagedestroy($img);
        }
    } finally {
        @unlink($tmp);
    }
}

/**
 * Datos de la tarjeta de destacado a partir de una propiedad de Tokko.
 * Conserva id y activo del elemento; todo lo demás viene de Tokko.
 */
function tokko_item_destacado(array $prop, array $actual = []): array
{
    $op = $prop['operaciones'][0];
    $item = [
        'id'             => $actual['id'] ?? 'tokko-' . $prop['id'],
        'activo'         => $actual['activo'] ?? true,
        'tokko_id'       => (int) $prop['id'],
        'operacion'      => $op['tipo'],
        'titulo'         => mb_substr($prop['titulo'], 0, 120),
        'tipo'           => $prop['tipo'],
        'ubicacion'      => $prop['ubicacion'],
        'precio'         => $op['precio'],
        'moneda'         => $op['moneda'],
        'precio_visible' => $prop['precio_visible'] && $op['precio'] > 0,
        'descripcion'    => tokko_descripcion_corta($prop['descripcion'], $prop['titulo']),
        'url_tokko'      => $prop['url_tokko'],
        'url_ficha'      => url_propiedad($prop),
        'fotos'          => tokko_fotos_destacado($prop),
    ];
    if (!$item['fotos']) {
        $item['fotos'] = $actual['fotos'] ?? [];   // si Tokko no responde, conserva las fotos que ya tenía
    }
    return $item;
}

/** Id de Tokko de un destacado: el campo tokko_id o, en los creados a mano, el de su liga /p/{id}-. */
function tokko_id_de_destacado(array $item): int
{
    if (!empty($item['tokko_id'])) {
        return (int) $item['tokko_id'];
    }
    return preg_match('#/p/(\d+)-#', (string) ($item['url_tokko'] ?? ''), $m) ? (int) $m[1] : 0;
}

/**
 * Pasa los datos de la copia local a destacados.json.
 * - Las propiedades que ya no están en Tokko (vendidas, rentadas o pausadas) se ocultan.
 * - Los destacados creados a mano antes de la integración se enlazan a Tokko por su liga.
 * Solo escribe (y genera respaldo) si algo cambió. Devuelve cuántos elementos cambiaron.
 */
function tokko_actualizar_destacados(): int
{
    $propiedades = array_column(tokko_propiedades(), null, 'id');
    if (!$propiedades) {
        return 0;   // sin copia local no se toca nada
    }
    $actual = leer_para_editar(archivo_de('destacados'));
    $items = $actual['items'] ?? [];
    $cambios = 0;
    $nuevos = [];
    foreach ($items as $item) {
        $id = tokko_id_de_destacado($item);
        if ($id && isset($propiedades[$id])) {
            $nuevo = tokko_item_destacado($propiedades[$id], $item);
            unset($nuevo['tokko_no_disponible']);
        } elseif (!empty($item['tokko_id'])) {
            $nuevo = $item;
            $nuevo['activo'] = false;
            $nuevo['tokko_no_disponible'] ??= date('Y-m-d');
        } else {
            $nuevo = $item;   // creado a mano y sin propiedad en Tokko: se queda igual
        }
        if ($nuevo !== $item) {
            $cambios++;
        }
        $nuevos[] = $nuevo;
    }
    if ($cambios) {
        modificar_json(archivo_de('destacados'), null, function (?array $datos) use ($nuevos) {
            $datos ??= [];
            $datos['items'] = $nuevos;
            $datos['actualizado'] = ahora_iso();
            return $datos;
        });
        limpiar_uploads('destacados');
    }
    return $cambios;
}

// =============================================================================
// Portadas del listado /propiedades
// =============================================================================

/**
 * Copia a uploads/propiedades/ (WebP 720×540) la portada de cada propiedad y las siguientes fotos
 * hasta TOKKO_FOTOS_TARJETA (sin planos), y borra las que ya no se usan. Solo baja las nuevas: las
 * portadas siempre, y las demás hasta TOKKO_FOTOS_POR_RONDA por sincronización.
 * Guarda [id => ruta de la portada] en data/tokko/portadas.json y [id => [rutas]] en fotos-tarjeta.json.
 */
function tokko_copiar_portadas(): array
{
    $portadas = [];
    $tarjetas = [];
    $usadas = [];
    $nuevas = 0;
    // Las más recientes primero: son las que se ven en la primera página del listado
    $lista = tokko_propiedades();
    usort($lista, fn($a, $b) => strcmp((string) ($b['creada'] ?? ''), (string) ($a['creada'] ?? '')));
    foreach ($lista as $prop) {
        $id = (int) $prop['id'];
        $fotos = array_slice(array_values(array_filter($prop['fotos'] ?? [], fn($f) => empty($f['plano']))), 0, TOKKO_FOTOS_TARJETA);
        foreach ($fotos as $n => $foto) {
            $base = 'tokko-' . $id . '-' . substr(md5((string) $foto['url']), 0, 10);
            $ruta = 'uploads/propiedades/' . $base . '-card.webp';
            if (!is_file(RAIZ_WEB . '/' . $ruta)) {
                if ($n > 0 && $nuevas >= TOKKO_FOTOS_POR_RONDA) {
                    continue;   // la siguiente sincronización sigue con las que faltan (las ya copiadas se conservan)
                }
                try {
                    $ruta = tokko_descargar_foto((string) $foto['url'], $base, 'propiedades', TOKKO_TAMANO_PORTADA)['card'];
                    $nuevas++;
                } catch (Throwable $ex) {
                    error_log('[duan] Tokko: no se pudo copiar la foto ' . ($n + 1) . ' de ' . $id . ': ' . $ex->getMessage());
                    if ($n === 0) {
                        continue 2;
                    }
                    continue;
                }
            }
            if ($n === 0) {
                $portadas[$id] = $ruta;
            }
            $tarjetas[$id][] = $ruta;
            $usadas[basename($ruta)] = true;
        }
    }
    foreach (glob(DIR_UPLOADS . '/propiedades/tokko-*.webp') ?: [] as $archivo) {
        if (!isset($usadas[basename($archivo)])) {
            @unlink($archivo);
        }
    }
    $opciones = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
    file_put_contents(DIR_DATA . '/tokko/fotos-tarjeta.json', json_encode($tarjetas, $opciones) . "\n", LOCK_EX);
    file_put_contents(DIR_DATA . '/tokko/portadas.json', json_encode($portadas, $opciones) . "\n", LOCK_EX);
    return $portadas;
}

/**
 * URLs de las fotos para deslizar en la tarjeta (portada primero). Mientras no se copien las demás,
 * solo trae la portada.
 */
function fotos_tarjeta(array $prop): array
{
    static $tarjetas = null;
    $tarjetas ??= leer_json('tokko/fotos-tarjeta.json', []);
    $rutas = $tarjetas[(int) $prop['id']] ?? [];
    if (!is_array($rutas) || !$rutas) {
        $portada = portada_propiedad($prop);
        return $portada ? [$portada] : [];
    }
    return array_map('ruta_upload', array_filter($rutas, 'is_string'));
}

/** Ruta de la portada local de una propiedad (o null si aún no se copia). */
function portada_propiedad(array $prop): ?string
{
    static $portadas = null;
    $portadas ??= leer_json('tokko/portadas.json', []);
    $ruta = $portadas[(int) $prop['id']] ?? null;
    return is_string($ruta) ? ruta_upload($ruta) : null;
}

/** Carga las funciones del panel que usa la sincronización (respaldos, imágenes). */
function tokko_cargar_dependencias(): void
{
    require_once __DIR__ . '/admin/almacen.php';
    require_once __DIR__ . '/admin/imagenes.php';
}

/**
 * Sincroniza todo (propiedades + destacados) con un candado para que dos
 * visitas no lo hagan al mismo tiempo. Devuelve false si otra ya estaba en curso.
 */
function tokko_sincronizar_todo(): bool
{
    tokko_cargar_dependencias();
    $dir = DIR_DATA . '/tokko';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $candado = fopen($dir . '/.sincronizando', 'c');
    if (!$candado || !flock($candado, LOCK_EX | LOCK_NB)) {
        return false;
    }
    try {
        @set_time_limit(300);
        tokko_sincronizar();
        tokko_actualizar_destacados();
        tokko_copiar_portadas();
        return true;
    } finally {
        flock($candado, LOCK_UN);
        fclose($candado);
    }
}

/**
 * Si la copia local está vencida, la renueva DESPUÉS de mandar la página al
 * visitante (fastcgi_finish_request en SiteGround), así nadie espera a Tokko.
 * Los errores solo se registran en el log; el sitio sigue con la copia anterior.
 */
function tokko_refrescar_al_terminar(): void
{
    if (!tokko_activo() || time() - tokko_ultima_sincronizacion() < TOKKO_VIGENCIA) {
        return;
    }
    // Evita reintentar en cada visita si Tokko está caído: un intento cada 15 min.
    $marca = DIR_DATA . '/tokko/.ultimo-intento';
    if (is_file($marca) && time() - (int) filemtime($marca) < 900) {
        return;
    }
    register_shutdown_function(function () use ($marca): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        @ignore_user_abort(true);
        @mkdir(dirname($marca), 0755, true);
        @touch($marca);
        try {
            tokko_sincronizar_todo();
        } catch (Throwable $ex) {
            error_log('[duan] Tokko: sincronización automática fallida: ' . $ex->getMessage());
        }
    });
}

// =============================================================================
// Página /propiedades: filtros y datos para mostrar
// =============================================================================

const PROPIEDADES_POR_PAGINA = 24; // 6 filas de 4 desde 1440 px (y parejo en 3, 2 y 1 columnas)
const RECAMARAS_FILTRO = [1, 2, 3, 4];
const BANOS_FILTRO = [1, 2, 3, 4];
const ESTACIONAMIENTOS_FILTRO = [1, 2, 3, 4];
/** «Publicada»: días hacia atrás desde la fecha de alta en Tokko. */
const PUBLICADA_FILTRO = [7 => 'Última semana', 30 => 'Último mes', 90 => 'Últimos 3 meses'];
const MULTIMEDIA_FILTRO = ['video' => 'Con video', 'recorrido' => 'Recorrido virtual 360°'];

/**
 * Características del panel «Más filtros», agrupadas: clave en la URL => [texto, amenidades de Tokko].
 * Una propiedad cumple si tiene cualquiera de las amenidades de la lista (Tokko usa varios nombres
 * para lo mismo, como «Seguridad 24 h» y «Seguridad portería»). Las que ninguna propiedad tiene no se muestran.
 */
const CARACTERISTICAS_FILTRO = [
    'Espacios' => [
        'jardin'          => ['Jardín', ['Jardín']],
        'patio'           => ['Patio', ['Patio']],
        'terraza'         => ['Terraza', ['Terraza', 'Terraza Cubierta']],
        'balcon'          => ['Balcón', ['Balcón']],
        'cuarto-lavado'   => ['Cuarto de lavado', ['Cuarto de lavado']],
        'cuarto-servicio' => ['Cuarto o baño de servicio', ['Cuarto de servicio', 'Baño de servicio']],
        'estudio'         => ['Estudio u oficina', ['Estudio', 'Oficina', 'Biblioteca']],
        'vestidor'        => ['Vestidor', ['Vestidor']],
        'bodega'          => ['Bodega', ['Bodega']],
    ],
    'Generales' => [
        'amueblado'  => ['Amueblado', ['Amueblado']],
        'mascotas'   => ['Acepta mascotas', ['Apto mascotas']],
        'una-planta' => ['Una planta', ['Una planta']],
        'aire'       => ['Aire acondicionado', ['Aire acondicionado', 'Preinstalación de aire acondicionado']],
        'elevador'   => ['Elevador', ['Ascensor']],
        'accesible'  => ['Accesible (movilidad reducida)', ['Accesible para movilidad reducida']],
    ],
    'Amenidades' => [
        'alberca'  => ['Alberca', ['Alberca', 'Alberca techada', 'Mantenimiento de alberca']],
        'asador'   => ['Asador', ['Área de asador', 'Asador']],
        'juegos'   => ['Juegos infantiles', ['Juegos para niños', 'Sala de juegos']],
        'gimnasio' => ['Gimnasio o área deportiva', ['Gimnasio', 'Centro de deportes']],
        'salon'    => ['Salón de usos múltiples', ['Salón de usos múltiples']],
    ],
    'Seguridad y servicios' => [
        'seguridad' => ['Seguridad o vigilancia', ['Seguridad 24 h', 'Seguridad', 'Seguridad portería', 'Seguridad de día', 'Seguridad nocturna']],
        'internet'  => ['Internet', ['Internet', 'Wifi']],
        'gas'       => ['Gas natural', ['Gas Natural']],
    ],
];

/** Claves de características => amenidades de Tokko (sin los grupos). */
function caracteristicas_filtro(): array
{
    return array_merge(...array_values(CARACTERISTICAS_FILTRO));
}

/** Todas las amenidades de una propiedad en una sola lista. */
function amenidades_de(array $p): array
{
    return array_merge(...array_values(array_map(fn($l) => (array) $l, $p['amenidades'] ?? [])) ?: [[]]);
}

/** ¿Cuántas propiedades tienen cada característica? (para mostrar el número y esconder las vacías) */
function conteo_caracteristicas(array $props): array
{
    $conteo = [];
    foreach ($props as $p) {
        $tiene = amenidades_de($p);
        foreach (caracteristicas_filtro() as $clave => [, $nombres]) {
            if (array_intersect($nombres, $tiene)) {
                $conteo[$clave] = ($conteo[$clave] ?? 0) + 1;
            }
        }
    }
    return $conteo;
}

/** Proveedores de video de una propiedad: 'video' (YouTube…) y 'recorrido' (Matterport). */
function multimedia_de(array $p): array
{
    $tipos = [];
    foreach ($p['videos'] ?? [] as $v) {
        $tipos[] = ($v['proveedor'] ?? '') === 'matterport' ? 'recorrido' : 'video';
    }
    return array_unique($tipos);
}

/** Lee y limpia los filtros del listado desde $_GET (todo opcional). */
function filtros_propiedades(array $get): array
{
    $texto = fn($k, $max = 80) => mb_substr(tokko_texto(is_string($get[$k] ?? null) ? $get[$k] : ''), 0, $max);
    $entero = fn($k) => is_numeric($get[$k] ?? null) && (int) $get[$k] > 0 ? (int) $get[$k] : null;
    $operacion = $texto('operacion');
    $orden = $texto('orden');
    // Listas de casillas (carac[]=…): solo claves conocidas, sin repetir
    $lista = fn($k, array $permitidos) => array_values(array_intersect($permitidos,
        array_filter((array) ($get[$k] ?? []), 'is_string')));
    $sup = $texto('sup');
    $publicada = $entero('publicada');
    return [
        'q'         => $texto('q'),
        'operacion' => in_array($operacion, ['venta', 'renta'], true) ? $operacion : '',
        'tipo'      => $texto('tipo', 40),
        'recamaras' => in_array($entero('recamaras'), RECAMARAS_FILTRO, true) ? $entero('recamaras') : null,
        'min'       => $entero('min'),
        'max'       => $entero('max'),
        // Panel «Más filtros»
        'sup'       => $sup === 'terreno' ? 'terreno' : 'construida',
        'm2min'     => $entero('m2min'),
        'm2max'     => $entero('m2max'),
        'banos'     => in_array($entero('banos'), BANOS_FILTRO, true) ? $entero('banos') : null,
        'estac'     => in_array($entero('estac'), ESTACIONAMIENTOS_FILTRO, true) ? $entero('estac') : null,
        'carac'     => $lista('carac', array_keys(caracteristicas_filtro())),
        'media'     => $lista('media', array_keys(MULTIMEDIA_FILTRO)),
        'publicada' => isset(PUBLICADA_FILTRO[$publicada]) ? $publicada : null,
        'orden'     => in_array($orden, ['recientes', 'precio-asc', 'precio-desc'], true) ? $orden : 'recientes',
    ];
}

/** Cuántos filtros del panel «Más filtros» están aplicados (para el número del botón). */
function filtros_mas_activos(array $f): int
{
    return ($f['recamaras'] ? 1 : 0) + ($f['m2min'] || $f['m2max'] ? 1 : 0) + ($f['banos'] ? 1 : 0) + ($f['estac'] ? 1 : 0)
        + count($f['carac']) + count($f['media']) + ($f['publicada'] ? 1 : 0);
}

/**
 * Filtros aplicados listos para la URL (sin vacíos ni valores por defecto), p. ej. para la paginación.
 * $sin: claves que se omiten.
 */
function consulta_filtros(array $f, array $sin = []): array
{
    $q = [];
    foreach ($f as $k => $v) {
        if (in_array($k, $sin, true) || $v === '' || $v === null || $v === [] || ($k === 'orden' && $v === 'recientes')
            || ($k === 'sup' && ($v === 'construida' || (!$f['m2min'] && !$f['m2max'])))) {
            continue;
        }
        $q[$k] = $v;
    }
    return $q;
}

/** ¿Hay algún filtro aplicado (además del orden)? */
function hay_filtros(array $f): bool
{
    return $f['q'] !== '' || $f['operacion'] !== '' || $f['tipo'] !== ''
        || $f['min'] || $f['max'] || filtros_mas_activos($f) > 0;
}

/** Texto sin acentos y en minúsculas, para buscar. */
function texto_busqueda(string $t): string
{
    return strtr(mb_strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
}

/** Operación que se muestra: la elegida en el filtro o la primera de la propiedad. */
function operacion_principal(array $prop, string $preferida = ''): array
{
    foreach ($prop['operaciones'] as $op) {
        if ($op['tipo'] === $preferida) {
            return $op;
        }
    }
    return $prop['operaciones'][0];
}

/** Aplica filtros y orden a la lista de propiedades. */
function filtrar_propiedades(array $props, array $f): array
{
    $palabras = $f['q'] !== '' ? preg_split('/\s+/', texto_busqueda($f['q'])) : [];
    $props = array_values(array_filter($props, function (array $p) use ($f, $palabras) {
        if ($f['operacion'] !== '' && !in_array($f['operacion'], array_column($p['operaciones'], 'tipo'), true)) {
            return false;
        }
        if ($f['tipo'] !== '' && $p['tipo'] !== $f['tipo']) {
            return false;
        }
        if ($f['recamaras'] && (int) ($p['recamaras'] ?? 0) < $f['recamaras']) {
            return false;
        }
        if ($f['min'] || $f['max']) {
            $op = operacion_principal($p, $f['operacion']);
            if (!$p['precio_visible'] || ($f['min'] && $op['precio'] < $f['min']) || ($f['max'] && $op['precio'] > $f['max'])) {
                return false;
            }
        }
        // Panel «Más filtros»
        if ($f['m2min'] || $f['m2max']) {
            $m2 = (float) ($f['sup'] === 'terreno' ? $p['terreno_m2'] : $p['construccion_m2']);
            if (!$m2 || ($f['m2min'] && $m2 < $f['m2min']) || ($f['m2max'] && $m2 > $f['m2max'])) {
                return false;
            }
        }
        if ($f['banos'] && (int) ($p['banos'] ?? 0) < $f['banos']) {
            return false;
        }
        if ($f['estac'] && (int) ($p['estacionamientos'] ?? 0) < $f['estac']) {
            return false;
        }
        if ($f['carac']) {
            $tiene = amenidades_de($p);
            $todas = caracteristicas_filtro();
            foreach ($f['carac'] as $clave) {
                if (!array_intersect($todas[$clave][1], $tiene)) {
                    return false;
                }
            }
        }
        if ($f['media'] && array_diff($f['media'], multimedia_de($p))) {
            return false;
        }
        if ($f['publicada'] && strtotime((string) $p['creada']) < time() - $f['publicada'] * 86400) {
            return false;
        }
        if ($palabras) {
            $texto = texto_busqueda(implode(' ', [$p['titulo'], $p['titulo_tokko'] ?? '', $p['codigo'], $p['tipo'], $p['ubicacion_completa']]));
            foreach ($palabras as $palabra) {
                if (!str_contains($texto, $palabra)) {
                    return false;
                }
            }
        }
        return true;
    }));
    $precio = fn($p) => $p['precio_visible'] ? operacion_principal($p, $f['operacion'])['precio'] : PHP_INT_MAX;
    usort($props, match ($f['orden']) {
        'precio-asc'  => fn($a, $b) => $precio($a) <=> $precio($b),
        'precio-desc' => fn($a, $b) => ($b['precio_visible'] ? $precio($b) : -1) <=> ($a['precio_visible'] ? $precio($a) : -1),
        default       => fn($a, $b) => strcmp($b['creada'], $a['creada']),
    });
    return $props;
}

/** Valores distintos de un campo (para las listas de filtros), ordenados. */
function opciones_propiedades(array $props, string $campo): array
{
    $valores = array_count_values(array_filter(array_column($props, $campo), fn($v) => is_string($v) && $v !== ''));
    ksort($valores, SORT_LOCALE_STRING);
    return $valores;
}

/** Precio para mostrar, con «/mes» en rentas. */
function precio_propiedad(array $prop, array $op): string
{
    if (!$prop['precio_visible'] || $op['precio'] <= 0) {
        return 'Precio a consultar';
    }
    return formato_precio($op['precio'], $op['moneda']) . ($op['tipo'] === 'renta' ? ' /mes' : '');
}

/** "195 m²" (sin decimales si no hacen falta). */
function formato_m2(int|float|null $valor): string
{
    if (!$valor) {
        return '';
    }
    return number_format((float) $valor, floor((float) $valor) == (float) $valor ? 0 : 1, '.', ',') . ' m²';
}

/** Datos principales de una propiedad para las tarjetas y la ficha: [icono, texto]. */
function datos_clave(array $p, bool $largo = false): array
{
    $n = fn($v) => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');
    $datos = [];
    if ($p['construccion_m2']) {
        $datos[] = ['construccion', formato_m2($p['construccion_m2']) . ($largo ? ' de construcción' : ' constr.')];
    }
    if ($p['terreno_m2']) {
        $datos[] = ['terreno', formato_m2($p['terreno_m2']) . ($largo ? ' de terreno' : ' terreno')];
    }
    if ($p['recamaras']) {
        $datos[] = ['cama', $n($p['recamaras']) . ($p['recamaras'] == 1 ? ' recámara' : ' recámaras')];
    }
    if ($p['banos']) {
        $datos[] = ['bano', $n($p['banos']) . ($p['banos'] == 1 ? ' baño' : ' baños')
            . ($largo && $p['medios_banos'] ? ' y ' . $n($p['medios_banos']) . ($p['medios_banos'] == 1 ? ' medio' : ' medios') : '')];
    }
    if ($p['estacionamientos']) {
        $datos[] = ['auto', $n($p['estacionamientos']) . ($p['estacionamientos'] == 1 ? ' estacionamiento' : ' estacionamientos')];
    }
    return $datos;
}

/**
 * Datos clave abreviados para las tarjetas compactas: [icono, texto corto, texto completo].
 * Ej.: «2 rec.» con «2 recámaras» para el atributo title.
 */
/**
 * Id (11 caracteres) del primer video de YouTube de la propiedad, o null.
 * Acepta watch?v=, youtu.be/, embed/ y shorts/, aunque Tokko traiga parámetros mal pegados
 * (p. ej. «watch?v=ID?si=…»).
 */
function youtube_de(array $p): ?string
{
    foreach ($p['videos'] ?? [] as $v) {
        if (($v['proveedor'] ?? '') === 'youtube'
            && preg_match('~(?:[?&]v=|youtu\.be/|/embed/|/shorts/)([\w-]{11})~', (string) $v['url'], $m)) {
            return $m[1];
        }
    }
    return null;
}

function datos_clave_cortos(array $p, int $max = 4): array
{
    $corto = [' constr.' => '', ' terreno' => ' terr.', ' recámaras' => ' rec.', ' recámara' => ' rec.',
              ' estacionamientos' => ' est.', ' estacionamiento' => ' est.'];
    return array_map(fn($d) => [$d[0], strtr($d[1], $corto), $d[1]], array_slice(datos_clave($p), 0, $max));
}

/** Párrafos de la descripción de Tokko (texto plano; se escapan al imprimir). */
function parrafos_descripcion(string $texto): array
{
    $texto = (string) preg_replace('/(\p{Ll})\.(\p{Lu})/u', '$1. $2', $texto);
    return array_values(array_filter(array_map('trim', preg_split('/\n\s*\n|\n/u', $texto) ?: []), fn($l) => $l !== ''));
}

/**
 * Descripción con formato de Tokko (campo rich_description; 7 dic 2026, a pedido del cliente).
 * Del HTML que guarda el editor de Tokko solo se conserva la estructura: párrafos, saltos de línea,
 * negritas, cursivas y listas (cada elemento como una línea «• »). Se descartan todos los atributos
 * (tamaños de letra, interlineados, colores) y cualquier otra etiqueta: ligas, imágenes, scripts…
 * El resultado solo contiene <p>, <br>, <strong> y <em>, con el texto escapado; '' si no trae formato.
 */
function tokko_descripcion_html(string $html): string
{
    $html = trim($html);
    if ($html === '' || $html === strip_tags($html) || !class_exists('DOMDocument')) {
        return '';
    }
    $doc = new DOMDocument();
    $previo = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previo);
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) {
        return '';
    }

    // Se arma un texto con saltos de línea (\n) y marcas de control para negrita (\x01 … \x02) y
    // cursiva (\x03 … \x04). Cada nodo de texto lleva sus propias marcas, así nunca cruzan una línea.
    $salida = '';
    $ignorar = ['script', 'style', 'head', 'title', 'iframe', 'object', 'embed', 'svg', 'math', 'noscript', 'template', 'img', 'video', 'audio', 'select', 'button', 'input', 'textarea'];
    // Bloques que separan párrafos (línea en blanco) y bloques que solo cambian de línea (el editor de Tokko
    // pone cada línea en un <div> y las líneas en blanco como <div><br></div>)
    $parrafo = ['p', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'table', 'pre'];
    $linea = ['div', 'li', 'tr', 'section', 'article'];
    // Asegura que la salida termine con al menos $n saltos (no los suma: dos bloques seguidos no dejan hueco)
    $saltos = function (int $n) use (&$salida): void {
        if ($salida === '') {
            return;
        }
        $tiene = strlen($salida) - strlen(rtrim($salida, "\n"));
        if ($tiene < $n) {
            $salida .= str_repeat("\n", $n - $tiene);
        }
    };
    $recorrer = function (DOMNode $nodo, bool $negrita, bool $cursiva) use (&$recorrer, &$salida, $ignorar, $parrafo, $linea, $saltos): void {
        foreach ($nodo->childNodes as $hijo) {
            if ($hijo instanceof DOMText) {
                // El espacio entre bloques del código HTML no cuenta
                if (trim($hijo->nodeValue, " \t\n\r\0\x0B\u{00A0}") === '' && ($salida === '' || str_ends_with($salida, "\n"))) {
                    continue;
                }
                // Sin caracteres de control (son las marcas) y con cualquier espacio, tabulador o salto como un espacio
                $texto = (string) preg_replace('/[\x00-\x1F\x7F\s\x{00A0}]+/u', ' ', $hijo->nodeValue);
                $texto = htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $salida .= ($negrita ? "\x01" : '') . ($cursiva ? "\x03" : '') . $texto . ($cursiva ? "\x04" : '') . ($negrita ? "\x02" : '');
                continue;
            }
            if (!$hijo instanceof DOMElement) {
                continue;
            }
            $etiqueta = strtolower($hijo->tagName);
            if (in_array($etiqueta, $ignorar, true)) {
                continue;
            }
            if ($etiqueta === 'br') {
                $salida .= "\n";
                continue;
            }
            $estilo = strtolower($hijo->getAttribute('style'));
            $b = $negrita || in_array($etiqueta, ['b', 'strong', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)
                || preg_match('/font-weight\s*:\s*(bold|bolder|[6-9]00)/', $estilo);
            $i = $cursiva || in_array($etiqueta, ['i', 'em'], true) || str_contains(preg_replace('/\s+/', '', $estilo), 'font-style:italic');
            $n = in_array($etiqueta, $parrafo, true) ? 2 : (in_array($etiqueta, $linea, true) ? 1 : 0);
            if ($n) {
                $saltos($n);
            }
            if ($etiqueta === 'li') {
                $salida .= '• ';
            }
            $recorrer($hijo, (bool) $b, (bool) $i);
            if ($n) {
                $saltos($n);
            }
        }
    };
    $recorrer($body, false, false);

    // Negritas o cursivas seguidas se unen
    $salida = str_replace(["\x02\x01", "\x04\x03"], '', $salida);
    $parrafos = [];
    $actual = [];
    foreach (explode("\n", $salida) as $linea) {
        $linea = (string) preg_replace('/ {2,}/', ' ', $linea);
        $linea = (string) preg_replace('/^([\x01-\x04]*) +/', '$1', $linea);
        $linea = trim((string) preg_replace('/ +([\x01-\x04]*)$/', '$1', $linea));
        if (trim(preg_replace('/[\x01-\x04]/', '', $linea)) === '') {
            // Línea vacía: cierra el párrafo
            if ($actual) {
                $parrafos[] = '<p>' . implode('<br>', $actual) . '</p>';
                $actual = [];
            }
            continue;
        }
        $actual[] = $linea;
    }
    if ($actual) {
        $parrafos[] = '<p>' . implode('<br>', $actual) . '</p>';
    }
    $resultado = strtr(implode("\n", $parrafos), ["\x01" => '<strong>', "\x02" => '</strong>', "\x03" => '<em>', "\x04" => '</em>']);
    return descripcion_html_segura($resultado);
}

/**
 * Revisión final antes de imprimir la descripción con formato sin escapar: solo pasa si, quitando las
 * etiquetas permitidas exactas (<p>, <br>, <strong>, <em>, sin atributos), no queda ningún «<».
 */
function descripcion_html_segura(string $html): string
{
    if ($html === '' || str_contains((string) preg_replace('#</?(?:p|strong|em)>|<br>#', '', $html), '<')) {
        return '';
    }
    return $html;
}
