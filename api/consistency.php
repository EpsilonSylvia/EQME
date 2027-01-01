<?php

/**
 * One comparison, asked twice, to find out whether the answers mean
 * anything.
 *
 * THE PROBLEM
 *
 * at_confidence_score() measures how narrow the surviving interval is:
 *
 *     $score = 100 * (1 - $average / AT_MAX_UNCERTAINTY_DB);
 *
 * That number is decided before the listener arrives. Four halvings of a
 * range always end at the same width, so everyone who finishes the test
 * scores within a point or two of everyone else -- the careful listener
 * and the one clicking A repeatedly to get to the results come out alike.
 * It reports the geometric precision of the search and calls it
 * confidence, and those two things differ exactly when an answer was
 * wrong, which is the only time anyone needs them to differ.
 *
 * It also made the longitudinal weighting meaningless. pp_build() weights
 * each past assessment by confidence x recency, and a term that is the
 * same for everybody is not a weight.
 *
 * WHAT THIS ADDS
 *
 * The first comparison of the test is replayed as an eleventh question.
 * It is the widest one -- the interval has not been narrowed yet, so the
 * two versions are further apart than at any later point. A listener who
 * cannot reproduce their own judgement on the most audible comparison in
 * the test was not reliably hearing the finer ones either, whatever the
 * interval width says.
 *
 * It is deliberately indistinguishable from a normal question. The
 * progress line says "Question 11 of 11" and nothing marks it as a check,
 * because a listener told they are being tested for consistency would try
 * to remember their earlier answer instead of listening -- which measures
 * memory rather than hearing.
 *
 * And it composes with api/ab_order.php in a way that matters: the sides
 * are randomised again on the replay, so someone who simply clicks the
 * left button every time has a 50% chance of being caught rather than
 * appearing perfectly consistent.
 *
 * WHAT IT CANNOT DO
 *
 * One trial yields one bit. This separates "reproduced the easiest
 * judgement" from "did not" and no more; it cannot grade reliability, and
 * a listener can fail it by chance. Three catch trials would support a
 * real estimate, at the cost of three questions out of eleven. One is the
 * compromise, and the factor below is coarse because the evidence is.
 *
 * Kept out of adaptive_test.php for the reason apparatus.php and
 * ab_order.php are: tests/compare_with_python.php verifies that file
 * against the retired Python implementation, and at_confidence_score()
 * still returns exactly what Python returned. What changes is what gets
 * saved -- precision, multiplied by this.
 */

// py_round() and AT_CONFIDENCE_DECIMALS. Both callers already load these
// first, so this changes nothing at runtime -- it is here so the file
// states its own dependencies rather than relying on include order.
require_once __DIR__ . "/numeric.php";
require_once __DIR__ . "/adaptive_test.php";

const CONSISTENCY_SESSION_KEY = "_test_consistency";

// Reproduced the judgement: nothing is deducted. The interval width is
// then an honest account of what the test established.
const CONSISTENCY_AGREED_FACTOR = 1.0;

// Did not reproduce it. On the evidence, this listener was close to
// guessing on the widest comparison in the test, so the precision figure
// overstates what was learned. 0.55 is a judgement call, not a
// measurement -- it is roughly "treat this as about half a test" -- and
// one trial does not support a finer number than that.
const CONSISTENCY_DISAGREED_FACTOR = 0.55;


/**
 * Keep the opening comparison so it can be asked again at the end.
 *
 * Called from test-start.php with the pair as the algorithm built it --
 * A is the low setting -- before ab_order.php decides which side the
 * listener sees it on. Storing the internal form is what lets the replay
 * be randomised independently of the original.
 */
function consistency_remember_pair($pair) {
    if (!is_array($pair) || !isset($pair["A"], $pair["B"])) {
        consistency_forget();
        return;
    }

    $_SESSION[CONSISTENCY_SESSION_KEY] = [
        "pair" => $pair,
        "answer" => null,
        "asked" => false,
        "held" => null,
        "final" => null,
    ];
}


