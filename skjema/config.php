<?php
/**
 * Innstillinger for interesseskjemaet.
 * Fyll inn verdiene merket med  <-- FYLL INN
 * Serveradresse og port står i Uniweb-kontrollpanelet under e-post
 * (eller i oppsettet for e-postprogrammet ditt: "utgående server / SMTP").
 */

date_default_timezone_set('Europe/Oslo');

return [
    // Hvem som skal motta skjemaene
    'mottaker' => 'it-arild@fgdo.no',

    // Uniweb SMTP (utgående e-post)
    'smtp' => [
        'server'      => 'mail.uniweb.no',   // <-- FYLL INN, f.eks. smtp.uniweb.no
        'port'        => 587,                        // 465 = SSL, 587 = STARTTLS
        'sikkerhet'   => 'tls',                      // 'ssl' for port 465, 'tls' for port 587
        'brukernavn'  => 'skjema@fgdo.no',       // hele e-postadressen
        'passord'     => '!Ferox331q2w3e',              // <-- FYLL INN
        'fra_adresse' => 'skjema@fgdo.no',       // må være en konto hos Uniweb
        'fra_navn'    => 'Interesseskjema',
    ],

    // Sider som får lov til å sende inn skjemaet
    'tillatte_domener' => ['www.fgdo.no', 'fgdo.no'],

    // Hit sendes besøkende hvis noe er galt med returadressen
    'standard_side' => 'https://www.fgdo.no/nyttmedlem/',

    // Maks antall innsendinger fra samme IP-adresse per time
    'maks_per_time' => 2,
];
