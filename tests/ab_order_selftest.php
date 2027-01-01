<?php

/**
 * Proves the A/B display order is random on the way out and undone on the
 * way back in.
 *
 *     php tests/ab_order_selftest.php
 *
 * api/ab_order.php exists because at_current_pair() builds A from the low
 * end of the range and B from the high end, every question. A listener who
 * leans toward one button rather than one sound therefore pushes every band
 * the same direction, and nothing downstream can tell.
 *
 * Two properties have to hold, and they pull against each other:
 *
 *   1. What the listener is shown is unpredictable.
 *   2. What the algorithm records is exactly what the listener meant.
 *
 * Get the first without the second and the test is randomised and wrong,
 * which is worse than ordered and biased, because it looks fine. Every
 * check below is aimed at one or the other.
 */

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

// ab_order.php only ever touches one $_SESSION key, so a plain array stands
// in for a session perfectly. Same approach as compare_with_python.php.
$_SESSION = [];
require_once __DIR__ . "/../api/ab_order.php";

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

/** A pair shaped the way at_current_pair() shapes one. */
function pair($low, $high) {
    return [
        "done" => false,
        "param" => "bassGain",
        "A" => ["bassGain" => $low],
        "B" => ["bassGain" => $high],
        "sample" => "sample1.wav",
    ];
}


/* ───────────────────── 1. the round trip, which is the point ──────────── */

echo "A listener's choice survives the swap\n";

$roundTripOk = true;
for ($i = 0; $i < 400; $i++) {
    $_SESSION = [];

    $shown = ab_order_present(pair(-3.0, 3.0));

    // The listener decides by sound, not by label: they want the quieter
    // bass, so they click whichever button is carrying -3.0.
    $clicked = $shown["A"]["bassGain"] === -3.0 ? "A" : "B";

    // Whatever they clicked, the algorithm must be told "A", because A is
    // what it calls the low end.
    if (ab_order_resolve($clicked) !== "A") {
        $roundTripOk = false;
        break;
    }
}
check("preferring the low setting always resolves to A", $roundTripOk, true);

$roundTripOk = true;
for ($i = 0; $i < 400; $i++) {
    $_SESSION = [];
    $shown = ab_order_present(pair(-3.0, 3.0));
    $clicked = $shown["A"]["bassGain"] === 3.0 ? "A" : "B";
    if (ab_order_resolve($clicked) !== "B") {
        $roundTripOk = false;
        break;
    }
}
check("preferring the high setting always resolves to B", $roundTripOk, true);


/* ──────────────────────── 2. it is actually random ────────────────────── */

echo "\nThe order is unpredictable\n";

$swaps = 0;
$trials = 2000;
for ($i = 0; $i < $trials; $i++) {
    $_SESSION = [];
    $shown = ab_order_present(pair(-3.0, 3.0));
    if ($shown["A"]["bassGain"] === 3.0) {
        $swaps++;
    }
}

// Binomial, n=2000, p=0.5 -> sd ~22. A 150 window is about 7 sd, so this
// catches a stuck coin without failing on an unlucky run.
$fair = $swaps > 850 && $swaps < 1150;
check("roughly half the pairs are swapped (got {$swaps}/{$trials})", $fair, true);

// A coin that is never flipped is the failure this whole file guards
// against, and it would pass every round-trip check above.
check("not always the same way", $swaps !== 0 && $swaps !== $trials, true);


/* ─────────────────── 3. shapes that must pass through ─────────────────── */

echo "\nNon-pairs are left alone\n";

$_SESSION = [];
$done = ["done" => true, "profile" => ["bassGain" => 1.5], "confidence" => 80.0];
check("a finished result is unchanged", ab_order_present($done), $done);

$_SESSION = [];
$err = ["error" => "Test already complete"];
check("an error is unchanged", ab_order_present($err), $err);

$_SESSION = [];
check("a non-array is unchanged", ab_order_present(null), null);


/* ───────────────────── 4. the "next" wrapper recurses ─────────────────── */

echo "\nThe following pair is swapped too\n";

// test-answer.php answers {"done": false, "next": {...}}. If the recursion
// is missing, every question after the first is unrandomised -- nine tenths
// of the bias, silently back.
$sawSwap = false;
$sawStraight = false;
for ($i = 0; $i < 400; $i++) {
    $_SESSION = [];
    $wrapped = ab_order_present(["done" => false, "next" => pair(-3.0, 3.0)]);
    if ($wrapped["next"]["A"]["bassGain"] === 3.0) {
        $sawSwap = true;
    } else {
        $sawStraight = true;
    }
}
check("next is swapped sometimes", $sawSwap, true);
check("next is left alone sometimes", $sawStraight, true);


/* ────────────────────── 5. refusing to guess ──────────────────────────── */

echo "\nIt never invents a mapping\n";

// No pair was ever presented, so there is no coin flip to undo. Swapping
// here would record the opposite of what the listener chose.
$_SESSION = [];
check("no stored order means no swap", ab_order_resolve("A"), "A");
check("no stored order means no swap (B)", ab_order_resolve("B"), "B");

// at_record_answer() owns the definition of a valid side and produces its
// own message for an invalid one. This must not get in the way of that.
$_SESSION = [];
ab_order_present(pair(-3.0, 3.0));
check("an invalid side passes through", ab_order_resolve("C"), "C");
check("null passes through", ab_order_resolve(null), null);

// Forgetting has to actually forget, or a finished test leaks its last
// coin flip into the next one.
$_SESSION = [];
ab_order_present(pair(-3.0, 3.0));
ab_order_forget();
check("forget clears the stored order", ab_order_swapped(), false);


/* ─────────────────────────────── result ───────────────────────────────── */

echo "\n";
if ($failures === 0) {
    echo "All {$checks} checks passed.\n";
    exit(0);
}

echo "{$failures} of {$checks} checks FAILED.\n";
exit(1);
