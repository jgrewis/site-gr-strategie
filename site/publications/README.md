# Page privée de validation des publications

`/publications/` montre aux associés les propositions, semaine par semaine, et enregistre leurs commentaires. Aucun contenu ni mot de passe dans ce dépôt, qui est public.

## Sur le serveur

Dossier `gr-publications-data/`, un niveau **au-dessus** de la racine web, avec un `.htaccess` « Require all denied » :

- `config.php` : empreinte du mot de passe et secret. Le créer ou changer le mot de passe : `php outils/mot-de-passe-publications.php > config.php`, puis le téléverser. Changer le mot de passe déconnecte tout le monde.
- `gestion.php` (facultatif) : second accès, même format et même commande. Ce mot de passe ouvre la page **et** permet d'ajouter ou de retirer une publication. Sans ce fichier, personne ne le peut.
- `calendrier/` : copie du dossier « Calendrier » du Drive, `Semaine NN (dates) Thème/AAAA-MM-JJ_Réseau_Format_Sujet/` avec les images, la vidéo et un `.txt`.
- `sons/` (facultatif) : éléments à départager, `1 Titre du groupe/01 Titre.mp3` (ou `.mp4`, `.jpg`), avec `01 Titre.txt` pour une précision et `texte.txt` pour présenter le groupe. L'onglet « À choisir » apparaît dès qu'il y a un élément. Les commentaires suivent le titre du groupe.
- `corbeille/` : publications retirées depuis la page, récupérables.
- `commentaires.json` et `essais.json` : créés par la page. **Ne jamais les effacer** lors d'une mise à jour.

Remplacer un visuel, ajouter une semaine : téléverser les fichiers dans `calendrier/`, rien d'autre. Les commentaires suivent la date, le réseau et le format ; ils restent attachés si le sujet ou les fichiers changent.

`README.md` n'a pas besoin d'être téléversé (le `.htaccess` le refuse de toute façon).

Les publications ajoutées depuis la page n'existent que sur le serveur : une mise à jour complète les fichiers, elle ne remplace jamais tout le dossier `calendrier/`.

Les publications dont la date est passée sont masquées ; un lien les affiche.

## Test local

`GR_PUBLICATIONS_DATA_DIR=/chemin/des/donnees php -S 127.0.0.1:8766 -t site` puis `/publications/`. Tests : `python3 -I tests/publications_http.py`.
