<?php
$s = getStats();
$db = getDB();

// ── Récords ────────────────────────────────────────────────
$oldest    = $db->query("SELECT * FROM cars ORDER BY year ASC, id ASC LIMIT 1")->fetch();
$newest    = $db->query("SELECT * FROM cars ORDER BY year DESC, id DESC LIMIT 1")->fetch();
$topDrv    = $db->query("SELECT driver, COUNT(*) as cnt FROM cars WHERE driver != '' GROUP BY driver ORDER BY cnt DESC LIMIT 1")->fetch();
$topTeam   = $db->query("SELECT team,   COUNT(*) as cnt FROM cars GROUP BY team   ORDER BY cnt DESC LIMIT 1")->fetch();
$topYear   = $db->query("SELECT year,   COUNT(*) as cnt FROM cars GROUP BY year   ORDER BY cnt DESC LIMIT 1")->fetch();
$champCnt  = (int)$db->query("SELECT COUNT(*) FROM cars WHERE is_champion=1")->fetchColumn();

// ── Miniaturas ─────────────────────────────────────────────
$withScale = (int)$db->query("SELECT COUNT(DISTINCT car_id) FROM car_images WHERE type = 'mini'")->fetchColumn();
$withReal  = (int)$db->query("SELECT COUNT(DISTINCT car_id) FROM car_images WHERE type = 'auto'")->fetchColumn();
$withBoth  = (int)$db->query("
    SELECT COUNT(*) FROM (
        SELECT car_id FROM car_images WHERE type = 'auto'
        INTERSECT
        SELECT car_id FROM car_images WHERE type = 'mini'
    ) t
")->fetchColumn();
$total     = (int)$s['total'];
$withPhoto = (int)$db->query("SELECT COUNT(*) FROM cars WHERE EXISTS(SELECT 1 FROM car_images ci WHERE ci.car_id=cars.id)")->fetchColumn();
$scalePct  = $total ? round($withScale / $total * 100) : 0;
$bothPct   = $total ? round($withBoth  / $total * 100) : 0;

// ── Por fabricante (maker) ─────────────────────────────────
$byMaker   = $s['by_maker'];
$maxMaker  = max(array_column($byMaker, 'cnt') ?: [1]);

// ── Campeones ──────────────────────────────────────────────
$champList = $db->query("SELECT MIN(id) as id, year, driver, team, model FROM cars WHERE is_champion=1 GROUP BY year, driver, team ORDER BY year")->fetchAll();
$champYears = count(array_unique(array_column($champList, 'year')));

// ── Fotos para récords y campeones ────────────────
$photoOf = [];
foreach ($db->query("SELECT car_id, path FROM car_images ORDER BY " . PHOTO_ORDER) as $ph) {
    $photoOf[(int)$ph['car_id']] ??= $ph['path']; // la primera de cada auto
}
$carThumb = fn($id) => thumbPath($photoOf[(int)$id] ?? '');
$carUrl   = fn($car) => '?page=car&slug=' . rawurlencode(makeCarSlug($car));
// Auto representativo de un récord: uno campeón si lo hay, y el más nuevo
$sampleCar = function(string $col, $val) use ($db) {
    $col = in_array($col, ['driver', 'team', 'year'], true) ? $col : 'team';
    $st  = $db->prepare("SELECT * FROM cars WHERE $col = ? ORDER BY is_champion DESC, year DESC, id DESC LIMIT 1");
    $st->execute([$val]);
    return $st->fetch();
};
$miniPath = $db->query("SELECT path FROM car_images WHERE type = 'mini' ORDER BY id DESC LIMIT 1")->fetchColumn();
$isFangio = $topDrv['driver'] === 'Juan Manuel Fangio';
$records  = [
    ['🏺', 'AUTO MÁS ANTIGUO', $oldest['year'] . ' · ' . $oldest['team'], $oldest['driver'] ?: '—', $carThumb($oldest['id']), $carUrl($oldest)],
    ['⚡', 'AUTO MÁS MODERNO', $newest['year'] . ' · ' . $newest['team'], $newest['driver'] ?: '—', $carThumb($newest['id']), $carUrl($newest)],
    ['🧑‍✈️', 'PILOTO MÁS REPRESENTADO', $topDrv['driver'], $topDrv['cnt'] . ' modelos' . ($isFangio ? ', con el Museo Fangio' : ''),
        $carThumb($sampleCar('driver', $topDrv['driver'])['id']), $isFangio ? '?page=museo_fangio' : '?page=collection&driver=' . rawurlencode($topDrv['driver'])],
    ['🏎️', 'ESCUDERÍA MÁS REPRESENTADA', $topTeam['team'], $topTeam['cnt'] . ' modelos',
        $carThumb($sampleCar('team', $topTeam['team'])['id']), '?page=collection&team=' . rawurlencode($topTeam['team'])],
    ['📅', 'AÑO CON MÁS MODELOS', (string)$topYear['year'], $topYear['cnt'] . ' autos de ese año',
        $carThumb($sampleCar('year', $topYear['year'])['id']), '?page=collection&year=' . (int)$topYear['year']],
    ['📐', 'ESCALA DE LA COLECCIÓN', '1:43', $s['years'] . ' temporadas en miniatura', thumbPath($miniPath ?: ''), '?page=miniaturas'],
];

// ── Top escuderías y pilotos ───────────────────────────────
$maxTeam   = max(array_column($s['by_team'],   'cnt') ?: [1]);
$maxDriver = max(array_column($s['by_driver'], 'cnt') ?: [1]);

// ── Por década ─────────────────────────────────────────────
$maxDecade = max(array_column($s['by_decade'], 'cnt') ?: [1]);
?>

<style>
/* ══ Stats 2.0 ══════════════════════════════════════════ */

.s2-kpi-strip {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 1px;
  background: var(--border);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  overflow: hidden;
  margin-bottom: 32px;
}
@media (max-width: 900px) { .s2-kpi-strip { grid-template-columns: repeat(3, 1fr); } }
@media (max-width: 500px)  { .s2-kpi-strip { grid-template-columns: repeat(2, 1fr); } }

.s2-kpi {
  background: var(--bg2);
  padding: 28px 20px;
  text-align: center;
  position: relative;
  transition: background .2s;
}
.s2-kpi:hover { background: var(--bg3); }
.s2-kpi::after {
  content: '';
  position: absolute; top: 0; left: 0; right: 0;
  height: 3px; background: var(--red);
  opacity: 0; transition: opacity .2s;
}
.s2-kpi:hover::after { opacity: 1; }
.s2-kpi-n {
  font-family: 'Formula1', sans-serif;
  font-family: 'Formula1', sans-serif;
  font-size: 28px; font-weight: 900;
  color: var(--text); line-height: 1; margin-bottom: 8px;
}
.s2-kpi-n.red  { color: var(--red); }
.s2-kpi-n.gold { color: var(--gold); }
.s2-kpi-l {
  font-family: 'Formula1', sans-serif;
  font-size: 9px; letter-spacing: 2.5px; color: var(--muted);
}

.s2-section { margin-bottom: 32px; }
.s2-section-head {
  display: flex; align-items: center; gap: 12px;
  margin-bottom: 18px; padding-bottom: 12px;
  border-bottom: 1px solid var(--border);
}
.s2-section-icon { font-size: 18px; }
.s2-section-title {
  font-family: 'Formula1', sans-serif;
  font-size: 11px; font-weight: 700; letter-spacing: 3px; color: var(--muted);
}
.s2-section-badge {
  margin-left: auto; white-space: nowrap;
  font-family: 'Formula1', sans-serif; font-size: 10px;
  color: var(--red); background: var(--red-glow);
  border: 1px solid rgba(225,6,0,.3);
  padding: 3px 10px; border-radius: 20px; letter-spacing: 1px;
}

.s2-records {
  display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px;
}
@media (max-width: 900px) { .s2-records { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 500px)  { .s2-records { grid-template-columns: 1fr; } }

.s2-rec {
  position: relative; overflow: hidden; isolation: isolate;
  min-height: 190px; padding: 18px 20px;
  display: flex; align-items: flex-end; gap: 12px;
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  color: inherit; text-decoration: none;
  transition: border-color .2s;
}
.s2-rec-photo {
  position: absolute; inset: 0; z-index: -2;
  width: 100%; height: 100%; object-fit: cover;
  transition: transform .6s cubic-bezier(.2,.7,.2,1);
}
.s2-rec::before {
  content: ''; position: absolute; inset: 0; z-index: -1;
  background: linear-gradient(to top, rgba(10,10,10,.96) 12%, rgba(10,10,10,.72) 46%, rgba(10,10,10,.1) 85%);
}
.s2-rec:hover, .s2-rec:focus-visible { border-color: var(--red); }
.s2-rec:hover .s2-rec-photo, .s2-rec:focus-visible .s2-rec-photo { transform: scale(1.06); }
.s2-rec-icon { font-size: 22px; flex-shrink: 0; }
.s2-rec-label {
  font-family: 'Formula1', sans-serif;
  font-size: 9px; letter-spacing: 1.5px; color: var(--text2); margin-bottom: 5px;
}
.s2-rec-val  { font-size: 17px; font-weight: 700; color: var(--text); line-height: 1.25; margin-bottom: 3px; }
.s2-rec-sub  { font-size: 13px; color: var(--text2); }

.s2-vitrina {
  display: grid; grid-template-columns: 1fr 1fr; gap: 22px; margin-bottom: 32px;
}
@media (max-width: 700px) { .s2-vitrina { grid-template-columns: 1fr; } }

.s2-card {
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius-lg); padding: 24px;
}

.s2-coverage-row { display: flex; flex-direction: column; gap: 14px; }
.s2-cov-header {
  display: flex; justify-content: space-between;
  align-items: baseline; margin-bottom: 7px;
}
.s2-cov-label { font-size: 14px; color: var(--text2); font-weight: 600; }
.s2-cov-val   { font-family: 'Formula1', sans-serif; font-size: 13px; color: var(--text); }
.s2-cov-pct   { font-family: 'Formula1', sans-serif; font-size: 11px; color: var(--muted); margin-left: 6px; }
.s2-progress  { height: 8px; background: var(--bg4); border-radius: 4px; overflow: hidden; }
.s2-progress-fill {
  height: 100%; border-radius: 4px;
  transition: width .8s cubic-bezier(.4,0,.2,1);
}
.s2-progress-fill.red  { background: var(--red); }
.s2-progress-fill.gold { background: var(--gold); }
.s2-progress-fill.blue { background: #4a9eff; }
.s2-progress-fill:not(.pfx-animated) { width: 0 !important; }
.s2-progress-fill.pfx-animated { width: var(--target-w) !important; }

.s2-bar-row { min-height: 42px; box-sizing: border-box;
  display: flex; align-items: center; gap: 10px;
  margin: 0 -8px 3px; padding: 5px 8px; border-radius: 6px;
  color: inherit; text-decoration: none; transition: background .15s;
}
.s2-bar-row:hover, .s2-bar-row:focus-visible { background: var(--bg3); }
.s2-bar-row:hover .s2-bar-label, .s2-bar-row:focus-visible .s2-bar-label { color: var(--text); }
.s2-bar-rank { font-family: 'Formula1', sans-serif; font-size: 9px; color: var(--muted); min-width: 18px; text-align: right; }
.s2-bar-label { font-size: 14px; color: var(--text2); flex: 0 0 168px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.s2-bar-track { flex: 1; height: 8px; background: var(--bg4); border-radius: 4px; overflow: hidden; }
.s2-bar-fill  { height: 100%; width: 0; background: var(--team, var(--red)); border-radius: 4px; transition: width .7s cubic-bezier(.4,0,.2,1); }
.s2-bar-fill.gold { background: var(--gold); }
.s2-bar-val { font-family: 'Formula1', sans-serif; font-size: 11px; color: var(--muted); min-width: 22px; text-align: right; }

.s2-decades { display: flex; align-items: flex-end; gap: 8px; height: 190px; }
.s2-dec-col { flex: 1; display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end; gap: 5px; }
.s2-dec-val { font-family: 'Formula1', sans-serif; font-size: 10px; color: var(--muted); }
.s2-dec-val.peak { color: var(--gold); font-weight: 700; }
.s2-dec-bar-wrap { flex: 1; width: 100%; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: 5px; }
.s2-dec-bar { width: 100%; flex-shrink: 0; background: var(--red); border-radius: 4px 4px 0 0; min-height: 4px; height: 0; transition: height .7s cubic-bezier(.4,0,.2,1); }
.s2-dec-bar.peak { background: var(--gold); }
.s2-dec-label { font-family: 'Formula1', sans-serif; font-size: 8px; color: var(--muted); white-space: nowrap; }

.s2-ranking-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 22px; margin-bottom: 32px; }
@media (max-width: 700px) { .s2-ranking-cols { grid-template-columns: 1fr; } }

/* ── Campeones ── */
.s2-champ-grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 12px; } /* 12 visibles: 6, 4, 3 o 2 por fila */
@media (max-width: 1250px) { .s2-champ-grid { grid-template-columns: repeat(4, 1fr); } }
@media (max-width: 700px)  { .s2-champ-grid { grid-template-columns: repeat(3, 1fr); } }
.s2-champ {
  display: block; overflow: hidden; color: inherit; text-decoration: none;
  background: var(--bg2); border: 1px solid var(--border); border-radius: var(--radius-lg);
  transition: border-color .2s;
}
.s2-champ:hover, .s2-champ:focus-visible { border-color: var(--gold); }
.s2-champ-photo { display: block; height: 104px; overflow: hidden; background: var(--bg4); }
.s2-champ-photo img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .5s cubic-bezier(.2,.7,.2,1); }
.s2-champ:hover .s2-champ-photo img { transform: scale(1.07); }
.s2-champ-info { display: block; padding: 11px 13px 13px; line-height: 1.3; }
.s2-champ-info span { display: block; }
.s2-champ-year { font-family: 'Formula1', sans-serif; font-size: 15px; font-weight: 900; color: var(--gold); }
.s2-champ-name { font-size: 14px; font-weight: 700; color: var(--text); margin: 3px 0 1px; }
.s2-champ-team { font-size: 13px; color: var(--text2); }
.s2-champ-grid:not(.all) .s2-champ:nth-child(n+13) { display: none; }
.s2-more {
  display: block; margin: 18px auto 0; cursor: pointer;
  font-family: 'Formula1', sans-serif; font-size: 12px; color: var(--text);
  background: var(--bg3); border: 1px solid var(--border2); border-radius: 22px; padding: 12px 22px;
}
.s2-more:hover { border-color: var(--gold); }

