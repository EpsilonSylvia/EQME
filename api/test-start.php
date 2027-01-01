<?php

/**
 * Begin a listening test.
 *
 * Replaces /api/dsp/adaptive/start on the Flask service.
 *
 * There is no user_id in the request and no way to put one there. The old
 * service took the id it was given, which is why api/dsp.php had to exist
 * to overwrite it. Running in PHP, the session already knows who this is —
 * the class of bug the proxy was built to prevent is now unreachable
 * rather than merely guarded against.
 */

require_once __DIR__ . "/session.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/pre_quiz.php";
require_once __DIR__ . "/adaptive_test.php";
require_once __DIR__ . "/apparatus.php";
require_once __DIR__ . "/quiz_record.php";
require_once __DIR__ . "/ab_order.php";
require_once __DIR__ . "/consistency.php";
require_once __DIR__ . "/audio_samples.php";
start_secure_session();
header("Content-Type: application/json");

if (!isset($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode(["error" => "Not logged in"]);
    exit;
}

$body = json_decode(file_get_contents("php://input"), true);
csrf_verify_or_fail($body["csrf_token"] ?? null);

// The answers are worth a starting guess, never a conclusion. Anything
// unrecognised is skipped rather than rejected — a partial quiz gives a
// weaker seed, which is the correct consequence, not an error.
$seed = null;
if (!empty($body["quiz"]) && is_array($body["quiz"])) {
    $seed = quiz_score_answers($body["quiz"]);
}

// Held for the duration of the test and written with the result. Not passed
// into at_start_session(): the algorithm never reads it, and putting it in
// that session structure would change what tests/compare_with_python.php
// verifies for the sake of a value nothing computes with.
apparatus_remember($body["apparatus"] ?? null);

// Same reasoning, same lifetime. The answers shaped the seed above and were
// then dropped; keeping them turns this test into a labelled example once
// the result is known.
quiz_record_remember($body["quiz"] ?? null, $seed);

$pair = at_start_session($seed);

if ($pair === null) {
    http_response_code(500);
    echo json_encode(["error" => "Could not start the test."]);
    exit;
}

// A fresh test gets a fresh set of coin flips.
ab_order_forget();

// Keep the opening comparison so it can be asked again at the end. Stored
// as the algorithm built it -- A is the low setting -- before ab_order
// decides which side it is shown on below, so the replay can be
// randomised independently of the original.
consistency_remember_pair($pair);

// The algorithm picks which sample; the database says where it is and what
// it is called. Added here rather than inside at_next_pair() so that file
// keeps matching the Python it was ported from.
//
// ab_order_present() is the outermost wrapper for the same reason: the
// algorithm builds A as the low setting and B as the high one, and that
// convention is what the golden vectors check. Which of the two the
// listener is actually shown first is a presentation decision, so it is
// made here, at the boundary, and undone at the boundary in test-answer.php.
echo json_encode(ab_order_present(as_decorate_pair_safely($pair)));
