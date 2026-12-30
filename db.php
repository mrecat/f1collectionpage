<?php
define('DB_PATH', __DIR__ . '/data/collection.db');

// Tipos de foto. Cada fila de car_images dice qué muestra (columna type);
// sort_order solo ordena las fotos de un mismo tipo.
const PHOTO_TYPES = [
    'auto' => ['icon' => '🏎️', 'label' => 'AUTO REAL'],
    'mini' => ['icon' => '🔬', 'label' => 'MINIATURA'],
];
const MAX_CAR_PHOTOS = 5;

// Primero las del auto real y después las miniaturas. La primera es la portada.
const PHOTO_ORDER = "CASE type WHEN 'auto' THEN 0 ELSE 1 END, sort_order ASC, id ASC";

// Subconsulta con la portada de cada auto, para consultas sobre "cars c".
const COVER_SQL = '(SELECT path FROM car_images WHERE car_id = c.id ORDER BY ' . PHOTO_ORDER . ' LIMIT 1)';

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        if (!is_dir(__DIR__ . '/data')) {
            mkdir(__DIR__ . '/data', 0755, true);
        }
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        initDB($pdo);
    }
    return $pdo;
}

function initDB(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cars (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            year       INTEGER NOT NULL,
            team       TEXT NOT NULL,
            model      TEXT NOT NULL,
            driver     TEXT NOT NULL,
            maker      TEXT NOT NULL,
            collection TEXT NOT NULL,
            note       TEXT,
            image_path TEXT DEFAULT NULL,
            favorite   INTEGER DEFAULT 0,
            created_at TEXT DEFAULT (datetime('now'))
        )
    ");
    // Intentos de login fallidos, para el bloqueo por fuerza bruta
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            ip           TEXT    NOT NULL,
            attempted_at INTEGER NOT NULL
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts ON login_attempts (ip, attempted_at)");

    // Add image_path if upgrading from v1
    try { $pdo->exec("ALTER TABLE cars ADD COLUMN image_path TEXT DEFAULT NULL"); } catch(Exception $e) {}
    // Add performance field if upgrading
    try { $pdo->exec("ALTER TABLE cars ADD COLUMN performance TEXT DEFAULT NULL"); } catch(Exception $e) {}
    // Add champion flag if upgrading
    try { $pdo->exec("ALTER TABLE cars ADD COLUMN is_champion INTEGER DEFAULT 0"); } catch(Exception $e) {}
    try { $pdo->exec("ALTER TABLE cars ADD COLUMN is_team_champion INTEGER DEFAULT 0"); } catch(Exception $e) {}
    // Categoría de colección: 'f1' (default, todo lo existente) o 'fangio' (Museo Fangio)
    try { $pdo->exec("ALTER TABLE cars ADD COLUMN category TEXT DEFAULT 'f1'"); } catch(Exception $e) {}
    try { $pdo->exec("UPDATE cars SET category = 'f1' WHERE category IS NULL OR category = ''"); } catch(Exception $e) {}

    // Tabla de configuración general (about, etc.)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS settings (
            key   TEXT PRIMARY KEY,
            value TEXT
        )
    ");

    // Tabla de múltiples imágenes por auto
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS car_images (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            car_id     INTEGER NOT NULL,
            path       TEXT NOT NULL,
            type       TEXT NOT NULL DEFAULT 'auto',
            label      TEXT DEFAULT '',
            sort_order INTEGER DEFAULT 0,
            created_at TEXT DEFAULT (datetime('now')),
            FOREIGN KEY (car_id) REFERENCES cars(id) ON DELETE CASCADE
        )
    ");

    migratePhotoTypes($pdo);

    // Fotos convertidas a WebP: si esta base todavía apunta a .png/.jpg que ya
    // no están en disco pero existe el .webp equivalente, corrige la ruta.
    migrateImagePathsToWebp($pdo);

    // Migrar image_path legacy → car_images (se ejecuta una sola vez)
    $legacy = $pdo->query("SELECT id, image_path FROM cars WHERE image_path IS NOT NULL AND image_path != ''")->fetchAll();
    foreach ($legacy as $row) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM car_images WHERE car_id=? AND path=?");
        $chk->execute([$row['id'], $row['image_path']]);
        if ((int)$chk->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO car_images (car_id, path, type, sort_order) VALUES (?,?,'auto',0)")
                ->execute([$row['id'], $row['image_path']]);
        }
    }

    // Limpiar referencias a imágenes que ya no existen en disco
    // NOTA: antes esto se ejecutaba automáticamente en cada carga de página
    // (cleanOrphanImages($pdo)) y borraba de la base de datos cualquier
    // referencia a foto cuyo archivo no estuviera presente en ese momento en
    // data/images/ — destructivo si el sitio se corre antes de copiar las
    // fotos. Ahora es una acción manual: ver repair.php / botón de admin.

    // Seed data only if empty
    $count = $pdo->query("SELECT COUNT(*) FROM cars")->fetchColumn();
    if ($count == 0) {
        seedData($pdo);
    }
}

// Agrega el tipo de foto a las bases que no lo tienen. Antes el tipo se deducía
// del orden (0 = auto real, 1 = miniatura), así que se completa con esa regla,
// una sola vez: a partir de ahí manda la columna type.
function migratePhotoTypes(PDO $pdo): void {
    $cols = array_column($pdo->query("PRAGMA table_info(car_images)")->fetchAll(), 'name');
    if (in_array('type', $cols, true)) return;
    $pdo->beginTransaction();
    try {
        $pdo->exec("ALTER TABLE car_images ADD COLUMN type TEXT NOT NULL DEFAULT 'auto'");
        $pdo->exec("UPDATE car_images SET type = 'mini' WHERE sort_order = 1");
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        // Si otra visita la agregó al mismo tiempo, ya está hecho
        if (strpos($e->getMessage(), 'duplicate column') === false) throw $e;
    }
}

// Corrige rutas viejas (.png/.jpg/.gif) hacia su .webp cuando el original ya no
// existe y el .webp sí. No borra nada y no toca rutas cuyo archivo sigue estando.
// Costo normal: dos consultas que devuelven cero filas.
function migrateImagePathsToWebp(PDO $pdo): void {
    $targets = [['car_images', 'path'], ['cars', 'image_path']];
    foreach ($targets as [$table, $col]) {
        $rows = $pdo->query("SELECT id, $col AS p FROM $table
                             WHERE $col IS NOT NULL AND $col != '' AND lower($col) NOT LIKE '%.webp'")->fetchAll();
        foreach ($rows as $row) {
            $webp = preg_replace('/\.[A-Za-z0-9]+$/', '.webp', $row['p']);
            if ($webp === $row['p']) continue;
            if (!file_exists(__DIR__ . '/' . $row['p']) && file_exists(__DIR__ . '/' . $webp)) {
                $pdo->prepare("UPDATE $table SET $col = ? WHERE id = ?")->execute([$webp, $row['id']]);
            }
        }
    }
}

// Convierte una imagen recién subida a WebP (máx. 1600 px de lado, calidad 82).
// Devuelve el nombre de archivo final. Si GD/WebP no está disponible o algo
// falla, deja el archivo original intacto y devuelve su mismo nombre.
function convertUploadToWebp(string $dir, string $name): string {
    $src = $dir . $name;
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'webp' || !function_exists('imagewebp') || !function_exists('imagecreatefromstring')) {
        return $name;
    }
    $data = @file_get_contents($src);
    $img  = $data !== false ? @imagecreatefromstring($data) : false;
    if (!$img) return $name;

    // Respetar la orientación EXIF de las fotos de celular (GD la ignora)
    if (in_array($ext, ['jpg', 'jpeg']) && function_exists('exif_read_data')) {
        $exif  = @exif_read_data($src);
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 0] ?? 0;
        if ($angle) {
            $rot = imagerotate($img, $angle, 0);
            if ($rot) { imagedestroy($img); $img = $rot; }
        }
    }

    if (!imageistruecolor($img)) imagepalettetotruecolor($img);

    $w = imagesx($img); $h = imagesy($img); $max = 1600;
    if (max($w, $h) > $max) {
        $ratio  = $max / max($w, $h);
        $scaled = imagescale($img, (int)round($w * $ratio), (int)round($h * $ratio), IMG_BICUBIC);
        if ($scaled) { imagedestroy($img); $img = $scaled; }
    }
    imagealphablending($img, false);
    imagesavealpha($img, true);

    $newName = pathinfo($name, PATHINFO_FILENAME) . '.webp';
    $ok = @imagewebp($img, $dir . $newName, 82);
    imagedestroy($img);
    if (!$ok || !file_exists($dir . $newName) || filesize($dir . $newName) === 0) {
        @unlink($dir . $newName);
        return $name;
    }
    unlink($src);
    return $newName;
}

