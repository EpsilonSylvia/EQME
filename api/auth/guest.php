<?php

/**
 * Trying the system without signing up.
 *
 * A visitor who has not made an account still needs to be able to take
 * the listening test -- otherwise the only way to see what EqualizeME
 * does is to hand over an email address first, which is a lot to ask of
 * someone who has not yet been shown anything.
 *
 * HOW THIS WORKS, AND WHAT IT IS NOT
 * This is not a separate, account-free code path. Every endpoint in the
 * system reads $_SESSION["user_id"], and the results, recommendation and
 * second-assessment pages all build their answer from rows in
 * auditory_profiles. Writing a second path that works without either
 * would mean changing the data flow of the whole application.
 *
 * So instead there is ONE shared demo account, and this endpoint signs
 * the visitor into it. Everything downstream behaves exactly as it does
 * for a real user, because as far as it knows, it is one.
 *
 * The honest consequence, which should be stated rather than hidden: a
 * guest's results are written to the database like anyone else's, and
 * every guest shares the same account. Two people taking the test at the
 * same time would see each other's results. This is a demonstration
 * facility, not a privacy feature.
 *
 * WHAT MAKES IT BEHAVE LIKE "NO HISTORY"
 * Two things, both here:
 *
 *   1. Every time a guest session begins, the account's previous
 *      assessments are deleted. A guest never sees the results of the
 *      guest before them.
 *   2. $_SESSION["is_guest"] is set, which api/auth/me.php reports and
 *      the navigation uses to hide the Report link.
 *
 * The consent record is cleared along with the assessments, so each guest
 * is asked to accept the terms themselves. Consent inherited from a
 * stranger is not consent.
 *
 * The account cannot be logged into from the sign-in form: its password
 * is random bytes that are hashed and then discarded, so no one holds it.
 */

require_once __DIR__ . "/../session.php";
require_once __DIR__ . "/../db.php";
require_once __DIR__ . "/../csrf.php";
require_once __DIR__ . "/../errors.php";
start_secure_session();
header("Content-Type: application/json");

// .local is reserved and never routable, so this can never collide with
// a real address somebody might register.
const GUEST_EMAIL = "guest@equalizeme.local";
const GUEST_NAME = "Guest";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["error" => "Method not allowed"]);
    exit;
}

$body = json_decode(file_get_contents("php://input"), true);
csrf_verify_or_fail($body["csrf_token"] ?? null);

try {
    $pdo = get_pdo();

    $find = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $find->execute([GUEST_EMAIL]);
    $guestId = $find->fetchColumn();

    if ($guestId === false) {
        // Created on first use rather than by a migration, so that
        // deploying this needs no SQL step that someone could forget.
        // email_verified_at is set because the account never receives
        // mail and must not be held at the verification gate.
        $unusable = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $create = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash, email_verified_at)
             VALUES (?, ?, ?, NOW())"
        );
        $create->execute([GUEST_NAME, GUEST_EMAIL, $unusable]);
        $guestId = (int)$pdo->lastInsertId();
    }

    $guestId = (int)$guestId;

    // A clean slate for this visitor. Deliberately before the session is
    // granted: if either statement fails the exception is caught below
    // and nobody is signed in holding someone else's results.
    $pdo->prepare("DELETE FROM auditory_profiles WHERE user_id = ?")
        ->execute([$guestId]);
    $pdo->prepare("UPDATE users SET terms_accepted_at = NULL WHERE id = ?")
        ->execute([$guestId]);

    // The same function every real sign-in goes through, so the session
    // id is regenerated here exactly as it is there.
    complete_login($guestId);
    $_SESSION["is_guest"] = true;

    echo json_encode(["status" => "ok", "guest" => true]);

} catch (Throwable $e) {
    fail_with_log("guest sign-in", $e);
}
