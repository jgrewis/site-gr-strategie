"""Tests HTTP de /publications/ sur le serveur intégré de PHP, avec un calendrier fictif.
Usage : python3 -I tests/publications_http.py (PHP requis). Aucun contenu réel."""
import http.client, io, json, os, pathlib, re, shutil, socket, subprocess, sys, tempfile, time, unicodedata, zipfile
from concurrent.futures import ThreadPoolExecutor
from urllib.parse import urlencode

RACINE = pathlib.Path(__file__).resolve().parent.parent
MDP = "mot de passe de test"
echecs = total = 0


def ok(nom, cond, detail=""):
    global echecs, total
    total += 1
    echecs += not cond
    print(f"  {'OK  ' if cond else 'ECHEC'} {nom}{'' if cond else ' : ' + str(detail)[:300]}")


tmp = pathlib.Path(tempfile.mkdtemp())
d = tmp / "donnees"
sem1 = d / "calendrier" / "Semaine 01 (1er au 7 mars) Début"
sem2 = d / "calendrier" / unicodedata.normalize("NFD", "Semaine 02 (8 au 14 mars) Été")
VIDEO = bytes(range(256)) * 40


def pub(sem, nom, fichiers, texte=None):
    p = sem / nom
    p.mkdir(parents=True)
    for f, c in fichiers.items():
        (p / f).write_bytes(c)
    if texte is not None:
        (p / "texte.txt").write_text(texte)


pub(sem1, "2027-03-01_Instagram_Reel_Vidéo", {"a.mp4": VIDEO}, "Lundi 1 mars, Instagram, Reel\nSujet : Vidéo\n\nBonjour <script>alert(1)</script>\n\n#a\n")
pub(sem1, "2027-03-02_LinkedIn_Carrousel_Pages", {f"x_{i}.jpg": b"img%d" % i for i in (1, 2, 10)} | {"x.pdf": b"%PDF", ".DS_Store": b"z"}, "Sans en-tête")
pub(sem2, "2027-03-08_Facebook_Image_" + unicodedata.normalize("NFD", "Été"), {})
r = subprocess.run(["php", str(RACINE / "outils/mot-de-passe-publications.php")], input=MDP + "\n", capture_output=True, text=True)
CONFIG = r.stdout
with socket.socket() as s:
    s.bind(("127.0.0.1", 0))
    PORT = s.getsockname()[1]
