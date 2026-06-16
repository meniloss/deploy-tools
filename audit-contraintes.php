<?php
declare(strict_types=1);

/**
 * audit-contraintes.php — Audit rejouable des contraintes de version inter-packages shbyjm/*.
 *
 * LECTURE SEULE. Ne modifie aucun composer.json, ne lance aucun composer update, ne crée aucun tag.
 * Automatise l'audit manuel du 2026-06-04 (audit-contraintes-versions-shbyjm.md).
 *
 * Lancement (depuis n'importe quel cwd ; le script se localise via __DIR__) :
 *     php deploy-tools/audit-contraintes.php
 *
 * Options :
 *     --markdown[=chemin]  Écrit en plus le rapport markdown complet (défaut : ./audit-contraintes-genere.md)
 *     --www=CHEMIN         Racine de scan des consommateurs (défaut : dossier parent de hub-shbyjm)
 *     --no-color           Désactive la couleur ANSI
 *     --color              Force la couleur ANSI
 *     --help               Affiche l'aide
 *
 * Exit code : 0 si aucun écart rouge ; 1 dès qu'au moins un écart rouge (garde de release).
 *
 * Signaux purement MÉCANIQUES (aucune analyse sémantique du code source) :
 *   - dernière version publiée  = dernier tag git stable du repo fournisseur ;
 *   - contrainte déclarée       = require / require-dev / suggest des composer.json ;
 *   - version installée         = vendor/composer/installed.json + état des symlinks/path-repos.
 *
 * Classification CROISÉE contrainte ↔ installé : pour une arête disposant d'un état
 * installé (consommateur avec lock), un plancher de contrainte sous la dernière
 * publiée NE déclenche PLUS d'orange si le lock épingle DÉJÀ cette dernière — la prod
 * l'aura, quelle que soit la hauteur du plancher (ex. `^1.7.0` avec lock v1.7.1 = vert).
 * Croisement avec le TYPE de dépendance (C-large, 2026-06) : seul un `require`
 * gouverne l'install d'un site. Les signaux « ne garantit pas la dernière »
 * (plancher bas, sans plancher, installé en retard) ne sont donc retenus que pour
 * les `require` ; en `suggest` (doc) ou `require-dev` (CI du package seul) ils sont
 * ignorés. Le verrou sur majeure périmée reste ROUGE pour un `require`, mais se
 * déclasse en ORANGE informatif en suggest / require-dev.
 */

/* ------------------------------------------------------------------ *
 * Localisation
 * ------------------------------------------------------------------ */

$SCRIPT_DIR = __DIR__;                       // .../hub-shbyjm/deploy-tools
$HUB_ROOT   = dirname($SCRIPT_DIR);          // .../hub-shbyjm
$HUB_REAL   = realpath($HUB_ROOT) ?: $HUB_ROOT;

/* ------------------------------------------------------------------ *
 * CLI
 * ------------------------------------------------------------------ */

$opts = [
    'markdown'  => false,
    'markdown_path' => null,
    'www'       => dirname($HUB_REAL),
    'color'     => null,                      // null = auto
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help();
        exit(0);
    } elseif ($arg === '--markdown' || $arg === '--md') {
        $opts['markdown'] = true;
    } elseif (str_starts_with($arg, '--markdown=')) {
        $opts['markdown'] = true;
        $opts['markdown_path'] = substr($arg, strlen('--markdown='));
    } elseif (str_starts_with($arg, '--www=')) {
        $opts['www'] = substr($arg, strlen('--www='));
    } elseif ($arg === '--no-color') {
        $opts['color'] = false;
    } elseif ($arg === '--color') {
        $opts['color'] = true;
    } else {
        fwrite(STDERR, "Option inconnue : $arg\n");
        print_help();
        exit(2);
    }
}

if ($opts['color'] === null) {
    $opts['color'] = function_exists('stream_isatty') ? @stream_isatty(STDOUT) : false;
}
if ($opts['markdown'] && $opts['markdown_path'] === null) {
    $opts['markdown_path'] = getcwd() . DIRECTORY_SEPARATOR . 'audit-contraintes-genere.md';
}