@media (max-width: 500px) {
  .s2-bar-label { flex-basis: 172px; }
  .s2-rec { min-height: 160px; }
  .s2-champ-grid { grid-template-columns: 1fr 1fr; }
}
@media (prefers-reduced-motion: reduce) {
  .s2-bar-fill, .s2-dec-bar, .s2-rec-photo, .s2-champ-photo img { transition: none; }
}
</style>

<!-- ══ TÍTULO ══════════════════════════════════════════════ -->
<div class="page-title">📊 ESTADÍSTICAS <span>DE LA COLECCIÓN</span></div>

<!-- ══ KPI STRIP ═══════════════════════════════════════════ -->
<div class="s2-kpi-strip">
  <div class="s2-kpi">
    <div class="s2-kpi-n red"><?= $total ?></div>
    <div class="s2-kpi-l">AUTOS</div>
  </div>
  <div class="s2-kpi">
    <div class="s2-kpi-n"><?= $s['teams'] ?></div>
    <div class="s2-kpi-l">ESCUDERÍAS</div>
  </div>
  <div class="s2-kpi">
    <div class="s2-kpi-n"><?= $s['drivers'] ?></div>
    <div class="s2-kpi-l">PILOTOS</div>
  </div>
  <div class="s2-kpi">
    <div class="s2-kpi-n gold"><?= $champCnt ?></div>
    <div class="s2-kpi-l">CAMPEONES</div>
  </div>
  <div class="s2-kpi">
    <div class="s2-kpi-n"><?= $s['years'] ?></div>
    <div class="s2-kpi-l">TEMPORADAS</div>
  </div>
