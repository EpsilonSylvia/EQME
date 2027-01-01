<?php

/**
 * Which of the two samples the listener hears as "A".
 *
 * THE PROBLEM THIS FIXES
 *
 * at_current_pair() builds A from the low end of the surviving range and B
 * from the high end, every question, all ten of them. The comment there
 * says so outright, and the narrowing depends on it.
 *
 * That makes the test consistently decodable in a way it should not be.
 * Listeners in paired comparison show position bias -- a tendency to favour
 * the first thing heard, or the second -- and when one position always
 * carries more of the band being tested, that bias does not average out
 * across ten questions. It pushes every band, in every test, the same
 * direction. The result is not noisier, it is skewed, and nothing
 * downstream can detect or correct it.
 *
 * The paper calls this a blind A/B assessment. The equalisation is hidden
 * and the levels are matched, so two of the three things that have to be
 * blinded are. Position is the third.
 *
 * WHY IT LIVES HERE AND NOT IN THE ALGORITHM
 *
 * The obvious fix is to randomise inside at_current_pair(). That would
 * break tests/compare_with_python.php, which checks the content of A and B
 * at every step against the retired Python implementation -- and it would
 * break it for a bad reason, since the algorithm's behaviour would not have
 * changed at all.
 *
 * So the algorithm keeps its convention: internally, A is always the low
 * setting. What varies is which of the two the listener is shown as "A",
 * and that is a presentation decision. It is applied at the HTTP boundary
 * on the way out and undone at the HTTP boundary on the way in, so
 * adaptive_test.php never sees it and the golden vectors still mean what
 * they meant.
 *
 * The coin flip is server-side. The browser is told nothing beyond which
 * two settings to play, so a listener cannot learn the convention and the
 * mapping cannot be read out of the page.
 */

const AB_ORDER_SESSION_KEY = "_ab_display_order";

/**
 * Was the internal low setting shown on the left-hand button this round?
 *
 * One flag, overwritten each time a pair is sent, because exactly one pair
 * is ever outstanding. Keeping a history would be state nothing reads.
 */
function ab_order_swapped() {
    return !empty($_SESSION[AB_ORDER_SESSION_KEY]);
}


/**
 * Put a pair in front of the listener, deciding the order as we go.
 *
 * Takes the response as it is about to be encoded, not the raw pair, so it
 * can be the outermost wrapper at the call site -- after the sample path
 * and label have been attached.
 *
 * A finished result has no A and no B and passes straight through. So does
 * an error. Both are shapes this is handed in normal operation, and
 * neither should be treated as a missing pair.
 */
function ab_order_present($payload) {
    if (!is_array($payload)) {
        return $payload;
    }

    // test-answer.php wraps the following pair under "next".
    if (isset($payload["next"]) && is_array($payload["next"])) {
        $payload["next"] = ab_order_present($payload["next"]);
        return $payload;
    }

    if (!isset($payload["A"], $payload["B"])) {
        return $payload;
    }

    // random_int, not rand or mt_rand. This decides what a listener hears
    // and therefore what the measurement says; a predictable sequence is a
    // confound of exactly the kind this file exists to remove.
    $swap = random_int(0, 1) === 1;
    $_SESSION[AB_ORDER_SESSION_KEY] = $swap;

    if ($swap) {
        [$payload["A"], $payload["B"]] = [$payload["B"], $payload["A"]];
    }

    return $payload;
}


/**
 * Translate the side the listener clicked back to the side the algorithm
 * means by it.
 *
 * Anything that is not "A" or "B" is handed back untouched so that
 * at_record_answer() stays the single place that decides what a valid side
 * is, and keeps producing its own error message for one that is not.
 *
 * With no mapping stored -- a session that predates this, or a request
 * arriving out of order -- nothing is swapped. That reproduces the old
 * behaviour rather than inventing a coin flip after the fact, which would
 * silently record the opposite of what the listener chose.
 */
function ab_order_resolve($displayed) {
    if ($displayed !== "A" && $displayed !== "B") {
        return $displayed;
    }

    if (!ab_order_swapped()) {
        return $displayed;
    }

    return $displayed === "A" ? "B" : "A";
}


function ab_order_forget() {
    unset($_SESSION[AB_ORDER_SESSION_KEY]);
}
