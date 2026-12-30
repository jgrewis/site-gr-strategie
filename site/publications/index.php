<?php
/**
 * GR Stratégie : espace privé de validation des publications (/publications/).
 * PHP 8.1 ou plus récent, hébergement mutualisé IONOS (Apache). Aucune dépendance.
 *
 * Ce dépôt est public : ni le mot de passe ni les publications n'y figurent. Ils vivent
 * sur le serveur, dans gr-publications-data/, un niveau au-dessus de la racine web.
 * Structure attendue et mise à jour : voir README.md.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

const COOKIE         = 'gr_publications';
const SESSION_DUREE  = 30 * 86400;
const ESSAIS_MAX     = 10;    // mots de passe erronés autorisés...
const ESSAIS_FENETRE = 900;   // ... par IP sur 15 minutes
const NOM_MAX        = 60;
const TEXTE_MAX      = 2000;
const COMMENTAIRES_MAX = 5000;
const MAX_CORPS      = 32768;
const VERSION        = '20261230b';
const TYPES = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
    'mp4' => 'video/mp4', 'pdf' => 'application/pdf',
];
const RESEAUX = ['instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'facebook' => 'Facebook'];
const JOURS = ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'];
const MOIS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

date_default_timezone_set('Europe/Paris');

// Envoyés ici et non dans le .htaccess : chez IONOS, mod_headers ne s'applique pas aux réponses de PHP.
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; media-src 'self'; font-src 'self'; base-uri 'none'; form-action 'self'; object-src 'none'; frame-ancestors 'none'" . (PHP_SAPI === 'cli-server' ? '' : '; upgrade-insecure-requests'));
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Strict-Transport-Security: max-age=31536000');
header('Cross-Origin-Opener-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header_remove('X-Powered-By');

// --- Outils ------------------------------------------------------------------

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Les noms de fichiers venant d'un Mac ont leurs accents décomposés : on les recompose. */
function nfc(string $s): string
{
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);
        return $n === false ? $s : $n;
    }
    return $s;
}

function dossier_donnees(): string
{
    $env = PHP_SAPI === 'cli-server' ? getenv('GR_PUBLICATIONS_DATA_DIR') : false;
    return $env !== false && $env !== ''
        ? rtrim($env, '/')
        : dirname((string) $_SERVER['DOCUMENT_ROOT']) . '/gr-publications-data';
}

function erreur(int $code, string $message): never
{
    http_response_code($code);
    page('Publications', '<section class="pub-acces"><div class="w"><h1>' . e($message) . '</h1>'
        . '<p><a class="link" href="/publications/">Revenir aux publications</a></p></div></section>');
}

/** Même contrôle anti-CSRF que /api/contact/ : Origin et Referer doivent désigner ce site. */
function origine_valide(): bool
{
    $hote = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site') {
        return false;
    }
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        $source = (string) ($_SERVER[$h] ?? '');
        if ($source === '') {
            continue;
        }
        $p = parse_url($source);
        if (!is_array($p) || empty($p['host'])
            || $hote !== strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '')) {
            return false;
        }
    }
    return true;
}

function champ(string $nom): string
{
    $v = $_POST[$nom] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
        return '';
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    return trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}\x{2028}-\x{202E}\x{2066}-\x{2069}]/u', '', $v));
}

/** Lit puis réécrit un fichier JSON sous verrou. $modifier reçoit le tableau et rend [tableau, résultat]. */
function modifier_json(string $fichier, callable $modifier): mixed
{
    $fh = @fopen($fichier, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        error_log('gr-publications : écriture impossible dans ' . basename($fichier));
        erreur(500, 'Enregistrement impossible pour le moment.');
    }
    @chmod($fichier, 0600);
    $brut = (string) stream_get_contents($fh);
    $donnees = $brut === '' ? [] : json_decode($brut, true);
    if (!is_array($donnees)) { // fichier abîmé : ne jamais l'écraser
        error_log('gr-publications : JSON illisible dans ' . basename($fichier));
        erreur(500, 'Enregistrement impossible pour le moment.');
    }
    [$donnees, $resultat] = $modifier($donnees);
    $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    ftruncate($fh, 0);
    rewind($fh);
    $ecrit = fwrite($fh, $json);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($ecrit !== strlen($json)) {
        erreur(500, 'Enregistrement impossible pour le moment.');
    }
    return $resultat;
}

