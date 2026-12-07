/**
 * Interesseskjema for www.fgdo.no – Cloudflare Worker som sender via Postmark.
 *
 * Tar imot skjemaet på  https://www.fgdo.no/api/skjema  (POST)
 * og sender det som e-post med Postmark sitt API.
 *
 * Innstillinger (settes i Cloudflare, se LES-MEG.txt):
 *   POSTMARK_TOKEN   hemmelig: Server API token fra Postmark   (Secret)
 *   FRA              avsender, må være godkjent i Postmark      (Variabel)
 *   TIL              mottaker                                  (Variabel)
 */

const TILLATTE_DOMENER = ['www.fgdo.no', 'fgdo.no'];
const STANDARD_SIDE = 'https://www.fgdo.no/nyttmedlem/';

function tilbake(neste, status) {
  let url;
  try {
    url = new URL(neste);
    if (!TILLATTE_DOMENER.includes(url.hostname)) throw new Error();
  } catch {
    url = new URL(STANDARD_SIDE);
  }
  url.search = '?' + status;
  url.hash = '';
  return Response.redirect(url.toString(), 303);
}

// Fjern kontrolltegn, valgfritt linjeskift, og kutt lengden
function rens(verdi, maks, linjeskift = false) {
  let s = String(verdi ?? '').replace(/\r\n?/g, '\n').trim();
  s = linjeskift ? s.replace(/[\u0000-\u0009\u000B-\u001F\u007F]/g, '')
                 : s.replace(/[\u0000-\u001F\u007F]+/g, ' ');
  return s.slice(0, maks).trim();
}

const escapeHtml = (s) =>
  s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export default {
  async fetch(request, env) {
    if (request.method !== 'POST') {
      return Response.redirect(STANDARD_SIDE, 303);
    }

    // Bare godta innsending fra egne sider
    const opphav = request.headers.get('Origin') || request.headers.get('Referer') || '';
    let opphavVert = '';
    try { opphavVert = new URL(opphav).hostname; } catch {}
    if (!TILLATTE_DOMENER.includes(opphavVert)) {
      return tilbake(STANDARD_SIDE, 'feil=1');
    }

    let skjema;
    try {
      skjema = await request.formData();
    } catch {
      return tilbake(STANDARD_SIDE, 'feil=1');
    }
    const neste = String(skjema.get('_next') || STANDARD_SIDE);

    // Skjult felt som bare roboter fyller ut: lat som alt gikk bra
    if (String(skjema.get('_honey') || '').trim() !== '') {
      return tilbake(neste, 'sendt=1');
    }

    const f = {
      navn: rens(skjema.get('navn'), 120),
      adresse: rens(skjema.get('adresse'), 200),
      postnr: rens(skjema.get('postnr'), 4),
      sted: rens(skjema.get('sted'), 100),
      telefon: rens(skjema.get('telefon'), 30),
      epost: rens(skjema.get('epost'), 200),
      kommentar: rens(skjema.get('kommentar'), 5000, true),
    };

    const gyldig =
      f.navn !== '' &&
      /^[0-9 +()\-]{5,30}$/.test(f.telefon) &&
      (f.postnr === '' || /^[0-9]{4}$/.test(f.postnr)) &&
      (f.epost === '' || /^[^\s@<>()",;]+@[^\s@<>()",;]+\.[^\s@<>()",;]{2,}$/.test(f.epost));
    if (!gyldig) {
      return tilbake(neste, 'feil=1');
    }

    const tid = new Date().toLocaleString('nb-NO', { timeZone: 'Europe/Oslo', dateStyle: 'short', timeStyle: 'short' });
    const rader = [
      ['Navn', f.navn], ['Adresse', f.adresse], ['Postnr.', f.postnr], ['Sted', f.sted],
      ['Telefon', f.telefon], ['E-post', f.epost],
    ];

    const tekst =
      'Nytt interesseskjema fra www.fgdo.no\n' + '='.repeat(40) + '\n\n' +
      rader.map(([k, v]) => (k + ':').padEnd(11) + v).join('\n') +
      '\n\nKommentar:\n' + (f.kommentar || '(ingen)') + '\n\n' + '-'.repeat(40) + '\nSendt ' + tid + '\n';

    const html =
      '<div style="font-family:Arial,sans-serif;font-size:15px;color:#333">' +
      '<h2 style="font-size:18px;margin:0 0 12px">Nytt interesseskjema fra www.fgdo.no</h2>' +
      '<table cellpadding="6" style="border-collapse:collapse">' +
      rader.map(([k, v]) =>
        `<tr><td style="font-weight:bold;border-bottom:1px solid #eee;vertical-align:top">${k}</td>` +
        `<td style="border-bottom:1px solid #eee">${escapeHtml(v) || '&ndash;'}</td></tr>`).join('') +
      '</table>' +
      '<p style="font-weight:bold;margin:16px 0 4px">Kommentar</p>' +
      `<p style="white-space:pre-wrap;margin:0">${escapeHtml(f.kommentar) || '(ingen)'}</p>` +
      `<p style="color:#888;font-size:12px;margin-top:20px">Sendt ${tid}</p></div>`;

    const melding = {
      From: env.FRA,
      To: env.TIL,
      Subject: 'Interesseskjema: ' + f.navn,
      TextBody: tekst,
      HtmlBody: html,
      Tag: 'interesseskjema',
      MessageStream: 'outbound',
    };
    if (f.epost) melding.ReplyTo = f.epost;

    try {
      const svar = await fetch('https://api.postmarkapp.com/email', {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-Postmark-Server-Token': env.POSTMARK_TOKEN,
        },
        body: JSON.stringify(melding),
      });
      const data = await svar.json().catch(() => ({}));
      if (!svar.ok || data.ErrorCode !== 0) {
        console.error('[fgdo-skjema] Postmark-feil', svar.status, data.ErrorCode, data.Message);
        return tilbake(neste, 'feil=3');
      }
    } catch (e) {
      console.error('[fgdo-skjema] Får ikke kontakt med Postmark', e && e.message);
      return tilbake(neste, 'feil=3');
    }

    return tilbake(neste, 'sendt=1');
  },
};
