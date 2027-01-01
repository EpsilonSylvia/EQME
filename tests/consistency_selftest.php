<?php

/**
 * Proves the replayed comparison changes the confidence, and only when it
 * should.
 *
 *     php tests/consistency_selftest.php
 *
 * api/consistency.php exists because at_confidence_score() is decided by
 * the number of questions rather than by the listener, so everyone who
 * finishes scores about the same. Replaying the opening comparison is
 * what separates a listener who reproduced their own judgement from one
 * who did not.
 *
 * The checks below are aimed at the ways that can go wrong quietly:
 * a factor applied to the wrong answer, a replay offered when there is
 * nothing to replay, and -- the one that has bitten this file's
 * neighbours before -- a retry after a failed save writing the number
 * from before the adjustment.
 */

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$_SESSION = [];
require_once __DIR__ . "/../api/numeric.php";
require_once __DIR__ . "/../api/adaptive_test.php";
require_once __DIR__ . "/../api/consistency.php";

$failures = 0;
$checks = 0;

function check($label, $got, $want) {
    global $failures, $checks;
    $checks++;
    if ($got === $want) {
        return true;
    }
    $failures++;
    printf("  FAIL  %s\n        got  %s\n        want %s\n",
        $label, json_encode($got), json_encode($want));
    return false;
}

/** A finished result, shaped the way at_completed_result() shapes one. */
function finished($confidence = 80.0) {
    return [
        "done" => true,
        "profile" => ["bassGain" => 1.5, "trebleGain" => 0.0, "presenceGain" => -0.5],
        "confidence" => $confidence,
        "precision" => ["bassGain" => 0.4],
    ];
}

function opening() {
    return [
        "done" => false,
        "param" => "bassGain",
        "question" => 1,
        "totalQuestions" => 10,
        "round" => 1,
        "totalRoundsForParam" => 4,
        "A" => ["bassGain" => -3.0],
        "B" => ["bassGain" => 3.0],
        "sample" => "sample1.wav",
        "nextSamplePath" => "data/audio/samples/sample2.mp3",
    ];
}


/* ───────────────── 1. the factor follows the judgement ────────────────── */

echo "The replay decides the confidence\n";

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
consistency_begin(finished(80.0));
$same = consistency_finish("A");
check("reproducing the judgement keeps the figure", $same["confidence"], 80.0);
check("and records that it was reproduced", $same["consistent"], true);

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
consistency_begin(finished(80.0));
$diff = consistency_finish("B");
check("failing to reproduce it lowers the figure", $diff["confidence"], 44.0);
check("and records that it was not", $diff["consistent"], false);

// The profile is a measurement; reliability is a statement about how much
// that measurement is worth. Scaling the gains would be answering a
// different question from the one the listener was asked.
check("the profile itself is untouched", $diff["profile"], finished()["profile"]);
check("so is the precision", $diff["precision"], finished()["precision"]);


/* ───────────────── 2. only the first answer counts ────────────────────── */

echo "\nThe judgement compared against is the first one\n";

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
consistency_remember_answer("B");   // a later answer must not overwrite it
consistency_remember_answer("B");
consistency_begin(finished(80.0));
check("later answers do not overwrite the first",
    consistency_finish("A")["consistent"], true);


/* ─────────────── 3. the replay is a real eleventh question ────────────── */

echo "\nThe replay is indistinguishable from a normal question\n";

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
$pair = consistency_begin(finished());

check("it is numbered last, not first", $pair["question"], 11);
check("out of eleven", $pair["totalQuestions"], 11);
check("it does not announce itself as finished", $pair["done"], false);

// Same two settings, or it is not a replay of anything.
check("the settings are the ones asked the first time", $pair["A"], opening()["A"]);
check("both of them", $pair["B"], opening()["B"]);
check("and the same track", $pair["sample"], opening()["sample"]);

// Nothing follows, so prefetching the next track would download a file
// that is never played.
check("nothing is queued after it", isset($pair["nextSamplePath"]), false);


/* ──────────────── 4. refusing to ask when it cannot ───────────────────── */

echo "\nIt does not invent a trial it never ran\n";

$_SESSION = [];
check("no opening pair means no replay", consistency_can_ask(), false);

$_SESSION = [];
consistency_remember_pair(opening());
check("an unanswered opening pair is not enough", consistency_can_ask(), false);

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
check("a pair and an answer is enough", consistency_can_ask(), true);
consistency_begin(finished());
check("but only once", consistency_can_ask(), false);

// A malformed pair must disable the replay rather than half-store it.
$_SESSION = [];
consistency_remember_pair(["done" => true]);
consistency_remember_answer("A");
check("a pair with no sides is refused", consistency_can_ask(), false);

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("C");
check("an invalid side is not recorded as an answer", consistency_can_ask(), false);


/* ──────── 5. the retry path, which is where this went wrong before ────── */

echo "\nA retry after a failed save keeps the adjusted figure\n";

$_SESSION = [];
consistency_remember_pair(opening());
consistency_remember_answer("A");
consistency_begin(finished(80.0));

check("nothing is final before the replay is answered",
    consistency_final(), null);
check("and the replay is awaited", consistency_is_awaiting(), true);

consistency_finish("B");

check("the replay is no longer awaited", consistency_is_awaiting(), false);

// This is the check that matters. The save failed, the browser sent the
// answer again, and what gets written must be the lowered figure.
$retry = consistency_final();
check("the adjusted result survives for the retry", $retry["confidence"], 44.0);
check("with its flag intact", $retry["consistent"], false);

consistency_forget();
check("and is gone once the save succeeds", consistency_final(), null);


/* ─────────────────────────── result ───────────────────────────────────── */

echo "\n";
if ($failures === 0) {
    echo "All {$checks} checks passed.\n";
    exit(0);
}

echo "{$failures} of {$checks} checks FAILED.\n";
exit(1);
