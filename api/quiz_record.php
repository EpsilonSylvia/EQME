<?php

/**
 * The pre-assessment answers, held from the start of a test to its end.
 *
 * The answers arrive at test-start.php, are scored into a starting estimate,
 * and were then dropped. The estimate survived; the answers did not. So the
 * system has never been able to say which written answers actually predict
 * which measured preference -- the pairing was destroyed at the moment it
 * was created.
 *
 * This holds them for the duration of the test so they can be written with
 * the result, which turns every completed assessment into one labelled
 * example: six answers in, three measured gains out.
 *
 * Recorded, not acted upon. Nothing in the scoring reads these back. The
 * starting estimate still comes from quiz_score_answers() and the hand-
 * written weights, exactly as before. Saying that plainly matters, because
 * a column that looks like it feeds the model but does not is precisely the
 * kind of thing that gets described wrongly in a paper.
 *
 * Kept out of the adaptive test's own session array for the same reason
 * apparatus.php is: api/adaptive_test.php is covered by
 * tests/compare_with_python.php, which compares its session structure
 * against the retired Python implementation. Adding a field there to carry
 * something the algorithm never reads would change what that suite
 * verifies, for no benefit.
 */

require_once __DIR__ . "/pre_quiz.php";

const QUIZ_RECORD_ANSWERS_KEY = "_test_quiz_answers";
const QUIZ_RECORD_SEED_KEY = "_test_quiz_seed";

/**
 * Keep only answers to questions that exist, as strings.
 *
 * The same shape quiz_score_answers() scores, filtered the same way, so the
 * stored row cannot disagree with the estimate the test actually ran on. An
 * unrecognised question id is dropped rather than stored: it contributed
 * nothing to the seed, so recording it would describe an input the result
 * does not reflect.
 *
 * The option value itself is stored unvalidated. quiz_find_option() already
 * ignores anything it does not recognise, and knowing that someone's
 * browser sent a value we do not offer is worth more in the data than a
 * blank is.
 */
function quiz_record_normalise($answers) {
    if (!is_array($answers)) {
        return null;
    }

    $clean = [];
    foreach (quiz_questions() as $question) {
        $submitted = $answers[$question["id"]] ?? null;
        if (is_string($submitted)) {
            $clean[$question["id"]] = $submitted;
        }
    }

    // No recognised answers at all is not an empty quiz, it is a test that
    // was started without one. Null says so; {} would claim they answered
    // nothing, which is a different thing.
    return $clean === [] ? null : $clean;
}


/**
 * Hold the answers, and the estimate they produced, until the test ends.
 *
 * The seed is passed in rather than recomputed here so that what is stored
 * is demonstrably the seed the test ran on, not a second call that happens
 * to agree with it today.
 */
function quiz_record_remember($answers, $seed) {
    $_SESSION[QUIZ_RECORD_ANSWERS_KEY] = quiz_record_normalise($answers);
    $_SESSION[QUIZ_RECORD_SEED_KEY] = is_array($seed) ? $seed : null;
}


/**
 * JSON for the database column, or null when there is nothing to record.
 *
 * Encoding here rather than at the call site keeps the "null means not
 * captured" rule in one place: a test taken before this existed, or one
 * started without a quiz, writes a real SQL NULL rather than the four
 * characters "null".
 */
function quiz_record_answers_json() {
    $answers = $_SESSION[QUIZ_RECORD_ANSWERS_KEY] ?? null;
    return $answers === null ? null : json_encode($answers);
}


function quiz_record_seed_json() {
    $seed = $_SESSION[QUIZ_RECORD_SEED_KEY] ?? null;
    return $seed === null ? null : json_encode($seed);
}


function quiz_record_forget() {
    unset($_SESSION[QUIZ_RECORD_ANSWERS_KEY], $_SESSION[QUIZ_RECORD_SEED_KEY]);
}