function print_help(): void
{
    fwrite(STDOUT, <<<TXT
audit-contraintes.php — audit rejouable (lecture seule) des contraintes de version shbyjm/*.

Usage :
  php deploy-tools/audit-contraintes.php [options]

Options :
  --markdown[=chemin]  Écrit aussi le rapport markdown complet (défaut ./audit-contraintes-genere.md).
  --www=CHEMIN         Racine de scan des consommateurs (défaut : parent de hub-shbyjm).
  --no-color | --color Force/désactive la couleur ANSI (défaut : auto selon TTY).
  --help               Cette aide.

Exit code : 1 si au moins un écart rouge, 0 sinon.

TXT);
}

/* ================================================================== *
 *  Helpers : versions & contraintes
 * ================================================================== */

/** Normalise "v2.3.0" / "2.3" → [2,3,0]. Renvoie null si non numérique. */
function parse_version(?string $s): ?array
{
    if ($s === null) {
        return null;
    }
    $s = trim($s);
    $s = preg_replace('/^v/i', '', $s);
    // strip build/pre-release metadata for ordering purposes
    $s = preg_replace('/[-+].*$/', '', (string) $s);
    if (!preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', (string) $s, $m)) {
        return null;
    }
    return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
}

function ver_str(?array $v): string
{
    return $v === null ? '—' : sprintf('%d.%d.%d', $v[0], $v[1], $v[2]);
}

/** Compare deux versions [maj,min,patch]. */
function vcmp(array $a, array $b): int
{
    for ($i = 0; $i < 3; $i++) {
        if ($a[$i] !== $b[$i]) {
            return $a[$i] <=> $b[$i];
        }
    }
    return 0;
}

/**
 * Analyse une contrainte composer en faits mécaniques.
 * Retourne : raw, token, kind, floor (?array), maxMajor (?int), hasUpper (bool).
 *   kind ∈ caret|tilde|gte|gt|wildcard|dev|exact|range|unknown
 *   floor    = version plancher minimale autorisée (null = aucun plancher)
 *   maxMajor = majeure maximale résolvable (null = non borné au-dessus)
 */
function parse_constraint(string $raw): array
{
    $raw = trim($raw);
    // Les `suggest` portent une description après un tiret cadratin : "^2.4 — Active…".
    $token = $raw;
    if (preg_match('/^(.*?)\s+—\s+/u', $raw, $m)) {
        $token = trim($m[1]);
    }
    $token = trim($token);

    $out = ['raw' => $raw, 'token' => $token, 'kind' => 'unknown', 'floor' => null, 'maxMajor' => null, 'hasUpper' => false];

    if ($token === '' || $token === '*') {
        return ['kind' => 'wildcard'] + $out;
    }

    // Alternation a||b : plancher = min, maxMajor = max, hasUpper = tous bornés.
    if (str_contains($token, '||')) {
        $parts = array_map('trim', explode('||', $token));
        $floors = [];
        $maxMajors = [];
        $upper = true;
        foreach ($parts as $p) {
            $sub = parse_constraint($p);
            if ($sub['floor'] !== null) {
                $floors[] = $sub['floor'];
            }
            if ($sub['maxMajor'] !== null) {
                $maxMajors[] = $sub['maxMajor'];
            }
            $upper = $upper && $sub['hasUpper'];
        }
        usort($floors, 'vcmp');
        $out['floor'] = $floors[0] ?? null;
        $out['maxMajor'] = $maxMajors ? max($maxMajors) : null;
        $out['hasUpper'] = $upper;
        $out['kind'] = 'range';
        return $out;
    }

    // @dev / dev-xxx : drapeau de stabilité, aucun plancher de version.
    if ($token === '@dev' || str_starts_with($token, 'dev-') || preg_match('/@dev$/', $token)) {
        if (preg_match('/^\^?(\d+)\.(\d+)/', $token)) {
            // forme "1.2.*@dev" : on garde le plancher si présent (rare) — fallthrough caret/wildcard.
        } else {
            $out['kind'] = 'dev';
            return $out;
        }
    }

    // Caret ^a.b.c
    if (preg_match('/^\^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $token, $m)) {
        $maj = (int) $m[1];
        $min = (int) ($m[2] ?? 0);
        $pat = (int) ($m[3] ?? 0);
        $out['kind'] = 'caret';
        $out['floor'] = [$maj, $min, $pat];
        $out['hasUpper'] = true;
        $out['maxMajor'] = $maj; // ^0.x borne aussi : maxMajor reste 0
        return $out;
    }

    // Tilde ~a.b(.c)
    if (preg_match('/^~(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $token, $m)) {
        $maj = (int) $m[1];
        $min = (int) ($m[2] ?? 0);
        $pat = (int) ($m[3] ?? 0);
        $out['kind'] = 'tilde';
        $out['floor'] = [$maj, $min, $pat];
        $out['hasUpper'] = true;
        $out['maxMajor'] = $maj;
        return $out;
    }

    // Range ">=2.2 <3.0" ou ">=2.2,<3.0"
    if (preg_match('/>=\s*(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $token, $lo)) {
        $out['floor'] = [(int) $lo[1], (int) ($lo[2] ?? 0), (int) ($lo[3] ?? 0)];
        if (preg_match('/<\s*=?\s*(\d+)(?:\.(\d+))?/', $token, $hi)) {
            $hiMaj = (int) $hi[1];
            $hiMin = (int) ($hi[2] ?? 0);
            // <3.0 → majeure max résolvable = 2 ; <3.5 → 3.
            $out['maxMajor'] = ($hiMin === 0) ? $hiMaj - 1 : $hiMaj;
            $out['hasUpper'] = true;
            $out['kind'] = 'range';
        } else {
            $out['kind'] = 'gte';
            $out['hasUpper'] = false;
        }
        return $out;
    }
    if (preg_match('/^>\s*(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $token, $m)) {
        $out['kind'] = 'gt';
        $out['floor'] = [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
        $out['hasUpper'] = false;
        return $out;
    }

    // a.b.* / a.*
    if (preg_match('/^(\d+)(?:\.(\d+))?\.\*$/', $token, $m)) {
        $maj = (int) $m[1];
        $out['kind'] = 'range';
        $out['floor'] = [$maj, (int) ($m[2] ?? 0), 0];
        $out['maxMajor'] = $maj;
        $out['hasUpper'] = true;
        return $out;
    }

    // Exact a.b.c
    if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $token, $m)) {
        $maj = (int) $m[1];
        $out['kind'] = 'exact';
        $out['floor'] = [$maj, (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
        $out['maxMajor'] = $maj;
        $out['hasUpper'] = true;
        return $out;
    }

    return $out; // unknown
}

/* ================================================================== *
 *  Helpers : git, json, fs
 * ================================================================== */

/** Dernier tag stable d'un repo git. Renvoie ['raw'=>'v2.3.0','ver'=>[2,3,0]] ou null. */
function latest_tag(string $repoDir): ?array
{
    if (!is_dir($repoDir . DIRECTORY_SEPARATOR . '.git')) {
        return null;
    }
    $cmd = 'git -C ' . escapeshellarg($repoDir) . ' tag 2>&1';
    $out = @shell_exec($cmd);
    if (!is_string($out) || $out === '') {
        return null;
    }
    $best = null;
    foreach (preg_split('/\r?\n/', $out) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        // Tags stables uniquement (pas de pré-release vX.Y.Z-beta).
        if (!preg_match('/^v?\d+\.\d+(\.\d+)?$/', $line)) {
            continue;
        }
        $v = parse_version($line);
        if ($v === null) {
            continue;
        }
        if ($best === null || vcmp($v, $best['ver']) > 0) {
            $best = ['raw' => $line, 'ver' => $v];
        }
    }
    return $best;
}

function read_json(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** installed.json → map nom => entrée (gère format tableau et {"packages":[...]}). */
function installed_map(string $projectDir): array
{
    $path = $projectDir . DIRECTORY_SEPARATOR . 'vendor'
          . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
    $data = read_json($path);
    if ($data === null) {
        return [];
    }
    $packages = array_key_exists('packages', $data) ? $data['packages'] : $data;
    $map = [];
    foreach ((array) $packages as $p) {
        if (isset($p['name'])) {
            $map[$p['name']] = $p;
        }
    }
    return $map;
}

function disp_path(string $p): string
{
    return str_replace('\\', '/', $p);
}

/* ================================================================== *
 *  1. Découverte des packages du hub (fournisseurs)
 * ================================================================== */

$packages = [];           // name => ['dir','base','composer','tag'=>?,'tagRaw'=>string]
$hubBaseByName = [];      // name => basename dir

foreach (scandir($HUB_ROOT) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    $dir = $HUB_ROOT . DIRECTORY_SEPARATOR . $entry;
    if (!is_dir($dir)) {
        continue;
    }
    $composer = read_json($dir . DIRECTORY_SEPARATOR . 'composer.json');
    if ($composer === null || !isset($composer['name'])) {
        continue;
    }
    $name = $composer['name'];
    $tag = latest_tag($dir);
    $packages[$name] = [
        'dir'      => $dir,
        'base'     => $entry,
        'composer' => $composer,
        'tag'      => $tag ? $tag['ver'] : null,
        'tagRaw'   => $tag ? $tag['raw'] : '—',
    ];
    $hubBaseByName[$name] = $entry;
}

$internalNames = array_keys($packages);

/** Une dépendance est-elle interne à l'écosystème ? */
$is_internal = function (string $depName) use ($packages): bool {
    return isset($packages[$depName]) || str_starts_with($depName, 'shbyjm/');
};

/* ================================================================== *
 *  2. Découverte AUTO des consommateurs (scan du parent, hors hub/vendor)
 * ================================================================== */

function find_composer_files(string $root, string $hubReal): array
{
    $prune = ['vendor', 'node_modules', '.git', '.idea', 'var', 'cache', 'tmp', 'bin'];
    $results = [];
    $stack = [[$root, 0]];
    while ($stack) {
        [$dir, $depth] = array_pop($stack);
        if ($depth > 8) {
            continue;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            continue;
        }
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $e;
            if (is_dir($full)) {
                if (in_array(strtolower($e), $prune, true)) {
                    continue;
                }
                $real = realpath($full);
                if ($real !== false && $real === $hubReal) {
                    continue; // ne pas redescendre dans le monorepo de packages
                }
                $stack[] = [$full, $depth + 1];
            } elseif ($e === 'composer.json') {
                $results[] = $full;
            }
        }
    }
    sort($results);
    return $results;
}

$consumers = []; // name => ['dir','file','composer','label']
foreach (find_composer_files($opts['www'], $HUB_REAL) as $file) {
    $composer = read_json($file);
    if ($composer === null) {
        continue;
    }
    $hasInternal = false;
    foreach (['require', 'require-dev', 'suggest'] as $section) {
        foreach ((array) ($composer[$section] ?? []) as $depName => $_) {
            if ($is_internal($depName)) {
                $hasInternal = true;
                break 2;
            }
        }
    }
    if (!$hasInternal) {
        continue;
    }
    $dir = dirname($file);
    // Libellé : nom composer si présent, sinon chemin relatif à la racine scannée.
    $rel = ltrim(str_replace(disp_path($opts['www']), '', disp_path($dir)), '/');
    $label = $composer['name'] ?? ($rel !== '' ? $rel : disp_path($dir));
    $consumers[disp_path($file)] = [
        'dir'      => $dir,
        'file'     => $file,
        'composer' => $composer,
        'label'    => $label,
    ];
}

/* ================================================================== *
 *  3. Construction des arêtes de dépendance + classification
 * ================================================================== */

/**
 * Résout l'état d'installation d'une dépendance dans un projet.
 * Renvoie : ['signal','versionRaw','version','note'].
 *   signal ∈ ok | symlink | broken-symlink | broken-path | absent
 */
function resolve_install(string $projectDir, string $depName, array $installed): array
{
    $vendorPath = $projectDir . DIRECTORY_SEPARATOR . 'vendor'
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $depName);

    $signal = 'absent';
    $note = '';

    // Symlink ?
    if (is_link($vendorPath)) {
        $target = @readlink($vendorPath);
        $resolved = @realpath($vendorPath);
        if ($resolved === false || !is_dir($resolved)) {
            return [
                'signal'     => 'broken-symlink',
                'versionRaw' => '⨯ symlink cassé',
                'version'    => null,
                'note'       => 'symlink → ' . disp_path((string) $target) . ' (cible absente)',
            ];
        }
        $signal = 'symlink';
        $note = 'symlink → ' . disp_path((string) $target);
    }

    $entry = $installed[$depName] ?? null;
    if ($entry !== null) {
        $verRaw = $entry['version'] ?? '?';
        $ver = parse_version(is_string($verRaw) ? $verRaw : null);

        // install-path / path-repo : vérifier que la cible existe réellement.
        $installPath = $entry['install-path'] ?? null;
        if (is_string($installPath)) {
            $composerDir = $projectDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer';
            $abs = $installPath;
            if (!preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $installPath)) {
                $abs = $composerDir . DIRECTORY_SEPARATOR . $installPath;
            }
            if ($signal !== 'symlink' && @realpath($abs) === false) {
                return [
                    'signal'     => 'broken-path',
                    'versionRaw' => '⨯ path absent',
                    'version'    => null,
                    'note'       => 'install-path → ' . disp_path($installPath) . ' (absent)',
                ];
            }
        }

        $label = $verRaw;
        if ($signal === 'symlink') {
            $label .= ' (symlink)';
        }
        return ['signal' => $signal === 'symlink' ? 'symlink' : 'ok', 'versionRaw' => $label, 'version' => $ver, 'note' => $note];
    }

    if ($signal === 'symlink') {
        return ['signal' => 'symlink', 'versionRaw' => 'dev (symlink)', 'version' => null, 'note' => $note];
    }
    if (is_dir($vendorPath)) {
        return ['signal' => 'ok', 'versionRaw' => 'présent (version inconnue)', 'version' => null, 'note' => ''];
    }
    return ['signal' => 'absent', 'versionRaw' => '—', 'version' => null, 'note' => ''];
}

/** Repositories de type path cassés (cible absente) déclarés par un projet. */
function broken_path_repos(string $projectDir, array $composer): array
{
    $broken = [];
    foreach ((array) ($composer['repositories'] ?? []) as $repo) {
        if (!is_array($repo) || ($repo['type'] ?? '') !== 'path') {
            continue;
        }
        $url = $repo['url'] ?? '';
        if (!is_string($url) || $url === '') {
            continue;
        }
        $abs = preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $url) ? $url : $projectDir . DIRECTORY_SEPARATOR . $url;
        // Les path-repos peuvent contenir un glob (*). On teste le préfixe sans glob.
        $probe = preg_replace('#[\\\\/]\*.*$#', '', $abs);
        if (@realpath($probe) === false) {
            $broken[] = $url;
        }
    }
    return $broken;
}

/**
 * Classe une arête. Renvoie ['sev'=>red|orange|green,'reasons'=>[...]].
 */
function classify_edge(array $e): array
{
    $red = [];
    $orange = [];

    $L = $e['providerVer'];        // ?array dernière publiée
    $I = $e['installedVer'];       // ?array installée
    $c = $e['parsed'];             // contrainte analysée
    $isConsumer = $e['ctx'] === 'consumer';
    $provRaw = $e['providerRaw'];

    // C-large : seul un `require` contraint réellement l'install d'un site. En
    // `suggest` (doc) ou `require-dev` (CI du package seul), une contrainte ne
    // gouverne aucun install consommateur → ni rouge bloquant, ni orange « ne
    // garantit pas la dernière ». Ces signaux ne sont retenus que si $constrains.
    $constrains = ($e['section'] === 'require');

    // — ROUGE : symlink / path-repo cassé
    if ($e['signal'] === 'broken-symlink') {
        $red[] = 'symlink vendor cassé sur une dépendance shbyjm (cible absente)';
    }
    if ($e['signal'] === 'broken-path') {
        $red[] = 'install-path absent : dépendance shbyjm non résolvable';
    }

    // — ROUGE (require) / ORANGE (suggest|require-dev) : contrainte verrouillée
    //   sur une majeure périmée. Seul un `require` interdit réellement l'install
    //   de la majeure courante chez le consommateur → bloquant. En suggest /
    //   require-dev, c'est un signal informatif, pas un blocage d'install.
    if ($L !== null && $c['hasUpper'] && $c['maxMajor'] !== null && $c['maxMajor'] < $L[0]) {
        $msg = sprintf(
            "contrainte plafonnée en majeure %d ; dernière publiée %s (n'autorise aucune %d.x)",
            $c['maxMajor'],
            $provRaw,
            $L[0]
        );
        if ($constrains) {
            $red[] = $msg;
        } else {
            $orange[] = $msg . ' — `' . $e['section'] . '` ne contraint aucun install (non bloquant)';
        }
    }

    // — ORANGE : @dev / borne basse seule / wildcard dans un projet CONSOMMATEUR
    $consumerFlag = false;
    if ($isConsumer) {
        if ($c['kind'] === 'dev') {
            $orange[] = '`@dev` : aucun plancher de version dans un projet consommateur';
            $consumerFlag = true;
        } elseif (($c['kind'] === 'gte' || $c['kind'] === 'gt') && !$c['hasUpper']) {
            $orange[] = 'borne basse seule (`' . $e['constraintToken'] . '` sans borne haute) : peut tirer une future majeure cassante';
            $consumerFlag = true;
        } elseif ($c['kind'] === 'wildcard') {
            $orange[] = 'wildcard `*` sans borne dans un projet consommateur';
            $consumerFlag = true;
        }
    }

    // — ORANGE : plancher qui ne garantit pas la dernière version publiée.
    //   Croisé avec l'installé : si un état installé existe (lock / installed.json)
    //   et épingle DÉJÀ la dernière publiée, la prod a la dernière → pas d'orange,
    //   quelle que soit la hauteur du plancher de contrainte. Le signal ne subsiste
    //   que si l'installé est EN RETARD (< dernière), ou s'il n'y a aucun état
    //   installé connu (arête sans lock : suggest / require-dev entre packages,
    //   traitée comme avant).
    $installedIsLatest = ($L !== null && $I !== null && vcmp($I, $L) === 0);
    if ($L !== null && !$installedIsLatest) {
        if ($c['floor'] === null && $c['kind'] !== 'exact') {
            if (!$consumerFlag && $constrains) {
                $orange[] = 'aucun plancher de version : ne garantit pas la dernière publiée (' . $provRaw . ')';
            }
        } elseif ($c['floor'] !== null) {
            $cmp = vcmp($c['floor'], $L);
            if ($cmp < 0 && $constrains) {
                $orange[] = 'plancher ' . ver_str($c['floor']) . ' < dernière publiée ' . $provRaw . " (n'impose pas la dernière)";
            } elseif ($cmp > 0) {
                $orange[] = 'plancher ' . ver_str($c['floor']) . ' > dernière publiée ' . $provRaw . ' (exige une version non encore publiée)';
            }
        }
    }

    // — ORANGE : décalage contrainte ↔ installé (installé en retard). Pertinent
    //   uniquement pour un `require` ; en suggest/require-dev l'état installé local
    //   ne reflète aucun engagement d'install côté site.
    if ($L !== null && $I !== null && vcmp($I, $L) < 0 && $constrains) {
        $orange[] = 'installé ' . $e['installedRaw'] . ' en retard sur la dernière publiée ' . $provRaw;
    }
    if ($I !== null && $c['floor'] !== null && vcmp($I, $c['floor']) < 0 && $constrains) {
        $orange[] = 'installé ' . $e['installedRaw'] . ' sous le plancher de la contrainte ' . $e['constraintToken'];
    }

    if ($red) {
        return ['sev' => 'red', 'reasons' => array_values(array_unique(array_merge($red, $orange)))];
    }
    if ($orange) {
        return ['sev' => 'orange', 'reasons' => array_values(array_unique($orange))];
    }
    return ['sev' => 'green', 'reasons' => []];
}

/**
 * Construit toutes les arêtes pour un dépendant donné.
 */
function build_edges(string $dependantLabel, string $ctx, string $projectDir, array $composer, array $packages, callable $is_internal): array
{
    $installed = installed_map($projectDir);
    $edges = [];
    foreach (['require', 'require-dev', 'suggest'] as $section) {
        foreach ((array) ($composer[$section] ?? []) as $depName => $constraintRaw) {
            if (!is_string($constraintRaw) || !$is_internal($depName)) {
                continue;
            }
            $parsed = parse_constraint($constraintRaw);

            $prov = $packages[$depName] ?? null;
            $providerVer = $prov ? $prov['tag'] : null;
            $providerRaw = $prov ? $prov['tagRaw'] : '? (hors hub)';

            $inst = resolve_install($projectDir, $depName, $installed);

            $edge = [
                'dependant'       => $dependantLabel,
                'ctx'             => $ctx,
                'dep'             => $depName,
                'section'         => $section,
                'constraintRaw'   => $constraintRaw,
                'constraintToken' => $parsed['token'],
                'parsed'          => $parsed,
                'providerVer'     => $providerVer,
                'providerRaw'     => $providerRaw,
                'providerKnown'   => $prov !== null,
                'installedVer'    => $inst['version'],
                'installedRaw'    => $inst['versionRaw'],
                'signal'          => $inst['signal'],
                'installNote'     => $inst['note'],
            ];
            $class = classify_edge($edge);
            $edge['sev'] = $class['sev'];
            $edge['reasons'] = $class['reasons'];
            $edges[] = $edge;
        }
    }
    return $edges;
}

$edgesPackages = [];
foreach ($packages as $name => $info) {
    $edgesPackages = array_merge(
        $edgesPackages,
        build_edges($name, 'package', $info['dir'], $info['composer'], $packages, $is_internal)
    );
}

$edgesConsumers = [];
$brokenRepoFindings = [];
foreach ($consumers as $info) {
    $edgesConsumers = array_merge(
        $edgesConsumers,
        build_edges($info['label'], 'consumer', $info['dir'], $info['composer'], $packages, $is_internal)
    );
    foreach (broken_path_repos($info['dir'], $info['composer']) as $url) {
        $brokenRepoFindings[] = ['who' => $info['label'], 'url' => $url];
    }
}
// path-repos cassés côté packages (ex. symlink dev local)
foreach ($packages as $name => $info) {
    foreach (broken_path_repos($info['dir'], $info['composer']) as $url) {
        $brokenRepoFindings[] = ['who' => $name, 'url' => $url];
    }
}

$allEdges = array_merge($edgesPackages, $edgesConsumers);

/* ================================================================== *
 *  4. Rendu console
 * ================================================================== */

$C = $opts['color'];
$ansi = fn(string $s, string $code): string => $C ? "\033[{$code}m{$s}\033[0m" : $s;
$bold = fn(string $s): string => $C ? "\033[1m{$s}\033[0m" : $s;

$sevTag = function (string $sev) use ($ansi): string {
    return match ($sev) {
        'red'    => $ansi('[ROUGE] ', '1;31'),
        'orange' => $ansi('[ORANGE]', '1;33'),
        default  => $ansi('[VERT]  ', '1;32'),
    };
};
$sevEmoji = fn(string $sev): string => match ($sev) {
    'red' => '🔴', 'orange' => '🟠', default => '🟢',
};

/** Largeur d'affichage (accents = 1). */
function dwidth(string $s): int
{
    return function_exists('mb_strwidth') ? mb_strwidth($s, 'UTF-8') : strlen($s);
}

function render_table(array $headers, array $rows): string
{
    $cols = count($headers);
    $w = array_map('dwidth', $headers);
    foreach ($rows as $r) {
        for ($i = 0; $i < $cols; $i++) {
            $w[$i] = max($w[$i], dwidth((string) ($r[$i] ?? '')));
        }
    }
    $pad = function (string $s, int $width): string {
        return $s . str_repeat(' ', max(0, $width - dwidth($s)));
    };
    $line = function (array $cells) use ($pad, $w, $cols): string {
        $out = [];
        for ($i = 0; $i < $cols; $i++) {
            $out[] = $pad((string) ($cells[$i] ?? ''), $w[$i]);
        }
        return '  ' . implode('  ', $out);
    };
    $sep = '  ' . implode('  ', array_map(fn($x) => str_repeat('-', $x), $w));
    $buf = $line($headers) . "\n" . $sep . "\n";
    foreach ($rows as $r) {
        $buf .= $line($r) . "\n";
    }
    return $buf;
}

$out = '';
$h1 = fn(string $s): string => "\n" . $bold($ansi($s, '4')) . "\n";

$out .= $bold("══ Audit contraintes de version inter-packages shbyjm/* ══") . "\n";
$out .= 'Lecture seule · ' . date('Y-m-d H:i') . "\n";
$out .= 'Hub    : ' . disp_path($HUB_REAL) . "\n";
$out .= 'Parent : ' . disp_path($opts['www']) . "\n";

/* — 0. Périmètre — */
$out .= $h1('0. Périmètre trouvé');
$pkgRows = [];
foreach ($packages as $name => $info) {
    $pkgRows[] = [$name, $info['base'], $info['tagRaw']];
}
$out .= "Packages (fournisseurs) :\n";
$out .= render_table(['Package', 'Dossier', 'Dernier tag'], $pkgRows);
$out .= "\nConsommateurs auto-découverts (référencent shbyjm/*, hors hub & vendor) :\n";
if ($consumers) {
    foreach ($consumers as $info) {
        $out .= '  - ' . $info['label'] . '  [' . disp_path($info['dir']) . "]\n";
    }
} else {
    $out .= "  (aucun)\n";
}

/* — 1. Dernières versions publiées — */
$out .= $h1('1. Dernière version publiée (dernier tag git) par package');
$tagRows = [];
foreach ($packages as $name => $info) {
    $tagRows[] = [$name, $info['tagRaw']];
}
$out .= render_table(['Package', 'Dernier tag publié'], $tagRows);

/* — 2. Tableau par arête — */
$edgeRow = function (array $e) use ($sevTag): array {
    return [
        $sevTag($e['sev']),
        $e['dependant'],
        $e['dep'],
        $e['section'],
        $e['constraintToken'],
        $e['providerRaw'],
        $e['installedRaw'],
    ];
};
$head = ['Écart', 'Dépendant', 'Dépendance', 'Section', 'Contrainte', 'Dern. tag', 'Installé'];

$out .= $h1('2a. Arêtes package → package');
$out .= count($edgesPackages)
    ? render_table($head, array_map($edgeRow, $edgesPackages))
    : "  (aucune)\n";

$out .= $h1('2b. Arêtes consommateur → package');
$out .= count($edgesConsumers)
    ? render_table($head, array_map($edgeRow, $edgesConsumers))
    : "  (aucune)\n";

/* — 3. Écarts par criticité — */
$reds = array_filter($allEdges, fn($e) => $e['sev'] === 'red');
$oranges = array_filter($allEdges, fn($e) => $e['sev'] === 'orange');
$greens = array_filter($allEdges, fn($e) => $e['sev'] === 'green');

$out .= $h1('3. Écarts classés par criticité');

$out .= "\n" . $ansi($bold('🔴 ROUGE — bloquant'), '1;31') . "\n";
if ($reds || $brokenRepoFindings) {
    foreach ($reds as $e) {
        $out .= '  • ' . $e['dependant'] . ' → ' . $e['dep'] . ' (' . $e['section'] . ', `' . $e['constraintToken'] . "`)\n";
        foreach ($e['reasons'] as $r) {
            $out .= '      ↳ ' . $r . "\n";
        }
    }
    foreach ($brokenRepoFindings as $f) {
        $out .= '  • ' . $f['who'] . ' : path-repo cassé → ' . disp_path($f['url']) . " (cible absente)\n";
    }
} else {
    $out .= "  (aucun)\n";
}

$out .= "\n" . $ansi($bold('🟠 ORANGE — risque latent'), '1;33') . "\n";
if ($oranges) {
    foreach ($oranges as $e) {
        $out .= '  • ' . $e['dependant'] . ' → ' . $e['dep'] . ' (' . $e['section'] . ', `' . $e['constraintToken'] . "`)\n";
        foreach ($e['reasons'] as $r) {
            $out .= '      ↳ ' . $r . "\n";
        }
    }
} else {
    $out .= "  (aucun)\n";
}

$out .= "\n" . $ansi($bold('🟢 VERT — cohérent'), '1;32') . ' : ' . count($greens) . " arête(s)\n";
foreach ($greens as $e) {
    $out .= '  • ' . $e['dependant'] . ' → ' . $e['dep'] . ' (' . $e['section'] . ', `' . $e['constraintToken'] . '`)' . "\n";
}

/* — 4. Verdict — */
$nRed = count($reds) + count($brokenRepoFindings);
$nOrange = count($oranges);
$nGreen = count($greens);

$out .= $h1('4. Verdict global');
$out .= sprintf("  🔴 %d   🟠 %d   🟢 %d   (sur %d arêtes)\n", $nRed, $nOrange, $nGreen, count($allEdges));
if ($nRed > 0) {
    $out .= '  ' . $ansi($bold('VERDICT : ÉCHEC — au moins un écart rouge bloque la release.'), '1;31') . "\n";
} elseif ($nOrange > 0) {
    $out .= '  ' . $ansi($bold('VERDICT : OK avec réserves — aucun rouge, ' . $nOrange . ' point(s) orange à surveiller.'), '1;33') . "\n";
} else {
    $out .= '  ' . $ansi($bold('VERDICT : OK — écosystème cohérent.'), '1;32') . "\n";
}

fwrite(STDOUT, $out . "\n");

/* ================================================================== *
 *  5. Rapport markdown optionnel
 * ================================================================== */

if ($opts['markdown']) {
    $md = build_markdown(
        $HUB_REAL,
        $opts['www'],
        $packages,
        $consumers,
        $edgesPackages,
        $edgesConsumers,
        $brokenRepoFindings,
        $nRed,
        $nOrange,
        $nGreen
    );
    if (@file_put_contents($opts['markdown_path'], $md) !== false) {
        fwrite(STDOUT, 'Rapport markdown écrit : ' . disp_path($opts['markdown_path']) . "\n");
    } else {
        fwrite(STDERR, 'ÉCHEC écriture markdown : ' . disp_path((string) $opts['markdown_path']) . "\n");
    }
}

/* ------------------------------------------------------------------ *
 * Exit code : garde de release
 * ------------------------------------------------------------------ */
exit($nRed > 0 ? 1 : 0);

/* ================================================================== *
 *  Markdown builder
 * ================================================================== */

function md_table(array $headers, array $rows): string
{
    $esc = fn(string $s): string => str_replace('|', '\|', $s);
    $buf = '| ' . implode(' | ', array_map($esc, $headers)) . " |\n";
    $buf .= '|' . str_repeat('---|', count($headers)) . "\n";
    foreach ($rows as $r) {
        $cells = array_map(fn($c) => $esc((string) $c), $r);
        $buf .= '| ' . implode(' | ', $cells) . " |\n";
    }
    return $buf;
}

function build_markdown(
    string $hubReal,
    string $www,
    array $packages,
    array $consumers,
    array $edgesPackages,
    array $edgesConsumers,
    array $brokenRepoFindings,
    int $nRed,
    int $nOrange,
    int $nGreen
): string {
    $emoji = fn(string $sev): string => match ($sev) {
        'red' => '🔴', 'orange' => '🟠', default => '🟢',
    };
    $allEdges = array_merge($edgesPackages, $edgesConsumers);

    $md = "# Audit — contraintes de version inter-packages shbyjm/*\n\n";
    $md .= "> Lecture seule. Rapport généré automatiquement le " . date('Y-m-d H:i') . " par `deploy-tools/audit-contraintes.php`.\n";
    $md .= "> Aucune correction appliquée. Signaux purement mécaniques (tags git, contraintes composer, installed.json).\n\n";
    $md .= "- Hub : `" . disp_path($hubReal) . "`\n";
    $md .= "- Parent scanné : `" . disp_path($www) . "`\n\n";
    $md .= "---\n\n";

    /* 0 */
    $md .= "## 0. Périmètre trouvé\n\n";
    $md .= "**Packages (fournisseurs) :**\n\n";
    $rows = [];
    foreach ($packages as $name => $info) {
        $rows[] = [$name, $info['base'], $info['tagRaw']];
    }
    $md .= md_table(['Package', 'Dossier', 'Dernier tag'], $rows) . "\n";
    $md .= "**Consommateurs auto-découverts :**\n\n";
    if ($consumers) {
        foreach ($consumers as $info) {
            $md .= "- `" . $info['label'] . "` — `" . disp_path($info['dir']) . "`\n";
        }
    } else {
        $md .= "- (aucun)\n";
    }
    $md .= "\n---\n\n";

    /* 1 */
    $md .= "## 1. Dernière version publiée (tag git) par package\n\n";
    $rows = [];
    foreach ($packages as $name => $info) {
        $rows[] = [$name, $info['tagRaw']];
    }
    $md .= md_table(['Package', 'Dernier tag publié'], $rows) . "\n---\n\n";

    /* 2 */
    $edgeRow = fn(array $e): array => [
        $emoji($e['sev']),
        $e['dependant'],
        $e['dep'],
        $e['section'],
        '`' . $e['constraintToken'] . '`',
        $e['providerRaw'],
        $e['installedRaw'],
    ];
    $head = ['', 'Dépendant', 'Dépendance', 'Section', 'Contrainte', 'Dern. tag', 'Installé'];

    $md .= "## 2. Tableau par arête de dépendance\n\n";
    $md .= "### 2a. Arêtes package → package\n\n";
    $md .= ($edgesPackages ? md_table($head, array_map($edgeRow, $edgesPackages)) : "_(aucune)_\n") . "\n";
    $md .= "### 2b. Arêtes consommateur → package\n\n";
    $md .= ($edgesConsumers ? md_table($head, array_map($edgeRow, $edgesConsumers)) : "_(aucune)_\n") . "\n---\n\n";

    /* 3 */
    $md .= "## 3. Écarts classés par criticité\n\n";
    $reds = array_filter($allEdges, fn($e) => $e['sev'] === 'red');
    $oranges = array_filter($allEdges, fn($e) => $e['sev'] === 'orange');

    $md .= "### 🔴 Rouge — bloquant\n\n";
    if ($reds || $brokenRepoFindings) {
        foreach ($reds as $e) {
            $md .= "- **" . $e['dependant'] . " → " . $e['dep'] . "** (" . $e['section'] . ", `" . $e['constraintToken'] . "`)\n";
            foreach ($e['reasons'] as $r) {
                $md .= "  - " . $r . "\n";
            }
        }
        foreach ($brokenRepoFindings as $f) {
            $md .= "- **" . $f['who'] . "** : path-repo cassé → `" . disp_path($f['url']) . "` (cible absente)\n";
        }
    } else {
        $md .= "_(aucun)_\n";
    }
    $md .= "\n### 🟠 Orange — risque latent\n\n";
    if ($oranges) {
        foreach ($oranges as $e) {
            $md .= "- **" . $e['dependant'] . " → " . $e['dep'] . "** (" . $e['section'] . ", `" . $e['constraintToken'] . "`)\n";
            foreach ($e['reasons'] as $r) {
                $md .= "  - " . $r . "\n";
            }
        }
    } else {
        $md .= "_(aucun)_\n";
    }
    $md .= "\n### 🟢 Vert — cohérent\n\n";
    $md .= "Total : **" . $nGreen . "** arête(s) cohérente(s).\n\n---\n\n";

    /* 4 */
    $md .= "## 4. Verdict global\n\n";
    $md .= "| 🔴 Rouge | 🟠 Orange | 🟢 Vert | Total |\n|---|---|---|---|\n";
    $md .= "| " . $nRed . " | " . $nOrange . " | " . $nGreen . " | " . count($allEdges) . " |\n\n";
    if ($nRed > 0) {
        $md .= "**VERDICT : ÉCHEC** — au moins un écart rouge bloque la release.\n";
    } elseif ($nOrange > 0) {
        $md .= "**VERDICT : OK avec réserves** — aucun rouge, " . $nOrange . " point(s) orange à surveiller.\n";
    } else {
        $md .= "**VERDICT : OK** — écosystème cohérent.\n";
    }

    return $md;
}
