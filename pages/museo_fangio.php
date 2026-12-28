<?php
// ── Museo Fangio: recorrido por etapas ─────────────────────────────────────
// Los autos salen de la base: uno nuevo entra solo en la etapa que le toca
// por año.
$admin = isAdmin();
$msg   = $_GET['msg'] ?? '';

$etapas = [
    ['hasta' => 1947, 'anios' => '1939-1947', 'titulo' => 'Los caminos argentinos',
     'texto' => 'Antes de Europa hubo rutas de tierra y Turismo Carretera, donde fue campeón argentino en 1940 y 1941.'],
    ['hasta' => 1952, 'anios' => '1948-1951', 'titulo' => 'El salto internacional',
     'texto' => 'En 1948 corrió su primer Gran Premio en Europa, en Reims y con un Simca-Gordini. Tres años después ya era campeón del mundo.'],
    ['hasta' => 1957, 'anios' => '1953-1957', 'titulo' => 'Los años de gloria',
     'texto' => 'Cuatro títulos mundiales seguidos, de 1954 a 1957. Y entre un Gran Premio y otro, las grandes carreras de ruta y resistencia.'],
    ['hasta' => 9999, 'anios' => '1958', 'titulo' => 'El secuestro en Cuba',
     'texto' => 'El 23 de febrero de 1958 lo secuestraron en La Habana. Lo liberaron 29 horas después. Ese mismo año corrió su última carrera, el Gran Premio de Francia.'],
];

// Resultado destacado de cada auto (id => texto)
$resultados = [
    202 => 'Ganó en Montevideo y Mar del Plata',
    206 => 'Ganó el Gran Premio de San Remo',
    196 => 'Ganó las 500 Millas de Rafaela',
    200 => 'Tercero en Buenos Aires',
    197 => 'Ganó la Supercortemaggiore',
    201 => 'Ganó la Carrera Panamericana',
    204 => 'Segundo en la Mille Miglia',
    195 => 'Ganó el Gran Premio de Suecia',
    207 => 'Ganó las 12 Horas de Sebring',
];

// Orden dentro de un mismo año, por fecha de la carrera (los que no están, al final)
$orden   = array_flip([196, 200, 3, 9, 6, 204, 195, 7, 207, 11, 10]);
$ordenar = fn(array $a, array $b): int => [$a['year'], $orden[$a['id']] ?? 999, $a['id']]
                                      <=> [$b['year'], $orden[$b['id']] ?? 999, $b['id']];
$foto = function (int $id, string $tipo): string {
    foreach (getCarImages($id) as $img) if ($img['type'] === $tipo) return $img['path'];
    return '';
};
$modelo = fn(array $c): string => trim(preg_replace('/\s*\(\d{4}\)$/', '', $c['model']));
$h      = fn($s): string => htmlspecialchars((string)$s);

// Todos sus autos: los del museo y los que están en la colección de Fórmula 1
$f1   = array_filter(getCars([], 'year', 'asc', 'f1'), fn($c) => $c['driver'] === 'Juan Manuel Fangio');
$cars = array_merge(getCars([], 'year', 'asc', 'fangio'), $f1);
usort($cars, $ordenar);

$titulos = [];
foreach ($cars as $c) {
    if ($c['category'] === 'f1' && in_array((int)$c['year'], [1951, 1954, 1955, 1956, 1957], true)) {
        $titulos[$c['year']][] = $c;
        $resultados[(int)$c['id']] = 'Título mundial de ' . $c['year'];
    }
    foreach ($etapas as $i => $e) {
        if ((int)$c['year'] <= $e['hasta']) { $etapas[$i]['autos'][] = $c; break; }
    }
}

$portada = $foto(204, 'auto');
?>
<style>
.mf { --mf-photo: 380px; }
.mf-hero { display: grid; grid-template-columns: 1fr 1.15fr; background: var(--bg2); border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden; margin-bottom: 56px; }
.mf-hero-text { padding: 44px 40px; display: flex; flex-direction: column; justify-content: center; }
.mf-hero h1 { font-size: 40px; line-height: 1.12; color: var(--text); margin-bottom: 18px; }
.mf-hero p { font-size: 17px; color: var(--text2); max-width: 46ch; }
.mf-hero-img { position: relative; min-height: 400px; }
.mf-hero-img img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; object-position: 50% 40%; }
.mf-hero-img::after { content: ''; position: absolute; inset: -1px; background: linear-gradient(90deg, var(--bg2) 1%, transparent 28%); }
.mf-hero-pie { position: absolute; z-index: 1; right: 0; bottom: 0; background: rgba(13,13,13,.8); color: var(--text2); font-size: 13px; padding: 6px 12px; }
.mf-datos { display: flex; gap: 32px; margin-top: 30px; }
.mf-datos div { font-size: 14px; color: var(--text2); line-height: 1.35; }
.mf-datos strong { display: block; font-size: 34px; line-height: 1.1; color: var(--red); }
.mf-datos div:first-child strong { color: var(--gold); }

