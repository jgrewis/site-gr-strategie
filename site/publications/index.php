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
const SUJET_MAX      = 80;
const PUBLICATION_MAX = 5000;
const VERSION        = '20261230f';
const TYPES = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
    'mp4' => 'video/mp4', 'pdf' => 'application/pdf',
    'srt' => 'application/x-subrip', 'mp3' => 'audio/mpeg',
];
const SONS           = 0; // place des éléments à départager dans la liste des semaines
const DOCUMENTS = ['pdf' => 'le PDF', 'srt' => 'les sous-titres']; // téléchargeables, jamais affichés
const RESEAUX = ['instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'facebook' => 'Facebook'];
const FORMATS = ['Image', 'Carrousel', 'Reel', 'Illustration', 'Story'];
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

/** Date du jour, remplaçable dans les tests seulement. */
function aujourdhui(): string
{
    $env = PHP_SAPI === 'cli-server' ? getenv('GR_PUBLICATIONS_AUJOURDHUI') : false;
    return $env !== false && $env !== '' ? $env : date('Y-m-d');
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

/** Un accès = un fichier qui rend ['mot_de_passe' => empreinte password_hash, 'secret' => chaîne aléatoire]. */
function lire_acces(string $fichier): ?array
{
    $f = dossier_donnees() . '/' . $fichier;
    if (!is_file($f)) {
        return null;
    }
    $c = require $f;
    if (!is_array($c) || !is_string($c['mot_de_passe'] ?? null) || strlen((string) ($c['secret'] ?? '')) < 32
        || password_get_info($c['mot_de_passe'])['algo'] === null) {
        error_log("gr-publications : $fichier invalide");
        return null;
    }
    return $c;
}

/** config.php : accès des associés (obligatoire). gestion.php : accès qui permet aussi d'ajouter (facultatif). */
function configuration(): array
{
    $c = lire_acces('config.php');
    if ($c === null) {
        error_log('gr-publications : config.php absent ou invalide');
        erreur(503, 'Cette page n\'est pas encore configurée.');
    }
    return $c + ['gestion' => lire_acces('gestion.php')];
}

/** Signature liée au mot de passe : le changer déconnecte ceux qui l'utilisaient. */
function signature(array $acces, string $expire): string
{
    return hash_hmac('sha256', 'session|' . $expire, $acces['secret'] . $acces['mot_de_passe']);
}

/** 'gestion', 'associe' ou null. */
function role(array $c): ?string
{
    $v = $_COOKIE[COOKIE] ?? '';
    if (!is_string($v) || !preg_match('/^(\d{10})\.([0-9a-f]{64})$/', $v, $m) || (int) $m[1] <= time()) {
        return null;
    }
    if ($c['gestion'] !== null && hash_equals(signature($c['gestion'], $m[1]), $m[2])) {
        return 'gestion';
    }
    return hash_equals(signature($c, $m[1]), $m[2]) ? 'associe' : null;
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
    $acces = null;
    foreach (is_string($mdp) && strlen($mdp) <= 200 ? array_filter([$c, $c['gestion']]) : [] as $a) {
        if (password_verify($mdp, $a['mot_de_passe'])) {
            $acces = $a;
        }
    }
    if ($acces === null) {
        http_response_code(403);
        page_connexion('Mot de passe incorrect.');
    }
    modifier_json(dossier_donnees() . '/essais.json', static function (array $d) use ($cle): array {
        unset($d[$cle]);
        return [$d, null];
    });
    $expire = time() + SESSION_DUREE;
    poser_cookie($expire . '.' . signature($acces, (string) $expire), $expire);
    rediriger(semaine_demandee());
}

function semaine_demandee(): ?int
{
    $s = $_POST['semaine'] ?? $_GET['semaine'] ?? null;
    return is_string($s) && preg_match('/^\d{1,3}$/', $s) ? (int) $s : null;
}

function adresse(?int $semaine, bool $passees): string
{
    $q = array_filter(['semaine' => $semaine, 'passees' => $passees ? 1 : null], static fn ($v) => $v !== null);
    return '/publications/' . ($q !== [] ? '?' . http_build_query($q) : '');
}

function rediriger(?int $semaine, string $ancre = '', bool $passees = false): never
{
    http_response_code(303);
    header('Location: ' . adresse($semaine, $passees) . ($ancre !== '' ? '#' . $ancre : ''));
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
        $semaines[$n] = ['n' => $n, 'dates' => $m[2], 'theme' => $m[3], 'dossier' => $semaines[$n]['dossier'] ?? $ds, 'pubs' => $pubs + ($semaines[$n]['pubs'] ?? [])];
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
        if ($ext !== 'mp3' && isset(TYPES[$ext]) && is_file("$chemin/$f")) {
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
        'medias' => $medias, 'texte' => $texte, 'dossier' => $chemin,
    ];
}

/**
 * Éléments à départager : sons/1 Titre du groupe/{01 Titre.mp3, .mp4 ou .jpg, 01 Titre.txt (précision), texte.txt (présentation)}.
 * Chaque groupe se lit comme une publication sans date : médias, archive et commentaires suivent le même chemin.
 */
function lire_sons(): array
{
    $base = dossier_donnees() . '/sons';
    $groupes = [];
    $dossiers = sous_elements($base);
    sort($dossiers, SORT_STRING); // « 01 » passe avant « 1 » : de quoi ajouter en tête sans renommer
    foreach ($dossiers as $d) {
        $lire = static fn (string $f) => is_file($f) ? trim((string) file_get_contents($f)) : '';
        $titre = (string) preg_replace('/^\d+\s+/', '', nfc($d));
        $medias = [];
        foreach (sous_elements("$base/$d") as $f) {
            $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp3', 'mp4', 'jpg'], true)) {
                $nom = pathinfo($f, PATHINFO_FILENAME);
                $medias[] = ['chemin' => "$base/$d/$f", 'ext' => $ext, 'v' => (string) filemtime("$base/$d/$f"),
                    'titre' => (string) preg_replace('/^\d+\s+/', '', nfc($nom)), 'note' => $lire("$base/$d/$nom.txt")];
            }
        }
        if ($medias !== []) {
            $id = 'sons-' . trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $titre)), '-');
            $groupes[$id] = ['id' => $id, 'date' => '9999-12-31', 'sujet' => $titre, 'medias' => $medias,
                'texte' => $lire("$base/$d/texte.txt"), 'dossier' => "$base/$d"];
        }
    }
    return $groupes;
}

