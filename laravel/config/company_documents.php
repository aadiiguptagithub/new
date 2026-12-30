<?php

return [
    'scanner' => env('COMPANY_SCAN_EXECUTABLE'),
    'definitions' => env('COMPANY_SCAN_DEFINITIONS'),
    'max_signature_age_hours' => env('COMPANY_SCAN_MAX_AGE_HOURS', 96),
    // true: no upload without a working scanner. false: uploads without one. Not set: a server that has no scanner at
    // all (ordinary web hosting) takes files after strict checks of their contents and shows them as not virus-scanned;
    // a scanner that is set up but broken or out of date still stops uploads.
    'required' => env('COMPANY_SCAN_REQUIRED'),
];