</div>

<!-- ══ RÉCORDS ══════════════════════════════════════════════ -->
<div class="s2-section">
  <div class="s2-section-head">
    <span class="s2-section-icon">🎯</span>
    <span class="s2-section-title">RÉCORDS DE LA COLECCIÓN</span>
  </div>
  <div class="s2-records">
    <?php foreach ($records as [$ico, $label, $val, $sub, $img, $url]): ?>
    <a class="s2-rec" href="<?= htmlspecialchars($url) ?>">
      <?php if ($img): ?><img class="s2-rec-photo" src="<?= htmlspecialchars($img) ?>" alt="" loading="lazy"><?php endif; ?>
      <span class="s2-rec-icon"><?= $ico ?></span>
      <div>
        <div class="s2-rec-label"><?= $label ?></div>
        <div class="s2-rec-val"><?= htmlspecialchars($val) ?></div>
        <div class="s2-rec-sub"><?= htmlspecialchars($sub) ?></div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
</div>

<!-- ══ RANKINGS ═════════════════════════════════════════════ -->
<div class="s2-section">
  <div class="s2-section-head">
    <span class="s2-section-icon">📊</span>
    <span class="s2-section-title">RANKINGS</span>
  </div>
  <div class="s2-ranking-cols">
    <div class="s2-card">
      <div class="chart-title">🏎️ TOP ESCUDERÍAS</div>
      <?php foreach ($s['by_team'] as $i => $row): ?>
      <a class="s2-bar-row" href="?page=collection&team=<?= rawurlencode($row['team']) ?>" <?= teamColorStyle($row['team']) ?>>
        <span class="s2-bar-rank"><?= $i+1 ?></span>
        <span class="s2-bar-label"><?= htmlspecialchars($row['team']) ?></span>
        <div class="s2-bar-track">
          <div class="s2-bar-fill" data-w="<?= round($row['cnt']/$maxTeam*100) ?>"></div>
        </div>
        <span class="s2-bar-val"><?= $row['cnt'] ?></span>
      </a>
      <?php endforeach; ?>
    </div>
    <div class="s2-card">
      <div class="chart-title">🧑‍✈️ TOP PILOTOS</div>
      <?php foreach ($s['by_driver'] as $i => $row): if (!$row['driver']) continue; ?>
      <a class="s2-bar-row" href="?page=collection&driver=<?= rawurlencode($row['driver']) ?>">
        <span class="s2-bar-rank"><?= $i+1 ?></span>
        <?= driverAvatar($row['driver']) ?>
        <span class="s2-bar-label"><?= htmlspecialchars($row['driver']) ?></span>
        <div class="s2-bar-track">
          <div class="s2-bar-fill gold" data-w="<?= round($row['cnt']/$maxDriver*100) ?>"></div>
        </div>
        <span class="s2-bar-val"><?= $row['cnt'] ?></span>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- ══ DÉCADAS ══════════════════════════════════════════════ -->