/** Le calendrier, précédé des éléments à départager sous le numéro 0. */
function lire_tout(): array
{
    $sons = lire_sons();
    return ($sons !== [] ? [SONS => ['n' => SONS, 'dates' => 'Vidéos, voix, dessins', 'theme' => '', 'pubs' => $sons]] : []) + lire_calendrier();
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
    $limite = aujourdhui();
    unset($semaines[SONS]);
    foreach ($semaines as $s) {
        $dates = array_column($s['pubs'], 'date');
        if ($dates !== [] && max($dates) >= $limite) {
            return $s['n'];
        }
    }
    return (int) (array_key_last($semaines) ?? SONS);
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
    if (isset(DOCUMENTS[$m['ext']]) || isset($_GET['telecharger'])) {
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
            rediriger($s['n'], $id . '-commentaires', $s['pubs'][$id]['date'] < aujourdhui());
        }
    }
    erreur(404, 'Cette publication n\'existe plus.');
}

// --- Ajout et retrait (accès gestion) ----------------------------------------

function octets_ini(string $cle): int
{
    $v = trim((string) ini_get($cle));
    return (int) $v * match (strtolower(substr($v, -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
}

/** Taille totale acceptée par le serveur pour un envoi, en Mo (0 = sans limite). */
function limite_mo(): int
{
    $l = array_filter([octets_ini('post_max_size'), octets_ini('upload_max_filesize')]);
    return $l === [] ? 0 : intdiv(min($l), 1 << 20);
}

/** Type réel d'après les premiers octets : l'extension seule ne prouve rien. */
function type_reel(string $fichier): ?string
{
    $o = (string) file_get_contents($fichier, false, null, 0, 12);
    return match (true) {
        str_starts_with($o, "\xFF\xD8\xFF") => 'jpg',
        str_starts_with($o, "\x89PNG\r\n\x1A\n") => 'png',
        str_starts_with($o, 'RIFF') && substr($o, 8, 4) === 'WEBP' => 'webp',
        substr($o, 4, 4) === 'ftyp' && !in_array(substr($o, 8, 4), ['heic', 'heix', 'mif1', 'avif', 'qt  '], true) => 'mp4',
        str_starts_with($o, '%PDF-') => 'pdf',
        default => null,
    };
}

/** Les sous-titres n'ont pas de signature : extension, texte UTF-8 et minutage exigés. */
function sous_titres(string $nom, string $fichier): ?string
{
    if (strtolower(pathinfo($nom, PATHINFO_EXTENSION)) !== 'srt' || (int) filesize($fichier) > 1 << 20) {
        return null;
    }
    $t = (string) file_get_contents($fichier);
    return mb_check_encoding($t, 'UTF-8') && !str_contains($t, "\0") && preg_match('/^\d\d:\d\d:\d\d,\d{3} --> /m', $t) ? 'srt' : null;
}

function lundi(string $date): DateTimeImmutable
{
    return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('monday this week');
}

/** [numéro, dossier] de la semaine d'une date. Les numéros suivent ceux du calendrier existant. */
function semaine_de(string $date, array $semaines): array
{
    $n = 1;
    $l = lundi($date);
    foreach ($semaines as $s) {
        if ($s['pubs'] !== []) {
            $n = $s['n'] + intdiv((int) lundi(reset($s['pubs'])['date'])->diff($l)->format('%r%a'), 7);
            break;
        }
    }
    $d = $l->modify('+6 days');
    $j = static fn (DateTimeImmutable $x) => $x->format('j') === '1' ? '1er' : $x->format('j');
    $debut = $j($l) . ($l->format('n') !== $d->format('n') ? ' ' . MOIS[(int) $l->format('n')] : '');
    return [$n, $semaines[$n]['dossier'] ?? sprintf('Semaine %02d (%s au %s %s)', $n, $debut, $j($d), MOIS[(int) $d->format('n')])];
}

/** Fichiers reçus, contrôlés : liste de [chemin temporaire, extension], ou un message d'erreur. */
function fichiers_recus(): array|string
{
    $f = $_FILES['fichiers'] ?? null;
    if (!is_array($f) || !is_array($f['error'])) {
        return [];
    }
    $l = [];
    foreach ($f['error'] as $i => $err) {
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $nom = (string) $f['name'][$i];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return "« $nom » est trop lourd.";
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) {
            return "« $nom » n'est pas bien arrivé. Réessayez.";
        }
        $type = type_reel($f['tmp_name'][$i]) ?? sous_titres($nom, $f['tmp_name'][$i]);
        if ($type === null) {
            return "« $nom » n'est pas accepté. Formats possibles : JPG, PNG, WebP, MP4, PDF et SRT.";
        }
        $l[] = [$f['tmp_name'][$i], $type];
    }
    return $l;
}

function ajouter(array $semaines): never
{
    $v = [];
    foreach (['date', 'reseau', 'format', 'sujet', 'texte'] as $k) {
        $v[$k] = champ($k);
    }
    $v['sujet'] = trim((string) preg_replace('/[\s_\/\\\\:*?"<>|]+/u', ' ', $v['sujet']), ' .');
    $date = preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $v['date'], $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1]);
    $fichiers = fichiers_recus();
    [$n, $dossier] = $date ? semaine_de($v['date'], $semaines) : [0, ''];
    $reseau = RESEAUX[$v['reseau']] ?? '';
    $id = strtolower("$v[date]-$reseau-$v[format]");
    $erreur = match (true) {
        !$date => 'Indiquez une date valide.',
        $n < 1 || $n > 999 => 'Cette date est hors du calendrier.',
        $reseau === '' || !in_array($v['format'], FORMATS, true) => 'Choisissez un réseau et un format.',
        $v['sujet'] === '' || mb_strlen($v['sujet']) > SUJET_MAX => 'Indiquez un sujet de ' . SUJET_MAX . ' caractères au plus.',
        mb_strlen($v['texte']) > PUBLICATION_MAX => 'Le texte dépasse ' . PUBLICATION_MAX . ' caractères.',
        isset($semaines[$n]['pubs'][$id]) => "Une publication $reseau, $v[format] existe déjà à cette date. Retirez-la d'abord, ou changez le format.",
        is_string($fichiers) => $fichiers,
        $v['texte'] === '' && $fichiers === [] => 'Ajoutez un texte ou au moins un fichier.',
        default => null,
    };
    if ($erreur !== null) {
        http_response_code(422);
        page_ajout($v, $erreur . ($_FILES !== [] && $fichiers !== [] ? ' Pensez à choisir à nouveau vos fichiers.' : ''));
    }
    $nom = "$v[date]_{$reseau}_$v[format]_$v[sujet]";
    $semaine = dossier_donnees() . '/calendrier/' . $dossier;
    // Préparée dans un dossier caché puis renommée : une publication à moitié envoyée n'apparaît jamais.
    $tmp = $semaine . '/.envoi-' . bin2hex(random_bytes(6));
    $ok = @mkdir($tmp, 0705, true);
    foreach ($fichiers as $i => [$source, $ext]) {
        $ok = $ok && move_uploaded_file($source, "$tmp/{$nom}_" . ($i + 1) . ".$ext") && chmod("$tmp/{$nom}_" . ($i + 1) . ".$ext", 0604);
    }
    $t = new DateTimeImmutable($v['date']);
    $entete = JOURS[(int) $t->format('w')] . ' ' . $t->format('j') . ' ' . MOIS[(int) $t->format('n')] . ", $reseau, $v[format]\nSujet : $v[sujet]\n\n";
    if (!$ok || file_put_contents("$tmp/$nom.txt", $entete . $v['texte'] . "\n") === false || !@rename($tmp, "$semaine/$nom")) {
        error_log('gr-publications : ajout impossible');
        array_map('unlink', glob("$tmp/*") ?: []);
        @rmdir($tmp);
        http_response_code(500);
        page_ajout($v, 'Enregistrement impossible pour le moment. Rien n\'a été ajouté.');
    }
    rediriger($n, $id, $v['date'] < aujourdhui());
}

