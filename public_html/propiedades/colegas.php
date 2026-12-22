<?php
/**
 * Ficha para colegas: /ficha/{clave} (ver .htaccess y dev-router.php).
 *
 * La misma propiedad que /propiedades/{slug}-{id}, pero sin logo, menú, contacto, analítica ni enlaces al
 * sitio, para que un colega se la pueda mandar a su cliente. La liga se copia desde el CRM (Catálogo Tokko →
 * Compartir → Para colegas). La clave sale de clave_colegas() en includes/tokko.php.
 *
 * - No usa head.php, header.php ni footer.php: todos llevan la marca.
 * - Nunca sale en buscadores ni en el sitemap.
 * - Mapa: solo la zona. Aquí «Abrir en Maps» NO recibe el punto registrado en Tokko.
 * - Los videos y recorridos no se muestran: abren canales de Du'an.
 */
require dirname(__DIR__) . '/includes/config.php';

header('X-Robots-Tag: noindex, nofollow');

$prop = propiedad_por_clave_colegas((string) ($_GET['clave'] ?? ''));
tokko_refrescar_al_terminar();

if (!$prop) {
    http_response_code(404);
}

$galeria = [];
if ($prop) {
    $galeria = array_merge(
        array_values(array_filter($prop['fotos'], fn($f) => empty($f['plano']))),
        array_values(array_filter($prop['fotos'], fn($f) => !empty($f['plano'])))
    );
    $datos = datos_clave($prop, true);
    $parrafos = parrafos_descripcion($prop['descripcion']);
    $descripcionHtml = descripcion_html_segura((string) ($prop['descripcion_html'] ?? ''));
    $esConstruccion = !in_array($prop['tipo'], ['Terreno', 'Campo', 'Quinta'], true);
    $medida = fn($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $mantenimiento = $prop['mantenimiento'] ?? null;
    $caracteristicas = array_filter([
        'Tipo'             => $prop['tipo'],
        'Código'           => $prop['codigo'],
        'Mantenimiento'    => $mantenimiento ? formato_precio($mantenimiento, 'MXN') : '',
        'Construcción'     => formato_m2($prop['construccion_m2']),
        'Terreno'          => formato_m2($prop['terreno_m2']),
        'Frente × fondo'   => $prop['frente_m'] && $prop['fondo_m'] ? $medida($prop['frente_m']) . ' × ' . $medida($prop['fondo_m']) . ' m' : '',
        'Recámaras'        => $prop['recamaras'] ? (string) $prop['recamaras'] : '',
        'Baños completos'  => $prop['banos'] ? (string) $prop['banos'] : '',
        'Medios baños'     => $prop['medios_banos'] ? (string) $prop['medios_banos'] : '',
        'Estacionamientos' => $prop['estacionamientos'] ? (string) $prop['estacionamientos'] : '',
        'Plantas'          => $prop['plantas'] ? (string) $prop['plantas'] : '',
        'Antigüedad'       => $esConstruccion && $prop['antiguedad'] !== null
            ? ($prop['antiguedad'] === 0 ? 'A estrenar' : $prop['antiguedad'] . ($prop['antiguedad'] === 1 ? ' año' : ' años')) : '',
        'Estado'           => $prop['condicion'],
    ]);
    $gruposAmenidades = array_filter([
        'Espacios'   => $prop['amenidades']['espacios'] ?? [],
        'Amenidades' => $prop['amenidades']['adicionales'] ?? [],
        'Servicios'  => $prop['amenidades']['servicios'] ?? [],
    ]);
}

$titulo = $prop ? $prop['titulo'] : 'Propiedad no disponible';
$descripcion = $prop ? extracto(implode(' ', $parrafos) ?: $prop['titulo'], 155) : '';
?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <?php /* Ícono vacío: sin esto el navegador pide /favicon.ico, que es el isotipo */ ?>
    <link rel="icon" href="data:,">
<?php if ($prop): ?>
    <meta name="description" content="<?= e($descripcion) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= e($titulo) ?>">
    <meta property="og:description" content="<?= e($descripcion) ?>">
    <?php if ($galeria): ?>
    <meta property="og:image" content="<?= e($galeria[0]['url']) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <?php endif; ?>
<?php endif; ?>
    <link rel="preload" href="/assets/fonts/montserrat-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/assets/fonts/nunito-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <?php /* «intro-vista»: aquí no hay animación de entrada; sin esta clase estilos.css bloquea el desplazamiento en celular */ ?>
    <script>document.documentElement.classList.add('js', 'intro-vista');</script>
</head>
<body class="colegas">
<main id="contenido">
<?php if (!$prop): ?>
    <section class="seccion">
        <div class="contenedor centrado">
            <h1 class="titulo-seccion">Esta propiedad ya no está disponible</h1>
            <p>Pida una liga actualizada a la persona que se la compartió.</p>
        </div>
    </section>
<?php else: ?>
<article class="ficha">
    <div class="contenedor">
        <p class="colegas__etiqueta">Ficha de propiedad</p>

        <?php if ($galeria): ?>
            <div class="ficha__galeria galeria" data-galeria data-ficha-galeria>
                <ul class="galeria__pista" id="galeria-ficha" tabindex="0" aria-label="<?= e('Fotos de ' . $prop['titulo']) ?>">
                    <?php foreach ($galeria as $i => $foto): ?>
                        <li class="galeria__foto<?= $foto['plano'] ? ' galeria__foto--plano' : '' ?>">
                            <img src="<?= e($foto['url']) ?>"
                                 alt="<?= e(($foto['plano'] ? 'Plano de ' : '') . $prop['titulo'] . ' — ' . ($i + 1) . ' de ' . count($galeria)) ?>"
                                 width="1200" height="900" decoding="async" referrerpolicy="no-referrer"
                                 <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (count($galeria) > 1): ?>
                    <button class="galeria__flecha galeria__flecha--izq" type="button" aria-controls="galeria-ficha" aria-label="Foto anterior" hidden><?= icono('flecha-izq') ?></button>
                    <button class="galeria__flecha galeria__flecha--der" type="button" aria-controls="galeria-ficha" aria-label="Foto siguiente" hidden><?= icono('flecha-der') ?></button>
                    <span class="galeria__contador" aria-hidden="true"><span data-actual>1</span>/<?= count($galeria) ?></span>
                <?php endif; ?>
            </div>
            <?php if (count($galeria) > 1): ?>
                <ul class="ficha__miniaturas" aria-label="Elegir foto" data-miniaturas>
                    <?php foreach ($galeria as $i => $foto): ?>
                        <li>
                            <button type="button" data-ir="<?= $i ?>" aria-label="<?= e('Ver foto ' . ($i + 1)) ?>" <?= $i === 0 ? 'aria-current="true"' : '' ?>>
                                <img src="<?= e($foto['mini'] ?: $foto['url']) ?>" alt="" width="120" height="90" loading="lazy" decoding="async" referrerpolicy="no-referrer">
                                <?php if ($foto['plano']): ?><span class="ficha__miniatura-plano">Plano</span><?php endif; ?>
                            </button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>

        <header class="ficha__encabezado colegas__encabezado">
            <p class="ficha__antetitulo"><?= e($prop['tipo']) ?> en <?= e(implode(' y ', array_map(fn($o) => $o['tipo'], $prop['operaciones']))) ?> · <?= e($prop['codigo']) ?></p>
            <h1 class="ficha__titulo"><?= e($prop['titulo']) ?></h1>
            <p class="ficha__ubicacion"><?= icono('ubicacion') ?> <?= e($prop['ubicacion_completa']) ?></p>
            <div class="ficha__precios">
                <?php foreach ($prop['operaciones'] as $o): ?>
                    <p class="ficha__precio"><span><?= $o['tipo'] === 'renta' ? 'Renta' : 'Venta' ?></span> <?= e(precio_propiedad($prop, $o)) ?></p>
                <?php endforeach; ?>
            </div>
        </header>

        <?php if ($datos): ?>
            <ul class="ficha__datos" aria-label="Datos principales">
                <?php foreach ($datos as [$icono, $texto]): ?>
                    <li><?= icono($icono) ?><span><?= e($texto) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($descripcionHtml || $parrafos): ?>
            <section class="ficha__bloque" aria-labelledby="titulo-descripcion">
                <h2 class="ficha__subtitulo" id="titulo-descripcion">Descripción</h2>
                <div class="ficha__descripcion" id="ficha-descripcion" data-plegable="6">
                    <?php if ($descripcionHtml): ?>
                        <?= $descripcionHtml /* solo <p>, <br>, <strong> y <em> con el texto escapado (descripcion_html_segura) */ ?>
                    <?php else: ?>
                        <?php foreach ($parrafos as $parrafo): ?>
                            <p><?= e($parrafo) ?></p>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <button class="plegable__boton" type="button" aria-expanded="false" aria-controls="ficha-descripcion" hidden>
                    <span data-plegable-texto>Ver más</span> <?= icono('flecha-arriba') ?>
                </button>
            </section>
        <?php endif; ?>

        <section class="ficha__bloque" aria-labelledby="titulo-caracteristicas">
            <h2 class="ficha__subtitulo" id="titulo-caracteristicas">Características</h2>
            <dl class="ficha__tabla">
                <?php foreach ($caracteristicas as $nombre => $valor): ?>
                    <div><dt><?= e($nombre) ?></dt><dd><?= e($valor) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>

        <?php if ($gruposAmenidades): ?>
            <section class="ficha__bloque" aria-labelledby="titulo-amenidades">
                <h2 class="ficha__subtitulo" id="titulo-amenidades">Espacios y amenidades</h2>
                <?php foreach ($gruposAmenidades as $grupo => $lista): ?>
                    <h3 class="ficha__grupo"><?= e($grupo) ?></h3>
                    <ul class="ficha__amenidades">
                        <?php foreach ($lista as $a): ?>
                            <li><?= icono('check', 'icono icono--mini') ?> <?= e($a) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="ficha__bloque" aria-labelledby="titulo-zona">
            <h2 class="ficha__subtitulo" id="titulo-zona">Zona</h2>
            <p class="texto-suave">El mapa muestra la zona de la propiedad, no su dirección exacta.</p>
            <?php componente('mapa-zona', ['zonaGeo' => $prop['zona_geo'] ?? null, 'zonaPunto' => null, 'zonaNombre' => $prop['ubicacion_completa']]); ?>
        </section>

        <p class="colegas__nota">La información, las medidas y los gastos son aproximados y deben confirmarse con la documentación de la propiedad. El precio y la disponibilidad pueden cambiar sin previo aviso. Las fotografías son ilustrativas.</p>
    </div>
</article>
<?php endif; ?>
</main>
<script src="<?= e(asset('js/main.js')) ?>" defer></script>
</body>
</html>