// --- Accès -------------------------------------------------------------------

/** config.php rend ['mot_de_passe' => empreinte password_hash, 'secret' => chaîne aléatoire]. */
function configuration(): array
{
    $f = dossier_donnees() . '/config.php';
    $c = is_file($f) ? require $f : null;
    if (!is_array($c) || !is_string($c['mot_de_passe'] ?? null) || strlen((string) ($c['secret'] ?? '')) < 32
        || password_get_info($c['mot_de_passe'])['algo'] === null) {
        error_log('gr-publications : config.php absent ou invalide');
        erreur(503, 'Cette page n\'est pas encore configurée.');
    }
    return $c;
}

/** Signature liée au mot de passe : le changer déconnecte tout le monde. */
function signature(array $c, string $expire): string
{
    return hash_hmac('sha256', 'session|' . $expire, $c['secret'] . $c['mot_de_passe']);
}

function connecte(array $c): bool
{
    $v = $_COOKIE[COOKIE] ?? '';
    if (!is_string($v) || !preg_match('/^(\d{10})\.([0-9a-f]{64})$/', $v, $m)) {
        return false;
    }
    return hash_equals(signature($c, $m[1]), $m[2]) && (int) $m[1] > time();
}

function poser_cookie(string $valeur, int $expire): void
{
    setcookie(COOKIE, $valeur, [
        'expires' => $expire, 'path' => '/publications/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => PHP_SAPI !== 'cli-server',
    ]);
}

function cle_ip(array $c): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16) {
        $ip = bin2hex(substr($bin, 0, 8)); // IPv6 : un abonné = un /64
    }
    return hash_hmac('sha256', 'ip|' . $ip, $c['secret']);
}

function connexion(array $c): never
{
    $cle = cle_ip($c);
    // L'essai est compté avant la vérification : des requêtes simultanées ne passent pas la limite.
    $permis = modifier_json(dossier_donnees() . '/essais.json', static function (array $d) use ($cle): array {
        $debut = time() - ESSAIS_FENETRE;
        foreach ($d as $k => $dates) {
            $d[$k] = array_values(array_filter((array) $dates, static fn ($t) => $t > $debut));
            if ($d[$k] === []) {
                unset($d[$k]);
            }
        }
        if (count($d[$cle] ?? []) >= ESSAIS_MAX) {
            return [$d, false];
        }
        $d[$cle][] = time();
        return [$d, true];
    });
    if (!$permis) {
        http_response_code(429);
        page_connexion('Trop d\'essais. Réessayez dans 15 minutes.');
    }
    $mdp = $_POST['mot_de_passe'] ?? '';
    if (!is_string($mdp) || strlen($mdp) > 200 || !password_verify($mdp, $c['mot_de_passe'])) {
        http_response_code(403);
        page_connexion('Mot de passe incorrect.');
    }
    modifier_json(dossier_donnees() . '/essais.json', static function (array $d) use ($cle): array {
        unset($d[$cle]);
        return [$d, null];
    });
    $expire = time() + SESSION_DUREE;
    poser_cookie($expire . '.' . signature($c, (string) $expire), $expire);
    rediriger(semaine_demandee());
}

function semaine_demandee(): ?int
{
    $s = $_POST['semaine'] ?? $_GET['semaine'] ?? null;
    return is_string($s) && preg_match('/^\d{1,3}$/', $s) ? (int) $s : null;
}

function rediriger(?int $semaine, string $ancre = ''): never
{
    http_response_code(303);
    header('Location: /publications/' . ($semaine !== null ? '?semaine=' . $semaine : '') . ($ancre !== '' ? '#' . $ancre : ''));
    exit;
}

