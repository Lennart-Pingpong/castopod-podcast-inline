/*
 * podcast-inline – kleines Begleitskript (kein Build, keine Abhängigkeiten).
 *
 * 1. Kachel-Knopf "Abspielen": die ganze Pille ist klickbar und leitet an
 *    Castopods <play-episode-button> weiter (der startet den Player unten).
 * 2. RSS-Adresse kopieren.
 * 3. Einzelfolge mit ?abspielen=1 (Knopf "Neueste Episode"): startet die Folge
 *    sofort. Blockt der Browser das (Autoplay-Regeln, v. a. Safari/iOS), wird der
 *    Play-Knopf hervorgehoben und ein Hinweis gezeigt – nichts bricht.
 * 4. Einzelfolge: Teilen (Folgen-Link kopieren, sichtbare Bestätigung).
 * 5. Einzelfolge: Zeitangaben in den Shownotes (z. B. "00:02:53") werden zu
 *    anklickbaren Zeitstempeln; Kapitel/Transkript bringen sie schon mit.
 * 6. Klick auf einen Zeitstempel: diese Folge in den Player laden und dorthin springen.
 * 7. Unterrouten (/chapters, /transcript, /activity): zum passenden Abschnitt scrollen.
 */
(function () {
  'use strict';

  function innererKnopf(el) {
    return el && el.shadowRoot ? el.shadowRoot.querySelector('button') : null;
  }

  // 1. Abspielen-Pille
  document.addEventListener('click', function (ev) {
    var pille = ev.target.closest && ev.target.closest('.pi-play');
    if (!pille) return;
    if (ev.target.closest('play-episode-button')) return; // Klick ging schon an die Komponente
    var knopf = innererKnopf(pille.querySelector('play-episode-button'));
    if (knopf) knopf.click();
  });

  // 2. RSS-Adresse kopieren
  document.addEventListener('click', function (ev) {
    var knopf = ev.target.closest && ev.target.closest('[data-pi="rss-kopieren"]');
    if (!knopf) return;
    var feld = document.querySelector('[data-pi="rss-adresse"]');
    if (!feld) return;
    var fertig = function () {
      var alt = knopf.textContent;
      knopf.textContent = knopf.getAttribute('data-kopiert') || 'Kopiert';
      setTimeout(function () { knopf.textContent = alt; }, 2000);
    };
    var rueckfall = function () {
      feld.focus();
      feld.select();
      try { if (document.execCommand('copy')) fertig(); } catch (e) { /* Adresse bleibt markiert */ }
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(feld.value).then(fertig, rueckfall);
    } else {
      rueckfall();
    }
  });

  // 4. Teilen
  document.addEventListener('click', function (ev) {
    var knopf = ev.target.closest && ev.target.closest('[data-pi="teilen"]');
    if (!knopf) return;
    var url = knopf.getAttribute('data-url');
    var status = document.querySelector('[data-pi="teilen-status"]');
    var feld = document.querySelector('[data-pi="teilen-feld"]');
    var melden = function (text) {
      if (!status) return;
      status.textContent = text;
      clearTimeout(melden.t);
      melden.t = setTimeout(function () { status.textContent = ''; }, 4000);
    };
    var rueckfall = function () {
      // Link sichtbar machen und markieren; klappt execCommand, ist er auch kopiert
      if (!feld) return;
      feld.hidden = false;
      var eingabe = feld.querySelector('input');
      eingabe.focus();
      eingabe.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { /* bleibt markiert */ }
      melden(ok ? 'Link kopiert ✓' : 'Link markiert – jetzt kopieren');
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(url).then(function () { melden('Link kopiert ✓'); }, rueckfall);
    } else {
      rueckfall();
    }
  });

  // 5. Zeitangaben in den Shownotes anklickbar machen (nur bis zur Folgendauer)
  var notizen = document.querySelector('[data-pi="shownotes"]');
  if (notizen) {
    var dauer = parseFloat(notizen.getAttribute('data-dauer')) || 0;
    var muster = /\b(?:(\d{1,2}):)?([0-5]?\d):([0-5]\d)\b/g;
    var gang = document.createTreeWalker(notizen, NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        return n.parentNode.closest('a, button, code') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
      }
    });
    var knoten = [];
    while (gang.nextNode()) knoten.push(gang.currentNode);
    knoten.forEach(function (n) {
      var text = n.nodeValue;
      muster.lastIndex = 0;
      if (!muster.test(text)) return;
      muster.lastIndex = 0;
      var teile = document.createDocumentFragment();
      var pos = 0;
      var m;
      while ((m = muster.exec(text)) !== null) {
        var sek = (parseInt(m[1] || '0', 10) * 3600) + parseInt(m[2], 10) * 60 + parseInt(m[3], 10);
        if (dauer && sek > dauer) continue;
        teile.appendChild(document.createTextNode(text.slice(pos, m.index)));
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'pi-zeit';
        b.setAttribute('data-pi-zeit', String(sek));
        b.textContent = m[0];
        teile.appendChild(b);
        pos = m.index + m[0].length;
      }
      if (pos === 0) return;
      teile.appendChild(document.createTextNode(text.slice(pos)));
      n.parentNode.replaceChild(teile, n);
    });
  }

  // 6. Zeitstempel → Player springt in DIESER Folge an die Stelle
  document.addEventListener('click', function (ev) {
    var marke = ev.target.closest && ev.target.closest('[data-pi-zeit]');
    if (!marke) return;
    var komponente = document.querySelector('[data-pi="folge-play"] play-episode-button');
    if (!komponente || !komponente._audio) return;
    var sek = parseFloat(marke.getAttribute('data-pi-zeit')) || 0;
    var audio = komponente._audio;
    var spieler = document.getElementById('castopod-audio-player');
    if (spieler && spieler.dataset.episode === komponente.id) {
      audio.currentTime = sek;
      var v = audio.play();
      if (v && v.catch) v.catch(function () { /* z. B. sofort wieder pausiert – kein Fehler */ });
      return;
    }
    // Folge erst laden (Castopods play() setzt src, "canplay" startet sie), dann springen
    audio.addEventListener('loadedmetadata', function () { audio.currentTime = sek; }, { once: true });
    komponente.play();
  });

  // 7. Fokus der Unterroute
  var folge = document.querySelector('[data-pi="folge"]');
  var ziel = folge && { kapitel: 'kapitel', shownotes: 'shownotes', transkript: 'transkript', beitraege: 'schreib-uns' }[folge.getAttribute('data-pi-fokus')];
  if (ziel && !location.hash && document.getElementById(ziel)) {
    window.addEventListener('load', function () { document.getElementById(ziel).scrollIntoView(); });
  }

  // 3. Sofort abspielen auf der Einzelfolge
  var params = new URLSearchParams(location.search);
  if (params.get('abspielen') !== '1') return;

  // Parameter entfernen, damit Neuladen/Teilen nicht erneut startet
  params.delete('abspielen');
  var rest = params.toString();
  history.replaceState(null, '', location.pathname + (rest ? '?' + rest : '') + location.hash);

  function hervorheben(komponente, grund) {
    document.documentElement.setAttribute('data-pi-abspielen', 'blockiert:' + grund);
    var knopf = innererKnopf(komponente);
    if (knopf) {
      knopf.style.boxShadow = '0 0 0 4px #fff, 0 0 0 8px hsl(var(--color-accent-base))';
      knopf.style.transform = 'scale(1.15)';
      knopf.focus({ preventScroll: true });
    }
    if (!document.getElementById('pi-abspielen-hinweis')) {
      var hinweis = document.createElement('span');
      hinweis.id = 'pi-abspielen-hinweis';
      hinweis.setAttribute('role', 'status');
      hinweis.textContent = 'Tippe auf ▶, um die Folge zu hören.';
      hinweis.style.cssText = 'font-weight:700;font-size:15px;margin-left:12px;';
      komponente.insertAdjacentElement('afterend', hinweis);
    }
    komponente.scrollIntoView({ block: 'center' });
  }

  function starten(komponente) {
    var knopf = innererKnopf(komponente);
    if (!knopf || !komponente._audio) return false;
    var audio = komponente._audio;
    audio.addEventListener('playing', function () {
      document.documentElement.setAttribute('data-pi-abspielen', 'laeuft');
    }, { once: true });
    knopf.click(); // Castopod lädt die Folge in den Player und zeigt ihn an
    var versuch = audio.play();
    if (versuch && versuch.then) {
      versuch.then(null, function (fehler) {
        // AbortError: Castopods eigenes play() bei "canplay" hat übernommen – Ergebnis abwarten
        if (fehler && fehler.name === 'AbortError') {
          setTimeout(function () {
            if (audio.paused) hervorheben(komponente, 'abgebrochen');
          }, 3000);
          return;
        }
        hervorheben(komponente, (fehler && fehler.name) || 'unbekannt');
      });
    }
    return true;
  }

  function warten() {
    var komponente = document.querySelector('[data-pi="folge-play"] play-episode-button') || document.querySelector('play-episode-button');
    if (!komponente) return;
    var bis = Date.now() + 10000;
    (function nochmal() {
      if (starten(komponente)) return;
      if (Date.now() > bis) { hervorheben(komponente, 'player-fehlt'); return; }
      setTimeout(nochmal, 100);
    })();
  }

  if (window.customElements && customElements.whenDefined) {
    customElements.whenDefined('play-episode-button').then(warten);
  } else {
    window.addEventListener('load', warten);
  }
})();
