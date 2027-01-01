<?php

/**
 * Record one A/B answer, and either hand back the next pair or finish.
 *
 * Replaces /api/dsp/adaptive/answer on the Flask service.
 *
 * On the last answer this also writes the completed profile into
 * auditory_profiles — appended as history, never overwriting what came
 * before, because every sitting is evidence towards one evolving target.
 */

require_once __DIR__ . "/session.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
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

// The listener clicked one of two buttons. Which setting that button was
// carrying was decided server-side when the pair was sent, so it is
// translated back here -- before the algorithm sees it, and in the one
// place the browser's answer enters the system.
$side = ab_order_resolve($body["preferred"] ?? null);

if (consistency_is_awaiting()) {
    // This is the replay of the opening comparison, not an eleventh step
    // of the search. The algorithm has already finished and must not be
    // handed another answer; what this decides is how much the result it
    // produced is worth.
    $result = consistency_finish($side);
} else {
    $result = at_record_answer($side);

    // Ignored after the first answer, so there is no counting to do here.
    consistency_remember_answer($side);

    // A retry after a failed save lands here: the algorithm replies "Test
    // already complete" with the unadjusted result, and saving that would
    // store the right profile with a confidence that never had the
    // reliability factor applied.
    $adjusted = consistency_final();
    if ($adjusted !== null && !empty($result["done"])) {
        $result = $adjusted;
    }
}

// An error with no result is a real rejection: no session, or a side that
// is neither A nor B.
if (isset($result["error"]) && empty($result["done"])) {
    http_response_code(400);
    echo json_encode($result);
    exit;
}

// Ten answers are in and the replay has not been asked yet. Hold the
// result and ask it, rather than finishing here -- the saved confidence
// is supposed to reflect whether these answers were reproducible, and
// that is not known until this question is answered.
if (!empty($result["done"]) && isset($result["profile"]) && consistency_can_ask()) {
    // Wrapped in {done, next}, which is the shape every other mid-test
    // answer returns and the only shape the browser reads -- it takes
    // data.next and renders that. Returned bare, as this was at first,
    // data.next is undefined, renderPair() throws on it, and the test
    // dies at the last question with the result still unsaved.
    echo json_encode(ab_order_present(as_decorate_pair_safely([
        "done" => false,
        "next" => consistency_begin($result),
    ])));
    exit;
}

// An error WITH a finished result means "you already finished this" —
// which happens when the save below failed and the user tried again. That
// is a retry, not a failure, so it carries on to the save.

if (!empty($result["done"]) && isset($result["profile"])) {
    try {
        $profile = (array)$result["profile"];
        $pdo = get_pdo();

        // A plain INSERT, deliberately. The unique index on user_id was
        // dropped so this table could become an append-only history; with
        // it still in place this would throw on anyone's second test.
        $pdo->prepare(
            "INSERT INTO auditory_profiles
                 (user_id, bass_gain, treble_gain, presence_gain,
                  confidence_score, consistent, apparatus,
                  quiz_answers, quiz_seed)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $_SESSION["user_id"],
            $profile["bassGain"],
            $profile["trebleGain"],
            $profile["presenceGain"],
            $result["confidence"] ?? null,
            // Whether the replayed opening comparison was answered the
            // same way. Null, not 0, when no replay was asked -- a test
            // that was never checked is not a test that failed the check,
            // and defaulting it would understate the figure the
            // evaluation reports.
            isset($result["consistent"]) ? (int)$result["consistent"] : null,
            // Whatever they said they were wearing when the test began.
            // Null if they were not asked or gave an answer we do not
            // recognise — an honest blank beats a guessed default.
            apparatus_for_this_test(),
            // The written answers, and the starting estimate they produced.
            // This row is now a labelled example: these answers led to
            // these three measured gains. Null for a test started without
            // a quiz, which is a real case and not the same as an empty one.
            quiz_record_answers_json(),
            quiz_record_seed_json(),
        ]);

        // The test is over; leaving its state behind would let a refresh
        // save the same result twice.
        at_clear_session();
        apparatus_forget();
        quiz_record_forget();
        ab_order_forget();
        consistency_forget();

        // On a retry this still says "Test already complete", which was
        // true a moment ago and is not any more — the save just succeeded.
        // Leaving it would send the browser down its error branch and the
        // user would never see their results, having actually got them.
        unset($result["error"]);
    } catch (PDOException $e) {
        error_log("test-answer.php: " . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            "error" => "Your answers were fine, but the profile could not be "
                . "saved. Try answering once more — your place in the test is "
                . "kept, so nothing is lost.",
        ]);
        exit;
    }
}

// Adds samplePath and sampleLabel when this response carries a next pair.
// A finished result has no "sample" and passes through unchanged.
//
// ab_order_present() wraps it for the same reason as in test-start.php, and
// recurses into "next" itself: the following pair needs its own coin flip,
// and it needs to be flipped after the decoration rather than before.
echo json_encode(ab_order_present(as_decorate_pair_safely($result)));