srv = subprocess.Popen(["php", "-S", f"127.0.0.1:{PORT}", "-t", str(RACINE / "site")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       env=os.environ | {"GR_PUBLICATIONS_DATA_DIR": str(d), "PHP_CLI_SERVER_WORKERS": "6"}, start_new_session=True)


def req(chemin="/publications/", post=None, cookie=None, **entetes):
    c = http.client.HTTPConnection("127.0.0.1", PORT, timeout=20)
    h = {k.replace("_", "-"): v for k, v in entetes.items()}
    corps = None
    if cookie:
        h["Cookie"] = cookie
    if post is not None:
        corps = urlencode(post)
        h["Content-Type"] = "application/x-www-form-urlencoded"
    c.request("POST" if post is not None else "GET", chemin, corps, h)
    r = c.getresponse()
    b = r.read()
    return r.status, dict((k.lower(), v) for k, v in r.getheaders()), b


def txt(r):
    return r[2].decode()


try:
    for _ in range(50):
        try:
            req("/favicon.svg")
            break
        except OSError:
            time.sleep(0.1)
    ok("sans config.php : 503, rien n'est montré", req()[0] == 503)
    (d / "config.php").write_text(CONFIG)
    ok("mot de passe absent en clair de config.php", MDP not in CONFIG and "$2y$" in CONFIG)

    r = req()
    ok("non connecté : formulaire, aucun contenu", r[0] == 200 and "mot_de_passe" in txt(r) and "Semaine" not in txt(r))
    ok("en-têtes de sécurité envoyés par PHP", "frame-ancestors 'none'" in r[1].get("content-security-policy", "") and "media-src 'self'" in r[1]["content-security-policy"]
       and r[1].get("x-frame-options") == "DENY" and "noindex" in r[1].get("x-robots-tag", "") and r[1].get("x-content-type-options") == "nosniff", r[1])
    ok("non connecté : média refusé", (lambda r: r[0] == 403 and VIDEO[:50] not in r[2])(req("/publications/?media=2027-03-01-instagram-reel&n=0")))
    ok("cookie forgé refusé", "mot_de_passe" in txt(req(cookie="gr_publications=9999999999." + "a" * 64)))
    ok("non connecté : commentaire refusé", req(post={"action": "commenter", "publication": "2027-03-01-instagram-reel", "nom": "X", "commentaire": "Y"})[0] == 403 and not (d / "commentaires.json").exists())
    ok("mauvais mot de passe", req(post={"action": "connexion", "mot_de_passe": "faux"})[0] == 403)
    ok("connexion depuis un autre site refusée", req(post={"action": "connexion", "mot_de_passe": MDP}, Origin="https://exemple.com")[0] == 400)
    r = req(post={"action": "connexion", "mot_de_passe": MDP, "semaine": "2"})
    ck = r[1].get("set-cookie", "")
    ok("bon mot de passe : redirection vers la semaine demandée", r[0] == 303 and r[1]["location"] == "/publications/?semaine=2", r[:2])
    ok("cookie HttpOnly, SameSite, limité à la page", "HttpOnly" in ck and "SameSite=Lax" in ck and "path=/publications/" in ck, ck)
    ck = ck.split(";")[0]

    r = req("/publications/?semaine=1", cookie=ck)
    t = txt(r)
    ok("semaine 1 : date et réseaux", "Lundi 1er mars 2027" in t and "r-instagram" in t and "r-linkedin" in t and "Facebook" not in t)
    ok("jamais en cache partagé", r[1]["cache-control"] == "private, no-store")
    ok("texte échappé, en-tête du fichier retiré", "&lt;script&gt;alert" in t and "<script>alert" not in t and "Sujet :" not in t)
    ok("carrousel dans l'ordre 1, 2, 10", [req(f"/publications/?media=2027-03-02-linkedin-carrousel&n={n}", cookie=ck)[2] for n in (1, 2, 3)] == [b"img1", b"img2", b"img10"])
    ok("PDF proposé en téléchargement", "Télécharger le PDF" in t)
    t2 = txt(req("/publications/?semaine=2", cookie=ck))
    ok("accents d'un Mac et visuel manquant", "Visuel en création" in t2 and "Semaine 2 : " in t2)
    ok("semaine inconnue : 404", req("/publications/?semaine=77", cookie=ck)[0] == 404)
    ok("paramètres tordus : 404", all(req("/publications/?" + q, cookie=ck)[0] == 404 for q in ("media[]=a&n=0", "media=../config.php&n=0", "media=2027-03-01-instagram-reel&n[]=0", "media=2027-03-01-instagram-reel&n=9")))

    u = "/publications/?media=2027-03-01-instagram-reel&n=0"
    r = req(u, cookie=ck)
    ok("vidéo entière", r[0] == 200 and r[2] == VIDEO and r[1]["content-type"] == "video/mp4")
    r = req(u + "&telecharger=1", cookie=ck)
    ok("vidéo téléchargée sous un nom clair", r[2] == VIDEO and r[1].get("content-disposition") == 'attachment; filename="2027-03-01-instagram-reel.mp4"', r[1])
    ok("image de carrousel numérotée", 'carrousel-3.jpg"' in req("/publications/?media=2027-03-02-linkedin-carrousel&n=3&telecharger=1", cookie=ck)[1].get("content-disposition", ""))
    r = req("/publications/?archive=2027-03-02-linkedin-carrousel", cookie=ck)
    z = zipfile.ZipFile(io.BytesIO(r[2])) if r[0] == 200 else None
    ok("tout télécharger : images, PDF et texte", z and sorted(z.namelist()) == sorted(f"2027-03-02-linkedin-carrousel{x}" for x in ("-1.jpg", "-2.jpg", "-3.jpg", ".pdf", ".txt")) and z.read("2027-03-02-linkedin-carrousel-3.jpg") == b"img10", r[:2])
    ok("archive refusée sans connexion ou inconnue", req("/publications/?archive=2027-03-02-linkedin-carrousel")[0] == 403 and req("/publications/?archive[]=x", cookie=ck)[0] == 404)
    r = req(u, cookie=ck, Range="bytes=0-1")
    ok("vidéo partielle (Safari)", r[0] == 206 and r[2] == VIDEO[:2] and r[1]["content-range"] == f"bytes 0-1/{len(VIDEO)}", r[:2])
    ok("fin de vidéo", req(u, cookie=ck, Range="bytes=-5")[2] == VIDEO[-5:] and req(u, cookie=ck, Range="bytes=10000-")[2] == VIDEO[10000:])
    ok("plage impossible : 416", req(u, cookie=ck, Range="bytes=999999-")[0] == 416)

    com = {"action": "commenter", "publication": "2027-03-01-instagram-reel", "nom": "Zoé <b>", "commentaire": "Très bien !\r\nÀ garder <img src=x>"}
    r = req(post=com, cookie=ck)
    ok("commentaire : retour à la publication", r[0] == 303 and r[1]["location"].endswith("?semaine=1#2027-03-01-instagram-reel-commentaires"), r[:2])
    req(post=com, cookie=ck)
    t = txt(req("/publications/?semaine=1", cookie=ck))
    ok("commentaire affiché, échappé, sans doublon", t.count("À garder &lt;img src=x&gt;") == 1 and "Zoé &lt;b&gt;" in t and "1 commentaire<" in t)
    ok("commentaire depuis un autre site refusé", req(post=com | {"commentaire": "z"}, cookie=ck, Origin="https://exemple.com")[0] == 400)
    ok("commentaire vide ou trop long refusé", req(post=com | {"commentaire": " "}, cookie=ck)[0] == 422 and req(post=com | {"commentaire": "a" * 2001}, cookie=ck)[0] == 422)
    ok("publication inconnue refusée", req(post=com | {"publication": "rien"}, cookie=ck)[0] == 404)
    with ThreadPoolExecutor(12) as ex:
        list(ex.map(lambda i: req(post=com | {"commentaire": f"n{i}"}, cookie=ck), range(40)))
    ok("40 envois simultanés : aucun perdu", len(json.loads((d / "commentaires.json").read_text())) == 41)
    shutil.move(sem1 / "2027-03-01_Instagram_Reel_Vidéo", sem1 / "2027-03-01_Instagram_Reel_Autre sujet")
    ok("sujet modifié : commentaires conservés", "41 commentaires" in txt(req("/publications/?semaine=1", cookie=ck)))
    (d / "commentaires.json").write_text("[abîmé")
    ok("fichier abîmé : jamais écrasé", req(post=com, cookie=ck)[0] == 500 and (d / "commentaires.json").read_text() == "[abîmé")
    (d / "commentaires.json").unlink()

    r = req(post={"action": "deconnexion"}, cookie=ck)
    ok("déconnexion : cookie effacé", r[0] == 303 and "gr_publications=" in r[1].get("set-cookie", "") and "1970" in r[1]["set-cookie"], r[:2])
    codes = [req(post={"action": "connexion", "mot_de_passe": "faux"})[0] for _ in range(12)]
    ok("blocage après 10 essais, même avec le bon mot de passe", codes[-2:] == [429, 429] and req(post={"action": "connexion", "mot_de_passe": MDP})[0] == 429, codes)
    (d / "config.php").write_text(subprocess.run(["php", str(RACINE / "outils/mot-de-passe-publications.php")], input="un autre mot de passe\n", capture_output=True, text=True).stdout)
    ok("mot de passe changé : anciennes sessions fermées", "mot_de_passe" in txt(req(cookie=ck)))
finally:
    os.killpg(srv.pid, 15)
    shutil.rmtree(tmp)
print(f"\n{total - echecs}/{total} tests passés")
sys.exit(1 if echecs else 0)