// --- Lecture du calendrier ---------------------------------------------------

function sous_elements(string $dossier): array
{
    $l = is_dir($dossier) ? scandir($dossier) : false;
    $l = array_values(array_filter($l ?: [], static fn ($n) => $n[0] !== '.'));
    natcasesort($l);
    return array_values($l);
}

/**
 * Le dossier calendrier/ est la copie de celui du Drive :
 * calendrier/Semaine 02 (4 au 10 janvier) L'ouverture/2027-01-04_Instagram_Reel_Ouverture/{médias, .txt}
 */
function lire_calendrier(): array
{
    $base = dossier_donnees() . '/calendrier';
    $semaines = [];
    foreach (sous_elements($base) as $ds) {
        if (!preg_match('/^Semaine 0*(\d{1,3})\s*(?:\(([^)]*)\))?\s*(.*)$/u', nfc($ds), $m)) {
            continue;
        }
        $pubs = [];
        foreach (sous_elements("$base/$ds") as $dp) {
            $p = lire_publication("$base/$ds/$dp", nfc($dp));
            if ($p !== null) {
                $id = $p['id'];
                for ($i = 2; isset($pubs[$p['id']]); $i++) {
                    $p['id'] = "$id-$i";
                }
                $pubs[$p['id']] = $p;
            }
        }
        $n = (int) $m[1];
        $semaines[$n] = ['n' => $n, 'dates' => $m[2], 'theme' => $m[3], 'pubs' => $pubs + ($semaines[$n]['pubs'] ?? [])];
    }
    ksort($semaines);
    return $semaines;
}

function lire_publication(string $chemin, string $nom): ?array
{
    $b = explode('_', $nom, 4);
    if (!is_dir($chemin) || count($b) < 3 || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $b[0], $d)
        || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
        return null;
    }
    $medias = [];
    $texte = '';
    foreach (sous_elements($chemin) as $f) {
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (isset(TYPES[$ext]) && is_file("$chemin/$f")) {
            $medias[] = ['chemin' => "$chemin/$f", 'ext' => $ext, 'v' => (string) filemtime("$chemin/$f")];
        } elseif (in_array($ext, ['txt', 'md'], true) && $texte === '') {
            $texte = (string) file_get_contents("$chemin/$f");
        }
    }
    $texte = trim(str_replace(["\xEF\xBB\xBF", "\r\n"], ['', "\n"], $texte));
    // En-tête du fichier texte (« Lundi 4 janvier, Instagram, Reel », « Sujet : … ») : déjà affiché par la page.
    $texte = trim((string) preg_replace('/^[^\n]*\nSujet\s*:[^\n]*(\n|$)/u', '', $texte, 1));
    $reseau = strtolower($b[1]);
    $id = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', "$b[0]-$b[1]-$b[2]"));
    return [
        'id' => trim($id, '-'), 'date' => $b[0], 'reseau' => isset(RESEAUX[$reseau]) ? $reseau : 'autre',
        'reseau_nom' => RESEAUX[$reseau] ?? $b[1], 'format' => $b[2], 'sujet' => $b[3] ?? '',
        'medias' => $medias, 'texte' => $texte,
    ];
}

function date_longue(string $iso): string
{
    $t = new DateTimeImmutable($iso);
    $j = (int) $t->format('j');
    return JOURS[(int) $t->format('w')] . ' ' . ($j === 1 ? '1er' : $j) . ' ' . MOIS[(int) $t->format('n')] . ' ' . $t->format('Y');
}

/** Semaine en cours ; à défaut la prochaine, sinon la dernière. */
function semaine_du_jour(array $semaines): int
{
    $limite = date('Y-m-d');
    foreach ($semaines as $s) {
        $dates = array_column($s['pubs'], 'date');
        if ($dates !== [] && max($dates) >= $limite) {
            return $s['n'];
        }
    }
    return (int) array_key_last($semaines);
}

// --- Médias ------------------------------------------------------------------

