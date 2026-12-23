/**
 * Megaservice — Montabilité : écran d'import par lots (back-office).
 *
 * 1. Chargement : appelle l'action « load » en boucle (tranches de 100 000
 *    lignes) jusqu'à la fin du fichier ; le serveur lance alors la simulation.
 * 2. Application : envoie la confirmation, puis interroge le statut du lot.
 *    Si un proxy coupe la requête longue, le serveur termine quand même
 *    (ignore_user_abort) : on attend le statut final avant de recharger.
 */
(function () {
  'use strict';

  var root = document.getElementById('msm-import');
  if (!root) {
    return;
  }
  var url = root.getAttribute('data-url');
  var csrf = root.getAttribute('data-csrf');

  function post(action, data) {
    var fd = new FormData();
    fd.append('msm_ajax', action);
    fd.append('msm_csrf', csrf);
    Object.keys(data || {}).forEach(function (k) {
      fd.append(k, data[k]);
    });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) {
        throw new Error('HTTP ' + r.status);
      }
      return r.json();
    });
  }

  function lotUrl(id) {
    return url + '&msm_lot=' + id;
  }

  // ── 1. Chargement par tranches ───────────────────────────────────────────
  var loading = root.querySelector('[data-msm-loading]');
  if (loading) {
    var idLot = loading.getAttribute('data-msm-loading');
    var bar = loading.querySelector('[data-msm-bar]');
    var msg = loading.querySelector('[data-msm-msg]');
    var retries = 0;

    var step = function () {
      post('load', { id_lot: idLot })
        .then(function (r) {
          if (!r.ok) {
            msg.className = 'alert alert-danger';
            msg.textContent = r.error || 'Erreur de chargement.';
            return;
          }
          retries = 0;
          var pct = Math.round((r.progress || 0) * 100);
          bar.style.width = pct + '%';
          bar.textContent = pct + ' %';
          msg.textContent = (r.lines || 0).toLocaleString('fr-FR') + ' lignes lues' + (r.done ? '. Simulation en cours (jusqu\'à une minute)…' : '…');
          if (r.done) {
            simulate();
          } else {
            step();
          }
        })
        .catch(function (e) {
          // Coupure réseau ou proxy : on reprend à l'offset mémorisé côté serveur.
          if (++retries <= 5) {
            msg.textContent = 'Connexion interrompue (' + e.message + '), reprise…';
            setTimeout(step, 3000);
          } else {
            msg.className = 'alert alert-danger';
            msg.textContent = 'Chargement interrompu : rechargez la page pour reprendre.';
          }
        });
    };
    // Simulation : si la requête est coupée (proxy), le serveur termine quand
    // même ; on attend que le lot quitte l'état « chargement ».
    var waitSimulated = function () {
      post('status', { id_lot: idLot })
        .then(function (r) {
          if (r.status === 'loading') {
            setTimeout(waitSimulated, 4000);
          } else {
            window.location = lotUrl(idLot);
          }
        })
        .catch(function () { setTimeout(waitSimulated, 6000); });
    };
    var simulate = function () {
      post('simulate', { id_lot: idLot })
        .then(function (r) {
          if (!r.ok) {
            msg.className = 'alert alert-danger';
            msg.textContent = r.error || 'Erreur de simulation.';
            return;
          }
          window.location = lotUrl(idLot);
        })
        .catch(function () { setTimeout(waitSimulated, 4000); });
    };

    step();
  }

  // ── 2. Application ───────────────────────────────────────────────────────
  var applyForm = root.querySelector('[data-msm-apply]');
  if (applyForm) {
    var id = applyForm.getAttribute('data-msm-apply');
    var out = applyForm.querySelector('[data-msm-msg]');
    var btn = applyForm.querySelector('button[type=submit]');

    var poll = function () {
      post('status', { id_lot: id })
        .then(function (r) {
          if (r.status === 'applying') {
            setTimeout(poll, 4000);
          } else {
            window.location = lotUrl(id);
          }
        })
        .catch(function () {
          setTimeout(poll, 6000);
        });
    };

    applyForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var data = { id_lot: id, confirm_ok: applyForm.confirm_ok.checked ? '1' : '0' };
      if (applyForm.confirm_brand) {
        data.confirm_brand = applyForm.confirm_brand.value;
      }
      if (applyForm.confirm_manual) {
        data.confirm_manual = applyForm.confirm_manual.value;
      }
      btn.disabled = true;
      out.className = '';
      out.textContent = 'Application en cours… ne fermez pas la page.';
      post('apply', data)
        .then(function (r) {
          if (!r.ok) {
            btn.disabled = false;
            out.className = 'text-danger';
            out.textContent = r.error;
            if (/simul|Échec|annulée/i.test(r.error || '')) {
              setTimeout(function () { window.location = lotUrl(id); }, 2500);
            }
            return;
          }
          window.location = lotUrl(id);
        })
        .catch(function () {
          // Requête coupée (délai du proxy) : le serveur continue, on suit le statut.
          out.textContent = 'Application toujours en cours côté serveur, suivi du statut…';
          setTimeout(poll, 4000);
        });
    });
  }
})();