// ─── Versiones livianas para los listados ─────────────────────────────────────
// Cada foto tiene una copia de hasta 480px en data/images/thumbs/, con el mismo
// nombre y extensión .webp. Se crea al subirla y se borra junto con la original.
const THUMB_DIR = 'data/images/thumbs/';

function thumbFor(string $path): string {
    return THUMB_DIR . pathinfo($path, PATHINFO_FILENAME) . '.webp';
}

// Ruta para mostrar en un listado: la liviana si existe, si no la original.
function thumbPath(?string $path): string {
    if (!$path) return '';
    $thumb = thumbFor($path);
    return is_file(__DIR__ . '/' . $thumb) ? $thumb : $path;
}

// GD es la extensión de PHP que procesa imágenes. En XAMPP viene apagada: se
// prende en php.ini sacando el ";" de la línea ;extension=gd y reiniciando Apache.
function canProcessImages(): bool {
    return function_exists('imagewebp') && function_exists('imagecreatefromstring');
}

// Crea las copias livianas que falten, por ejemplo de fotos cargadas con GD apagado.
function createMissingThumbs(): void {
    if (!canProcessImages()) return;
    foreach (getDB()->query("SELECT path FROM car_images")->fetchAll(PDO::FETCH_COLUMN) as $path) {
        if (!is_file(__DIR__ . '/' . thumbFor($path))) createThumb($path);
    }
}

function createThumb(string $path): void {
    if (!canProcessImages()) return;
    $data = @file_get_contents(__DIR__ . '/' . $path);
    $img  = $data !== false ? @imagecreatefromstring($data) : false;
    if (!$img) return;
    if (!imageistruecolor($img)) imagepalettetotruecolor($img);

    $w = imagesx($img); $h = imagesy($img); $max = 480;
    if (max($w, $h) > $max) {
        $ratio  = $max / max($w, $h);
        $scaled = imagescale($img, max(1, (int)round($w * $ratio)), max(1, (int)round($h * $ratio)), IMG_BICUBIC);
        if ($scaled) { imagedestroy($img); $img = $scaled; }
    }
    imagealphablending($img, false);
    imagesavealpha($img, true);

    if (!is_dir(__DIR__ . '/' . THUMB_DIR)) @mkdir(__DIR__ . '/' . THUMB_DIR, 0755, true);
    $full = __DIR__ . '/' . thumbFor($path);
    $ok   = @imagewebp($img, $full, 78);
    imagedestroy($img);
    if (!$ok || @filesize($full) === 0) @unlink($full);
}

function deleteThumb(string $path): void {
    $full = __DIR__ . '/' . thumbFor($path);
    if (is_file($full)) unlink($full);
}

function cleanOrphanImages(PDO $pdo): void {
    $imgs = $pdo->query("SELECT id, path FROM car_images")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($imgs as $img) {
        $full = __DIR__ . '/' . $img['path'];
        if (!file_exists($full)) {
            $pdo->prepare("DELETE FROM car_images WHERE id = ?")->execute([$img['id']]);
        }
    }
    // Limpiar también image_path legacy
    $legacy = $pdo->query("SELECT id, image_path FROM cars WHERE image_path IS NOT NULL AND image_path != ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($legacy as $row) {
        if (!file_exists(__DIR__ . '/' . $row['image_path'])) {
            $pdo->prepare("UPDATE cars SET image_path = NULL WHERE id = ?")->execute([$row['id']]);
        }
    }
}