/** Envoie un média ; les vidéos ont besoin des requêtes partielles (Range), exigées par Safari. */
function envoyer_media(array $semaines): never
{
    $id = $_GET['media'];
    $n = $_GET['n'] ?? '';
    foreach ($semaines as $s) {
        $m = is_string($id) && is_string($n) && ctype_digit($n) ? ($s['pubs'][$id]['medias'][(int) $n] ?? null) : null;
        if ($m !== null) {
            break;
        }
    }
    $fh = isset($m) ? @fopen($m['chemin'], 'rb') : false;
    if ($fh === false) {
        erreur(404, 'Fichier introuvable.');
    }
    $taille = (int) filesize($m['chemin']);
    [$debut, $fin] = [0, $taille - 1];
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=604800');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $r) && $r[1] . $r[2] !== '') {
        if ($r[1] === '') {
            $debut = max(0, $taille - (int) $r[2]);
        } else {
            $debut = (int) $r[1];
            $fin = $r[2] === '' ? $fin : min($fin, (int) $r[2]);
        }
        if ($debut > $fin) {
            http_response_code(416);
            header("Content-Range: bytes */$taille");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $debut-$fin/$taille");
    }
    header('Content-Type: ' . TYPES[$m['ext']]);
    header('Content-Length: ' . ($fin - $debut + 1));
    if ($m['ext'] === 'pdf' || isset($_GET['telecharger'])) {
        header('Content-Disposition: attachment; filename="' . nom_fichier($s['pubs'][$id], (int) $n) . '"');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    fseek($fh, $debut);
    for ($reste = $fin - $debut + 1; $reste > 0 && !feof($fh) && !connection_aborted(); $reste -= strlen($bloc)) {
        $bloc = (string) fread($fh, min(262144, $reste));
        if ($bloc === '') {
            break;
        }
        echo $bloc;
        flush();
    }
    exit;
}

/** Nom proposé au téléchargement : date, réseau, format, et numéro s'il y a plusieurs fichiers de ce type. */
function nom_fichier(array $p, int $n): string
{
    $ext = $p['medias'][$n]['ext'];
    $memes = array_keys(array_filter($p['medias'], static fn ($m) => $m['ext'] === $ext));
    return $p['id'] . (count($memes) > 1 ? '-' . (array_search($n, $memes, true) + 1) : '') . '.' . $ext;
}

/** Tous les fichiers d'une publication et son texte, dans une seule archive. */
function envoyer_archive(array $semaines): never
{
    $id = is_string($_GET['archive']) ? $_GET['archive'] : '';
    foreach ($semaines as $s) {
        if (($p = $s['pubs'][$id] ?? null) !== null) {
            break;
        }
    }
    if (empty($p['medias']) || !class_exists('ZipArchive')) {
        erreur(404, 'Fichier introuvable.');
    }
    $tmp = (string) tempnam(sys_get_temp_dir(), 'gr-pub');
    register_shutdown_function(static fn () => @unlink($tmp));
    $zip = new ZipArchive();
    $ok = $zip->open($tmp, ZipArchive::OVERWRITE) === true;
    foreach ($p['medias'] as $n => $m) {
        $nom = nom_fichier($p, $n);
        $ok = $ok && $zip->addFile($m['chemin'], $nom) && $zip->setCompressionName($nom, ZipArchive::CM_STORE);
    }
    if ($p['texte'] !== '') {
        $ok = $ok && $zip->addFromString($id . '.txt', $p['texte'] . "\n");
    }
    if (!$ok || !$zip->close()) {
        error_log('gr-publications : archive impossible');
        erreur(500, 'Téléchargement impossible pour le moment.');
    }
    clearstatcache();
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($tmp));
    header('Content-Disposition: attachment; filename="' . $id . '.zip"');
    header('Cache-Control: private, no-store');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    readfile($tmp);
    exit;
}

// --- Commentaires ------------------------------------------------------------