.mf h2 { font-size: 26px; line-height: 1.2; color: var(--text); }
.mf-sub { font-size: 16px; color: var(--text2); margin: 8px 0 22px; }

.mf-vitrina { margin-bottom: 64px; }
.mf-vitrina-fila { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 18px 12px; }
.mf-vitrina-fila a { text-decoration: none; color: var(--text2); font-size: 13px; line-height: 1.35; }
.mf-vitrina-foto { display: block; aspect-ratio: 3 / 2; background: #fff; border-radius: var(--radius); overflow: hidden; margin-bottom: 8px; }
/* Un poco agrandadas, para que no se vea la línea gris del borde de algunas fotos */
.mf-vitrina-foto img { display: block; width: 100%; height: 100%; object-fit: cover; transform: scale(1.03); }
.mf-vitrina-fila strong { display: block; font-size: 15px; color: var(--text); }
.mf-vitrina-fila a:hover, .mf-vitrina-fila a:hover strong { color: var(--red); }
.mf-auto { scroll-margin-top: 170px; }

.mf-titulos { margin-bottom: 72px; }
.mf-tira { display: flex; gap: 14px; }
.mf-anio { flex: var(--n) 1 0; min-width: 0; border-top: 3px solid var(--gold); padding-top: 10px; }
.mf-anio > strong { display: block; font-size: 24px; color: var(--gold); margin-bottom: 8px; }
.mf-anio-autos { display: flex; gap: 8px; }
.mf-anio-autos a { flex: 1 1 0; min-width: 0; text-decoration: none; color: var(--text2); font-size: 14px; line-height: 1.35; }
.mf-anio-autos img { display: block; width: 100%; height: 130px; object-fit: cover; border-radius: var(--radius); margin-bottom: 8px; }
.mf-anio-autos a:hover { color: var(--gold); }

.mf-etapa { display: grid; grid-template-columns: 250px 1fr; gap: 44px; padding: 44px 0; border-top: 1px solid var(--border); }
.mf-etapa-cab { position: sticky; top: 190px; align-self: start; }
.mf-etapa-anios { font-size: 17px; font-weight: 700; color: var(--red); margin-bottom: 6px; }
.mf-etapa-cab p { font-size: 16px; color: var(--text2); margin-top: 12px; }
.mf-autos { display: grid; gap: 36px; }
.mf-auto { display: grid; grid-template-columns: var(--mf-photo) 1fr; gap: 26px; align-items: center; }
.mf-foto { position: relative; display: block; aspect-ratio: 3 / 2; border-radius: var(--radius); overflow: hidden; background: var(--bg3); border-bottom: 3px solid var(--team, var(--red)); }
.mf-foto img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.mf-foto .mf-mini { transform: scale(1.03); background: #fff; opacity: 0; transition: opacity .35s; }
.mf-tag { position: absolute; left: 10px; bottom: 10px; background: rgba(13,13,13,.82); color: var(--text); font-size: 13px; line-height: 1; padding: 7px 10px; border-radius: 4px; }
.mf-tag b { font-weight: 400; display: none; }
.mf-foto.ver-mini .mf-mini { opacity: 1; }
.mf-foto.ver-mini .mf-tag i { display: none; }
.mf-foto.ver-mini .mf-tag b { display: inline; }
.mf-tag i { font-style: normal; }
.mf-cambiar { display: none; }
.mf-auto-anio { font-size: 15px; color: var(--text2); }
.mf-auto h3 { font-size: 21px; line-height: 1.25; color: var(--text); margin: 2px 0 8px; }
.mf-auto h3 a { color: inherit; text-decoration: none; }
.mf-auto h3 a:hover { color: var(--red); }
.mf-resultado { font-size: 15px; font-weight: 700; color: var(--text); margin-bottom: 8px; }
.mf-resultado.gano { color: var(--gold); }
.mf-nota { font-size: 15px; line-height: 1.6; color: var(--text2); max-width: 60ch; }
.mf-ficha { display: inline-block; margin-top: 10px; font-size: 14px; color: var(--red); text-decoration: none; }
.mf-ficha:hover { text-decoration: underline; }
.mf a:focus-visible, .mf button:focus-visible { outline: 2px solid var(--gold); outline-offset: 3px; }

/* Última etapa, con un solo auto: la foto manda */
.mf-etapa.sola .mf-auto { grid-template-columns: 1fr; }
.mf-etapa.sola .mf-foto { aspect-ratio: 16 / 9; }

@media (hover: none), (max-width: 900px) {
  .mf-cambiar { display: block; width: 100%; min-height: 44px; margin-top: 8px; background: var(--bg3); color: var(--text); border: 1px solid var(--border2); border-radius: var(--radius); font: inherit; font-size: 14px; cursor: pointer; }
}
@media (max-width: 1250px) {
  .mf { --mf-photo: 310px; }
  .mf-etapa { grid-template-columns: 220px 1fr; gap: 34px; }
  .mf-auto { gap: 22px; }
}
@media (max-width: 900px) {
  .mf-etapa { grid-template-columns: 1fr; gap: 26px; }
  .mf-etapa-cab { position: static; max-width: 62ch; }
}
@media (max-width: 760px) {
  .mf-hero { grid-template-columns: 1fr; margin-bottom: 40px; }
  .mf-hero-img { order: -1; min-height: 240px; }
  .mf-hero-img::after { background: linear-gradient(0deg, var(--bg2), transparent 30%); }
  .mf-hero-pie { top: 0; bottom: auto; }
  .mf-hero-text { padding: 20px 18px 26px; }
  .mf-hero h1 { font-size: 28px; }
  .mf-hero p { font-size: 16px; }
  .mf-datos { gap: 18px; justify-content: space-between; margin-top: 22px; }
  .mf-datos strong { font-size: 28px; }
  .mf h2 { font-size: 23px; }
  .mf-vitrina { margin-bottom: 40px; }
  .mf-vitrina-fila { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px 10px; }
  .mf-auto { scroll-margin-top: 84px; }
  .mf-titulos { margin-bottom: 40px; }
  .mf-tira { flex-direction: column; gap: 20px; }
  .mf-anio { flex: none; }
  .mf-anio-autos img { height: 120px; }
  .mf-anio[style*="--n:1"] img { height: 190px; }
  .mf-etapa { padding: 32px 0; }
  .mf-auto { grid-template-columns: 1fr; gap: 14px; }
  .mf-etapa.sola .mf-foto { aspect-ratio: 3 / 2; }
}
@media (prefers-reduced-motion: reduce) { .mf-foto .mf-mini { transition: none; } }
</style>

<div class="mf">
<?php if ($msg === 'success'): ?>
  <div class="alert alert-success">✅ Auto agregado al Museo Fangio.</div>
<?php elseif ($msg === 'car_deleted'): ?>
  <div class="alert alert-success">🗑️ Auto eliminado del Museo Fangio.</div>
<?php endif; ?>
<?php if ($admin): ?>
  <p style="margin-bottom:18px;"><a href="?page=add&cat=fangio" class="btn btn-primary">➕ AGREGAR AUTO</a></p>
<?php endif; ?>

<section class="mf-hero">
  <div class="mf-hero-text">
    <h1>Museo Fangio</h1>
    <p>De los caminos de tierra argentinos a cinco títulos mundiales. La vida de Juan Manuel Fangio, contada con <?= count($cars) ?> de sus autos.</p>
    <div class="mf-datos">
      <div><strong>5</strong> títulos mundiales</div>
      <div><strong>24</strong> victorias en F1</div>
      <div><strong>51</strong> carreras de F1</div>
    </div>
  </div>
  <?php if ($portada): ?>
  <div class="mf-hero-img">
    <img src="<?= $h($portada) ?>" alt="Fangio en el Mercedes-Benz 300 SLR, rodeado de público en la Mille Miglia de 1955">
    <span class="mf-hero-pie">Mille Miglia, 1955</span>
  </div>
  <?php endif; ?>
</section>

<?php if ($cars): ?>
<section class="mf-vitrina">
  <h2>Los <?= count($cars) ?> autos de Fangio</h2>
  <p class="mf-sub">Elegí una miniatura para ir a su historia.</p>
  <div class="mf-vitrina-fila">
    <?php foreach ($cars as $c): $id = (int)$c['id']; ?>
    <a href="#auto-<?= $id ?>">
      <span class="mf-vitrina-foto"><img src="<?= $h(thumbPath($foto($id, 'mini') ?: getFirstImage($id))) ?>" alt="" loading="lazy" decoding="async"></span>
      <strong><?= $h($c['year']) ?></strong>
      <?= $h($modelo($c)) ?>
    </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($titulos): ?>
<section class="mf-titulos">
  <h2>Los autos de los cinco títulos</h2>
  <p class="mf-sub">En 1954 corrió con dos marcas: empezó con Maserati y siguió con Mercedes.</p>
  <div class="mf-tira">
    <?php foreach ($titulos as $anio => $autos): ?>
    <div class="mf-anio" style="--n:<?= count($autos) ?>">
      <strong><?= $anio ?></strong>
      <div class="mf-anio-autos">
        <?php foreach ($autos as $c): ?>
        <a href="?page=car&slug=<?= $h(makeCarSlug($c)) ?>">
          <img src="<?= $h(thumbPath($foto((int)$c['id'], 'auto') ?: getFirstImage((int)$c['id']))) ?>" alt="" loading="lazy" decoding="async">
          <?= $h($modelo($c)) ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php foreach ($etapas as $e): if (empty($e['autos'])) continue; $sola = count($e['autos']) === 1; ?>
<section class="mf-etapa<?= $sola ? ' sola' : '' ?>">
  <div class="mf-etapa-cab">
    <div class="mf-etapa-anios"><?= $e['anios'] ?></div>
    <h2><?= $h($e['titulo']) ?></h2>
    <p><?= $h($e['texto']) ?></p>
  </div>
  <div class="mf-autos">
    <?php foreach ($e['autos'] as $c):
      $id   = (int)$c['id'];
      $url  = '?page=car&slug=' . $h(makeCarSlug($c));
      $real = $foto($id, 'auto');
      $mini = $foto($id, 'mini');
      if (!$real) { $real = $mini; $mini = ''; }
      $res  = $resultados[$id] ?? '';
    ?>
    <article class="mf-auto" id="auto-<?= $id ?>" style="--team:<?= teamColor($c['team']) ?>">
      <div>
        <a class="mf-foto" href="<?= $url ?>" tabindex="-1" aria-hidden="true">
          <?php if ($real): ?><img src="<?= $h($sola ? $real : thumbPath($real)) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
          <?php if ($mini): ?>
          <img class="mf-mini" src="<?= $h(thumbPath($mini)) ?>" alt="" loading="lazy" decoding="async">
          <span class="mf-tag"><i>Auto real</i><b>Mi miniatura</b></span>
          <?php endif; ?>
        </a>
        <?php if ($mini): ?><button type="button" class="mf-cambiar">Ver la miniatura</button><?php endif; ?>
      </div>
      <div>
        <div class="mf-auto-anio"><?= $h($c['year']) ?></div>
        <h3><a href="<?= $url ?>"><?= $h($modelo($c)) ?></a></h3>
        <?php if ($res): ?><div class="mf-resultado<?= preg_match('/^(Ganó|Título)/u', $res) ? ' gano' : '' ?>"><?= $h($res) ?></div><?php endif; ?>
        <?php if ($c['note']): ?><p class="mf-nota"><?= $h($c['note']) ?></p><?php endif; ?>
        <a class="mf-ficha" href="<?= $url ?>">Ver ficha</a>
        <?php if ($admin): ?> <a class="mf-ficha" href="?page=edit&id=<?= $id ?>" style="margin-left:14px;">Editar</a><?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
</div>

<script>
document.querySelectorAll('.mf-auto').forEach(function (auto) {
  var foto = auto.querySelector('.mf-foto'), boton = auto.querySelector('.mf-cambiar');
  if (!boton) return;
  function ver(mini) {
    foto.classList.toggle('ver-mini', mini);
    boton.textContent = mini ? 'Ver el auto real' : 'Ver la miniatura';
  }
  foto.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') ver(true); });
  foto.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') ver(false); });
  boton.addEventListener('click', function () { ver(!foto.classList.contains('ver-mini')); });
});
</script>