function seedData(PDO $pdo): void {
    $data = [
        [1936,'Auto Union','TYP C','Bernd Rosemeyer','IXO','Leyendas de la F1 - España','Bestia de motor central V16; gloria de preguerra.'],
        [1950,'Alfa Romeo','Alfa Romeo 158','Nino Farina','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El primer auto campeón de la historia de la F1 (1950).'],
        [1951,'Alfa Romeo','Alfa Romeo 159','Juan Manuel Fangio','IXO / Coleccion Fangio','Museo Fangio','El auto del título mundial de Juan Manuel Fangio.'],
        [1951,'Ferrari','Ferrari 375 Indy','Alberto Ascari','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El Ferrari que compitió en las 500 Millas de Indianápolis.'],
        [1954,'Mercedes Benz','Mercedes W196 (sin carenar)','Juan Manuel Fangio','IXO / Coleccion Fangio','Museo Fangio','Las "Flechas de Plata" originales en versión clásica.'],
        [1955,'Mercedes Benz','Mercedes W196','Juan Manuel Fangio','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Versión carenada para circuitos de alta velocidad (Monza).'],
        [1955,'Lancia','Lancia D50','Alberto Ascari','Leyendas De La F1','Leyendas de la F1 - Planeta DeAgostini','El diseño que fusionó a Lancia con la Scuderia Ferrari.'],
        [1954,'Maserati','Maserati 250F','Juan Manuel Fangio','IXO / Coleccion Fangio','Museo Fangio','El 250F de 1954: con él, Fangio ganó en Argentina y Bélgica antes de pasar a Mercedes.'],
        [1957,'Maserati','Maserati 250F','Juan Manuel Fangio','IXO / Coleccion Fangio','Museo Fangio','Victoria épica de Fangio en Nürburgring 1957.'],
        [1957,'Maserati','Maserati 250F','Juan Manuel Fangio','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto más equilibrado y exitoso de la década del 50.'],
        [1958,'Ferrari','Ferrari 246 F1','Mike Hawthorn','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El último campeón del mundo con motor delantero.'],
        [1963,'Lotus','Lotus 25','Jim Clark','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Introducción del chasis monocasco; liviano y revolucionario.'],
        [1964,'Ferrari','Ferrari 512 F1','Lorenzo Bandini','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El último V12 de Ferrari antes de la era de 3 litros.'],
        [1965,'Lancia / Ferrari','Lancia D50','Juan Manuel Fangio','IXO / Coleccion Fangio','Museo Fangio','Innovador diseño con tanques de nafta laterales.'],
        [1967,'Brabham','Brabham BT24','Denis Hulme','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Filosofía de simplicidad y ligereza de Jack Brabham.'],
        [1967,'Eagle','Eagle Mk1','Dan Gurney','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Uno de los F1 más estéticos de la historia; motor Gurney-Weslake.'],
        [1967,'Honda','Honda RA300','John Surtees','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La potencia del motor V12 japonés en el chasis Lola.'],
        [1968,'Lotus','Lotus 49B','Graham Hill','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primer auto con alerones integrados y publicidad comercial.'],
        [1969,'Matra','Matra MS80','Jackie Stewart','IXO / Altaya España','Leyendas de la F1 - España','Campeón 1969. Chasis francés con motor Ford Cosworth.'],
        [1969,'Matra','Matra MS10','Jackie Stewart','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El título de Jackie Stewart con chasis francés.'],
        [1970,'BRM','BRM P153','Pedro Rodríguez','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El motor V12 de BRM en su máxima expresión.'],
        [1971,'Lotus','Lotus 56B','Emerson Fittipaldi','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El experimento fallido pero fascinante de motor a turbina.'],
        [1971,'March','March 711','Ronnie Peterson','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Famoso por su ala delantera tipo "bandeja de té".'],
        [1972,'BRM','BRM P160B','Jean-Pierre Beltoise','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Histórica victoria de Beltoise en Mónaco bajo lluvia.'],
        [1972,'Ferrari','Ferrari 312 B2','Mario Andretti','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El motor Flat-12 de Ferrari; sonido inconfundible.'],
        [1972,'Lotus','Lotus 72D','Emerson Fittipaldi','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El JPS negro y oro; perfección del diseño en cuña.'],
        [1973,'Tyrrell','Tyrrell 006','Jackie Stewart','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto del retiro del tricampeón Jackie Stewart.'],
        [1975,'Brabham','Brabham BT44B','Carlos Pace','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Diseño de Gordon Murray; única victoria de Carlos Pace.'],
        [1975,'Ferrari','Ferrari 312 B3','Clay Regazzoni','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La evolución hacia el efecto suelo de Maranello.'],
        [1975,'Hesketh','Hesketh 308B','James Hunt','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El equipo de Lord Hesketh; lujo y velocidad sin sponsors.'],
        [1975,'March','March 751','Vittorio Brambilla','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El "Gorila de Monza" ganando en Austria bajo el diluvio.'],
        [1976,'Brabham','Brabham BT45B','Carlos Reutemann','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El primer Brabham con motor Alfa Romeo y el último de Reutemann antes de irse a Ferrari.'],
        [1976,'McLaren','McLaren M23','James Hunt','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto del duelo Hunt-Lauda en la película "Rush".'],
        [1976,'Penske','Penske PC4','John Watson','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Única victoria de un auto 100% estadounidense en F1.'],
        [1976,'Tyrrell','Tyrrell P34','Jody Scheckter','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El icónico experimento de 6 ruedas; ganador en Suecia.'],
        [1977,'ATS','ATS PC4','Jean-Pierre Jarier','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El equipo alemán ATS utilizando chasis de Penske.'],
        [1977,'Ferrari','Ferrari 312 T2','Gilles Villeneuve','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El título de Niki Lauda tras su regreso milagroso.'],
        [1977,'Ferrari','Ferrari 312 T2','Niki Lauda','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El título de Niki Lauda tras su regreso milagroso.'],
        [1977,'McLaren','McLaren M23','Gilles Villeneuve','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El debut de Gilles Villeneuve en F1 (GP de Inglaterra).'],
        [1977,'Renault','Renault RS01','Jean-Pierre Jabouille','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La llegada del motor Turbo; "La tetera amarilla".'],
        [1977,'Wolf','Wolf WR1','Jody Scheckter','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Tres victorias en el año de debut como constructor.'],
        [1978,'Brabham','Brabham BT46B','Niki Lauda','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El "Fan Car" (auto ventilador); prohibido por su ventaja.'],
        [1978,'Lotus','Lotus 79','Mario Andretti','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El "Black Beauty"; perfeccionó el efecto suelo moderno.'],
        [1979,'Alfa Romeo','Alfa Romeo 177','Bruno Giacomelli','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El regreso de Alfa Romeo como constructor oficial.'],
        [1979,'Arrows','Arrows A1','Riccardo Patrese','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto de la disputa legal por el diseño con Shadow.'],
        [1979,'Ferrari','Ferrari 312 T3','Jody Scheckter','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El campeonato mundial de Jody Scheckter.'],
        [1979,'Ligier','Ligier JS11','Jacques Laffite','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Dominio francés con el efecto suelo y motores Ford.'],
        [1979,'Renault','Renault RS10','Jean-Pierre Jabouille','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primera victoria de un motor Turbo en un Gran Premio.'],
        [1979,'Shadow','Shadow DN9','Elio De Angelis','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El debut del talentoso Elio De Angelis.'],
        [1979,'Williams','Williams FW07','Clay Regazzoni','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La primera victoria de la historia para Williams.'],
        [1980,'Williams','Williams FW07B','Alan Jones','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto del primer título de Alan Jones con Williams.'],
        [1980,'Williams','Williams FW07B','Carlos Reutemann','IXO / Salvat','Racing Cars - Salvat','El Lole Reutemann peleando el título mundial 1980/81.'],
        [1981,'Brabham','Brabham BT49','Nelson Piquet','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El primer título mundial de Nelson Piquet.'],
        [1982,'Ferrari','Ferrari 126 C2','Mario Andretti','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La era turbo de Ferrari; potencia extrema y fragilidad.'],
        [1982,'Tyrrell','Tyrrell 011','Michele Alboreto','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La última victoria de un motor aspirado ante los Turbo.'],
        [1982,'Williams','Williams FW08','Keke Rosberg','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Keke Rosberg campeón con una sola victoria en el año.'],
        [1983,'Brabham','Brabham BT52B','Nelson Piquet','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El diseño de "flecha" de Murray; campeón con BMW Turbo.'],
        [1984,'Toleman','Toleman TG184','Ayrton Senna','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El debut de Ayrton Senna; podio épico en Mónaco.'],
        [1985,'Lotus','Lotus 97T','Ayrton Senna','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primera victoria de Senna (Estoril) con el JPS negro.'],
        [1985,'McLaren','McLaren MP4/2B','Alain Prost','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El primer título de Alain Prost; motor TAG-Porsche.'],
        [1986,'Benetton','Benetton B186','Gerhard Berger','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La potencia bruta del motor BMW (1300HP en clasificación).'],
        [1987,'Lotus','Lotus 99T','Ayrton Senna','IXO / Salvat','Racing Cars - Salvat','Suspensión activa y motor Honda (Amarillo Camel).'],
        [1987,'Williams','Williams FW11B','Nelson Piquet','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El título de Nelson Piquet contra su compañero Mansell.'],
        [1988,'McLaren','McLaren MP4/4','Ayrton Senna','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto más exitoso: 15 victorias en 16 carreras.'],
        [1990,'Benetton','Benetton B190','Nelson Piquet','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Las últimas victorias de Piquet (GP de Japón/Australia).'],
        [1991,'Jordan','Jordan 191','Michael Schumacher','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El debut de Michael Schumacher en Spa-Francorchamps.'],
        [1992,'Williams','Williams FW14B','Nigel Mansell','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El "Red 5" de Mansell; superioridad tecnológica total.'],
        [1993,'McLaren','McLaren MP4/8','Ayrton Senna','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Magia de Senna bajo la lluvia (Donington Park \'93).'],
        [1993,'Williams','Williams FW15C','Alain Prost','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El cuarto y último título mundial de Alain Prost.'],
        [1994,'Benetton','Benetton B194','Michael Schumacher','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primer título del Kaiser Schumacher; motor Ford V8.'],
        [1996,'Benetton','Benetton B196','Jean Alesi','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El equipo de los colores unidos post-Schumacher.'],
        [1996,'Ligier','Ligier JS43','Olivier Panis','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Sorpresiva victoria en Mónaco con solo 3 autos en meta.'],
        [1997,'Williams','Williams FW19','Jacques Villeneuve','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El hijo de Gilles Villeneuve ganando el mundial.'],
        [1999,'Ferrari','Ferrari F399','Mika Salo','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Michael Salo reemplazando al lesionado Schumacher.'],
        [1999,'Jordan','Jordan 199','Heinz-Harald Frentzen','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El mejor año de Jordan; 3ros en el mundial de equipos.'],
        [1999,'McLaren','McLaren MP4/14','Mika Häkkinen','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El bicampeonato del finlandés Mika Häkkinen.'],
        [1999,'Stewart','Stewart SF03','Johnny Herbert','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Única victoria de Sir Jackie Stewart como dueño de equipo.'],
        [2000,'BAR','BAR 002','Jacques Villeneuve','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La ambiciosa apuesta de British American Tobacco.'],
        [2001,'Ferrari','Ferrari F2001','Michael Schumacher','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Dominio absoluto de Ferrari en el nuevo milenio.'],
        [2002,'Ferrari','Ferrari F2002','Michael Schumacher','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto perfecto; casi invencible en manos de Schumi.'],
        [2003,'Jaguar','Jaguar R4','Mark Webber','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El elegante "British Racing Green" de Ford/Jaguar.'],
        [2004,'Ferrari','Ferrari F2004','Rubens Barrichello','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Récords de vuelta que duraron más de una década.'],
        [2004,'Renault','Renault R24','Jarno Trulli','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El azul de Fernando Alonso y su primer podio.'],
        [2004,'Renault','Renault R24','Fernando Alonso','IXO / Salvat','Racing Cars - Salvat','El azul de Fernando Alonso y su primer podio.'],
        [2004,'Sauber','Sauber C23','Felipe Massa','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Motor Ferrari en chasis suizo; el debut de Massa.'],
        [2004,'Williams','Williams FW26','Juan Pablo Montoya','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El innovador (y extraño) diseño de "morro de morsa".'],
        [2005,'Renault','Renault R25','Fernando Alonso','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto que terminó con el reinado de Michael Schumacher.'],
        [2006,'Honda','Honda RA106','Jenson Button','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primera victoria de Jenson Button (Hungría).'],
        [2007,'Ferrari','Ferrari F2007','Kimi Räikkönen','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El último título de pilotos de Ferrari hasta hoy.'],
        [2008,'BMW Sauber','BMW Sauber F1.08','Robert Kubica','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Única victoria de BMW como constructor (Kubica).'],
        [2008,'McLaren','McLaren MP4/23','Lewis Hamilton','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El título de Lewis Hamilton en la última curva de Brasil.'],
        [2008,'Toro Rosso','Toro Rosso STR3','Sebastian Vettel','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El milagro de Monza; primera victoria de Vettel.'],
        [2009,'Brawn','Brawn GP 001','Jenson Button','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El equipo que nació de las cenizas y ganó todo.'],
        [2010,'Ferrari','Ferrari F10','Felipe Massa','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El regreso de Fernando Alonso a Ferrari.'],
        [2010,'HRT','HRT F110','Bruno Senna','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El humilde equipo español con el sobrino de Senna.'],
        [2012,'Red Bull','Red Bull RB11','Daniel Ricciardo','BBurago','BBurago F1','El auto con el diseño "camuflaje" en pretemporada.'],
        [2012,'Lotus','Lotus E20','Kimi Räikkönen','IXO / Salvat','Fórmula 1 Car Collection - Salvat','"I know what I\'m doing": victoria de Kimi en Abu Dhabi.'],
        [2012,'Williams','Williams FW34','Pastor Maldonado','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Histórica victoria de Pastor Maldonado en España.'],
        [2013,'Ferrari','Ferrari F138','Fernando Alonso','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El último auto de Alonso ganando para Ferrari.'],
        [2013,'Red Bull','Red Bull RB9','Sebastian Vettel','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El tetracampeonato de Vettel; 9 victorias seguidas.'],
        [2014,'Mercedes Benz','Mercedes F1 W05','Lewis Hamilton','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El inicio de la era Híbrida y el dominio de Mercedes.'],
        [2014,'Williams','Williams FW36','Valtteri Bottas','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El renacimiento de Williams con motor Mercedes.'],
        [2015,'Ferrari','Ferrari SF15-T','Sebastian Vettel','BBurago','BBurago F1','Primera victoria de Vettel con Ferrari (GP Malasia).'],
        [2015,'Ferrari','Ferrari SF15-T','Sebastian Vettel','IXO / Salvat','Fórmula 1 Car Collection - Salvat','Primera victoria de Vettel vestido de rojo Ferrari.'],
        [2016,'Force India','Force India VJM09','Sergio Pérez','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El "Checo" Pérez logrando podios con Force India.'],
        [2016,'Mercedes Benz','Mercedes W07','Nico Rosberg','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El año en que Nico Rosberg batió a Hamilton.'],
        [2016,'Red Bull','Red Bull RB12','Max Verstappen','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El ganador más joven de la historia (Verstappen).'],
        [2017,'Ferrari','Ferrari SF70H','Sebastian Vettel','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto que devolvió la esperanza a los Tifosi.'],
        [2017,'Force India','Force India VJM10','Sergio Pérez','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El icónico diseño rosa (BWT) de Sergio Pérez.'],
        [2017,'Mercedes Benz','Mercedes W08','Lewis Hamilton','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto más rápido de la historia en clasificación.'],
        [2017,'Toro Rosso','Toro Rosso STR12','Carlos Sainz Jr.','IXO / Salvat','Fórmula 1 Car Collection - Salvat','El auto del ascenso de Carlos Sainz hacia Ferrari.'],
        [2018,'Ferrari','Ferrari SF71H','Sebastian Vettel','IXO / Salvat','Fórmula 1 Car Collection - Salvat','La lucha técnica cabeza a cabeza contra Mercedes.'],
        [2020,'Ferrari','Ferrari SF1000','Sebastian Vettel','BBurago','BBurago F1','Edición 1000 GPs de Ferrari; color rojo borravino clásico.'],
        [2020,'Mercedes Benz','Mercedes W11 EQ Performance','Lewis Hamilton','IXO / Salvat','Racing Cars - Salvat','El récord histórico de títulos de Lewis Hamilton.'],
        [2021,'Mercedes Benz','Mercedes AMG W12E','Lewis Hamilton','BBurago','BBurago F1','El auto del polémico final de Abu Dhabi 2021.'],
        [2021,'Aston Martin','Aston Martin AMR21','Sebastian Vettel','IXO / Salvat','Racing Cars - Salvat','El regreso del verde británico a la parrilla.'],
        [2021,'Ferrari','Ferrari SF21','Carlos Sainz Jr.','IXO / Salvat','Racing Cars - Salvat','El auto de la ajustada pelea contra McLaren en 2021.'],
        [2021,'McLaren','McLaren MCL35M','Lando Norris','IXO / Salvat','Racing Cars - Salvat','El McLaren que volvió al podio con motor Mercedes.'],
        [2022,'Ferrari','Ferrari F1-75','Carlos Sainz Jr.','BBurago','BBurago F1','El regreso del efecto suelo a Ferrari; ganador en Bahrein.'],
        [2022,'Ferrari','Ferrari F1-75','Charles Leclerc','BBurago','BBurago F1','El regreso del efecto suelo a Ferrari; ganador en Bahrein.'],
        [2022,'McLaren','McLaren MCL36','Lando Norris','BBurago','BBurago F1','El McLaren que volvió a ser competitivo en la zona media.'],
        [2022,'McLaren','McLaren MCL36','Daniel Ricciardo','BBurago','BBurago F1','El McLaren que volvió a ser competitivo en la zona media.'],
        [2022,'Mercedes Benz','Mercedes AMG W13E Performance','George Russell','BBurago','BBurago F1','El "Zero-pod" Mercedes; diseño radical sin pontones.'],
        [2022,'Alpine','Alpine A522','Esteban Ocon','IXO / Salvat','Racing Cars - Salvat','Inicio de la nueva reglamentación aerodinámica.'],
        [2022,'Ferrari','Ferrari F1-75','Charles Leclerc','IXO / Salvat','Racing Cars - Salvat','El auto que cortó la racha de sequía de Ferrari.'],
        [2022,'Red Bull','Red Bull RB18','Max Verstappen','IXO / Salvat','Racing Cars - Salvat','El inicio de la era de dominación de Max Verstappen.'],
        [2023,'Alfa Romeo','Alfa Romeo C43','Valtteri Bottas','BBurago','BBurago F1','El adiós de Alfa Romeo de la F1 moderna.'],
        [2023,'Alfa Romeo','Alfa Romeo C43','Zhou Guanyu','BBurago','BBurago F1','El adiós de Alfa Romeo de la F1 moderna.'],
        [2023,'Alpine','Alpine A523','Esteban Ocon','BBurago','BBurago F1','Primer auto de la nueva era Alpine (post-Renault).'],
        [2023,'Aston Martin','Aston Martin AMR23','Lance Stroll','BBurago','BBurago F1','El "cohete verde" que revivió la carrera de Alonso.'],
        [2023,'Ferrari','Ferrari SF23','Carlos Sainz Jr.','BBurago','BBurago F1','Ganador en Singapur; único auto no-Red Bull en ganar en 2023.'],
        [2023,'Ferrari','Ferrari SF23','Charles Leclerc','BBurago','BBurago F1','Ganador en Singapur; único auto no-Red Bull en ganar en 2023.'],
        [2023,'Ferrari','Ferrari SF23 (Las Vegas GP)','Charles Leclerc','BBurago','BBurago F1','Decoración especial blanca y roja para el GP de Las Vegas.'],
        [2023,'McLaren','McLaren MCL 60','Oscar Piastri','BBurago','BBurago F1','El auto del "Papaya Rule" y el ascenso de Piastri.'],
        [2023,'McLaren','McLaren MCL60 (Monaco GP)','Oscar Piastri','BBurago','BBurago F1','Decoración especial "Triple Corona" para Mónaco.'],
        [2023,'Mercedes Benz','Mercedes AMG W14E Performance','Lewis Hamilton','BBurago','BBurago F1','El regreso al color negro para ahorrar peso de pintura.'],
        [2023,'Red Bull','Red Bull RB19','Sergio Perez','BBurago','BBurago F1','El auto más dominante de la historia (21 victorias en 22 GPs).'],
        [2023,'Red Bull','Red Bull RB19','Max Verstappen','BBurago','BBurago F1','El auto más dominante de la historia (21 victorias en 22 GPs).'],
        [2023,'Aston Martin','Aston Martin AMR23','Fernando Alonso','IXO / Salvat','Racing Cars - Salvat','El espectacular renacimiento de Fernando Alonso.'],
        [2023,'Mercedes Benz','Mercedes AMG W14E Performance (Australian GP)','Lewis Hamilton','IXO / Salvat','Racing Cars - Salvat','Decoración especial para el GP de Australia.'],
        [2023,'Red Bull','Red Bull RB19','Sergio Perez','IXO / Salvat','Racing Cars - Salvat','El auto que rompió el récord de victorias en un año.'],
        [2024,'Alpine','Alpine A524','Pierre Gasly','BBurago','BBurago F1','Evolución aerodinámica con enfoque en el flujo de aire.'],
        [2024,'Alpine','Alpine A524','Esteban Ocon','BBurago','BBurago F1','Evolución aerodinámica con enfoque en el flujo de aire.'],
        [2024,'Ferrari','Ferrari SF24','Carlos Sainz Jr.','BBurago','BBurago F1','El auto con el que Carlos Sainz ganó en Australia 2024.'],
        [2024,'Ferrari','Ferrari SF24 (Miami GP)','Carlos Sainz Jr.','BBurago','BBurago F1','Edición especial con detalles en azul (Azzurro La Plata).'],
        [2024,'Ferrari','Ferrari SF24 (Miami GP)','Charles Leclerc','BBurago','BBurago F1','Edición especial con detalles en azul (Azzurro La Plata).'],
        [2024,'McLaren','McLaren MCL38 (Miami GP)','Lando Norris','BBurago','BBurago F1','Decoración especial para el primer GP de Miami.'],
        [2024,'McLaren','McLaren MCL38 (Monaco GP)','Oscar Piastri','BBurago','BBurago F1','Decoración "Triple Corona" / Senna para el GP de Mónaco.'],
        [2024,'McLaren','McLaren MCL38 (Monaco GP)','Lando Norris','BBurago','BBurago F1','Decoración "Triple Corona" / Senna para el GP de Mónaco.'],
        [2024,'Mercedes Benz','Mercedes AMG W15E Performance','George Russell','BBurago','BBurago F1','Evolución del concepto para volver a pelear podios.'],
        [2024,'Red Bull','Red Bull RB20 (Silverstone GP)','Max Verstappen','BBurago','BBurago F1','Decoración especial de los fans para el GP de Gran Bretaña.'],
        [2025,'Alpine','Alpine A525','Franco Colapinto','BBurago','BBurago F1','El regreso de Argentina a la F1: Franco Colapinto.'],
        [2025,'APX GP','APX (F1 movie)','Sonny Hayes (Brad Pitt)','BBurago','McDonald\'s F1 Movie','El auto de ficción de la película "F1" de Brad Pitt.'],
        [2025,'APX GP','McDonald\'s (F1 movie)','','BBurago','McDonald\'s F1 Movie','Edición especial promocional de la película de cine.'],
        [2025,'Ferrari','Ferrari SF25','Lewis Hamilton','BBurago','BBurago F1','El debut histórico de Lewis Hamilton en Ferrari.'],
        [2025,'Ferrari','Ferrari SF25 (Miami GP)','Lewis Hamilton','BBurago','BBurago F1','Versión de Hamilton con decoración especial para Miami.'],
        [2025,'McLaren','McLaren MCL39 (Australian GP)','Lando Norris','BBurago','BBurago F1','El auto que llevó a McLaren a liderar el campeonato 2025.'],
        [2025,'Mercedes Benz','Mercedes AMG W16','Kimi Antonelli','BBurago','BBurago F1','El debut de Kimi Antonelli reemplazando a Hamilton.'],
        [2025,'Red Bull','Red Bull RB21','Max Verstappen','BBurago','BBurago F1','El primer RB con la nueva reglamentación de unidades de potencia.'],
        [2025,'Red Bull','Red Bull RB21 (Japan GP)','Max Verstappen','BBurago','BBurago F1','Configuración de alta carga para el circuito de Suzuka.'],
    ];

    $stmt = $pdo->prepare("INSERT INTO cars (year,team,model,driver,maker,collection,note) VALUES (?,?,?,?,?,?,?)");
    foreach ($data as $row) {
        $stmt->execute($row);
    }
}