/** Retire une publication : elle part dans corbeille/, rien n'est effacé, et ses commentaires sont conservés. */
function retirer(array $semaines): never
{
    $id = champ('publication');
    foreach ($semaines as $s) {
        if (isset($s['pubs'][$id])) {
            $c = dossier_donnees() . '/corbeille';
            $source = $s['pubs'][$id]['dossier'];
            if ((!is_dir($c) && !@mkdir($c, 0705)) || !@rename($source, $c . '/' . date('Ymd-His') . '_' . basename($source))) {
                error_log('gr-publications : retrait impossible');
                erreur(500, 'Retrait impossible pour le moment.');
            }
            rediriger(count($s['pubs']) > 1 ? $s['n'] : null, '', isset($_POST['passees']));
        }
    }
    erreur(404, 'Cette publication n\'existe plus.');
}

function page_ajout(array $v = [], string $erreur = ''): never
{
    $options = static function (array $l, string $choix): string {
        $h = '<option value="">Choisir</option>';
        foreach ($l as $k => $x) {
            $h .= '<option value="' . e((string) $k) . '"' . ((string) $k === $choix ? ' selected' : '') . '>' . e($x) . '</option>';
        }
        return $h;
    };
    $mo = limite_mo();
    page('Ajouter une publication', '<section class="pub-ajout"><div class="w"><form class="card-solid form-card" method="post" action="/publications/?ajouter" enctype="multipart/form-data">'
        . '<h1>Ajouter une publication</h1>'
        . ($erreur !== '' ? '<p class="field-err" role="alert">' . e($erreur) . '</p>' : '')
        . '<div class="pub-champs"><div class="field"><label for="date">Date</label><input class="ctl" id="date" name="date" type="date" required value="' . e($v['date'] ?? '') . '"></div>'
        . '<div class="field"><label for="reseau">Réseau</label><select class="ctl" id="reseau" name="reseau" required>' . $options(RESEAUX, $v['reseau'] ?? '') . '</select></div>'
        . '<div class="field"><label for="format">Format</label><select class="ctl" id="format" name="format" required>' . $options(array_combine(FORMATS, FORMATS), $v['format'] ?? '') . '</select></div></div>'
        . '<div class="field"><label for="sujet">Sujet</label><input class="ctl" id="sujet" name="sujet" maxlength="' . SUJET_MAX . '" required value="' . e($v['sujet'] ?? '') . '"></div>'
        . '<div class="field"><label for="texte">Texte de la publication</label><textarea class="ctl" id="texte" name="texte" rows="9" maxlength="' . PUBLICATION_MAX . '">' . e($v['texte'] ?? '') . '</textarea></div>'
        . '<div class="field"><label for="fichiers">Images, vidéo ou PDF</label><input class="ctl" id="fichiers" name="fichiers[]" type="file" multiple accept=".jpg,.jpeg,.png,.webp,.mp4,.pdf,.srt" aria-describedby="fichiers-aide">'
        . '<p class="muted" id="fichiers-aide">JPG, PNG, WebP, MP4, PDF ou SRT (sous-titres)' . ($mo > 0 ? ', ' . $mo . ' Mo au total' : '') . '. Pour un carrousel, choisissez toutes les images en une fois.</p></div>'
        . '<div class="actions"><button class="btn btn-p" name="action" value="ajouter">Ajouter la publication</button><a class="btn btn-s" href="/publications/">Annuler</a></div></form></div></section>', true);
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
    $total = count(array_filter($p['medias'], static fn ($m) => !isset(DOCUMENTS[$m['ext']])));
    foreach ($p['medias'] as $i => $m) {
        $url = e('/publications/?media=' . rawurlencode($p['id']) . '&n=' . $i . '&v=' . $m['v']);
        if (isset(DOCUMENTS[$m['ext']])) {
            $libelle = DOCUMENTS[$m['ext']];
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
        $liens = '<li><a class="link" href="' . e('/publications/?archive=' . rawurlencode($p['id'])) . '" download>Tout télécharger (avec le texte)</a></li>' . $liens;
    }
    $liens = $liens !== '' ? '<ul class="pub-fichiers">' . $liens . '</ul>' : '';
    if ($visuels === '') {
        $visuels = '<p class="pub-attente"><b>' . (strcasecmp($p['format'], 'reel') === 0 ? 'Vidéo' : 'Visuel') . ' en création</b></p>';
    }
    return '<div class="pub-medias' . ($n > 1 ? ' plusieurs" tabindex="0" role="group" aria-label="Images du carrousel' : '') . '">' . $visuels . '</div>' . $liens;
}

function html_commentaires(array $p, array $commentaires, int $semaine, bool $gestion): string
{
    $id = $p['id'];
    $liste = '';
    foreach ($commentaires as $c) {
        $d = new DateTimeImmutable($c['date']);
        $liste .= '<li><p class="pub-auteur"><b>' . e($c['nom']) . '</b> <time datetime="' . e($c['date']) . '">'
            . $d->format('d/m/Y à H:i') . '</time></p><p class="pub-dit">' . e($c['texte']) . '</p></li>';
    }
    $nb = count($commentaires);
    return '<section class="pub-com" id="' . $id . '-commentaires" aria-label="Commentaires"><h3>'
        . ($nb === 0 ? 'Aucun commentaire' : $nb . ' commentaire' . ($nb > 1 ? 's' : '')) . '</h3>'
        . ($liste !== '' ? '<ul>' . $liste . '</ul>' : '')
        . '<form method="post" action="/publications/"><input type="hidden" name="publication" value="' . $id . '">'
        . '<input type="hidden" name="semaine" value="' . $semaine . '">'
        . '<div class="field"><label for="' . $id . '-n">Votre prénom</label><input class="ctl nom" id="' . $id . '-n" name="nom" autocomplete="given-name" maxlength="' . NOM_MAX . '" required></div>'
        . '<div class="field"><label for="' . $id . '-c">Votre commentaire</label><textarea class="ctl" id="' . $id . '-c" name="commentaire" rows="3" maxlength="' . TEXTE_MAX . '" required></textarea></div>'
        . '<button class="btn btn-p" name="action" value="commenter">Envoyer le commentaire</button></form></section>'
        . ($gestion ? '<details class="pub-retrait"><summary>' . ($semaine === SONS ? 'Retirer cette série' : 'Retirer cette publication') . '</summary><form method="post" action="/publications/">'
            . '<input type="hidden" name="publication" value="' . $id . '">' . ($p['date'] < aujourdhui() ? '<input type="hidden" name="passees" value="1">' : '')
            . '<p>Plus personne ne pourra y accéder sur cette page. Les fichiers restent sur le serveur.</p>'
            . '<button class="btn btn-s" name="action" value="retirer">Confirmer le retrait</button></form></details>' : '');
}

/** Une série à départager : chaque extrait avec son titre et ses commandes, puis un seul fil de commentaires. */
function html_sons(array $p, array $commentaires, bool $gestion): string
{
    $id = $p['id'];
    $l = '';
    foreach ($p['medias'] as $i => $m) {
        $url = e('/publications/?media=' . rawurlencode($id) . '&n=' . $i . '&v=' . $m['v']);
        $l .= '<li><div><h3>' . e($m['titre']) . '</h3>' . ($m['note'] !== '' ? '<p>' . e($m['note']) . '</p>' : '')
            . '<a class="link" href="' . $url . '&amp;telecharger=1" download aria-label="' . e('Télécharger ' . $m['titre']) . '">Télécharger</a></div>'
            . match ($m['ext']) {
                'jpg' => '<a href="' . $url . '" target="_blank" rel="noopener"><img loading="lazy" src="' . $url . '" alt="' . e($m['titre']) . '"></a>',
                'mp4' => '<video controls playsinline preload="metadata" src="' . $url . '#t=0.8" aria-label="' . e($m['titre']) . '"></video>',
                default => '<audio controls preload="none" src="' . $url . '" aria-label="' . e($m['titre']) . '"></audio>',
            } . '</li>';
    }
    return '<article class="pub" id="' . $id . '" aria-labelledby="' . $id . '-t"><header><h2 id="' . $id . '-t">' . e($p['sujet']) . '</h2>'
        . ($p['texte'] !== '' ? '<p class="muted">' . e($p['texte']) . '</p>' : '') . '</header><ul class="pub-sons' . ($p['medias'][0]['ext'] === 'jpg' ? ' images' : '') . '">' . $l . '</ul>'
        . html_commentaires($p, $commentaires, SONS, $gestion) . '</article>';
}

function html_publication(array $p, array $commentaires, int $semaine, bool $gestion): string
{
    $id = $p['id'];
    return '<article class="pub" id="' . $id . '" aria-labelledby="' . $id . '-t">'
        . '<header><span class="reseau r-' . $p['reseau'] . '">' . e($p['reseau_nom']) . '</span>'
        . '<h2 id="' . $id . '-t">' . e(date_longue($p['date'])) . '</h2>'
        . '<p class="muted">' . e($p['format'] . ($p['sujet'] !== '' ? ' : ' . $p['sujet'] : '')) . '</p></header>'
        . '<div class="pub-corps"><div class="pub-visuel">' . html_medias($p) . '</div><div class="pub-texte">'
        . ($p['texte'] !== '' ? '<p class="pub-legende">' . e($p['texte']) . '</p><button type="button" class="btn btn-s copier" hidden>Copier le texte</button>'
            : '<p class="muted">Texte à venir.</p>') . '</div></div>'
        . html_commentaires($p, $commentaires, $semaine, $gestion) . '</article>';
}

function page_semaine(array $semaines, bool $gestion): never
{
    $ajout = $gestion ? '<a class="btn btn-p" href="/publications/?ajouter">Ajouter une publication</a>' : '';
    if (array_filter(array_column($semaines, 'pubs')) === []) {
        page('Publications', '<section class="pub-acces"><div class="w"><h1>Aucune publication pour le moment</h1><p>' . $ajout . '</p></div></section>', true);
    }
    $passees = isset($_GET['passees']);
    $jour = aujourdhui();
    $a_venir = static fn (array $s) => array_filter($s['pubs'], static fn ($p) => $p['date'] >= $jour);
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
        if (!$passees && $x['n'] !== $n && $a_venir($x) === []) {
            continue;
        }
        $nb = array_sum(array_map(static fn ($id) => count($par_pub[$id] ?? []), array_keys($x['pubs'])));
        $onglets .= '<a href="' . e(adresse($x['n'], $passees)) . '"' . ($x['n'] === $n ? ' aria-current="page"' : '') . '><b>' . ($x['n'] === SONS ? 'À choisir' : 'Semaine ' . $x['n']) . '</b><small>'
            . e($x['dates']) . '</small>' . ($nb > 0 ? '<small class="nb">' . $nb . ' commentaire' . ($nb > 1 ? 's' : '') . '</small>' : '') . '</a>';
    }
    if ($n === SONS) {
        $h = '<section class="pub-page"><div class="w"><div class="pub-titre"><h1>À choisir</h1></div>'
            . '<p class="muted">Regardez, écoutez, puis indiquez votre préférence en commentaire sous chaque série.</p><nav class="pub-semaines" aria-label="Semaines et éléments à choisir">' . $onglets . '</nav>';
        foreach ($s['pubs'] as $p) {
            $h .= html_sons($p, $par_pub[$p['id']] ?? [], $gestion);
        }
        page('À choisir', $h . '</div></section>', true);
    }
    $pubs = $passees ? $s['pubs'] : $a_venir($s);
    $total_passees = array_sum(array_map(static fn ($x) => count($x['pubs']) - count($a_venir($x)), $semaines));
    $compte = array_count_values(array_column($pubs, 'reseau_nom'));
    $resume = implode(', ', array_map(static fn ($r, $q) => "$q $r", array_keys($compte), $compte));
    $bascule = $total_passees === 0 ? '' : '<p class="pub-bascule"><a class="link" href="' . e(adresse($n, !$passees)) . '">'
        . ($passees ? 'Masquer les publications passées' : 'Afficher les publications passées (' . $total_passees . ')') . '</a></p>';
    $h = '<section class="pub-page"><div class="w"><div class="pub-titre"><h1>Semaine ' . $n . ($s['theme'] !== '' ? ' : ' . e($s['theme']) : '') . '</h1>' . $ajout . '</div>'
        . '<p class="muted">' . e($s['dates']) . '. ' . ($resume !== '' ? e($resume) . '. ' : '') . 'Propositions à valider.</p>'
        . '<nav class="pub-semaines" aria-label="Semaines">' . $onglets . '</nav>' . $bascule;
    foreach ($pubs as $p) {
        $h .= html_publication($p, $par_pub[$p['id']] ?? [], $n, $gestion);
    }
    if ($pubs === []) {
        $h .= '<p class="card-solid pub-vide">Toutes les publications de cette semaine sont passées.</p>';
    }
    page('Publications, semaine ' . $n, $h . '</div></section>', true);
}

