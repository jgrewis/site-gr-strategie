<?php
// Écrit config.php pour /publications/ : php outils/mot-de-passe-publications.php > config.php
// Le mot de passe est lu au clavier (ou sur l'entrée standard), jamais passé en argument.
declare(strict_types=1);
fwrite(STDERR, "Nouveau mot de passe (12 caractères au moins) : ");
$mdp = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($mdp) < 12) {
    fwrite(STDERR, "Trop court.\n");
    exit(1);
}
echo "<?php\nreturn " . var_export([
    'mot_de_passe' => password_hash($mdp, PASSWORD_BCRYPT),
    'secret' => bin2hex(random_bytes(32)),
], true) . ";\n";