function lire_commentaires(): array
{
    $f = dossier_donnees() . '/commentaires.json';
    if (!is_file($f)) {
        return [];
    }
    $fh = @fopen($f, 'rb');
    if ($fh === false || !flock($fh, LOCK_SH)) {
        erreur(500, 'Les commentaires sont illisibles pour le moment.');
    }
    $brut = (string) stream_get_contents($fh);
    fclose($fh);
    $d = $brut === '' ? [] : json_decode($brut, true);
    if (!is_array($d)) {
        error_log('gr-publications : commentaires.json illisible');
        erreur(500, 'Les commentaires sont illisibles pour le moment.');
    }
    return $d;
}

function commenter(array $semaines): never
{
    $id = champ('publication');
    $nom = (string) preg_replace('/\s+/u', ' ', champ('nom'));
    $texte = champ('commentaire');
    foreach ($semaines as $s) {
        if (isset($s['pubs'][$id])) {
            if ($nom === '' || $texte === '' || mb_strlen($nom) > NOM_MAX || mb_strlen($texte) > TEXTE_MAX) {
                erreur(422, 'Indiquez votre prénom et un commentaire de ' . TEXTE_MAX . ' caractères au plus.');
            }
            $ok = modifier_json(dossier_donnees() . '/commentaires.json', static function (array $d) use ($id, $nom, $texte): array {
                if (count($d) >= COMMENTAIRES_MAX) {
                    return [$d, false];
                }
                $dernier = $d === [] ? null : $d[array_key_last($d)];
                // Double clic sur « Envoyer » : le même commentaire n'est pas enregistré deux fois.
                if ($dernier === null || [$dernier['pub'], $dernier['nom'], $dernier['texte']] !== [$id, $nom, $texte]) {
                    $d[] = ['pub' => $id, 'nom' => $nom, 'texte' => $texte, 'date' => date('c')];
                }
                return [$d, true];
            });
            if (!$ok) {
                erreur(507, 'Le nombre maximal de commentaires est atteint.');
            }
            rediriger($s['n'], $id . '-commentaires');
        }
    }
    erreur(404, 'Cette publication n\'existe plus.');
}

// --- Affichage ---------------------------------------------------------------

function page(string $titre, string $corps, bool $connecte = false): never
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    $v = VERSION;
    $sortie = $connecte
        ? '<form method="post" action="/publications/"><button class="btn btn-s pub-sortie" name="action" value="deconnexion">Se déconnecter</button></form>'
        : '';
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
        . '<title>' . e($titre) . ' | GR Stratégie</title><meta name="theme-color" content="#0B2E33">'
        . '<link rel="icon" href="/favicon.svg" type="image/svg+xml">'
        . "<link rel=\"stylesheet\" href=\"/assets/css/tokens.css?v=$v\"><link rel=\"stylesheet\" href=\"/assets/css/site.css?v=$v\">"
        . "<link rel=\"stylesheet\" href=\"/assets/css/publications.css?v=$v\"><script src=\"/assets/js/publications.js?v=$v\" defer></script>"
        . '</head><body><a class="skip" href="#contenu">Aller au contenu</a>'
        . '<header class="site-header"><div class="w"><div class="bar"><a class="brand" href="/publications/">'
        . '<img class="m" src="/assets/img/gr-monogramme.svg" alt="" width="40" height="40">'
        . '<span class="brand-txt"><b>GR Stratégie</b><small>Publications</small></span></a>' . $sortie . '</div></div></header>'
        . '<main id="contenu">' . $corps . '</main></body></html>';
    exit;
}

function page_connexion(string $erreur = ''): never
{
    $s = semaine_demandee();
    page('Accès aux publications', '<section class="pub-acces"><div class="w"><form class="card-solid form-card" method="post" action="/publications/">'
        . '<h1 class="h2">Publications à valider</h1><p class="muted">Cette page est réservée aux associés.</p>'
        . ($s !== null ? '<input type="hidden" name="semaine" value="' . $s . '">' : '')
        . '<div class="field"><label for="mdp">Mot de passe</label><input class="ctl" id="mdp" name="mot_de_passe" type="password" autocomplete="current-password" maxlength="200" required autofocus'
        . ($erreur !== '' ? ' aria-invalid="true" aria-describedby="mdp-err"' : '') . '>'
        . ($erreur !== '' ? '<p class="field-err" id="mdp-err" role="alert">' . e($erreur) . '</p>' : '') . '</div>'
        . '<button class="btn btn-p" name="action" value="connexion">Entrer</button></form></div></section>');
}