<div class="s2-section">
  <div class="s2-section-head">
    <span class="s2-section-icon">🕰️</span>
    <span class="s2-section-title">AUTOS POR DÉCADA</span>
  </div>
  <div class="s2-card" style="margin-bottom:32px">
    <div class="s2-decades">
      <?php foreach ($s['by_decade'] as $row):
        $pct    = round($row['cnt'] / $maxDecade * 100);
        $isPeak = $row['cnt'] == $maxDecade;
      ?>
      <div class="s2-dec-col">
        <div class="s2-dec-bar-wrap">
          <div class="s2-dec-val <?= $isPeak ? 'peak' : '' ?>"><?= $row['cnt'] ?></div>
          <div class="s2-dec-bar <?= $isPeak ? 'peak' : '' ?>" data-h="<?= $pct ?>"></div>
        </div>
        <div class="s2-dec-label"><?= $row['decade'] ?>s</div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- ══ CAMPEONES ════════════════════════════════════════════ -->
<div class="s2-section">
  <div class="s2-section-head">
    <span class="s2-section-icon">🏆</span>
    <span class="s2-section-title">CAMPEONES EN LA COLECCIÓN</span>
    <span class="s2-section-badge"><?= $champYears ?> TEMPORADAS</span>
  </div>
  <div class="s2-champ-grid" id="s2Champs">
    <?php foreach (array_reverse($champList) as $c): $img = $carThumb($c['id']); ?>
    <a class="s2-champ" href="<?= htmlspecialchars($carUrl($c)) ?>">
      <span class="s2-champ-photo"><?php if ($img): ?><img src="<?= htmlspecialchars($img) ?>" alt="" loading="lazy"><?php endif; ?></span>
      <span class="s2-champ-info">
        <span class="s2-champ-year"><?= $c['year'] ?></span>
        <span class="s2-champ-name"><?= htmlspecialchars($c['driver']) ?></span>
        <span class="s2-champ-team"><?= htmlspecialchars($c['team']) ?></span>
      </span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php if (count($champList) > 12): ?>
  <button type="button" class="s2-more" id="s2More">Ver los <?= count($champList) ?></button>
  <?php endif; ?>
</div>

<script>
(function() {
  // Ejecuta fn la primera vez que el elemento entra en pantalla
  function onView(el, fn) {
    if (!('IntersectionObserver' in window)) { fn(el); return; }
    var obs = new IntersectionObserver(function(entries) {
      if (entries.some(function(e) { return e.isIntersecting; })) { obs.disconnect(); fn(el); }
    }, { threshold: 0.1 });
    obs.observe(el);
  }

  // Se observa la fila o la columna: una barra con tamaño 0 no dispara nada
  document.querySelectorAll('.s2-bar-fill[data-w]').forEach(function(el) {
    onView(el.parentElement, function() { el.style.width = el.dataset.w + '%'; });
  });
  document.querySelectorAll('.s2-dec-bar[data-h]').forEach(function(el) {
    // 20px reservados para el número que va encima de la barra
    onView(el.parentElement, function() { el.style.height = 'calc((100% - 20px) * ' + el.dataset.h / 100 + ')'; });
  });

  var more = document.getElementById('s2More');
  if (more) more.addEventListener('click', function() {
    document.getElementById('s2Champs').classList.add('all');
    more.remove();
  });
})();
</script>
