<?php

// Extra question forms reuse reviewed answers from faq.php. This expands wording
// coverage without inventing system facts or database values.
$sourceAliases = require __DIR__.'/question-aliases.php';
$cebuanoPattern = '/^(?:unsa|unsay|unsaon|asa|kinsa|pwede|ngano|giunsa|gi |pareho|dili|wala|na |kinahanglan|makabalo|pasabot|apil)/iu';
$variants = [];
$nextId = 120;

foreach ($sourceAliases as $sourceId => $phrases) {
    $english = null;
    $cebuano = null;
    foreach ($phrases as $phrase) {
        if (preg_match($cebuanoPattern, $phrase)) {
            $cebuano ??= $phrase;
        } else {
            $english ??= $phrase;
        }
    }

    if (! $english || ! $cebuano) {
        throw new RuntimeException("Missing reviewed English/Bisaya question pair for FAQ {$sourceId}.");
    }

    $variants[$nextId++] = [$sourceId, $english, $cebuano];
}

$extra = [
    1 => ['What does RBIM help residents and staff manage?', 'Unsay matabangan sa RBIM nga dumalahan sa residents ug staff?'],
    2 => ['Which tasks can RBIM users complete online?', 'Unsang mga buluhaton ang mahimo online sa mga tiggamit sa RBIM?'],
    3 => ['Who is eligible to use an RBIM account?', 'Kinsa ang kwalipikado mogamit og RBIM account?'],
    4 => ['Which actions depend on whether the user is a resident, barangay staff, or DILG staff?', 'Unsang mga aksyon ang magdepende kon resident, barangay staff o DILG staff ang user?'],
    5 => ['Does the configured directory cover all barangays in Tomas Oppus?', 'Apil ba sa configured directory ang tanang barangay sa Tomas Oppus?'],
    6 => ['Where do new users go to sign up?', 'Asa moadto ang bag-ong user aron magparehistro?'],
    7 => ['What is the password recovery route?', 'Unsa ang paagi sa pag-recover sa nakalimtang password?'],
    8 => ['How does a resident start an RBIM account application?', 'Unsaon pagsugod sa resident sa aplikasyon sa RBIM account?'],
    9 => ['How can an applicant check the account review result?', 'Unsaon sa aplikante pagsusi sa resulta sa account review?'],
    10 => ['Where in the portal do I begin a barangay document request?', 'Asa sa portal magsugod sa request og barangay document?'],
    11 => ['What official barangay documents does RBIM let residents request?', 'Unsang opisyal nga barangay documents ang ma-request sa residents pinaagi sa RBIM?'],
    12 => ['How do I follow the processing progress of a document request?', 'Unsaon nako pagsubay sa pagproseso sa document request?'],
];

foreach ($extra as $sourceId => [$english, $cebuano]) {
    $variants[$nextId++] = [$sourceId, $english, $cebuano];
}

return $variants;