// --- Traitement --------------------------------------------------------------

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$config = configuration();
if ($methode === 'POST') {
    $gestion = role($config) === 'gestion';
    if (!origine_valide() || (!$gestion && ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_CORPS || $_FILES !== []))) {
        erreur(400, 'Demande refusée.');
    }
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { // PHP vide tout au-delà de post_max_size
        http_response_code(413);
        page_ajout([], 'Envoi trop lourd : ' . limite_mo() . ' Mo au plus en une fois.');
    }
    $action = $_POST['action'] ?? '';
    if ($action === 'connexion') {
        connexion($config);
    }
    if ($action === 'deconnexion') {
        poser_cookie('', 1);
        rediriger(null);
    }
    if (role($config) === null) {
        http_response_code(403);
        page_connexion('Votre session a expiré. Reconnectez-vous, puis renvoyez votre commentaire.');
    }
    if ($action === 'commenter') {
        commenter(lire_tout());
    }
    if ($gestion && $action === 'ajouter') {
        ajouter(lire_calendrier());
    }
    if ($gestion && $action === 'retirer') {
        retirer(lire_tout());
    }
    erreur($action === 'ajouter' || $action === 'retirer' ? 403 : 400, 'Demande refusée.');
}
if ($methode !== 'GET' && $methode !== 'HEAD') {
    header('Allow: GET, HEAD, POST');
    erreur(405, 'Méthode non autorisée.');
}
$role = role($config);
if ($role === null) {
    http_response_code(isset($_GET['media']) || isset($_GET['archive']) ? 403 : 200);
    page_connexion();
}
if (isset($_GET['archive'])) {
    envoyer_archive(lire_tout());
}
if (isset($_GET['ajouter'])) {
    $role === 'gestion' ? page_ajout() : erreur(403, 'L\'ajout demande le mot de passe de gestion.');
}
isset($_GET['media']) ? envoyer_media(lire_tout()) : page_semaine(lire_tout(), $role === 'gestion');