function html_medias(array $p): string
{
    $visuels = $liens = '';
    $n = 0;
    $total = count(array_filter($p['medias'], static fn ($m) => $m['ext'] !== 'pdf'));
    foreach ($p['medias'] as $i => $m) {
        $url = e('/publications/?media=' . rawurlencode($p['id']) . '&n=' . $i . '&v=' . $m['v']);
        if ($m['ext'] === 'pdf') {
            $libelle = 'le PDF';
        } else {
            $n++;
            $video = $m['ext'] === 'mp4';
            $libelle = ($video ? 'la vidéo' : "l'image") . ($total > 1 ? ' ' . $n : '');
            $visuels .= $video
                ? '<video controls playsinline preload="metadata" src="' . $url . '#t=2"></video>'
                : '<a href="' . $url . '" target="_blank" rel="noopener"><img loading="lazy" src="' . $url . '" alt="' . e($p['sujet'] . ', image ' . $n) . '"></a>';
        }
        $liens .= '<li><a class="link" href="' . $url . '&amp;telecharger=1" download>Télécharger ' . e($libelle) . '</a></li>';
    }
    if (count($p['medias']) > 1 && class_exists('ZipArchive')) {
        $liens = '<li><a class="link" href="' . e('/publications/?archive=' . rawurlencode($p['id'])) . '" download>Tout télécharger (images et texte)</a></li>' . $liens;
    }
    $liens = $liens !== '' ? '<ul class="pub-fichiers">' . $liens . '</ul>' : '';
    if ($visuels === '') {
        $visuels = '<p class="pub-attente"><b>' . (strcasecmp($p['format'], 'reel') === 0 ? 'Vidéo' : 'Visuel') . ' en création</b></p>';
    }
    return '<div class="pub-medias' . ($n > 1 ? ' plusieurs" tabindex="0" role="group" aria-label="Images du carrousel' : '') . '">' . $visuels . '</div>' . $liens;
}

function html_publication(array $p, array $commentaires, int $semaine): string
{
    $id = $p['id'];
    $liste = '';
    foreach ($commentaires as $c) {
        $d = new DateTimeImmutable($c['date']);
        $liste .= '<li><p class="pub-auteur"><b>' . e($c['nom']) . '</b> <time datetime="' . e($c['date']) . '">'
            . $d->format('d/m/Y à H:i') . '</time></p><p class="pub-dit">' . e($c['texte']) . '</p></li>';
    }
    $nb = count($commentaires);
    return '<article class="pub" id="' . $id . '" aria-labelledby="' . $id . '-t">'
        . '<header><span class="reseau r-' . $p['reseau'] . '">' . e($p['reseau_nom']) . '</span>'
        . '<h2 id="' . $id . '-t">' . e(date_longue($p['date'])) . '</h2>'
        . '<p class="muted">' . e($p['format'] . ($p['sujet'] !== '' ? ' : ' . $p['sujet'] : '')) . '</p></header>'
        . '<div class="pub-corps"><div class="pub-visuel">' . html_medias($p) . '</div><div class="pub-texte">'
        . ($p['texte'] !== '' ? '<p class="pub-legende">' . e($p['texte']) . '</p><button type="button" class="btn btn-s copier" hidden>Copier le texte</button>'
            : '<p class="muted">Texte à venir.</p>') . '</div></div>'
        . '<section class="pub-com" id="' . $id . '-commentaires" aria-label="Commentaires"><h3>'
        . ($nb === 0 ? 'Aucun commentaire' : $nb . ' commentaire' . ($nb > 1 ? 's' : '')) . '</h3>'
        . ($liste !== '' ? '<ul>' . $liste . '</ul>' : '')
        . '<form method="post" action="/publications/"><input type="hidden" name="publication" value="' . $id . '">'
        . '<input type="hidden" name="semaine" value="' . $semaine . '">'
        . '<div class="field"><label for="' . $id . '-n">Votre prénom</label><input class="ctl nom" id="' . $id . '-n" name="nom" autocomplete="given-name" maxlength="' . NOM_MAX . '" required></div>'
        . '<div class="field"><label for="' . $id . '-c">Votre commentaire</label><textarea class="ctl" id="' . $id . '-c" name="commentaire" rows="3" maxlength="' . TEXTE_MAX . '" required></textarea></div>'
        . '<button class="btn btn-p" name="action" value="commenter">Envoyer le commentaire</button></form></section></article>';
}