// ─── Query helpers ───────────────────────────────────────────────────────────

// Normaliza la categoría a un valor conocido ('f1' o 'fangio') — evita inyección
// cuando se arma SQL por interpolación en funciones de agregación más abajo.
function catFilter(string $category): string {
    return $category === 'fangio' ? 'fangio' : 'f1';
}

function getCars(array $filters = [], string $sortField = 'year', string $sortDir = 'asc', string $category = 'f1'): array {
    $db  = getDB();
    $sql = "SELECT * FROM cars WHERE category = ?";
    $params = [catFilter($category)];

    if (!empty($filters['q'])) {
        $q = '%' . $filters['q'] . '%';
        $sql .= " AND (driver LIKE ? OR team LIKE ? OR model LIKE ? OR note LIKE ?)";
        array_push($params, $q, $q, $q, $q);
    }
    if (!empty($filters['year'])) {
        $sql .= " AND year = ?";
        $params[] = $filters['year'];
    }
    if (!empty($filters['team'])) {
        $sql .= " AND team = ?";
        $params[] = $filters['team'];
    }
    if (!empty($filters['driver'])) {
        $sql .= " AND driver = ?";
        $params[] = $filters['driver'];
    }
    if (!empty($filters['maker'])) {
        $sql .= " AND maker = ?";
        $params[] = $filters['maker'];
    }
    if (!empty($filters['favorites'])) {
        $sql .= " AND favorite = 1";
    }

    // Whitelist para evitar injection
    $sf  = in_array($sortField, ['year','team']) ? $sortField : 'year';
    $sd  = $sortDir === 'desc' ? 'DESC' : 'ASC';
    // Siempre secondary sort por el otro campo
    $sec = ($sf === 'year') ? 'team ASC' : 'year ASC';
    $sql .= " ORDER BY $sf $sd, $sec";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getCarById(int $id): ?array {
    $stmt = getDB()->prepare("SELECT * FROM cars WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Genera el slug de un auto: "ferrari-f2004-schumacher-2004"
// Foto redonda del piloto: una sola por piloto, en img/pilotos/<nombre>.webp.
// Si no hay foto, muestra las iniciales.
function driverAvatar(string $driver): string {
    $slug = strtr(mb_strtolower($driver, 'UTF-8'), ['á'=>'a','ä'=>'a','é'=>'e','í'=>'i','ó'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
    $file = "img/pilotos/$slug.webp";
    if ($slug !== '' && is_file(__DIR__ . '/' . $file)) {
        return '<img class="driver-avatar" src="' . $file . '" alt="" loading="lazy">';
    }
    $parts = preg_split('/\s+/u', trim(preg_replace('/\bJr\.?$/u', '', $driver)));
    $ini   = mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '');
    return '<span class="driver-avatar driver-avatar-ini" aria-hidden="true">' . htmlspecialchars(mb_strtoupper($ini, 'UTF-8')) . '</span>';
}

function makeCarSlug(array $car): string {
    $raw = $car['year'] . '-' . $car['team'] . '-' . $car['model'] . '-' . $car['driver'] . '-' . $car['id'];
    $slug = mb_strtolower($raw, 'UTF-8');
    // Reemplazar caracteres con tilde
    $from = ['á','é','í','ó','ú','ü','ñ','Á','É','Í','Ó','Ú','Ü','Ñ'];
    $to   = ['a','e','i','o','u','u','n','a','e','i','o','u','u','n'];
    $slug = str_replace($from, $to, $slug);
    // Solo alfanuméricos y guiones
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    return trim($slug, '-');
}

// Busca un auto por slug — extrae el ID del final del slug para lookup directo,
// con fallback a comparación completa para compatibilidad con slugs viejos sin ID.
function getCarBySlug(string $slug): ?array {
    $db = getDB();
    // Extraer ID del final del slug (formato: ...-{id})
    if (preg_match('/-(\d+)$/', $slug, $m)) {
        $id  = (int)$m[1];
        $car = $db->query("SELECT * FROM cars WHERE id = $id")->fetch();
        if ($car && makeCarSlug($car) === $slug) {
            return $car;
        }
    }
    // Fallback: comparación completa (compatibilidad con slugs viejos sin ID)
    $cars = $db->query("SELECT * FROM cars ORDER BY id ASC")->fetchAll();
    foreach ($cars as $car) {
        if (makeCarSlug($car) === $slug) {
            return $car;
        }
    }
    // Enlaces compartidos antes de corregir un nombre: el texto ya no coincide,
    // pero el ID del final y el año del principio siguen identificando al auto.
    if (preg_match('/^(\d{4})-.*-(\d+)$/', $slug, $m)) {
        $car = getCarById((int)$m[2]);
        if ($car && ((int)$car['year'] === (int)$m[1]
            || substr(makeCarSlug($car), 4) === substr($slug, 4))) { // mismo auto con el año corregido
            return $car;
        }
    }
    return null;
}

// Devuelve el auto anterior y siguiente (por año, luego id) — dentro de la misma categoría
function getAdjacentCars(int $id): array {
    $db  = getDB();
    $cur = $db->query("SELECT category FROM cars WHERE id=$id")->fetch();
    $cat = catFilter($cur['category'] ?? 'f1');
    $stmt = $db->prepare("SELECT id, year, team, model, driver FROM cars WHERE category=? ORDER BY year ASC, id ASC");
    $stmt->execute([$cat]);
    $all  = $stmt->fetchAll();
    $ids  = array_column($all, null, 'id');
    $keys = array_keys($ids);
    $pos  = array_search($id, $keys);
    return [
        'prev' => ($pos !== false && $pos > 0)                ? $all[$pos - 1] : null,
        'next' => ($pos !== false && $pos < count($all) - 1)  ? $all[$pos + 1] : null,
    ];
}

function getTotalCars(string $category = 'f1'): int {
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM cars WHERE category = ?");
    $stmt->execute([catFilter($category)]);
    return (int) $stmt->fetchColumn();
}

function getDistinct(string $col, string $category = 'f1'): array {
    $col = preg_replace('/[^a-z_]/', '', $col);
    $stmt = getDB()->prepare("SELECT DISTINCT $col FROM cars WHERE $col != '' AND category = ? ORDER BY $col");
    $stmt->execute([catFilter($category)]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function getStats(string $category = 'f1'): array {
    $db  = getDB();
    $cat = catFilter($category); // whitelisted: 'f1' | 'fangio', seguro para interpolar
    return [
        'total'       => (int)$db->query("SELECT COUNT(*) FROM cars WHERE category='$cat'")->fetchColumn(),
        'favorites'   => (int)$db->query("SELECT COUNT(*) FROM cars WHERE favorite=1 AND category='$cat'")->fetchColumn(),
        'teams'       => (int)$db->query("SELECT COUNT(DISTINCT team) FROM cars WHERE category='$cat'")->fetchColumn(),
        'drivers'     => (int)$db->query("SELECT COUNT(DISTINCT driver) FROM cars WHERE driver != '' AND category='$cat'")->fetchColumn(),
        'years'       => (int)$db->query("SELECT COUNT(DISTINCT year) FROM cars WHERE category='$cat'")->fetchColumn(),
        'by_maker'    => $db->query("SELECT maker, COUNT(*) as cnt FROM cars WHERE category='$cat' GROUP BY maker ORDER BY cnt DESC")->fetchAll(),
        'by_team'     => $db->query("SELECT team, COUNT(*) as cnt FROM cars WHERE category='$cat' GROUP BY team ORDER BY cnt DESC LIMIT 10")->fetchAll(),
        'by_driver'   => $db->query("SELECT driver, COUNT(*) as cnt FROM cars WHERE driver != '' AND category='$cat' GROUP BY driver ORDER BY cnt DESC LIMIT 10")->fetchAll(),
        'by_decade'   => $db->query("SELECT (year/10)*10 as decade, COUNT(*) as cnt FROM cars WHERE category='$cat' GROUP BY decade ORDER BY decade")->fetchAll(),
        'by_collection'=> $db->query("SELECT collection, COUNT(*) as cnt FROM cars WHERE category='$cat' GROUP BY collection ORDER BY cnt DESC")->fetchAll(),
        'by_year'      => $db->query("SELECT year, COUNT(*) as cnt FROM cars WHERE category='$cat' GROUP BY year ORDER BY year")->fetchAll(),
    ];
}

// ─── Mutations ───────────────────────────────────────────────────────────────

function toggleFavorite(int $id): void {
    getDB()->prepare("UPDATE cars SET favorite = 1-favorite WHERE id=?")->execute([$id]);
}

function deleteCar(int $id): void {
    getDB()->prepare("DELETE FROM cars WHERE id=?")->execute([$id]);
}

function saveCar(array $data, ?int $id = null): void {
    $db = getDB();
    if ($id) {
        $sql = "UPDATE cars SET year=?,team=?,model=?,driver=?,maker=?,collection=?,note=?";
        $params = [$data['year'],$data['team'],$data['model'],$data['driver'],
                   $data['maker'],$data['collection'],$data['note']];
        if (array_key_exists('image_path', $data)) {
            $sql .= ", image_path=?";
            $params[] = $data['image_path'];
        }
        if (array_key_exists('performance', $data)) {
            $sql .= ", performance=?";
            $params[] = $data['performance'];
        }
        if (array_key_exists('is_champion', $data)) {
            $sql .= ", is_champion=?";
            $params[] = (int)$data['is_champion'];
        }
        if (array_key_exists('is_team_champion', $data)) {
            $sql .= ", is_team_champion=?";
            $params[] = (int)$data['is_team_champion'];
        }
        if (array_key_exists('category', $data)) {
            $sql .= ", category=?";
            $params[] = catFilter($data['category']);
        }
        $sql .= " WHERE id=?";
        $params[] = $id;
        $db->prepare($sql)->execute($params);
    } else {
        $db->prepare("INSERT INTO cars (year,team,model,driver,maker,collection,note,category) VALUES (?,?,?,?,?,?,?,?)")
           ->execute([$data['year'],$data['team'],$data['model'],$data['driver'],
                      $data['maker'],$data['collection'],$data['note'],
                      catFilter($data['category'] ?? 'f1')]);
    }
}

// Revisa que el archivo subido sea realmente una imagen y devuelve la
// extensión que le corresponde según su contenido, no según su nombre ni
// según el tipo que declara el navegador (los dos los elige quien sube).
// Devuelve null si no es una imagen de un formato aceptado.
function validatedImageExtension(string $tmp, int $size): ?string {
    if ($tmp === '' || $size <= 0 || $size > 8 * 1024 * 1024) return null;
    if (!is_uploaded_file($tmp))                              return null;

    $info = @getimagesize($tmp);
    if ($info === false || empty($info[2]))                   return null;

    $byType = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF  => 'gif',
    ];
    return $byType[$info[2]] ?? null;
}

// Arma un nombre de archivo libre. El formato car_<id>_<timestamp>[_<n>][_<tipo>]
// es el que espera repair.php para reconstruir los vínculos, así que se mantiene.
// El número avanza si el nombre ya está ocupado, que es lo que pasaba cuando
// dos subidas del mismo auto caían en el mismo segundo: la segunda foto
// sobrescribía a la primera.
function uniqueImageName(string $dir, int $carId, int $seq, string $ext, string $type = ''): string {
    $ts     = time();
    $suffix = $type !== '' ? '_' . $type : '';
    for ($n = $seq; $n < $seq + 500; $n++) {
        $stem = 'car_' . $carId . '_' . $ts . '_' . $n . $suffix;
        if (!file_exists($dir . $stem . '.' . $ext) && !file_exists($dir . $stem . '.webp')) {
            return $stem . '.' . $ext;
        }
    }
    return 'car_' . $carId . '_' . $ts . '_' . random_int(100000, 999999) . $suffix . '.' . $ext;
}

function handleImageUpload(int $carId): ?string {
    if (empty($_FILES['car_image']['tmp_name'])) return null;
    $file = $_FILES['car_image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;

    $ext = validatedImageExtension($file['tmp_name'], (int)$file['size']);
    if ($ext === null) return null;

    $dir = __DIR__ . '/data/images/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $name = uniqueImageName($dir, $carId, 0, $ext);
    if (move_uploaded_file($file['tmp_name'], $dir . $name)) {
        $name = convertUploadToWebp($dir, $name);
        return 'data/images/' . $name;
    }
    return null;
}

function deleteCarImage(int $id): void {
    $car = getCarById($id);
    if ($car && $car['image_path']) {
        $full = __DIR__ . '/' . $car['image_path'];
        if (file_exists($full)) unlink($full);
        getDB()->prepare("UPDATE cars SET image_path=NULL WHERE id=?")->execute([$id]);
    }
}

// ─── Multi-imagen ─────────────────────────────────────────────────────────────

function getCarImages(int $carId): array {
    $stmt = getDB()->prepare("SELECT * FROM car_images WHERE car_id=? ORDER BY " . PHOTO_ORDER);
    $stmt->execute([$carId]);
    return $stmt->fetchAll();
}

function getFirstImage(int $carId): ?string {
    $stmt = getDB()->prepare("SELECT path FROM car_images WHERE car_id=? ORDER BY " . PHOTO_ORDER . " LIMIT 1");
    $stmt->execute([$carId]);
    $row = $stmt->fetch();
    return $row ? $row['path'] : null;
}

// Lugar libre al final de las fotos de un tipo.
function nextPhotoOrder(int $carId, string $type): int {
    $stmt = getDB()->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM car_images WHERE car_id=? AND type=?");
    $stmt->execute([$carId, $type]);
    return (int)$stmt->fetchColumn();
}

// Guarda las fotos del formulario. Cada tipo llega en su propio campo:
// photos_auto[] y photos_mini[].
function handleMultiImageUpload(int $carId): void {
    $dir = __DIR__ . '/data/images/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    foreach (array_keys(PHOTO_TYPES) as $type) {
        $files = $_FILES['photos_' . $type] ?? null;
        if (!$files || !is_array($files['tmp_name'])) continue;

        foreach ($files['tmp_name'] as $i => $tmp) {
            if (!$tmp || $files['error'][$i] !== UPLOAD_ERR_OK) continue;
            $ext = validatedImageExtension($tmp, (int)$files['size'][$i]);
            if ($ext === null)                                  continue;
            $cnt = (int)getDB()->query("SELECT COUNT(*) FROM car_images WHERE car_id=$carId")->fetchColumn();
            if ($cnt >= MAX_CAR_PHOTOS) return;
            $name = uniqueImageName($dir, $carId, (int)$i, $ext, $type);
            if (move_uploaded_file($tmp, $dir . $name)) {
                $name = convertUploadToWebp($dir, $name);
                createThumb('data/images/' . $name);
                getDB()->prepare("INSERT INTO car_images (car_id, path, type, sort_order) VALUES (?,?,?,?)")
                    ->execute([$carId, 'data/images/' . $name, $type, nextPhotoOrder($carId, $type)]);
            }
        }
    }
    createMissingThumbs();
}

function deleteCarImageByIndex(int $carId, int $imageId): void {
    $stmt = getDB()->prepare("SELECT path FROM car_images WHERE id=? AND car_id=?");
    $stmt->execute([$imageId, $carId]);
    $row = $stmt->fetch();
    if ($row) {
        $full = __DIR__ . '/' . $row['path'];
        if (file_exists($full)) unlink($full);
        deleteThumb($row['path']);
        getDB()->prepare("DELETE FROM car_images WHERE id=? AND car_id=?")->execute([$imageId, $carId]);
        // Si también era la image_path vieja, limpiarla: si no, initDB la
        // volvería a vincular apuntando a un archivo que ya no existe.
        getDB()->prepare("UPDATE cars SET image_path=NULL WHERE id=? AND image_path=?")->execute([$carId, $row['path']]);
    }
}

function deleteAllCarImages(int $carId): void {
    $stmt = getDB()->prepare("SELECT path FROM car_images WHERE car_id=?");
    $stmt->execute([$carId]);
    foreach ($stmt->fetchAll() as $row) {
        $full = __DIR__ . '/' . $row['path'];
        if (file_exists($full)) unlink($full);
        deleteThumb($row['path']);
    }
    getDB()->prepare("DELETE FROM car_images WHERE car_id=?")->execute([$carId]);
}

// ─── Timeline ─────────────────────────────────────────────────────────────────

function getTimelineData(string $category = 'f1'): array {
    $cat  = catFilter($category);
    $stmt = getDB()->prepare("
        SELECT c.year, c.team, c.model, c.driver, c.id,
               " . COVER_SQL . " as thumb
        FROM cars c
        WHERE c.category = ?
        ORDER BY c.year ASC, c.team ASC
    ");
    $stmt->execute([$cat]);
    $rows   = $stmt->fetchAll();
    $byYear = [];
    foreach ($rows as $row) {
        $byYear[$row['year']][] = $row;
    }
    return $byYear;
}

// Deja la foto elegida como principal entre las de su mismo tipo.
function setCoverImage(int $carId, int $imageId): void {
    $db   = getDB();
    $stmt = $db->prepare("SELECT type FROM car_images WHERE id=? AND car_id=?");
    $stmt->execute([$imageId, $carId]);
    $type = $stmt->fetchColumn();
    if ($type === false) return;
    $db->prepare("UPDATE car_images SET sort_order = sort_order + 1 WHERE car_id=? AND type=?")->execute([$carId, $type]);
    $db->prepare("UPDATE car_images SET sort_order = 0 WHERE id=?")->execute([$imageId]);
}

// Cambia qué muestra una foto (auto real o miniatura). Queda última en su nuevo tipo.
function setImageType(int $carId, int $imageId, string $type): void {
    if (!isset(PHOTO_TYPES[$type])) return;
    getDB()->prepare("UPDATE car_images SET type=?, sort_order=? WHERE id=? AND car_id=? AND type != ?")
        ->execute([$type, nextPhotoOrder($carId, $type), $imageId, $carId, $type]);
}

// ─── Home page data ───────────────────────────────────────────────────────────

function getHomeData(string $category = 'f1'): array {
    $db  = getDB();
    $cat = catFilter($category); // whitelisted, seguro para interpolar

    // Stats
    // 'total' suma toda la colección (F1 + Museo Fangio); el resto de las
    // estadísticas se mantiene acotado a la categoría de la página (F1),
    // ya que Fangio tiene su propia sección con sus propias fotos.
    $totalAll = (int)$db->query("SELECT COUNT(*) FROM cars")->fetchColumn();
    $stats = [
        'total'  => $totalAll,
        'teams'  => (int)$db->query("SELECT COUNT(DISTINCT team) FROM cars WHERE category='$cat'")->fetchColumn(),
        'photos' => (int)$db->query("SELECT COUNT(*) FROM car_images ci JOIN cars c ON c.id=ci.car_id WHERE c.category='$cat'")->fetchColumn(),
        'years'  => $db->query("SELECT MIN(year) as mn, MAX(year) as mx FROM cars WHERE category='$cat'")->fetch(),
    ];

    // Hero: auto aleatorio que tenga imagen
    $hero = $db->query("
        SELECT c.id, c.year, c.team, c.model, c.driver, c.note,
               COUNT(ci.id) as img_count,
               " . COVER_SQL . " as thumb
        FROM cars c
        JOIN car_images ci ON ci.car_id = c.id
        WHERE c.category = '$cat'
        GROUP BY c.id
        ORDER BY RANDOM()
        LIMIT 1
    ")->fetch();

    // Mosaico: autos con foto variados por era — incluye driver para hover.
    // Traemos más de los que se muestran (12): el resto queda como "pool"
    // para que el home vaya rotando fotos del mosaico con el tiempo.
    $mosaic = $db->query("
        SELECT c.id, c.year, c.team, c.model, c.driver,
               " . COVER_SQL . " as thumb
        FROM cars c
        WHERE EXISTS (SELECT 1 FROM car_images ci WHERE ci.car_id = c.id) AND c.category = '$cat'
        ORDER BY RANDOM()
        LIMIT 36
    ")->fetchAll();

    // Últimos 3 autos agregados (mayor id con imagen)
    $recents = $db->query("
        SELECT c.id, c.year, c.team, c.model, c.driver, c.maker, c.note, c.created_at,
               " . COVER_SQL . " as thumb
        FROM cars c
        WHERE EXISTS (SELECT 1 FROM car_images ci WHERE ci.car_id = c.id) AND c.category = '$cat'
        ORDER BY c.id DESC
        LIMIT 3
    ")->fetchAll();

    $latest = $recents[0] ?? null;

    return compact('stats', 'hero', 'mosaic', 'latest', 'recents');
}

// ─── Miniaturas (autos con al menos una foto de tipo 'mini') ─────────────────

function getMiniaturas(array $filters = [], string $category = 'f1'): array {
    $db    = getDB();
    $photo = fn(string $type) => "(SELECT path FROM car_images WHERE car_id = c.id AND type = '$type'
                ORDER BY sort_order ASC, id ASC LIMIT 1)";
    $sql = "
        SELECT c.id, c.year, c.team, c.model, c.driver, c.maker, c.collection,
               {$photo('mini')} as scale_img,
               {$photo('auto')} as real_img
        FROM cars c
        WHERE EXISTS (SELECT 1 FROM car_images ci WHERE ci.car_id = c.id AND ci.type = 'mini')
          AND c.category = ?
    ";
    $params = [catFilter($category)];

    if (!empty($filters['year'])) {
        $sql .= " AND c.year = ?";
        $params[] = $filters['year'];
    }
    if (!empty($filters['team'])) {
        $sql .= " AND c.team = ?";
        $params[] = $filters['team'];
    }
    if (!empty($filters['collection'])) {
        $sql .= " AND c.collection = ?";
        $params[] = $filters['collection'];
    }

    $sf  = ($filters['sort'] ?? 'year') === 'team' ? 'team' : 'year';
    $sd  = ($filters['dir']  ?? 'asc')  === 'desc' ? 'DESC' : 'ASC';
    $sec = $sf === 'year' ? 'team ASC' : 'year ASC';
    $sql .= " ORDER BY c.$sf $sd, $sec";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// ── Settings (about, etc.) ────────────────────────
function getSetting(string $key, string $default = ''): string {
    try {
        $row = getDB()->prepare("SELECT value FROM settings WHERE key = ?");
        $row->execute([$key]);
        $r = $row->fetch();
        return $r ? $r['value'] : $default;
    } catch (Exception $e) { return $default; }
}

function saveSetting(string $key, string $value): void {
    getDB()->prepare("INSERT INTO settings (key, value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value")
           ->execute([$key, $value]);
}
