/* Page privée /publications/ : copie du texte, prénom retenu, un seul son à la fois. La page fonctionne sans ce script. */
(() => {
  'use strict';
  document.querySelectorAll('.copier').forEach((b) => {
    b.hidden = false;
    b.addEventListener('click', async () => {
      const texte = b.previousElementSibling;
      try {
        await navigator.clipboard.writeText(texte.textContent);
        b.textContent = 'Copié';
      } catch {
        getSelection().selectAllChildren(texte);
        b.textContent = 'Texte sélectionné';
      }
      setTimeout(() => { b.textContent = 'Copier le texte'; }, 1800);
    });
  });

  const CLE = 'gr-publications-prenom';
  const noms = document.querySelectorAll('.nom');
  try {
    const connu = localStorage.getItem(CLE);
    if (connu) noms.forEach((n) => { n.value = connu; });
    noms.forEach((n) => n.form.addEventListener('submit', () => localStorage.setItem(CLE, n.value.trim())));
  } catch { /* stockage indisponible : le prénom se retape */ }

  const extraits = document.querySelectorAll('.pub-sons audio, .pub-sons video');
  extraits.forEach((l) => l.addEventListener('play', () => extraits.forEach((a) => { if (a !== l) a.pause(); })));

  const ajout = document.querySelector('.pub-ajout form');
  if (ajout) ajout.addEventListener('submit', () => { ajout.querySelector('.btn-p').textContent = 'Envoi en cours…'; });

  const nav = document.querySelector('.pub-semaines');
  const courant = nav && nav.querySelector('[aria-current]');
  if (courant) nav.scrollLeft = courant.offsetLeft - nav.offsetLeft - 16;
})();