function page_semaine(array $semaines): never
{
    if ($semaines === []) {
        page('Publications', '<section class="pub-acces"><div class="w"><h1>Aucune publication pour le moment</h1></div></section>', true);
    }
    $n = semaine_demandee() ?? semaine_du_jour($semaines);
    if (!isset($semaines[$n])) {
        erreur(404, 'Cette semaine n\'existe pas.');
    }
    $s = $semaines[$n];
    $par_pub = [];
    foreach (lire_commentaires() as $c) {
        $par_pub[$c['pub']][] = $c;
    }
    $onglets = '';
    foreach ($semaines as $x) {
        $nb = array_sum(array_map(static fn ($id) => count($par_pub[$id] ?? []), array_keys($x['pubs'])));
        $onglets .= '<a href="/publications/?semaine=' . $x['n'] . '"' . ($x['n'] === $n ? ' aria-current="page"' : '') . '><b>Semaine ' . $x['n'] . '</b><small>'
            . e($x['dates']) . '</small>' . ($nb > 0 ? '<small class="nb">' . $nb . ' commentaire' . ($nb > 1 ? 's' : '') . '</small>' : '') . '</a>';
    }
    $compte = array_count_values(array_column($s['pubs'], 'reseau_nom'));
    $resume = implode(', ', array_map(static fn ($r, $q) => "$q $r", array_keys($compte), $compte));
    $h = '<section class="pub-page"><div class="w"><h1>Semaine ' . $n . ($s['theme'] !== '' ? ' : ' . e($s['theme']) : '') . '</h1>'
        . '<p class="muted">' . e($s['dates']) . '. ' . e($resume) . '. Propositions à valider.</p>'
        . '<nav class="pub-semaines" aria-label="Semaines">' . $onglets . '</nav>';
    foreach ($s['pubs'] as $p) {
        $h .= html_publication($p, $par_pub[$p['id']] ?? [], $n);
    }
    page('Publications, semaine ' . $n, $h . '</div></section>', true);
}

// --- Traitement --------------------------------------------------------------

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$config = configuration();
if ($methode === 'POST') {
    if (!origine_valide() || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_CORPS || $_FILES !== []) {
        erreur(400, 'Demande refusée.');
    }
    $action = $_POST['action'] ?? '';
    if ($action === 'connexion') {
        connexion($config);
    }
    if ($action === 'deconnexion') {
        poser_cookie('', 1);
        rediriger(null);
    }
    if (!connecte($config)) {
        http_response_code(403);
        page_connexion('Votre session a expiré. Reconnectez-vous, puis renvoyez votre commentaire.');
    }
    $action === 'commenter' ? commenter(lire_calendrier()) : erreur(400, 'Demande refusée.');
}
if ($methode !== 'GET' && $methode !== 'HEAD') {
    header('Allow: GET, HEAD, POST');
    erreur(405, 'Méthode non autorisée.');
}
if (!connecte($config)) {
    http_response_code(isset($_GET['media']) || isset($_GET['archive']) ? 403 : 200);
    page_connexion();
}
if (isset($_GET['archive'])) {
    envoyer_archive(lire_calendrier());
}
isset($_GET['media']) ? envoyer_media(lire_calendrier()) : page_semaine(lire_calendrier());