/**
 * Record what they chose the first time.
 *
 * The side here is internal -- already translated back by
 * ab_order_resolve() -- so the comparison at the end is between two
 * judgements about sound, not between two button positions.
 *
 * Only the first answer is kept; later calls are ignored, which is what
 * makes this safe to call on every answer without the caller counting.
 */
function consistency_remember_answer($side) {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY] ?? null;
    if (!$state || $state["answer"] !== null) {
        return;
    }
    if ($side !== "A" && $side !== "B") {
        return;
    }

    $_SESSION[CONSISTENCY_SESSION_KEY]["answer"] = $side;
}


/** Is the replay on screen, waiting to be answered? */
function consistency_is_awaiting() {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY] ?? null;
    return (bool)($state && $state["asked"] && $state["final"] === null);
}


/**
 * The adjusted result, once the replay has been answered.
 *
 * Needed for the retry path. When the database write fails the browser
 * sends the answer again, at_record_answer() replies "Test already
 * complete" with the unmodified result, and saving that would quietly
 * store the precision figure with no reliability applied -- the right
 * profile with the wrong confidence, and nothing reporting an error.
 *
 * That is not hypothetical. The comment in test-answer.php about two
 * copies of the finished payload drifting apart describes this exact
 * failure happening once already.
 *
 * Kept until the save succeeds, which is when consistency_forget() runs.
 */
function consistency_final() {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY] ?? null;
    return $state["final"] ?? null;
}


/**
 * Can the replay be asked at all?
 *
 * No, if the opening pair was never recorded -- a session that began
 * before this existed, or one restored oddly. The test then finishes as
 * it always did, with the precision figure unmodified. Inventing a
 * reliability factor with no trial behind it would be worse than not
 * having one.
 */
function consistency_can_ask() {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY] ?? null;
    return (bool)($state && !$state["asked"] && $state["answer"] !== null
        && is_array($state["pair"]));
}


/**
 * Park the finished result and hand back the replay to ask instead.
 *
 * The result is held in the session rather than returned, because the
 * test is not over until the replay is answered and a half-saved
 * assessment is worse than a slightly longer one.
 *
 * The question numbers are rewritten so the listener sees "Question 11 of
 * 11" rather than the "Question 1 of 10" this pair carried the first time
 * round, which would give the game away.
 */
function consistency_begin($result) {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY];
    $pair = $state["pair"];

    $total = (int)($pair["totalQuestions"] ?? 10) + 1;

    $pair["question"] = $total;
    $pair["totalQuestions"] = $total;
    $pair["round"] = 1;
    $pair["totalRoundsForParam"] = 1;
    $pair["paramNumber"] = 1;
    $pair["totalParams"] = 1;
    $pair["done"] = false;

    // Nothing follows this one, so there is nothing to prefetch. Leaving a
    // stale nextSamplePath would have the browser download a track it will
    // never play.
    unset($pair["nextSamplePath"]);

    $_SESSION[CONSISTENCY_SESSION_KEY]["asked"] = true;
    $_SESSION[CONSISTENCY_SESSION_KEY]["held"] = $result;

    return $pair;
}


/**
 * Take the replay's answer and give back the finished result.
 *
 * Returns the held result with its confidence adjusted, plus a
 * "consistent" flag so the rest of the system can say why the number is
 * what it is rather than presenting it as arriving from nowhere.
 */
function consistency_finish($side) {
    $state = $_SESSION[CONSISTENCY_SESSION_KEY];
    $result = $state["held"];
    $agreed = ($side === $state["answer"]);

    $factor = $agreed ? CONSISTENCY_AGREED_FACTOR : CONSISTENCY_DISAGREED_FACTOR;

    if (isset($result["confidence"]) && is_numeric($result["confidence"])) {
        $result["confidence"] = py_round(
            (float)$result["confidence"] * $factor, AT_CONFIDENCE_DECIMALS);
    }

    $result["consistent"] = $agreed;

    // Held rather than discarded, so a retry after a failed save gets this
    // copy and not the unadjusted one. See consistency_final().
    $_SESSION[CONSISTENCY_SESSION_KEY]["final"] = $result;

    return $result;
}


function consistency_forget() {
    unset($_SESSION[CONSISTENCY_SESSION_KEY]);
}
