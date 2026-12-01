<?php

/**
 * The licence panel's PUBLIC key (PEM, ECDSA P-256), as a CODE constant - never a setting, never the database.
 *
 * Empty = licensing is OFF: nothing in the system checks, banners or restricts anything (this is how a hotel that is
 * not on a licence runs). To switch licensing on for a build, paste the panel's public key between the quotes below
 * AND set LICENCE_TENANT (and LICENCE_URL, LICENCE_KEY) in that host's .env. A public key is safe to commit.
 */
if (!defined('RH_LICENCE_PUBLIC_KEY')) {
    // MSP licence panel signing key, created 2026-12-02 on the panel's Signing key page (the 2026-11-07 key was
    // lost on the panel server; owner chose a new key). Hotels on the old key reject answers signed with this one.
    define('RH_LICENCE_PUBLIC_KEY', "-----BEGIN PUBLIC KEY-----\n"
        . "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEEvEH5QlmRq0arwbClIaNwMifeT3l\n"
        . "yyaeCew9ePkW/gnTyNNE5JxTA7vslVvFwBkB3C0tbkL8XfuOBvixizctwg==\n"
        . "-----END PUBLIC KEY-----\n");
}
